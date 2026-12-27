<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Support\Punctuality;

/**
 * 数据看板：目标进度、近 N 天趋势、账号横向对比、时段热力图。
 *
 * 口径全部对齐记忆管理页（F3）：
 * - 完成率 = 已勾 / 计划（休息日不进分母）；
 * - 准时率 = 准时的格数 / 能算准时与否的格数（提前勾、跨天补勾都不进分母）；
 * - 趋势里没有排期的日子是「断点」（rate 为 null），不是 0。
 */
final class DashboardService
{
    public const WINDOWS = [7, 14, 30, 60];

    /** 账号数上限：看板一次算太多账号会很慢，超出就提示缩小范围。 */
    private const MAX_ACCOUNTS = 200;

    public function normalizeDays($raw): int
    {
        $days = is_numeric($raw) ? (int) $raw : 30;
        if (!in_array($days, self::WINDOWS, true)) {
            $days = 30;
        }
        return $days;
    }

    /**
     * @return array{account_ids: array<int>, accounts: array<int, array>, tag_id: int, account_id: int}
     */
    private function resolveAccounts(?int $tagId, ?int $accountId): array
    {
        // 看板只看没归档的账号
        $accounts = Repo::accounts(false);

        if ($tagId !== null && $tagId > 0) {
            // accountIdsForTag 返回的是「账号编号 => true」的映射，要用键取；
            // 拿 in_array 去比值会永远取不到（值全是 true），筛完就成空看板了
            $memberIds = (new TagService())->accountIdsForTag($tagId);
            $accounts = array_values(array_filter(
                $accounts,
                static fn (array $a): bool => isset($memberIds[(int) $a['id']])
            ));
        }

        if ($accountId !== null && $accountId > 0) {
            Repo::requireAccount($accountId);
            $accounts = array_values(array_filter(
                $accounts,
                static fn (array $a): bool => (int) $a['id'] === $accountId
            ));
        }

        if (count($accounts) > self::MAX_ACCOUNTS) {
            throw ApiException::unprocessable('账号太多（超过 ' . self::MAX_ACCOUNTS . ' 个），请按标签或单个账号筛选后再看');
        }

        $ids = array_map(static fn (array $a): int => (int) $a['id'], $accounts);
        return [
            'account_ids' => $ids,
            'accounts' => $accounts,
            'tag_id' => $tagId !== null && $tagId > 0 ? $tagId : 0,
            'account_id' => $accountId !== null && $accountId > 0 ? $accountId : 0,
        ];
    }

    public function overview(int $days = 30, ?int $tagId = null, ?int $accountId = null): array
    {
        $days = in_array($days, self::WINDOWS, true) ? $days : 30;
        $scope = $this->resolveAccounts($tagId, $accountId);
        $ids = $scope['account_ids'];
        $accounts = $scope['accounts'];

        $to = Clock::today();
        $from = Clock::addDays($to, -($days - 1));
        $nowMinute = Clock::nowMinute();

        $internal = $this->trend($ids, $from, $to, $days);
        $summary = $this->summarize($internal);
        $trend = array_map(static function (array $day): array {
            unset($day['_on_time'], $day['_counted'], $day['_delay_sum']);
            return $day;
        }, $internal);
        $heatmap = $this->heatmap($ids, $from, $to, $nowMinute);

        // 账号横向对比：直接复用记忆页的指标，口径不会两套
        $memory = new MemoryService();
        $rows = [];
        foreach ($accounts as $account) {
            $id = (int) $account['id'];
            $m = $memory->metrics($id, $days);
            $rows[] = [
                'account_id' => $id,
                'name' => (string) $account['name'],
                'platform_name' => (string) $account['platform_name'],
                'status' => (string) $account['status'],
                'total' => (int) $m['total'],
                'done' => (int) $m['done'],
                'missed' => max(0, (int) $m['total'] - (int) $m['done']),
                'rate' => $m['rate'],
                'on_time_rate' => $m['on_time_rate'],
                'avg_delay_minutes' => $m['avg_delay_minutes'],
                'streak_missed' => (int) $m['streak_missed'],
                'planned_days' => (int) $m['planned_days'],
                'rest_days' => (int) $m['rest_days'],
                'last_full_date' => $m['last_full_date'],
            ];
        }

        $goals = new GoalService();
        $goalWeek = $goals->listForPeriod('week', $to);
        $goalMonth = $goals->listForPeriod('month', $to);

        return [
            'window' => ['days' => $days, 'from' => $from, 'to' => $to],
            'filter' => ['tag_id' => $scope['tag_id'], 'account_id' => $scope['account_id'], 'account_count' => count($ids)],
            'summary' => $summary,
            'trend' => $trend,
            'accounts' => $rows,
            'heatmap' => $heatmap,
            'goals' => ['week' => $goalWeek, 'month' => $goalMonth],
            'generated_at' => Clock::toBeijing(Clock::utcNow()),
        ];
    }

