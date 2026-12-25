<?php
declare(strict_types=1);

namespace App\Core;

final class Auth
{
    /** 本请求内缓存的当前用户，避免每个接口都查一次库。 */
    private static ?array $cached = null;

    /**
     * 开放接口（API Key）的「代班身份」：没有会话，但要有操作人，
     * 幂等键要按人隔离、操作日志要能落到具体的人头上。
     */
    private static ?array $external = null;

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        session_name((string) Config::get('session_name', 'paiqiben_sid'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function userId(): ?int
    {
        if (self::$external !== null) {
            return self::$external['id'];
        }
        $id = $_SESSION['user_id'] ?? null;
        return is_int($id) ? $id : (is_numeric($id) ? (int) $id : null);
    }

    /**
     * 给无会话的开放接口设置操作人。userId 可以是 null（Key 的创建人已不在库里），
     * 这时操作日志只记 Key 名字，不写 user_id。
     */
    public static function setExternalActor(?int $userId, string $login, string $role = 'admin'): void
    {
        self::$external = [
            'id' => $userId,
            'login' => $login,
            'role' => $role === 'member' ? 'member' : 'admin',
            'status' => 'active',
            'display_name' => null,
        ];
        self::$cached = null;
    }

    public static function clearExternalActor(): void
    {
        self::$external = null;
        self::$cached = null;
    }

    /**
     * 当前登录用户（含角色与状态）。查不到、已停用、密码被改过都返回 null。
     * 老库还没有 role / status 列时按「管理员、正常」处理，迁移跑完自动生效。
     */
    public static function currentUser(): ?array
    {
        if (self::$external !== null) {
            return self::$external;
        }
        $id = self::userId();
        if ($id === null) {
            return null;
        }
        if (self::$cached !== null && (int) self::$cached['id'] === $id) {
            return self::$cached;
        }
        $pdo = Db::pdo();
        try {
            $stmt = $pdo->prepare('SELECT id, login, role, status, display_name, password_hash FROM users WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row === false) {
                return null;
            }
            $role = (string) ($row['role'] ?? 'admin');
            $status = (string) ($row['status'] ?? 'active');
            $user = [
                'id' => (int) $row['id'],
                'login' => (string) $row['login'],
                'role' => $role === 'member' ? 'member' : 'admin',
                'status' => $status === 'disabled' ? 'disabled' : 'active',
                'display_name' => $row['display_name'] !== null ? (string) $row['display_name'] : null,
            ];
        } catch (\PDOException $e) {
            $stmt = $pdo->prepare('SELECT id, login, password_hash FROM users WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row === false) {
                return null;
            }
            $user = [
                'id' => (int) $row['id'],
                'login' => (string) $row['login'],
                'role' => 'admin',
                'status' => 'active',
                'display_name' => null,
            ];
        }

        // 密码被改过（本人改的或管理员重置的）：旧会话一律作废
        $sig = $_SESSION['pwd_sig'] ?? null;
        if (is_string($sig) && $sig !== '' && !hash_equals($sig, self::passwordSig((string) $row['password_hash']))) {
            return null;
        }

        self::$cached = $user;
        return $user;
    }

    /** 密码指纹：只存在会话里，用来判断「这个会话是不是改密码之前登的」。 */
    private static function passwordSig(string $hash): string
    {
        return substr(hash('sha256', $hash), 0, 32);
    }

    public static function isAdmin(): bool
    {
        $user = self::currentUser();
        return $user === null || ($user['role'] ?? 'admin') === 'admin';
    }

    public static function requireUser(): int
    {
        $id = self::userId();
        if ($id === null) {
            throw ApiException::unauthorized();
        }
        $user = self::currentUser();
        if ($user === null) {
            // 用户被删掉了：会话立刻作废
            self::logout();
            throw ApiException::unauthorized();
        }
        if ($user['status'] !== 'active') {
            // 停用后会话立即失效
            self::logout();
            throw new ApiException(401, 'account_disabled', '这个账号已被停用，请联系管理员');
        }
        return $id;
    }

    /** 只允许管理员操作的接口用它。 */
    public static function requireAdmin(): int
    {
        $id = self::requireUser();
        if (!self::isAdmin()) {
            throw ApiException::forbidden('只有管理员可以操作这一项');
        }
        return $id;
    }

    public static function login(int $userId, string $login, string $passwordHash = ''): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        self::$cached = null;
        $_SESSION['user_id'] = $userId;
        $_SESSION['login'] = $login;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        if ($passwordHash !== '') {
            $_SESSION['pwd_sig'] = self::passwordSig($passwordHash);
        } else {
            unset($_SESSION['pwd_sig']);
        }
        unset($_SESSION['login_fail']);
    }

    /** 改完密码后刷新当前会话的指纹，免得把自己也踢下线。 */
    public static function refreshPasswordSig(string $passwordHash): void
    {
        self::$cached = null;
        if (session_status() === PHP_SESSION_ACTIVE && $passwordHash !== '') {
            $_SESSION['pwd_sig'] = self::passwordSig($passwordHash);
        }
    }

    public static function logout(): void
    {
        self::$cached = null;
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', (bool) $p['secure'], (bool) $p['httponly']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return (string) $_SESSION['csrf'];
    }

    public static function verifyCsrf(Request $request): void
    {
        $token = $request->header('x-csrf-token');
        $session = $_SESSION['csrf'] ?? '';
        if (!is_string($token) || $token === '' || !is_string($session) || $session === '' || !hash_equals($session, $token)) {
            throw ApiException::forbidden('安全令牌校验失败，请刷新页面后重试');
        }
    }

    /** 登录失败次数限制（按会话计，5 分钟内最多 8 次）。 */
    public static function checkLoginThrottle(): void
    {
        $fail = $_SESSION['login_fail'] ?? null;
        if (!is_array($fail)) {
            return;
        }
        $count = (int) ($fail['count'] ?? 0);
        $last = (int) ($fail['last'] ?? 0);
        if ($count >= 8 && (time() - $last) < 300) {
            throw new ApiException(429, 'too_many_attempts', '登录失败次数过多，请 5 分钟后再试');
        }
        if ((time() - $last) >= 300) {
            unset($_SESSION['login_fail']);
        }
    }

    public static function recordLoginFailure(): void
    {
        $fail = $_SESSION['login_fail'] ?? ['count' => 0, 'last' => 0];
        $fail['count'] = (int) ($fail['count'] ?? 0) + 1;
        $fail['last'] = time();
        $_SESSION['login_fail'] = $fail;
    }

    public static function clearLoginFailure(): void
    {
        unset($_SESSION['login_fail']);
    }
}
