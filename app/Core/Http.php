<?php
declare(strict_types=1);

namespace App\Core;

use App\Support\UrlGuard;

/**
 * 极简 HTTP 客户端：优先用 curl，没有 curl 时退回流上下文。
 * 只用于调用外部大模型接口，不做重定向（避免把密钥带到别的域名）。
 * 出站地址统一过 UrlGuard：模型通道的 Base URL 也不能指向服务器本机或内网。
 */
final class Http
{
    /**
     * @param array<string, string> $headers
     * @return array{status:int, body:string, error:?string, duration_ms:int}
     */
    public static function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        int $timeout = 90
    ): array {
        $started = microtime(true);
        $method = strtoupper($method);

        // 模型通道允许 http（自建网关常见），但内网、回环、保留地址一律拦；解析出的 IP 用来钉死连接
        try {
            $checked = UrlGuard::assert($url, true);
        } catch (ApiException $e) {
            return [
                'status' => 0,
                'body' => '',
                'error' => $e->getMessage(),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ];
        }

        if (function_exists('curl_init')) {
            $ch = curl_init();
            $flat = [];
            foreach ($headers as $name => $value) {
                $flat[] = $name . ': ' . $value;
            }
            $options = [
                CURLOPT_URL => $url,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_HTTPHEADER => $flat,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_RESOLVE => UrlGuard::resolveEntries($checked),
            ];
            if ($body !== null) {
                $options[CURLOPT_POSTFIELDS] = $body;
            }
            curl_setopt_array($ch, $options);
            $raw = curl_exec($ch);
            $errno = curl_errno($ch);
            $error = $errno === 0 ? null : (curl_error($ch) ?: ('curl 错误 ' . $errno));
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            return [
                'status' => $status,
                'body' => is_string($raw) ? $raw : '',
                'error' => $error,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ];
        }

        $flat = '';
        foreach ($headers as $name => $value) {
            $flat .= $name . ': ' . $value . "\r\n";
        }
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => $flat,
                'content' => $body ?? '',
                'timeout' => $timeout,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }

        return [
            'status' => $status,
            'body' => is_string($raw) ? $raw : '',
            'error' => is_string($raw) ? null : '无法连接对方服务器（没有 curl 扩展）',
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }
}
