<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AiException;
use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Schema;

/**
 * 模型通道管理：增删改查、星标默认、连通测试、拉取模型列表。
 * API Key 只存库、只回传掩码，编辑时留空表示保留原 Key。
 */
final class AiChannelService
{
    public function __construct()
    {
        Schema::ensureAi();
    }

    public function listAll(): array
    {
        $rows = Db::pdo()->query(
            'SELECT * FROM ai_channels ORDER BY is_default DESC, sort_no ASC, id ASC'
        )->fetchAll();
        return array_map([$this, 'present'], $rows);
    }

    /** 内部使用：带完整 Key 的原始行。 */
    public function raw(int $id): ?array
    {
        $stmt = Db::pdo()->prepare('SELECT * FROM ai_channels WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function requireRaw(int $id): array
    {
        $row = $this->raw($id);
        if ($row === null) {
            throw ApiException::notFound('模型通道不存在');
        }
        return $row;
    }

    /** 当前可用的通道：优先星标，其次按顺序第一条启用的。 */
    public function resolveForUse(): ?array
    {
        $stmt = Db::pdo()->query(
            'SELECT * FROM ai_channels WHERE enabled = 1 ORDER BY is_default DESC, sort_no ASC, id ASC LIMIT 1'
        );
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function create(array $payload): array
    {
        $data = $this->normalize($payload, null);
        $now = Clock::utcNow();
        $pdo = Db::pdo();

        return Db::tx(function () use ($data, $now, $pdo): array {
            $sort = (int) $pdo->query('SELECT COALESCE(MAX(sort_no), 0) + 10 FROM ai_channels')->fetchColumn();
            $isDefault = $data['is_default'] ? 1 : 0;
            if ($isDefault === 1) {
                $pdo->exec('UPDATE ai_channels SET is_default = 0');
            }
            $stmt = $pdo->prepare(
                'INSERT INTO ai_channels
                    (name, type, protocol, base_url, api_key, model, max_tokens, max_output_tokens, context_window,
                     temperature, top_p, thinking, thinking_effort, enabled, is_default, sort_no, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $data['name'],
                $data['type'],
                $data['protocol'],
                $data['base_url'],
                $data['api_key'],
                $data['model'],
                $data['max_tokens'],
                $data['max_output_tokens'],
                $data['context_window'],
                $data['temperature'],
                $data['top_p'],
                $data['thinking'] ? 1 : 0,
                $data['thinking_effort'],
                $data['enabled'] ? 1 : 0,
                $isDefault,
                $sort,
                $now,
                $now,
            ]);
            $id = (int) $pdo->lastInsertId();
            $created = $this->present($this->requireRaw($id));
            AuditService::log(
                'ai_channel.create',
                'ai_channel',
                (string) $id,
                '新增模型通道「' . $data['name'] . '」（' . $data['protocol'] . ' / ' . $data['model'] . '）',
                null,
                $created
            );
            return $created;
        });
    }

    public function update(int $id, array $payload): array
    {
        $current = $this->requireRaw($id);
        $data = $this->normalize($payload, $current);
        // 变更前值用展示态（Key 已掩码），日志里不落明文
        $before = $this->present($current);

        return Db::tx(function () use ($id, $data, $current, $before): array {
            $pdo = Db::pdo();
            if ($data['is_default']) {
                $pdo->exec('UPDATE ai_channels SET is_default = 0');
            }
            $stmt = $pdo->prepare(
                'UPDATE ai_channels SET
                    name = ?, type = ?, protocol = ?, base_url = ?, api_key = ?, model = ?,
                    max_tokens = ?, max_output_tokens = ?, context_window = ?,
                    temperature = ?, top_p = ?, thinking = ?, thinking_effort = ?,
                    enabled = ?, is_default = ?, updated_at = ?
                 WHERE id = ?'
            );
            $stmt->execute([
                $data['name'],
                $data['type'],
                $data['protocol'],
                $data['base_url'],
                $data['api_key'],
                $data['model'],
                $data['max_tokens'],
                $data['max_output_tokens'],
                $data['context_window'],
                $data['temperature'],
                $data['top_p'],
                $data['thinking'] ? 1 : 0,
                $data['thinking_effort'],
                $data['enabled'] ? 1 : 0,
                $data['is_default'] ? 1 : 0,
                Clock::utcNow(),
                $id,
            ]);
            $after = $this->present($this->requireRaw($id));
            AuditService::log(
                'ai_channel.update',
                'ai_channel',
                (string) $id,
                '修改模型通道「' . $data['name'] . '」',
                $before,
                $after
            );
            return $after;
        });
    }

    public function delete(int $id): void
    {
        $before = $this->present($this->requireRaw($id));
        Db::pdo()->prepare('DELETE FROM ai_channels WHERE id = ?')->execute([$id]);
        AuditService::log(
            'ai_channel.delete',
            'ai_channel',
            (string) $id,
            '删除模型通道「' . $before['name'] . '」',
            $before,
            null
        );
    }

    /** 星标：设为默认通道（同时取消其他通道的星标）。 */
    public function setDefault(int $id): array
    {
        $this->requireRaw($id);
        return Db::tx(function () use ($id): array {
            $pdo = Db::pdo();
            $pdo->exec('UPDATE ai_channels SET is_default = 0');
            $pdo->prepare('UPDATE ai_channels SET is_default = 1, updated_at = ? WHERE id = ?')
                ->execute([Clock::utcNow(), $id]);
            $after = $this->present($this->requireRaw($id));
            AuditService::log(
                'ai_channel.default',
                'ai_channel',
                (string) $id,
                '把模型通道「' . $after['name'] . '」设为默认',
                null,
                ['is_default' => true]
            );
            return $after;
        });
    }

    /**
     * 连通性测试：可以直接测草稿（还没保存的表单），也可以测已保存的通道。
     *
     * 表单里没填模型名称时，退一步用「模型列表」接口验地址和 Key，
     * 免得为了测一下通不通还得先猜一个模型名。
     */
    public function test(array $payload): array
    {
        $channel = $this->resolveDraft($payload, false);
        if (trim((string) ($channel['model'] ?? '')) === '') {
            return $this->testByModelList($channel);
        }
        $result = AiClient::test($channel);
        $result['mode'] = 'chat';

        AiUsageService::record(
            isset($channel['id']) ? (int) $channel['id'] : null,
            (string) ($channel['name'] ?? '未命名通道'),
            'test',
            (string) ($channel['model'] ?? ''),
            $result['usage'] ?? [],
            $result['ok'],
            $result['ok'] ? null : (string) $result['message'],
            (int) ($result['duration_ms'] ?? 0)
        );

        if (!empty($payload['channel_id'])) {
            Db::pdo()->prepare(
                'UPDATE ai_channels SET last_test_at = ?, last_test_ok = ?, last_test_message = ? WHERE id = ?'
            )->execute([
                Clock::utcNow(),
                $result['ok'] ? 1 : 0,
                mb_substr((string) $result['message'], 0, 255),
                (int) $payload['channel_id'],
            ]);
        }

        return $result;
    }

    /**
     * 没填模型名称时的连通性检查：拉一次模型列表，能拉到就说明地址和 Key 是通的。
     * 不记 Token 用量，也不回写通道的「上次测试」——模型本身并没有被测过。
     */
    private function testByModelList(array $channel): array
    {
        $started = microtime(true);
        try {
            $models = AiClient::listModels($channel);
        } catch (AiException $e) {
            return [
                'ok' => false,
                'mode' => 'models',
                'models' => [],
                'message' => '没填模型名称，先试了模型列表接口也没通：' . $e->getMessage(),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ];
        }
        $duration = (int) round((microtime(true) - $started) * 1000);

        if ($models === []) {
            return [
                'ok' => false,
                'mode' => 'models',
                'models' => [],
                'message' => '地址和 Key 通了，但接口没返回模型列表。把模型名称填上再测一次。',
                'duration_ms' => $duration,
            ];
        }

        return [
            'ok' => true,
            'mode' => 'models',
            'models' => $models,
            'message' => '没填模型名称，改用模型列表接口验了地址和 Key：通了，拿到 ' . count($models) . ' 个模型',
            'duration_ms' => $duration,
        ];
    }

    /** 从接口获取可用模型列表（不需要模型名称）。 */
    public function models(array $payload): array
    {
        $channel = $this->resolveDraft($payload, false);
        try {
            $models = AiClient::listModels($channel);
        } catch (AiException $e) {
            throw ApiException::unprocessable($e->getMessage());
        }
        return ['models' => $models];
    }

    /**
     * 把「已保存的通道 + 表单里改过的字段」合成一份可用的配置。
     * 表单里的 API Key 留空时沿用库里的 Key。
     */
    private function resolveDraft(array $payload, bool $requireModel = true): array
    {
        $stored = null;
        if (!empty($payload['channel_id'])) {
            $stored = $this->requireRaw((int) $payload['channel_id']);
        }

        $draft = $payload['channel'] ?? $payload;
        if (!is_array($draft)) {
            $draft = [];
        }

        $channel = $stored ?? [];
        foreach (['name', 'type', 'protocol', 'base_url', 'model'] as $field) {
            if (array_key_exists($field, $draft) && $draft[$field] !== null && $draft[$field] !== '') {
                $channel[$field] = is_string($draft[$field]) ? trim($draft[$field]) : $draft[$field];
            }
        }
        foreach (['max_tokens', 'max_output_tokens', 'context_window', 'temperature', 'top_p', 'thinking', 'thinking_effort', 'enabled'] as $field) {
            if (array_key_exists($field, $draft) && $draft[$field] !== null && $draft[$field] !== '') {
                $channel[$field] = $draft[$field];
            }
        }
        if (isset($draft['api_key']) && is_string($draft['api_key']) && trim($draft['api_key']) !== '') {
            $channel['api_key'] = trim($draft['api_key']);
        }
        $channel['api_key'] = (string) ($channel['api_key'] ?? '');

        if (trim((string) ($channel['base_url'] ?? '')) === '') {
            throw ApiException::unprocessable('请先填写 API 地址');
        }
        $this->assertUrl((string) $channel['base_url']);
        if ($requireModel && trim((string) ($channel['model'] ?? '')) === '') {
            throw ApiException::unprocessable('请先填写模型名称');
        }

        return $channel;
    }

    private function normalize(array $payload, ?array $current): array
    {
        $name = trim((string) ($payload['name'] ?? $current['name'] ?? ''));
        if ($name === '') {
            throw ApiException::unprocessable('请填写通道名称');
        }
        if (mb_strlen($name) > 64) {
            throw ApiException::unprocessable('通道名称不能超过 64 个字符');
        }

        $type = strtolower(trim((string) ($payload['type'] ?? $current['type'] ?? 'openai')));
        if (!in_array($type, AiClient::TYPES, true)) {
            throw ApiException::unprocessable('通道类型不正确');
        }

        $protocol = strtolower(trim((string) ($payload['protocol'] ?? $current['protocol'] ?? 'openai')));
        if (!in_array($protocol, AiClient::PROTOCOLS, true)) {
            throw ApiException::unprocessable('调用协议不正确');
        }

        $baseUrl = trim((string) ($payload['base_url'] ?? $current['base_url'] ?? ''));
        if ($baseUrl === '') {
            throw ApiException::unprocessable('请填写 API 地址');
        }
        $this->assertUrl($baseUrl);

        $apiKey = array_key_exists('api_key', $payload) ? trim((string) $payload['api_key']) : null;
        if ($apiKey === null || $apiKey === '') {
            // 留空表示保留原 Key
            $apiKey = (string) ($current['api_key'] ?? '');
        }
        if (mb_strlen($apiKey) > 512) {
            throw ApiException::unprocessable('API Key 太长');
        }

        $model = trim((string) ($payload['model'] ?? $current['model'] ?? ''));
        if ($model === '') {
            throw ApiException::unprocessable('请填写模型名称');
        }
        if (mb_strlen($model) > 128) {
            throw ApiException::unprocessable('模型名称不能超过 128 个字符');
        }

        return [
            'name' => $name,
            'type' => $type,
            'protocol' => $protocol,
            'base_url' => $baseUrl,
            'api_key' => $apiKey,
            'model' => $model,
            'max_tokens' => $this->intField($payload, 'max_tokens', (int) ($current['max_tokens'] ?? 4096), 0, 200000),
            'max_output_tokens' => $this->intField($payload, 'max_output_tokens', (int) ($current['max_output_tokens'] ?? 0), 0, 200000),
            'context_window' => $this->intField($payload, 'context_window', (int) ($current['context_window'] ?? 0), 0, 4000000),
            'temperature' => $this->floatField($payload, 'temperature', (float) ($current['temperature'] ?? 0.7), 0.0, 2.0),
            'top_p' => $this->floatField($payload, 'top_p', (float) ($current['top_p'] ?? 1.0), 0.0, 1.0),
            'thinking' => $this->boolField($payload, 'thinking', !empty($current['thinking'])),
            'thinking_effort' => $this->effortField($payload, (string) ($current['thinking_effort'] ?? 'medium')),
            'enabled' => $this->boolField($payload, 'enabled', $current === null ? true : !empty($current['enabled'])),
            'is_default' => $this->boolField($payload, 'is_default', $current === null ? false : !empty($current['is_default'])),
        ];
    }

    private function assertUrl(string $url): void
    {
        if (mb_strlen($url) > 255) {
            throw ApiException::unprocessable('API 地址不能超过 255 个字符');
        }
        if (!preg_match('#^https?://[^\s]+$#i', $url)) {
            throw ApiException::unprocessable('API 地址必须以 http:// 或 https:// 开头');
        }
    }

    private function intField(array $payload, string $key, int $default, int $min, int $max): int
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === '' || $payload[$key] === null) {
            return $default;
        }
        $value = $payload[$key];
        if (!is_numeric($value) || (int) $value != $value) {
            throw ApiException::unprocessable("参数 {$key} 必须是不带小数的整数");
        }
        $value = (int) $value;
        if ($value < $min || $value > $max) {
            throw ApiException::unprocessable("参数 {$key} 必须在 {$min} 到 {$max} 之间");
        }
        return $value;
    }

    private function floatField(array $payload, string $key, float $default, float $min, float $max): float
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === '' || $payload[$key] === null) {
            return $default;
        }
        $value = $payload[$key];
        if (!is_numeric($value)) {
            throw ApiException::unprocessable("参数 {$key} 必须是数字");
        }
        $value = round((float) $value, 2);
        if ($value < $min || $value > $max) {
            throw ApiException::unprocessable("参数 {$key} 必须在 {$min} 到 {$max} 之间");
        }
        return $value;
    }

    private function boolField(array $payload, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null) {
            return $default;
        }
        $value = $payload[$key];
        if (is_bool($value)) {
            return $value;
        }
        if (in_array($value, [1, 0, '1', '0', 'true', 'false', 'on', 'off'], true)) {
            return in_array($value, [1, '1', 'true', 'on'], true);
        }
        throw ApiException::unprocessable("参数 {$key} 必须是布尔值");
    }

    private function effortField(array $payload, string $default): string
    {
        $value = strtolower(trim((string) ($payload['thinking_effort'] ?? $default)));
        if (!in_array($value, ['low', 'medium', 'high'], true)) {
            throw ApiException::unprocessable('思考强度只能是 low、medium 或 high');
        }
        return $value;
    }

    /** 回给前端的形态：Key 只给掩码。 */
    private function present(array $row): array
    {
        $key = (string) ($row['api_key'] ?? '');
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'type' => (string) $row['type'],
            'protocol' => (string) $row['protocol'],
            'base_url' => (string) $row['base_url'],
            'api_key_masked' => $this->mask($key),
            'has_key' => $key !== '',
            'model' => (string) $row['model'],
            'max_tokens' => (int) $row['max_tokens'],
            'max_output_tokens' => (int) $row['max_output_tokens'],
            'context_window' => (int) $row['context_window'],
            'temperature' => (float) $row['temperature'],
            'top_p' => (float) $row['top_p'],
            'thinking' => (bool) $row['thinking'],
            'thinking_effort' => (string) $row['thinking_effort'],
            'enabled' => (bool) $row['enabled'],
            'is_default' => (bool) $row['is_default'],
            'sort_no' => (int) $row['sort_no'],
            'last_test_at' => $row['last_test_at'] === null ? null : AiUsageService::toBeijing((string) $row['last_test_at']),
            'last_test_ok' => $row['last_test_ok'] === null ? null : (bool) $row['last_test_ok'],
            'last_test_message' => $row['last_test_message'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    private function mask(string $key): string
    {
        if ($key === '') {
            return '';
        }
        $length = mb_strlen($key);
        if ($length <= 8) {
            return str_repeat('*', max(4, $length));
        }
        return mb_substr($key, 0, 3) . '****' . mb_substr($key, -4);
    }
}
