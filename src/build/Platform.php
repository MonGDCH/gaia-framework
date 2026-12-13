<?php

declare(strict_types=1);

namespace gaia\build;

use InvalidArgumentException;

/**
 * 构建平台识别与目标解析
 *
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class Platform
{
    /**
     * 支持的构建目标
     */
    const TARGET_LINUX_X86_64 = 'linux-x86_64';
    const TARGET_LINUX_AARCH64 = 'linux-aarch64';
    const TARGET_MACOS_X86_64 = 'macos-x86_64';
    const TARGET_MACOS_AARCH64 = 'macos-aarch64';
    const TARGET_WINDOWS_X64 = 'windows-x64';

    /**
     * 全部构建目标
     *
     * @var array
     */
    const TARGETS = [
        self::TARGET_LINUX_X86_64,
        self::TARGET_LINUX_AARCH64,
        self::TARGET_MACOS_X86_64,
        self::TARGET_MACOS_AARCH64,
        self::TARGET_WINDOWS_X64,
    ];

    /**
     * 目标别名
     *
     * @var array
     */
    const TARGET_ALIAS = [
        'linux'          => self::TARGET_LINUX_X86_64,
        'linux-amd64'    => self::TARGET_LINUX_X86_64,
        'linux-arm64'    => self::TARGET_LINUX_AARCH64,
        'macos'          => self::TARGET_MACOS_AARCH64,
        'darwin'         => self::TARGET_MACOS_AARCH64,
        'darwin-arm64'   => self::TARGET_MACOS_AARCH64,
        'macos-arm64'    => self::TARGET_MACOS_AARCH64,
        'darwin-x86_64'  => self::TARGET_MACOS_X86_64,
        'macos-amd64'    => self::TARGET_MACOS_X86_64,
        'win'            => self::TARGET_WINDOWS_X64,
        'win64'          => self::TARGET_WINDOWS_X64,
        'windows'        => self::TARGET_WINDOWS_X64,
        'windows-x86_64' => self::TARGET_WINDOWS_X64,
    ];

    /**
     * 获取当前系统
     *
     * @return string
     */
    public static function os(): string
    {
        $family = strtolower(PHP_OS_FAMILY);
        if ($family === 'windows') {
            return 'windows';
        }
        return $family === 'darwin' ? 'macos' : 'linux';
    }

    /**
     * 获取当前架构
     *
     * @return string
     */
    public static function arch(): string
    {
        $machine = strtolower(php_uname('m'));
        return strpos($machine, 'aarch64') !== false || strpos($machine, 'arm64') !== false ? 'aarch64' : 'x86_64';
    }

    /**
     * 是否 Windows 系统
     *
     * @return boolean
     */
    public static function isWindows(): bool
    {
        return static::os() === 'windows';
    }

    /**
     * 获取当前平台对应的构建目标
     *
     * @return string
     */
    public static function autoTarget(): string
    {
        return static::os() === 'windows' ? self::TARGET_WINDOWS_X64 : static::os() . '-' . static::arch();
    }

    /**
     * 解析构建目标
     *
     * @param string $target 目标平台
     * @return string
     */
    public static function resolveTarget(string $target): string
    {
        $target = strtolower(trim($target));
        if ($target === '' || $target === 'auto') {
            return static::autoTarget();
        }
        $target = static::TARGET_ALIAS[$target] ?? $target;
        if (!in_array($target, static::TARGETS, true)) {
            throw new InvalidArgumentException('Unsupported target "' . $target . '", supported: ' . implode(', ', static::TARGETS));
        }
        return $target;
    }

    /**
     * 解析预置组合
     *
     * @param string $preset 预置组合
     * @param string $target 目标平台
     * @return string
     */
    public static function resolvePreset(string $preset, string $target): string
    {
        $preset = strtolower(trim($preset));
        if ($preset === '' || $preset === 'auto') {
            return $target === self::TARGET_WINDOWS_X64 ? 'spc-max' : 'common';
        }
        return $preset;
    }

    /**
     * 格式化产物文件名
     *
     * @param string $name 产物名称
     * @param string $target 目标平台
     * @return string
     */
    public static function formatBinaryName(string $name, string $target): string
    {
        $name = preg_replace('/\.exe$/i', '', $name) ?: $name;
        return $target === self::TARGET_WINDOWS_X64 ? $name . '.exe' : $name;
    }

    /**
     * 解析基于项目根目录的绝对路径
     *
     * @param string $path 文件路径
     * @return string
     */
    public static function resolvePath(string $path): string
    {
        if ($path === '') {
            return $path;
        }
        if ($path[0] === '/' || $path[0] === '\\' || preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            return $path;
        }
        return ROOT_PATH . DIRECTORY_SEPARATOR . $path;
    }
}
