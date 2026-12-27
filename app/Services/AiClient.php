<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AiException;
use App\Core\Http;

/**
 * 大模型通道调用：把四种协议统一成「系统提示 + 用户提示 → 文本 + 用量」。
 *
 * 协议与路径：
 *   openai           → {base}/v1/chat/completions（base 已带 /v1 时不再重复加）
 *   chat_completions → {base}/chat/completions（不自动补 /v1）
 *   anthropic        → {base}/v1/messages
 *   responses        → {base}/responses
 */
final class AiClient
{
    public const PROTOCOLS = ['openai', 'anthropic', 'chat_completions', 'responses'];
    public const TYPES = ['openai', 'anthropic', 'custom'];

    private const PROTOCOL_SPEC = [
        'openai' => ['path' => '/chat/completions', 'v1' => true, 'auth' => 'bearer'],
        'chat_completions' => ['path' => '/chat/completions', 'v1' => false, 'auth' => 'bearer'],
        'anthropic' => ['path' => '/messages', 'v1' => true, 'auth' => 'anthropic'],
        'responses' => ['path' => '/responses', 'v1' => true, 'auth' => 'bearer'],
    ];

    private const THINKING_BUDGET = ['low' => 1024, 'medium' => 4096, 'high' => 8192];

    public static function normalizeProtocol(string $protocol): string
    {
        $protocol = strtolower(trim($protocol));
        return isset(self::PROTOCOL_SPEC[$protocol]) ? $protocol : 'openai';
    }

    /** 拼出完整地址：需要 /v1 的协议在 base 没带时自动补上。 */
    public static function endpoint(array $channel, string $path, bool $needV1): string
    {
        $base = rtrim(trim((string) ($channel['base_url'] ?? '')), '/');
        if ($base === '') {
            throw new AiException('通道没有填写 API 地址');
        }
        // 允许直接把完整接口地址粘进来：https://xxx/v1/chat/completions
        $base = preg_replace('#/(chat/completions|messages|responses)$#i', '', $base) ?? $base;
        if ($needV1 && !preg_match('#/v\d+$#i', $base)) {
            $base .= '/v1';
        }
        return $base . $path;
    }

    /**
     * 发起一次对话。
     *
     * @param array $channel 通道配置（含 api_key）
     * @param array $options max_tokens / temperature / top_p / timeout / thinking（覆盖通道的深度思考开关）
     * @return array{text:string, usage:array{prompt:int, completion:int, total:int}, duration_ms:int, model:string, finish_reason:string, truncated:bool, reasoning:string}
     */
    public static function chat(array $channel, string $system, string $user, array $options = []): array
    {
        $result = self::attempt($channel, $system, $user, $options);
        if ($result['text'] === '') {
            throw new AiException((string) ($result['error'] ?? '模型没有返回内容'), (int) $result['status']);
        }
        return $result;
    }

