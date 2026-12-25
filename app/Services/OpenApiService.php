<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Request;

/**
 * 开放接口的 API Key。
 *
 * 和登录会话是两套鉴权：Key 走 Authorization: Bearer 或 X-API-Key，
 * 不带会话、不带 CSRF。库里只存 SHA-256，明文只在创建时返回一次；
 * 页面列表只显示前缀，备份导出整表排除，吊销后立刻失效。
 */
final class OpenApiService
{
    public const SCOPES = ['read', 'write'];

    public const SCOPE_LABELS = [
        'read' => '只读',
        'write' => '读写',
    ];

    private const KEY_PREFIX = 'pqb_live_';

    private ?bool $ready = null;

    private ?bool $hasUserId = null;

    public function ready(): bool
    {
        if ($this->ready === null) {
            try {
                Db::pdo()->query('SELECT 1 FROM api_keys LIMIT 1');
                $this->ready = true;
            } catch (\PDOException $e) {
                $this->ready = false;
            }
        }
        return $this->ready;
    }

    private function requireReady(): void
    {
        if (!$this->ready()) {
            throw ApiException::unprocessable('数据库里还没有开放接口表：请先在 phpMyAdmin 执行升级 SQL（010_open）');
        }
    }

    private function hasUserIdColumn(): bool
    {
        if ($this->hasUserId === null) {
            try {
                $stmt = Db::pdo()->prepare(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
                );
                $stmt->execute(['api_keys', 'user_id']);
                $this->hasUserId = (int) $stmt->fetchColumn() > 0;
            } catch (\PDOException $e) {
                $this->hasUserId = false;
            }
        }
        return $this->hasUserId;
    }

    // ------------------------------------------------------------ 管理

    public function listKeys(): array
    {
        $this->requireReady();
        $userColumn = $this->hasUserIdColumn() ? 'user_id' : 'NULL AS user_id';
        $rows = Db::pdo()->query(
            "SELECT id, name, key_prefix, scope, $userColumn, revoked_at, last_used_at, created_at
             FROM api_keys ORDER BY id DESC"
        )->fetchAll();

        $logins = [];
        if ($this->hasUserIdColumn()) {
            foreach (Db::pdo()->query('SELECT id, login FROM users')->fetchAll() as $user) {
                $logins[(int) $user['id']] = (string) $user['login'];
            }
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->present($row, $logins);
        }
        return $out;
    }

