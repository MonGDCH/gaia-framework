<?php

declare(strict_types=1);

namespace gaia\command;

use Phar;
use Throwable;
use gaia\App;
use gaia\build\Bundler;
use gaia\build\Spc;
use gaia\build\Platform;
use gaia\build\MicroSfx;
use mon\env\Config;
use mon\console\Input;
use mon\console\Output;
use mon\console\Command;
use RuntimeException;
/**
 * 基于 StaticPHP 构建单文件可执行程序
 *
 * 流程：打包 phar -> 获取目标平台预构建 micro.sfx -> 合并为单文件产物
 *
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class BuildStaticPhpCommand extends Command
{
    /**
     * 指令名
     *
     * @var string
     */
    protected static $defaultName = 'build:staticphp';

    /**
     * 指令描述
     *
     * @var string
     */
    protected static $defaultDescription = 'Build a dependency-free single-file binary with StaticPHP';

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
        $sfxConfig = (array) ($pharConfig['staticphp'] ?? []);

        // 指令参数优先于配置
        $args = $input->getArgs();
        $phpVersion = (string) ($input->getLopt('php', '') ?: ($args[0] ?? ($sfxConfig['php_version'] ?? '')));
        $target = (string) ($input->getLopt('target', '') ?: ($sfxConfig['target'] ?? 'auto'));
        $preset = (string) ($input->getLopt('preset', '') ?: ($sfxConfig['preset'] ?? 'auto'));
        $proxy = (string) ($input->getLopt('proxy', '') ?: ($sfxConfig['proxy'] ?? ''));
        $force = (bool) $input->getLopt('force', false);
        $skipPhar = (bool) $input->getLopt('skip-phar', false);

        $target = Platform::resolveTarget($target);
        $preset = Platform::resolvePreset($preset, $target);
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
        } else {
            $output->write('Step 1/3: Packaging phar archive...');
            (new BuildPharCommand())->execute($input, $output);
        }
        if (!is_file($pharFile)) {
            throw new RuntimeException('Phar archive not found: ' . $pharFile);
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
        if ($craft) {
            $spcConfig = (array) ($sfxConfig['spc'] ?? []);
            $skipped = [];
            $extensions = Spc::resolveExtensions((array) ($spcConfig['extensions'] ?? []), (string) $input->getLopt('extensions', ''), $skipped);
            if (!empty($skipped)) {
                $output->write('Skipped Unix-only extensions on Windows: ' . implode(', ', $skipped));
            }
            $craftPhp = $phpVersion !== '' ? $phpVersion : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
            $spc = new Spc(
                $cachePath,
                (string) ($spcConfig['base_url'] ?? ''),
                $proxy,
                (string) ($spcConfig['version'] ?? 'latest'),
                (string) ($spcConfig['binary'] ?? '')
            );
            $microSfxPath = $spc->craft($craftPhp, $extensions, (int) ($spcConfig['parallel'] ?? 3), $log);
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
            $output->write('micro.sfx ready (craft, ' . count($extensions) . ' extensions)');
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
}
