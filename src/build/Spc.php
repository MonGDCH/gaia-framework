<?php

declare(strict_types=1);

namespace gaia\build;

use RuntimeException;

/**
 * StaticPHP spc 工具链管理
 *
 * 负责下载 spc 二进制、生成 craft.yml 并在本地编译 PHP 与 micro.sfx，
 * 用于需要自定义扩展（如 event、opcache）或预构建未覆盖的 PHP 版本。
 *
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class Spc
{
    /**
     * 默认下载源
     */
    const DEFAULT_BASE_URL = 'https://dl.static-php.dev/v3/spc-bin';

    /**
     * 默认编译扩展
     */
    const DEFAULT_EXTENSIONS = [
        'curl', 'openssl', 'mbstring', 'pcntl', 'posix', 'sockets', 'phar',
        'pdo', 'pdo_mysql', 'pdo_sqlite', 'zip', 'zlib', 'opcache', 'event',
    ];

    /**
     * 缓存目录
     *
     * @var string
     */
    protected $cachePath;

    /**
     * 下载源
     *
     * @var string
     */
    protected $baseUrl;

    /**
     * 代理地址
     *
     * @var string
     */
    protected $proxy;

    /**
     * spc 版本
     *
     * @var string
     */
    protected $version;

    /**
     * 自定义 spc 二进制路径
     *
     * @var string
     */
    protected $binary;

    /**
     * 编译的 SAPI
     *
     * @var array
     */
    protected $sapi;

    /**
     * 是否允许自动下载 spc
     *
     * @var boolean
     */
    protected $allowDownload;

    /**
     * 额外编译的依赖库（如 freetype，用于 gd 的 imagettftext）
     *
     * @var array
     */
    protected $packages;

    /**
     * 构造方法
     *
     * @param string $cachePath 缓存目录
     * @param string $baseUrl   下载源
     * @param string $proxy     代理地址
     * @param string $version   spc 版本，latest 为最新版本
     * @param string $binary    自定义 spc 二进制路径
     * @param array  $sapi      编译的 SAPI
     * @param boolean $allowDownload 是否允许自动下载 spc
     * @param array  $packages  额外编译的依赖库
     */
    public function __construct(string $cachePath, string $baseUrl = '', string $proxy = '', string $version = 'latest', string $binary = '', array $sapi = ['micro'], bool $allowDownload = true, array $packages = [])
    {
        $this->cachePath = rtrim($cachePath, '/\\');
        $this->baseUrl = rtrim($baseUrl !== '' ? $baseUrl : self::DEFAULT_BASE_URL, '/');
        $this->proxy = Http::resolveProxy($proxy);
        $this->version = trim($version) !== '' ? trim($version) : 'latest';
        $this->binary = trim($binary);
        $this->sapi = empty($sapi) ? ['micro'] : array_values(array_map('strval', $sapi));
        $this->allowDownload = $allowDownload;
        $this->packages = static::resolvePackages($packages);
    }

    /**
     * 编译工作目录
     *
     * @return string
     */
    public function workDir(): string
    {
        return $this->cachePath . '/craft';
    }

    /**
     * 编译产物 micro.sfx 路径
     *
     * @return string
     */
    public function microSfx(): string
    {
        return $this->workDir() . '/buildroot/bin/micro.sfx';
    }

    /**
     * spc 二进制路径，未下载时返回预期的缓存路径
     *
     * @return string
     */
    public function binaryPath(): string
    {
        if ($this->binary !== '') {
            return $this->binary;
        }
        return $this->cachePath . '/spc/spc' . (Platform::isWindows() ? '.exe' : '');
    }

    /**
     * Windows 下不支持的扩展
     */
    const UNIX_ONLY_EXTENSIONS = ['pcntl', 'posix', 'event', 'uv', 'swow', 'swoole', 'readline'];

    /**
     * 解析编译扩展
     *
     * @param array $extensions 配置的扩展列表，为空使用默认扩展
     * @param string $option    指令传入的扩展，英文逗号分隔
     * @param array $skipped    被剔除的扩展
     * @return array
     */
    public static function resolveExtensions(array $extensions = [], string $option = '', array &$skipped = []): array
    {
        $list = empty($extensions) ? self::DEFAULT_EXTENSIONS : $extensions;
        if ($option !== '') {
            foreach (explode(',', $option) as $item) {
                $list[] = $item;
            }
        }

        $result = [];
        $skipped = [];
        foreach ($list as $item) {
            $item = strtolower(trim((string) $item));
            if ($item === '') {
                continue;
            }
            // Windows 不支持 Unix 专属扩展，剔除避免编译失败
            if (Platform::isWindows() && in_array($item, self::UNIX_ONLY_EXTENSIONS, true)) {
                $skipped[$item] = $item;
                continue;
            }
            $result[$item] = $item;
        }
        $skipped = array_values($skipped);
        return array_values($result);
    }

    /**
     * 解析额外编译的依赖库
     * 例如 gd 需要 freetype 才能使用 imagettftext
     *
     * @param array $packages 配置的依赖库列表
     * @param string $option  指令传入的依赖库，英文逗号分隔
     * @return array
     */
    public static function resolvePackages(array $packages = [], string $option = ''): array
    {
        $list = $packages;
        if ($option !== '') {
            foreach (explode(',', $option) as $item) {
                $list[] = $item;
            }
        }

        $result = [];
        foreach ($list as $item) {
            $item = strtolower(trim((string) $item));
            if ($item !== '') {
                $result[$item] = $item;
            }
        }
        return array_values($result);
    }

    /**
     * 确保 spc 二进制可用
     *
     * @param boolean $force       是否强制重新下载
     * @param callable|null $log   日志回调
     * @return string
     */
    public function ensure(bool $force = false, ?callable $log = null): string
    {
        $target = $this->binaryPath();
        if ($this->binary !== '') {
            if (!is_file($target)) {
                throw new RuntimeException('spc binary not found: ' . $target);
            }
            return $target;
        }

        if (!$force && is_file($target)) {
            return $target;
        }
        if (!$this->allowDownload) {
            throw new RuntimeException('spc binary not found: ' . $target . ', downloading is disabled');
        }

        $dir = dirname($target);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Failed to create directory ' . $dir);
        }

        $version = $this->resolveVersion();
        $url = $this->baseUrl . '/' . $version . '/' . $this->assetName();
        $this->log($log, 'Downloading StaticPHP spc ' . $version . ' from ' . $url);
        Http::download($url, $target, $this->proxy);
        if (!Platform::isWindows()) {
            @chmod($target, 0755);
        }

        return $target;
    }

    /**
     * 编译 PHP 与 micro.sfx
     *
     * @param string $phpVersion 目标 PHP 版本
     * @param array  $extensions 编译扩展
     * @param integer $parallel  源码下载并发数
     * @param callable|null $log 日志回调
     * @param boolean $force     是否强制重新生成 craft.yml
     * @return string 编译产物 micro.sfx 路径
     */
    public function craft(string $phpVersion, array $extensions, int $parallel = 3, ?callable $log = null, bool $force = false): string
    {
        $workDir = $this->workDir();
        if (!is_dir($workDir) && !mkdir($workDir, 0755, true) && !is_dir($workDir)) {
            throw new RuntimeException('Failed to create directory ' . $workDir);
        }

        // craft.yml 允许用户自行维护，已存在时仅在强制模式下重新生成
        $craftFile = $workDir . '/craft.yml';
        if ($force || !is_file($craftFile)) {
            $this->writeCraftFile($craftFile, $phpVersion, $extensions, $parallel);
            $this->log($log, 'Generated craft.yml: ' . implode(', ', $extensions));
        } else {
            $this->log($log, 'Reusing existing craft.yml: ' . $craftFile);
        }

        $binary = $this->ensure(false, $log);
        $this->log($log, 'Running `spc craft`, the first build downloads PHP sources and takes a while...');
        $this->run($binary, ['craft', '--no-interaction'], $workDir, $log);

        $microSfx = $this->microSfx();
        if (!is_file($microSfx)) {
            throw new RuntimeException('micro.sfx not found after `spc craft`, expected: ' . $microSfx);
        }

        return $microSfx;
    }

    /**
     * 获取 spc 版本，不可用时返回空字符串
     *
     * @return string
     */
    public function version(): string
    {
        $binary = $this->binaryPath();
        if (!is_file($binary)) {
            return '';
        }
        // 缓存目录可能尚未创建，以二进制所在目录作为工作目录
        $cwd = is_dir($this->cachePath) ? $this->cachePath : dirname($binary);
        try {
            return trim($this->run($binary, ['--version'], $cwd));
        } catch (RuntimeException $e) {
            return '';
        }
    }

    /**
     * 运行 spc 环境体检，可交给官方工具自动修复
     *
     * @param boolean $autoFix 是否自动修复
     * @param callable|null $log 日志回调
     * @return string
     */
    public function doctor(bool $autoFix = false, ?callable $log = null): string
    {
        $workDir = $this->workDir();
        if (!is_dir($workDir) && !mkdir($workDir, 0755, true) && !is_dir($workDir)) {
            throw new RuntimeException('Failed to create directory ' . $workDir);
        }

        $binary = $this->ensure(false, $log);
        $args = $autoFix ? ['doctor', '--auto-fix', '--no-interaction'] : ['doctor', '--no-interaction'];
        return $this->run($binary, $args, $workDir, $log);
    }

    /**
     * 写入 craft.yml
     *
     * @param string $file      配置文件路径
     * @param string $phpVersion 目标 PHP 版本
     * @param array  $extensions 编译扩展
     * @param integer $parallel  源码下载并发数
     * @return void
     */
    protected function writeCraftFile(string $file, string $phpVersion, array $extensions, int $parallel): void
    {
        $sapi = [];
        foreach ($this->sapi as $item) {
            $sapi[] = '  - ' . $item;
        }
        $lines = [
            '# Generated by mongdch/gaia-framework',
            'php-version: ' . $phpVersion,
            'extensions: "' . implode(',', $extensions) . '"',
        ];
        // 额外依赖库，如 gd 的 freetype
        if (!empty($this->packages)) {
            $lines[] = 'packages: "' . implode(',', $this->packages) . '"';
        }
        $lines = array_merge($lines, [
            'sapi:',
            implode("\n", $sapi),
            'download-options:',
            '  parallel: ' . max(1, $parallel),
            '',
        ]);
        $yaml = implode("\n", $lines);
        if (file_put_contents($file, $yaml) === false) {
            throw new RuntimeException('Failed to write craft.yml to ' . $file);
        }
    }

    /**
     * 执行 spc 指令
     *
     * @param string $binary 二进制路径
     * @param array  $args   指令参数
     * @param string $cwd    工作目录
     * @param callable|null $log 日志回调
     * @return string 指令输出
     */
    protected function run(string $binary, array $args, string $cwd, ?callable $log = null): string
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('The proc_open function is required to run spc');
        }

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // 传 env 会替换整个子进程环境，需保留 PATH 等系统变量，只额外注入代理
        $env = null;
        if ($this->proxy !== '') {
            $env = getenv();
            $env['SPC_PROXY'] = $this->proxy;
        }
        $process = proc_open(array_merge([$binary], $args), $descriptors, $pipes, $cwd, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('Failed to start spc process');
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        while (true) {
            $chunk = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            if ($chunk !== '') {
                $output .= $chunk;
                $this->log($log, $chunk);
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(200000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        if ($code !== 0) {
            throw new RuntimeException('spc ' . ($args[0] ?? '') . ' failed with exit code ' . $code . ($output !== '' ? "\n" . trim($output) : ''));
        }
        return $output;
    }

    /**
     * 解析 spc 版本
     *
     * @return string
     */
    protected function resolveVersion(): string
    {
        if (strtolower($this->version) !== 'latest') {
            return $this->version;
        }

        $url = $this->baseUrl . '/LATEST_VERSION.txt';
        $version = trim(Http::get($url, $this->proxy, 30));
        if ($version === '' || !preg_match('/^[\w.\-]+$/', $version)) {
            throw new RuntimeException('Unable to resolve spc version from ' . $url);
        }
        return $version;
    }

    /**
     * 获取当前平台对应的 spc 资产名
     *
     * @return string
     */
    protected function assetName(): string
    {
        if (Platform::isWindows()) {
            return 'spc-windows-x64.exe';
        }
        return 'spc-' . Platform::os() . '-' . Platform::arch();
    }

    /**
     * 输出日志
     *
     * @param callable|null $log 日志回调
     * @param string $message    日志内容
     * @return void
     */
    protected function log(?callable $log, string $message): void
    {
        if ($log !== null) {
            $log(trim($message));
        }
    }
}
