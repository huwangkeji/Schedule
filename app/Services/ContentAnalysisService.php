<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AiException;
use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Schema;
use App\Support\IdList;

/**
 * 内容库 AI 分析：点「分析」只是把内容排进队，真正调模型在后台一次一条。
 *
 * - 队列就存在 content_library 的 analysis_status 里：queued 排队 / running 分析中 / done 完成 / failed 失败；
 * - 分析结果（质量分、火爆度、改进意见）写在同一行的 analysis_json：内容删了，分析数据跟着一起删；
 * - 前端轮询 / 计划任务都能驱动队列，先抢到的那条才会被分析，不会重复跑；
 * - 分析中超过 10 分钟没结束（比如进程被杀掉）自动回到队列。
 */
final class ContentAnalysisService
{
    /** 一次最多处理几条：前端轮询每次 1 条，计划任务一次 5 条。 */
    public const MAX_BATCH = 5;
    /** 分析中超过这么多分钟还没结束，就当它卡死了，重新排队。 */
    private const STALE_MINUTES = 10;

    /** 排队：已经在排队或分析中就原样返回，不重复排。重新分析会清掉上一次的结果。 */
    public function request(int $id): array
    {
        Schema::ensureContent();
        $this->requireColumns();

        $row = $this->row($id);
        if ($row === null) {
            throw ApiException::notFound('内容库条目不存在');
        }
        if (in_array((string) $row['analysis_status'], ['queued', 'running'], true)) {
            return $this->present($row, false);
        }

        Db::pdo()->prepare(
            'UPDATE content_library
             SET analysis_status = ?, analysis_requested_at = ?, analysis_started_at = NULL, analysis_finished_at = NULL,
                 analysis_error = NULL, analysis_model = NULL, analysis_score = NULL, analysis_heat = NULL, analysis_json = NULL
             WHERE id = ?'
        )->execute(['queued', Clock::utcNow(), $id]);

        return $this->present($this->row($id) ?? $row, false);
    }

