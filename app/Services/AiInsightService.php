<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AiException;
use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Db;
use App\Core\Schema;
use App\Support\TimeGen;
use DateTimeImmutable;
use DateTimeZone;

/**
 * AI 场景编排：每日提醒（含排期建议、选题灵感）、周报复盘、账号记忆分析。
 *
 * 每日提醒按天缓存，成功结果 3 小时后才重新生成；生成失败时保留上一次的好结果，
 * 10 分钟内不重试，避免页面每刷新一次就烧一次 Token。
 */
final class AiInsightService
{
    public const REMINDER_TTL = 3 * 3600;
    private const WEEKLY_TTL = 12 * 3600;
    private const ERROR_TTL = 600;
    /** 没解析出 JSON 时的兜底缓存：只留 1 分钟，下次打开就重试，绝不让原始 JSON 挂 3 小时 */
    private const RAW_TTL = 60;

    private AiChannelService $channels;
    private MemoryService $memories;
    private PlanService $plans;
    private NoteService $notes;
    private AccountService $accounts;
    private RuleService $rules;

    public function __construct()
    {
        Schema::ensureAi();
        $this->channels = new AiChannelService();
        $this->memories = new MemoryService();
        $this->plans = new PlanService();
        $this->notes = new NoteService();
        $this->accounts = new AccountService();
        $this->rules = new RuleService();
    }

    // ------------------------------------------------------------ 每日提醒

