<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;

/**
 * 主动告警：不等你来看，系统自己发现苗头就往通知渠道里推。
 *
 * 三条规则：
 * - streak：某个账号连续 3 天都有排期没发完；
 * - hour  ：某个账号某个钟点的档位连续 3 次漏发；
 * - ai    ：某个模型通道连续 3 次调用失败。
 *
 * 发送走 F1 的通知渠道（企微 / 飞书 / 邮件），没有服务端渠道时只在系统里显示。
 * 同一条告警 24 小时内不重复发；免打扰时段里先挂起，结束后下一轮再发。
 */
final class AlertService
{
    public const TYPE_STREAK = 'streak';
    public const TYPE_HOUR = 'hour';
    public const TYPE_AI = 'ai';

    public const TYPE_LABELS = [
        self::TYPE_STREAK => '连续漏发',
        self::TYPE_HOUR => '时段连漏',
        self::TYPE_AI => '模型通道异常',
    ];

    private const STREAK_DAYS = 3;
    private const HOUR_MISSES = 3;
    private const AI_FAILS = 3;

    /** 同一条告警这么多小时内不重复发。 */
    private const DEDUPE_HOURS = 24;

    /** 发失败后隔这么久再试一次，免得每 10 分钟刷一遍屏。 */
    private const RETRY_MINUTES = 30;

    private const LOOKBACK_DAYS = 30;

    private const MAX_ALERTS_PER_SCAN = 20;

    private ?bool $ready = null;

