<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\RawResponse;
use App\Core\Request;
use App\Services\IcalService;

/**
 * iCal 日历订阅。
 *
 * 管理接口要登录；真正给日历客户端看的 /ical/{token} 走令牌鉴权，在 index.php 里单独分流。
 */
final class IcalController
{
    private IcalService $ical;

    public function __construct()
    {
        $this->ical = new IcalService();
    }

    /** GET /api/ical */
    public function status(): array
    {
        return $this->ical->status();
    }

    /** POST /api/ical/rotate */
    public function rotate(): array
    {
        return $this->ical->rotate();
    }

    /** DELETE /api/ical */
    public function revoke(): array
    {
        return $this->ical->revoke();
    }

    /** GET /ical/{token} —— 公开（凭令牌），不进会话 */
    public function feed(Request $request, array $args): RawResponse
    {
        $token = (string) ($args['token'] ?? '');
        if ($token === '') {
            throw ApiException::notFound('订阅地址无效或已失效');
        }
        return new RawResponse(
            $this->ical->render($token),
            'text/calendar; charset=utf-8',
            null,
            200,
            [
                'Content-Disposition' => 'inline; filename="paiqiben.ics"',
                'Cache-Control' => 'no-store, max-age=0',
            ]
        );
    }
}
