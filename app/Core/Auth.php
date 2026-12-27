<?php
declare(strict_types=1);

namespace App\Core;

final class Auth
{
    /** 七天免登录：令牌有效期（天）。 */
    public const REMEMBER_DAYS = 7;

    /** 公共环境：多久没有任何请求就当人已经走了（秒）。页面每 15 秒发一次心跳，正常不会触发。 */
    public const PUBLIC_IDLE_SECONDS = 600;

    /**
     * 公共环境：页面关闭后留多久给「只是刷新页面 / 还有别的标签页在用」反悔（秒）。
     * 页面每 15 秒发一次心跳，所以开着别的标签页时一定会有人回来取消；超过这个时间才算真的走了。
     */
    public const PUBLIC_GRACE_SECONDS = 45;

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

        session_name((string) Config::get('session_name', 'paiqiben_sid'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        // 公共环境的会话：先看人是不是已经走了（关浏览器、长时间没人操作）
        $publicEnv = !empty($_SESSION['public_env']);
        if ($publicEnv) {
            self::applyPublicEnvPolicy();
        }
        // 会话没了但浏览器里还留着「七天免登录」令牌：自动把人接回来
        if (!$publicEnv && empty($_SESSION['user_id'])) {
            self::restoreFromRememberCookie();
        }
    }

    /**
     * 长耗时接口用：先把会话写回并放开锁。
     * 不放开的话，模型还在思考时这个浏览器发出的其它请求会一直排队，页面像卡死。
     * 放开之后 $_SESSION 仍可读，只是不能再写。
     */
    public static function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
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

    /** 密码指纹：只存在会话和免登录令牌里，用来判断「这个登录是不是改密码之前登的」。 */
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
            // 停用后会话立即失效，免登录令牌也一起作废
            self::revokeRememberTokens($id);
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

    /**
     * 登录成功时统一走这里。
     *
     * $options：
     * - remember      勾了「七天免登录」：签发一条 7 天有效的令牌
     * - public_env    公共环境（网吧等）：不签令牌、浏览器一关就掉线
     * - keep_remember 续期场景：别动浏览器里已有的免登录令牌
     */
    public static function login(int $userId, string $login, string $passwordHash = '', array $options = []): void
    {
        $publicEnv = !empty($options['public_env']);
        $remember = !$publicEnv && !empty($options['remember']);
        $keep = !$publicEnv && !empty($options['keep_remember']);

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

        if ($publicEnv) {
            $_SESSION['public_env'] = 1;
            $_SESSION['last_seen'] = time();
            $_SESSION['beacon_token'] = bin2hex(random_bytes(16));
            unset($_SESSION['closing_at']);
        } else {
            unset($_SESSION['public_env'], $_SESSION['last_seen'], $_SESSION['beacon_token'], $_SESSION['closing_at']);
        }

        if ($remember) {
            self::issueRememberToken($userId, $passwordHash);
        } elseif (!$keep) {
            // 这次没勾免登录：这个浏览器里旧的令牌要清掉，免得下次莫名自动登录
            self::clearRememberCookie(true);
        }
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
        // 退出登录：这个浏览器的免登录令牌也要一起作废
        self::clearRememberCookie(true);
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

    // ------------------------------------------------------------ 公共环境（网吧等公用电脑）

    public static function isPublicEnv(): bool
    {
        return !empty($_SESSION['public_env']);
    }

    /** 给前端看的会话标记：公共环境、关页面用的信标、是否勾了免登录。 */
    public static function sessionFlags(): array
    {
        return [
            'public_env' => !empty($_SESSION['public_env']),
            'beacon_token' => !empty($_SESSION['public_env']) ? (string) ($_SESSION['beacon_token'] ?? '') : '',
            'remember' => isset($_COOKIE[self::rememberCookieName()]),
        ];
    }

    /**
     * 公共环境的掉线规则，每次请求都过一遍：
     * - 页面关闭时前端会发一个信标，这里记下时间；超过缓冲期还没人回来，就算掉线；
     *   只是按了刷新的话，缓冲期内马上会有新请求进来，把这个标记取消。
     * - 浏览器被强杀、页面卡死这类收不到信标的情况：靠「多久没有任何请求」兜底。
     */
    private static function applyPublicEnvPolicy(): void
    {
        $now = time();

        $closing = $_SESSION['closing_at'] ?? null;
        if (is_numeric($closing)) {
            if ($now - (int) $closing > self::PUBLIC_GRACE_SECONDS) {
                self::logout();
                return;
            }
            unset($_SESSION['closing_at']);
        }

        $last = $_SESSION['last_seen'] ?? null;
        if (is_numeric($last) && $now - (int) $last > self::PUBLIC_IDLE_SECONDS) {
            self::logout();
            return;
        }

        $_SESSION['last_seen'] = $now;
    }

    /** 页面关闭信标：只在公共环境会话里生效，令牌不对就当没收到。 */
    public static function markClosing(string $token): bool
    {
        if (empty($_SESSION['public_env']) || empty($_SESSION['user_id'])) {
            return false;
        }
        $expected = (string) ($_SESSION['beacon_token'] ?? '');
        if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
            return false;
        }
        $_SESSION['closing_at'] = time();
        return true;
    }

    // ------------------------------------------------------------ 七天免登录

    private static function rememberCookieName(): string
    {
        return (string) Config::get('remember_cookie', 'pqb_remember');
    }

    public static function hasRememberCookie(): bool
    {
        $raw = $_COOKIE[self::rememberCookieName()] ?? '';
        return is_string($raw) && $raw !== '';
    }

    /**
     * 签发一条新的免登录令牌，并把 Cookie 写进浏览器。
     * 表没建好、数据库抽风都只返回 false：免登录失败不能影响这一次正常登录。
     */
    public static function issueRememberToken(int $userId, string $passwordHash): bool
    {
        try {
            if (!Schema::ensureAuthTables()) {
                return false;
            }
            $pdo = Db::pdo();
            $selector = bin2hex(random_bytes(16));
            $validator = bin2hex(random_bytes(32));
            $now = Clock::utcNow();
            $expires = gmdate('Y-m-d H:i:s', time() + self::REMEMBER_DAYS * 86400);

            // 顺手清掉已经过期的；同一个浏览器里的旧令牌也先清掉，别越攒越多
            $pdo->prepare('DELETE FROM remember_tokens WHERE expires_at < ?')->execute([$now]);
            self::deleteRememberRowByCookie();

            $pdo->prepare(
                'INSERT INTO remember_tokens
                 (user_id, selector, validator_hash, pwd_sig, expires_at, created_at, last_used_at, user_agent, ip)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $userId,
                $selector,
                hash('sha256', $validator),
                $passwordHash !== '' ? self::passwordSig($passwordHash) : '',
                $expires,
                $now,
                $now,
                mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            ]);

            self::setRememberCookie($selector . ':' . $validator, self::REMEMBER_DAYS * 86400);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 作废某个用户在所有设备上的免登录令牌（改密码、停用账号时用）。 */
    public static function revokeRememberTokens(int $userId): void
    {
        try {
            Db::pdo()->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$userId]);
        } catch (\Throwable $e) {
            // 表还没建好或数据库异常：没有令牌可删，不影响主流程
        }
    }