    public function ready(): bool
    {
        if ($this->ready === null) {
            try {
                Db::pdo()->query('SELECT 1 FROM alerts LIMIT 1');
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
            throw ApiException::unprocessable('数据库里还没有告警表：请先在 phpMyAdmin 执行升级 SQL（011_alerts）');
        }
    }

    // ------------------------------------------------------------ 扫描

    /** 页面顺手触发：10 分钟内只扫一次，和 bin/alert.php 抢同一把锁。 */
    public function scanIfDue(int $throttleSeconds = 600): ?array
    {
        if (!$this->ready()) {
            return null;
        }
        $dir = $this->lockDir();
        $file = $dir . '/alert.last';
        $last = @file_get_contents($file);
        if (is_string($last) && trim($last) !== '') {
            $elapsed = strtotime(Clock::utcNow() . ' UTC') - strtotime(trim($last) . ' UTC');
            if ($elapsed >= 0 && $elapsed < $throttleSeconds) {
                return null;
            }
        }
        $lock = @fopen($dir . '/alert.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }
        try {
            $summary = $this->scan();
            @file_put_contents($file, Clock::utcNow());
            return $summary;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function lockDir(): string
    {
        $dir = APP_ROOT . '/storage/locks';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    /**
     * 扫一遍三条规则，命中的入库并发送。
     *
     * @return array{scanned_at:string, detected:int, sent:int, failed:int, deferred:int, skipped:int, in_app:int, alerts:array<int, array>}
     */
    public function scan(): array
    {
        $this->requireReady();

        $candidates = array_merge(
            $this->detectStreaks(),
            $this->detectHourMisses(),
            $this->detectAiFailures()
        );

        $summary = [
            'scanned_at' => (string) Clock::toBeijing(Clock::utcNow()),
            'detected' => count($candidates),
            'sent' => 0,
            'failed' => 0,
            'deferred' => 0,
            'skipped' => 0,
            'in_app' => 0,
            'alerts' => [],
        ];

        $handled = 0;
        foreach ($candidates as $candidate) {
            if ($handled >= self::MAX_ALERTS_PER_SCAN) {
                break;
            }
            $outcome = $this->raise($candidate);
            $summary[$outcome['bucket']]++;
            if ($outcome['alert'] !== null) {
                $summary['alerts'][] = $outcome['alert'];
                $handled++;
            }
        }

        return $summary;
    }

    /** @return array<int, array{key:string, type:string, account_id:?int, title:string, body:string}> */
    private function detectStreaks(): array
    {
        $today = Clock::today();
        $nowMinute = Clock::nowMinute();
        $from = Clock::addDays($today, -(self::LOOKBACK_DAYS - 1));

        $stmt = Db::pdo()->prepare(
            "SELECT dp.account_id, dp.plan_date,
                    COUNT(s.id) AS total,
                    COALESCE(SUM(CASE WHEN s.checked_at IS NULL
                                       AND (dp.plan_date < ? OR (dp.plan_date = ? AND s.minute_of_day <= ?))
                                     THEN 1 ELSE 0 END), 0) AS missed
             FROM day_plans dp
             LEFT JOIN slots s ON s.plan_id = dp.id
             WHERE dp.day_type = 'normal' AND dp.plan_date >= ? AND dp.plan_date <= ?
             GROUP BY dp.account_id, dp.plan_date
             ORDER BY dp.account_id ASC, dp.plan_date DESC"
        );
        $stmt->execute([$today, $today, $nowMinute, $from, $today]);

        $byAccount = [];
        foreach ($stmt->fetchAll() as $row) {
            $byAccount[(int) $row['account_id']][(string) $row['plan_date']] = [
                'total' => (int) $row['total'],
                'missed' => (int) $row['missed'],
            ];
        }

        $out = [];
        foreach ($this->activeAccounts() as $account) {
            $id = (int) $account['id'];
            $days = $byAccount[$id] ?? [];
            if ($days === []) {
                continue;
            }
            $streak = 0;
            $cursor = $today;
            $guard = 0;
            while ($guard < self::LOOKBACK_DAYS) {
                $guard++;
                $day = $days[$cursor] ?? null;
                if ($day === null || $day['total'] <= 0) {
                    $cursor = Clock::addDays($cursor, -1); // 没排期的日子不算
                    continue;
                }
                if ($day['missed'] > 0) {
                    $streak++;
                    $cursor = Clock::addDays($cursor, -1);
                    continue;
                }
                break;
            }
            if ($streak < self::STREAK_DAYS) {
                continue;
            }
            $out[] = [
                'key' => self::TYPE_STREAK . ':' . $id,
                'type' => self::TYPE_STREAK,
                'account_id' => $id,
                'title' => '「' . $account['name'] . '」已经连续 ' . $streak . ' 天有排期没发完',
                'body' => "最近 " . $streak . " 天每天都有到点没勾的时间格。\n"
                    . '去「今日排期」看看是排错了，还是真的漏发了；排错了就改规则再重排未来。',
            ];
        }
        return $out;
    }

    /** @return array<int, array{key:string, type:string, account_id:?int, title:string, body:string}> */
    private function detectHourMisses(): array
    {
        $today = Clock::today();
        $nowMinute = Clock::nowMinute();
        $from = Clock::addDays($today, -(self::LOOKBACK_DAYS - 1));

        $stmt = Db::pdo()->prepare(
            "SELECT dp.account_id, dp.plan_date, s.minute_of_day, s.checked_at
             FROM slots s
             JOIN day_plans dp ON dp.id = s.plan_id
             WHERE dp.day_type = 'normal' AND dp.plan_date >= ? AND dp.plan_date <= ?
               AND (dp.plan_date < ? OR (dp.plan_date = ? AND s.minute_of_day <= ?))
             ORDER BY dp.account_id ASC, dp.plan_date DESC, s.minute_of_day DESC"
        );
        $stmt->execute([$from, $today, $today, $today, $nowMinute]);

        // 每个账号每个钟点取最近 3 次，全部没勾才算
        $recent = [];
        foreach ($stmt->fetchAll() as $row) {
            $accountId = (int) $row['account_id'];
            $hour = intdiv((int) $row['minute_of_day'], 60);
            $slot = $recent[$accountId][$hour] ?? [];
            if (count($slot) >= self::HOUR_MISSES) {
                continue;
            }
            $slot[] = [
                'date' => (string) $row['plan_date'],
                'time' => Clock::minuteToTime((int) $row['minute_of_day']),
                'checked' => $row['checked_at'] !== null,
            ];
            $recent[$accountId][$hour] = $slot;
        }

        $out = [];
        foreach ($this->activeAccounts() as $account) {
            $id = (int) $account['id'];
            foreach ($recent[$id] ?? [] as $hour => $slots) {
                if (count($slots) < self::HOUR_MISSES) {
                    continue;
                }
                $allMissed = true;
                foreach ($slots as $slot) {
                    if ($slot['checked']) {
                        $allMissed = false;
                        break;
                    }
                }
                if (!$allMissed) {
                    continue;
                }
                $dates = array_map(static fn (array $s): string => $s['date'] . ' ' . $s['time'], $slots);
                $out[] = [
                    'key' => self::TYPE_HOUR . ':' . $id . ':' . $hour,
                    'type' => self::TYPE_HOUR,
                    'account_id' => $id,
                    'title' => '「' . $account['name'] . '」' . sprintf('%02d', $hour) . ' 点这一档连续 ' . self::HOUR_MISSES . ' 次漏发',
                    'body' => "漏发的三次：" . implode('、', $dates) . "。\n"
                        . '这个钟点对你不方便的话，把这一档的时间挪一挪，比每天补勾省事。',
                ];
            }
        }
        return $out;
    }

    /** @return array<int, array{key:string, type:string, account_id:?int, title:string, body:string}> */
    private function detectAiFailures(): array
    {
        $pdo = Db::pdo();
        try {
            $channels = $pdo->query('SELECT id, name, model, enabled FROM ai_channels ORDER BY id ASC')->fetchAll();
        } catch (\PDOException $e) {
            return [];
        }

        $out = [];
        foreach ($channels as $channel) {
            if ((int) $channel['enabled'] !== 1) {
                continue;
            }
            $id = (int) $channel['id'];
            try {
                $stmt = $pdo->prepare(
                    'SELECT ok, error_message, created_at FROM ai_usage WHERE channel_id = ? ORDER BY id DESC LIMIT ?'
                );
                $stmt->bindValue(1, $id, \PDO::PARAM_INT);
                $stmt->bindValue(2, self::AI_FAILS, \PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll();
            } catch (\PDOException $e) {
                continue;
            }
            if (count($rows) < self::AI_FAILS) {
                continue;
            }
            $allFailed = true;
            foreach ($rows as $row) {
                if ((int) $row['ok'] === 1) {
                    $allFailed = false;
                    break;
                }
            }
            if (!$allFailed) {
                continue;
            }
            $lastError = trim((string) ($rows[0]['error_message'] ?? ''));
            $out[] = [
                'key' => self::TYPE_AI . ':' . $id,
                'type' => self::TYPE_AI,
                'account_id' => null,
                'title' => '模型通道「' . $channel['name'] . '」连续 ' . self::AI_FAILS . ' 次调用失败',
                'body' => '最近一次报错：' . ($lastError === '' ? '（没有记录错误信息）' : $lastError) . "\n"
                    . '去「系统设置 → AI 设置」点一下测试，看看是地址、密钥还是额度的问题。',
            ];
        }
        return $out;
    }

    /** @return array<int, array> */
    private function activeAccounts(): array
    {
        $out = [];
        foreach (Repo::accounts(false) as $account) {
            if ((string) $account['status'] === 'active') {
                $out[] = $account;
            }
        }
        return $out;
    }

    /**
     * 落库 + 发送。
     *
     * @param array{key:string, type:string, account_id:?int, title:string, body:string} $candidate
     * @return array{bucket:string, alert:?array}
     */
    private function raise(array $candidate): array
    {
        $pdo = Db::pdo();
        $now = Clock::utcNow();

        $stmt = $pdo->prepare('SELECT * FROM alerts WHERE alert_key = ?');
        $stmt->execute([$candidate['key']]);
        $row = $stmt->fetch();

        if ($row === false) {
            $pdo->prepare(
                'INSERT INTO alerts
                 (alert_key, alert_type, account_id, title, body, status, channels_json, error_message,
                  first_seen_at, last_sent_at, sent_count, read_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, NULL, NULL, ?, NULL, 0, NULL, ?, ?)'
            )->execute([
                $candidate['key'],
                $candidate['type'],
                $candidate['account_id'],
                mb_substr($candidate['title'], 0, 200),
                $candidate['body'],
                'pending',
                $now,
                $now,
                $now,
            ]);
            $stmt->execute([$candidate['key']]);
            $row = $stmt->fetch();
            if ($row === false) {
                return ['bucket' => 'skipped', 'alert' => null];
            }
        } else {
            // 24 小时内发过的不重复
            if ($row['last_sent_at'] !== null) {
                $ageHours = (strtotime($now . ' UTC') - strtotime((string) $row['last_sent_at'] . ' UTC')) / 3600;
                if ($ageHours >= 0 && $ageHours < self::DEDUPE_HOURS) {
                    return ['bucket' => 'skipped', 'alert' => null];
                }
            }
            // 刚失败过的，隔半小时再试
            if ((string) $row['status'] === 'failed') {
                $ageMinutes = (strtotime($now . ' UTC') - strtotime((string) $row['updated_at'] . ' UTC')) / 60;
                if ($ageMinutes >= 0 && $ageMinutes < self::RETRY_MINUTES) {
                    return ['bucket' => 'skipped', 'alert' => null];
                }
            }
            $pdo->prepare(
                'UPDATE alerts SET alert_type = ?, account_id = ?, title = ?, body = ?, status = ?, error_message = NULL, updated_at = ?
                 WHERE id = ?'
            )->execute([
                $candidate['type'],
                $candidate['account_id'],
                mb_substr($candidate['title'], 0, 200),
                $candidate['body'],
                'pending',
                $now,
                (int) $row['id'],
            ]);
            $row['status'] = 'pending';
            $row['title'] = $candidate['title'];
            $row['body'] = $candidate['body'];
        }

        $id = (int) $row['id'];
        $broadcast = (new NotificationService())->broadcast($candidate['title'], $candidate['body']);

        if ($broadcast['dnd']) {
            $pdo->prepare('UPDATE alerts SET status = ?, error_message = ?, updated_at = ? WHERE id = ?')
                ->execute(['deferred', '免打扰时段内，结束后下一轮再发', $now, $id]);
            return ['bucket' => 'deferred', 'alert' => $this->present($this->reload($id))];
        }

        if ($broadcast['results'] === []) {
            // 没有企微 / 飞书 / 邮件渠道：只在系统里显示，不算发送
            $pdo->prepare('UPDATE alerts SET status = ?, error_message = ?, updated_at = ? WHERE id = ?')
                ->execute(['pending', '还没有配置企微 / 飞书 / 邮件渠道，告警只在系统里显示', $now, $id]);
            return ['bucket' => 'in_app', 'alert' => $this->present($this->reload($id))];
        }

        $channelsJson = Repo::encodeJson($broadcast['results']);
        if ($broadcast['sent'] > 0) {
            $pdo->prepare(
                'UPDATE alerts SET status = ?, channels_json = ?, error_message = NULL,
                        last_sent_at = ?, sent_count = sent_count + 1, read_at = NULL, updated_at = ?
                 WHERE id = ?'
            )->execute(['sent', $channelsJson, $now, $now, $id]);
            AuditService::log(
                'alert.sent',
                'alert',
                (string) $id,
                $candidate['title'],
                null,
                ['alert_key' => $candidate['key'], 'type' => $candidate['type'], 'channels' => $broadcast['sent']]
            );
            return ['bucket' => 'sent', 'alert' => $this->present($this->reload($id))];
        }

        $firstError = '';
        foreach ($broadcast['results'] as $result) {
            if (!$result['ok']) {
                $firstError = $result['name'] . '：' . $result['message'];
                break;
            }
        }
        $pdo->prepare('UPDATE alerts SET status = ?, channels_json = ?, error_message = ?, updated_at = ? WHERE id = ?')
            ->execute(['failed', $channelsJson, mb_substr($firstError, 0, 490), $now, $id]);
        return ['bucket' => 'failed', 'alert' => $this->present($this->reload($id))];
    }

    private function reload(int $id): array
    {
        $stmt = Db::pdo()->prepare('SELECT * FROM alerts WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('告警不存在');
        }
        return $row;
    }

    private function present(array $row): array
    {
        $accountName = null;
        if ($row['account_id'] !== null) {
            $account = Repo::accountById((int) $row['account_id']);
            $accountName = $account === null ? '已删除的账号' : (string) $account['name'];
        }
        $type = (string) $row['alert_type'];
        return [
            'id' => (int) $row['id'],
            'alert_key' => (string) $row['alert_key'],
            'alert_type' => $type,
            'type_label' => self::TYPE_LABELS[$type] ?? $type,
            'account_id' => $row['account_id'] === null ? null : (int) $row['account_id'],
            'account_name' => $accountName,
            'title' => (string) $row['title'],
            'body' => (string) ($row['body'] ?? ''),
            'status' => (string) $row['status'],
            'channels' => Repo::decodeJson($row['channels_json'] ?? null) ?? [],
            'error_message' => $row['error_message'],
            'first_seen_at' => Clock::toBeijing($row['first_seen_at']),
            'last_sent_at' => Clock::toBeijing($row['last_sent_at']),
            'sent_count' => (int) $row['sent_count'],
            'read_at' => Clock::toBeijing($row['read_at']),
            'updated_at' => Clock::toBeijing($row['updated_at']),
        ];
    }

    // ------------------------------------------------------------ 查询

    public function list(array $query = []): array
    {
        $this->requireReady();

        $limit = isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 50;
        $limit = max(1, min(200, $limit));
        $unreadOnly = !empty($query['unread']);

        $sql = 'SELECT * FROM alerts';
        if ($unreadOnly) {
            $sql .= ' WHERE read_at IS NULL';
        }
        $sql .= ' ORDER BY id DESC LIMIT ?';

        $stmt = Db::pdo()->prepare($sql);
        $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->present($row);
        }

        return [
            'alerts' => $out,
            'unread_count' => $this->unreadCount(),
            'rules' => [
                'streak_days' => self::STREAK_DAYS,
                'hour_misses' => self::HOUR_MISSES,
                'ai_fails' => self::AI_FAILS,
                'dedupe_hours' => self::DEDUPE_HOURS,
            ],
        ];
    }

    public function unreadCount(): int
    {
        if (!$this->ready()) {
            return 0;
        }
        return (int) Db::pdo()->query('SELECT COUNT(*) FROM alerts WHERE read_at IS NULL')->fetchColumn();
    }

    /** 标记已读：传 ids 就标这几条，不传就全部标已读。 */
    public function ack(array $ids, bool $all = false): array
    {
        $this->requireReady();
        $pdo = Db::pdo();
        $now = Clock::utcNow();

        if ($all || $ids === []) {
            $stmt = $pdo->prepare('UPDATE alerts SET read_at = ? WHERE read_at IS NULL');
            $stmt->execute([$now]);
            return ['updated' => $stmt->rowCount(), 'unread_count' => 0];
        }

        $clean = [];
        foreach ($ids as $raw) {
            if (is_numeric($raw) && (int) $raw > 0) {
                $clean[] = (int) $raw;
            }
        }
        if ($clean === []) {
            throw ApiException::unprocessable('请选择要标记已读的告警');
        }
        if (count($clean) > 200) {
            throw ApiException::unprocessable('一次最多标记 200 条');
        }
        $marks = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $pdo->prepare("UPDATE alerts SET read_at = ? WHERE read_at IS NULL AND id IN ($marks)");
        $stmt->execute(array_merge([$now], $clean));

        return ['updated' => $stmt->rowCount(), 'unread_count' => $this->unreadCount()];
    }
}
