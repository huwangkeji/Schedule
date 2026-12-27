<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Schema;
use App\Support\Punctuality;

/**
 * 账号记忆：每个账号一条，AI 写的总结 + 人工补的备注分开存。
 * 指标（完成率、漏发时段等）每次读取实时算，不落库，只有分析时的快照会存一份。
 */
final class MemoryService
{
    private const MAX_NOTES = 5000;

    public function __construct()
    {
        Schema::ensureAi();
    }

    public function listAll(): array
    {
        $rows = [];
        foreach (Db::pdo()->query('SELECT * FROM account_memories')->fetchAll() as $row) {
            $rows[(int) $row['account_id']] = $row;
        }
        $out = [];
        foreach (Repo::accounts(true) as $account) {
            $accountId = (int) $account['id'];
            $out[] = $this->present($account, $rows[$accountId] ?? null, $this->metrics($accountId, 14));
        }
        return $out;
    }

    public function get(int $accountId): array
    {
        $account = Repo::requireAccount($accountId);
        $stmt = Db::pdo()->prepare('SELECT * FROM account_memories WHERE account_id = ?');
        $stmt->execute([$accountId]);
        $row = $stmt->fetch();
        return $this->present($account, $row === false ? null : $row, $this->metrics($accountId, 14));
    }

    /** 人工备注：带版本号，改之前先确认没被别人改过。 */
    public function updateNotes(int $accountId, array $payload): array
    {
        Repo::requireAccount($accountId);
        $notes = array_key_exists('manual_notes', $payload) ? (string) $payload['manual_notes'] : null;
        if ($notes === null) {
            throw ApiException::unprocessable('缺少参数 manual_notes');
        }
        $notes = trim($notes);
        if (mb_strlen($notes) > self::MAX_NOTES) {
            throw ApiException::unprocessable('备注不能超过 ' . self::MAX_NOTES . ' 个字符');
        }

        $account = Repo::requireAccount($accountId);

        return Db::tx(function () use ($accountId, $notes, $payload, $account): array {
            $pdo = Db::pdo();
            $stmt = $pdo->prepare('SELECT * FROM account_memories WHERE account_id = ? FOR UPDATE');
            $stmt->execute([$accountId]);
            $current = $stmt->fetch();
            $now = Clock::utcNow();
            $before = $current === false ? '' : (string) ($current['manual_notes'] ?? '');

            if ($current === false) {
                $version = isset($payload['version']) && is_numeric($payload['version']) ? (int) $payload['version'] : 0;
                if ($version !== 0) {
                    throw ApiException::conflict('这条记忆已经变了，刷新后再试', ['version' => 0]);
                }
                $pdo->prepare(
                    'INSERT INTO account_memories (account_id, manual_notes, version, created_at, updated_at)
                     VALUES (?, ?, 1, ?, ?)'
                )->execute([$accountId, $notes, $now, $now]);
            } else {
                $version = (int) $current['version'];
                if (isset($payload['version']) && is_numeric($payload['version']) && (int) $payload['version'] !== $version) {
                    throw ApiException::conflict('这条记忆已经变了，刷新后再试', ['version' => $version]);
                }
                $pdo->prepare(
                    'UPDATE account_memories SET manual_notes = ?, version = version + 1, updated_at = ? WHERE account_id = ?'
                )->execute([$notes, $now, $accountId]);
            }

            // 成员也能改备注：日志里要能看出是谁写的
            AuditService::log(
                'memory.notes',
                'account',
                (string) $accountId,
                '更新账号「' . $account['name'] . '」的记忆备注',
                ['manual_notes' => $before],
                ['manual_notes' => $notes]
            );

            return $this->get($accountId);
        });
    }

