<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Request;
use App\Services\AuditService;
use App\Services\WechatService;

/**
 * 微信扫码登录。
 *
 * - GET    /api/wechat/qr        取扫码地址（未登录也能调）
 * - GET    /api/wechat/callback  微信跳回来的地址：换身份、认人、跳回首页（不走 JSON）
 * - POST   /api/wechat/bind      扫码后没绑过：用账号密码登录一次完成绑定
 * - GET    /api/wechat/binding   当前账号的绑定情况
 * - DELETE /api/wechat/binding   解绑
 */
final class WechatController
{
    /** 待绑定资料在会话里最多留多久（秒）。 */
    private const PENDING_TTL = 600;

    public function qr(Request $request): array
    {
        $service = new WechatService();
        if (!$service->enabled()) {
            throw ApiException::unprocessable('还没有配置微信扫码登录：请在 .env 里填写 WECHAT_APPID 和 WECHAT_SECRET');
        }

        $mode = $request->queryParam('mode') === 'bind' ? 'bind' : 'login';
        if ($mode === 'bind' && Auth::userId() === null) {
            $mode = 'login';
        }

        $state = bin2hex(random_bytes(16));
        $_SESSION['wechat_state'] = $state;
        $_SESSION['wechat_state_at'] = time();
        $_SESSION['wechat_mode'] = $mode;

        return [
            'enabled' => true,
            'mode' => $mode,
            'url' => $service->authorizeUrl($state),
        ];
    }

    /** 微信回调：自己输出一个跳回首页的页面，然后结束请求。 */
    public function callback(Request $request): void
    {
        $service = new WechatService();

        $code = (string) ($request->queryParam('code') ?? '');
        $state = (string) ($request->queryParam('state') ?? '');
        $expected = (string) ($_SESSION['wechat_state'] ?? '');
        $issuedAt = (int) ($_SESSION['wechat_state_at'] ?? 0);
        unset($_SESSION['wechat_state'], $_SESSION['wechat_state_at']);

        if ($code === '' || $expected === '' || !hash_equals($expected, $state) || (time() - $issuedAt) > self::PENDING_TTL) {
            self::bounce('微信登录已过期或被取消，请重新扫码');
        }

        $mode = (string) ($_SESSION['wechat_mode'] ?? 'login');
        unset($_SESSION['wechat_mode']);

        try {
            $profile = $service->profile($code);
        } catch (ApiException $e) {
            self::bounce($e->getMessage());
        }

        // 已经登录着、是从设置页来绑定的：直接绑到当前账号
        $currentId = Auth::userId();
        if ($mode === 'bind' && $currentId !== null) {
            try {
                $service->bind($currentId, $profile);
            } catch (ApiException $e) {
                self::bounce($e->getMessage());
            }
            AuditService::log(
                'user.wechat_bind',
                'user',
                (string) $currentId,
                '绑定微信：' . (string) ($profile['nickname'] ?: $profile['openid']),
                null,
                ['wechat_nickname' => (string) $profile['nickname']]
            );
            self::bounce('微信绑定成功');
        }

        $binding = $service->findByOpenid((string) $profile['openid']);
        if ($binding !== null) {
            $user = $this->findUser((int) $binding['user_id']);
            if ($user === null || (string) ($user['status'] ?? 'active') === 'disabled') {
                self::bounce('这个微信绑定的账号已停用，请联系管理员');
            }

            Auth::login((int) $user['id'], (string) $user['login'], (string) $user['password_hash'], ['remember' => false]);
            $this->touchLastLogin((int) $user['id']);
            AuditService::log('user.login', 'user', (string) $user['id'], '微信扫码登录成功：' . (string) $user['login'], null, [
                'login' => (string) $user['login'],
                'method' => 'wechat',
            ]);
            self::bounce('');
        }

        // 没绑过：把微信资料记在会话里，让用户用账号密码登录一次完成绑定
        $_SESSION['wechat_pending'] = [
            'openid' => (string) $profile['openid'],
            'unionid' => $profile['unionid'],
            'nickname' => (string) $profile['nickname'],
            'avatar' => (string) $profile['avatar'],
            'expires' => time() + self::PENDING_TTL,
        ];
        self::bounce('', 'bind');
    }

