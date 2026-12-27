<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Db;
use App\Core\Http;
use App\Core\Schema;

/**
 * 微信扫码登录（微信开放平台 · 网站应用）。
 *
 * 流程：前端拿授权地址 → 微信出二维码 → 用户扫码确认 → 微信跳回 /api/wechat/callback?code=…
 * → 这里用 code 换 openid → 查 wechat_bindings 认人。
 *
 * 没绑过的微信号不能直接进系统：回调把微信资料暂存在会话里，
 * 用户必须再用账号密码登录一次完成绑定（一个微信号只能绑一个账号）。
 *
 * 需要在 .env 里配 WECHAT_APPID / WECHAT_SECRET；没配就不启用，登录页不显示扫码按钮。
 */
final class WechatService
{
    public function appId(): string
    {
        return trim((string) Config::get('wechat_appid', ''));
    }

    public function secret(): string
    {
        return trim((string) Config::get('wechat_secret', ''));
    }

    public function enabled(): bool
    {
        if (!Config::get('wechat_login_enabled', true)) {
            return false;
        }
        return $this->appId() !== '' && $this->secret() !== '';
    }

    /** 回调地址：默认按当前站点拼，也可以用 WECHAT_REDIRECT_URI 写死。 */
    public function redirectUri(): string
    {
        $configured = trim((string) Config::get('wechat_redirect', ''));
        if ($configured !== '') {
            return $configured;
        }

        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            throw ApiException::unprocessable('认不出当前站点地址，请在 .env 里配置 WECHAT_REDIRECT_URI');
        }
        return ($https ? 'https' : 'http') . '://' . $host . '/api/wechat/callback';
    }

    /** 微信扫码页地址。 */
    public function authorizeUrl(string $state): string
    {
        return 'https://open.weixin.qq.com/connect/qrconnect'
            . '?appid=' . rawurlencode($this->appId())
            . '&redirect_uri=' . rawurlencode($this->redirectUri())
            . '&response_type=code'
            . '&scope=snsapi_login'
            . '&state=' . rawurlencode($state)
            . '#wechat_redirect';
    }

    /**
     * 用 code 换微信身份：openid 必填，unionid / 昵称 / 头像拿不到也不影响登录。
     *
     * @return array{openid:string, unionid:?string, nickname:string, avatar:string}
     */
    public function profile(string $code): array
    {
        $token = $this->call(
            'https://api.weixin.qq.com/sns/oauth2/access_token'
                . '?appid=' . rawurlencode($this->appId())
                . '&secret=' . rawurlencode($this->secret())
                . '&code=' . rawurlencode($code)
                . '&grant_type=authorization_code',
            '换取微信登录凭证失败'
        );

        $accessToken = (string) ($token['access_token'] ?? '');
        $openid = (string) ($token['openid'] ?? '');
        if ($accessToken === '' || $openid === '') {
            throw new ApiException(502, 'wechat_bad_response', '微信没有返回登录凭证，请重新扫码');
        }

        $profile = [
            'openid' => $openid,
            'unionid' => isset($token['unionid']) && $token['unionid'] !== '' ? (string) $token['unionid'] : null,
            'nickname' => '',
            'avatar' => '',
        ];

        // 昵称和头像只是展示用：用户没授权或者接口抽风，都不该拦住登录
        try {
            $info = $this->call(
                'https://api.weixin.qq.com/sns/userinfo'
                    . '?access_token=' . rawurlencode($accessToken)
                    . '&openid=' . rawurlencode($openid)
                    . '&lang=zh_CN',
                '读取微信资料失败'
            );
            $profile['nickname'] = mb_substr((string) ($info['nickname'] ?? ''), 0, 64);
            $profile['avatar'] = mb_substr((string) ($info['headimgurl'] ?? ''), 0, 255);
        } catch (\Throwable $e) {
            // 忽略：资料拿不到不影响认人
        }

        return $profile;
    }

    /** @return array<string, mixed> */
    private function call(string $url, string $failMessage): array
    {
        $res = Http::request('GET', $url, [], null, 15);
        if ($res['status'] !== 200 || $res['body'] === '') {
            $reason = $res['error'] ?? ('HTTP ' . $res['status']);
            throw new ApiException(502, 'wechat_unreachable', $failMessage . '（' . $reason . '）');
        }

        $data = json_decode($res['body'], true);
        if (!is_array($data)) {
            throw new ApiException(502, 'wechat_bad_response', $failMessage . '（返回内容不是 JSON）');
        }
        if (isset($data['errcode']) && (int) $data['errcode'] !== 0) {
            throw new ApiException(
                400,
                'wechat_error',
                '微信返回错误：' . (string) ($data['errmsg'] ?? $data['errcode'])
            );
        }
        return $data;
    }

    // ------------------------------------------------------------ 绑定关系

    private function requireTables(): \PDO
    {
        if (!Schema::ensureAuthTables()) {
            throw ApiException::unprocessable(
                '微信绑定数据表还没建好：请在 phpMyAdmin 里执行 database/migrations/012_login_wechat.sql'
            );
        }
        return Db::pdo();
    }

    public function findByOpenid(string $openid): ?array
    {
        $pdo = $this->requireTables();
        $stmt = $pdo->prepare('SELECT id, user_id, openid, unionid, nickname, avatar, created_at FROM wechat_bindings WHERE openid = ? LIMIT 1');
        $stmt->execute([$openid]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function findByUser(int $userId): ?array
    {
        $pdo = $this->requireTables();
        $stmt = $pdo->prepare('SELECT id, user_id, openid, unionid, nickname, avatar, created_at FROM wechat_bindings WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * 绑定：一个账号只绑一个微信，一个微信也只绑一个账号。
     * 重复绑定不覆盖，直接告诉用户先去解绑，免得有人把别人的账号顶掉。
     */
    public function bind(int $userId, array $profile): void
    {
        $openid = trim((string) ($profile['openid'] ?? ''));
        if ($openid === '') {
            throw ApiException::unprocessable('微信身份不完整，请重新扫码');
        }

        $pdo = $this->requireTables();

        $stmt = $pdo->prepare('SELECT user_id FROM wechat_bindings WHERE openid = ? LIMIT 1');
        $stmt->execute([$openid]);
        $owner = $stmt->fetchColumn();
        if ($owner !== false && (int) $owner !== $userId) {
            throw ApiException::conflict('这个微信已经绑定过另一个账号，请先用那个账号登录后解绑');
        }

        $stmt = $pdo->prepare('SELECT openid FROM wechat_bindings WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        if ($stmt->fetchColumn() !== false) {
            throw ApiException::conflict('当前账号已经绑定过微信，要换请先解绑');
        }

        $now = Clock::utcNow();
        $unionid = isset($profile['unionid']) && $profile['unionid'] !== '' ? (string) $profile['unionid'] : null;
        $pdo->prepare(
            'INSERT INTO wechat_bindings (user_id, openid, unionid, nickname, avatar, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $userId,
            $openid,
            $unionid,
            mb_substr((string) ($profile['nickname'] ?? ''), 0, 64),
            mb_substr((string) ($profile['avatar'] ?? ''), 0, 255),
            $now,
            $now,
        ]);
    }

    public function unbind(int $userId): void
    {
        $pdo = $this->requireTables();
        $pdo->prepare('DELETE FROM wechat_bindings WHERE user_id = ?')->execute([$userId]);
    }
}
