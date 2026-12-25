<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Request;
use App\Services\AiInsightService;
use App\Services\MemoryService;

/**
 * 账号记忆：列表、人工备注、AI 重新分析。
 */
final class MemoryController
{
    private function accountId(array $args): int
    {
        $id = (int) ($args['account_id'] ?? 0);
        if ($id <= 0) {
            throw ApiException::unprocessable('账号编号不正确');
        }
        return $id;
    }

    public function list(): array
    {
        return ['memories' => (new MemoryService())->listAll()];
    }

    public function update(Request $request, array $args): array
    {
        return ['memory' => (new MemoryService())->updateNotes($this->accountId($args), $request->body)];
    }

    public function analyze(Request $request, array $args): array
    {
        return (new AiInsightService())->analyzeAccount($this->accountId($args));
    }

    /** 自动给还没分析过（或分析太久）的账号补记忆。 */
    public function autoAnalyze(Request $request): array
    {
        $limit = $request->input('limit');
        $limit = is_numeric($limit) ? (int) $limit : 2;
        return (new AiInsightService())->autoAnalyze(max(1, min(5, $limit)));
    }
}