    /**
     * 逐日趋势。休息日（当天所有账号都是 rest）只在 days[] 里标 rest，不进汇总。
     * 返回值带三个内部字段（_on_time / _counted / _delay_sum），对外输出前会去掉。
     *
     * @param array<int> $ids
     */
    private function trend(array $ids, string $from, string $to, int $days): array
    {
        // 法定节假日（开关打开）：趋势里标出来，汇总时不进漏发与完成率
        $holidays = HolidayService::policy('skip_missed') ? HolidayService::datesBetween($from, $to) : [];
        $byDate = [];
        for ($i = 0; $i < $days; $i++) {
            $date = Clock::addDays($from, $i);
            $byDate[$date] = [
                'date' => $date,
                'total' => 0,
                'done' => 0,
                'rate' => null,
                'on_time_rate' => null,
                'rest' => false,
                'holiday' => isset($holidays[$date]),
                'holiday_name' => $holidays[$date] ?? null,
                'has_data' => false,
                '_on_time' => 0,
                '_counted' => 0,
                '_delay_sum' => 0,
            ];
        }
        if ($ids === []) {
            return array_values($byDate);
        }

        $pdo = Db::pdo();
        $marks = implode(',', array_fill(0, count($ids), '?'));

        // 每天的休息日 / 正常日条数（判断整天是否休息）
        $planStmt = $pdo->prepare(
            "SELECT plan_date, day_type, COUNT(*) AS plans
             FROM day_plans
             WHERE plan_date >= ? AND plan_date <= ? AND account_id IN ($marks)
             GROUP BY plan_date, day_type"
        );
        $planStmt->execute(array_merge([$from, $to], $ids));
        $planTypes = [];
        foreach ($planStmt->fetchAll() as $row) {
            $planTypes[(string) $row['plan_date']][(string) $row['day_type']] = (int) $row['plans'];
        }

        // 逐格扫一遍：完成数、准时数都从这里来
        $slotStmt = $pdo->prepare(
            "SELECT dp.plan_date, dp.day_type, s.minute_of_day, s.checked_at
             FROM slots s
             JOIN day_plans dp ON dp.id = s.plan_id
             WHERE dp.plan_date >= ? AND dp.plan_date <= ? AND dp.account_id IN ($marks)"
        );
        $slotStmt->execute(array_merge([$from, $to], $ids));
        foreach ($slotStmt->fetchAll() as $row) {
            $date = (string) $row['plan_date'];
            if (!isset($byDate[$date])) {
                continue;
            }
            $byDate[$date]['total']++;
            $byDate[$date]['has_data'] = true;
            if ($row['checked_at'] === null) {
                continue;
            }
            $byDate[$date]['done']++;
            if ((string) $row['day_type'] !== 'normal') {
                continue;
            }
            $measured = Punctuality::measure($date, (int) $row['minute_of_day'], (string) $row['checked_at']);
            if ($measured === null || !in_array($measured['level'], Punctuality::COUNTED, true)) {
                continue;
            }
            $byDate[$date]['_counted']++;
            $byDate[$date]['_delay_sum'] += max(0, (int) $measured['delay']);
            if ($measured['level'] === Punctuality::ON_TIME) {
                $byDate[$date]['_on_time']++;
            }
        }

        $out = [];
        foreach ($byDate as $date => $day) {
            $types = $planTypes[$date] ?? [];
            $normal = (int) ($types['normal'] ?? 0);
            $rest = (int) ($types['rest'] ?? 0);
            $day['rest'] = $normal === 0 && $rest > 0;
            $day['rate'] = Repo::rate($day['done'], $day['total']);
            $day['on_time_rate'] = Repo::rate($day['_on_time'], $day['_counted']);
            if ($day['holiday']) {
                // 法定节假日不计入漏发：折线上不留点，条数仍然带着，鼠标停上去能看到
                $day['rate'] = null;
                $day['on_time_rate'] = null;
            }
            $out[] = $day;
        }
        return $out;
    }