    /** AI 分析结果落库：总结 + 亮点/风险/建议 + 当时的指标快照。 */
    public function saveAnalysis(int $accountId, string $summary, array $highlights, array $metrics): void
    {
        $now = Clock::utcNow();
        $pdo = Db::pdo();
        $exists = $pdo->prepare('SELECT id FROM account_memories WHERE account_id = ?');
        $exists->execute([$accountId]);
        if ($exists->fetch() === false) {
            $pdo->prepare(
                'INSERT INTO account_memories
                    (account_id, ai_summary, metrics_json, highlights_json, version, last_analyzed_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 1, ?, ?, ?)'
            )->execute([
                $accountId,
                $summary,
                Repo::encodeJson($metrics),
                Repo::encodeJson($highlights),
                $now,
                $now,
                $now,
            ]);
            return;
        }
        $pdo->prepare(
            'UPDATE account_memories
             SET ai_summary = ?, metrics_json = ?, highlights_json = ?, version = version + 1,
                 last_analyzed_at = ?, updated_at = ?
             WHERE account_id = ?'
        )->execute([
            $summary,
            Repo::encodeJson($metrics),
            Repo::encodeJson($highlights),
            $now,
            $now,
            $accountId,
        ]);
    }

    /**
     * 近 N 天的完成情况。
     *
     * @return array{
     *   window_days:int, from:string, to:string, planned_days:int, rest_days:int,
     *   total:int, done:int, rate:?string, rate_7d:?string,
     *   streak_missed:int, last_full_date:?string, missed_hours:array<int, array{hour:int, missed:int}>,
     *   days:array<int, array{date:string, total:int, done:int, rate:?string, rest:bool}>
     * }
     */
    public function metrics(int $accountId, int $days = 14): array
    {
        $pdo = Db::pdo();
        $to = Clock::today();
        $from = Clock::addDays($to, -($days - 1));

        $stmt = $pdo->prepare(
            'SELECT dp.plan_date, dp.day_type,
                    COUNT(s.id) AS total,
                    COALESCE(SUM(CASE WHEN s.checked_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS done
             FROM day_plans dp
             LEFT JOIN slots s ON s.plan_id = dp.id
             WHERE dp.account_id = ? AND dp.plan_date >= ? AND dp.plan_date <= ?
             GROUP BY dp.plan_date, dp.day_type
             ORDER BY dp.plan_date ASC'
        );
        $stmt->execute([$accountId, $from, $to]);
        $byDate = [];
        foreach ($stmt->fetchAll() as $row) {
            $byDate[(string) $row['plan_date']] = [
                'total' => (int) $row['total'],
                'done' => (int) $row['done'],
                'rest' => (string) $row['day_type'] === 'rest',
            ];
        }

        $dayList = [];
        $total = 0;
        $done = 0;
        $total7 = 0;
        $done7 = 0;
        $plannedDays = 0;
        $restDays = 0;
        $holidayDays = 0;
        $streak = 0;
        $streakOpen = true;
        $lastFull = null;
        $from7 = Clock::addDays($to, -6);
        // 法定节假日（开关打开）：这些天不进完成率、不算漏发
        $skipMissed = HolidayService::policy('skip_missed');
        $holidays = $skipMissed ? HolidayService::datesBetween($from, $to) : [];

        for ($i = 0; $i < $days; $i++) {
            $date = Clock::addDays($from, $i);
            $info = $byDate[$date] ?? null;
            $dayTotal = $info === null ? 0 : $info['total'];
            $dayDone = $info === null ? 0 : $info['done'];
            $rest = $info !== null && $info['rest'];
            $isHoliday = isset($holidays[$date]);

            if ($isHoliday) {
                $holidayDays++;
            } elseif ($rest) {
                $restDays++;
            } elseif ($dayTotal > 0) {
                $plannedDays++;
                $total += $dayTotal;
                $done += $dayDone;
                if ($date >= $from7) {
                    $total7 += $dayTotal;
                    $done7 += $dayDone;
                }
                if ($dayDone >= $dayTotal) {
                    $lastFull = $date;
                }
            }

            $dayList[] = [
                'date' => $date,
                'total' => $dayTotal,
                'done' => $dayDone,
                'rate' => $dayTotal > 0 ? Repo::rate($dayDone, $dayTotal) : null,
                'rest' => $rest,
                'holiday' => $isHoliday,
            ];
        }

        // 连续没做完的天数：从今天往回数（今天还没到点的格子不算漏）
        $nowMinute = Clock::nowMinute();
        for ($i = $days - 1; $i >= 0 && $streakOpen; $i--) {
            $day = $dayList[$i];
            if ($day['total'] <= 0) {
                continue;
            }
            if (!empty($day['holiday'])) {
                continue; // 法定节假日不算漏发，也不断连续漏发的计数
            }
            $isToday = $day['date'] === $to;
            $missed = $day['total'] - $day['done'];
            if ($isToday) {
                // 今天只算已经过点却没勾的格子
                $missed = $this->missedPastSlots($accountId, $to, $nowMinute);
            }
            if ($missed > 0) {
                $streak++;
            } else {
                $streakOpen = false;
            }
        }

        // 最常漏发的时段（按小时）
        $slotStmt = $pdo->prepare(
            "SELECT dp.plan_date, s.minute_of_day
             FROM slots s JOIN day_plans dp ON dp.id = s.plan_id
             WHERE dp.account_id = ? AND dp.plan_date >= ? AND dp.plan_date <= ?
               AND dp.day_type = 'normal' AND s.checked_at IS NULL"
        );
        $slotStmt->execute([$accountId, $from, $to]);
        $hours = [];
        foreach ($slotStmt->fetchAll() as $row) {
            if (isset($holidays[(string) $row['plan_date']])) {
                continue; // 法定节假日不算漏发
            }
            $hour = intdiv((int) $row['minute_of_day'], 60);
            $hours[$hour] = ($hours[$hour] ?? 0) + 1;
        }
        arsort($hours);
        $missedHours = [];
        foreach (array_slice($hours, 0, 3, true) as $hour => $count) {
            $missedHours[] = ['hour' => (int) $hour, 'missed' => (int) $count];
        }

        // 准时率：完成率只说明「发没发」，这里才说明「按没按时」
        $delayStmt = $pdo->prepare(
            "SELECT dp.plan_date, s.minute_of_day, s.checked_at
             FROM slots s JOIN day_plans dp ON dp.id = s.plan_id
             WHERE dp.account_id = ? AND dp.plan_date >= ? AND dp.plan_date <= ?
               AND dp.day_type = 'normal' AND s.checked_at IS NOT NULL"
        );
        $delayStmt->execute([$accountId, $from, $to]);
        $buckets = [];
        foreach (Punctuality::LEVELS as $level) {
            $buckets[$level] = 0;
        }
        $countedSum = 0;
        $countedN = 0;
        $lateHours = [];
        foreach ($delayStmt->fetchAll() as $row) {
            if (isset($holidays[(string) $row['plan_date']])) {
                continue; // 法定节假日不进准时率与迟到统计
            }
            $measured = Punctuality::measure(
                (string) $row['plan_date'],
                (int) $row['minute_of_day'],
                (string) $row['checked_at']
            );
            if ($measured === null) {
                continue;
            }
            $buckets[$measured['level']]++;
            if (in_array($measured['level'], Punctuality::COUNTED, true)) {
                $countedSum += max(0, $measured['delay']);
                $countedN++;
            }
            if ($measured['level'] === Punctuality::SLIGHTLY_LATE || $measured['level'] === Punctuality::LATE) {
                $hour = intdiv((int) $row['minute_of_day'], 60);
                if (!isset($lateHours[$hour])) {
                    $lateHours[$hour] = ['count' => 0, 'sum' => 0];
                }
                $lateHours[$hour]['count']++;
                $lateHours[$hour]['sum'] += max(0, $measured['delay']);
            }
        }
        uasort($lateHours, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $worstDelayHours = [];
        foreach (array_slice($lateHours, 0, 3, true) as $hour => $info) {
            $worstDelayHours[] = [
                'hour' => (int) $hour,
                'late' => (int) $info['count'],
                'avg_delay' => (int) round($info['sum'] / max(1, $info['count'])),
            ];
        }
        $delayBuckets = [];
        foreach (Punctuality::LEVELS as $level) {
            $delayBuckets[] = [
                'level' => $level,
                'label' => Punctuality::levelLabel($level),
                'count' => $buckets[$level],
            ];
        }

        return [
            'window_days' => $days,
            'from' => $from,
            'to' => $to,
            'planned_days' => $plannedDays,
            'rest_days' => $restDays,
            'holiday_days' => $holidayDays,
            'total' => $total,
            'done' => $done,
            'rate' => Repo::rate($done, $total),
            'rate_7d' => Repo::rate($done7, $total7),
            'streak_missed' => $streak,
            'last_full_date' => $lastFull,
            'missed_hours' => $missedHours,
            'days' => $dayList,
            // 准时率口径：提前勾选、跨天补勾既不算准时也不算迟到，不进分母
            'on_time_rate' => $countedN > 0 ? Repo::rate($buckets[Punctuality::ON_TIME], $countedN) : null,
            'avg_delay_minutes' => $countedN > 0 ? (int) round($countedSum / $countedN) : null,
            'delay_buckets' => $delayBuckets,
            'worst_delay_hours' => $worstDelayHours,
        ];
    }

    /** 某天已经过点却没勾的格子数。 */
    private function missedPastSlots(int $accountId, string $date, int $nowMinute): int
    {
        $stmt = Db::pdo()->prepare(
            "SELECT COUNT(*) FROM slots s JOIN day_plans dp ON dp.id = s.plan_id
             WHERE dp.account_id = ? AND dp.plan_date = ? AND dp.day_type = 'normal'
               AND s.checked_at IS NULL AND s.minute_of_day < ?"
        );
        $stmt->execute([$accountId, $date, $nowMinute]);
        return (int) $stmt->fetchColumn();
    }

    private function present(array $account, ?array $memory, array $metrics): array
    {
        $highlights = $memory === null ? null : (Repo::decodeJson($memory['highlights_json'] ?? null) ?: []);

        // AI 摘要是分析那一刻写的：指标变了就标「已过期」，别让摘要和上面的实时数字打架
        $summaryStale = false;
        if ($memory !== null && (string) ($memory['ai_summary'] ?? '') !== '') {
            $snapshot = Repo::decodeJson($memory['metrics_json'] ?? null);
            if (is_array($snapshot)) {
                foreach (['total', 'done', 'planned_days', 'last_full_date'] as $key) {
                    if (($snapshot[$key] ?? null) !== ($metrics[$key] ?? null)) {
                        $summaryStale = true;
                        break;
                    }
                }
            }
        }

        return [
            'account_id' => (int) $account['id'],
            'account_name' => (string) $account['name'],
            'platform_name' => (string) $account['platform_name'],
            'status' => (string) $account['status'],
            'memo' => $account['memo'],
            'ai_summary' => $memory === null ? '' : (string) ($memory['ai_summary'] ?? ''),
            'summary_stale' => $summaryStale,
            'manual_notes' => $memory === null ? '' : (string) ($memory['manual_notes'] ?? ''),
            'highlights' => [
                'wins' => array_values(array_map('strval', (array) ($highlights['wins'] ?? []))),
                'risks' => array_values(array_map('strval', (array) ($highlights['risks'] ?? []))),
                'suggestions' => array_values(array_map('strval', (array) ($highlights['suggestions'] ?? []))),
            ],
            'metrics' => $metrics,
            'version' => $memory === null ? 0 : (int) $memory['version'],
            'last_analyzed_at' => $memory === null || $memory['last_analyzed_at'] === null
                ? null
                : AiUsageService::toBeijing((string) $memory['last_analyzed_at']),
            'updated_at' => $memory === null ? null : AiUsageService::toBeijing((string) $memory['updated_at']),
        ];
    }
}
