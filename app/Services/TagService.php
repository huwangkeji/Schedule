<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;

/**
 * 账号标签（分组）。
 *
 * 一个账号可以打多个标签，比如「三农」「本地生活」「负责人：小王」。
 * 删标签只解绑账号，不动账号本身；两个标签可以合并成一个。
 * 标签表是 007 迁移才有的：表没建时所有查询安静返回空，页面照常能用。
 */
final class TagService
{
    /** 标签 + 每个标签下的账号数与账号 ID。 */
    public function listAll(): array
    {
        $pdo = Db::pdo();
        try {
            $tags = $pdo->query('SELECT id, name, sort_no, created_at, updated_at FROM tags ORDER BY sort_no ASC, id ASC')->fetchAll();
            $links = $pdo->query('SELECT tag_id, account_id FROM account_tags ORDER BY tag_id, account_id')->fetchAll();
        } catch (\PDOException $e) {
            return [];
        }

        $byTag = [];
        foreach ($links as $link) {
            $byTag[(int) $link['tag_id']][] = (int) $link['account_id'];
        }

        $out = [];
        foreach ($tags as $tag) {
            $id = (int) $tag['id'];
            $accounts = $byTag[$id] ?? [];
            $out[] = [
                'id' => $id,
                'name' => (string) $tag['name'],
                'sort_no' => (int) $tag['sort_no'],
                'account_ids' => $accounts,
                'account_count' => count($accounts),
                'created_at' => $tag['created_at'] ?? null,
                'updated_at' => $tag['updated_at'] ?? null,
            ];
        }
        return $out;
    }