    private function present(array $row, array $logins = []): array
    {
        $scope = (string) $row['scope'];
        $userId = $row['user_id'] === null ? null : (int) $row['user_id'];
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            // 只给前缀：完整 Key 没法从库里还原
            'key_prefix' => (string) $row['key_prefix'] . '…',
            'scope' => $scope,
            'scope_label' => self::SCOPE_LABELS[$scope] ?? $scope,
            'user_id' => $userId,
            'created_by' => $userId === null ? null : ($logins[$userId] ?? null),
            'revoked' => $row['revoked_at'] !== null,
            'revoked_at' => Clock::toBeijing($row['revoked_at']),
            'last_used_at' => Clock::toBeijing($row['last_used_at']),
            'created_at' => Clock::toBeijing($row['created_at']),
        ];
    }

    public function createKey(array $payload): array
    {
        $this->requireReady();

        $name = isset($payload['name']) ? trim((string) $payload['name']) : '';
        if ($name === '') {
            throw ApiException::unprocessable('给这个 Key 起个名字，方便以后认');
        }
        if (mb_strlen($name) > 64) {
            throw ApiException::unprocessable('名称不能超过 64 个字符');
        }

        $scope = isset($payload['scope']) ? strtolower(trim((string) $payload['scope'])) : 'read';
        if (!in_array($scope, self::SCOPES, true)) {
            throw ApiException::unprocessable('权限只能是 read（只读）或 write（读写）');
        }

        $key = self::KEY_PREFIX . bin2hex(random_bytes(16));
        $hash = hash('sha256', $key);
        $prefix = substr($key, 0, 14);
        $now = Clock::utcNow();
        $userId = Auth::userId();

        $pdo = Db::pdo();
        if ($this->hasUserIdColumn()) {
            $pdo->prepare(
                'INSERT INTO api_keys (name, key_prefix, key_hash, scope, user_id, revoked_at, last_used_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, NULL, NULL, ?, ?)'
            )->execute([$name, $prefix, $hash, $scope, $userId, $now, $now]);
        } else {
            $pdo->prepare(
                'INSERT INTO api_keys (name, key_prefix, key_hash, scope, revoked_at, last_used_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, NULL, NULL, ?, ?)'
            )->execute([$name, $prefix, $hash, $scope, $now, $now]);
        }
        $id = (int) $pdo->lastInsertId();

        AuditService::log(
            'api_key.create',
            'api_key',
            (string) $id,
            '新建 API Key「' . $name . '」（' . (self::SCOPE_LABELS[$scope] ?? $scope) . '）',
            null,
            ['name' => $name, 'scope' => $scope, 'key_prefix' => $prefix]
        );

        $row = [
            'id' => $id,
            'name' => $name,
            'key_prefix' => $prefix,
            'scope' => $scope,
            'user_id' => $userId,
            'revoked_at' => null,
            'last_used_at' => null,
            'created_at' => $now,
        ];
        $out = $this->present($row);
        // 明文只此一次
        $out['key'] = $key;
        return $out;
    }

    public function revokeKey(int $id): array
    {
        $this->requireReady();
        if ($id <= 0) {
            throw ApiException::unprocessable('Key 编号不正确');
        }

        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT id, name, scope, revoked_at FROM api_keys WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('这个 API Key 不存在');
        }
        if ($row['revoked_at'] !== null) {
            return ['revoked' => true, 'id' => $id, 'already' => true];
        }

        $pdo->prepare('UPDATE api_keys SET revoked_at = ?, updated_at = ? WHERE id = ?')
            ->execute([Clock::utcNow(), Clock::utcNow(), $id]);

        AuditService::log(
            'api_key.revoke',
            'api_key',
            (string) $id,
            '吊销 API Key「' . $row['name'] . '」',
            ['revoked' => false],
            ['revoked' => true]
        );

        return ['revoked' => true, 'id' => $id];
    }

    // ------------------------------------------------------------ 鉴权

    /**
     * 开放接口鉴权。成功返回 Key 行；失败抛 401 / 403。
     *
     * @return array{id:int, name:string, scope:string, user_id:?int, key_prefix:string}
     */
    public function authenticate(Request $request): array
    {
        if (!$this->ready()) {
            throw ApiException::unprocessable('数据库里还没有开放接口表：请先在 phpMyAdmin 执行升级 SQL（010_open）');
        }

        $key = $this->extractKey($request);
        if ($key === null) {
            throw ApiException::unauthorized('缺少 API Key：请在请求头里带 Authorization: Bearer <key> 或 X-API-Key');
        }
        if (preg_match('/^' . preg_quote(self::KEY_PREFIX, '/') . '[a-f0-9]{32}$/', $key) !== 1) {
            throw ApiException::unauthorized('API Key 格式不对');
        }

        $userColumn = $this->hasUserIdColumn() ? 'user_id' : 'NULL AS user_id';
        $stmt = Db::pdo()->prepare(
            "SELECT id, name, scope, key_prefix, $userColumn, revoked_at FROM api_keys WHERE key_hash = ? LIMIT 1"
        );
        $stmt->execute([hash('sha256', $key)]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::unauthorized('API Key 无效');
        }
        if ($row['revoked_at'] !== null) {
            throw ApiException::unauthorized('这个 API Key 已经被吊销');
        }

        $method = strtoupper($request->method);
        if (!in_array($method, ['GET', 'HEAD'], true) && (string) $row['scope'] !== 'write') {
            throw ApiException::forbidden('这个 API Key 是只读的，不能调写接口');
        }

        try {
            Db::pdo()->prepare('UPDATE api_keys SET last_used_at = ? WHERE id = ?')
                ->execute([Clock::utcNow(), (int) $row['id']]);
        } catch (\PDOException $e) {
            // 记不上使用时间不影响调用
        }

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'scope' => (string) $row['scope'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'key_prefix' => (string) $row['key_prefix'],
        ];
    }

    private function extractKey(Request $request): ?string
    {
        $auth = $request->header('authorization');
        if (is_string($auth) && trim($auth) !== '') {
            if (preg_match('/^Bearer\s+(\S+)$/i', trim($auth), $m) === 1) {
                return $m[1];
            }
        }
        $apiKey = $request->header('x-api-key');
        if (is_string($apiKey) && trim($apiKey) !== '') {
            return trim($apiKey);
        }
        return null;
    }
}
