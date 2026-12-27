<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Db;

/**
 * 用户与权限。
 *
 * 两种角色：
 * - admin  管理员：账号、规则、备份、AI 通道、开放接口……全部能管；
 * - member 普通成员：只能勾选排期、写便签、写记忆备注（接口层由 Acl 拦截）。
 *
 * 停用用户后，他的所有会话在下一个请求就失效（Auth::requireUser 每次都查库）。
 */
final class UserService
{
    public const ROLE_ADMIN = 'admin';
    public const ROLE_MEMBER = 'member';

    public const ROLE_LABELS = [
        self::ROLE_ADMIN => '管理员',
        self::ROLE_MEMBER => '普通成员',
    ];

    private function pdo(): \PDO
    {
        return Db::pdo();
    }

    /** 老库还没有 role / status 列时返回 false，接口给出明确提示而不是 500。 */
    private function columnsReady(): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        $stmt = $this->pdo()->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN (?, ?)'
        );
        $stmt->execute(['users', 'role', 'status']);
        $ready = (int) $stmt->fetchColumn() >= 2;
        return $ready;
    }

    private function requireColumns(): void
    {
        if (!$this->columnsReady()) {
            throw ApiException::unprocessable(
                '多用户数据表还没建好：请在 phpMyAdmin 里执行 database/migrations/008_users_audit.sql'
            );
        }
    }

    private function present(array $row): array
    {
        $role = (string) ($row['role'] ?? 'admin');
        $status = (string) ($row['status'] ?? 'active');
        return [
            'id' => (int) $row['id'],
            'login' => (string) $row['login'],
            'display_name' => $row['display_name'] !== null ? (string) $row['display_name'] : null,
            'role' => $role === self::ROLE_MEMBER ? self::ROLE_MEMBER : self::ROLE_ADMIN,
            'role_label' => self::ROLE_LABELS[$role] ?? $role,
            'status' => $status === 'disabled' ? 'disabled' : 'active',
            'last_login_at' => $row['last_login_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    public function listAll(): array
    {
        $this->requireColumns();
        $rows = $this->pdo()->query(
            'SELECT id, login, display_name, role, status, last_login_at, created_at FROM users ORDER BY id ASC'
        )->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->present($row);
        }
        return $out;
    }

    private function find(int $id): array
    {
        if ($id <= 0) {
            throw ApiException::unprocessable('用户编号不正确');
        }
        $stmt = $this->pdo()->prepare('SELECT id, login, display_name, role, status, last_login_at, created_at FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('用户不存在');
        }
        return $row;
    }

    private function validateLogin($raw): string
    {
        $login = trim((string) $raw);
        if ($login === '') {
            throw ApiException::unprocessable('请填写登录名');
        }
        if (mb_strlen($login) < 3 || mb_strlen($login) > 64) {
            throw ApiException::unprocessable('登录名要在 3 到 64 个字符之间');
        }
        if (!preg_match('/^[A-Za-z0-9_.@-]+$/', $login)) {
            throw ApiException::unprocessable('登录名只能用字母、数字和 _ . @ -');
        }
        return $login;
    }

    private function validatePassword($raw): string
    {
        $password = (string) $raw;
        if (mb_strlen($password) < 8) {
            throw ApiException::unprocessable('密码至少 8 位');
        }
        if (mb_strlen($password) > 128) {
            throw ApiException::unprocessable('密码不能超过 128 位');
        }
        return $password;
    }

    private function validateRole($raw): string
    {
        $role = strtolower(trim((string) $raw));
        if (!in_array($role, [self::ROLE_ADMIN, self::ROLE_MEMBER], true)) {
            throw ApiException::unprocessable('角色只能是管理员或普通成员');
        }
        return $role;
    }

    public function create(array $payload): array
    {
        $this->requireColumns();
        $login = $this->validateLogin($payload['login'] ?? '');
        $password = $this->validatePassword($payload['password'] ?? '');
        $role = $this->validateRole($payload['role'] ?? self::ROLE_MEMBER);
        $displayName = trim((string) ($payload['display_name'] ?? ''));
        if (mb_strlen($displayName) > 64) {
            throw ApiException::unprocessable('显示名不能超过 64 个字');
        }

        $pdo = $this->pdo();
        $dup = $pdo->prepare('SELECT id FROM users WHERE login = ?');
        $dup->execute([$login]);
        if ($dup->fetch() !== false) {
            throw ApiException::unprocessable('登录名「' . $login . '」已被占用');
        }

        $now = Clock::utcNow();
        $pdo->prepare(
            'INSERT INTO users (login, password_hash, role, status, display_name, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $login,
            password_hash($password, PASSWORD_DEFAULT),
            $role,
            'active',
            $displayName === '' ? null : $displayName,
            $now,
            $now,
        ]);
        $id = (int) $pdo->lastInsertId();

        AuditService::log(
            'user.create',
            'user',
            (string) $id,
            '新增用户「' . $login . '」（' . self::ROLE_LABELS[$role] . '）',
            null,
            ['login' => $login, 'role' => $role, 'status' => 'active', 'display_name' => $displayName]
        );

        return $this->present($this->find($id));
    }

    /**
     * 修改用户：角色、状态、显示名、密码（管理员重置）。
     * 不允许停用或降级自己，也不允许把系统里最后一个可用管理员弄掉。
     */
    public function update(int $id, array $payload): array
    {
        $this->requireColumns();
        $before = $this->find($id);
        $pdo = $this->pdo();
        $selfId = Auth::userId();

        $role = array_key_exists('role', $payload) ? $this->validateRole($payload['role']) : (string) $before['role'];
        $status = array_key_exists('status', $payload)
            ? ((string) $payload['status'] === 'disabled' ? 'disabled' : 'active')
            : (string) $before['status'];
        $displayName = array_key_exists('display_name', $payload)
            ? trim((string) $payload['display_name'])
            : (string) ($before['display_name'] ?? '');
        if (mb_strlen($displayName) > 64) {
            throw ApiException::unprocessable('显示名不能超过 64 个字');
        }
        $newPassword = array_key_exists('password', $payload) && (string) $payload['password'] !== ''
            ? $this->validatePassword($payload['password'])
            : null;

        $wasAdmin = (string) $before['role'] === self::ROLE_ADMIN && (string) $before['status'] === 'active';
        $willBeAdmin = $role === self::ROLE_ADMIN && $status === 'active';

        if ($selfId !== null && $id === $selfId) {
            if ($status !== 'active') {
                throw ApiException::unprocessable('不能停用自己正在用的账号');
            }
            if ($role !== self::ROLE_ADMIN && (string) $before['role'] === self::ROLE_ADMIN) {
                throw ApiException::unprocessable('不能把自己降级成普通成员');
            }
        }
        if ($wasAdmin && !$willBeAdmin) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND id <> ?");
            $stmt->execute([$id]);
            if ((int) $stmt->fetchColumn() === 0) {
                throw ApiException::unprocessable('系统至少要保留一个可用的管理员');
            }
        }

        $now = Clock::utcNow();
        $pdo->prepare('UPDATE users SET role = ?, status = ?, display_name = ?, updated_at = ? WHERE id = ?')
            ->execute([$role, $status, $displayName === '' ? null : $displayName, $now, $id]);

        if ($newPassword !== null) {
            // 改了密码：这个人所有旧会话都会在下一个请求失效（Auth 会比对密码指纹）
            $pdo->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?')
                ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $now, $id]);
            AuditService::log(
                'user.password',
                'user',
                (string) $id,
                '重置用户「' . $before['login'] . '」的密码',
                ['password' => '****'],
                ['password' => '****']
            );
        }

        $after = $this->find($id);
        // 改了密码或停了用：这个人所有设备上的「七天免登录」令牌立刻作废
        if ($newPassword !== null || $status === 'disabled') {
            Auth::revokeRememberTokens($id);
        }
        $changed = [];
        if ((string) $before['role'] !== (string) $after['role']) {
            $changed[] = '角色 ' . (self::ROLE_LABELS[(string) $before['role']] ?? $before['role'])
                . ' → ' . (self::ROLE_LABELS[(string) $after['role']] ?? $after['role']);
        }
        if ((string) $before['status'] !== (string) $after['status']) {
            $changed[] = (string) $after['status'] === 'active' ? '已启用' : '已停用';
        }
        if ((string) ($before['display_name'] ?? '') !== (string) ($after['display_name'] ?? '')) {
            $changed[] = '显示名 ' . ($before['display_name'] ?? '（空）') . ' → ' . ($after['display_name'] ?? '（空）');
        }
        if ($changed !== []) {
            AuditService::log(
                'user.update',
                'user',
                (string) $id,
                '修改用户「' . $before['login'] . '」：' . implode('，', $changed),
                $this->present($before),
                $this->present($after)
            );
        }

        return $this->present($after);
    }

    /** 停用：立即失效会话，数据保留。 */
    public function disable(int $id): array
    {
        return $this->update($id, ['status' => 'disabled']);
    }

    public function enable(int $id): array
    {
        return $this->update($id, ['status' => 'active']);
    }
}
