<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Schema;
use App\Support\IdList;

/**
 * 排期格内容槽 + 内容库。
 *
 * 两条铁律：
 * 1. 内容槽与勾选完全解耦——这里只写 slot_contents，不碰 day_plans.version，
 *    所以填内容不会影响勾选、批量排期、重排、撤销任何现有操作。
 * 2. 从内容库挂内容是「复制一份」——内容库条目本身一个字都不改（引用而非移动）。
 */
final class ContentService
{
    public const MAX_TITLE = 200;
    public const MAX_BODY = 2000;
    public const MAX_URL = 500;
    public const MAX_NOTE = 255;
    public const MAX_TAGS = 255;
    public const SOURCES = ['manual', 'library', 'reuse'];
    /** 内容库页面默认每页条数。 */
    public const DEFAULT_PER_PAGE = 15;

    /** 「同时间档」：计划时间相差不超过这么多分钟才算同一档。 */
    private const REUSE_WINDOW = 60;

    public function __construct()
    {
        Schema::ensureContent();
    }

    // ------------------------------------------------------------ 时间格内容

    /**
     * 批量取时间格内容：slot_id => 内容。没有内容的格子不出现在结果里。
     *
     * @param array<int> $slotIds
     * @return array<int, array>
     */
    public function forSlots(array $slotIds): array
    {
        $ids = [];
        foreach ($slotIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }
        $ids = array_values($ids);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = Db::pdo()->prepare(
            "SELECT id, slot_id, title, body, cover_url, note, source, library_id, created_at, updated_at
             FROM slot_contents WHERE slot_id IN ({$placeholders})"
        );
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(int) $row['slot_id']] = $this->present($row);
        }
        return $out;
    }

    public function forSlot(int $slotId): ?array
    {
        $map = $this->forSlots([$slotId]);
        return $map[$slotId] ?? null;
    }

    /**
     * 写入时间格内容（PATCH /api/slots/{id}/content）。
     * 带 library_id 时从内容库复制一份；标题、正文、封面全空等于清空。
     * $source 只给内部用（复用上次），接口调用永远是 manual / library。
     */
    public function saveSlot(int $slotId, array $payload, string $source = 'manual'): array
    {
        if (!in_array($source, self::SOURCES, true)) {
            $source = 'manual';
        }
        $this->requireSlot($slotId);

        $libraryId = null;
        if (array_key_exists('library_id', $payload) && $payload['library_id'] !== null && $payload['library_id'] !== '') {
            $libraryId = $this->intValue($payload['library_id'], 'library_id');
            $library = $this->findLibrary($libraryId);
            $data = [
                'title' => (string) $library['title'],
                'body' => (string) ($library['body'] ?? ''),
                'cover_url' => $library['cover_url'] !== null && $library['cover_url'] !== '' ? (string) $library['cover_url'] : null,
                'note' => $this->optString($payload['note'] ?? null, self::MAX_NOTE, '备注'),
                'source' => 'library',
            ];
        } else {
            $data = [
                'title' => $this->optString($payload['title'] ?? null, self::MAX_TITLE, '标题') ?? '',
                'body' => $this->optString($payload['body'] ?? null, self::MAX_BODY, '正文') ?? '',
                'cover_url' => $this->optUrl($payload['cover_url'] ?? null),
                'note' => $this->optString($payload['note'] ?? null, self::MAX_NOTE, '备注'),
                'source' => $source === 'reuse' ? 'reuse' : 'manual',
            ];
        }

        $empty = $data['title'] === '' && $data['body'] === '' && $data['cover_url'] === null;

        return Db::tx(function () use ($slotId, $data, $libraryId, $empty): array {
            $pdo = Db::pdo();
            $stmt = $pdo->prepare('SELECT id FROM slot_contents WHERE slot_id = ? FOR UPDATE');
            $stmt->execute([$slotId]);
            $existing = $stmt->fetch();

            if ($empty) {
                if ($existing !== false) {
                    $pdo->prepare('DELETE FROM slot_contents WHERE slot_id = ?')->execute([$slotId]);
                }
                return ['slot_id' => $slotId, 'content' => null, 'cleared' => true];
            }

            $now = Clock::utcNow();
            if ($existing !== false) {
                $pdo->prepare(
                    'UPDATE slot_contents
                     SET title = ?, body = ?, cover_url = ?, note = ?, source = ?, library_id = ?, updated_at = ?
                     WHERE slot_id = ?'
                )->execute([
                    $data['title'],
                    $data['body'],
                    $data['cover_url'],
                    $data['note'],
                    $data['source'],
                    $libraryId,
                    $now,
                    $slotId,
                ]);
            } else {
                $pdo->prepare(
                    'INSERT INTO slot_contents (slot_id, title, body, cover_url, note, source, library_id, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $slotId,
                    $data['title'],
                    $data['body'],
                    $data['cover_url'],
                    $data['note'],
                    $data['source'],
                    $libraryId,
                    $now,
                    $now,
                ]);
            }

            return ['slot_id' => $slotId, 'content' => $this->forSlot($slotId), 'cleared' => false];
        });
    }

    /**
     * 复用该账号上一次同时间档的内容（POST /api/slots/{id}/content/reuse）。
     * 只往前找：更早的日期，或同一天里更早的时间格。
     */
    public function reuseSlot(int $slotId): array
    {
        $slot = $this->requireSlot($slotId);
        $pdo = Db::pdo();
        $stmt = $pdo->prepare(
            'SELECT sc.title, sc.body, sc.cover_url, sc.note, dp.plan_date, s.minute_of_day
             FROM slot_contents sc
             JOIN slots s ON s.id = sc.slot_id
             JOIN day_plans dp ON dp.id = s.plan_id
             WHERE dp.account_id = ?
               AND s.id <> ?
               AND (dp.plan_date < ? OR (dp.plan_date = ? AND s.minute_of_day < ?))
               AND ABS(CAST(s.minute_of_day AS SIGNED) - CAST(? AS SIGNED)) <= ?
             ORDER BY dp.plan_date DESC, s.minute_of_day DESC
             LIMIT 1'
        );
        $stmt->execute([
            (int) $slot['account_id'],
            $slotId,
            (string) $slot['plan_date'],
            (string) $slot['plan_date'],
            (int) $slot['minute_of_day'],
            (int) $slot['minute_of_day'],
            self::REUSE_WINDOW,
        ]);
        $found = $stmt->fetch();
        if ($found === false) {
            throw ApiException::unprocessable('这个账号在这个时间档还没有可复用的内容，先手工填一条');
        }

        $result = $this->saveSlot($slotId, [
            'title' => (string) $found['title'],
            'body' => (string) ($found['body'] ?? ''),
            'cover_url' => $found['cover_url'],
            'note' => $found['note'],
        ], 'reuse');
        $result['reused_from'] = [
            'date' => (string) $found['plan_date'],
            'time' => Clock::minuteToTime((int) $found['minute_of_day']),
        ];
        return $result;
    }

    public function clearSlot(int $slotId): array
    {
        $this->requireSlot($slotId);
        Db::pdo()->prepare('DELETE FROM slot_contents WHERE slot_id = ?')->execute([$slotId]);
        return ['slot_id' => $slotId, 'content' => null, 'cleared' => true];
    }

    // ------------------------------------------------------------ 内容库

    /**
     * 内容库列表：支持搜索、按账号筛选、分页。
     * account_id：all（默认）/ general（只要通用）/ 具体账号 id；with_general=1 时把通用的一起带上。
     * 传了 page 才分页（内容库页面）；不传就按老规矩取前 N 条（时间格里的「从内容库选」还在用）。
     */
    public function listLibrary(array $query): array
    {
        Schema::ensureContent();
        $columnsReady = Schema::ensureContentColumns();

        $where = [];
        $params = [];

        $account = $query['account_id'] ?? 'all';
        $withGeneral = !empty($query['with_general']);
        if ($account === 'general') {
            $where[] = 'cl.account_id IS NULL';
        } elseif ($account !== null && $account !== '' && $account !== 'all') {
            $accountId = $this->intValue($account, 'account_id');
            if ($withGeneral) {
                $where[] = '(cl.account_id = ? OR cl.account_id IS NULL)';
                $params[] = $accountId;
            } else {
                $where[] = 'cl.account_id = ?';
                $params[] = $accountId;
            }
        }

        $q = isset($query['q']) ? trim((string) $query['q']) : '';
        if ($q !== '') {
            if (mb_strlen($q) > 100) {
                throw ApiException::unprocessable('搜索词超过 100 个字符');
            }
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where[] = '(cl.title LIKE ? OR cl.body LIKE ? OR cl.tags LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $paged = isset($query['page']) && $query['page'] !== '';
        $perPage = 50;
        if (isset($query['per_page']) && $query['per_page'] !== '') {
            $perPage = $this->intValue($query['per_page'], 'per_page');
            if ($perPage < 1 || $perPage > 200) {
                throw ApiException::unprocessable('每页条数必须在 1 到 200 之间');
            }
        } elseif ($paged) {
            $perPage = self::DEFAULT_PER_PAGE;
        } elseif (isset($query['limit']) && $query['limit'] !== '') {
            $perPage = $this->intValue($query['limit'], 'limit');
            if ($perPage < 1 || $perPage > 200) {
                throw ApiException::unprocessable('limit 必须在 1 到 200 之间');
            }
        }

        $page = 1;
        if ($paged) {
            $page = $this->intValue($query['page'], 'page');
            if ($page < 1) {
                throw ApiException::unprocessable('页码必须大于等于 1');
            }
        }

        $total = null;
        $pages = 1;
        if ($paged) {
            $countStmt = Db::pdo()->prepare(
                'SELECT COUNT(*) FROM content_library cl' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '')
            );
            $countStmt->execute($params);
            $total = (int) $countStmt->fetchColumn();
            $pages = max(1, (int) ceil($total / $perPage));
            if ($page > $pages) {
                $page = $pages; // 删完最后一条后自动落回上一页，不会出现空白页
            }
        }
        $offset = $paged ? ($page - 1) * $perPage : 0;

        $sql = 'SELECT ' . $this->libraryColumns($columnsReady) . '
                FROM content_library cl
                LEFT JOIN accounts a ON a.id = cl.account_id
                LEFT JOIN platforms p ON p.id = a.platform_id'
            . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY cl.updated_at DESC, cl.id DESC LIMIT ' . $perPage
            . ($offset > 0 ? ' OFFSET ' . $offset : '');

        $stmt = Db::pdo()->prepare($sql);
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->presentLibrary($row);
        }

        $result = ['contents' => $out, 'count' => count($out)];
        if ($paged) {
            $result['total'] = $total;
            $result['page'] = $page;
            $result['per_page'] = $perPage;
            $result['total_pages'] = $pages;
        }
        return $result;
    }

    /** 标记已发 / 取消已发：只记时间，不动内容本身，也不改排序用的 updated_at。 */
    public function setPublished(int $id, bool $published): array
    {
        Schema::ensureContent();
        if (!Schema::ensureContentColumns()) {
            throw ApiException::unprocessable(
                '内容库还缺「已发标记」字段：请在 phpMyAdmin 里执行 database/migrations/014_content_analysis.sql'
            );
        }
        $this->findLibrary($id);
        Db::pdo()->prepare('UPDATE content_library SET published_at = ? WHERE id = ?')
            ->execute([$published ? Clock::utcNow() : null, $id]);
        return $this->findLibrary($id);
    }

    /**
     * 批量标记已发 / 取消已发：只动 published_at，不改内容，也不改排序用的 updated_at。
     * 返回真正改动的条数（本来就是已发的不会再算一次）。
     */
    public function batchSetPublished(array $ids, bool $published): int
    {
        Schema::ensureContent();
        if (!Schema::ensureContentColumns()) {
            throw ApiException::unprocessable(
                '内容库还缺「已发标记」字段：请在 phpMyAdmin 里执行 database/migrations/014_content_analysis.sql'
            );
        }
        $ids = IdList::clean($ids);
        if ($ids === []) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        if ($published) {
            $stmt = Db::pdo()->prepare(
                "UPDATE content_library SET published_at = ? WHERE id IN ({$placeholders}) AND published_at IS NULL"
            );
            $stmt->execute(array_merge([Clock::utcNow()], $ids));
        } else {
            $stmt = Db::pdo()->prepare(
                "UPDATE content_library SET published_at = NULL WHERE id IN ({$placeholders}) AND published_at IS NOT NULL"
            );
            $stmt->execute($ids);
        }
        return $stmt->rowCount();
    }

    /** 列表与详情共用的字段：新列没补上时就不查，页面照常能用。 */
    private function libraryColumns(bool $columnsReady): string
    {
        $columns = 'cl.id, cl.account_id, cl.title, cl.body, cl.cover_url, cl.tags, cl.created_at, cl.updated_at,
                    a.name AS account_name, p.name AS platform_name';
        if ($columnsReady) {
            $columns .= ', cl.published_at, cl.analysis_status, cl.analysis_requested_at, cl.analysis_started_at,
                          cl.analysis_finished_at, cl.analysis_error, cl.analysis_model, cl.analysis_score, cl.analysis_heat';
        }
        return $columns;
    }

    public function createLibrary(array $payload): array
    {
        $data = $this->normalizeLibrary($payload, null);
        if ($data['title'] === '' && $data['body'] === '') {
            throw ApiException::unprocessable('标题和正文不能同时为空');
        }
        $now = Clock::utcNow();
        $stmt = Db::pdo()->prepare(
            'INSERT INTO content_library (account_id, title, body, cover_url, tags, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['account_id'],
            $data['title'],
            $data['body'],
            $data['cover_url'],
            $data['tags'],
            $now,
            $now,
        ]);
        return $this->findLibrary((int) Db::pdo()->lastInsertId());
    }

    public function updateLibrary(int $id, array $payload): array
    {
        $current = $this->findLibrary($id);
        $data = $this->normalizeLibrary($payload, $current);
        if ($data['title'] === '' && $data['body'] === '') {
            throw ApiException::unprocessable('标题和正文不能同时为空');
        }
        Db::pdo()->prepare(
            'UPDATE content_library SET account_id = ?, title = ?, body = ?, cover_url = ?, tags = ?, updated_at = ? WHERE id = ?'
        )->execute([
            $data['account_id'],
            $data['title'],
            $data['body'],
            $data['cover_url'],
            $data['tags'],
            Clock::utcNow(),
            $id,
        ]);
        return $this->findLibrary($id);
    }

    /** 删内容库条目：已经挂到时间格上的内容是复制的一份，不受影响。 */
    public function deleteLibrary(int $id): array
    {
        $this->findLibrary($id);
        Db::pdo()->prepare('DELETE FROM content_library WHERE id = ?')->execute([$id]);
        return ['deleted' => true, 'id' => $id];
    }

    /**
     * 批量删内容库条目：已经挂到时间格上的内容是复制的一份，不受影响；
     * 分析结果跟内容在同一行，一起删掉。返回真正删掉的条数。
     */
    public function batchDeleteLibrary(array $ids): int
    {
        Schema::ensureContent();
        $ids = IdList::clean($ids);
        if ($ids === []) {
            return 0;
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = Db::pdo()->prepare("DELETE FROM content_library WHERE id IN ({$placeholders})");
        $stmt->execute($ids);
        return $stmt->rowCount();
    }

    // ------------------------------------------------------------ 内部

    private function requireSlot(int $slotId): array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT s.id, s.plan_id, s.minute_of_day, dp.account_id, dp.plan_date
             FROM slots s JOIN day_plans dp ON dp.id = s.plan_id
             WHERE s.id = ?'
        );
        $stmt->execute([$slotId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('时间格不存在');
        }
        return $row;
    }

    private function findLibrary(int $id): array
    {
        Schema::ensureContent();
        $stmt = Db::pdo()->prepare(
            'SELECT ' . $this->libraryColumns(Schema::ensureContentColumns()) . '
             FROM content_library cl
             LEFT JOIN accounts a ON a.id = cl.account_id
             LEFT JOIN platforms p ON p.id = a.platform_id
             WHERE cl.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('内容库条目不存在');
        }
        return $this->presentLibrary($row);
    }

    /** 更新时没给的字段沿用原值。 */
    private function normalizeLibrary(array $payload, ?array $current): array
    {
        $pick = static function (string $key, $fallback) use ($payload) {
            return array_key_exists($key, $payload) ? $payload[$key] : $fallback;
        };

        $accountId = $pick('account_id', $current === null ? null : $current['account_id']);
        if ($accountId !== null && $accountId !== '') {
            $accountId = $this->intValue($accountId, 'account_id');
            Repo::requireAccount($accountId);
        } else {
            $accountId = null;
        }

        $title = $this->optString($pick('title', $current === null ? null : $current['title']), self::MAX_TITLE, '标题') ?? '';
        $body = $this->optString($pick('body', $current === null ? null : $current['body']), self::MAX_BODY, '正文') ?? '';
        $cover = $this->optUrl($pick('cover_url', $current === null ? null : $current['cover_url']));
        $tags = $this->optString($pick('tags', $current === null ? null : $current['tags']), self::MAX_TAGS, '标签');

        return [
            'account_id' => $accountId,
            'title' => $title,
            'body' => $body,
            'cover_url' => $cover,
            'tags' => $tags,
        ];
    }

    private function present(array $row): array
    {
        $title = (string) $row['title'];
        $body = (string) ($row['body'] ?? '');
        return [
            'id' => (int) $row['id'],
            'slot_id' => (int) $row['slot_id'],
            'title' => $title,
            'body' => $body,
            'cover_url' => $row['cover_url'] !== null && $row['cover_url'] !== '' ? (string) $row['cover_url'] : null,
            'note' => $row['note'] !== null && $row['note'] !== '' ? (string) $row['note'] : null,
            'source' => (string) $row['source'],
            'library_id' => $row['library_id'] === null ? null : (int) $row['library_id'],
            'summary' => $this->summary($title, $body),
            'updated_at' => Clock::toBeijing($row['updated_at']),
        ];
    }

    private function presentLibrary(array $row): array
    {
        $title = (string) $row['title'];
        $body = (string) ($row['body'] ?? '');
        $out = [
            'id' => (int) $row['id'],
            'account_id' => $row['account_id'] === null ? null : (int) $row['account_id'],
            'account_name' => $row['account_name'] ?? null,
            'platform_name' => $row['platform_name'] ?? null,
            'title' => $title,
            'body' => $body,
            'cover_url' => $row['cover_url'] !== null && $row['cover_url'] !== '' ? (string) $row['cover_url'] : null,
            'tags' => $row['tags'] !== null && $row['tags'] !== '' ? (string) $row['tags'] : null,
            'summary' => $this->summary($title, $body),
            'created_at' => Clock::toBeijing($row['created_at']),
            'updated_at' => Clock::toBeijing($row['updated_at']),
            // V1.7.1：已发标记 + AI 分析。新列没补上时统一给空值，前端照常能用
            'published' => false,
            'published_at' => null,
            'analysis_status' => 'none',
            'analysis_score' => null,
            'analysis_heat' => null,
            'analysis_error' => null,
            'analysis_model' => null,
            'analysis_requested_at' => null,
            'analysis_finished_at' => null,
        ];

        if (array_key_exists('analysis_status', $row)) {
            $publishedAt = $row['published_at'] ?? null;
            $out['published'] = $publishedAt !== null && $publishedAt !== '';
            $out['published_at'] = $out['published'] ? Clock::toBeijing($publishedAt) : null;
            $out['analysis_status'] = (string) ($row['analysis_status'] ?? 'none');
            $out['analysis_score'] = $row['analysis_score'] === null ? null : (int) $row['analysis_score'];
            $out['analysis_heat'] = $row['analysis_heat'] === null ? null : (int) $row['analysis_heat'];
            $out['analysis_error'] = ($row['analysis_error'] ?? null) !== null && $row['analysis_error'] !== ''
                ? (string) $row['analysis_error'] : null;
            $out['analysis_model'] = ($row['analysis_model'] ?? null) !== null && $row['analysis_model'] !== ''
                ? (string) $row['analysis_model'] : null;
            $out['analysis_requested_at'] = ($row['analysis_requested_at'] ?? null) !== null
                ? Clock::toBeijing($row['analysis_requested_at']) : null;
            $out['analysis_finished_at'] = ($row['analysis_finished_at'] ?? null) !== null
                ? Clock::toBeijing($row['analysis_finished_at']) : null;
        }

        return $out;
    }

    /** 行内摘要：标题优先，没有标题就取正文前 20 个字。 */
    private function summary(string $title, string $body): string
    {
        if (trim($title) !== '') {
            return $title;
        }
        $flat = trim((string) preg_replace('/\s+/u', ' ', $body));
        if ($flat === '') {
            return '';
        }
        return mb_strlen($flat) > 20 ? mb_substr($flat, 0, 20) . '…' : $flat;
    }

    private function optString($value, int $max, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_numeric($value)) {
            throw ApiException::unprocessable($label . '类型不正确');
        }
        $text = trim((string) $value);
        if (mb_strlen($text) > $max) {
            throw ApiException::unprocessable($label . '超过 ' . $max . ' 个字符');
        }
        return $text === '' ? null : $text;
    }

    /** 封面图只允许 https:// 开头：前端会直接拿它当 src 用。 */
    private function optUrl($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw ApiException::unprocessable('封面图地址类型不正确');
        }
        $url = trim($value);
        if (mb_strlen($url) > self::MAX_URL) {
            throw ApiException::unprocessable('封面图地址超过 ' . self::MAX_URL . ' 个字符');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || (string) ($parts['host'] ?? '') === '') {
            throw ApiException::unprocessable('封面图地址只允许 https:// 开头的链接');
        }
        return $url;
    }

    private function intValue($value, string $key): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value)) {
            return (int) $value;
        }
        throw ApiException::unprocessable('参数 ' . $key . ' 必须是整数');
    }
}
