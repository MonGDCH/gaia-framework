<?php

declare(strict_types=1);

namespace gaia\command;

use FilesystemIterator;
use RuntimeException;
use gaia\build\Http;
use gaia\build\Spc;
use gaia\build\Platform;
use gaia\build\MicroSfx;
use mon\env\Config;
use mon\console\Input;
use mon\console\Output;
use mon\console\Command;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;

/**
 * 构建环境体检
 *
 * 检查 phar 打包、StaticPHP 单文件构建所需的环境、目录权限、
 * 下载源连通性以及目标平台产物是否可用。
 *
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class BuildDoctorCommand extends Command
{
    /**
     * 指令名
     *
     * @var string
     */
    protected static $defaultName = 'build:doctor';

    /**
     * 指令描述
     *
     * @var string
     */
    protected static $defaultDescription = 'Check the environment for building phar / single-file binary';

    /**
     * 指令分组
     *
     * @var string
     */
    protected static $defaultGroup = 'gaia';

    /**
     * 失败项数量
     *
     * @var integer
     */
    protected $failed = 0;

    /**
     * 警告项数量
     *
     * @var integer
     */
    protected $warned = 0;

    /**
     * 执行指令
     *
     * @param  Input  $input  输入实例
     * @param  Output $output 输出实例
     * @return integer
     */
    public function execute(Input $input, Output $output): int
    {
        $pharConfig = (array) Config::instance()->get('app.phar', []);
        $sfxConfig = (array) ($pharConfig['staticphp'] ?? []);

        $target = Platform::resolveTarget((string) ($input->getLopt('target', '') ?: ($sfxConfig['target'] ?? 'auto')));
        $preset = Platform::resolvePreset((string) ($input->getLopt('preset', '') ?: ($sfxConfig['preset'] ?? 'auto')), $target);
        $phpVersion = (string) ($input->getLopt('php', '') ?: ($sfxConfig['php_version'] ?? ''));
        $mirror = (string) ($sfxConfig['mirror'] ?? '');
        $proxy = Http::resolveProxy((string) ($input->getLopt('proxy', '') ?: ($sfxConfig['proxy'] ?? '')));
        $buildDir = Platform::resolvePath((string) ($pharConfig['build_path'] ?? ROOT_PATH . DIRECTORY_SEPARATOR . 'build'));
        $cachePath = (string) ($sfxConfig['cache_path'] ?? '');
        $cacheDir = $cachePath !== '' ? Platform::resolvePath($cachePath) : RUNTIME_PATH . DIRECTORY_SEPARATOR . 'staticphp';

        $output->write('');
        $this->section($output, 'Environment');
        $this->line($output, 'OK', 'PHP', PHP_VERSION . ' (' . PHP_SAPI . ')');
        $this->line($output, 'OK', 'Platform', Platform::os() . '-' . Platform::arch() . ', auto target: ' . Platform::autoTarget());
        $this->line($output, class_exists(\Phar::class, false) ? 'OK' : 'FAIL', 'phar extension', class_exists(\Phar::class, false) ? 'loaded' : 'required for packaging');
        $this->line($output, extension_loaded('zlib') ? 'OK' : 'WARN', 'zlib extension', extension_loaded('zlib') ? 'loaded' : 'needed to extract tar.gz without system tar');
        $this->line($output, extension_loaded('openssl') ? 'OK' : 'WARN', 'openssl extension', extension_loaded('openssl') ? 'loaded' : 'needed to download over https');
        $this->line($output, extension_loaded('curl') ? 'OK' : 'FAIL', 'curl extension', extension_loaded('curl') ? 'loaded' : 'required by mon-util Network for downloading');
        $readonly = (bool) ini_get('phar.readonly');
        $this->line($output, $readonly ? 'WARN' : 'OK', 'phar.readonly', $readonly ? 'On, run build with "php -d phar.readonly=0 ./gaia ..."' : 'Off');

        [$ok, $detail] = $this->writable($buildDir);
        $this->line($output, $ok ? 'OK' : 'FAIL', 'build directory', $detail);
        [$ok, $detail] = $this->writable($cacheDir);
        $this->line($output, $ok ? 'OK' : 'FAIL', 'cache directory', $detail);

        $this->section($output, 'Runtime (workerman)');
        if (Platform::isWindows()) {
            $this->line($output, 'INFO', 'pcntl / posix', 'not available on Windows, multi-process is limited');
        } else {
            foreach (['pcntl', 'posix'] as $extension) {
                $this->line($output, extension_loaded($extension) ? 'OK' : 'FAIL', $extension . ' extension', extension_loaded($extension) ? 'loaded' : 'required by workerman');
            }
        }
        $this->line($output, extension_loaded('sockets') ? 'OK' : 'WARN', 'sockets extension', extension_loaded('sockets') ? 'loaded' : 'optional, needed by some protocols');
        $this->line($output, extension_loaded('event') ? 'OK' : 'INFO', 'event extension', extension_loaded('event') ? 'loaded' : 'not loaded, workerman will use the select loop');
        $this->line($output, extension_loaded('opcache') ? 'OK' : 'INFO', 'opcache extension', extension_loaded('opcache') ? 'loaded' : 'not loaded, "common" preset does not ship opcache either');

        $this->section($output, 'StaticPHP');
        $this->line($output, 'INFO', 'Plan', 'target ' . $target . ', preset ' . $preset . ', php ' . ($phpVersion !== '' ? $phpVersion : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION));
        if ($proxy !== '') {
            $this->line($output, 'INFO', 'Proxy', $proxy);
        }
        if (strtolower($preset) === 'craft') {
            $host = Platform::autoTarget();
            $this->line($output, $target === $host ? 'OK' : 'FAIL', 'Craft target', $target === $host ? 'matches host platform' : 'craft builds for the host only, host is ' . $host);
            $spcConfig = (array) ($sfxConfig['spc'] ?? []);
            $skipped = [];
            $extensions = Spc::resolveExtensions((array) ($spcConfig['extensions'] ?? []), (string) $input->getLopt('extensions', ''), $skipped);
            $this->line($output, 'INFO', 'Craft extensions', implode(', ', $extensions));
            if (!empty($skipped)) {
                $this->line($output, 'INFO', 'Skipped extensions', 'Unix-only on Windows: ' . implode(', ', $skipped));
            }
            $spc = new Spc(
                $cacheDir,
                (string) ($spcConfig['base_url'] ?? ''),
                $proxy,
                (string) ($spcConfig['version'] ?? 'latest'),
                (string) ($input->getLopt('spc-bin', '') ?: ($spcConfig['binary'] ?? '')),
                (array) ($spcConfig['sapi'] ?? ['micro']),
                !((bool) $input->getLopt('no-download-spc', false))
            );
            $log = static function (string $message) use ($output): void {
                foreach (preg_split('/\r\n|\r|\n/', trim($message)) ?: [] as $line) {
                    if ($line !== '') {
                        $output->write('    ' . $line);
                    }
                }
            };

            $spcBinary = $spc->binaryPath();
            $download = (bool) $input->getLopt('download', false);
            $fix = (bool) $input->getLopt('fix', false);
            if (!is_file($spcBinary) && ($download || $fix)) {
                try {
                    $spcBinary = $spc->ensure(false, $log);
                    $this->line($output, 'OK', 'spc binary', 'downloaded to ' . $spcBinary);
                } catch (RuntimeException $e) {
                    $this->line($output, 'FAIL', 'spc binary', $e->getMessage());
                }
            } elseif (!is_file($spcBinary)) {
                $this->line($output, 'INFO', 'spc binary', 'not downloaded, it will be fetched on first craft (--download to fetch now)');
            } else {
                $this->line($output, 'OK', 'spc binary', $spcBinary);
            }
            if (is_file($spcBinary)) {
                $version = $spc->version();
                $this->line($output, $version !== '' ? 'OK' : 'INFO', 'spc version', $version !== '' ? $version : 'unable to detect');
            }
            $this->line($output, function_exists('proc_open') ? 'OK' : 'FAIL', 'proc_open', function_exists('proc_open') ? 'available' : 'required to run spc');
            if (!Platform::isWindows()) {
                $missing = $this->missingCommands(['make', 'gcc', 'autoconf', 'automake', 're2c', 'pkg-config']);
                $this->line($output, empty($missing) ? 'OK' : 'WARN', 'Build tools', empty($missing) ? 'all required commands found' : 'missing: ' . implode(', ', $missing) . ', install them before craft');
            }
            if ($fix && is_file($spcBinary)) {
                $this->line($output, 'INFO', 'Auto fix', 'running "spc doctor --auto-fix"...');
                try {
                    $spc->doctor(true, $log);
                    $this->line($output, 'OK', 'Auto fix', 'completed');
                } catch (RuntimeException $e) {
                    $this->line($output, 'FAIL', 'Auto fix', $e->getMessage());
                }
            }
        } else {
            $microSfx = new MicroSfx($cacheDir, $mirror, $proxy, (bool) ($sfxConfig['verify'] ?? true));
            try {
                $describe = $microSfx->describe($preset, $phpVersion);
                $this->line($output, 'OK', 'Metadata', 'preset ' . $describe['preset'] . ' PHP ' . $describe['php']);
                $targets = array_keys($describe['targets']);
                if (isset($describe['targets'][$target])) {
                    $this->line($output, 'OK', 'Target artifact', $describe['targets'][$target]);
                } else {
                    $this->line($output, 'FAIL', 'Target artifact', $target . ' is not published, available: ' . implode(', ', $targets));
                }
                $this->line($output, 'INFO', 'Available targets', implode(', ', $targets));
            } catch (RuntimeException $e) {
                $this->line($output, 'FAIL', 'Metadata', $e->getMessage());
            }
        }

        $this->section($output, 'Cache');
        $entries = $this->cacheEntries($cacheDir);
        if (empty($entries)) {
            $this->line($output, 'INFO', 'micro.sfx', 'none cached, it will be downloaded on first build');
        } else {
            foreach ($entries as $name => $size) {
                $this->line($output, 'OK', $name, round($size / 1048576, 2) . ' MB');
            }
        }

        $output->write('');
        $summary = 'Summary: ' . $this->failed . ' failed, ' . $this->warned . ' warning(s)';
        if ($this->failed > 0) {
            $output->error($summary);
            return 1;
        }
        $output->write($summary);
        return 0;
    }

    /**
     * 输出分组标题
     *
     * @param Output $output 输出实例
     * @param string $title  标题
     * @return void
     */
    protected function section(Output $output, string $title): void
    {
        $output->write('');
        $output->write($title);
    }

    /**
     * 输出检查结果
     *
     * @param Output $output 输出实例
     * @param string $level  结果级别
     * @param string $label  检查项
     * @param string $detail 详细信息
     * @return void
     */
    protected function line(Output $output, string $level, string $label, string $detail = ''): void
    {
        $output->write('  [' . $level . '] ' . $label . ($detail !== '' ? ' - ' . $detail : ''));
        if ($level === 'FAIL') {
            $this->failed++;
        } elseif ($level === 'WARN') {
            $this->warned++;
        }
    }

    /**
     * 检查目录是否可写，不存在时检查最近的已存在父级
     *
     * @param string $dir 目录
     * @return array{0: boolean, 1: string}
     */
    protected function writable(string $dir): array
    {
        if (is_dir($dir)) {
            return [is_writable($dir), $dir];
        }
        $parent = dirname($dir);
        while (!is_dir($parent) && $parent !== dirname($parent)) {
            $parent = dirname($parent);
        }
        return [is_dir($parent) && is_writable($parent), $dir . ' (will be created)'];
    }

    /**
     * 检查系统命令是否可用
     *
     * @param array $commands 命令列表
     * @return array 缺失的命令
     */
    protected function missingCommands(array $commands): array
    {
        if (!function_exists('exec')) {
            return ['exec function disabled'];
        }

        $missing = [];
        foreach ($commands as $command) {
            $output = [];
            $code = 0;
            exec('command -v ' . escapeshellarg($command) . ' 2>/dev/null', $output, $code);
            if ($code !== 0) {
                $missing[] = $command;
            }
        }
        return $missing;
    }

    /**
     * 扫描缓存的 micro.sfx
     *
     * @param string $cacheDir 缓存目录
     * @return array
     */
    protected function cacheEntries(string $cacheDir): array
    {
        if (!is_dir($cacheDir)) {
            return [];
        }
        $prefix = strlen(str_replace('\\', '/', rtrim($cacheDir, '/\\'))) + 1;
        $entries = [];
        $handle = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS));
        /** @var RecursiveDirectoryIterator $handle */
        foreach ($handle as $file) {
            if ($file->getFilename() !== 'micro.sfx' || !$file->isFile()) {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            $entries[substr($path, $prefix, -10)] = $file->getSize();
        }
        ksort($entries);
        return $entries;
    }
}
