<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Clock;
use App\Core\Request;
use App\Services\CalendarService;
use App\Services\PlanService;
use App\Services\Repo;

/**
 * 特殊日历：节假日停更 / 大促加更 / 自定义当天。
 * 写完立刻把这一天的排期按新安排重建（勾选过、手动改过的排期不动）。
 */
final class CalendarController
{
    private CalendarService $calendar;
    private PlanService $plans;

    public function __construct()
    {
        $this->calendar = new CalendarService();
        $this->plans = new PlanService();
    }

    /** GET /api/calendar?from=&to=&account_id= */
    public function list(Request $request): array
    {
        $from = (string) $request->queryParam('from', Clock::today());
        $to = (string) $request->queryParam('to', Clock::addDays(Clock::today(), 60));
        $accountId = (int) $request->queryParam('account_id', 0);
        return [
            'from' => $from,
            'to' => $to,
            'overrides' => $this->calendar->listFor($from, $to, $accountId > 0 ? $accountId : null),
        ];
    }

    /** POST /api/calendar */
    public function save(Request $request): array
    {
        $override = $this->calendar->upsert($request->body);
        return ['override' => $override, 'rebuilt' => $this->rebuild($override)];
    }

    /** DELETE /api/calendar/{id} */
    public function remove(Request $request, array $args): array
    {
        $row = $this->calendar->delete((int) ($args['id'] ?? 0));
        return ['deleted' => true, 'id' => $row['id'], 'rebuilt' => $this->rebuild($row)];
    }

    /** 例外变了之后，把这一天还没人动过的排期按新安排重建。 */
    private function rebuild(array $override): array
    {
        $date = (string) ($override['date'] ?? '');
        $accountId = (int) ($override['account_id'] ?? 0);
        $ids = [];
        if ($accountId > 0) {
            $ids[] = $accountId;
        } else {
            foreach (Repo::accounts(false) as $account) {
                if (($account['status'] ?? '') === 'active') {
                    $ids[] = (int) $account['id'];
                }
            }
        }

        $out = [];
        foreach ($ids as $id) {
            $result = $this->plans->rebuildDay($id, $date);
            $result['account_id'] = $id;
            $out[] = $result;
        }
        Repo::invalidateAi(null);
        return $out;
    }
}