    /**
     * 稳妥版对话：模型只回了思考内容、或者回答被 Max Tokens 截断时，自动换姿势再试。
     *
     * 试的顺序：
     *   1) 按通道原样发（Max Tokens 用通道配置，不再用调用方给的小额度去压模型）
     *   2) 关掉深度思考、额度不低于 32000 再发（有些模型一思考就把额度吃光）
     *   3) 开着深度思考、额度固定 32000 再发（通道额度被网关嫌大、或通道额度填小了都能救）
     * 接口报 400（请求体被拒）也换下一种姿势再试；连不上、Key 不对、限流这类硬错误不重试，直接抛。
     * 三次都不行才报错，并且把「已经试过什么、接下来该改哪里」写进报错里。
     *
     * @param array $options 同 chat()，另有 allow_reasoning：正文为空时允许拿思考内容当答案
     * @return array<string, mixed> 同 chat()，另有 attempts / partial / source
     */
    public static function chatRobust(array $channel, string $system, string $user, array $options = []): array
    {
        $allowReasoning = !empty($options['allow_reasoning']);
        // 调用方给的小额度最容易把思考模型的回答截断：这里一律用通道配置
        unset($options['max_tokens']);
        $options['timeout'] = max((int) ($options['timeout'] ?? 90), 90);

        $channelMax = (int) ($channel['max_tokens'] ?? 0);
        $plans = [
            [],
            ['thinking' => false, 'max_tokens' => max(32000, $channelMax)],
            ['thinking' => true, 'max_tokens' => 32000],
        ];

        $last = null;
        $attempts = 0;
        foreach ($plans as $extra) {
            $attempts++;
            $opts = $options;
            foreach ($extra as $key => $value) {
                $opts[$key] = $value;
            }
            $result = self::attempt($channel, $system, $user, $opts);
            $result['attempts'] = $attempts;

            if ($result['fatal']) {
                // 400 是「请求体不对」：换一种姿势可能就过了；其它硬错误不浪费时间
                if ((int) $result['status'] === 400) {
                    $last = $result;
                    continue;
                }
                throw new AiException((string) ($result['error'] ?? '模型调用失败'), (int) $result['status']);
            }
            if ($result['text'] !== '' && !$result['truncated']) {
                return $result;
            }
            $last = $result;
        }

        if ($last === null) {
            throw new AiException('模型调用失败', 0);
        }
        if (!empty($last['fatal'])) {
            throw new AiException(
                '模型接口三次都没接住请求（按通道原样、关掉深度思考、换个 Max Tokens 都试过）。最后一次的原因：'
                . (string) ($last['error'] ?? '未知错误'),
                (int) $last['status']
            );
        }
        // 被截断但有内容：总比什么都没有强，交给调用方判断能不能用
        if ($last['text'] !== '') {
            $last['partial'] = true;
            return $last;
        }
        // 只回了思考内容：思考里有时候带着完整答案
        if ($allowReasoning && trim((string) $last['reasoning']) !== '') {
            $last['text'] = (string) $last['reasoning'];
            $last['source'] = 'reasoning';
            return $last;
        }

        $message = '模型没有返回可用内容（已自动试了 3 次：按通道原样、关掉深度思考、换个 Max Tokens 再试）。'
            . '请到「系统设置 → AI 模型通道」把 Max Tokens 调大（建议 8000 以上），或关掉深度思考后再试。';
        if (trim((string) ($last['error'] ?? '')) !== '') {
            $message .= '最后一次的原因：' . $last['error'];
        }
        throw new AiException($message, (int) $last['status']);
    }

    /**
     * 发一次请求并把结果拆开：正文、思考内容、用量、是否截断。
     * 正文为空不算失败：原因放进 error，由调用方决定要不要重试。
     *
     * @return array<string, mixed>
     */
    private static function attempt(array $channel, string $system, string $user, array $options): array
    {
        $protocol = self::normalizeProtocol((string) ($channel['protocol'] ?? 'openai'));
        $spec = self::PROTOCOL_SPEC[$protocol];
        $url = self::endpoint($channel, $spec['path'], $spec['v1']);
        $body = self::buildBody($channel, $protocol, $system, $user, $options);
        $raw = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $res = Http::request('POST', $url, self::headers($channel, $spec['auth']), $raw, (int) ($options['timeout'] ?? 90));
        $base = [
            'text' => '',
            'usage' => ['prompt' => 0, 'completion' => 0, 'total' => 0],
            'duration_ms' => (int) ($res['duration_ms'] ?? 0),
            'model' => (string) ($channel['model'] ?? ''),
            'finish_reason' => '',
            'truncated' => false,
            'reasoning' => '',
            'status' => (int) ($res['status'] ?? 0),
            'error' => null,
            'fatal' => false,
        ];

        if ($res['error'] !== null || $res['status'] === 0) {
            $base['error'] = '连不上模型接口：' . ($res['error'] ?? '没有响应');
            $base['fatal'] = true;
            return $base;
        }

        $json = json_decode((string) $res['body'], true);
        if ($res['status'] >= 400) {
            $base['error'] = self::errorMessage((int) $res['status'], is_array($json) ? $json : null, (string) $res['body']);
            $base['fatal'] = true;
            return $base;
        }
        if (!is_array($json)) {
            $base['error'] = '模型返回的不是 JSON：' . mb_substr((string) $res['body'], 0, 200);
            $base['fatal'] = true;
            return $base;
        }

        $base['text'] = self::parseText($protocol, $json);
        $base['usage'] = self::parseUsage($json);
        $base['model'] = (string) ($json['model'] ?? $channel['model'] ?? '');
        $base['finish_reason'] = self::finishReason($protocol, $json);
        $base['truncated'] = self::isTruncated($protocol, $json);
        $base['reasoning'] = self::reasoningText($protocol, $json);
        if ($base['text'] === '') {
            $base['error'] = self::emptyMessage($protocol, $json, (string) $res['body']);
        }
        return $base;
    }