    /** 汇总：休息日不进分母；法定节假日整天不进；准时率只算能算准时与否的格。 */
    private function summarize(array $trend): array
    {
        $total = 0;
        $done = 0;
        $onTime = 0;
        $counted = 0;
        $delaySum = 0;
        $plannedDays = 0;
        $restDays = 0;
        $holidayDays = 0;
        foreach ($trend as $day) {
            if (!empty($day['holiday'])) {
                $holidayDays++;
                continue;
            }
            if ($day['rest']) {
                $restDays++;
            } elseif ($day['total'] > 0) {
                $plannedDays++;
                $total += $day['total'];
                $done += $day['done'];
            }
            $onTime += $day['_on_time'];
            $counted += $day['_counted'];
            $delaySum += $day['_delay_sum'];
        }

        return [
            'total' => $total,
            'done' => $done,
            'missed' => max(0, $total - $done),
            'rate' => Repo::rate($done, $total),
            'on_time_rate' => Repo::rate($onTime, $counted),
            'avg_delay_minutes' => $counted > 0 ? (int) round($delaySum / $counted) : null,
            'planned_days' => $plannedDays,
            'rest_days' => $restDays,
            'holiday_days' => $holidayDays,
        ];
    }

    /**
     * 时段热力图：哪个钟点最容易漏发、哪个钟点最容易迟到。
     *
     * @param array<int> $ids
     */
    private function heatmap(array $ids, string $from, string $to, int $nowMinute): array
    {
        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $hours[$h] = [
                'hour' => $h,
                'label' => sprintf('%02d:00', $h),
                'planned' => 0,
                'due' => 0,
                'missed' => 0,
                'checked' => 0,
                'late' => 0,
                'miss_rate' => null,
                'late_rate' => null,
            ];
        }
        if ($ids === []) {
            return array_values($hours);
        }

        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Db::pdo()->prepare(
            "SELECT dp.plan_date, s.minute_of_day, s.checked_at
             FROM slots s
             JOIN day_plans dp ON dp.id = s.plan_id
             WHERE dp.plan_date >= ? AND dp.plan_date <= ?
               AND dp.day_type = 'normal' AND dp.account_id IN ($marks)"
        );
        $stmt->execute(array_merge([$from, $to], $ids));
        $today = Clock::today();
        // 法定节假日（开关打开）不算漏发，热力图里也不计
        $holidays = HolidayService::policy('skip_missed') ? HolidayService::datesBetween($from, $to) : [];

        foreach ($stmt->fetchAll() as $row) {
            $date = (string) $row['plan_date'];
            if (isset($holidays[$date])) {
                continue;
            }
            $minute = (int) $row['minute_of_day'];
            $hour = intdiv($minute, 60);
            if (!isset($hours[$hour])) {
                continue;
            }
            $hours[$hour]['planned']++;

            // 「到点了」：过去的日期全算，今天只算已经过点的格子
            $due = $date < $today || ($date === $today && $minute <= $nowMinute);
            if ($due) {
                $hours[$hour]['due']++;
                if ($row['checked_at'] === null) {
                    $hours[$hour]['missed']++;
                }
            }

            if ($row['checked_at'] !== null) {
                $hours[$hour]['checked']++;
                $measured = Punctuality::measure($date, $minute, (string) $row['checked_at']);
                if ($measured !== null
                    && ($measured['level'] === Punctuality::SLIGHTLY_LATE || $measured['level'] === Punctuality::LATE)) {
                    $hours[$hour]['late']++;
                }
            }
        }

        foreach ($hours as $hour => $info) {
            $hours[$hour]['miss_rate'] = Repo::rate($info['missed'], $info['due']);
            $hours[$hour]['late_rate'] = Repo::rate($info['late'], $info['checked']);
        }
        return array_values($hours);
    }
}
