<?php

declare(strict_types=1);

namespace gaia\command;

use Phar;
use gaia\App;
use Throwable;
use gaia\build\Spc;
use mon\env\Config;
use RuntimeException;
use mon\console\Input;
use mon\console\Output;
use gaia\build\Bundler;
use gaia\build\Platform;
use gaia\build\MicroSfx;
use mon\console\Command;

/**
 * 基于 StaticPHP 构建 SFX 单文件可执行程序
 *
 * 流程：打包 phar -> 获取目标平台预构建 micro.sfx -> 合并为单文件产物
 *
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class BuildSfxCommand extends Command
{
    /**
     * 指令名
     *
     * @var string
     */
    protected static $defaultName = 'build:sfx';

    /**
     * 指令描述
     *
     * @var string
     */
    protected static $defaultDescription = 'Build a dependency-free single-file SFX binary with StaticPHP';

    /**
     * 指令分组
     *
     * @var string
     */
    protected static $defaultGroup = 'gaia';

    /**
     * 执行指令
     *
     * @param  Input  $input  输入实例
     * @param  Output $output 输出实例
     * @return mixed
     */
    public function execute(Input $input, Output $output)
    {
        // 是否启用phar扩展
        if (!class_exists(Phar::class, false)) {
            return $output->error("The 'phar' extension is required for build single-file binary");
        }
        // 是否支持phar生成
        if (ini_get('phar.readonly')) {
            return $output->error("The 'phar.readonly' is 'On', build must setting it 'Off' or exec with 'php -d phar.readonly=0 ./gaia build:sfx'");
        }

        try {
            return $this->build($input, $output);
        } catch (Throwable $e) {
            return $output->error($e->getMessage());
        }
    }

    /**
     * 构建单文件产物
     *
     * @param  Input  $input  输入实例
     * @param  Output $output 输出实例
     * @return integer
     */
    protected function build(Input $input, Output $output): int
    {
        // 读取配置
        $pharConfig = (array) Config::instance()->get('app.phar', []);
        $sfxConfig = (array) ($pharConfig['sfx'] ?? []);

        // 指令参数优先于配置
        $args = $input->getArgs();
        $phpVersion = (string) ($input->getLopt('php', '') ?: ($args[0] ?? ($sfxConfig['php_version'] ?? '')));
        $target = (string) ($input->getLopt('target', '') ?: ($sfxConfig['target'] ?? 'auto'));
        $presetRaw = strtolower(trim((string) ($input->getLopt('preset', '') ?: ($sfxConfig['preset'] ?? 'auto'))));
        $proxy = (string) ($input->getLopt('proxy', '') ?: ($sfxConfig['proxy'] ?? ''));
        $force = (bool) $input->getLopt('force', false);
        $skipPhar = (bool) $input->getLopt('skip-phar', false);

        $target = Platform::resolveTarget($target);
        $preset = Platform::resolvePreset($presetRaw, $target);
        $craft = strtolower($preset) === 'craft';
        if ($craft && $target !== Platform::autoTarget()) {
            throw new RuntimeException('The craft preset builds PHP for the host platform only (' . Platform::autoTarget() . '), cross building is not supported');
        }

        $buildDir = rtrim((string) ($pharConfig['build_path'] ?? ROOT_PATH . DIRECTORY_SEPARATOR . 'build'), '/\\');
        $pharFile = $buildDir . DIRECTORY_SEPARATOR . (string) ($pharConfig['phar_name'] ?? 'gaia.phar');
        $outputName = (string) ($sfxConfig['output_name'] ?? 'gaia');
        $outputFile = (string) ($input->getLopt('output', '') ?: ($buildDir . DIRECTORY_SEPARATOR . Platform::formatBinaryName($outputName . '-' . $target, $target)));
        $outputFile = Platform::resolvePath($outputFile);

        $output->write('Target: ' . $target . ' | Preset: ' . $preset . ' | PHP: ' . ($phpVersion !== '' ? $phpVersion : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION));

        // 步骤一：打包 phar
        if ($skipPhar) {
            $output->write('Skipping build:phar, reusing ' . $pharFile);
            if (!is_file($pharFile)) {
                throw new RuntimeException('Phar archive not found: ' . $pharFile);
            }
        } else {
            $output->write('Step 1/3: Packaging phar archive...');
            (new BuildPharCommand())->execute($input, $output);
            if (!is_file($pharFile)) {
                throw new RuntimeException('Phar archive was not created: ' . $pharFile . ', see the error above');
            }
        }

        // 步骤二：准备 micro.sfx
        $output->write('Step 2/3: ' . ($craft ? 'Crafting PHP and micro.sfx locally...' : 'Preparing micro.sfx for ' . $target . '...'));
        $cachePath = (string) ($sfxConfig['cache_path'] ?? '');
        $cachePath = $cachePath !== '' ? Platform::resolvePath($cachePath) : RUNTIME_PATH . DIRECTORY_SEPARATOR . 'staticphp';
        $log = static function (string $message) use ($output): void {
            if ($message !== '') {
                $output->write('  ' . $message);
            }
        };

        $extensions = [];
        $spcVersion = '';
        if ($craft) {
            $spcConfig = (array) ($sfxConfig['spc'] ?? []);
            $skipped = [];
            $extensions = Spc::resolveExtensions((array) ($spcConfig['extensions'] ?? []), (string) $input->getLopt('extensions', ''), $skipped);
            if (!empty($skipped)) {
                $output->write('Skipped Unix-only extensions on Windows: ' . implode(', ', $skipped));
            }
            $craftPhp = $phpVersion !== '' ? $phpVersion : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
            // 额外依赖库，如 gd 需要 freetype 才能使用 imagettftext
            $packages = Spc::resolvePackages((array) ($spcConfig['packages'] ?? []), (string) $input->getLopt('packages', ''));
            if (!empty($packages)) {
                $output->write('Extra packages: ' . implode(',', $packages));
            }
            $spc = new Spc(
                $cachePath,
                (string) ($spcConfig['base_url'] ?? ''),
                $proxy,
                (string) ($spcConfig['version'] ?? 'latest'),
                (string) ($input->getLopt('spc-bin', '') ?: ($spcConfig['binary'] ?? '')),
                (array) ($spcConfig['sapi'] ?? ['micro']),
                !((bool) $input->getLopt('no-download-spc', false)),
                $packages
            );
            $microSfxPath = $spc->craft($craftPhp, $extensions, (int) ($spcConfig['parallel'] ?? 3), $log, $force);
            $spcVersion = $spc->version();
            $info = [
                'path'   => $microSfxPath,
                'file'   => 'craft',
                'sha256' => '',
                'php'    => $craftPhp,
                'minor'  => $craftPhp,
                'preset' => $preset,
                'target' => $target,
                'cached' => false,
            ];
            $output->write('micro.sfx ready (craft, ' . count($extensions) . ' extensions' . ($spcVersion !== '' ? ', spc ' . $spcVersion : '') . ')');
        } else {
            // 未显式指定预置组合与 PHP 版本时，优先复用本地 craft 产物
            $localCrafted = $cachePath . '/craft/buildroot/bin/micro.sfx';
            if ($presetRaw === 'auto' && !$force && $phpVersion === '' && $target === Platform::autoTarget() && is_file($localCrafted)) {
                $info = [
                    'path'   => $localCrafted,
                    'file'   => 'local-craft',
                    'sha256' => (string) hash_file('sha256', $localCrafted),
                    'php'    => $this->craftPhpVersion($cachePath . '/craft/craft.yml'),
                    'minor'  => '',
                    'preset' => 'craft',
                    'target' => $target,
                    'cached' => true,
                ];
                $output->write('micro.sfx ready (reusing locally crafted ' . $localCrafted . ')');
            } else {
                $microSfx = new MicroSfx(
                    $cachePath,
                    (string) ($sfxConfig['mirror'] ?? ''),
                    $proxy,
                    (bool) ($sfxConfig['verify'] ?? true)
                );
                $info = $microSfx->ensure($preset, $target, $phpVersion, $force, $log);
                $output->write('micro.sfx ready (' . ($info['cached'] ? 'cached' : 'downloaded') . ', PHP ' . $info['php'] . ')');
            }
        }

        // 步骤三：合并为单文件产物
        $output->write('Step 3/3: Combining phar with micro.sfx...');
        $size = Bundler::combine($info['path'], $pharFile, $outputFile, (array) ($pharConfig['custom_ini'] ?? []));

        // 写入构建清单
        $manifestFile = $buildDir . DIRECTORY_SEPARATOR . 'manifest-' . $target . '.json';
        $manifest = [
            'builder'         => 'mongdch/gaia-framework',
            'gaia_version'    => App::VERSION,
            'built_at'        => gmdate('c'),
            'host_os'         => Platform::os(),
            'host_arch'       => Platform::arch(),
            'target'          => $target,
            'preset'          => $preset,
            'php_version'     => $info['php'],
            'extensions'      => $extensions,
            'spc_version'     => $spcVersion,
            'micro_sfx'       => $info['path'],
            'archive'         => $info['file'],
            'archive_sha256'  => $info['sha256'],
            'phar_path'       => $pharFile,
            'entry'           => ltrim(str_replace('\\', '/', (string) ($input->getLopt('entry', '') ?: ($pharConfig['entry'] ?? 'gaia'))), '/'),
            'binary_path'     => $outputFile,
            'binary_size'     => $size,
            'binary_sha256'   => hash_file('sha256', $outputFile),
            'custom_ini'      => Bundler::iniString((array) ($pharConfig['custom_ini'] ?? [])),
        ];
        file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        $sizeMb = round($size / 1048576, 2);
        return $output->block("Build Success!\r\n  Binary   : $outputFile ($sizeMb MB)\r\n  Manifest : $manifestFile\r\n  Usage    : ./" . basename($outputFile) . ' app start -d', 'success');
    }

    /**
     * 读取 craft.yml 中声明的 PHP 版本
     *
     * @param string $craftFile craft.yml 路径
     * @return string
     */
    protected function craftPhpVersion(string $craftFile): string
    {
        if (!is_file($craftFile)) {
            return '';
        }
        $content = (string) file_get_contents($craftFile);
        if (preg_match('/^php-version:\s*(\S+)/m', $content, $match)) {
            return $match[1];
        }
        return '';
    }
}
