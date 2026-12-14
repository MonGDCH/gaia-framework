<?php

declare(strict_types=1);

namespace gaia\build;

use PharData;
use ZipArchive;
use PharFileInfo;
use RuntimeException;
use FilesystemIterator;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;

/**
 * StaticPHP 预构建 micro.sfx 下载、校验与缓存
 *
 * 元数据来自官方 php-bin 仓库的 versions.json / version_{minor}.json，
 * 其中包含产物文件名、体积与 sha256，无需解析目录页 HTML。
 *
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class MicroSfx
{
    /**
     * 默认下载源
     */
    const DEFAULT_MIRROR = 'https://dl.static-php.dev/v3/php-bin';

    /**
     * 下载源
     *
     * @var string
     */
    protected $mirror;

    /**
     * 缓存目录
     *
     * @var string
     */
    protected $cachePath;

    /**
     * 代理地址
     *
     * @var string
     */
    protected $proxy;

    /**
     * 是否校验 sha256
     *
     * @var boolean
     */
    protected $verify;

    /**
     * 构造方法
     *
     * @param string $cachePath 缓存目录
     * @param string $mirror    下载源
     * @param string $proxy     代理地址
     * @param boolean $verify   是否校验 sha256
     */
    public function __construct(string $cachePath, string $mirror = '', string $proxy = '', bool $verify = true)
    {
        $this->cachePath = rtrim($cachePath, '/\\');
        $this->mirror = rtrim($mirror !== '' ? $mirror : self::DEFAULT_MIRROR, '/');
        $this->proxy = Http::resolveProxy($proxy);
        $this->verify = $verify;
    }

    /**
     * 确保指定目标平台的 micro.sfx 可用
     *
     * @param string $preset     预置组合
     * @param string $target     目标平台
     * @param string $phpVersion 目标 PHP 版本，空则取当前 PHP 主版本
     * @param boolean $force     是否强制重新下载
     * @param callable|null $log 日志回调
     * @return array{path: string, file: string, sha256: string, php: string, minor: string, preset: string, target: string, cached: boolean}
     */
    public function ensure(string $preset, string $target, string $phpVersion = '', bool $force = false, ?callable $log = null): array
    {
        // 缓存目录只依赖 PHP 主次版本，无需请求元数据即可定位
        $minor = $this->resolveMinor($phpVersion);
        $dir = $this->cachePath . '/' . $preset . '/' . $target . '/php-' . $minor;
        $microSfx = $dir . '/micro.sfx';

        if (!$force && is_file($microSfx) && filesize($microSfx) > 0) {
            // 命中缓存时读取本地 meta.json，避免每次构建都请求网络
            $meta = $this->readMeta($dir . '/meta.json');
            if ($meta !== [] && ($meta['preset'] ?? $preset) === $preset && ($meta['target'] ?? $target) === $target) {
                return [
                    'path'   => $microSfx,
                    'file'   => (string) ($meta['file'] ?? ''),
                    'sha256' => (string) ($meta['sha256'] ?? ''),
                    'php'    => (string) ($meta['php'] ?? ''),
                    'minor'  => $minor,
                    'preset' => $preset,
                    'target' => $target,
                    'cached' => true,
                ];
            }
        }

        // 无缓存或缺少本地元数据时才请求远端元数据
        $artifact = $this->resolveArtifact($preset, $target, $phpVersion);
        $dir = $this->cachePath . '/' . $preset . '/' . $target . '/php-' . $artifact['minor'];
        $microSfx = $dir . '/micro.sfx';

        if (!$force && is_file($microSfx) && filesize($microSfx) > 0) {
            // 旧缓存缺少 meta.json 时补写，后续构建即可完全离线
            $this->writeMeta($dir, $preset, $target, $artifact);
            return [
                'path'   => $microSfx,
                'file'   => $artifact['file'],
                'sha256' => $artifact['sha256'],
                'php'    => $artifact['php'],
                'minor'  => $artifact['minor'],
                'preset' => $preset,
                'target' => $target,
                'cached' => true,
            ];
        }

        $this->createDir($dir);
        $archiveFile = $dir . '/' . $artifact['file'];
        $url = $this->mirror . '/' . $preset . '/' . $artifact['file'];

        if ($force || !is_file($archiveFile)) {
            $this->log($log, 'Downloading ' . $url);
            $attempts = 0;
            while (true) {
                try {
                    $this->download($url, $archiveFile);
                    break;
                } catch (RuntimeException $e) {
                    if (++$attempts >= 3) {
                        throw $e;
                    }
                    $this->log($log, 'Download failed, retrying (' . $attempts . '/3)');
                    usleep(500000);
                }
            }
        }

        // 校验下载文件
        if ($artifact['size'] > 0 && filesize($archiveFile) !== $artifact['size']) {
            @unlink($archiveFile);
            throw new RuntimeException('Size mismatch for ' . $artifact['file'] . ', expected ' . $artifact['size'] . ' bytes');
        }
        if ($this->verify) {
            $actual = (string) hash_file('sha256', $archiveFile);
            if (!hash_equals(strtolower($artifact['sha256']), strtolower($actual))) {
                @unlink($archiveFile);
                throw new RuntimeException('SHA-256 mismatch for ' . $artifact['file'] . ', expected ' . $artifact['sha256'] . ', got ' . $actual);
            }
        }

        $this->log($log, 'Extracting ' . $artifact['file']);
        $this->extract($archiveFile, $microSfx);
        @unlink($archiveFile);

        if (!is_file($microSfx)) {
            throw new RuntimeException('micro.sfx not found after extracting ' . $artifact['file']);
        }

        // 记录缓存信息，便于排查
        $this->writeMeta($dir, $preset, $target, $artifact);

        return [
            'path'   => $microSfx,
            'file'   => $artifact['file'],
            'sha256' => $artifact['sha256'],
            'php'    => $artifact['php'],
            'minor'  => $artifact['minor'],
            'preset' => $preset,
            'target' => $target,
            'cached' => false,
        ];
    }

    /**
     * 官方元数据中的目标平台名称与标准名称的映射
     */
    const METADATA_TARGETS = ['win' => 'windows-x64'];

    /**
     * 查询预置组合可用的目标平台
     *
     * @param string $preset     预置组合
     * @param string $phpVersion 目标 PHP 版本，空则取当前 PHP 主版本
     * @return array{preset: string, php: string, minor: string, targets: array}
     */
    public function describe(string $preset, string $phpVersion = ''): array
    {
        [$minor, $meta] = $this->loadMeta($preset, $phpVersion);
        $targets = [];
        foreach (($meta['artifacts'] ?? []) as $target => $types) {
            if (!empty($types['micro']['file'])) {
                $targets[$this->targetName($target)] = $types['micro']['file'];
            }
        }

        return [
            'preset'  => $preset,
            'php'     => (string) ($meta['php-version'] ?? ''),
            'minor'   => $minor,
            'targets' => $targets,
        ];
    }

    /**
     * 标准目标平台转换为官方元数据名称
     *
     * @param string $target 目标平台
     * @return string
     */
    protected function metadataTarget(string $target): string
    {
        $key = array_search($target, self::METADATA_TARGETS, true);
        return $key === false ? $target : $key;
    }

    /**
     * 官方元数据名称转换为标准目标平台
     *
     * @param string $target 元数据中的目标平台
     * @return string
     */
    protected function targetName(string $target): string
    {
        return self::METADATA_TARGETS[$target] ?? $target;
    }

    /**
     * 解析目标产物信息
     *
     * @param string $preset     预置组合
     * @param string $target     目标平台
     * @param string $phpVersion 目标 PHP 版本
     * @return array{file: string, size: int, sha256: string, php: string, minor: string}
     */
    protected function resolveArtifact(string $preset, string $target, string $phpVersion): array
    {
        [$version, $meta] = $this->loadMeta($preset, $phpVersion);
        $artifact = $meta['artifacts'][$this->metadataTarget($target)]['micro'] ?? null;
        if (empty($artifact) || empty($artifact['file'])) {
            $available = isset($meta['artifacts']) ? implode(', ', array_map([$this, 'targetName'], array_keys($meta['artifacts']))) : 'none';
            throw new RuntimeException('Preset ' . $preset . ' PHP ' . $version . ' does not provide target ' . $target . ', available: ' . $available);
        }

        return [
            'file'   => $artifact['file'],
            'size'   => (int) ($artifact['size'] ?? 0),
            'sha256' => (string) ($artifact['sha256'] ?? ''),
            'php'    => (string) ($meta['php-version'] ?? ''),
            'minor'  => $version,
        ];
    }

    /**
     * 解析 PHP 主次版本号，用于定位缓存目录，无需请求网络
     *
     * @param string $phpVersion 目标 PHP 版本，空则取当前 PHP 版本
     * @return string
     */
    protected function resolveMinor(string $phpVersion): string
    {
        $version = trim($phpVersion);
        if ($version === '') {
            return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        }
        // 仅取主次版本，实际产物为该版本线的最新补丁版本
        if (preg_match('/^(\d+\.\d+)/', $version, $match)) {
            return $match[1];
        }
        return $version;
    }

    /**
     * 读取本地缓存的元数据
     *
     * @param string $file meta.json 路径
     * @return array
     */
    protected function readMeta(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    /**
     * 写入本地缓存的元数据
     *
     * @param string $dir      缓存目录
     * @param string $preset   预置组合
     * @param string $target   目标平台
     * @param array  $artifact 产物信息
     * @return void
     */
    protected function writeMeta(string $dir, string $preset, string $target, array $artifact): void
    {
        @file_put_contents($dir . '/meta.json', json_encode([
            'preset'   => $preset,
            'target'   => $target,
            'php'      => $artifact['php'],
            'file'     => $artifact['file'],
            'sha256'   => $artifact['sha256'],
            'mirror'   => $this->mirror,
            'built_at' => gmdate('c'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /**
     * 加载指定预置组合、PHP 版本的元数据
     *
     * @param string $preset     预置组合
     * @param string $phpVersion 目标 PHP 版本
     * @return array{0: string, 1: array}
     */
    protected function loadMeta(string $preset, string $phpVersion): array
    {
        $versions = $this->fetchJson($this->mirror . '/' . $preset . '/versions.json');
        if (!isset($versions['latest']) || !is_array($versions['latest'])) {
            throw new RuntimeException('Invalid versions.json of preset ' . $preset);
        }

        $latest = $versions['latest'];
        // 仅取主次版本，实际产物为该版本线的最新补丁版本
        $version = $this->resolveMinor($phpVersion);
        if (!isset($latest[$version])) {
            throw new RuntimeException('Preset ' . $preset . ' does not provide PHP ' . $version . ', available: ' . implode(', ', array_keys($latest)));
        }
        if (!isset($versions['version-files'][$version])) {
            throw new RuntimeException('Invalid versions.json of preset ' . $preset . ', missing version file of PHP ' . $version);
        }

        return [$version, $this->fetchJson($this->mirror . '/' . $preset . '/' . $versions['version-files'][$version])];
    }

    /**
     * 解压压缩包中的 micro.sfx
     *
     * @param string $archiveFile 压缩包路径
     * @param string $saveFile    micro.sfx 保存路径
     * @return void
     */
    protected function extract(string $archiveFile, string $saveFile): void
    {
        $isZip = strtolower(substr($archiveFile, -4)) === '.zip';
        // 先写临时文件再重命名，避免中断留下半截文件被后续当成缓存命中
        $tmp = $saveFile . '.tmp';
        @unlink($tmp);

        // zip 优先使用 ZipArchive，兼容归档内任意层级
        if ($isZip && class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            if ($zip->open($archiveFile) === true) {
                $content = $this->zipEntry($zip, 'micro.sfx');
                $zip->close();
                if ($content !== null && $this->writeAtomic($content, $tmp, $saveFile)) {
                    return;
                }
            }
        }

        // tar.gz 使用 PharData 直接读取，无需解压全部文件
        if (!$isZip && class_exists(PharData::class)) {
            try {
                $entry = $this->pharEntry(new PharData($archiveFile), 'micro.sfx');
                if ($entry !== null && $this->writeAtomic($entry->getContent(), $tmp, $saveFile)) {
                    return;
                }
            } catch (\Throwable $e) {
                // 忽略，走解压命令兜底
            }
        }

        // 兜底：调用系统解压命令
        $dir = dirname($saveFile);
        $cmd = $isZip ? 'unzip -o ' . escapeshellarg($archiveFile) . ' -d ' . escapeshellarg($dir) : 'tar -xzf ' . escapeshellarg($archiveFile) . ' -C ' . escapeshellarg($dir);
        if (!function_exists('exec')) {
            throw new RuntimeException('Unable to extract ' . $archiveFile . ', please install the zip/phar extension');
        }
        exec($cmd . ' 2>&1', $out, $code);
        if ($code !== 0) {
            throw new RuntimeException('Failed to extract ' . $archiveFile . ': ' . implode(' ', $out));
        }
        if (!is_file($saveFile)) {
            $found = $this->findFile($dir, 'micro.sfx');
            if ($found !== null && $found !== $saveFile) {
                rename($found, $saveFile);
            }
        }
    }

    /**
     * 原子写入文件，先写临时文件再重命名
     *
     * @param string $content  文件内容
     * @param string $tmp      临时文件路径
     * @param string $saveFile 目标文件路径
     * @return boolean
     */
    protected function writeAtomic(string $content, string $tmp, string $saveFile): bool
    {
        if (file_put_contents($tmp, $content) === false) {
            @unlink($tmp);
            return false;
        }
        if (!rename($tmp, $saveFile)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /**
     * 读取 zip 中指定文件内容，兼容归档内任意层级
     *
     * @param ZipArchive $zip  压缩包
     * @param string $name     文件名
     * @return string|null
     */
    protected function zipEntry(ZipArchive $zip, string $name): ?string
    {
        $content = $zip->getFromName($name);
        if ($content !== false) {
            return $content;
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (basename((string) $zip->getNameIndex($i)) === $name) {
                $content = $zip->getFromIndex($i);
                if ($content !== false) {
                    return $content;
                }
            }
        }
        return null;
    }

    /**
     * 查找 tar 中指定文件，兼容归档内任意层级
     *
     * @param PharData $phar 压缩包
     * @param string $name   文件名
     * @return PharFileInfo|null
     */
    protected function pharEntry(PharData $phar, string $name): ?PharFileInfo
    {
        if (isset($phar[$name])) {
            $entry = $phar[$name];
            if ($entry instanceof PharFileInfo) {
                return $entry;
            }
        }
        foreach (new RecursiveIteratorIterator($phar) as $entry) {
            if ($entry instanceof PharFileInfo && $entry->getFilename() === $name) {
                return $entry;
            }
        }
        return null;
    }

    /**
     * 递归查找目录下的指定文件
     *
     * @param string $dir  目录
     * @param string $name 文件名
     * @return string|null
     */
    protected function findFile(string $dir, string $name): ?string
    {
        if (!is_dir($dir)) {
            return null;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getFilename() === $name) {
                return $file->getPathname();
            }
        }
        return null;
    }

    /**
     * 获取并解析 JSON
     *
     * @param string $url 请求地址
     * @return array
     */
    protected function fetchJson(string $url): array
    {
        $content = $this->fetch($url);
        $data = json_decode($content, true);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid JSON response from ' . $url);
        }
        return $data;
    }

    /**
     * 请求内容
     *
     * @param string $url 请求地址
     * @return string
     */
    protected function fetch(string $url): string
    {
        return Http::get($url, $this->proxy);
    }

    /**
     * 下载文件
     *
     * @param string $url         下载地址
     * @param string $destination 保存路径
     * @return void
     */
    protected function download(string $url, string $destination): void
    {
        Http::download($url, $destination, $this->proxy);
    }

    /**
     * 创建目录
     *
     * @param string $dir 目录
     * @return void
     */
    protected function createDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Failed to create directory ' . $dir);
        }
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
            $log($message);
        }
    }
}
