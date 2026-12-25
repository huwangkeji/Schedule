<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Request;
use App\Services\PlanService;

final class PlanController
{
    private PlanService $plans;

    public function __construct()
    {
        $this->plans = new PlanService();
    }

    public function day(Request $request): array
    {
        $date = (string) $request->queryParam('date', '');
        if ($date === '') {
            $date = \App\Core\Clock::today();
        }
        return $this->plans->getDay($date, $this->tagId($request), $this->accountId($request));
    }

    public function week(Request $request): array
    {
        $start = (string) $request->queryParam('start', '');
        if ($start === '') {
            $start = \App\Core\Clock::today();
        }
        return $this->plans->getWeek($start, $this->tagId($request));
    }

    /** 可选的标签筛选：只统计该标签下的账号。 */
    private function tagId(Request $request): ?int
    {
        $raw = $request->queryParam('tag_id', null);
        if ($raw === null || $raw === '' || !is_numeric($raw) || (int) $raw <= 0) {
            return null;
        }
        return (int) $raw;
    }

    /** 可选的单账号筛选：接口文档里写了 account_id，就得真的生效。 */
    private function accountId(Request $request): ?int
    {
        $raw = $request->queryParam('account_id', null);
        if ($raw === null || $raw === '' || !is_numeric($raw) || (int) $raw <= 0) {
            return null;
        }
        return (int) $raw;
    }

    public function ensure(Request $request): array
    {
        $from = $request->requireDate('from');
        $to = $request->requireDate('to');
        return $this->plans->ensure($from, $to);
    }

    public function preview(Request $request): array
    {
        return $this->plans->preview($request->body);
    }

    public function apply(Request $request): array
    {
        return $this->plans->apply($request->body);
    }

    public function toggleSlot(Request $request, array $args): array
    {
        $slotId = (int) $args['id'];
        if ($slotId <= 0) {
            throw ApiException::unprocessable('时间格编号不正确');
        }
        $checked = $request->requireBool('checked');
        $version = $request->input('version');
        if ($version === null || $version === '' || !is_numeric($version)) {
            throw ApiException::unprocessable('缺少版本号 version');
        }
        $requestId = $request->requireRequestId();
        $checkedAt = $request->input('checked_at');
        if ($checkedAt !== null && !is_string($checkedAt)) {
            throw ApiException::unprocessable('实际发布时间格式不正确');
        }
        $checkedAt = is_string($checkedAt) && trim($checkedAt) !== '' ? trim($checkedAt) : null;
        return $this->plans->toggleSlot($slotId, $checked, (int) $version, $requestId, $checkedAt);
    }

    public function complete(Request $request, array $args): array
    {
        $planId = (int) $args['id'];
        if ($planId <= 0) {
            throw ApiException::unprocessable('排期编号不正确');
        }
        $version = $request->input('version');
        if ($version === null || $version === '' || !is_numeric($version)) {
            throw ApiException::unprocessable('缺少版本号 version');
        }
        $requestId = $request->requireRequestId();
        return $this->plans->completeRow($planId, (int) $version, $requestId);
    }

    public function undo(Request $request, array $args): array
    {
        $operationId = (int) $args['id'];
        if ($operationId <= 0) {
            throw ApiException::unprocessable('操作编号不正确');
        }
        $requestId = $request->requireRequestId();
        return $this->plans->undo($operationId, $requestId);
    }
}
