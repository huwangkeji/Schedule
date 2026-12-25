<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Request;
use App\Services\OpenApiService;
use App\Services\WebhookService;

/**
 * 开放接口与 Webhook 的管理端（仅管理员）。
 */
final class OpenController
{
    private OpenApiService $keys;
    private WebhookService $hooks;

    public function __construct()
    {
        $this->keys = new OpenApiService();
        $this->hooks = new WebhookService();
    }

    // ---- API Key ----

    /** GET /api/open/keys */
    public function listKeys(): array
    {
        return [
            'keys' => $this->keys->listKeys(),
            'scopes' => [
                ['value' => 'read', 'label' => OpenApiService::SCOPE_LABELS['read']],
                ['value' => 'write', 'label' => OpenApiService::SCOPE_LABELS['write']],
            ],
        ];
    }

    /** POST /api/open/keys */
    public function createKey(Request $request): array
    {
        return ['key' => $this->keys->createKey($request->body)];
    }

    /** DELETE /api/open/keys/{id} */
    public function revokeKey(Request $request, array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            throw ApiException::unprocessable('Key 编号不正确');
        }
        return $this->keys->revokeKey($id);
    }

    // ---- Webhook ----

    /** GET /api/open/webhooks */
    public function listHooks(): array
    {
        return [
            'webhooks' => $this->hooks->listHooks(),
            'events' => array_map(
                static fn (string $event): array => ['value' => $event, 'label' => WebhookService::EVENT_LABELS[$event] ?? $event],
                WebhookService::EVENTS
            ),
        ];
    }

    /** POST /api/open/webhooks */
    public function createHook(Request $request): array
    {
        return ['webhook' => $this->hooks->createHook($request->body)];
    }

    /** PATCH /api/open/webhooks/{id} */
    public function updateHook(Request $request, array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            throw ApiException::unprocessable('Webhook 编号不正确');
        }
        return ['webhook' => $this->hooks->updateHook($id, $request->body)];
    }

    /** DELETE /api/open/webhooks/{id} */
    public function deleteHook(Request $request, array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            throw ApiException::unprocessable('Webhook 编号不正确');
        }
        return $this->hooks->deleteHook($id);
    }

    /** POST /api/open/webhooks/{id}/test */
    public function testHook(Request $request, array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            throw ApiException::unprocessable('Webhook 编号不正确');
        }
        return ['result' => $this->hooks->testHook($id)];
    }

    /** GET /api/open/deliveries?webhook_id=&status=&limit= */
    public function deliveries(Request $request): array
    {
        return $this->hooks->listDeliveries([
            'webhook_id' => $request->queryParam('webhook_id'),
            'status' => $request->queryParam('status'),
            'limit' => $request->queryParam('limit'),
        ]);
    }

    /** POST /api/open/webhooks/retry —— 手动把到期的重试发一轮 */
    public function retry(): array
    {
        return $this->hooks->retryDue(50);
    }
}