    /** 从接口拉可用模型列表。 */
    public static function listModels(array $channel): array
    {
        $protocol = self::normalizeProtocol((string) ($channel['protocol'] ?? 'openai'));
        $spec = self::PROTOCOL_SPEC[$protocol];
        $url = self::endpoint($channel, '/models', $spec['v1']);

        $res = Http::request('GET', $url, self::headers($channel, $spec['auth']), null, 30);
        if ($res['error'] !== null || $res['status'] === 0) {
            throw new AiException('连不上模型接口：' . ($res['error'] ?? '没有响应'), 0);
        }
        $json = json_decode($res['body'], true);
        if ($res['status'] >= 400) {
            throw new AiException(self::errorMessage($res['status'], is_array($json) ? $json : null, $res['body']), $res['status']);
        }
        if (!is_array($json)) {
            throw new AiException('模型列表返回的不是 JSON：' . mb_substr($res['body'], 0, 200), $res['status']);
        }

        $data = $json['data'] ?? $json['models'] ?? [];
        $ids = [];
        if (is_array($data)) {
            foreach ($data as $item) {
                if (is_string($item) && $item !== '') {
                    $ids[] = $item;
                } elseif (is_array($item) && isset($item['id']) && is_string($item['id'])) {
                    $ids[] = $item['id'];
                }
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }

    /** 连通性测试：发一句极短的话，看能不能正常回来。 */
    public static function test(array $channel): array
    {
        // 开了深度思考的模型会先烧掉一批思考 Token，预算给太小就只剩空回答
        $maxTokens = !empty($channel['thinking']) ? 2048 : 256;
        try {
            $res = self::chat($channel, '你是一个连通性测试助手。', '请只回复两个字：正常', [
                'max_tokens' => $maxTokens,
                'temperature' => 0,
                'timeout' => 60,
            ]);
            return [
                'ok' => true,
                'message' => '连通正常',
                'sample' => mb_substr($res['text'], 0, 80),
                'duration_ms' => $res['duration_ms'],
                'model' => $res['model'],
                'usage' => $res['usage'],
            ];
        } catch (AiException $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'sample' => null,
                'duration_ms' => 0,
                'model' => (string) ($channel['model'] ?? ''),
                'usage' => ['prompt' => 0, 'completion' => 0, 'total' => 0],
            ];
        }
    }

    /** @return array<string, string> */
    private static function headers(array $channel, string $auth): array
    {
        $key = trim((string) ($channel['api_key'] ?? ''));
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
        if ($auth === 'anthropic') {
            $headers['x-api-key'] = $key;
            $headers['anthropic-version'] = '2023-06-01';
        } elseif ($key !== '') {
            $headers['Authorization'] = 'Bearer ' . $key;
        }
        return $headers;
    }

    private static function buildBody(
        array $channel,
        string $protocol,
        string $system,
        string $user,
        array $options
    ): array {
        $model = (string) ($channel['model'] ?? '');
        $maxTokens = (int) ($options['max_tokens'] ?? $channel['max_tokens'] ?? 0);
        $temperature = array_key_exists('temperature', $options)
            ? $options['temperature']
            : (float) ($channel['temperature'] ?? 0.7);
        $topP = array_key_exists('top_p', $options)
            ? $options['top_p']
            : (float) ($channel['top_p'] ?? 1.0);
        // $options['thinking'] 可以临时覆盖通道的深度思考开关（自动重试时会用到）
        $thinking = array_key_exists('thinking', $options) && $options['thinking'] !== null
            ? (bool) $options['thinking']
            : !empty($channel['thinking']);
        $effort = (string) ($options['thinking_effort'] ?? ($channel['thinking_effort'] ?? 'medium'));
        if (!isset(self::THINKING_BUDGET[$effort])) {
            $effort = 'medium';
        }
        // 开着深度思考时，Max Tokens 至少要够「思考 + 作答」，否则模型只回思考内容就被截断
        if ($maxTokens > 0 && $thinking) {
            $maxTokens = max($maxTokens, self::THINKING_BUDGET[$effort] + 1024);
        }

        if ($protocol === 'anthropic') {
            $body = [
                'model' => $model,
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $user]],
                'max_tokens' => max(1024, $maxTokens),
            ];
            if ($thinking) {
                // Anthropic 开启思考时不能带 temperature/top_p，且 max_tokens 必须大于预算
                $budget = self::THINKING_BUDGET[$effort];
                $body['thinking'] = ['type' => 'enabled', 'budget_tokens' => $budget];
                if ($body['max_tokens'] <= $budget) {
                    $body['max_tokens'] = $budget + 1024;
                }
            } else {
                if ($temperature !== null) {
                    $body['temperature'] = (float) $temperature;
                }
                if ($topP !== null) {
                    $body['top_p'] = (float) $topP;
                }
            }
            return $body;
        }

