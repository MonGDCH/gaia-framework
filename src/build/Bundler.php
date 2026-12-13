<?php

declare(strict_types=1);

namespace gaia\build;

use RuntimeException;

/**
 * 单文件二进制合并器
 *
 * 将 micro.sfx、自定义 ini 配置与 phar 包依次写入同一文件：
 * micro.sfx + [ini 头] + phar
 *
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class Bundler
{
    /**
     * 合并生成单文件二进制
     *
     * @param string $microSfx micro.sfx 路径
     * @param string $phar     phar 文件路径
     * @param string $output   产物路径
     * @param array $ini       自定义 ini 配置
     * @return integer 产物体积
     */
    public static function combine(string $microSfx, string $phar, string $output, array $ini = []): int
    {
        if (!is_file($microSfx)) {
            throw new RuntimeException('micro.sfx not found: ' . $microSfx);
        }
        if (!is_file($phar)) {
            throw new RuntimeException('Phar archive not found: ' . $phar);
        }

        $dir = dirname($output);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Failed to create directory ' . $dir);
        }

        // 先写临时文件，避免中断产生损坏的产物
        $tmp = $output . '.tmp';
        $target = fopen($tmp, 'wb');
        if ($target === false) {
            throw new RuntimeException('Failed to create file ' . $tmp);
        }

        // 写入 micro.sfx
        $source = fopen($microSfx, 'rb');
        if ($source === false) {
            fclose($target);
            throw new RuntimeException('Failed to read ' . $microSfx);
        }
        stream_copy_to_stream($source, $target);
        fclose($source);

        // 写入自定义 ini 头
        $customIni = static::iniString($ini);
        if ($customIni !== '') {
            fwrite($target, "\xfd\xf6\x69\xe6");
            fwrite($target, pack('N', strlen($customIni)));
            fwrite($target, $customIni);
        }

        // 追加 phar
        $source = fopen($phar, 'rb');
        if ($source === false) {
            fclose($target);
            throw new RuntimeException('Failed to read ' . $phar);
        }
        stream_copy_to_stream($source, $target);
        fclose($source);
        fclose($target);

        if (!rename($tmp, $output)) {
            @unlink($tmp);
            throw new RuntimeException('Failed to save binary to ' . $output);
        }
        @chmod($output, 0755);

        return (int) filesize($output);
    }

    /**
     * 格式化自定义 ini 内容
     *
     * @param array $ini 自定义 ini 配置
     * @return string
     */
    public static function iniString(array $ini): string
    {
        $lines = [];
        foreach ($ini as $item) {
            foreach (preg_split('/\r\n|\r|\n/', (string) $item) ?: [] as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
        }
        return implode(PHP_EOL, $lines);
    }
}