    /**
     * 批量排队（内容库多选后点「批量分析」）：已经在排队或分析中的跳过，不重复排；
     * 已经分析过的会清掉上一次的结果重新分析。
     *
     * @param array<int|string> $ids
     * @return array{queued:int, skipped:int, missing:int, queue:array<string, mixed>}
     */
    public function requestMany(array $ids): array
    {
        Schema::ensureContent();
        $this->requireColumns();

        $ids = IdList::clean($ids);
        $queued = 0;
        $skipped = 0;
        $missing = 0;

        $pdo = Db::pdo();
        $select = $pdo->prepare('SELECT id, analysis_status FROM content_library WHERE id = ?');
        $update = $pdo->prepare(
            'UPDATE content_library
             SET analysis_status = ?, analysis_requested_at = ?, analysis_started_at = NULL, analysis_finished_at = NULL,
                 analysis_error = NULL, analysis_model = NULL, analysis_score = NULL, analysis_heat = NULL, analysis_json = NULL
             WHERE id = ? AND analysis_status NOT IN (\'queued\', \'running\')'
        );

        foreach ($ids as $id) {
            $select->execute([$id]);
            $row = $select->fetch();
            if ($row === false) {
                $missing++; // 排队之前被删掉了
                continue;
            }
            if (in_array((string) $row['analysis_status'], ['queued', 'running'], true)) {
                $skipped++;
                continue;
            }
            // 同一秒里点的一批：requested_at 一样，队列按 id 先后处理
            $update->execute(['queued', Clock::utcNow(), $id]);
            if ($update->rowCount() === 1) {
                $queued++;
            } else {
                $skipped++; // 刚好被别的请求抢先排进去了
            }
        }

        return [
            'queued' => $queued,
            'skipped' => $skipped,
            'missing' => $missing,
            'queue' => $this->queueState(),
        ];
    }

    /** 队列概况：排队几条、分析中几条。前端据此决定要不要继续轮询。 */
    public function queueState(): array
    {
        Schema::ensureContent();
        if (!Schema::ensureContentColumns()) {
            return ['ready' => false, 'queued' => 0, 'running' => 0];
        }
        $this->recoverStale();

        $stmt = Db::pdo()->query(
            "SELECT analysis_status, COUNT(*) AS n FROM content_library
             WHERE analysis_status IN ('queued', 'running') GROUP BY analysis_status"
        );
        $out = ['ready' => true, 'queued' => 0, 'running' => 0];
        foreach ($stmt->fetchAll() as $row) {
            $status = (string) $row['analysis_status'];
            if (isset($out[$status])) {
                $out[$status] = (int) $row['n'];
            }
        }
        return $out;
    }

    /**
     * 从队列里取任务去分析，一次最多 MAX_BATCH 条。
     * 没有可处理的就返回 null。
     *
     * @return array{processed: array<int, array<string, mixed>>, queue: array<string, mixed>}|null
     */
    public function pump(int $limit = 1): ?array
    {
        Schema::ensureContent();
        $this->requireColumns();
        $this->recoverStale();

        $limit = max(1, min($limit, self::MAX_BATCH));
        $processed = [];
        for ($i = 0; $i < $limit; $i++) {
            $id = $this->claimNext();
            if ($id === null) {
                break;
            }
            $processed[] = $this->analyze($id);
        }
        if ($processed === []) {
            return null;
        }
        return ['processed' => $processed, 'queue' => $this->queueState()];
    }

    /** 查看分析：带完整结果（质量分、火爆度、改进意见）。 */
    public function result(int $id): array
    {
        Schema::ensureContent();
        $this->requireColumns();
        $row = $this->row($id);
        if ($row === null) {
            throw ApiException::notFound('内容库条目不存在');
        }
        return $this->present($row, true);
    }

    // ------------------------------------------------------------ 内部

    /** 抢一条排队中的内容：只有状态还是 queued 才改成 running，两个执行者同时跑也不会重复分析。 */
    private function claimNext(): ?int
    {
        $pdo = Db::pdo();
        $id = $pdo->query(
            "SELECT id FROM content_library WHERE analysis_status = 'queued'
             ORDER BY analysis_requested_at ASC, id ASC LIMIT 1"
        )->fetchColumn();
        if ($id === false) {
            return null;
        }
        $claim = $pdo->prepare(
            "UPDATE content_library SET analysis_status = 'running', analysis_started_at = ?, analysis_error = NULL
             WHERE id = ? AND analysis_status = 'queued'"
        );
        $claim->execute([Clock::utcNow(), (int) $id]);
        if ($claim->rowCount() !== 1) {
            return null;
        }
        return (int) $id;
    }

    /** 卡死的任务重新排队。 */
    private function recoverStale(): void
    {
        Db::pdo()->prepare(
            "UPDATE content_library SET analysis_status = 'queued'
             WHERE analysis_status = 'running' AND analysis_started_at IS NOT NULL AND analysis_started_at < ?"
        )->execute([Clock::utcAgo(self::STALE_MINUTES)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function analyze(int $id): array
    {
        $row = $this->row($id);
        if ($row === null) {
            return ['id' => $id, 'ok' => false, 'error' => '内容已删除']; // 排队期间被删掉了
        }

        $channels = new AiChannelService();
        $channel = $channels->resolveForUse();
        if ($channel === null) {
            $error = '还没有可用的 AI 通道：先到系统设置的「AI 模型通道」里配一个并启用';
            $this->fail($id, $error);
            return ['id' => $id, 'ok' => false, 'error' => $error];
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(400); // 稳妥版调用最多试 3 次
        }

        try {
            $res = AiClient::chatRobust($channel, self::systemPrompt(), $this->userPrompt($row), [
                'timeout' => 120,
                'allow_reasoning' => true,
            ]);
        } catch (AiException $e) {
            AiUsageService::record(
                (int) $channel['id'],
                (string) $channel['name'],
                'content_analysis',
                (string) $channel['model'],
                [],
                false,
                $e->getMessage(),
                0
            );
            $this->fail($id, $e->getMessage());
            return ['id' => $id, 'ok' => false, 'error' => $e->getMessage()];
        }

        AiUsageService::record(
            (int) $channel['id'],
            (string) $channel['name'],
            'content_analysis',
            (string) $res['model'],
            $res['usage'],
            true,
            null,
            (int) $res['duration_ms']
        );

        $data = $this->parseResult((string) $res['text']);
        if ($data === null) {
            $error = !empty($res['partial'])
                ? '模型的回答被 Max Tokens 截断了，分析结果不完整。请到「AI 模型通道」把 Max Tokens 调大后再点一次「分析」'
                : '模型返回的分析结果不完整，可以再点一次「分析」重试';
            $this->fail($id, $error);
            return ['id' => $id, 'ok' => false, 'error' => $error];
        }

        $this->save($id, $data, (string) $res['model']);
        return ['id' => $id, 'ok' => true, 'score' => $data['score'], 'heat' => $data['heat']];
    }

    private function fail(int $id, string $error): void
    {
        Db::pdo()->prepare(
            "UPDATE content_library SET analysis_status = 'failed', analysis_finished_at = ?, analysis_error = ?
             WHERE id = ?"
        )->execute([Clock::utcNow(), mb_substr($error, 0, 250), $id]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function save(int $id, array $data, string $model): void
    {
        Db::pdo()->prepare(
            "UPDATE content_library
             SET analysis_status = 'done', analysis_finished_at = ?, analysis_error = NULL, analysis_model = ?,
                 analysis_score = ?, analysis_heat = ?, analysis_json = ?
             WHERE id = ?"
        )->execute([
            Clock::utcNow(),
            mb_substr($model, 0, 120),
            $data['score'],
            $data['heat'],
            (string) json_encode($data, JSON_UNESCAPED_UNICODE),
            $id,
        ]);
    }

    private static function systemPrompt(): string
    {
        return '你是资深自媒体内容运营顾问，擅长判断一条内容会不会火、问题出在哪、具体怎么改。'
            . '只输出 JSON，不要任何解释文字，不要代码块标记。';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function userPrompt(array $row): string
    {
        $account = trim((string) ($row['account_name'] ?? ''));
        $platform = trim((string) ($row['platform_name'] ?? ''));
        $title = trim((string) $row['title']);
        $body = trim((string) ($row['body'] ?? ''));
        $tags = trim((string) ($row['tags'] ?? ''));

        $lines = ['请分析下面这条待发布的内容，判断它的质量、火爆潜力和具体怎么改。', ''];
        $lines[] = '【账号】' . ($account === '' ? '通用（不限账号）' : $account) . ($platform === '' ? '' : '（' . $platform . '）');
        $lines[] = '【标题】' . ($title === '' ? '（没有标题）' : $title);
        $lines[] = '【正文】' . ($body === '' ? '（没有正文）' : $body);
        if ($tags !== '') {
            $lines[] = '【标签】' . $tags;
        }
        $lines[] = '';
        $lines[] = '严格按这个 JSON 输出（score、heat 是 0 到 100 的整数；数组各给 2 到 4 条，每条不超过 30 个字）：';
        $lines[] = '{"score":内容质量分,"heat":火爆潜力分,"heat_level":"偏低/一般/较高/很高",'
            . '"verdict":"一句话结论，不超过 40 个字",'
            . '"strengths":["写得好的地方"],"issues":["存在的问题"],"suggestions":["具体怎么改"],'
            . '"title_ideas":["换个标题的思路"],"audience":"适合谁看","platform_tip":"发布建议"}';
        $lines[] = '要求：只依据内容本身判断，不要编造数据；改进意见要具体到能照着改。';

        return implode("\n", $lines);
    }

    /**
     * 把模型回的话拆成固定结构；拆不出来就返回 null。
     *
     * @return array<string, mixed>|null
     */
    private function parseResult(string $text): ?array
    {
        $raw = trim($text);
        if ($raw === '') {
            return null;
        }
        $raw = preg_replace('/^```[a-zA-Z]*\s*|\s*```$/u', '', $raw) ?? $raw;

        $json = json_decode($raw, true);
        if (!is_array($json)) {
            $start = strcspn($raw, '{[');
            $end = max((int) strrpos($raw, '}'), (int) strrpos($raw, ']'));
            if ($start >= strlen($raw) || $end <= $start) {
                return null;
            }
            $json = json_decode(substr($raw, $start, $end - $start + 1), true);
        }
        if (!is_array($json)) {
            return null;
        }

        $score = $this->clampScore($json['score'] ?? ($json['quality_score'] ?? null));
        $heat = $this->clampScore($json['heat'] ?? ($json['heat_score'] ?? ($json['hot'] ?? null)));
        if ($score === null && $heat === null) {
            return null; // 至少要给出两个分数，否则这段回答不能当分析结果
        }
        $score = $score ?? 0;
        $heat = $heat ?? 0;

        $level = $this->text($json['heat_level'] ?? null, 16);
        if ($level === '') {
            $level = $heat >= 85 ? '很高' : ($heat >= 70 ? '较高' : ($heat >= 45 ? '一般' : '偏低'));
        }

        return [
            'score' => $score,
            'heat' => $heat,
            'heat_level' => $level,
            'verdict' => $this->text($json['verdict'] ?? ($json['summary'] ?? null), 120),
            'strengths' => $this->list($json['strengths'] ?? null),
            'issues' => $this->list($json['issues'] ?? ($json['problems'] ?? null)),
            'suggestions' => $this->list($json['suggestions'] ?? ($json['advice'] ?? null)),
            'title_ideas' => $this->list($json['title_ideas'] ?? ($json['titles'] ?? null)),
            'audience' => $this->text($json['audience'] ?? null, 80),
            'platform_tip' => $this->text($json['platform_tip'] ?? ($json['tip'] ?? null), 160),
        ];
    }

    private function clampScore($value): ?int
    {
        if (is_bool($value) || $value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            return null;
        }
        $n = (int) round((float) $value);
        return max(0, min(100, $n));
    }

    private function text($value, int $max): string
    {
        if (is_array($value)) {
            $value = implode('；', array_map('strval', array_filter($value, 'is_scalar')));
        }
        if (!is_scalar($value)) {
            return '';
        }
        $out = trim((string) $value);
        return mb_strlen($out) > $max ? mb_substr($out, 0, $max) : $out;
    }

    /**
     * @return array<int, string>
     */
    private function list($value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\r\n]+/u', $value) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $text = $this->text($item, 120);
            if ($text === '') {
                continue;
            }
            $out[] = $text;
            if (count($out) >= 6) {
                break;
            }
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(int $id): ?array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT cl.id, cl.account_id, cl.title, cl.body, cl.tags,
                    cl.analysis_status, cl.analysis_requested_at, cl.analysis_started_at, cl.analysis_finished_at,
                    cl.analysis_error, cl.analysis_model, cl.analysis_score, cl.analysis_heat, cl.analysis_json,
                    a.name AS account_name, p.name AS platform_name
             FROM content_library cl
             LEFT JOIN accounts a ON a.id = cl.account_id
             LEFT JOIN platforms p ON p.id = a.platform_id
             WHERE cl.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row, bool $withResult): array
    {
        $out = [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'analysis_status' => (string) ($row['analysis_status'] ?? 'none'),
            'analysis_score' => $row['analysis_score'] === null ? null : (int) $row['analysis_score'],
            'analysis_heat' => $row['analysis_heat'] === null ? null : (int) $row['analysis_heat'],
            'analysis_error' => ($row['analysis_error'] ?? null) !== null && $row['analysis_error'] !== ''
                ? (string) $row['analysis_error'] : null,
            'analysis_model' => ($row['analysis_model'] ?? null) !== null && $row['analysis_model'] !== ''
                ? (string) $row['analysis_model'] : null,
            'analysis_requested_at' => ($row['analysis_requested_at'] ?? null) !== null
                ? Clock::toBeijing($row['analysis_requested_at']) : null,
            'analysis_finished_at' => ($row['analysis_finished_at'] ?? null) !== null
                ? Clock::toBeijing($row['analysis_finished_at']) : null,
            'analysis' => null,
        ];
        if ($withResult && ($row['analysis_json'] ?? null) !== null && $row['analysis_json'] !== '') {
            $decoded = json_decode((string) $row['analysis_json'], true);
            if (is_array($decoded)) {
                $out['analysis'] = $decoded;
            }
        }
        return $out;
    }

    private function requireColumns(): void
    {
        if (!Schema::ensureContentColumns()) {
            throw ApiException::unprocessable(
                '内容库还缺「AI 分析」字段：请在 phpMyAdmin 里执行 database/migrations/014_content_analysis.sql'
            );
        }
    }
}
