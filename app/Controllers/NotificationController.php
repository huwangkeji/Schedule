<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Services\NotificationService;

/**
 * 到点推送提醒：设置、渠道、推送记录、页面取提醒。
 */
final class NotificationController
{
    private NotificationService $notify;

    public function __construct()
    {
        $this->notify = new NotificationService();
    }

    /** GET /api/notifications/settings */
    public function showSettings(Request $request): array
    {
        return [
            'settings' => $this->notify->settings(),
            'leads' => NotificationService::LEADS,
            'overdue_choices' => NotificationService::OVERDUE_CHOICES,
            'types' => NotificationService::TYPES,
        ];
    }

    /** PATCH /api/notifications/settings */
    public function saveSettings(Request $request): array
    {
        return ['settings' => $this->notify->saveSettings($request->body)];
    }

    /** GET /api/notifications/channels */
    public function listChannels(Request $request): array
    {
        return ['channels' => $this->notify->listChannels()];
    }

    /** POST /api/notifications/channels */
    public function createChannel(Request $request): array
    {
        return ['channel' => $this->notify->createChannel($request->body)];
    }

    /** PATCH /api/notifications/channels/{id} */
    public function updateChannel(Request $request, array $args): array
    {
        return ['channel' => $this->notify->updateChannel((int) $args['id'], $request->body)];
    }

    /** DELETE /api/notifications/channels/{id} */
    public function deleteChannel(Request $request, array $args): array
    {
        return $this->notify->deleteChannel((int) $args['id']);
    }

    /** POST /api/notifications/channels/test */
    public function testChannel(Request $request): array
    {
        return $this->notify->testChannel($request->body);
    }

    /** GET /api/notifications/logs */
    public function logs(Request $request): array
    {
        return $this->notify->logs($request->query);
    }

    /** GET /api/notifications/pending */
    public function pending(Request $request): array
    {
        return $this->notify->pending();
    }

    /** POST /api/notifications/ack */
    public function ack(Request $request): array
    {
        $ids = $request->body['ids'] ?? [];
        if (!is_array($ids)) {
            $ids = [];
        }
        return $this->notify->ack($ids);
    }
}
