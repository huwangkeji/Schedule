<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;

/**
 * 发布助手：时间格到点了，弹一个「复制标题 / 复制正文 / 去后台」的小面板。
 *
 * 定位不变：排期本只帮你把内容备好、记录你「已经跳转过」，绝不替你去任何平台发东西。
 * 平台后台地址存在 platforms.backend_url 里（010 迁移），没配就不显示「去后台」。
 */
final class PublishService
{
    private ?bool $ready = null;

    private ?bool $hasBackendUrl = null;

    public function ready(): bool
    {
        if ($this->ready === null) {
            try {
                Db::pdo()->query('SELECT 1 FROM slot_publish LIMIT 1');
                $this->ready = true;
            } catch (\PDOException $e) {
                $this->ready = false;
            }
        }
        return $this->ready;
    }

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

    /**
     * 一批时间格的「已跳转」记录。表没建时安静返回空。
     *
     * @param array<int> $slotIds
     * @return array<int, array{opened_at:?string, opened_count:int}>
     */
    public function forSlots(array $slotIds): array
    {
        if ($slotIds === [] || !$this->ready()) {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', $slotIds)));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        try {
            $stmt = Db::pdo()->prepare(
                "SELECT slot_id, opened_at, opened_count FROM slot_publish WHERE slot_id IN ($marks)"
            );
            $stmt->execute($ids);
        } catch (\PDOException $e) {
            return [];
        }

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(int) $row['slot_id']] = [
                'opened_at' => Clock::toBeijing($row['opened_at']),
                'opened_count' => (int) $row['opened_count'],
            ];
        }
        return $out;
    }

    /** 平台后台地址：platform_id => url。列没加时返回空。 */
    public function backendUrls(): array
    {
        if (!$this->hasBackendUrlColumn()) {
            return [];
        }
        try {
            $rows = Db::pdo()->query('SELECT id, backend_url FROM platforms')->fetchAll();
        } catch (\PDOException $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $url = trim((string) ($row['backend_url'] ?? ''));
            if ($url !== '') {
                $out[(int) $row['id']] = $url;
            }
        }
        return $out;
    }

    /** 打开发布助手：记一次「已跳转」，把标题、正文、封面、后台地址都备好返回。 */
    public function open(int $slotId): array
    {
        if ($slotId <= 0) {
            throw ApiException::unprocessable('时间格编号不正确');
        }

        $backendColumn = $this->hasBackendUrlColumn() ? 'p.backend_url' : 'NULL AS backend_url';
        $stmt = Db::pdo()->prepare(
            "SELECT s.id, s.minute_of_day, s.checked_at,
                    dp.plan_date, dp.account_id, dp.day_type,
                    a.name AS account_name, a.platform_id,
                    p.name AS platform_name, $backendColumn,
                    sc.title AS content_title, sc.body AS content_body,
                    sc.cover_url AS content_cover, sc.note AS content_note
             FROM slots s
             JOIN day_plans dp ON dp.id = s.plan_id
             JOIN accounts a ON a.id = dp.account_id
             JOIN platforms p ON p.id = a.platform_id
             LEFT JOIN slot_contents sc ON sc.slot_id = s.id
             WHERE s.id = ?"
        );
        $stmt->execute([$slotId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('这个时间格不存在（排期可能已经被重排了）');
        }

        $openedAt = null;
        $openedCount = 0;
        if ($this->ready()) {
            $pdo = Db::pdo();
            $now = Clock::utcNow();
            $pdo->prepare(
                'INSERT INTO slot_publish (slot_id, opened_at, opened_count, updated_at)
                 VALUES (?, ?, 1, ?)
                 ON DUPLICATE KEY UPDATE opened_count = opened_count + 1, updated_at = VALUES(updated_at)'
            )->execute([$slotId, $now, $now]);

            $find = $pdo->prepare('SELECT opened_at, opened_count FROM slot_publish WHERE slot_id = ?');
            $find->execute([$slotId]);
            $publish = $find->fetch();
            if ($publish !== false) {
                $openedAt = Clock::toBeijing($publish['opened_at']);
                $openedCount = (int) $publish['opened_count'];
            }
        }

        $title = trim((string) ($row['content_title'] ?? ''));
        $body = (string) ($row['content_body'] ?? '');
        $backendUrl = trim((string) ($row['backend_url'] ?? ''));

        AuditService::log(
            'slot.publish',
            'slot',
            (string) $slotId,
            sprintf('打开发布助手：%s %s %s', $row['account_name'], $row['plan_date'], Clock::minuteToTime((int) $row['minute_of_day'])),
            null,
            ['slot_id' => $slotId, 'opened_count' => $openedCount, 'has_content' => $title !== '' || $body !== '']
        );

        return [
            'slot_id' => $slotId,
            'date' => (string) $row['plan_date'],
            'time' => Clock::minuteToTime((int) $row['minute_of_day']),
            'account_id' => (int) $row['account_id'],
            'account_name' => (string) $row['account_name'],
            'platform_id' => (int) $row['platform_id'],
            'platform_name' => (string) $row['platform_name'],
            'title' => $title,
            'body' => $body,
            'cover_url' => $row['content_cover'] ?? null,
            'note' => $row['content_note'] ?? null,
            'has_content' => $title !== '' || trim($body) !== '',
            'backend_url' => $backendUrl === '' ? null : $backendUrl,
            'checked' => $row['checked_at'] !== null,
            'checked_at' => Clock::toBeijing($row['checked_at']),
            'opened_at' => $openedAt,
            'opened_count' => $openedCount,
        ];
    }
}
