<?php
declare(strict_types=1);

namespace App\Support;

use App\Core\ApiException;
use App\Core\Env;

/**
 * 出站地址守卫（防 SSRF）。
 *
 * 服务端会主动去请求三类地址：通知渠道的 Webhook、开放接口的 Webhook、大模型的 Base URL。
 * 这些地址都是管理员在界面上填的，如果只查「是不是 https 开头」，就等于给了别人一台
 * 内网探测器：能扫端口、能读云主机的元数据服务，还能从报错里看出域名解析结果。
 *
 * 这里统一把住五道关：
 *  1. 协议只收 https（调用方明确允许时才收 http）。
 *  2. 地址里不能带用户名密码。
 *  3. 主机是 IP 就直接查网段；是域名就先解析，解析出来的每个地址都要查。
 *  4. 内网、回环、链路本地、保留地址一律拒绝，包括 IPv4 映射的 IPv6。
 *  5. 拦掉 IP 的十进制 / 八进制 / 十六进制写法（2130706433、0x7f000001、127.1、0177.0.0.1）。
 *
 * 校验通过后返回解析出来的 IP，调用方用 CURLOPT_RESOLVE 把连接钉在这些 IP 上，
 * 这样即使对方域名第二次解析到内网地址（DNS 重绑定）也连不上。
 *
 * 自建转发、联调、本机大模型这类场景确实需要放行内网地址时，
 * 在服务器的 .env 里写 ALLOW_PRIVATE_OUTBOUND=1（只能在服务器上配，界面上改不了）。
 */
final class UrlGuard
{
    /** @var array<string, array<int, string>> 同一次请求里不用反复查 DNS */
    private static array $cache = [];

    /** 内网 / 回环 / 链路本地 / 保留：IPv4 */
    private const BLOCKED_V4 = [
        ['0.0.0.0', 8],
        ['10.0.0.0', 8],
        ['100.64.0.0', 10],
        ['127.0.0.0', 8],
        ['169.254.0.0', 16],
        ['172.16.0.0', 12],
        ['192.0.0.0', 24],
        ['192.0.2.0', 24],
        ['192.88.99.0', 24],
        ['192.168.0.0', 16],
        ['198.18.0.0', 15],
        ['198.51.100.0', 24],
        ['203.0.113.0', 24],
        ['224.0.0.0', 4],
        ['240.0.0.0', 4],
    ];

    /** 内网 / 回环 / 链路本地 / 保留：IPv6 */
    private const BLOCKED_V6 = [
        ['::', 128],
        ['::1', 128],
        ['fc00::', 7],
        ['fe80::', 10],
        ['ff00::', 8],
        ['64:ff9b::', 96],
        ['2002::', 16],
    ];

    /**
     * 完整校验：协议、形态、解析结果都要过。真发请求前用它。
     *
     * @return array{scheme:string, host:string, port:int, ips:array<int,string>}
     */
    public static function assert(string $url, bool $allowHttp = false): array
    {
        $shape = self::assertShape($url, $allowHttp);
        $host = $shape['host'];

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } else {
            $ips = self::resolve($host);
            if ($ips === []) {
                throw ApiException::unprocessable('这个域名解析不出来，请检查地址');
            }
        }

        if (!self::allowPrivate()) {
            foreach ($ips as $ip) {
                if (self::isBlockedIp($ip)) {
                    throw ApiException::unprocessable('这个地址指向服务器本机或内网，不能用');
                }
            }
        }

