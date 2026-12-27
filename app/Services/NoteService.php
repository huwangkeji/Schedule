<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Schema;
use App\Support\IdList;

/**
 * 便签：标题 + 正文 + 待办清单 + 颜色 + 置顶。
 * 列表顺序：置顶优先，再按最后修改时间倒序。
 */
final class NoteService
{
    /** 允许的颜色；空字符串表示默认白色。 */
    public const COLORS = ['', 'yellow', 'green', 'blue', 'pink', 'purple'];

    private const MAX_ITEMS = 200;
    private const MAX_ITEM_TEXT = 500;
    private const MAX_TITLE = 200;
    private const MAX_BODY = 20000;

    public function __construct()
    {
        Schema::ensureNotes();
    }

    public function listAll(): array
    {
        $rows = Db::pdo()->query(
            'SELECT id, title, body, color, items_json, pinned, version, created_at, updated_at
             FROM notes ORDER BY pinned DESC, updated_at DESC, id DESC'
        )->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->present($row);
        }
        return $out;
    }

    public function create(array $payload): array
    {
        $data = $this->normalize($payload, []);
        if ($data['title'] === '' && $data['body'] === '' && $data['items'] === []) {
            throw ApiException::unprocessable('便签内容不能为空');
        }

        $now = Clock::utcNow();
        $stmt = Db::pdo()->prepare(
            'INSERT INTO notes (title, body, color, items_json, pinned, version, created_at, updated_at)
             VALUES (?, ?, ?, ?, 0, 1, ?, ?)'
        );
        $stmt->execute([
            $data['title'],
            $data['body'],
            $data['color'],
            $this->encodeItems($data['items']),
            $now,
            $now,
        ]);
        return $this->find((int) Db::pdo()->lastInsertId());
    }

    public function update(int $id, array $payload): array
    {
        $pdo = Db::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, title, body, color, items_json, pinned, version, created_at, updated_at
             FROM notes WHERE id = ? FOR UPDATE'
        );
        $stmt->execute([$id]);
        $note = $stmt->fetch();
        if ($note === false) {
            throw ApiException::notFound('便签不存在');
        }

        if (array_key_exists('version', $payload) && $payload['version'] !== null && $payload['version'] !== '') {
            if ((int) $payload['version'] !== (int) $note['version']) {
                throw ApiException::conflict('便签已在其他设备修改，请刷新后重试', [
                    'id' => $id,
                    'version' => (int) $note['version'],
                    'note' => $this->present($note),
                ]);
            }
        }

        $data = $this->normalize($payload, [
            'title' => (string) $note['title'],
            'body' => (string) $note['body'],
            'color' => (string) $note['color'],
            'items' => Repo::decodeJson($note['items_json']) ?: [],
        ]);
        $pinned = array_key_exists('pinned', $payload)
            ? ((bool) $payload['pinned'] ? 1 : 0)
            : (int) $note['pinned'];

        $now = Clock::utcNow();
        $pdo->prepare(
            'UPDATE notes
             SET title = ?, body = ?, color = ?, items_json = ?, pinned = ?, version = version + 1, updated_at = ?
             WHERE id = ?'
        )->execute([
            $data['title'],
            $data['body'],
            $data['color'],
            $this->encodeItems($data['items']),
            $pinned,
            $now,
            $id,
        ]);

        return $this->find($id);
    }

    public function delete(int $id): array
    {
        $stmt = Db::pdo()->prepare('DELETE FROM notes WHERE id = ?');
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            throw ApiException::notFound('便签不存在');
        }
        return ['deleted' => true, 'id' => $id];
    }

    /**
     * 批量置顶 / 取消置顶：只动 pinned，不改内容、不改排序用的 updated_at，也不碰版本号
     * （别的设备上正开着编辑的便签不会被顶掉，它保存时照样能存上）。
     * 返回真正改动的条数。
     */
    public function batchPin(array $ids, bool $pinned): int
    {
        $ids = IdList::clean($ids);
        if ($ids === []) {
            return 0;
        }
        $flag = $pinned ? 1 : 0;
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = Db::pdo()->prepare(
            "UPDATE notes SET pinned = ? WHERE id IN ({$placeholders}) AND pinned <> ?"
        );
        $stmt->execute(array_merge([$flag], $ids, [$flag]));
        return $stmt->rowCount();
    }

    /** 批量删便签。返回真正删掉的条数。 */
    public function batchDelete(array $ids): int
    {
        $ids = IdList::clean($ids);
        if ($ids === []) {
            return 0;
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = Db::pdo()->prepare("DELETE FROM notes WHERE id IN ({$placeholders})");
        $stmt->execute($ids);
        return $stmt->rowCount();
    }

    private function find(int $id): array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT id, title, body, color, items_json, pinned, version, created_at, updated_at
             FROM notes WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('便签不存在');
        }
        return $this->present($row);
    }

    /**
     * 归一化输入；未出现的字段沿用当前值（支持只改置顶这类局部更新）。
     */
    private function normalize(array $payload, array $current): array
    {
        $title = array_key_exists('title', $payload)
            ? trim((string) $payload['title'])
            : (string) ($current['title'] ?? '');
        if (mb_strlen($title) > self::MAX_TITLE) {
            throw ApiException::unprocessable('便签标题不能超过 ' . self::MAX_TITLE . ' 个字');
        }

        $body = array_key_exists('body', $payload)
            ? trim((string) $payload['body'])
            : (string) ($current['body'] ?? '');
        if (mb_strlen($body) > self::MAX_BODY) {
            throw ApiException::unprocessable('便签内容过长');
        }

        $color = array_key_exists('color', $payload)
            ? (string) $payload['color']
            : (string) ($current['color'] ?? '');
        if (!in_array($color, self::COLORS, true)) {
            throw ApiException::unprocessable('便签颜色不正确');
        }

        $items = array_key_exists('items', $payload)
            ? $this->normalizeItems($payload['items'])
            : $this->normalizeItems($current['items'] ?? []);

        return ['title' => $title, 'body' => $body, 'color' => $color, 'items' => $items];
    }

    /**
     * 待办清单：[{text, done}]。空文本的条目直接丢弃，避免留下一排空行。
     */
    private function normalizeItems($raw): array
    {
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw)) {
            throw ApiException::unprocessable('待办清单格式不正确');
        }
        if (count($raw) > self::MAX_ITEMS) {
            throw ApiException::unprocessable('待办清单最多 ' . self::MAX_ITEMS . ' 项');
        }

        $out = [];
        foreach (array_values($raw) as $index => $item) {
            if (!is_array($item)) {
                throw ApiException::unprocessable('待办清单第 ' . ($index + 1) . ' 项格式不正确');
            }
            $text = trim((string) ($item['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > self::MAX_ITEM_TEXT) {
                throw ApiException::unprocessable('待办内容不能超过 ' . self::MAX_ITEM_TEXT . ' 个字');
            }
            $out[] = ['text' => $text, 'done' => !empty($item['done'])];
        }
        return $out;
    }

    private function encodeItems(array $items): ?string
    {
        return $items === [] ? null : Repo::encodeJson($items);
    }

    private function present(array $row): array
    {
        $items = Repo::decodeJson($row['items_json'] ?? null) ?: [];
        $clean = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $text = trim((string) ($item['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $clean[] = ['text' => $text, 'done' => !empty($item['done'])];
        }

        return [
            'id' => (int) $row['id'],
            'title' => (string) ($row['title'] ?? ''),
            'body' => (string) $row['body'],
            'color' => (string) ($row['color'] ?? ''),
            'items' => $clean,
            'pinned' => (bool) $row['pinned'],
            'version' => (int) $row['version'],
            'created_at' => Clock::toBeijing($row['created_at']),
            'updated_at' => Clock::toBeijing($row['updated_at']),
        ];
    }
}