    /** account_id => [{id, name}]，给排期页、账号页一次性带出标签。 */
    public function tagsByAccount(): array
    {
        $pdo = Db::pdo();
        try {
            $rows = $pdo->query(
                'SELECT at.account_id, t.id, t.name
                 FROM account_tags at JOIN tags t ON t.id = at.tag_id
                 ORDER BY at.account_id ASC, t.sort_no ASC, t.id ASC'
            )->fetchAll();
        } catch (\PDOException $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['account_id']][] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }
        return $out;
    }

    /** 某个标签下的账号 ID（做筛选用）：[account_id => true]。 */
    public function accountIdsForTag(int $tagId): array
    {
        if ($tagId <= 0) {
            return [];
        }
        try {
            $stmt = Db::pdo()->prepare('SELECT account_id FROM account_tags WHERE tag_id = ?');
            $stmt->execute([$tagId]);
            $rows = $stmt->fetchAll();
        } catch (\PDOException $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['account_id']] = true;
        }
        return $out;
    }

    private function validateName($raw): string
    {
        $name = trim((string) $raw);
        if ($name === '') {
            throw ApiException::unprocessable('请填写标签名称');
        }
        if (mb_strlen($name) > 32) {
            throw ApiException::unprocessable('标签名称不能超过 32 个字');
        }
        return $name;
    }

    private function requireTag(int $id): array
    {
        if ($id <= 0) {
            throw ApiException::unprocessable('标签编号不正确');
        }
        try {
            $stmt = Db::pdo()->prepare('SELECT id, name, sort_no, created_at, updated_at FROM tags WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
        } catch (\PDOException $e) {
            throw ApiException::unprocessable('标签表还没建好：请在 phpMyAdmin 里执行 database/migrations/007_tags.sql');
        }
        if ($row === false) {
            throw ApiException::notFound('标签不存在');
        }
        return $row;
    }

    public function create(array $payload): array
    {
        $name = $this->validateName($payload['name'] ?? '');
        $pdo = Db::pdo();
        $now = Clock::utcNow();
        try {
            $dup = $pdo->prepare('SELECT id FROM tags WHERE name = ?');
            $dup->execute([$name]);
            if ($dup->fetch() !== false) {
                throw ApiException::unprocessable('已存在同名标签「' . $name . '」');
            }
            $sort = (int) $pdo->query('SELECT COALESCE(MAX(sort_no), 0) + 10 FROM tags')->fetchColumn();
            $pdo->prepare('INSERT INTO tags (name, sort_no, created_at, updated_at) VALUES (?, ?, ?, ?)')
                ->execute([$name, $sort, $now, $now]);
            $id = (int) $pdo->lastInsertId();
        } catch (\PDOException $e) {
            throw ApiException::unprocessable('标签表还没建好：请在 phpMyAdmin 里执行 database/migrations/007_tags.sql');
        }
        AuditService::log('tag.create', 'tag', (string) $id, '新增标签「' . $name . '」', null, ['name' => $name]);
        return ['id' => $id, 'name' => $name, 'sort_no' => $sort, 'account_ids' => [], 'account_count' => 0];
    }

    public function update(int $id, array $payload): array
    {
        $before = $this->requireTag($id);
        $name = $this->validateName($payload['name'] ?? '');
        $pdo = Db::pdo();
        $dup = $pdo->prepare('SELECT id FROM tags WHERE name = ? AND id <> ?');
        $dup->execute([$name, $id]);
        if ($dup->fetch() !== false) {
            throw ApiException::unprocessable('已存在同名标签「' . $name . '」');
        }
        $pdo->prepare('UPDATE tags SET name = ?, updated_at = ? WHERE id = ?')
            ->execute([$name, Clock::utcNow(), $id]);
        AuditService::log(
            'tag.update',
            'tag',
            (string) $id,
            '标签改名：「' . $before['name'] . '」→「' . $name . '」',
            ['name' => (string) $before['name']],
            ['name' => $name]
        );
        return $this->presentOne($id);
    }

    /** 删除标签：只解绑账号，账号本身不动。 */
    public function delete(int $id): array
    {
        $tag = $this->requireTag($id);
        $pdo = Db::pdo();
        $count = (int) $pdo->query('SELECT COUNT(*) FROM account_tags WHERE tag_id = ' . $id)->fetchColumn();
        $pdo->prepare('DELETE FROM tags WHERE id = ?')->execute([$id]);
        AuditService::log(
            'tag.delete',
            'tag',
            (string) $id,
            '删除标签「' . $tag['name'] . '」，解绑 ' . $count . ' 个账号',
            ['name' => (string) $tag['name'], 'account_count' => $count],
            null
        );
        return ['deleted' => true, 'id' => $id, 'name' => (string) $tag['name'], 'unbound' => $count];
    }

    /** 合并：把源标签下的账号全部绑到目标标签（去重），然后删掉源标签。 */
    public function merge(int $sourceId, int $targetId): array
    {
        if ($sourceId === $targetId) {
            throw ApiException::unprocessable('不能把标签合并到自己');
        }
        $source = $this->requireTag($sourceId);
        $target = $this->requireTag($targetId);
        $pdo = Db::pdo();
        $now = Clock::utcNow();

        return Db::tx(function () use ($pdo, $sourceId, $targetId, $source, $target, $now): array {
            $stmt = $pdo->prepare('SELECT account_id FROM account_tags WHERE tag_id = ?');
            $stmt->execute([$sourceId]);
            $moved = 0;
            $insert = $pdo->prepare('INSERT IGNORE INTO account_tags (account_id, tag_id, created_at) VALUES (?, ?, ?)');
            foreach ($stmt->fetchAll() as $row) {
                $insert->execute([(int) $row['account_id'], $targetId, $now]);
                $moved++;
            }
            $pdo->prepare('DELETE FROM tags WHERE id = ?')->execute([$sourceId]);

            AuditService::log(
                'tag.merge',
                'tag',
                (string) $targetId,
                '把标签「' . $source['name'] . '」合并进「' . $target['name'] . '」，涉及 ' . $moved . ' 个账号',
                ['source' => ['id' => $sourceId, 'name' => (string) $source['name']]],
                ['target' => ['id' => $targetId, 'name' => (string) $target['name']], 'moved' => $moved]
            );

            return [
                'merged' => true,
                'source_id' => $sourceId,
                'target_id' => $targetId,
                'moved' => $moved,
                'target' => $this->presentOne($targetId),
            ];
        });
    }

    /** 覆盖式设置某个账号的标签。 */
    public function setAccountTags(int $accountId, array $tagIds): array
    {
        $account = Repo::requireAccount($accountId);
        $ids = [];
        foreach ($tagIds as $id) {
            if (!is_numeric($id) || (int) $id <= 0) {
                throw ApiException::unprocessable('标签编号不正确');
            }
            $ids[(int) $id] = true;
        }
        $ids = array_keys($ids);
        if (count($ids) > 50) {
            throw ApiException::unprocessable('一个账号最多打 50 个标签');
        }
        foreach ($ids as $id) {
            $this->requireTag($id);
        }

        $pdo = Db::pdo();
        $before = $this->tagsByAccount()[$accountId] ?? [];
        Db::tx(function () use ($pdo, $accountId, $ids): void {
            $pdo->prepare('DELETE FROM account_tags WHERE account_id = ?')->execute([$accountId]);
            $now = Clock::utcNow();
            $insert = $pdo->prepare('INSERT INTO account_tags (account_id, tag_id, created_at) VALUES (?, ?, ?)');
            foreach ($ids as $id) {
                $insert->execute([$accountId, $id, $now]);
            }
        });

        $after = $this->tagsByAccount()[$accountId] ?? [];
        AuditService::log(
            'account.tags',
            'account',
            (string) $accountId,
            '给账号「' . $account['name'] . '」设置标签：' . ($after === [] ? '（清空）' : implode('、', array_column($after, 'name'))),
            ['tags' => array_column($before, 'name')],
            ['tags' => array_column($after, 'name')]
        );

        return ['account_id' => $accountId, 'tags' => $after];
    }

    private function presentOne(int $id): array
    {
        foreach ($this->listAll() as $tag) {
            if ($tag['id'] === $id) {
                return $tag;
            }
        }
        throw ApiException::notFound('标签不存在');
    }
}
