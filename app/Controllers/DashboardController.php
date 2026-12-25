<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Request;
use App\Services\DashboardService;
use App\Services\GoalService;

/**
 * 数据看板与目标。
 */
final class DashboardController
{
    private DashboardService $dashboard;
    private GoalService $goals;

    public function __construct()
    {
        $this->dashboard = new DashboardService();
        $this->goals = new GoalService();
    }

    /** GET /api/dashboard?days=30&tag_id=1&account_id=2 */
    public function overview(Request $request): array
    {
        $days = $this->dashboard->normalizeDays($request->queryParam('days', 30));
        $tagId = $request->queryParam('tag_id');
        $accountId = $request->queryParam('account_id');
        $tag = is_numeric($tagId) && (int) $tagId > 0 ? (int) $tagId : null;
        $account = is_numeric($accountId) && (int) $accountId > 0 ? (int) $accountId : null;

        return $this->dashboard->overview($days, $tag, $account);
    }

    /** GET /api/goals?scope=month&period_start=2026-12-01 */
    public function list(Request $request): array
    {
        $scope = (string) $request->queryParam('scope', 'month');
        $periodStart = $request->queryParam('period_start');
        return [
            'scope' => $this->goals->normalizeScope($scope),
            'goals' => $this->goals->listForPeriod($scope, is_string($periodStart) ? $periodStart : null),
        ];
    }

    /** POST /api/goals */
    public function save(Request $request): array
    {
        return ['goal' => $this->goals->save($request->body)];
    }

    /** DELETE /api/goals/{id} */
    public function remove(Request $request, array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            throw ApiException::unprocessable('目标编号不正确');
        }
        return $this->goals->delete($id);
    }
}
