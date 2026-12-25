<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Services\RuleBatchService;

/**
 * 规则模板、复制规则、批量修改。
 * 复制与批量都是「先预览、确认后才写入」，接口分 preview / apply 两个。
 */
final class RuleBatchController
{
    private RuleBatchService $batch;

    public function __construct()
    {
        $this->batch = new RuleBatchService();
    }

    /** GET /api/rule-templates */
    public function templates(): array
    {
        return ['templates' => $this->batch->listTemplates()];
    }

    /** POST /api/rule-templates */
    public function saveTemplate(Request $request): array
    {
        return ['template' => $this->batch->saveTemplate($request->body)];
    }

    /** DELETE /api/rule-templates/{id} */
    public function deleteTemplate(Request $request, array $args): array
    {
        return $this->batch->deleteTemplate((int) ($args['id'] ?? 0));
    }

    /** POST /api/rules/copy/preview */
    public function copyPreview(Request $request): array
    {
        return $this->batch->copyPreview($request->body);
    }

    /** POST /api/rules/copy/apply */
    public function copyApply(Request $request): array
    {
        return $this->batch->copyApply($request->body);
    }

    /** POST /api/rules/batch/preview */
    public function batchPreview(Request $request): array
    {
        return $this->batch->batchPreview($request->body);
    }

    /** POST /api/rules/batch/apply */
    public function batchApply(Request $request): array
    {
        return $this->batch->batchApply($request->body);
    }
}
