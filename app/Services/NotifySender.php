<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Support\UrlGuard;
use RuntimeException;

/**
 * 推送发送器：企微群机器人、飞书群机器人、邮件（SMTP）。
 *
 * 每个方法都返回 ['ok' => bool, 'message' => string]，失败时 message 是能直接给人看的原因，
 * 渠道测试按钮和推送记录共用。
 */
final class NotifySender
{
    private const HTTP_TIMEOUT = 8;

    /** @return array{ok:bool, message:string} */
    public static function send(string $type, array $config, string $title, string $body): array
    {
        try {
            switch ($type) {
                case 'wecom':
                    return self::sendWecom($config, $title, $body);
                case 'feishu':
                    return self::sendFeishu($config, $title, $body);
                case 'email':
                    return self::sendEmail($config, $title, $body);
                default:
                    return ['ok' => false, 'message' => '不支持的渠道类型：' . $type];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage() ?: '发送失败'];
        }
    }

    // ------------------------------------------------------------ 企微

    private static function sendWecom(array $config, string $title, string $body): array
    {
        $url = trim((string) ($config['url'] ?? ''));
        if ($url === '') {
            return ['ok' => false, 'message' => '还没有填 Webhook 地址'];
        }
        $content = '**' . $title . "**\n" . $body;
        $res = self::postJson($url, [
            'msgtype' => 'markdown',
            'markdown' => ['content' => $content],
        ]);
        if (!$res['ok']) {
            return $res;
        }
        $json = json_decode($res['body'], true);
        $code = is_array($json) ? (int) ($json['errcode'] ?? -1) : -1;
        if ($code !== 0) {
            return ['ok' => false, 'message' => '企微返回：' . (is_array($json) ? (string) ($json['errmsg'] ?? '未知错误') : '响应不是 JSON')];
        }
        return ['ok' => true, 'message' => '已推送到企微群'];
    }

    // ------------------------------------------------------------ 飞书

    private static function sendFeishu(array $config, string $title, string $body): array
    {
        $url = trim((string) ($config['url'] ?? ''));
        if ($url === '') {
            return ['ok' => false, 'message' => '还没有填 Webhook 地址'];
        }
        $res = self::postJson($url, [
            'msg_type' => 'text',
            'content' => ['text' => $title . "\n" . $body],
        ]);
        if (!$res['ok']) {
            return $res;
        }
        $json = json_decode($res['body'], true);
        if (!is_array($json)) {
            return ['ok' => false, 'message' => '飞书返回的不是 JSON'];
        }
        $code = $json['code'] ?? $json['StatusCode'] ?? -1;
        if ((int) $code !== 0) {
            $msg = (string) ($json['msg'] ?? $json['StatusMessage'] ?? '未知错误');
            return ['ok' => false, 'message' => '飞书返回：' . $msg];
        }
        return ['ok' => true, 'message' => '已推送到飞书群'];
    }

    // ------------------------------------------------------------ 邮件

