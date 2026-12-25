<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;

final class PlatformService
{
    private ?bool $hasBackendUrl = null;

    /** 010 迁移才加的列：没加时接口照常能用，只是不带后台地址。 */
    private function hasBackendUrlColumn(): bool
    {
        if ($this->hasBackendUrl === null) {
            try {
                $stmt = Db::pdo()->prepare(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
                );
                $stmt->execute(['platforms', 'backend_url']);
                $this->hasBackendUrl = (int) $stmt->fetchColumn() > 0;
            } catch (\PDOException $e) {
                $this->hasBackendUrl = false;
            }
        }
        return $this->hasBackendUrl;
    }

    /** 后台地址只允许 http/https，最多 500 字符；空串表示清掉。 */
    private function normalizeBackendUrl($value, ?string $current): ?string
    {
        if ($value === null) {
            return $current;
        }
        if (!is_string($value)) {
            throw ApiException::unprocessable('后台地址必须是一段文字');
        }
        $url = trim($value);
        if ($url === '') {
            return null;
        }
        if (mb_strlen($url) > 500) {
            throw ApiException::unprocessable('后台地址不能超过 500 个字符');
        }
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw ApiException::unprocessable('后台地址必须以 http:// 或 https:// 开头');
        }
        if (!is_array($parts) || empty($parts['host'])) {
            throw ApiException::unprocessable('后台地址不完整，请检查一下');
        }
        return $url;
    }

    public function listAll(): array
    {
        $backend = $this->hasBackendUrlColumn() ? 'p.backend_url' : 'NULL AS backend_url';
        $rows = Db::pdo()->query(
            "SELECT p.id, p.name, p.sort_no, $backend,
                    (SELECT COUNT(*) FROM accounts a WHERE a.platform_id = p.id) AS account_count,
                    (SELECT COUNT(*) FROM accounts a WHERE a.platform_id = p.id AND a.status <> 'archived') AS active_count
             FROM platforms p
             ORDER BY p.sort_no ASC, p.id ASC"
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $url = trim((string) ($row['backend_url'] ?? ''));
            $out[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'sort_no' => (int) $row['sort_no'],
                'account_count' => (int) $row['account_count'],
                'active_count' => (int) $row['active_count'],
                'backend_url' => $url === '' ? null : $url,
            ];
        }
        return $out;
    }

    public function create(string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            throw ApiException::unprocessable('请填写平台名称');
        }
        if (mb_strlen($name) > 64) {
            throw ApiException::unprocessable('平台名称不能超过 64 个字符');
        }
        $pdo = Db::pdo();
        $dup = $pdo->prepare('SELECT id FROM platforms WHERE name = ?');
        $dup->execute([$name]);
        if ($dup->fetch() !== false) {
            throw ApiException::unprocessable('平台「' . $name . '」已存在');
        }
        $sort = (int) $pdo->query('SELECT COALESCE(MAX(sort_no), 0) + 10 FROM platforms')->fetchColumn();
        $now = Clock::utcNow();
        $pdo->prepare('INSERT INTO platforms (name, sort_no, created_at, updated_at) VALUES (?, ?, ?, ?)')
            ->execute([$name, $sort, $now, $now]);
        return ['id' => (int) $pdo->lastInsertId(), 'name' => $name, 'sort_no' => $sort, 'account_count' => 0, 'active_count' => 0, 'backend_url' => null];
    }

    public function update(int $id, array $payload): array
    {
        $pdo = Db::pdo();
        $backendColumn = $this->hasBackendUrlColumn() ? 'backend_url' : 'NULL AS backend_url';
        $stmt = $pdo->prepare("SELECT id, name, sort_no, $backendColumn FROM platforms WHERE id = ?");
        $stmt->execute([$id]);
        $platform = $stmt->fetch();
        if ($platform === false) {
            throw ApiException::notFound('平台不存在');
        }

        $name = isset($payload['name']) ? trim((string) $payload['name']) : (string) $platform['name'];
        if ($name === '') {
            throw ApiException::unprocessable('平台名称不能为空');
        }
        if (mb_strlen($name) > 64) {
            throw ApiException::unprocessable('平台名称不能超过 64 个字符');
        }
        $dup = $pdo->prepare('SELECT id FROM platforms WHERE name = ? AND id <> ?');
        $dup->execute([$name, $id]);
        if ($dup->fetch() !== false) {
            throw ApiException::unprocessable('平台「' . $name . '」已存在');
        }
        $sortNo = isset($payload['sort_no']) && is_numeric($payload['sort_no'])
            ? (int) $payload['sort_no']
            : (int) $platform['sort_no'];

        $hasBackend = $this->hasBackendUrlColumn();
        $backendUrl = $this->normalizeBackendUrl(
            $payload['backend_url'] ?? null,
            $hasBackend ? (trim((string) ($platform['backend_url'] ?? '')) ?: null) : null
        );
        if ($hasBackend && array_key_exists('backend_url', $payload)) {
            $pdo->prepare('UPDATE platforms SET name = ?, sort_no = ?, backend_url = ?, updated_at = ? WHERE id = ?')
                ->execute([$name, $sortNo, $backendUrl, Clock::utcNow(), $id]);
        } else {
            $pdo->prepare('UPDATE platforms SET name = ?, sort_no = ?, updated_at = ? WHERE id = ?')
                ->execute([$name, $sortNo, Clock::utcNow(), $id]);
        }

        AuditService::log(
            'platform.update',
            'platform',
            (string) $id,
            '修改平台「' . $name . '」',
            ['name' => $platform['name'], 'sort_no' => (int) $platform['sort_no'], 'backend_url' => $platform['backend_url'] ?? null],
            ['name' => $name, 'sort_no' => $sortNo, 'backend_url' => $backendUrl]
        );

        foreach ($this->listAll() as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        return ['id' => $id, 'name' => $name, 'sort_no' => $sortNo, 'backend_url' => $backendUrl];
    }

    public function delete(int $id): array
    {
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT id, name FROM platforms WHERE id = ?');
        $stmt->execute([$id]);
        $platform = $stmt->fetch();
        if ($platform === false) {
            throw ApiException::notFound('平台不存在');
        }
        $count = $pdo->prepare('SELECT COUNT(*) FROM accounts WHERE platform_id = ?');
        $count->execute([$id]);
        if ((int) $count->fetchColumn() > 0) {
            throw ApiException::unprocessable('平台「' . $platform['name'] . '」下还有账号，不能直接删除');
        }
        $pdo->prepare('DELETE FROM platforms WHERE id = ?')->execute([$id]);
        return ['deleted' => true, 'id' => $id];
    }
}
