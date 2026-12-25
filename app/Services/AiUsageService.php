<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Db;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Token 消耗：每次调用大模型都记一笔，失败也记（方便排查）。
 * 时间戳按 UTC 存，统计时按北京时间切天。
 */
final class AiUsageService
{
    public const SCENES = [
        'reminder' => '每日提醒',
        'weekly' => '周报复盘',
        'memory' => '账号记忆',
        'test' => '连通测试',
        'other' => '其他',
    ];

    public static function record(
        ?int $channelId,
        string $channelName,
        string $scene,
        string $model,
        array $usage,
        bool $ok,
        ?string $error = null,
        int $durationMs = 0
    ): void {
        $stmt = Db::pdo()->prepare(
            'INSERT INTO ai_usage
                (channel_id, channel_name, scene, model, prompt_tokens, completion_tokens, total_tokens, ok, error_message, duration_ms, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $channelId,
            mb_substr($channelName, 0, 64),
            $scene,
            mb_substr($model, 0, 128),
            (int) ($usage['prompt'] ?? 0),
            (int) ($usage['completion'] ?? 0),
            (int) ($usage['total'] ?? 0),
            $ok ? 1 : 0,
            $error === null ? null : mb_substr($error, 0, 255),
            max(0, $durationMs),
            Clock::utcNow(),
        ]);
    }

    /** 北京时间的某个时刻 → UTC 字符串（库里存的是 UTC）。 */
    private static function utc(string $beijingDateTime): string
    {
        return (new DateTimeImmutable($beijingDateTime, Clock::tz()))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    }

    public function stats(): array
    {
        $pdo = Db::pdo();
        $today = Clock::today();
        $todayStart = self::utc($today . ' 00:00:00');
        $weekStart = self::utc(Clock::addDays($today, -6) . ' 00:00:00');

        $summary = function (string $where, array $params) use ($pdo): array {
            $sql = 'SELECT COUNT(*) AS calls,
                           COALESCE(SUM(prompt_tokens), 0) AS prompt,
                           COALESCE(SUM(completion_tokens), 0) AS completion,
                           COALESCE(SUM(total_tokens), 0) AS total,
                           COALESCE(SUM(CASE WHEN ok = 0 THEN 1 ELSE 0 END), 0) AS failed
                    FROM ai_usage' . $where;
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch() ?: [];
            return [
                'calls' => (int) ($row['calls'] ?? 0),
                'prompt' => (int) ($row['prompt'] ?? 0),
                'completion' => (int) ($row['completion'] ?? 0),
                'total' => (int) ($row['total'] ?? 0),
                'failed' => (int) ($row['failed'] ?? 0),
            ];
        };

        $byScene = $pdo->query(
            'SELECT scene, COUNT(*) AS calls, COALESCE(SUM(total_tokens), 0) AS total
             FROM ai_usage GROUP BY scene ORDER BY total DESC, scene ASC'
        )->fetchAll();
        $scenes = [];
        foreach ($byScene as $row) {
            $scene = (string) $row['scene'];
            $scenes[] = [
                'scene' => $scene,
                'label' => self::SCENES[$scene] ?? $scene,
                'calls' => (int) $row['calls'],
                'total' => (int) $row['total'],
            ];
        }

        // 按通道名合并：草稿测试（还没保存的通道）channel_id 为空，跟保存后的同名通道算同一个
        $byChannel = $pdo->query(
            'SELECT MAX(COALESCE(channel_id, 0)) AS channel_id, channel_name,
                    COUNT(*) AS calls, COALESCE(SUM(total_tokens), 0) AS total
             FROM ai_usage GROUP BY channel_name ORDER BY total DESC'
        )->fetchAll();
        $channels = [];
        foreach ($byChannel as $row) {
            $channels[] = [
                'channel_id' => (int) $row['channel_id'],
                'channel_name' => (string) $row['channel_name'],
                'calls' => (int) $row['calls'],
                'total' => (int) $row['total'],
            ];
        }

        // 最近 14 天每天的消耗
        $days = [];
        $dayStmt = $pdo->prepare(
            'SELECT COUNT(*) AS calls, COALESCE(SUM(total_tokens), 0) AS total
             FROM ai_usage WHERE created_at >= ? AND created_at < ?'
        );
        for ($i = 13; $i >= 0; $i--) {
            $date = Clock::addDays($today, -$i);
            $dayStmt->execute([self::utc($date . ' 00:00:00'), self::utc(Clock::addDays($date, 1) . ' 00:00:00')]);
            $row = $dayStmt->fetch() ?: [];
            $days[] = [
                'date' => $date,
                'calls' => (int) ($row['calls'] ?? 0),
                'total' => (int) ($row['total'] ?? 0),
            ];
        }

        $recent = $pdo->query(
            'SELECT id, channel_name, scene, model, prompt_tokens, completion_tokens, total_tokens,
                    ok, error_message, duration_ms, created_at
             FROM ai_usage ORDER BY id DESC LIMIT 40'
        )->fetchAll();
        $rows = [];
        foreach ($recent as $row) {
            $scene = (string) $row['scene'];
            $rows[] = [
                'id' => (int) $row['id'],
                'channel_name' => (string) $row['channel_name'],
                'scene' => $scene,
                'scene_label' => self::SCENES[$scene] ?? $scene,
                'model' => (string) $row['model'],
                'prompt_tokens' => (int) $row['prompt_tokens'],
                'completion_tokens' => (int) $row['completion_tokens'],
                'total_tokens' => (int) $row['total_tokens'],
                'ok' => (bool) $row['ok'],
                'error_message' => $row['error_message'],
                'duration_ms' => (int) $row['duration_ms'],
                'created_at' => self::toBeijing((string) $row['created_at']),
            ];
        }

        return [
            'today' => $summary(' WHERE created_at >= ?', [$todayStart]),
            'week' => $summary(' WHERE created_at >= ?', [$weekStart]),
            'total' => $summary('', []),
            'by_scene' => $scenes,
            'by_channel' => $channels,
            'days' => $days,
            'recent' => $rows,
        ];
    }

    /** UTC 字符串 → 北京时间展示字符串。 */
    public static function toBeijing(string $utc): string
    {
        if ($utc === '') {
            return '';
        }
        try {
            return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
                ->setTimezone(Clock::tz())
                ->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            return $utc;
        }
    }
}
