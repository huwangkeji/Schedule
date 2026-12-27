<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Schema;
use App\Support\Punctuality;
use App\Support\Secret;
use App\Support\UrlGuard;
use PDOException;

/**
 * 到点推送提醒。
 *
 * 三种通道：
 * - browser：页面打开时弹浏览器通知（服务端只排队，页面取走再回执）；
 * - wecom / feishu：群机器人 Webhook，服务端直接发；
 * - email：SMTP，服务端直接发。
 *
 * 触发与幂等：每分钟由 bin/notify.php 扫一遍「今天还没勾的时间格」，
 * 命中就按 slot_id + 日期 + 事件 + 提前量 + 渠道 记一条推送记录，
 * 唯一索引保证同一时间格同一渠道只推一次。
 */
final class NotificationService
{
    public const TYPES = ['browser', 'wecom', 'feishu', 'email'];
    public const LEADS = [0, 5, 15, 30];
    public const OVERDUE_CHOICES = [15, 30, 60];

    /** 浏览器通道排了队却没人取走的提醒，超过这么久就不再弹。 */
    private const PENDING_TTL_MINUTES = 120;

    /** 设置是整站一份：单管理员系统，不需要按人分。 */
    private const SETTINGS_USER = 0;

    /** 三张通知表是否已就绪；没就绪时页面轮询安静返回空。 */
    private bool $ready;

    public function __construct()
    {
        $this->ready = Schema::ensureNotifications();
    }

    private function requireReady(): void
    {
        if (!$this->ready) {
            throw ApiException::unprocessable(
                '推送提醒数据表还没建好：请在 phpMyAdmin 里执行 database/migrations/005_notify.sql，或给数据库账号建表权限'
            );
        }
    }

    // ------------------------------------------------------------ 设置

    public function settings(): array
    {
        $this->requireReady();
        $stmt = Db::pdo()->prepare('SELECT lead_minutes, overdue_minutes, dnd_start, dnd_end FROM notification_settings WHERE user_id = ?');
        $stmt->execute([self::SETTINGS_USER]);
        $row = $stmt->fetch();
        if ($row === false) {
            return [
                'lead_minutes' => 0,
                'overdue_minutes' => 30,
                'dnd_enabled' => false,
                'dnd_start' => '23:00',
                'dnd_end' => '07:00',
            ];
        }
        $dnd = $row['dnd_start'] !== null && $row['dnd_end'] !== null;
        return [
            'lead_minutes' => (int) $row['lead_minutes'],
            'overdue_minutes' => (int) $row['overdue_minutes'],
            'dnd_enabled' => $dnd,
            'dnd_start' => $dnd ? Clock::minuteToTime((int) $row['dnd_start']) : '23:00',
            'dnd_end' => $dnd ? Clock::minuteToTime((int) $row['dnd_end']) : '07:00',
        ];
    }

    public function saveSettings(array $payload): array
    {
        $this->requireReady();
        $current = $this->settings();

        $lead = array_key_exists('lead_minutes', $payload) ? $payload['lead_minutes'] : $current['lead_minutes'];
        if (!is_numeric($lead) || !in_array((int) $lead, self::LEADS, true)) {
            throw ApiException::unprocessable('提前量只能是准点、5 分钟、15 分钟或 30 分钟');
        }
        $lead = (int) $lead;

        $overdue = array_key_exists('overdue_minutes', $payload) ? $payload['overdue_minutes'] : $current['overdue_minutes'];
        if (!is_numeric($overdue) || !in_array((int) $overdue, self::OVERDUE_CHOICES, true)) {
            throw ApiException::unprocessable('逾期提醒只能是过点 15、30 或 60 分钟');
        }
        $overdue = (int) $overdue;

        $enabled = array_key_exists('dnd_enabled', $payload) ? (bool) $payload['dnd_enabled'] : $current['dnd_enabled'];
        $dndStart = null;
        $dndEnd = null;
        if ($enabled) {
            $startText = (string) ($payload['dnd_start'] ?? $current['dnd_start']);
            $endText = (string) ($payload['dnd_end'] ?? $current['dnd_end']);
            $dndStart = $this->parseTime($startText, '免打扰开始时间');
            $dndEnd = $this->parseTime($endText, '免打扰结束时间');
            if ($dndStart === $dndEnd) {
                throw ApiException::unprocessable('免打扰开始和结束时间不能一样');
            }
        }

        Db::pdo()->prepare(
            'INSERT INTO notification_settings (user_id, lead_minutes, overdue_minutes, dnd_start, dnd_end, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE lead_minutes = VALUES(lead_minutes), overdue_minutes = VALUES(overdue_minutes),
                                     dnd_start = VALUES(dnd_start), dnd_end = VALUES(dnd_end), updated_at = VALUES(updated_at)'
        )->execute([self::SETTINGS_USER, $lead, $overdue, $dndStart, $dndEnd, Clock::utcNow()]);

        $after = $this->settings();
        AuditService::log('notify.settings', 'notification', '', '修改到点推送提醒设置', $current, $after);
        return $after;
    }

