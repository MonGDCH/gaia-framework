<?php

declare(strict_types=1);

namespace gaia\build;

use RuntimeException;
use mon\util\Network;
use mon\util\exception\NetWorkException;

/**
 * 构建期 HTTP 客户端
 *
 * 基于 mon-util 的 Network 封装，补充代理与流式下载能力。
 *
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class Http
{
    /**
     * 请求内容
     *
     * @param string $url     请求地址
     * @param string $proxy   代理地址
     * @param integer $timeout 超时时间
     * @return string
     */
    public static function get(string $url, string $proxy = '', int $timeout = 300): string
    {
        try {
            $curl = Network::getRequest($url, [], 'GET', [], $timeout, 'Gaia');
            if ($proxy !== '') {
                curl_setopt($curl, CURLOPT_PROXY, $proxy);
            }
            // 默认关闭 TLS 校验，避免缺少 CA 时下载失败
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 0);
            $content = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $error = curl_error($curl);
            curl_close($curl);
        } catch (NetWorkException $e) {
            throw new RuntimeException('Failed to fetch ' . $url . ': ' . $e->getMessage() . static::proxyTips($proxy));
        }

        if ($content === false || $status < 200 || $status >= 300) {
            throw new RuntimeException('Failed to fetch ' . $url . ': ' . ($error !== '' ? $error : 'HTTP ' . $status) . static::proxyTips($proxy));
        }
        return (string) $content;
    }

    /**
     * 下载文件
     *
     * @param string $url         下载地址
     * @param string $destination 保存路径
     * @param string $proxy       代理地址
     * @param integer $timeout    超时时间
     * @return void
     */
    public static function download(string $url, string $destination, string $proxy = '', int $timeout = 300): void
    {
        $tmp = $destination . '.tmp';
        $handle = fopen($tmp, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Failed to create file ' . $tmp);
        }

        try {
            $curl = Network::getRequest($url, [], 'GET', [], $timeout, 'Gaia');
            if ($proxy !== '') {
                curl_setopt($curl, CURLOPT_PROXY, $proxy);
            }
            // 默认关闭 TLS 校验，避免缺少 CA 时下载失败
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 0);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, false);
            curl_setopt($curl, CURLOPT_FILE, $handle);
            $result = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $error = curl_error($curl);
            curl_close($curl);
        } catch (NetWorkException $e) {
            fclose($handle);
            @unlink($tmp);
            throw new RuntimeException('Failed to download ' . $url . ': ' . $e->getMessage() . static::proxyTips($proxy));
        }
        fclose($handle);

        if ($result === false) {
            @unlink($tmp);
            throw new RuntimeException('Failed to download ' . $url . ': ' . $error . static::proxyTips($proxy));
        }
        // 非 2xx 响应（如 404 错误页）同样视为下载失败，避免错误内容落盘
        if ($status < 200 || $status >= 300) {
            @unlink($tmp);
            throw new RuntimeException('Failed to download ' . $url . ': HTTP ' . $status . static::proxyTips($proxy));
        }
        if (!is_file($tmp) || filesize($tmp) === 0) {
            @unlink($tmp);
            throw new RuntimeException('Failed to download ' . $url . static::proxyTips($proxy));
        }
        rename($tmp, $destination);
    }

    /**
     * 代理提示
     *
     * @param string $proxy 代理地址
     * @return string
     */
    protected static function proxyTips(string $proxy): string
    {
        return $proxy === '' ? ', if behind a firewall, configure app.phar.sfx.proxy' : '';
    }

    /**
     * 读取代理的环境变量，按优先级排列
     */
    const PROXY_ENV = ['SPC_PROXY', 'HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy'];

    /**
     * 解析代理地址，配置为空时回退到环境变量
     *
     * @param string $proxy 配置或指令指定的代理
     * @return string
     */
    public static function resolveProxy(string $proxy): string
    {
        $proxy = trim($proxy);
        if ($proxy !== '') {
            return $proxy;
        }
        foreach (self::PROXY_ENV as $key) {
            $value = getenv($key);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }
        return '';
    }
}
