<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Request;
use App\Services\AiChannelService;
use App\Services\AiInsightService;
use App\Services\AiUsageService;

/**
 * AI 相关接口：模型通道、Token 消耗、每日提醒、周报复盘、排期建议应用。
 */
final class AiController
{
    private function channels(): AiChannelService
    {
        return new AiChannelService();
    }

    private function insights(): AiInsightService
    {
        return new AiInsightService();
    }

    private function id(array $args): int
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            throw ApiException::unprocessable('通道编号不正确');
        }
        return $id;
    }

    private function flag(Request $request, string $key): bool
    {
        $value = $request->queryParam($key, $request->input($key));
        return in_array($value, [true, 1, '1', 'true', 'yes'], true);
    }

    // ------------------------------------------------------------ 模型通道

    public function listChannels(): array
    {
        return ['channels' => $this->channels()->listAll()];
    }

    public function createChannel(Request $request): array
    {
        return ['channel' => $this->channels()->create($request->body)];
    }

    public function updateChannel(Request $request, array $args): array
    {
        return ['channel' => $this->channels()->update($this->id($args), $request->body)];
    }

    public function deleteChannel(Request $request, array $args): array
    {
        $this->channels()->delete($this->id($args));
        return ['ok' => true];
    }

    public function setDefault(Request $request, array $args): array
    {
        return ['channel' => $this->channels()->setDefault($this->id($args))];
    }

    public function testChannel(Request $request): array
    {
        return $this->channels()->test($request->body);
    }

    public function channelModels(Request $request): array
    {
        return $this->channels()->models($request->body);
    }

    // ------------------------------------------------------------ Token 消耗

    public function usage(): array
    {
        return (new AiUsageService())->stats();
    }

    // ------------------------------------------------------------ 提醒与复盘

    public function reminder(Request $request): array
    {
        $date = (string) $request->queryParam('date', '');
        if ($date === '') {
            $date = Clock::today();
        }
        return $this->insights()->reminder($date, $this->flag($request, 'force'));
    }

    public function weekly(Request $request): array
    {
        $start = (string) $request->queryParam('start', '');
        if ($start === '') {
            $start = Clock::mondayOf(Clock::today()); // 默认从本周一算起
        }
        return $this->insights()->weekly($start, $this->flag($request, 'force'));
    }

    public function applyAdvice(Request $request): array
    {
        return $this->insights()->applyAdvice($request->body);
    }
}
