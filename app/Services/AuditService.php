<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Db;
use App\Support\Secret;

/**
 * 操作日志：谁、什么时候、改了什么、变更前后值。
 *
 * 写在业务写入的同一连接上（如果业务在事务里，日志也跟着事务走，回滚就一起回滚）。
 * 日志里绝不留凭据：密码、密钥、令牌一律打码，Webhook 地址只留协议 + 域名 + 路径。
 */
final class AuditService
{
    /** 命中这些词的键一律不落库。 */
    private const SENSITIVE_KEYS = [
        'password', 'password_hash', 'new_password', 'current_password', 'old_password',
        'api_key', 'apikey', 'key', 'key_hash', 'secret', 'token', 'token_hash',
        'authorization', 'cookie', 'csrf', 'csrf_token', 'signature',
    ];

    /** 这些键是地址：可能带签名参数，只留协议 + 域名 + 路径。 */
    private const URL_KEYS = ['url', 'webhook_url', 'backend_url', 'endpoint', 'base_url'];

    /**
     * 记一条日志。写不进去也不能把业务请求弄挂：失败时落到应用日志。
     *
     * @param array|null $before 变更前
     * @param array|null $after  变更后
     */
    public static function log(
        string $action,
        string $targetType,
        string $targetId = '',
        string $summary = '',
        ?array $before = null,
        ?array $after = null
    ): void {
        try {
            $user = Auth::currentUser();
            $pdo = Db::pdo();
            $pdo->prepare(
                'INSERT INTO audit_logs
                 (user_id, user_login, action, target_type, target_id, summary, before_json, after_json, ip, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                // 开放接口（API Key）没有会话，user_id 可能是 null：必须判空，否则会被写成 0
                $user !== null && isset($user['id']) && $user['id'] !== null ? (int) $user['id'] : null,
                $user !== null ? (string) ($user['login'] ?? '') : '',
                $action,
                $targetType,
                mb_substr((string) $targetId, 0, 64),
                mb_substr($summary, 0, 255),
                $before === null ? null : Repo::encodeJson(self::sanitize($before)),
                $after === null ? null : Repo::encodeJson(self::sanitize($after)),
                self::clientIp(),
                Clock::utcNow(),
            ]);
        } catch (\Throwable $e) {
            $dir = (string) Config::get('log_dir', APP_ROOT . '/storage/logs');
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            @file_put_contents(
                $dir . '/app.log',
                sprintf("[%s] audit 写入失败：%s（action=%s target=%s#%s）\n", Clock::utcNow(), $e->getMessage(), $action, $targetType, $targetId),
                FILE_APPEND
            );
        }
    }

    /** 递归清洗：敏感键打码、地址去参数。 */
    public static function sanitize($value)
    {
        // 展示态里常有 (object) 强转（比如通知渠道的 config），统一按数组递归清洗，别漏掉里面的地址
        if (is_object($value)) {
            $value = (array) $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            $name = strtolower((string) $key);
            $sensitive = false;
            foreach (self::SENSITIVE_KEYS as $needle) {
                if ($name === $needle || str_contains($name, $needle)) {
                    $sensitive = true;
                    break;
                }
            }
            if ($sensitive) {
                $out[$key] = '****';
                continue;
            }
            if (in_array($name, self::URL_KEYS, true) && is_string($item) && $item !== '') {
                $out[$key] = Secret::maskUrl($item);
                continue;
            }
            $out[$key] = (is_array($item) || is_object($item)) ? self::sanitize($item) : $item;
        }
        return $out;
    }

    private static function clientIp(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return mb_substr($ip, 0, 45);
    }

    /**
     * 查日志：按时间、用户、对象类型、动作筛选。
     *
     * @param array $filters from / to / user_id / target_type / target_id / action / limit / offset
     */
    public function list(array $filters): array
    {
        $pdo = Db::pdo();
        $where = [];
        $params = [];

        $from = trim((string) ($filters['from'] ?? ''));
        if ($from !== '' && Clock::isValidDate($from)) {
            $where[] = 'created_at >= ?';
            $params[] = $from . ' 00:00:00';
        }
        $to = trim((string) ($filters['to'] ?? ''));
        if ($to !== '' && Clock::isValidDate($to)) {
            $where[] = 'created_at <= ?';
            $params[] = $to . ' 23:59:59';
        }
        $userId = isset($filters['user_id']) && $filters['user_id'] !== '' ? (int) $filters['user_id'] : 0;
        if ($userId > 0) {
            $where[] = 'user_id = ?';
            $params[] = $userId;
        }
        $targetType = trim((string) ($filters['target_type'] ?? ''));
        if ($targetType !== '') {
            $where[] = 'target_type = ?';
            $params[] = $targetType;
        }
        $targetId = trim((string) ($filters['target_id'] ?? ''));
        if ($targetId !== '') {
            $where[] = 'target_id = ?';
            $params[] = $targetId;
        }
        $action = trim((string) ($filters['action'] ?? ''));
        if ($action !== '') {
            $where[] = 'action LIKE ?';
            $params[] = '%' . $action . '%';
        }

        $limit = isset($filters['limit']) && (int) $filters['limit'] > 0 ? (int) $filters['limit'] : 100;
        $limit = max(1, min(500, $limit));
        $offset = isset($filters['offset']) && (int) $filters['offset'] > 0 ? (int) $filters['offset'] : 0;

        $sql = 'SELECT id, user_id, user_login, action, target_type, target_id, summary, before_json, after_json, ip, created_at
                FROM audit_logs';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
        } catch (\PDOException $e) {
            // 没跑 008 迁移：给一句能看懂的话，别报 500
            throw \App\Core\ApiException::unprocessable(
                '操作日志表还没建好：请在 phpMyAdmin 里执行 database/migrations/008_users_audit.sql'
            );
        }

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
                'user_login' => (string) $row['user_login'],
                'action' => (string) $row['action'],
                'target_type' => (string) $row['target_type'],
                'target_id' => (string) $row['target_id'],
                'summary' => (string) $row['summary'],
                'before' => Repo::decodeJson($row['before_json'] ?? null),
                'after' => Repo::decodeJson($row['after_json'] ?? null),
                'ip' => (string) $row['ip'],
                'created_at' => Clock::toBeijing($row['created_at']),
            ];
        }

        return ['logs' => $items, 'limit' => $limit, 'offset' => $offset];
    }
}