    public function reminder(string $date, bool $force): array
    {
        if (!Clock::isValidDate($date)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        $channel = $this->channels->resolveForUse();
        if ($channel === null) {
            return $this->unconfigured('daily', $date);
        }

        $existing = $this->loadDocument('daily', $date);
        if (!$force && $existing !== null && !$this->expired($existing)) {
            return $this->presentDocument($existing, 'daily', $date, true);
        }

        $context = $this->buildDailyContext($date);
        if ($context['accounts'] === []) {
            return [
                'status' => 'empty',
                'kind' => 'daily',
                'scope_key' => $date,
                'cached' => false,
                'stale' => false,
                'age_seconds' => null,
                'message' => '还没有账号，先去「账号管理」添加账号，AI 才有东西可提醒',
                'payload' => null,
                'raw_text' => null,
                'error_message' => null,
                'generated_at' => null,
                'expires_at' => null,
                'refresh_in_seconds' => 0,
                'ttl_seconds' => self::REMINDER_TTL,
                'channel' => $this->channelInfo($channel),
            ];
        }

        return $this->generate(
            'daily',
            $date,
            $channel,
            $this->dailySystemPrompt(),
            $this->dailyUserPrompt($context),
            self::REMINDER_TTL,
            2000,
            function (array $json) use ($context): array {
                return $this->normalizeReminder($json, $context);
            }
        );
    }

    // ------------------------------------------------------------ 周报复盘

    public function weekly(string $start, bool $force): array
    {
        if (!Clock::isValidDate($start)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        $channel = $this->channels->resolveForUse();
        if ($channel === null) {
            return $this->unconfigured('weekly', $start);
        }

        $existing = $this->loadDocument('weekly', $start);
        if (!$force && $existing !== null && !$this->expired($existing)) {
            return $this->presentDocument($existing, 'weekly', $start, true);
        }

        $context = $this->buildWeeklyContext($start);
        if ($context['accounts'] === []) {
            $future = $start > Clock::today();
            return [
                'status' => 'empty',
                'kind' => 'weekly',
                'scope_key' => $start,
                'cached' => false,
                'stale' => false,
                'age_seconds' => null,
                'message' => $future ? '这一周还没开始，也还没有排期' : '这一周还没有任何排期记录',
                'payload' => null,
                'raw_text' => null,
                'error_message' => null,
                'generated_at' => null,
                'expires_at' => null,
                'refresh_in_seconds' => 0,
                'ttl_seconds' => self::WEEKLY_TTL,
                'channel' => $this->channelInfo($channel),
            ];
        }

        return $this->generate(
            'weekly',
            $start,
            $channel,
            $this->weeklySystemPrompt(),
            $this->weeklyUserPrompt($context),
            self::WEEKLY_TTL,
            2500,
            function (array $json) use ($context): array {
                return $this->normalizeWeekly($json, $context);
            }
        );
    }

    // ------------------------------------------------------------ 账号记忆

    public function analyzeAccount(int $accountId): array
    {
        $account = Repo::requireAccount($accountId);
        $channel = $this->channels->resolveForUse();
        if ($channel === null) {
            throw ApiException::unprocessable('还没有可用的模型通道，先去「系统设置 → AI 设置」添加并启用一个');
        }

        $metrics = $this->memories->metrics($accountId, 14);
        $memory = $this->memories->get($accountId);
        $rule = $this->rules->currentRule($accountId);

        $context = [
            'account' => [
                'id' => $accountId,
                'name' => (string) $account['name'],
                'platform' => (string) $account['platform_name'],
                'status' => (string) $account['status'],
                'memo' => (string) ($account['memo'] ?? ''),
                'rule' => $rule === null ? null : TimeGen::describe($rule['config'] ?? []),
                'rule_config' => $rule === null ? null : [
                    'mode' => (string) ($rule['config']['mode'] ?? ''),
                    'count' => (int) ($rule['config']['count'] ?? 0),
                    'start' => Clock::minuteToTime((int) ($rule['config']['start'] ?? 0)),
                    'end' => Clock::minuteToTime((int) ($rule['config']['end'] ?? 0)),
                    'latest' => Clock::minuteToTime((int) ($rule['config']['latest'] ?? 1439)),
                ],
            ],
            'metrics' => [
                'window_days' => $metrics['window_days'],
                'planned_days' => $metrics['planned_days'],
                'rest_days' => $metrics['rest_days'],
                'total' => $metrics['total'],
                'done' => $metrics['done'],
                'rate' => $metrics['rate'],
                'rate_7d' => $metrics['rate_7d'],
                'streak_missed' => $metrics['streak_missed'],
                'last_full_date' => $metrics['last_full_date'],
                'missed_hours' => $metrics['missed_hours'],
                // 准时率：完成率只说明发没发，这里才说明按没按时
                'on_time_rate' => $metrics['on_time_rate'],
                'avg_delay_minutes' => $metrics['avg_delay_minutes'],
                'delay_buckets' => $metrics['delay_buckets'],
                'worst_delay_hours' => $metrics['worst_delay_hours'],
                'days' => array_map(static function (array $day): array {
                    return [
                        'date' => $day['date'],
                        'total' => $day['total'],
                        'done' => $day['done'],
                        'rest' => $day['rest'],
                    ];
                }, $metrics['days']),
            ],
            'existing_memory' => [
                'ai_summary' => $memory['ai_summary'],
                'manual_notes' => $memory['manual_notes'],
            ],
            'notes' => $this->notesContext(),
        ];

        try {
            $res = AiClient::chat(
                $channel,
                $this->memorySystemPrompt(),
                $this->memoryUserPrompt($context),
                ['max_tokens' => $this->sceneMaxTokens($channel, 1200), 'timeout' => 90]
            );
        } catch (AiException $e) {
            AiUsageService::record(
                (int) $channel['id'],
                (string) $channel['name'],
                'memory',
                (string) $channel['model'],
                [],
                false,
                $e->getMessage(),
                0
            );
            throw ApiException::unprocessable($e->getMessage());
        }

        AiUsageService::record(
            (int) $channel['id'],
            (string) $channel['name'],
            'memory',
            (string) $res['model'],
            $res['usage'],
            true,
            null,
            (int) $res['duration_ms']
        );

        $json = $this->parseJson($res['text']);
        if ($json === null) {
            $summary = $this->str($res['text'], 600);
            $highlights = ['wins' => [], 'risks' => [], 'suggestions' => []];
        } else {
            $summary = $this->str($json['summary'] ?? '', 600);
            $highlights = [
                'wins' => $this->strList($json['wins'] ?? [], 5, 120),
                'risks' => $this->strList($json['risks'] ?? [], 5, 120),
                'suggestions' => $this->strList($json['suggestions'] ?? [], 5, 120),
            ];
        }
        if ($summary === '') {
            $summary = '这次分析没有拿到有效内容，过一会儿再试一次。';
        }

        $snapshot = [
            'rate' => $metrics['rate'],
            'rate_7d' => $metrics['rate_7d'],
            'streak_missed' => $metrics['streak_missed'],
            'planned_days' => $metrics['planned_days'],
            'total' => $metrics['total'],
            'done' => $metrics['done'],
            'missed_hours' => $metrics['missed_hours'],
            'last_full_date' => $metrics['last_full_date'],
            'window_days' => $metrics['window_days'],
            'on_time_rate' => $metrics['on_time_rate'],
            'avg_delay_minutes' => $metrics['avg_delay_minutes'],
        ];
        $this->memories->saveAnalysis($accountId, $summary, $highlights, $snapshot);

        return ['status' => 'ok', 'memory' => $this->memories->get($accountId)];
    }

    /**
     * 自动补记忆：挑出还没分析过、或分析结果超过 7 天的账号，每次最多分析 $limit 个。
     */
    public function autoAnalyze(int $limit = 2): array
    {
        $channel = $this->channels->resolveForUse();
        if ($channel === null) {
            return ['analyzed' => [], 'message' => '没有可用的模型通道'];
        }

        $stale = $this->staleAccounts($limit);
        $done = [];
        foreach ($stale as $accountId) {
            try {
                $this->analyzeAccount($accountId);
                $done[] = $accountId;
            } catch (ApiException $e) {
                break; // 通道出问题就别接着烧了
            }
        }
        return ['analyzed' => $done];
    }

    /** 需要补分析的账号：没分析过，或上次分析超过 7 天。 */
    public function staleAccounts(int $limit = 2): array
    {
        $cutoff = Clock::now()->modify('-7 days')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $stmt = Db::pdo()->prepare(
            "SELECT a.id FROM accounts a
             LEFT JOIN account_memories m ON m.account_id = a.id
             WHERE a.status <> 'archived'
               AND (m.id IS NULL OR m.last_analyzed_at IS NULL OR m.last_analyzed_at < ?)
             ORDER BY a.sort_no ASC, a.id ASC
             LIMIT ?"
        );
        $stmt->bindValue(1, $cutoff);
        $stmt->bindValue(2, max(1, $limit), \PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    // ------------------------------------------------------------ 排期建议一键应用

    public function applyAdvice(array $payload): array
    {
        $accountId = (int) ($payload['account_id'] ?? 0);
        if ($accountId <= 0) {
            throw ApiException::unprocessable('缺少账号编号');
        }
        $field = strtolower(trim((string) ($payload['field'] ?? '')));
        if (!in_array($field, ['count', 'start', 'end'], true)) {
            throw ApiException::unprocessable('这条建议不支持一键应用');
        }
        $value = $payload['value'] ?? null;
        $effectiveDate = (string) ($payload['effective_date'] ?? Clock::addDays(Clock::today(), 1));
        if (!Clock::isValidDate($effectiveDate)) {
            throw ApiException::unprocessable('生效日期格式不正确');
        }
        if ($effectiveDate < Clock::today()) {
            throw ApiException::unprocessable('生效日期不能早于今天');
        }

        $account = Repo::requireAccount($accountId);
        if (($account['status'] ?? '') !== 'active') {
            throw ApiException::unprocessable('这个账号已暂停或归档，AI 建议不适用');
        }
        // 以生效日当天的规则为底，连续应用多条建议时不会互相覆盖
        $rule = $this->rules->currentRule($accountId, $effectiveDate);
        if ($rule === null || !is_array($rule['config'] ?? null)) {
            throw ApiException::unprocessable('这个账号现在没有时间规则，先去账号管理设置');
        }
        $config = $rule['config'];
        $mode = (string) ($config['mode'] ?? $rule['mode'] ?? '');

        if ($mode === TimeGen::MODE_MANUAL) {
            throw ApiException::unprocessable('这个账号用的是「指定时间」，AI 建议不适用，请直接改时间点');
        }

        if ($field === 'count') {
            $max = (int) Config::get('max_daily_count', 100);
            if (!is_numeric($value) || (int) $value < 1 || (int) $value > $max) {
                throw ApiException::unprocessable("每日条数必须在 1 到 {$max} 之间");
            }
            $config['count'] = (int) $value;
        } else {
            $minute = TimeGen::toMinute($value, $field === 'start' ? '开始时间' : '结束时间');
            $config[$field] = $minute;
            if ((int) $config['start'] >= (int) $config['end']) {
                throw ApiException::unprocessable('开始时间必须早于结束时间');
            }
        }

        $account = $this->accounts->update($accountId, [
            'config' => $config,
            'effective_date' => $effectiveDate,
        ]);

        // 新规则从生效日起算：把还没人动过的排期按新规则重排，手动排过的不碰
        $rebuild = $this->plans->rebuildUntouched($accountId, $effectiveDate);

        return [
            'account' => $account,
            'applied' => [
                'account_id' => $accountId,
                'field' => $field,
                'value' => $field === 'count' ? (int) $value : (string) $value,
                'effective_date' => $effectiveDate,
                'rebuilt_dates' => $rebuild['rebuilt'],
                'kept_days' => $rebuild['kept'],
            ],
        ];
    }

    // ------------------------------------------------------------ 生成与缓存

    private function generate(
        string $kind,
        string $scopeKey,
        array $channel,
        string $system,
        string $user,
        int $ttl,
        int $wantTokens,
        callable $normalize
    ): array {
        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }

        $existing = $this->loadDocument($kind, $scopeKey);
        $previousPayload = $existing === null ? null : Repo::decodeJson($existing['payload_json'] ?? null);
        $scene = $kind === 'daily' ? 'reminder' : 'weekly';

        $res = null;
        $json = null;
        $callError = null;
        $budget = $wantTokens;

        // 最多两次：第一次按预算跑，被长度上限截断导致 JSON 解析失败时，预算翻倍再试一次
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $res = AiClient::chat($channel, $system, $user, [
                    'max_tokens' => $this->sceneMaxTokens($channel, $budget),
                    'timeout' => 120,
                ]);
            } catch (AiException $e) {
                $callError = $e->getMessage();
                AiUsageService::record(
                    (int) $channel['id'],
                    (string) $channel['name'],
                    $scene,
                    (string) $channel['model'],
                    [],
                    false,
                    $callError,
                    0
                );
                break;
            }

            AiUsageService::record(
                (int) $channel['id'],
                (string) $channel['name'],
                $scene,
                (string) $res['model'],
                $res['usage'],
                true,
                null,
                (int) $res['duration_ms']
            );

            $json = $this->parseJson($res['text']);
            if ($json !== null) {
                break;
            }
            if (empty($res['truncated']) || $attempt === 2) {
                break;
            }
            $budget = $wantTokens * 2;
        }

        if ($res === null) {
            // 调用失败：保留上一次的好结果，10 分钟内不重试
            $this->saveDocument(
                $kind,
                $scopeKey,
                $previousPayload,
                $existing === null ? null : (string) ($existing['raw_text'] ?? ''),
                (int) $channel['id'],
                'error',
                $callError ?? '模型调用失败',
                $existing === null ? Clock::utcNow() : (string) $existing['generated_at'],
                $this->utcPlus(self::ERROR_TTL)
            );
            $doc = $this->loadDocument($kind, $scopeKey);
            return $this->presentDocument($doc ?? [], $kind, $scopeKey, false);
        }

        if ($json === null) {
            // 解析失败绝不按正常 TTL 缓存：
            // 上一次有内容就顶着上一次的内容（10 分钟后再试），没有就只留 1 分钟
            $truncated = !empty($res['truncated']);
            $reason = $truncated
                ? '模型回答被长度上限截断了，JSON 没写完'
                : '模型返回的内容不是完整的 JSON';
            if ($previousPayload !== null) {
                $this->saveDocument(
                    $kind,
                    $scopeKey,
                    $previousPayload,
                    (string) $res['text'],
                    (int) $channel['id'],
                    'error',
                    $reason . '，下面是上一次生成的内容',
                    $existing === null ? Clock::utcNow() : (string) $existing['generated_at'],
                    $this->utcPlus(self::ERROR_TTL)
                );
            } else {
                $this->saveDocument(
                    $kind,
                    $scopeKey,
                    null,
                    (string) $res['text'],
                    (int) $channel['id'],
                    'raw',
                    $reason,
                    Clock::utcNow(),
                    $this->utcPlus(self::RAW_TTL)
                );
            }
            $doc = $this->loadDocument($kind, $scopeKey);
            return $this->presentDocument($doc ?? [], $kind, $scopeKey, false);
        }

        $payload = $normalize($json);
        $payload['_fp'] = $this->fingerprint($kind, $scopeKey);

        $this->saveDocument(
            $kind,
            $scopeKey,
            $payload,
            $res['text'],
            (int) $channel['id'],
            'ok',
            null,
            Clock::utcNow(),
            $this->utcPlus($ttl)
        );

        $doc = $this->loadDocument($kind, $scopeKey);
        return $this->presentDocument($doc ?? [], $kind, $scopeKey, false);
    }

    /**
     * 这一刻的数据指纹：缓存里的 AI 文本是不是基于旧数据写的，靠它判断。
     * 勾选、补排、改时间都会改变指纹，前端据此提示「数据变了，点刷新重新生成」。
     */
    private function fingerprint(string $kind, string $scopeKey): string
    {
        $pdo = Db::pdo();
        $from = $scopeKey;
        $to = $kind === 'daily' ? $scopeKey : Clock::addDays($scopeKey, 6);

        $stmt = $pdo->prepare(
            'SELECT COUNT(DISTINCT dp.account_id) AS accounts,
                    COUNT(s.id) AS total,
                    COALESCE(SUM(s.checked_at IS NOT NULL), 0) AS done,
                    COALESCE(MAX(dp.version), 0) AS ver
             FROM day_plans dp LEFT JOIN slots s ON s.plan_id = dp.id
             WHERE dp.plan_date BETWEEN ? AND ?'
        );
        $stmt->execute([$from, $to]);
        $row = $stmt->fetch();
        $op = $pdo->prepare(
            'SELECT COALESCE(MAX(o.id), 0) FROM operations o JOIN day_plans dp ON dp.id = o.plan_id
             WHERE dp.plan_date BETWEEN ? AND ?'
        );
        $op->execute([$from, $to]);
        $maxOperation = (int) $op->fetchColumn();

        return md5((string) json_encode([$kind, $scopeKey, $row ?: [], $maxOperation], JSON_UNESCAPED_UNICODE));
    }

    private function loadDocument(string $kind, string $scopeKey): ?array
    {
        $stmt = Db::pdo()->prepare('SELECT * FROM ai_documents WHERE kind = ? AND scope_key = ?');
        $stmt->execute([$kind, $scopeKey]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    private function saveDocument(
        string $kind,
        string $scopeKey,
        ?array $payload,
        ?string $rawText,
        ?int $channelId,
        string $status,
        ?string $error,
        string $generatedAt,
        string $expiresAt
    ): void {
        $pdo = Db::pdo();
        $now = Clock::utcNow();
        $payloadJson = $payload === null ? null : Repo::encodeJson($payload);
        $rawText = $rawText === null ? null : mb_substr($rawText, 0, 60000);

        $exists = $this->loadDocument($kind, $scopeKey);
        if ($exists === null) {
            $pdo->prepare(
                'INSERT INTO ai_documents
                    (kind, scope_key, payload_json, raw_text, channel_id, status, error_message, generated_at, expires_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $kind,
                $scopeKey,
                $payloadJson,
                $rawText,
                $channelId,
                $status,
                $error === null ? null : mb_substr($error, 0, 255),
                $generatedAt,
                $expiresAt,
                $now,
                $now,
            ]);
            return;
        }

        $pdo->prepare(
            'UPDATE ai_documents
             SET payload_json = ?, raw_text = ?, channel_id = ?, status = ?, error_message = ?,
                 generated_at = ?, expires_at = ?, updated_at = ?
             WHERE id = ?'
        )->execute([
            $payloadJson,
            $rawText,
            $channelId,
            $status,
            $error === null ? null : mb_substr($error, 0, 255),
            $generatedAt,
            $expiresAt,
            $now,
            (int) $exists['id'],
        ]);
    }

    private function expired(array $doc): bool
    {
        return (string) $doc['expires_at'] <= Clock::utcNow();
    }

    private function presentDocument(array $doc, string $kind, string $scopeKey, bool $cached): array
    {
        $payload = Repo::decodeJson($doc['payload_json'] ?? null);
        $expiresIn = 0;
        if (!empty($doc['expires_at'])) {
            $expiresIn = max(0, strtotime((string) $doc['expires_at'] . ' UTC') - strtotime(Clock::utcNow() . ' UTC'));
        }
        // 缓存里的内容是不是基于旧数据写的：指纹对不上就标「数据已变」
        $stale = false;
        if (is_array($payload) && isset($payload['_fp'])) {
            $stale = $payload['_fp'] !== $this->fingerprint($kind, $scopeKey);
            unset($payload['_fp']);
        }
        $ageSeconds = null;
        if (!empty($doc['generated_at'])) {
            $ageSeconds = max(0, strtotime(Clock::utcNow() . ' UTC') - strtotime((string) $doc['generated_at'] . ' UTC'));
        }
        $channel = null;
        if (!empty($doc['channel_id'])) {
            $stmt = Db::pdo()->prepare('SELECT id, name, model FROM ai_channels WHERE id = ?');
            $stmt->execute([(int) $doc['channel_id']]);
            $row = $stmt->fetch();
            if ($row !== false) {
                $channel = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'model' => (string) $row['model']];
            }
        }

        return [
            'status' => (string) ($doc['status'] ?? 'ok'),
            'kind' => $kind,
            'scope_key' => $scopeKey,
            'cached' => $cached,
            'stale' => $stale,
            'age_seconds' => $ageSeconds,
            'generated_at' => empty($doc['generated_at']) ? null : AiUsageService::toBeijing((string) $doc['generated_at']),
            'expires_at' => empty($doc['expires_at']) ? null : AiUsageService::toBeijing((string) $doc['expires_at']),
            'refresh_in_seconds' => $expiresIn,
            'ttl_seconds' => $kind === 'daily' ? self::REMINDER_TTL : self::WEEKLY_TTL,
            'channel' => $channel,
            'payload' => $payload,
            'raw_text' => $doc['raw_text'] ?? null,
            'error_message' => $doc['error_message'] ?? null,
            'message' => null,
        ];
    }

    private function unconfigured(string $kind, string $scopeKey): array
    {
        return [
            'status' => 'unconfigured',
            'kind' => $kind,
            'scope_key' => $scopeKey,
            'cached' => false,
            'stale' => false,
            'age_seconds' => null,
            'message' => '还没有可用的模型通道，去「系统设置 → AI 设置」添加并启用一个',
            'payload' => null,
            'raw_text' => null,
            'error_message' => null,
            'generated_at' => null,
            'expires_at' => null,
            'refresh_in_seconds' => 0,
            'ttl_seconds' => $kind === 'daily' ? self::REMINDER_TTL : self::WEEKLY_TTL,
            'channel' => null,
        ];
    }

    private function channelInfo(array $channel): array
    {
        return [
            'id' => (int) $channel['id'],
            'name' => (string) $channel['name'],
            'model' => (string) $channel['model'],
        ];
    }

    private function sceneMaxTokens(array $channel, int $want): int
    {
        // 开了深度思考的模型会先烧掉一批思考 Token，正文预算得留出来，不然 JSON 会被截断
        if (!empty($channel['thinking'])) {
            $want += 2048;
        }
        $configured = (int) ($channel['max_tokens'] ?? 0);
        if ($configured <= 0) {
            return $want;
        }
        return max(512, min($configured, $want));
    }

    private function utcPlus(int $seconds): string
    {
        return Clock::now()->modify('+' . $seconds . ' seconds')
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    }

    // ------------------------------------------------------------ 上下文

    private function buildDailyContext(string $date): array
    {
        $day = $this->plans->getDay($date);
        $rulesByAccount = Repo::rulesOverlapping($date, $date);
        $accounts = [];
        foreach ($day['groups'] as $group) {
            foreach ($group['accounts'] as $entry) {
                $accountId = (int) $entry['account_id'];
                $memory = $this->memories->get($accountId);
                $metrics = $memory['metrics'];
                $rule = Repo::ruleForDate($accountId, $date, $rulesByAccount);
                $mode = is_array($rule) ? (string) ($rule['config']['mode'] ?? $rule['mode'] ?? '') : '';

                $times = [];
                $pending = [];
                $overdue = [];
                foreach ($entry['slots'] as $slot) {
                    $times[] = $slot['time'];
                    if (!$slot['checked']) {
                        $pending[] = $slot['time'];
                        if (!empty($slot['past'])) {
                            $overdue[] = $slot['time'];
                        }
                    }
                }

                $accounts[] = [
                    'account_id' => $accountId,
                    'name' => (string) $entry['name'],
                    'platform' => (string) $entry['platform_name'],
                    'status' => (string) $entry['status'],
                    'rule' => $entry['rule_summary'],
                    'rule_mode' => $mode,
                    'today' => [
                        'rest' => (bool) $entry['rest'],
                        'total' => (int) $entry['total'],
                        'done' => (int) $entry['done'],
                        'times' => $times,
                        'pending' => $pending,
                        'overdue' => $overdue,
                    ],
                    'recent' => [
                        'rate_7d' => $metrics['rate_7d'],
                        'rate_14d' => $metrics['rate'],
                        'streak_missed' => $metrics['streak_missed'],
                        'planned_days' => $metrics['planned_days'],
                        'last_full_date' => $metrics['last_full_date'],
                        'missed_hours' => $metrics['missed_hours'],
                    ],
                    'memory' => [
                        'ai_summary' => $memory['ai_summary'],
                        'manual_notes' => $memory['manual_notes'],
                    ],
                ];
            }
        }

        return [
            'date' => $date,
            'weekday' => $day['weekday_label'],
            'is_today' => (bool) $day['is_today'],
            'now_time' => $day['now_time'],
            'stats' => $day['stats'],
            'accounts' => $accounts,
            'notes' => $this->notesContext(),
        ];
    }

    private function buildWeeklyContext(string $start): array
    {
        $end = Clock::addDays($start, 6);
        $weekDays = $this->weekDays($start, $end);
        $accounts = [];
        foreach (Repo::accounts(false) as $account) {
            $accountId = (int) $account['id'];
            $memory = $this->memories->get($accountId);
            $metrics = $memory['metrics'];
            $rule = $this->rules->currentRule($accountId);
            $days = $weekDays[$accountId] ?? [];
            if ($days === []) {
                continue;
            }
            $accounts[] = [
                'account_id' => $accountId,
                'name' => (string) $account['name'],
                'platform' => (string) $account['platform_name'],
                'rule' => $rule === null ? null : TimeGen::describe($rule['config'] ?? []),
                'days' => $days,
                'recent' => [
                    'rate_7d' => $metrics['rate_7d'],
                    'rate_14d' => $metrics['rate'],
                    'streak_missed' => $metrics['streak_missed'],
                    'missed_hours' => $metrics['missed_hours'],
                ],
                'memory' => [
                    'ai_summary' => $memory['ai_summary'],
                    'manual_notes' => $memory['manual_notes'],
                ],
            ];
        }

        return [
            'start' => $start,
            'end' => $end,
            'today' => Clock::today(),
            'accounts' => $accounts,
        ];
    }

    /**
     * 某一周各账号每天的排期与完成情况。
     * 直接查库，不走 14 天指标窗口——否则未来的周会被当成「没有任何排期记录」。
     *
     * @return array<int, array<int, array{date: string, total: int, done: int, rest: bool}>>
     */
    private function weekDays(string $start, string $end): array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT dp.account_id, dp.plan_date, dp.day_type,
                    COUNT(s.id) AS total,
                    COALESCE(SUM(s.checked_at IS NOT NULL), 0) AS done
             FROM day_plans dp LEFT JOIN slots s ON s.plan_id = dp.id
             WHERE dp.plan_date BETWEEN ? AND ?
             GROUP BY dp.account_id, dp.plan_date, dp.day_type
             ORDER BY dp.plan_date'
        );
        $stmt->execute([$start, $end]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(int) $row['account_id']][] = [
                'date' => (string) $row['plan_date'],
                'total' => (int) $row['total'],
                'done' => (int) $row['done'],
                'rest' => (string) $row['day_type'] === 'rest',
            ];
        }
        return $out;
    }

    /** 便签摘要：最近 8 条，带未完成待办。 */
    private function notesContext(): array
    {
        $out = [];
        foreach (array_slice($this->notes->listAll(), 0, 8) as $note) {
            $open = [];
            foreach ((array) ($note['items'] ?? []) as $item) {
                if (is_array($item) && empty($item['done']) && trim((string) ($item['text'] ?? '')) !== '') {
                    $open[] = $this->str($item['text'], 60);
                }
            }
            $out[] = [
                'title' => $this->str($note['title'] ?? '', 60),
                'body' => $this->str($note['body'] ?? '', 160),
                'open_todos' => array_slice($open, 0, 5),
                'updated_at' => (string) ($note['updated_at'] ?? ''),
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------ 提示词

    private function dailySystemPrompt(): string
    {
        return <<<'PROMPT'
你是一个帮自媒体人打理多账号排期的运营助手。用户做的是三农（农村、农业、农民）领域的自媒体，账号主要在今日头条、微信公众号这类平台。

你的任务：根据系统给出的当日排期数据、账号近期表现和账号记忆，写出今天的运营提醒。

要求：
1. 只使用给定数据里的账号、数字和事实，不要编造。
2. 说话像人，简短、具体、能直接照着做，不要客套话、不要空话、不要说教。
3. 严格输出一个 JSON 对象，不要加任何解释文字，不要用 Markdown 代码块。

JSON 结构：
{
  "headline": "一句话说清今天的情况，40 字以内",
  "focus": "今天最该先做的一件事，60 字以内",
  "reminders": [
    {"account_id": 账号编号(没有对应账号时填 0), "account_name": "账号名", "level": "high 或 normal 或 info", "text": "提醒内容，80 字以内"}
  ],
  "advices": [
    {"account_id": 账号编号, "account_name": "账号名", "field": "count 或 start 或 end", "current": "现在的值", "suggested": 建议值, "reason": "为什么这么建议，80 字以内"}
  ],
  "topics": [
    {"title": "选题标题", "angle": "从什么角度切入", "why": "为什么今天值得做，60 字以内"}
  ]
}

补充说明：
- 输出要紧凑，宁可少写也别写超：reminders 最多 5 条，advices 最多 3 条，topics 最多 3 条；每条文字尽量短。
- reminders 按重要性排序；level=high 表示今天必须处理（例如已经过点还没勾、连续多天没做完）。
- advices 只在数据明显支持时才给，而且必须能直接落地：field=count 时 suggested 必须是 1 到 100 的整数；field=start 或 end 时 suggested 必须是 "HH:MM"，且开始时间要早于结束时间。rule_mode 为 manual（指定时间）或 status 不是 active 的账号不要给 advices。没有把握就留空数组。
- topics 结合账号记忆、便签里的线索和当前时节，给今天能直接开写的选题。
- 如果某一项没有内容，对应数组留空。
- 整个 JSON 必须完整闭合，不要写到一半停。
PROMPT;
    }

    private function dailyUserPrompt(array $context): string
    {
        $json = (string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return "下面是系统里的真实数据（JSON）：\n" . $json
            . "\n\n字段说明：today.times 是当天排的时间点，pending 是还没勾的，overdue 是已经过点还没勾的；"
            . "recent 是近 14 天的表现，rate_7d / rate_14d 是完成率（百分比字符串），streak_missed 是连续多少天没做完，"
            . "missed_hours 是最常漏发的时段；memory 是这个账号之前的记忆，ai_summary 由 AI 写，manual_notes 是用户自己写的。"
            . "\n请按系统提示里的 JSON 结构输出今天的提醒。";
    }

    private function weeklySystemPrompt(): string
    {
        return <<<'PROMPT'
你是一个帮自媒体人做复盘的运营助手。用户做的是三农领域的自媒体，账号主要在今日头条、微信公众号这类平台。

你的任务：根据系统给出的一周排期与完成数据，写一份人能直接读的周报复盘。

要求：
1. 只使用给定数据里的账号、数字和事实，不要编造。
2. 说话像人，具体、不空泛，指出问题也给办法。
3. 严格输出一个 JSON 对象，不要加解释文字，不要用 Markdown 代码块。

JSON 结构：
{
  "headline": "一句话概括这一周，40 字以内",
  "summary": "一段人话总结，200 字以内",
  "accounts": [
    {"account_id": 账号编号, "account_name": "账号名", "text": "这个账号本周的情况，100 字以内"}
  ],
  "laggards": [
    {"account_id": 账号编号, "account_name": "账号名", "issue": "具体掉队在哪，80 字以内"}
  ],
  "next_week": ["下周建议一，60 字以内", "下周建议二", "下周建议三"]
}
PROMPT;
    }

    private function weeklyUserPrompt(array $context): string
    {
        $json = (string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return "下面是这一周的系统数据（JSON）：\n" . $json
            . "\n\n字段说明：days 是这一周每天的排期条数与已勾条数；recent 是近 14 天表现；memory 是账号记忆。"
            . "\n请按系统提示里的 JSON 结构输出周报复盘。";
    }

    private function memorySystemPrompt(): string
    {
        return <<<'PROMPT'
你是一个帮自媒体人记录账号情况的助手。用户做的是三农领域的自媒体。

你的任务：根据系统给出的某个账号近 14 天的排期与完成数据、当前规则和已有记忆，写一段能长期保存的账号记忆。

要求：
1. 只使用给定数据，不要编造。
2. 写得像运营人员自己的备忘，具体、好懂，不要空话。
3. 严格输出一个 JSON 对象，不要加解释文字，不要用 Markdown 代码块。

JSON 结构：
{
  "summary": "这个账号的情况总结，150 字以内",
  "wins": ["做得好的地方，最多 5 条，每条 60 字以内"],
  "risks": ["存在的问题或风险，最多 5 条，每条 60 字以内"],
  "suggestions": ["具体建议，最多 5 条，每条 60 字以内"]
}
PROMPT;
    }

    private function memoryUserPrompt(array $context): string
    {
        $json = (string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return "下面是这个账号的数据（JSON）：\n" . $json
            . "\n\n字段说明：metrics 是近 14 天的完成情况，days 是每天的排期条数与已勾条数，"
            . "missed_hours 是最常漏发的时段，streak_missed 是连续多少天没做完；"
            . "existing_memory 是之前的记忆（ai_summary 由 AI 写，manual_notes 是用户自己写的，用户写的优先级更高）。"
            . "\n请按系统提示里的 JSON 结构输出这个账号的记忆。";
    }

    // ------------------------------------------------------------ 解析与规整

    /** 模型返回的文本里把 JSON 抠出来；抠不出来返回 null。 */
    private function parseJson(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        if (preg_match('/```(?:json)?\s*(.+?)```/is', $text, $m)) {
            $text = trim($m[1]);
        }
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
        return is_array($decoded) ? $decoded : null;
    }

    private function normalizeReminder(array $json, array $context): array
    {
        $names = [];
        $modes = [];
        $statuses = [];
        foreach ($context['accounts'] as $account) {
            $names[(int) $account['account_id']] = (string) $account['name'];
            $modes[(int) $account['account_id']] = (string) ($account['rule_mode'] ?? '');
            $statuses[(int) $account['account_id']] = (string) ($account['status'] ?? '');
        }
        $maxDaily = (int) Config::get('max_daily_count', 100);

        $reminders = [];
        foreach (array_slice((array) ($json['reminders'] ?? []), 0, 8) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $text = $this->str($item['text'] ?? '', 300);
            if ($text === '') {
                continue;
            }
            $accountId = isset($item['account_id']) ? (int) $item['account_id'] : 0;
            $level = strtolower(trim((string) ($item['level'] ?? 'normal')));
            if (!in_array($level, ['high', 'normal', 'info'], true)) {
                $level = 'normal';
            }
            $reminders[] = [
                'account_id' => isset($names[$accountId]) ? $accountId : null,
                'account_name' => isset($names[$accountId]) ? $names[$accountId] : $this->str($item['account_name'] ?? '', 64),
                'level' => $level,
                'text' => $text,
            ];
        }

        $advices = [];
        foreach (array_slice((array) ($json['advices'] ?? []), 0, 5) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $accountId = isset($item['account_id']) ? (int) $item['account_id'] : 0;
            if (!isset($names[$accountId])) {
                continue; // 只能给真实存在的账号提建议
            }
            if (($modes[$accountId] ?? '') === TimeGen::MODE_MANUAL) {
                continue; // 指定时间的账号改了也没用
            }
            if (($statuses[$accountId] ?? '') !== 'active') {
                continue; // 暂停/归档的账号给建议也应用不了
            }
            $field = strtolower(trim((string) ($item['field'] ?? '')));
            if (!in_array($field, ['count', 'start', 'end'], true)) {
                continue;
            }
            $value = $item['suggested'] ?? null;
            if ($field === 'count') {
                if (!is_numeric($value) || (int) $value < 1 || (int) $value > $maxDaily) {
                    continue;
                }
                $suggested = (int) $value;
            } else {
                if (!is_string($value) || !preg_match('/^\d{1,2}:\d{2}$/', trim($value))) {
                    continue;
                }
                $minute = Clock::timeToMinute(trim($value));
                if ($minute === null) {
                    continue;
                }
                $suggested = Clock::minuteToTime($minute);
            }
            $reason = $this->str($item['reason'] ?? '', 300);
            if ($reason === '') {
                continue;
            }
            $advices[] = [
                'account_id' => $accountId,
                'account_name' => $names[$accountId],
                'field' => $field,
                'current' => $this->str($item['current'] ?? '', 64),
                'suggested' => $suggested,
                'reason' => $reason,
            ];
        }

        $topics = [];
        foreach (array_slice((array) ($json['topics'] ?? []), 0, 5) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = $this->str($item['title'] ?? '', 80);
            if ($title === '') {
                continue;
            }
            $topics[] = [
                'title' => $title,
                'angle' => $this->str($item['angle'] ?? '', 120),
                'why' => $this->str($item['why'] ?? '', 200),
            ];
        }

        return [
            'headline' => $this->str($json['headline'] ?? '', 120),
            'focus' => $this->str($json['focus'] ?? '', 200),
            'reminders' => $reminders,
            'advices' => $advices,
            'topics' => $topics,
        ];
    }

    private function normalizeWeekly(array $json, array $context): array
    {
        $names = [];
        foreach ($context['accounts'] as $account) {
            $names[(int) $account['account_id']] = (string) $account['name'];
        }

        $accounts = [];
        foreach (array_slice((array) ($json['accounts'] ?? []), 0, 20) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $text = $this->str($item['text'] ?? '', 300);
            if ($text === '') {
                continue;
            }
            $accountId = isset($item['account_id']) ? (int) $item['account_id'] : 0;
            $accounts[] = [
                'account_id' => isset($names[$accountId]) ? $accountId : null,
                'account_name' => isset($names[$accountId]) ? $names[$accountId] : $this->str($item['account_name'] ?? '', 64),
                'text' => $text,
            ];
        }

        $laggards = [];
        foreach (array_slice((array) ($json['laggards'] ?? []), 0, 10) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $issue = $this->str($item['issue'] ?? '', 300);
            if ($issue === '') {
                continue;
            }
            $accountId = isset($item['account_id']) ? (int) $item['account_id'] : 0;
            $laggards[] = [
                'account_id' => isset($names[$accountId]) ? $accountId : null,
                'account_name' => isset($names[$accountId]) ? $names[$accountId] : $this->str($item['account_name'] ?? '', 64),
                'issue' => $issue,
            ];
        }

        return [
            'headline' => $this->str($json['headline'] ?? '', 120),
            'summary' => $this->str($json['summary'] ?? '', 600),
            'accounts' => $accounts,
            'laggards' => $laggards,
            'next_week' => $this->strList($json['next_week'] ?? [], 6, 160),
        ];
    }

    private function str($value, int $max): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    /** @return array<int, string> */
    private function strList($value, int $maxCount, int $maxLength): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach (array_slice($value, 0, $maxCount) as $item) {
            $text = $this->str($item, $maxLength);
            if ($text !== '') {
                $out[] = $text;
            }
        }
        return $out;
    }
}