    // ------------------------------------------------------------ 渠道

    public function listChannels(): array
    {
        $this->requireReady();
        $rows = Db::pdo()->query(
            'SELECT id, type, name, config_json, enabled, last_test_at, last_test_ok, last_test_message, created_at, updated_at
             FROM notification_channels ORDER BY id ASC'
        )->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->presentChannel($row);
        }
        return $out;
    }

    /**
     * 主动告警用：把一条消息发到所有启用的服务端渠道（企微 / 飞书 / 邮件）。
     *
     * 浏览器渠道在页面关着的时候弹不出来，交给页面自己展示，所以这里跳过。
     * 免打扰时段内不打扰人：返回 dnd = true，由调用方决定是延后还是照发。
     *
     * @return array{dnd:bool, results:array<int, array{channel_id:int, type:string, name:string, ok:bool, message:string}>, sent:int, failed:int}
     */
    public function broadcast(string $title, string $body): array
    {
        $out = ['dnd' => false, 'results' => [], 'sent' => 0, 'failed' => 0];
        if (!$this->ready) {
            return $out;
        }

        $out['dnd'] = $this->inDnd(Clock::nowMinute(), $this->settings());

        $rows = Db::pdo()->query(
            "SELECT id, type, name, config_json
             FROM notification_channels
             WHERE enabled = 1 AND type IN ('wecom', 'feishu', 'email')
             ORDER BY id ASC"
        )->fetchAll();

        foreach ($rows as $row) {
            $type = (string) $row['type'];
            $config = $this->decodeConfig($row);
            if ($config === []) {
                $out['results'][] = [
                    'channel_id' => (int) $row['id'],
                    'type' => $type,
                    'name' => (string) $row['name'],
                    'ok' => false,
                    'message' => '渠道配置是空的或解不开，重新填一次',
                ];
                $out['failed']++;
                continue;
            }
            $result = NotifySender::send($type, $config, $title, $body);
            $out['results'][] = [
                'channel_id' => (int) $row['id'],
                'type' => $type,
                'name' => (string) $row['name'],
                'ok' => (bool) $result['ok'],
                'message' => (string) $result['message'],
            ];
            if ($result['ok']) {
                $out['sent']++;
            } else {
                $out['failed']++;
            }
        }

        return $out;
    }

    public function createChannel(array $payload): array
    {
        $this->requireReady();
        $type = (string) ($payload['type'] ?? '');
        if (!in_array($type, self::TYPES, true)) {
            throw ApiException::unprocessable('渠道类型只能是浏览器通知、企微机器人、飞书机器人或邮件');
        }
        $name = $this->optString($payload['name'] ?? null, 64, '渠道名称') ?? $this->defaultName($type);
        $config = $this->normalizeConfig($type, (array) ($payload['config'] ?? []), null);
        $enabled = array_key_exists('enabled', $payload) ? (bool) $payload['enabled'] : true;

        $now = Clock::utcNow();
        $stmt = Db::pdo()->prepare(
            'INSERT INTO notification_channels (user_id, type, name, config_json, enabled, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            Auth::userId(),
            $type,
            $name,
            $config === [] ? null : Secret::encrypt((string) json_encode($config, JSON_UNESCAPED_UNICODE)),
            $enabled ? 1 : 0,
            $now,
            $now,
        ]);
        $created = $this->findChannel((int) Db::pdo()->lastInsertId());
        // 地址在展示态里已经掩码，日志里不落完整的机器人地址
        AuditService::log('notify_channel.create', 'notify_channel', (string) $created['id'], '新增通知渠道「' . $name . '」', null, $created);
        return $created;
    }

    public function updateChannel(int $id, array $payload): array
    {
        $this->requireReady();
        $row = $this->requireChannelRow($id);
        $type = (string) $row['type'];
        $current = $this->decodeConfig($row);
        $before = $this->presentChannel($row);

        $name = array_key_exists('name', $payload)
            ? ($this->optString($payload['name'], 64, '渠道名称') ?? $this->defaultName($type))
            : (string) $row['name'];
        $config = array_key_exists('config', $payload)
            ? $this->normalizeConfig($type, (array) $payload['config'], $current)
            : $current;
        $enabled = array_key_exists('enabled', $payload) ? (bool) $payload['enabled'] : (int) $row['enabled'] === 1;

        Db::pdo()->prepare(
            'UPDATE notification_channels SET name = ?, config_json = ?, enabled = ?, updated_at = ? WHERE id = ?'
        )->execute([
            $name,
            $config === [] ? null : Secret::encrypt((string) json_encode($config, JSON_UNESCAPED_UNICODE)),
            $enabled ? 1 : 0,
            Clock::utcNow(),
            $id,
        ]);
        $after = $this->findChannel($id);
        AuditService::log('notify_channel.update', 'notify_channel', (string) $id, '修改通知渠道「' . $name . '」', $before, $after);
        return $after;
    }

    public function deleteChannel(int $id): array
    {
        $this->requireReady();
        $before = $this->presentChannel($this->requireChannelRow($id));
        Db::pdo()->prepare('DELETE FROM notification_channels WHERE id = ?')->execute([$id]);
        AuditService::log('notify_channel.delete', 'notify_channel', (string) $id, '删除通知渠道「' . $before['name'] . '」', $before, null);
        return ['deleted' => true, 'id' => $id];
    }

    /**
     * 渠道测试：给一次明确的成功 / 失败，10 秒内返回。
     * 浏览器通道由页面自己测（要授权、要弹出来），这里只给说明。
     */
    public function testChannel(array $payload): array
    {
        $this->requireReady();
        $id = isset($payload['id']) && is_numeric($payload['id']) ? (int) $payload['id'] : 0;
        if ($id > 0) {
            $row = $this->requireChannelRow($id);
            $type = (string) $row['type'];
            $current = $this->decodeConfig($row);
            $name = (string) $row['name'];
            // 编辑弹层里带着改了一半的配置过来：先测改后的，没带就测已存的
            $config = array_key_exists('config', $payload)
                ? $this->normalizeConfig($type, (array) $payload['config'], $current)
                : $current;
            if (array_key_exists('name', $payload) && is_string($payload['name']) && trim($payload['name']) !== '') {
                $name = mb_substr(trim($payload['name']), 0, 64);
            }
        } else {
            $type = (string) ($payload['type'] ?? '');
            if (!in_array($type, self::TYPES, true)) {
                throw ApiException::unprocessable('先选一个渠道类型');
            }
            $config = $this->normalizeConfig($type, (array) ($payload['config'] ?? []), null);
            $name = $this->optString($payload['name'] ?? null, 64, '渠道名称') ?? $this->defaultName($type);
        }

        $title = '排期本 · 渠道测试';
        $body = '看到这条说明「' . $name . '」配好了。';

        if ($type === 'browser') {
            return [
                'ok' => true,
                'message' => '浏览器通知不用测：打开「今日排期」页，有提醒时系统会弹浏览器通知；没授权就退回站内提示。',
                'channel' => $id > 0 ? $this->findChannel($id) : null,
            ];
        }

        $result = NotifySender::send($type, $config, $title, $body);

        if ($id > 0) {
            Db::pdo()->prepare(
                'UPDATE notification_channels SET last_test_at = ?, last_test_ok = ?, last_test_message = ?, updated_at = ? WHERE id = ?'
            )->execute([Clock::utcNow(), $result['ok'] ? 1 : 0, mb_substr($result['message'], 0, 250), Clock::utcNow(), $id]);
        }

        // 测试也记一笔，失败原因在推送记录里能查
        $this->insertLog([
            'slot_id' => null,
            'plan_date' => null,
            'account_id' => null,
            'event' => 'test',
            'lead_minutes' => null,
            'channel_id' => $id > 0 ? $id : null,
            'channel_type' => $type,
            'dedupe_key' => 'test|' . $type . '|' . ($id > 0 ? $id : 'new') . '|' . Clock::utcNow() . '|' . random_int(1000, 9999),
            'status' => $result['ok'] ? 'sent' : 'failed',
            'title' => $title,
            'body' => $body,
            'error_message' => $result['ok'] ? null : mb_substr($result['message'], 0, 490),
            'sent_at' => $result['ok'] ? Clock::utcNow() : null,
        ]);

        return [
            'ok' => $result['ok'],
            'message' => $result['message'],
            'channel' => $id > 0 ? $this->findChannel($id) : null,
        ];
    }

    // ------------------------------------------------------------ 推送记录

    public function logs(array $query): array
    {
        $this->requireReady();
        $limit = 50;
        if (isset($query['limit']) && $query['limit'] !== '') {
            if (!is_numeric($query['limit']) || (int) $query['limit'] < 1 || (int) $query['limit'] > 200) {
                throw ApiException::unprocessable('limit 必须在 1 到 200 之间');
            }
            $limit = (int) $query['limit'];
        }
        $rows = Db::pdo()->query(
            'SELECT l.id, l.slot_id, l.plan_date, l.account_id, l.event, l.lead_minutes, l.channel_id,
                    l.channel_type, l.status, l.title, l.body, l.error_message, l.created_at, l.sent_at,
                    a.name AS account_name
             FROM notification_logs l
             LEFT JOIN accounts a ON a.id = l.account_id
             ORDER BY l.id DESC LIMIT ' . $limit
        )->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'event' => (string) $row['event'],
                'status' => (string) $row['status'],
                'channel_type' => (string) $row['channel_type'],
                'account_name' => $row['account_name'],
                'plan_date' => $row['plan_date'],
                'slot_id' => $row['slot_id'] === null ? null : (int) $row['slot_id'],
                'title' => (string) $row['title'],
                'body' => (string) ($row['body'] ?? ''),
                'error_message' => $row['error_message'],
                'created_at' => Clock::toBeijing($row['created_at']),
                'sent_at' => Clock::toBeijing($row['sent_at']),
            ];
        }
        return ['logs' => $out, 'count' => count($out)];
    }

    // ------------------------------------------------------------ 调度

    /**
     * 扫今天还没勾的时间格，按设置生成到点提醒和逾期提醒。
     * 由 bin/notify.php 每分钟调用一次；页面开着时浏览器通道靠 pending() 取走。
     */
    public function dispatch(): array
    {
        $this->requireReady();
        try {
            return $this->dispatchOnce();
        } finally {
            $this->touchLastRun();
        }
    }

    private function dispatchOnce(): array
    {
        $pdo = Db::pdo();
        $today = Clock::today();
        $nowMinute = Clock::nowMinute();
        $settings = $this->settings();

        $summary = [
            'date' => $today,
            'now' => Clock::minuteToTime($nowMinute),
            'channels' => 0,
            'candidates' => 0,
            'sent' => 0,
            'failed' => 0,
            'queued' => 0,
            'duplicated' => 0,
            'dnd_skipped' => 0,
            'holiday_skipped' => 0,
            'expired' => 0,
        ];

        // 排了队却一直没人取走的浏览器提醒：过期作废，别攒着
        $expireStmt = $pdo->prepare(
            "UPDATE notification_logs
             SET status = 'skipped', error_message = '超过 2 小时没被取走，已作废'
             WHERE status = 'pending' AND created_at < ?"
        );
        $expireStmt->execute([Clock::utcAgo(self::PENDING_TTL_MINUTES)]);
        $summary['expired'] = $expireStmt->rowCount();

        // 法定节假日（开关打开）：今天一条提醒都不推，也不记幂等键，节后照常
        if (HolidayService::policy('skip_notify') && HolidayService::isHoliday($today)) {
            $summary['holiday_skipped'] = 1;
            return $summary;
        }

        $channels = $pdo->query(
            'SELECT id, type, name, config_json, enabled FROM notification_channels WHERE enabled = 1 ORDER BY id ASC'
        )->fetchAll();
        $summary['channels'] = count($channels);
        if ($channels === []) {
            return $summary;
        }

        $inDnd = $this->inDnd($nowMinute, $settings);
        if ($inDnd) {
            // 免打扰时段内一条都不发，也不记幂等键：时段过了还在窗口里的可以补发
            $summary['dnd_skipped'] = 1;
            return $summary;
        }

        $rows = $pdo->prepare(
            'SELECT s.id AS slot_id, s.minute_of_day, dp.account_id, dp.plan_date, a.name AS account_name
             FROM slots s
             JOIN day_plans dp ON dp.id = s.plan_id
             JOIN accounts a ON a.id = dp.account_id
             WHERE dp.plan_date = ? AND dp.day_type = ? AND s.checked_at IS NULL AND a.status <> ?
             ORDER BY dp.account_id ASC, s.minute_of_day ASC'
        );
        $rows->execute([$today, 'normal', 'archived']);
        $slots = $rows->fetchAll();
        if ($slots === []) {
            return $summary;
        }

        $contents = [];
        try {
            $contents = (new ContentService())->forSlots(array_column($slots, 'slot_id'));
        } catch (\Throwable $e) {
            $contents = [];
        }

        $lead = (int) $settings['lead_minutes'];
        $overdue = (int) $settings['overdue_minutes'];
        $nextSeen = [];

        foreach ($slots as $slot) {
            $accountId = (int) $slot['account_id'];
            $minute = (int) $slot['minute_of_day'];
            $isNext = !isset($nextSeen[$accountId]);
            $nextSeen[$accountId] = true;

            $event = null;
            if ($isNext && $nowMinute >= $minute - $lead && $nowMinute < $minute + $overdue) {
                $event = 'upcoming';
            } elseif ($nowMinute >= $minute + $overdue) {
                $event = 'overdue';
            }
            if ($event === null) {
                continue;
            }
            $summary['candidates']++;

            [$title, $body] = $this->buildMessage($slot, $event, $nowMinute, $contents[(int) $slot['slot_id']] ?? null);

            foreach ($channels as $channel) {
                $channelId = (int) $channel['id'];
                $type = (string) $channel['type'];
                $dedupe = $this->dedupeKey((int) $slot['slot_id'], (string) $slot['plan_date'], $event, $event === 'upcoming' ? $lead : null, $channelId);

                if ($type === 'browser') {
                    // 页面开着才弹得出来：先排队，等页面来取
                    $inserted = $this->insertLog([
                        'slot_id' => (int) $slot['slot_id'],
                        'plan_date' => (string) $slot['plan_date'],
                        'account_id' => $accountId,
                        'event' => $event,
                        'lead_minutes' => $event === 'upcoming' ? $lead : null,
                        'channel_id' => $channelId,
                        'channel_type' => $type,
                        'dedupe_key' => $dedupe,
                        'status' => 'pending',
                        'title' => $title,
                        'body' => $body,
                        'error_message' => null,
                        'sent_at' => null,
                    ]);
                    if ($inserted) {
                        $summary['queued']++;
                    } else {
                        $summary['duplicated']++;
                    }
                    continue;
                }

                $config = $this->decodeConfig($channel);
                if ($config === []) {
                    $this->insertLog([
                        'slot_id' => (int) $slot['slot_id'],
                        'plan_date' => (string) $slot['plan_date'],
                        'account_id' => $accountId,
                        'event' => $event,
                        'lead_minutes' => $event === 'upcoming' ? $lead : null,
                        'channel_id' => $channelId,
                        'channel_type' => $type,
                        'dedupe_key' => $dedupe,
                        'status' => 'failed',
                        'title' => $title,
                        'body' => $body,
                        'error_message' => '渠道配置是空的或解不开，重新填一次',
                        'sent_at' => null,
                    ]);
                    $summary['failed']++;
                    continue;
                }

                // 先占幂等键再发：发失败也只试一次，不会在每分钟的重试里刷屏
                $inserted = $this->insertLog([
                    'slot_id' => (int) $slot['slot_id'],
                    'plan_date' => (string) $slot['plan_date'],
                    'account_id' => $accountId,
                    'event' => $event,
                    'lead_minutes' => $event === 'upcoming' ? $lead : null,
                    'channel_id' => $channelId,
                    'channel_type' => $type,
                    'dedupe_key' => $dedupe,
                    'status' => 'pending',
                    'title' => $title,
                    'body' => $body,
                    'error_message' => null,
                    'sent_at' => null,
                ]);
                if (!$inserted) {
                    $summary['duplicated']++;
                    continue;
                }

                $result = NotifySender::send($type, $config, $title, $body);
                $pdo->prepare(
                    'UPDATE notification_logs SET status = ?, error_message = ?, sent_at = ? WHERE dedupe_key = ?'
                )->execute([
                    $result['ok'] ? 'sent' : 'failed',
                    $result['ok'] ? null : mb_substr($result['message'], 0, 490),
                    $result['ok'] ? Clock::utcNow() : null,
                    $dedupe,
                ]);
                if ($result['ok']) {
                    $summary['sent']++;
                } else {
                    $summary['failed']++;
                }
            }
        }

        return $summary;
    }

    /**
     * 页面兜底触发：计划任务没配或没跑起来时，页面开着也能扫。
     * 一分钟内只扫一次，并且和 bin/notify.php 抢同一把锁，不会两边同时发。
     */
    public function dispatchIfDue(int $throttleSeconds = 60): ?array
    {
        if (!$this->ready) {
            return null;
        }
        $dir = $this->lockDir();
        $file = $dir . '/notify.last';
        $last = @file_get_contents($file);
        if (is_string($last) && trim($last) !== '') {
            $elapsed = strtotime(Clock::utcNow() . ' UTC') - strtotime(trim($last) . ' UTC');
            if ($elapsed >= 0 && $elapsed < $throttleSeconds) {
                return null;
            }
        }
        $lock = @fopen($dir . '/notify.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return null; // 计划任务正在跑
        }
        try {
            return $this->dispatch();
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

    private function touchLastRun(): void
    {
        @file_put_contents($this->lockDir() . '/notify.last', Clock::utcNow());
    }

    /** 页面来取浏览器通道排队的提醒。 */
    public function pending(): array
    {
        if (!$this->ready) {
            // 表还没建好：安静返回空，别让页面每 30 秒报一次错
            return ['pending' => [], 'count' => 0];
        }
        try {
            // 计划任务没跑起来时，页面开着也照样能出提醒
            $this->dispatchIfDue();
        } catch (\Throwable $e) {
            // 兜底扫描失败不影响取提醒
        }
        $stmt = Db::pdo()->prepare(
            "SELECT id, slot_id, plan_date, account_id, event, title, body, created_at
             FROM notification_logs
             WHERE status = 'pending' AND channel_type = 'browser' AND created_at >= ?
             ORDER BY id ASC LIMIT 20"
        );
        $stmt->execute([Clock::utcAgo(self::PENDING_TTL_MINUTES)]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'slot_id' => $row['slot_id'] === null ? null : (int) $row['slot_id'],
                'date' => (string) $row['plan_date'],
                'account_id' => $row['account_id'] === null ? null : (int) $row['account_id'],
                'event' => (string) $row['event'],
                'title' => (string) $row['title'],
                'body' => (string) ($row['body'] ?? ''),
                'created_at' => Clock::toBeijing($row['created_at']),
            ];
        }
        return ['pending' => $out, 'count' => count($out)];
    }

    /** 页面展示完浏览器通知后回执。 */
    public function ack(array $ids): array
    {
        $this->requireReady();
        $clean = [];
        foreach ($ids as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $clean[(int) $id] = (int) $id;
            }
        }
        if ($clean === []) {
            return ['acked' => 0];
        }
        $placeholders = implode(', ', array_fill(0, count($clean), '?'));
        $stmt = Db::pdo()->prepare(
            "UPDATE notification_logs SET status = 'sent', sent_at = ?
             WHERE status = 'pending' AND channel_type = 'browser' AND id IN ({$placeholders})"
        );
        $stmt->execute(array_merge([Clock::utcNow()], array_values($clean)));
        return ['acked' => $stmt->rowCount()];
    }

    // ------------------------------------------------------------ 内部

    private function inDnd(int $nowMinute, array $settings): bool
    {
        if (empty($settings['dnd_enabled'])) {
            return false;
        }
        $start = $this->parseTime((string) $settings['dnd_start'], '免打扰开始时间');
        $end = $this->parseTime((string) $settings['dnd_end'], '免打扰结束时间');
        if ($start === null || $end === null || $start === $end) {
            return false;
        }
        // 跨零点的区间（23:00–07:00）要拆成两段判断
        if ($start < $end) {
            return $nowMinute >= $start && $nowMinute < $end;
        }
        return $nowMinute >= $start || $nowMinute < $end;
    }

    /** @return array{0:string, 1:string} */
    private function buildMessage(array $slot, string $event, int $nowMinute, ?array $content): array
    {
        $time = Clock::minuteToTime((int) $slot['minute_of_day']);
        $name = (string) $slot['account_name'];
        $minute = (int) $slot['minute_of_day'];

        if ($event === 'upcoming') {
            $diff = $minute - $nowMinute;
            if ($diff > 0) {
                $when = '还有 ' . Punctuality::duration($diff);
            } elseif ($diff === 0) {
                $when = '就是现在';
            } else {
                // 还在逾期宽限窗口里：到点没勾，提醒一次
                $when = '已经到点 ' . Punctuality::duration(-$diff) . '，还没勾';
            }
            $title = '排期本 · 该发了';
            $body = $name . ' ' . $time . '（' . $when . '）';
        } else {
            $title = '排期本 · 有排期逾期没勾';
            $body = $name . ' ' . $time . ' 已经过了 ' . Punctuality::duration($nowMinute - $minute) . ' 还没勾';
        }

        if ($content !== null && (string) ($content['summary'] ?? '') !== '') {
            $body .= "\n内容：" . (string) $content['summary'];
        }
        return [$title, $body];
    }

    private function dedupeKey(int $slotId, string $date, string $event, ?int $lead, int $channelId): string
    {
        $parts = [$slotId, $date, $event];
        if ($lead !== null) {
            $parts[] = 'lead' . $lead;
        }
        $parts[] = 'ch' . $channelId;
        return implode('|', $parts);
    }

    /** 幂等键冲突就返回 false：这一条已经推过或正在推。 */
    private function insertLog(array $data): bool
    {
        try {
            Db::pdo()->prepare(
                'INSERT INTO notification_logs
                 (slot_id, plan_date, account_id, event, lead_minutes, channel_id, channel_type, dedupe_key, status, title, body, error_message, created_at, sent_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $data['slot_id'],
                $data['plan_date'],
                $data['account_id'],
                $data['event'],
                $data['lead_minutes'],
                $data['channel_id'],
                $data['channel_type'],
                $data['dedupe_key'],
                $data['status'],
                mb_substr((string) $data['title'], 0, 200),
                $data['body'],
                $data['error_message'],
                Clock::utcNow(),
                $data['sent_at'],
            ]);
            return true;
        } catch (PDOException $e) {
            if ((int) $e->getCode() === 23000) {
                return false;
            }
            throw $e;
        }
    }

    private function requireChannelRow(int $id): array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT id, type, name, config_json, enabled, last_test_at, last_test_ok, last_test_message, created_at, updated_at
             FROM notification_channels WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('通知渠道不存在');
        }
        return $row;
    }

    private function findChannel(int $id): array
    {
        return $this->presentChannel($this->requireChannelRow($id));
    }

    private function presentChannel(array $row): array
    {
        $type = (string) $row['type'];
        $config = $this->decodeConfig($row);
        return [
            'id' => (int) $row['id'],
            'type' => $type,
            'type_label' => $this->typeLabel($type),
            'name' => (string) $row['name'],
            'enabled' => (int) $row['enabled'] === 1,
            // 只回显掩码：Webhook 的 key、邮箱密码都不回给页面
            'config' => (object) $this->maskConfig($type, $config),
            'configured' => $config !== [],
            'last_test_at' => Clock::toBeijing($row['last_test_at']),
            'last_test_ok' => $row['last_test_ok'] === null ? null : (int) $row['last_test_ok'] === 1,
            'last_test_message' => $row['last_test_message'],
            'created_at' => Clock::toBeijing($row['created_at']),
        ];
    }

    private function decodeConfig(array $row): array
    {
        $plain = Secret::decrypt($row['config_json'] ?? null);
        if ($plain === '') {
            return [];
        }
        $decoded = json_decode($plain, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function maskConfig(string $type, array $config): array
    {
        if ($type === 'browser') {
            return [];
        }
        if ($type === 'wecom' || $type === 'feishu') {
            $url = (string) ($config['url'] ?? '');
            return ['url' => $url === '' ? '' : Secret::maskUrl($url)];
        }
        return [
            'host' => (string) ($config['host'] ?? ''),
            'port' => (int) ($config['port'] ?? 0),
            'security' => (string) ($config['security'] ?? 'ssl'),
            'username' => (string) ($config['username'] ?? ''),
            'from' => (string) ($config['from'] ?? ''),
            'to' => (string) ($config['to'] ?? ''),
            'password' => (string) ($config['password'] ?? '') === '' ? '' : '********',
        ];
    }

    /** 更新时没填或填的是掩码（带 *）就沿用原值。 */
    private function normalizeConfig(string $type, array $payload, ?array $current): array
    {
        if ($type === 'browser') {
            return [];
        }

        $keep = static function ($value, $fallback) {
            if (!is_string($value)) {
                return $fallback;
            }
            $value = trim($value);
            if ($value === '' || str_contains($value, '*')) {
                return $fallback;
            }
            return $value;
        };

        if ($type === 'wecom' || $type === 'feishu') {
            $url = $keep($payload['url'] ?? null, (string) ($current['url'] ?? ''));
            if ($url === '') {
                throw ApiException::unprocessable('Webhook 地址不能为空');
            }
            // 只收 https，且不能指向服务器本机或内网（保存时就拦，别等真发请求才发现）
            UrlGuard::assertShape($url);
            return ['url' => $url];
        }

        $host = $keep($payload['host'] ?? null, (string) ($current['host'] ?? ''));
        if ($host === '' || mb_strlen($host) > 255) {
            throw ApiException::unprocessable('SMTP 服务器不能为空，且不超过 255 个字符');
        }
        $port = $payload['port'] ?? ($current['port'] ?? 465);
        if (!is_numeric($port) || (int) $port < 1 || (int) $port > 65535) {
            throw ApiException::unprocessable('端口号不对');
        }
        $security = (string) ($payload['security'] ?? ($current['security'] ?? 'ssl'));
        if (!in_array($security, ['ssl', 'tls', 'none'], true)) {
            throw ApiException::unprocessable('加密方式只能是 SSL、STARTTLS 或不加密');
        }
        $from = $keep($payload['from'] ?? null, (string) ($current['from'] ?? ''));
        $to = $keep($payload['to'] ?? null, (string) ($current['to'] ?? ''));
        if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            throw ApiException::unprocessable('发件人得是一个邮箱地址');
        }
        if ($to === '' || mb_strlen($to) > 500) {
            throw ApiException::unprocessable('收件人不能为空，且不超过 500 个字符');
        }
        $recipients = [];
        foreach (preg_split('/[,;，；\s]+/u', $to) ?: [] as $addr) {
            $addr = trim($addr);
            if ($addr === '') {
                continue;
            }
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                throw ApiException::unprocessable('收件人「' . $addr . '」不是邮箱地址');
            }
            $recipients[] = $addr;
        }
        if ($recipients === []) {
            throw ApiException::unprocessable('收件人不能为空');
        }

        return [
            'host' => $host,
            'port' => (int) $port,
            'security' => $security,
            'username' => $keep($payload['username'] ?? null, (string) ($current['username'] ?? '')),
            'password' => $keep($payload['password'] ?? null, (string) ($current['password'] ?? '')),
            'from' => $from,
            'to' => implode(', ', $recipients),
        ];
    }

    private function typeLabel(string $type): string
    {
        $map = [
            'browser' => '浏览器通知',
            'wecom' => '企业微信群机器人',
            'feishu' => '飞书群机器人',
            'email' => '邮件',
        ];
        return $map[$type] ?? $type;
    }

    private function defaultName(string $type): string
    {
        return $this->typeLabel($type);
    }

    private function parseTime(string $value, string $label): ?int
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($value), $m)) {
            throw ApiException::unprocessable($label . '格式应为 HH:mm');
        }
        $h = (int) $m[1];
        $i = (int) $m[2];
        if ($h > 23 || $i > 59) {
            throw ApiException::unprocessable($label . '不是有效时间');
        }
        return $h * 60 + $i;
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
}
