<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;

/**
 * 目标：这一周 / 这一月打算发多少条。
 *
 * account_id = 0 表示「全部账号」。进度是实时算的（数已勾选的时间格），
 * 剩余天数按自然日算，含今天；周期已经过去就显示 0 天。
 */
final class GoalService
{
    public const SCOPES = ['week', 'month'];

    public const SCOPE_LABELS = [
        'week' => '本周',
        'month' => '本月',
    ];

    private ?bool $ready = null;

    private function ready(): bool
    {
        if ($this->ready === null) {
            try {
                Db::pdo()->query('SELECT 1 FROM goals LIMIT 1');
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
            throw ApiException::unprocessable('数据库里还没有目标表：请先在 phpMyAdmin 执行升级 SQL（009_goals）');
        }
    }

    public function normalizeScope(string $scope): string
    {
        $scope = strtolower(trim($scope));
        if (!in_array($scope, self::SCOPES, true)) {
            throw ApiException::unprocessable('目标周期只能是 week（本周）或 month（本月）');
        }
        return $scope;
    }

    /** 周取周一，月取 1 号。传入的日期落在周期中间也没关系，会自动对齐。 */
    public function periodStart(string $scope, ?string $date = null): string
    {
        $date = $date === null || trim($date) === '' ? Clock::today() : trim($date);
        if (!Clock::isValidDate($date)) {
            throw ApiException::unprocessable('日期格式不对，应该是 2026-12-24 这种写法');
        }
        return $scope === 'week' ? Clock::mondayOf($date) : substr($date, 0, 8) . '01';
    }

    public function periodEnd(string $scope, string $periodStart): string
    {
        if ($scope === 'week') {
            return Clock::addDays($periodStart, 6);
        }
        $nextMonthFirst = (new \DateTimeImmutable($periodStart, Clock::tz()))
            ->modify('first day of next month')
            ->format('Y-m-d');
        return Clock::addDays($nextMonthFirst, -1);
    }

    /** 周期内的计划条数与已发条数。 */
    public function counts(string $scope, string $periodStart, int $accountId): array
    {
        $end = $this->periodEnd($scope, $periodStart);
        $sql = 'SELECT COUNT(s.id) AS total,
                       COALESCE(SUM(CASE WHEN s.checked_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS done
                FROM slots s
                JOIN day_plans dp ON dp.id = s.plan_id
                WHERE dp.plan_date >= ? AND dp.plan_date <= ? AND dp.day_type = \'normal\'';
        $params = [$periodStart, $end];
        if ($accountId > 0) {
            $sql .= ' AND dp.account_id = ?';
            $params[] = $accountId;
        }
        $stmt = Db::pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch() ?: ['total' => 0, 'done' => 0];
        return ['total' => (int) $row['total'], 'done' => (int) $row['done'], 'period_end' => $end];
    }

    /** 进度：已发 / 目标、还差多少、还剩几天、按进度现在应该发到多少。 */
    public function progress(string $scope, string $periodStart, int $accountId, int $targetCount): array
    {
        $counts = $this->counts($scope, $periodStart, $accountId);
        $end = $counts['period_end'];
        $today = Clock::today();
        $tz = Clock::tz();

        $start = new \DateTimeImmutable($periodStart, $tz);
        $finish = new \DateTimeImmutable($end, $tz);
        $now = new \DateTimeImmutable($today, $tz);

        $daysTotal = (int) $start->diff($finish)->days + 1;
        $daysLeft = $today > $end ? 0 : (int) $now->diff($finish)->days + 1;
        $daysPassed = $today < $periodStart ? 0 : min($daysTotal, (int) $start->diff($now)->days + 1);
        $expected = $daysPassed > 0 && $daysTotal > 0
            ? (int) floor($targetCount * $daysPassed / $daysTotal)
            : 0;

        $done = $counts['done'];
        return [
            'planned' => $counts['total'],
            'done' => $done,
            'remaining' => max(0, $targetCount - $done),
            'rate' => Repo::rate($done, $targetCount),
            'days_total' => $daysTotal,
            'days_left' => $daysLeft,
            'days_passed' => $daysPassed,
            'expected' => $expected,
            'on_track' => $done >= $expected,
            'over' => $done > $targetCount,
        ];
    }

    private function present(array $row): array
    {
        $scope = (string) $row['scope'];
        $periodStart = (string) $row['period_start'];
        $accountId = (int) $row['account_id'];
        $target = (int) $row['target_count'];
        $accountName = '全部账号';
        if ($accountId > 0) {
            $account = Repo::accountById($accountId);
            $accountName = $account === null ? '已删除的账号' : (string) $account['name'];
        }

        return [
            'id' => (int) $row['id'],
            'scope' => $scope,
            'scope_label' => self::SCOPE_LABELS[$scope] ?? $scope,
            'period_start' => $periodStart,
            'period_end' => $this->periodEnd($scope, $periodStart),
            'account_id' => $accountId,
            'account_name' => $accountName,
            'target_count' => $target,
            'note' => (string) $row['note'],
            'updated_at' => Clock::toBeijing((string) $row['updated_at']),
            'progress' => $this->progress($scope, $periodStart, $accountId, $target),
        ];
    }

    /** 某个周期内的全部目标（带进度）。表没建时返回空数组，页面照常能用。 */
    public function listForPeriod(string $scope, ?string $periodStart = null): array
    {
        if (!$this->ready()) {
            return [];
        }
        $scope = $this->normalizeScope($scope);
        $start = $this->periodStart($scope, $periodStart);
        $stmt = Db::pdo()->prepare(
            'SELECT id, scope, period_start, account_id, target_count, note, created_at, updated_at
             FROM goals WHERE scope = ? AND period_start = ?
             ORDER BY account_id ASC, id ASC'
        );
        $stmt->execute([$scope, $start]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->present($row);
        }
        return $out;
    }

    /** 全部目标（不带进度），给报表用。 */
    public function listAll(int $limit = 200): array
    {
        if (!$this->ready()) {
            return [];
        }
        $stmt = Db::pdo()->prepare(
            'SELECT id, scope, period_start, account_id, target_count, note, created_at, updated_at
             FROM goals ORDER BY period_start DESC, account_id ASC, id ASC LIMIT ?'
        );
        $stmt->bindValue(1, max(1, min(1000, $limit)), \PDO::PARAM_INT);
        $stmt->execute();
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->present($row);
        }
        return $out;
    }

    public function save(array $payload): array
    {
        $this->requireReady();

        $scope = $this->normalizeScope((string) ($payload['scope'] ?? ''));
        $periodStart = $this->periodStart($scope, isset($payload['period_start']) ? (string) $payload['period_start'] : null);

        $accountId = isset($payload['account_id']) && is_numeric($payload['account_id'])
            ? (int) $payload['account_id']
            : 0;
        if ($accountId < 0) {
            throw ApiException::unprocessable('账号编号不能是负数');
        }
        if ($accountId > 0) {
            Repo::requireAccount($accountId);
        }

        $targetRaw = $payload['target_count'] ?? null;
        if (!is_numeric($targetRaw)) {
            throw ApiException::unprocessable('请填写目标条数');
        }
        $target = (int) $targetRaw;
        if ($target < 1 || $target > 100000) {
            throw ApiException::unprocessable('目标条数要在 1 到 100000 之间');
        }

        $note = isset($payload['note']) ? trim((string) $payload['note']) : '';
        if (mb_strlen($note) > 255) {
            throw ApiException::unprocessable('目标备注不能超过 255 个字符');
        }

        $pdo = Db::pdo();
        $now = Clock::utcNow();
        $stmt = $pdo->prepare(
            'INSERT INTO goals (scope, period_start, account_id, target_count, note, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE target_count = VALUES(target_count), note = VALUES(note), updated_at = VALUES(updated_at)'
        );
        $stmt->execute([$scope, $periodStart, $accountId, $target, $note, $now, $now]);

        $find = $pdo->prepare(
            'SELECT id, scope, period_start, account_id, target_count, note, created_at, updated_at
             FROM goals WHERE scope = ? AND period_start = ? AND account_id = ?'
        );
        $find->execute([$scope, $periodStart, $accountId]);
        $row = $find->fetch();
        if ($row === false) {
            throw ApiException::unprocessable('目标保存失败，请重试');
        }

        $goal = $this->present($row);
        AuditService::log(
            'goal.save',
            'goal',
            (string) $goal['id'],
            sprintf(
                '%s目标（%s 起，%s）：%d 条',
                self::SCOPE_LABELS[$scope] ?? $scope,
                $periodStart,
                $goal['account_name'],
                $target
            ),
            null,
            ['scope' => $scope, 'period_start' => $periodStart, 'account_id' => $accountId, 'target_count' => $target, 'note' => $note]
        );
        return $goal;
    }

    public function delete(int $id): array
    {
        $this->requireReady();
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT id, scope, period_start, account_id, target_count, note FROM goals WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('这个目标不存在或已经删掉了');
        }

        return Db::tx(function () use ($pdo, $id, $row): array {
            $pdo->prepare('DELETE FROM goals WHERE id = ?')->execute([$id]);
            AuditService::log(
                'goal.delete',
                'goal',
                (string) $id,
                sprintf('删除%s目标（%s 起）', self::SCOPE_LABELS[(string) $row['scope']] ?? $row['scope'], $row['period_start']),
                ['scope' => $row['scope'], 'period_start' => $row['period_start'], 'account_id' => (int) $row['account_id'], 'target_count' => (int) $row['target_count']],
                null
            );
            return ['deleted' => true, 'id' => $id];
        });
    }
}