        if ($protocol === 'responses') {
            $body = [
                'model' => $model,
                'input' => [
                    ['role' => 'system', 'content' => [['type' => 'input_text', 'text' => $system]]],
                    ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $user]]],
                ],
            ];
            $maxOut = (int) ($channel['max_output_tokens'] ?? 0);
            if ($maxOut <= 0) {
                $maxOut = $maxTokens;
            }
            if ($maxOut > 0 && $thinking) {
                $maxOut = max($maxOut, self::THINKING_BUDGET[$effort] + 1024);
            }
            if ($maxOut > 0) {
                $body['max_output_tokens'] = $maxOut;
            }
            if ($temperature !== null) {
                $body['temperature'] = (float) $temperature;
            }
            if ($topP !== null) {
                $body['top_p'] = (float) $topP;
            }
            if ($thinking) {
                $body['reasoning'] = ['effort' => $effort];
            }
            return $body;
        }

        // openai / chat_completions
        $body = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
        ];
        if ($maxTokens > 0) {
            $body['max_tokens'] = $maxTokens;
        }
        if ($temperature !== null) {
            $body['temperature'] = (float) $temperature;
        }
        if ($topP !== null) {
            $body['top_p'] = (float) $topP;
        }
        if ($thinking) {
            $body['reasoning_effort'] = $effort;
        }
        return $body;
    }

    private static function parseText(string $protocol, array $json): string
    {
        if ($protocol === 'anthropic') {
            $out = '';
            foreach ((array) ($json['content'] ?? []) as $block) {
                if (is_array($block) && (string) ($block['type'] ?? '') === 'text') {
                    $out .= (string) ($block['text'] ?? '');
                }
            }
            return trim($out);
        }

        if ($protocol === 'responses') {
            if (isset($json['output_text']) && is_string($json['output_text'])) {
                return trim($json['output_text']);
            }
            $out = '';
            foreach ((array) ($json['output'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                foreach ((array) ($item['content'] ?? []) as $part) {
                    if (!is_array($part)) {
                        continue;
                    }
                    $type = (string) ($part['type'] ?? '');
                    if ($type === 'output_text' || $type === 'text') {
                        $out .= (string) ($part['text'] ?? '');
                    }
                }
            }
            return trim($out);
        }

        $choice = self::firstChoice($json);
        if (!is_array($choice)) {
            return '';
        }
        $content = $choice['message']['content'] ?? null;
        if (is_string($content)) {
            return trim($content);
        }
        if (is_array($content)) {
            $out = '';
            foreach ($content as $part) {
                if (is_string($part)) {
                    $out .= $part;
                } elseif (is_array($part) && isset($part['text'])) {
                    $out .= (string) $part['text'];
                }
            }
            if (trim($out) !== '') {
                return trim($out);
            }
        }
        if (isset($choice['text']) && is_string($choice['text'])) {
            return trim($choice['text']);
        }
        if (isset($choice['delta']['content']) && is_string($choice['delta']['content'])) {
            return trim($choice['delta']['content']);
        }
        return '';
    }

    /** 取第一条回答：个别服务商会把整个 OpenAI 结构包在 data 里。 */
    private static function firstChoice(array $json): ?array
    {
        foreach ([$json['choices'] ?? null, $json['data']['choices'] ?? null] as $choices) {
            if (is_array($choices) && isset($choices[0]) && is_array($choices[0])) {
                return $choices[0];
            }
        }
        return null;
    }

    /**
     * 模型回的思考内容：有的服务叫 reasoning_content，有的叫 reasoning / thinking。
     * 深度思考模型被截断时正文是空的，只有这里有东西。
     */
    public static function reasoningText(string $protocol, array $json): string
    {
        if ($protocol === 'anthropic') {
            $out = '';
            foreach ((array) ($json['content'] ?? []) as $block) {
                if (is_array($block) && (string) ($block['type'] ?? '') === 'thinking') {
                    $out .= (string) ($block['thinking'] ?? $block['text'] ?? '');
                }
            }
            return trim($out);
        }

        if ($protocol === 'responses') {
            $out = '';
            foreach ((array) ($json['output'] ?? []) as $item) {
                if (!is_array($item) || (string) ($item['type'] ?? '') !== 'reasoning') {
                    continue;
                }
                foreach (['content', 'summary'] as $listKey) {
                    foreach ((array) ($item[$listKey] ?? []) as $part) {
                        if (is_string($part)) {
                            $out .= $part;
                        } elseif (is_array($part)) {
                            $out .= (string) ($part['text'] ?? '');
                        }
                    }
                }
            }
            return trim($out);
        }

        $choice = self::firstChoice($json);
        if (!is_array($choice)) {
            return '';
        }
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        foreach (['reasoning_content', 'reasoning', 'thinking'] as $key) {
            $value = $message[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            if (is_array($value)) {
                $out = '';
                foreach ($value as $part) {
                    if (is_string($part)) {
                        $out .= $part;
                    } elseif (is_array($part)) {
                        $out .= (string) ($part['text'] ?? '');
                    }
                }
                if (trim($out) !== '') {
                    return trim($out);
                }
            }
        }
        return '';
    }

    /** 内容为空时把原因说清楚：截断、安全策略、只有思考内容，还是结构对不上。 */
    private static function emptyMessage(string $protocol, array $json, string $raw): string
    {
        $reason = self::finishReason($protocol, $json);

        $message = '模型没有返回内容';
        $lower = strtolower($reason);
        if (in_array($lower, ['length', 'max_tokens', 'max_output_tokens'], true)) {
            $message .= '：回答被 Max Tokens 截断了（' . $reason . '）。把通道的 Max Tokens 调大，或先关掉「深度思考」再试';
        } elseif (in_array($lower, ['content_filter', 'safety', 'sensitive'], true)) {
            $message .= '：被内容安全策略拦下了（' . $reason . '）';
        } elseif ($reason !== '') {
            $message .= '（' . $reason . '）';
        }
        if (self::hasReasoning($protocol, $json)) {
            $message .= '；模型只返回了思考内容，没有最终回答';
        }

        $preview = trim((string) preg_replace('/\s+/', ' ', mb_substr($raw, 0, 160)));
        if ($preview !== '') {
            $message .= '。原始返回：' . $preview;
        }
        return $message;
    }

    /** 模型为什么停：length 表示被长度上限截断，content_filter 表示被安全策略拦下。 */
    public static function finishReason(string $protocol, array $json): string
    {
        if ($protocol === 'anthropic') {
            return (string) ($json['stop_reason'] ?? '');
        }
        if ($protocol === 'responses') {
            $reason = (string) ($json['incomplete_details']['reason'] ?? '');
            if ($reason === '') {
                $reason = (string) ($json['status'] ?? '');
            }
            return $reason;
        }
        $choice = self::firstChoice($json);
        return is_array($choice) ? (string) ($choice['finish_reason'] ?? '') : '';
    }

    /** 是否因为长度上限被截断。 */
    public static function isTruncated(string $protocol, array $json): bool
    {
        return in_array(strtolower(self::finishReason($protocol, $json)), ['length', 'max_tokens', 'max_output_tokens'], true);
    }

    /** 返回里有没有思考内容：用来解释「为什么正文是空的」。 */
    private static function hasReasoning(string $protocol, array $json): bool
    {
        if ($protocol === 'anthropic') {
            foreach ((array) ($json['content'] ?? []) as $block) {
                if (is_array($block) && (string) ($block['type'] ?? '') === 'thinking') {
                    return true;
                }
            }
            return false;
        }
        if ($protocol === 'responses') {
            foreach ((array) ($json['output'] ?? []) as $item) {
                if (is_array($item) && (string) ($item['type'] ?? '') === 'reasoning') {
                    return true;
                }
            }
            return false;
        }

        $choice = self::firstChoice($json);
        if (!is_array($choice)) {
            return false;
        }
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        foreach (['reasoning_content', 'reasoning', 'thinking'] as $key) {
            $value = $message[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
            if (is_array($value) && $value !== []) {
                return true;
            }
        }
        return false;
    }

    /** @return array{prompt:int, completion:int, total:int} */
    private static function parseUsage(array $json): array
    {
        $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $prompt = (int) ($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0);
        $completion = (int) ($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0);
        $total = (int) ($usage['total_tokens'] ?? ($prompt + $completion));
        return [
            'prompt' => max(0, $prompt),
            'completion' => max(0, $completion),
            'total' => max(0, $total),
        ];
    }

    private static function errorMessage(int $status, ?array $json, string $raw): string
    {
        $detail = '';
        if (is_array($json)) {
            $error = $json['error'] ?? null;
            if (is_array($error) && isset($error['message'])) {
                $detail = (string) $error['message'];
            } elseif (is_string($error)) {
                $detail = $error;
            } elseif (isset($json['message']) && is_string($json['message'])) {
                $detail = $json['message'];
            }
        }
        if ($detail === '') {
            $detail = trim(preg_replace('/\s+/', ' ', mb_substr($raw, 0, 200)) ?? '');
        }

        $prefix = '模型接口返回 ' . $status;
        if ($status === 401 || $status === 403) {
            $prefix .= '（API Key 不对或没有权限）';
        } elseif ($status === 404) {
            $prefix .= '（地址或协议不对，检查 API 地址与调用协议）';
        } elseif ($status === 429) {
            $prefix .= '（调用太频繁或额度用完）';
        }
        return $detail === '' ? $prefix : $prefix . '：' . $detail;
    }
}