    private static function sendEmail(array $config, string $title, string $body): array
    {
        $host = trim((string) ($config['host'] ?? ''));
        $from = trim((string) ($config['from'] ?? ''));
        $to = trim((string) ($config['to'] ?? ''));
        if ($host === '' || $from === '' || $to === '') {
            return ['ok' => false, 'message' => 'SMTP 服务器、发件人、收件人都要填'];
        }
        $port = (int) ($config['port'] ?? 465);
        if ($port < 1 || $port > 65535) {
            return ['ok' => false, 'message' => '端口号不对'];
        }
        $security = (string) ($config['security'] ?? 'ssl');
        $username = (string) ($config['username'] ?? '');
        $password = (string) ($config['password'] ?? '');

        // 邮件服务器同样是管理员填的地址：不能指向服务器本机或内网（防 SSRF）
        try {
            UrlGuard::assertHost($host);
        } catch (ApiException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        $transport = $security === 'ssl' ? 'ssl://' . $host . ':' . $port : 'tcp://' . $host . ':' . $port;
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($transport, $errno, $errstr, 5);
        if ($fp === false) {
            // 连接错误的原文会带内网 IP、端口、解析结果，不回显
            return ['ok' => false, 'message' => '连不上 SMTP 服务器，请检查地址和端口'];
        }
        stream_set_timeout($fp, 5);

        try {
            self::expect($fp, '', [220]);
            $ehlo = self::expect($fp, 'EHLO paiqiben', [250]);
            if ($security === 'tls') {
                if (!str_contains(strtoupper($ehlo), 'STARTTLS')) {
                    throw new RuntimeException('这台 SMTP 服务器不支持 STARTTLS，把加密方式改成「SSL」或「不加密」再试');
                }
                self::expect($fp, 'STARTTLS', [220]);
                if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('STARTTLS 握手失败');
                }
                self::expect($fp, 'EHLO paiqiben', [250]);
            }
            if ($username !== '') {
                self::expect($fp, 'AUTH LOGIN', [334]);
                self::expect($fp, base64_encode($username), [334]);
                self::expect($fp, base64_encode($password), [235]);
            }

            $recipients = [];
            foreach (preg_split('/[,;，；\s]+/u', $to) ?: [] as $addr) {
                $addr = trim($addr);
                if ($addr !== '') {
                    $recipients[] = $addr;
                }
            }
            if ($recipients === []) {
                throw new RuntimeException('收件人不能为空');
            }

            self::expect($fp, 'MAIL FROM:<' . $from . '>', [250]);
            foreach ($recipients as $addr) {
                self::expect($fp, 'RCPT TO:<' . $addr . '>', [250, 251]);
            }
            self::expect($fp, 'DATA', [354]);

            $headers = [
                'From: ' . $from,
                'To: ' . implode(', ', $recipients),
                'Subject: ' . self::encodeHeader($title),
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
                'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            ];
            $lines = preg_split('/\r\n|\r|\n/', $body) ?: [];
            $safe = [];
            foreach ($lines as $line) {
                // 以点开头的行要补一个点，不然会被当成邮件结束
                $safe[] = str_starts_with($line, '.') ? '.' . $line : $line;
            }
            $payload = implode("\r\n", $headers) . "\r\n\r\n" . implode("\r\n", $safe) . "\r\n.\r\n";
            fwrite($fp, $payload);
            self::expect($fp, '', [250]);
            @fwrite($fp, "QUIT\r\n");
            fclose($fp);
            return ['ok' => true, 'message' => '邮件已发给 ' . implode('、', $recipients)];
        } catch (\Throwable $e) {
            @fclose($fp);
            return ['ok' => false, 'message' => $e->getMessage() ?: '邮件发送失败'];
        }
    }

    /** 读一行响应（支持多行），并核对状态码。 */
    private static function expect($fp, string $command, array $codes): string
    {
        if ($command !== '') {
            fwrite($fp, $command . "\r\n");
        }
        $response = '';
        while (($line = fgets($fp, 515)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        if ($response === '') {
            throw new RuntimeException('SMTP 服务器没有响应（可能是超时或被断开）');
        }
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $codes, true)) {
            $first = trim(explode("\n", $response)[0]);
            throw new RuntimeException('SMTP 返回 ' . $first);
        }
        return $response;
    }

    private static function encodeHeader(string $text): string
    {
        return '=?UTF-8?B?' . base64_encode($text) . '?=';
    }

    /**
     * curl 的报错原文会带 IP、端口、内网主机名，不能原样回给浏览器；只翻成人话。
     */
    private static function friendlyError(string $raw): string
    {
        $low = strtolower($raw);
        if (str_contains($low, 'timed out') || str_contains($low, 'timeout')) {
            return '对方长时间没有响应';
        }
        if (str_contains($low, 'resolve host') || str_contains($low, 'could not resolve')) {
            return '域名解析不出来';
        }
        if (str_contains($low, 'certificate') || str_contains($low, 'ssl')) {
            return '对方的 https 证书有问题';
        }
        return '连不上对方服务器';
    }

    // ------------------------------------------------------------ HTTP

    /** @return array{ok:bool, message?:string, body?:string} */
    private static function postJson(string $url, array $payload): array
    {
        // 地址守卫：协议、主机形态、内网网段都要过，解析出的 IP 用来把连接钉死（防 DNS 重绑定）
        try {
            $checked = UrlGuard::assert($url);
        } catch (ApiException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => self::HTTP_TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_FOLLOWLOCATION => false,
                // 连接钉在已经校验过的 IP 上，对方域名中途改解析也连不到内网
                CURLOPT_RESOLVE => UrlGuard::resolveEntries($checked),
            ]);
            $body = curl_exec($ch);
            $err = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($body === false) {
                return ['ok' => false, 'message' => '请求失败：' . self::friendlyError($err)];
            }
            if ($status < 200 || $status >= 300) {
                return ['ok' => false, 'message' => '对方返回 HTTP ' . $status];
            }
            return ['ok' => true, 'body' => (string) $body];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $json,
                'timeout' => self::HTTP_TIMEOUT,
                'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => true],
        ]);
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            return ['ok' => false, 'message' => '请求失败：网络错误'];
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m)) {
                $status = (int) $m[1];
            }
        }
        if ($status !== 0 && ($status < 200 || $status >= 300)) {
            return ['ok' => false, 'message' => '对方返回 HTTP ' . $status];
        }
        return ['ok' => true, 'body' => (string) $body];
    }
}
