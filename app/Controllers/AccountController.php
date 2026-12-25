<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Request;
use App\Services\AccountService;
use App\Services\PlanService;
use App\Services\PlatformService;
use App\Services\Repo;
use App\Services\RuleService;

final class AccountController
{
    private AccountService $accounts;
    private PlatformService $platforms;
    private RuleService $rules;
    private PlanService $plans;

    public function __construct()
    {
        $this->accounts = new AccountService();
        $this->platforms = new PlatformService();
        $this->rules = new RuleService();
        $this->plans = new PlanService();
    }

    public function listAccounts(): array
    {
        return ['accounts' => $this->accounts->listAll(), 'platforms' => $this->platforms->listAll()];
    }

    public function createAccount(Request $request): array
    {
        return $this->accounts->create($request->body);
    }

    public function updateAccount(Request $request, array $args): array
    {
        $id = (int) $args['id'];
        if ($id <= 0) {
            throw ApiException::unprocessable('账号编号不正确');
        }
        return $this->accounts->update($id, $request->body);
    }

    public function deleteAccount(Request $request, array $args): array
    {
        $id = (int) $args['id'];
        if ($id <= 0) {
            throw ApiException::unprocessable('账号编号不正确');
        }
        return $this->accounts->delete($id);
    }

    /** 按当前规则重排一段时间：给「规则改了但旧排期还在」的情况一个直接入口。 */
    public function replan(Request $request, array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            throw ApiException::unprocessable('账号编号不正确');
        }
        $days = $request->input('days');
        $days = $days === null || $days === '' ? 30 : (int) $days;
        if ($days < 1 || $days > 366) {
            throw ApiException::unprocessable('重排天数要在 1 到 366 之间');
        }
        $from = $request->input('from');
        $from = is_string($from) && $from !== '' ? $from : Clock::addDays(Clock::today(), 1);
        if (!Clock::isValidDate($from)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        if ($from < Clock::today()) {
            throw ApiException::unprocessable('过去的日期不能再排期，历史只能查看和补勾');
        }
        $result = $this->plans->replanRange($id, $from, $days);
        Repo::invalidateAi();
        return $result;
    }

    public function pauseAccount(Request $request, array $args): array
    {
        $id = (int) $args['id'];
        $from = (string) ($request->input('from_date') ?? Clock::today());
        return $this->accounts->pause($id, $from);
    }

    public function resumeAccount(Request $request, array $args): array
    {
        $id = (int) $args['id'];
        $from = (string) ($request->input('from_date') ?? Clock::today());
        $config = $request->input('config');
        return $this->accounts->resume($id, $from, is_array($config) ? $config : null);
    }

    public function archiveAccount(Request $request, array $args): array
    {
        $id = (int) $args['id'];
        $from = (string) ($request->input('from_date') ?? Clock::today());
        return $this->accounts->archive($id, $from);
    }

    public function reorder(Request $request): array
    {
        $platformId = $request->requireInt('platform_id');
        $ordered = $request->requireArray('ordered_ids');
        return ['accounts' => $this->accounts->reorder($platformId, $ordered)];
    }

    public function listPlatforms(): array
    {
        return ['platforms' => $this->platforms->listAll()];
    }

    public function createPlatform(Request $request): array
    {
        return $this->platforms->create($request->requireString('name', 64));
    }

    public function updatePlatform(Request $request, array $args): array
    {
        return $this->platforms->update((int) $args['id'], $request->body);
    }

    public function deletePlatform(Request $request, array $args): array
    {
        return $this->platforms->delete((int) $args['id']);
    }

    public function listRules(Request $request): array
    {
        $accountId = (int) $request->queryParam('account_id', 0);
        if ($accountId <= 0) {
            throw ApiException::unprocessable('请指定账号');
        }
        return ['rules' => $this->rules->listFor($accountId)];
    }

    public function createRule(Request $request): array
    {
        $accountId = $request->requireInt('account_id');
        $validFrom = $request->requireDate('valid_from');
        $config = $request->requireArray('config');
        $initialMinutes = $request->input('initial_minutes');
        // 临时调休：给了结束日期就只在这段时间生效，到期自动接回原规则
        $validTo = $request->input('valid_to');
        $validTo = is_string($validTo) && $validTo !== '' ? $validTo : null;
        return $this->rules->createVersion(
            $accountId,
            $validFrom,
            $config,
            is_array($initialMinutes) ? $initialMinutes : null,
            $validTo
        );
    }

    public function updateRule(Request $request, array $args): array
    {
        $ruleId = (int) $args['id'];
        $config = $request->requireArray('config');
        return $this->rules->updateInPlace($ruleId, $config);
    }
}
