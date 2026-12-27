<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Request;
use App\Services\Repo;

final class SessionController
{
    public function state(Request $request): array
    {
        $pdo = Db::pdo();
        $count = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $userId = Auth::userId();
        if ($userId === null) {
            return $this->guestState($count);
        }
        try {
            $stmt = $pdo->prepare('SELECT id, login, preferences_json, role, status, display_name FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $user = $stmt->fetch();
        } catch (\PDOException $e) {
            // 老库还没有 role / status 列：按老字段查，角色按管理员处理
            $stmt = $pdo->prepare('SELECT id, login, preferences_json FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $user = $stmt->fetch();
        }
        if ($user === false) {
            Auth::logout();
            return $this->guestState($count);
        }
        // 停用或密码被改过：这次请求就当没登录
        $current = Auth::currentUser();
        if ($current === null || $current['status'] !== 'active') {
            Auth::logout();
            return $this->guestState($count);
        }

        return [
            'authenticated' => true,
            'needs_setup' => false,
            'csrf_token' => Auth::csrfToken(),
            'user' => [
                'id' => (int) $user['id'],
                'login' => $user['login'],
                'role' => $current['role'],
                'display_name' => $current['display_name'],
            ],
            'preferences' => Repo::decodeJson($user['preferences_json']) ?: new \stdClass(),
            'session' => Auth::sessionFlags(),
            'wechat_login' => ['enabled' => (new \App\Services\WechatService())->enabled()],
            'wechat_pending' => $this->pendingWechat(),
            'today' => \App\Core\Clock::today(),
            'now_time' => \App\Core\Clock::nowTime(),
        ];
    }

    /** 没登录时也要告诉前端：能不能微信扫码、有没有等着绑定的微信。 */
    private function guestState(int $userCount): array
    {
        return [
            'authenticated' => false,
            'needs_setup' => $userCount === 0,
            'csrf_token' => Auth::csrfToken(),
            'session' => Auth::sessionFlags(),
            'wechat_login' => ['enabled' => (new \App\Services\WechatService())->enabled()],
            'wechat_pending' => $this->pendingWechat(),
            'today' => \App\Core\Clock::today(),
            'now_time' => \App\Core\Clock::nowTime(),
        ];
    }

    /** 扫码后还没绑定的微信资料（只给昵称和头像，openid 不出服务器）。 */
    private function pendingWechat(): ?array
    {
        $pending = $_SESSION['wechat_pending'] ?? null;
        if (!is_array($pending) || (int) ($pending['expires'] ?? 0) < time()) {
            unset($_SESSION['wechat_pending']);
            return null;
        }
        return [
            'nickname' => (string) ($pending['nickname'] ?? ''),
            'avatar' => (string) ($pending['avatar'] ?? ''),
        ];
    }

    public function login(Request $request): array
    {
        Auth::checkLoginThrottle();
        $login = $request->requireString('login', 64);
        $password = (string) $request->input('password', '');
        if ($password === '') {
            throw ApiException::unprocessable('请填写密码');
        }
        // 公共环境（网吧等公用电脑）优先：不记账号，浏览器一关就掉线
        $publicEnv = filter_var($request->input('public_env', false), FILTER_VALIDATE_BOOLEAN);
        $remember = !$publicEnv && filter_var($request->input('remember', false), FILTER_VALIDATE_BOOLEAN);

        $pdo = Db::pdo();
        try {
            $stmt = $pdo->prepare('SELECT id, login, password_hash, preferences_json, role, status, display_name FROM users WHERE login = ?');
            $stmt->execute([$login]);
            $user = $stmt->fetch();
        } catch (\PDOException $e) {
            // 老库还没有 role / status 列
            $stmt = $pdo->prepare('SELECT id, login, password_hash, preferences_json FROM users WHERE login = ?');
            $stmt->execute([$login]);
            $user = $stmt->fetch();
            if ($user !== false) {
                $user['role'] = 'admin';
                $user['status'] = 'active';
                $user['display_name'] = null;
            }
        }

        if ($user === false || !password_verify($password, (string) $user['password_hash'])) {
            Auth::recordLoginFailure();
            \App\Services\AuditService::log(
                'user.login_failed',
                'user',
                $user === false ? '' : (string) $user['id'],
                '登录失败（密码不对）：' . $login,
                null,
                ['login' => $login, 'reason' => 'bad_password']
            );
            throw new ApiException(401, 'invalid_credentials', '账号或密码不正确');
        }
        if ((string) ($user['status'] ?? 'active') === 'disabled') {
            Auth::recordLoginFailure();
            \App\Services\AuditService::log(
                'user.login_failed',
                'user',
                (string) $user['id'],
                '登录被拒（账号已停用）：' . $login,
                null,
                ['login' => $login, 'reason' => 'disabled']
            );
            throw new ApiException(403, 'account_disabled', '这个账号已被停用，请联系管理员');
        }

        Auth::login((int) $user['id'], (string) $user['login'], (string) $user['password_hash'], [
            'remember' => $remember,
            'public_env' => $publicEnv,
        ]);
        Auth::clearLoginFailure();

        // 最后登录时间只做记录，写不进去不影响登录
        try {
            $pdo->prepare('UPDATE users SET last_login_at = ? WHERE id = ?')
                ->execute([\App\Core\Clock::utcNow(), (int) $user['id']]);
        } catch (\Throwable $e) {
            // 忽略
        }

        $role = (string) ($user['role'] ?? 'admin') === 'member' ? 'member' : 'admin';
        // 登录成功也留痕：谁在什么时候进的系统，排查问题时用得上
        \App\Services\AuditService::log('user.login', 'user', (string) $user['id'], '登录成功：' . $login, null, [
            'login' => $login,
            'role' => $role,
            'remember' => $remember,
            'public_env' => $publicEnv,
        ]);
        return [
            'authenticated' => true,
            'csrf_token' => Auth::csrfToken(),
            'user' => [
                'id' => (int) $user['id'],
                'login' => $user['login'],
                'role' => $role,
                'display_name' => $user['display_name'] ?? null,
            ],
            'preferences' => Repo::decodeJson($user['preferences_json']) ?: new \stdClass(),
            'session' => Auth::sessionFlags(),
            'wechat_login' => ['enabled' => (new \App\Services\WechatService())->enabled()],
            'wechat_pending' => null,
            'today' => \App\Core\Clock::today(),
            'now_time' => \App\Core\Clock::nowTime(),
        ];
    }

    public function logout(): array
    {
        Auth::logout();
        return ['ok' => true];
    }

    /** 公共环境的心跳：页面还开着就定期报个到，浏览器一关没人报到就掉线。 */
    public function heartbeat(): array
    {
        Auth::requireUser();
        return ['ok' => true, 'session' => Auth::sessionFlags()];
    }

    /**
     * 公共环境的关页面信标：页面关闭时由浏览器发出（navigator.sendBeacon）。
     * 只记一个时间戳，不立刻踢人——刷新页面会马上取消，超过缓冲期才算真的走了。
     */
    public function beaconLogout(Request $request): array
    {
        $token = (string) $request->input('token', '');
        return ['ok' => true, 'closing' => Auth::markClosing($token)];
    }

    public function changePassword(Request $request): array
    {
        $userId = Auth::requireUser();
        $current = (string) $request->input('current_password', '');
        $next = (string) $request->input('new_password', '');
        if ($current === '') {
            throw ApiException::unprocessable('请填写当前密码');
        }
        if (mb_strlen($next) < 8) {
            throw ApiException::unprocessable('新密码至少 8 位');
        }
        if (mb_strlen($next) > 128) {
            throw ApiException::unprocessable('新密码不能超过 128 位');
        }

        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $hash = $stmt->fetchColumn();
        if ($hash === false || !password_verify($current, (string) $hash)) {
            throw ApiException::unprocessable('当前密码不正确');
        }

        $hash = password_hash($next, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?')
            ->execute([$hash, \App\Core\Clock::utcNow(), $userId]);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        // 自己的会话要跟着换指纹，否则下一个请求就把自己踢下线了；其他设备的旧会话照常作废
        Auth::refreshPasswordSig($hash);
        // 「七天免登录」同理：别的设备上的令牌全部作废，这个浏览器本来勾了就重新签一条
        $hadRemember = Auth::hasRememberCookie();
        Auth::revokeRememberTokens($userId);
        if ($hadRemember) {
            Auth::issueRememberToken($userId, $hash);
        }

        \App\Services\AuditService::log(
            'user.password',
            'user',
            (string) $userId,
            '修改自己的登录密码',
            ['password' => '****'],
            ['password' => '****']
        );

        return ['ok' => true, 'csrf_token' => Auth::csrfToken()];
    }

    public function savePreferences(Request $request): array
    {
        $userId = Auth::requireUser();
        $incoming = $request->input('preferences');
        if (!is_array($incoming)) {
            throw ApiException::unprocessable('参数 preferences 必须是对象');
        }

        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT preferences_json FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $current = Repo::decodeJson($stmt->fetchColumn() ?: null) ?: [];

        $allowed = ['compact', 'platform_filter', 'only_pending', 'last_tab', 'theme'];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $incoming)) {
                $current[$key] = $incoming[$key];
            }
        }

        // 主题只认三种取值，别的不合法值一律按浅色处理
        if (isset($current['theme']) && !in_array($current['theme'], ['light', 'dark', 'auto'], true)) {
            $current['theme'] = 'light';
        }

        $pdo->prepare('UPDATE users SET preferences_json = ?, updated_at = ? WHERE id = ?')
            ->execute([Repo::encodeJson($current), \App\Core\Clock::utcNow(), $userId]);

        return ['ok' => true, 'preferences' => $current];
    }
}
