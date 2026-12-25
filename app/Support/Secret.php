<?php
declare(strict_types=1);

namespace App\Support;

use App\Core\Config;
use RuntimeException;

/**
 * 渠道凭据的加密与掩码。
 *
 * Webhook 地址、邮箱密码都属于凭据：落库前加密，接口只回显掩码，备份导出整表排除。
 * 密钥优先用 .env 里的 APP_KEY；没配就按数据库凭据派生，换库改密码后旧密文解不开，
 * 届时重新填一次渠道即可。
 */
final class Secret
{
    private const CIPHER = 'AES-256-CBC';

    private static function key(): string
    {
        $appKey = (string) Config::get('app_key', '');
        if ($appKey !== '') {
            return hash('sha256', $appKey, true);
        }
        $db = Config::get('db', []);
        return hash('sha256', implode('|', [
            'paiqiben-notify',
            (string) ($db['name'] ?? ''),
            (string) ($db['user'] ?? ''),
            (string) ($db['pass'] ?? ''),
        ]), true);
    }

    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $iv = random_bytes(16);
        $raw = openssl_encrypt($plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv);
        if ($raw === false) {
            throw new RuntimeException('渠道配置加密失败');
        }
        return 'v1:' . base64_encode($iv . $raw);
    }

    /** 解不开就当没有：让渠道测试给出明确报错，而不是把页面弄崩。 */
    public static function decrypt(?string $stored): string
    {
        if ($stored === null || $stored === '') {
            return '';
        }
        if (!str_starts_with($stored, 'v1:')) {
            return '';
        }
        $bin = base64_decode(substr($stored, 3), true);
        if ($bin === false || strlen($bin) <= 16) {
            return '';
        }
        $plain = openssl_decrypt(substr($bin, 16), self::CIPHER, self::key(), OPENSSL_RAW_DATA, substr($bin, 0, 16));
        return $plain === false ? '' : $plain;
    }

    /** Webhook：只露域名和路径，查询串里的 key 全部盖掉。 */
    public static function maskUrl(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return self::mask($url);
        }
        $base = (string) ($parts['scheme'] ?? 'https') . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . (string) ($parts['path'] ?? '');
        return isset($parts['query']) ? $base . '?****' : $base;
    }

    /** 密码类：只露最后几位。 */
    public static function mask(string $value, int $keep = 3): string
    {
        $len = mb_strlen($value);
        if ($len === 0) {
            return '';
        }
        if ($len <= $keep) {
            return str_repeat('*', $len);
        }
        return str_repeat('*', 8) . mb_substr($value, -$keep);
    }
}