    private static function restoreFromRememberCookie(): void
    {
        $raw = $_COOKIE[self::rememberCookieName()] ?? '';
        if (!is_string($raw) || $raw === '') {
            return;
        }
        if (!preg_match('/^([a-f0-9]{32}):([a-f0-9]{64})$/', $raw, $m)) {
            self::clearRememberCookie(true);
            return;
        }
        [, $selector, $validator] = $m;

        try {
            if (!Schema::ensureAuthTables()) {
                return;
            }
            $pdo = Db::pdo();
            $stmt = $pdo->prepare(
                'SELECT id, user_id, validator_hash, pwd_sig, expires_at FROM remember_tokens WHERE selector = ? LIMIT 1'
            );
            $stmt->execute([$selector]);
            $row = $stmt->fetch();
        } catch (\Throwable $e) {
            return; // 查不了就当没勾过，让用户正常登录
        }

        if ($row === false || !hash_equals((string) $row['validator_hash'], hash('sha256', $validator))) {
            self::clearRememberCookie(true);
            return;
        }

        $expiresAt = strtotime((string) $row['expires_at'] . ' UTC');
        if ($expiresAt === false || $expiresAt < time()) {
            self::clearRememberCookie(true);
            return;
        }

        try {
            $stmt = $pdo->prepare('SELECT id, login, password_hash, role, status FROM users WHERE id = ?');
            $stmt->execute([(int) $row['user_id']]);
            $user = $stmt->fetch();
        } catch (\PDOException $e) {
            $stmt = $pdo->prepare('SELECT id, login, password_hash FROM users WHERE id = ?');
            $stmt->execute([(int) $row['user_id']]);
            $user = $stmt->fetch();
            if ($user !== false) {
                $user['status'] = 'active';
            }
        }

        if ($user === false || (string) ($user['status'] ?? 'active') === 'disabled') {
            self::clearRememberCookie(true);
            return;
        }

        $sig = (string) ($row['pwd_sig'] ?? '');
        if ($sig !== '' && !hash_equals($sig, self::passwordSig((string) $user['password_hash']))) {
            // 密码改过了：这条令牌是改之前签的，作废
            self::clearRememberCookie(true);
            return;
        }

        // 令牌还是同一条，只把有效期往后推（滑动续期），不换新的，避免并发请求互相把对方踢掉
        try {
            $pdo->prepare('UPDATE remember_tokens SET expires_at = ?, last_used_at = ? WHERE id = ?')
                ->execute([gmdate('Y-m-d H:i:s', time() + self::REMEMBER_DAYS * 86400), Clock::utcNow(), (int) $row['id']]);
        } catch (\Throwable $e) {
            // 续期写不进去不影响这次登录
        }
        self::setRememberCookie($raw, self::REMEMBER_DAYS * 86400);

        self::login((int) $user['id'], (string) $user['login'], (string) $user['password_hash'], ['keep_remember' => true]);
    }

    private static function setRememberCookie(string $value, int $lifetime): void
    {
        $name = self::rememberCookieName();
        setcookie($name, $value, [
            'expires' => time() + $lifetime,
            'path' => '/',
            'domain' => '',
            'secure' => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[$name] = $value;
    }

    private static function clearRememberCookie(bool $deleteRow): void
    {
        $name = self::rememberCookieName();
        if ($deleteRow) {
            self::deleteRememberRowByCookie();
        }
        if (isset($_COOKIE[$name])) {
            setcookie($name, '', [
                'expires' => time() - 42000,
                'path' => '/',
                'domain' => '',
                'secure' => self::isHttps(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            unset($_COOKIE[$name]);
        }
    }

    private static function deleteRememberRowByCookie(): void
    {
        $raw = $_COOKIE[self::rememberCookieName()] ?? '';
        if (!is_string($raw) || !preg_match('/^([a-f0-9]{32}):/', $raw, $m)) {
            return;
        }
        try {
            Db::pdo()->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$m[1]]);
        } catch (\Throwable $e) {
            // 表还没建好：没有可删的
        }
    }
}
