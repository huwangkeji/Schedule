<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Request;
use App\Services\PublishService;

/**
 * 发布助手。
 */
final class PublishController
{
    private PublishService $publish;

    public function __construct()
    {
        $this->publish = new PublishService();
    }

    /** POST /api/slots/{id}/publish */
    public function open(Request $request, array $args): array
    {
        $slotId = (int) ($args['id'] ?? 0);
        if ($slotId <= 0) {
            throw ApiException::unprocessable('时间格编号不正确');
        }
        return ['publish' => $this->publish->open($slotId)];
    }
}