        return ['scheme' => $shape['scheme'], 'host' => $host, 'port' => $shape['port'], 'ips' => $ips];
    }

    /**
     * 只校验形态（保存时用）：协议、端口、有没有用户名密码、是不是数字写法的 IP、
     * IP 字面量是否落在内网网段。域名要等真发请求时才解析，
     * 免得保存时 DNS 抖一下就存不进去。
     *
     * @return array{scheme:string, host:string, port:int}
     */
    public static function assertShape(string $url, bool $allowHttp = false): array
    {
        $url = trim($url);
        if ($url === '') {
            throw ApiException::unprocessable('地址不能为空');
        }
        if (mb_strlen($url) > 500) {
            throw ApiException::unprocessable('地址超过 500 个字符');
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw ApiException::unprocessable('地址格式不对');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            throw ApiException::unprocessable('地址里没有域名');
        }

        // 服务器上明确写了 ALLOW_PRIVATE_OUTBOUND=1 时，才允许用 http 连本机回环地址
        // （自建转发、联调都是这个场景）；默认一律 https
        $privateOk = self::allowPrivate();
        $httpOk = $allowHttp || ($privateOk && self::isLoopbackHost($host));
        if ($scheme !== 'https' && !($scheme === 'http' && $httpOk)) {
            throw ApiException::unprocessable($httpOk ? '地址必须以 http:// 或 https:// 开头' : '地址必须以 https:// 开头');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw ApiException::unprocessable('地址里不能带用户名和密码');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            throw ApiException::unprocessable('端口号不对');
        }

        if (self::looksLikeObfuscatedIp($host)) {
            throw ApiException::unprocessable('地址里的主机写法不被支持，请写成正常的域名');
        }
        if (!$privateOk) {
            // localhost 不用查 DNS 就能断定是本机，保存时直接拦
            if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
                throw ApiException::unprocessable('这个地址指向服务器本机或内网，不能用');
            }
            if (filter_var($host, FILTER_VALIDATE_IP) !== false && self::isBlockedIp($host)) {
                throw ApiException::unprocessable('这个地址指向服务器本机或内网，不能用');
            }
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
    }

    /**
     * 只给主机名的场景（邮件服务器）：解析后拦内网。返回解析出来的地址。
     *
     * @return array<int, string>
     */
    public static function assertHost(string $host): array
    {
        $host = strtolower(trim($host, "[] \t\n\r"));
        if ($host === '') {
            throw ApiException::unprocessable('服务器地址不能为空');
        }
        if (self::looksLikeObfuscatedIp($host)) {
            throw ApiException::unprocessable('地址里的主机写法不被支持，请写成正常的域名');
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw ApiException::unprocessable('这个地址指向服务器本机或内网，不能用');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } else {
            $ips = self::resolve($host);
            if ($ips === []) {
                throw ApiException::unprocessable('这个域名解析不出来，请检查地址');
            }
        }
        if (!self::allowPrivate()) {
            foreach ($ips as $ip) {
                if (self::isBlockedIp($ip)) {
                    throw ApiException::unprocessable('这个地址指向服务器本机或内网，不能用');
                }
            }
        }
        return $ips;
    }

    /** 服务器上配了 ALLOW_PRIVATE_OUTBOUND=1 才放行内网地址（界面上改不了）。 */
    public static function allowPrivate(): bool
    {
        return Env::get('ALLOW_PRIVATE_OUTBOUND') === '1';
    }

    /**
     * curl 的 CURLOPT_RESOLVE 用：把连接钉在已经校验过的 IP 上。
     *
     * @param array{host:string, port:int, ips:array<int,string>} $checked
     * @return array<int, string>
     */
    public static function resolveEntries(array $checked): array
    {
        $out = [];
        foreach ($checked['ips'] as $ip) {
            $addr = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            $out[] = $checked['host'] . ':' . $checked['port'] . ':' . $addr;
        }
        return $out;
    }

    /** 是不是本机回环（127.0.0.0/8、::1、localhost）。 */
    private static function isLoopbackHost(string $host): bool
    {
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        return self::inRange($host, '127.0.0.0', 8) || self::inRange($host, '::1', 128);
    }

    /**
     * 数字 / 十六进制写法的 IP：2130706433、0x7f000001、127.1、0177.0.0.1。
     * 这些写法 parse_url 不会当 IP，curl 却会真的去连，必须单独拦。
     */
    private static function looksLikeObfuscatedIp(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        if (preg_match('/^[0-9.]+$/', $host) === 1) {
            return true;
        }
        if (preg_match('/^0[xX]/', $host) === 1) {
            return true;
        }
        $labels = explode('.', $host);
        $last = (string) end($labels);
        // 顶级域不可能是纯数字；最后一段是数字的多半是把 IP 写成了 127.1 这种形式
        return preg_match('/^[0-9]+$/', $last) === 1 || preg_match('/^0[xX][0-9a-fA-F.]*$/', $last) === 1;
    }

    /** @return array<int, string> */
    private static function resolve(string $host): array
    {
        if (isset(self::$cache[$host])) {
            return self::$cache[$host];
        }
        $ips = [];
        if (function_exists('gethostbynamel')) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                foreach ($v4 as $ip) {
                    if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                        $ips[] = $ip;
                    }
                }
            }
        }
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }
        if ($ips === []) {
            $one = @gethostbyname($host);
            if (is_string($one) && $one !== $host && filter_var($one, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $one;
            }
        }
        $ips = array_values(array_unique($ips));
        self::$cache[$host] = $ips;
        return $ips;
    }

    /** 这个地址是不是内网 / 回环 / 链路本地 / 保留地址。认不出来的地址一律当危险。 */
    public static function isBlockedIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }
        foreach (self::BLOCKED_V4 as [$net, $bits]) {
            if (self::inRange($ip, $net, $bits)) {
                return true;
            }
        }
        foreach (self::BLOCKED_V6 as [$net, $bits]) {
            if (self::inRange($ip, $net, $bits)) {
                return true;
            }
        }
        $packed = @inet_pton($ip);
        if (is_string($packed) && strlen($packed) === 16) {
            // ::ffff:a.b.c.d（IPv4 映射）和 ::a.b.c.d（IPv4 兼容）：后 4 字节就是一个 IPv4
            $v4Mapped = str_repeat("\0", 10) . "\xff\xff";
            $v4Compat = str_repeat("\0", 12);
            if (str_starts_with($packed, $v4Mapped) || str_starts_with($packed, $v4Compat)) {
                $inner = @inet_ntop(substr($packed, 12, 4));
                if (is_string($inner) && self::isBlockedIp($inner)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function inRange(string $ip, string $net, int $bits): bool
    {
        $a = @inet_pton($ip);
        $b = @inet_pton($net);
        if (!is_string($a) || !is_string($b) || strlen($a) !== strlen($b)) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        if ($bytes > 0 && substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }
}
