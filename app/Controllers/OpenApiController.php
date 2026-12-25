<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Request;
use App\Services\AuditService;
use App\Services\PlanService;

/**
 * 开放接口 v1（API Key 鉴权，不走登录会话和 CSRF）。
 *
 * - GET   /api/v1/day?date=2026-12-24
 * - GET   /api/v1/week?start=2026-12-22
 * - PATCH /api/v1/slots/{id}   body: {checked, version, request_id}
 *
 * 鉴权在 public/index.php 里单独分流；这里只管业务。
 */
final class OpenApiController
{
    private PlanService $plans;

    public function __construct()
    {
        $this->plans = new PlanService();
    }

    /** GET /api/v1/day */
    public function day(Request $request): array
    {
        $date = (string) $request->queryParam('date', '');
        if ($date === '') {
            $date = Clock::today();
        }
        if (!Clock::isValidDate($date)) {
            throw ApiException::unprocessable('date 格式不对，应该是 2026-12-24 这种写法');
        }
        return $this->plans->getDay($date);
    }

    /** GET /api/v1/week */
    public function week(Request $request): array
    {
        $start = (string) $request->queryParam('start', '');
        if ($start === '') {
            $start = Clock::today();
        }
        if (!Clock::isValidDate($start)) {
            throw ApiException::unprocessable('start 格式不对，应该是 2026-12-24 这种写法');
        }
        return $this->plans->getWeek($start);
    }

    /** PATCH /api/v1/slots/{id} */
    public function toggleSlot(Request $request, array $args): array
    {
        $slotId = (int) ($args['id'] ?? 0);
        if ($slotId <= 0) {
            throw ApiException::unprocessable('时间格编号不正确');
        }
        $checked = $request->requireBool('checked');
        $version = $request->input('version');
        if ($version === null || $version === '' || !is_numeric($version)) {
            throw ApiException::unprocessable('缺少版本号 version');
        }
        $requestId = $request->requireRequestId();

        $result = $this->plans->toggleSlot($slotId, $checked, (int) $version, $requestId);
        if (!empty($result['changed'])) {
            // 开放接口没有登录会话，靠 Key 名字留痕：谁在什么时候动了哪个时间格
            AuditService::log(
                'openapi.slot_toggle',
                'slot',
                (string) $slotId,
                sprintf(
                    '开放接口%s时间格（%s，账号 #%d）',
                    $checked ? '勾选' : '取消勾选',
                    (string) ($result['date'] ?? ''),
                    (int) ($result['account_id'] ?? 0)
                ),
                null,
                [
                    'checked' => (bool) ($result['checked'] ?? $checked),
                    'version' => (int) ($result['version'] ?? 0),
                    'date' => (string) ($result['date'] ?? ''),
                    'account_id' => (int) ($result['account_id'] ?? 0),
                ]
            );
        }

        return $result;
    }
}