    /** 扫码后没绑过：用账号密码登录一次，把这个微信绑到该账号上并直接登录。 */
    public function bind(Request $request): array
    {
        Auth::verifyCsrf($request);
        Auth::checkLoginThrottle();

        $pending = $_SESSION['wechat_pending'] ?? null;
        if (!is_array($pending) || (int) ($pending['expires'] ?? 0) < time()) {
            unset($_SESSION['wechat_pending']);
            throw ApiException::unprocessable('微信登录已过期，请重新扫码');
        }

        $login = $request->requireString('login', 64);
        $password = (string) $request->input('password', '');
        if ($password === '') {
            throw ApiException::unprocessable('请填写密码');
        }

        $user = $this->findUserByLogin($login);
        if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
            Auth::recordLoginFailure();
            AuditService::log(
                'user.login_failed',
                'user',
                $user === null ? '' : (string) $user['id'],
                '微信绑定失败（密码不对）：' . $login,
                null,
                ['login' => $login, 'reason' => 'bad_password', 'method' => 'wechat_bind']
            );
            throw new ApiException(401, 'invalid_credentials', '账号或密码不正确');
        }
        if ((string) ($user['status'] ?? 'active') === 'disabled') {
            Auth::recordLoginFailure();
            throw new ApiException(403, 'account_disabled', '这个账号已被停用，请联系管理员');
        }

        $userId = (int) $user['id'];
        (new WechatService())->bind($userId, $pending);
        unset($_SESSION['wechat_pending']);

        Auth::login($userId, (string) $user['login'], (string) $user['password_hash'], [
            'remember' => filter_var($request->input('remember', false), FILTER_VALIDATE_BOOLEAN),
        ]);
        Auth::clearLoginFailure();
        $this->touchLastLogin($userId);

        AuditService::log('user.wechat_bind', 'user', (string) $userId, '绑定微信并登录：' . $login, null, [
            'login' => $login,
            'wechat_nickname' => (string) ($pending['nickname'] ?? ''),
        ]);

        return (new SessionController())->state($request);
    }

    public function status(): array
    {
        $userId = Auth::requireUser();
        $service = new WechatService();
        $binding = $service->enabled() ? $service->findByUser($userId) : null;

        return [
            'enabled' => $service->enabled(),
            'bound' => $binding !== null,
            'nickname' => $binding === null ? '' : (string) $binding['nickname'],
            'avatar' => $binding === null ? '' : (string) $binding['avatar'],
            'bound_at' => $binding === null ? null : Clock::toBeijing((string) $binding['created_at']),
        ];
    }

    public function unbind(): array
    {
        $userId = Auth::requireUser();
        (new WechatService())->unbind($userId);
        AuditService::log('user.wechat_unbind', 'user', (string) $userId, '解绑微信');
        return ['ok' => true];
    }

    // ------------------------------------------------------------ 内部工具

    /** 输出一个跳回首页的页面（带提示就拼在地址上），然后结束请求。 */
    public static function bounce(string $message = '', string $flag = ''): void
    {
        $params = [];
        if ($message !== '') {
            $params['wechat_msg'] = $message;
        }
        if ($flag !== '') {
            $params['wechat'] = $flag;
        }
        $url = '/' . ($params !== [] ? ('?' . http_build_query($params)) : '');

        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
        }
        $safe = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $js = json_encode($url, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta http-equiv="refresh" content="0;url=' . $safe . '">'
            . '<title>正在返回排期本</title></head><body>'
            . '<p>正在返回排期本…</p>'
            . '<p><a href="' . $safe . '">点这里继续</a></p>'
            . '<script>window.location.replace(' . $js . ');</script>'
            . '</body></html>';
        exit;
    }

    /** @return array<string, mixed>|null */
    private function findUser(int $id): ?array
    {
        $pdo = Db::pdo();
        try {
            $stmt = $pdo->prepare('SELECT id, login, password_hash, role, status, display_name FROM users WHERE id = ?');
            $stmt->execute([$id]);
            $user = $stmt->fetch();
        } catch (\PDOException $e) {
            // 老库还没有 role / status 列
            $stmt = $pdo->prepare('SELECT id, login, password_hash FROM users WHERE id = ?');
            $stmt->execute([$id]);
            $user = $stmt->fetch();
            if ($user !== false) {
                $user['role'] = 'admin';
                $user['status'] = 'active';
                $user['display_name'] = null;
            }
        }
        return $user === false ? null : $user;
    }

    /** @return array<string, mixed>|null */
    private function findUserByLogin(string $login): ?array
    {
        $pdo = Db::pdo();
        try {
            $stmt = $pdo->prepare('SELECT id, login, password_hash, role, status, display_name FROM users WHERE login = ?');
            $stmt->execute([$login]);
            $user = $stmt->fetch();
        } catch (\PDOException $e) {
            $stmt = $pdo->prepare('SELECT id, login, password_hash FROM users WHERE login = ?');
            $stmt->execute([$login]);
            $user = $stmt->fetch();
            if ($user !== false) {
                $user['role'] = 'admin';
                $user['status'] = 'active';
                $user['display_name'] = null;
            }
        }
        return $user === false ? null : $user;
    }

    private function touchLastLogin(int $userId): void
    {
        try {
            Db::pdo()->prepare('UPDATE users SET last_login_at = ? WHERE id = ?')
                ->execute([Clock::utcNow(), $userId]);
        } catch (\Throwable $e) {
            // 记不上不影响登录
        }
    }
}
