<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Db;
use App\Support\GenResult;
use App\Support\Punctuality;
use App\Support\TimeGen;
use PDOException;

/**
 * 日计划与时间格：补齐、读取、预览、保存、勾选、整行完成、撤销。
 *
 * 写入约定：
 * - 每次变更递增 day_plans.version，客户端必须带版本；
 * - 每个写请求带唯一 request_id，重试返回原结果，不重复变更；
 * - 批量保存按计划 ID 升序加锁，任一冲突整批回滚；
 * - 已勾格永远不会被覆盖或删除。
 */
final class PlanService
{
    private RuleService $rules;
    private CalendarService $calendar;

    public function __construct()
    {
        $this->rules = new RuleService();
        $this->calendar = new CalendarService();
    }

    // ------------------------------------------------------------------
    // 补齐
    // ------------------------------------------------------------------

    /**
     * 按生效规则补齐 [from, to] 区间内缺失的日计划。已有计划直接跳过。
     */
    public function ensure(string $from, string $to): array
    {
        if (!Clock::isValidDate($from) || !Clock::isValidDate($to)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        if ($from > $to) {
            throw ApiException::unprocessable('开始日期不能晚于结束日期');
        }
        $maxDays = (int) Config::get('max_ensure_days', 366);
        $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
        if ($days > $maxDays) {
            throw ApiException::unprocessable("一次最多补齐 {$maxDays} 天");
        }

        $today = Clock::today();
        $accounts = Repo::accounts(false);
        $rulesByAccount = Repo::rulesOverlapping($from, $to);
        $pdo = Db::pdo();

        $existing = [];
        $stmt = $pdo->prepare('SELECT account_id, plan_date FROM day_plans WHERE plan_date BETWEEN ? AND ?');
        $stmt->execute([$from, $to]);
        foreach ($stmt->fetchAll() as $row) {
            $existing[(int) $row['account_id'] . '|' . $row['plan_date']] = true;
        }

        $created = 0;
        $skipped = 0;
        $failed = [];
        $date = $from;

        while ($date <= $to) {
            foreach ($this->generateDay($accounts, $rulesByAccount, $date, $today) as $accountId => $entry) {
                $key = $accountId . '|' . $date;
                if (isset($existing[$key])) {
                    $skipped++;
                    continue;
                }
                $result = $entry['result'];
                if (!$result->ok()) {
                    $failed[] = [
                        'account_id' => $accountId,
                        'account_name' => $entry['account']['name'],
                        'date' => $date,
                        'errors' => $result->errors,
                    ];
                    continue;
                }
                try {
                    if ($this->insertPlan(
                        $accountId,
                        $date,
                        (int) $entry['rule']['id'],
                        $result->minutes,
                        (string) ($entry['day_type'] ?? 'normal')
                    )) {
                        $created++;
                    } else {
                        $skipped++;
                    }
                } catch (PDOException $e) {
                    if ($this->isDuplicate($e)) {
                        $skipped++;
                        continue;
                    }
                    throw $e;
                }
            }

            $date = Clock::addDays($date, 1);
        }

        return ['created' => $created, 'existing' => $skipped, 'failed' => $failed];
    }

    /**
     * 规则改完后，把这个账号「还没人动过」的排期按新规则重排一遍。
     *
     * 只动同时满足三个条件的排期：普通日、没有任何勾选、没有任何操作记录。
     * 手动批量排过的、自己改过时间的、勾选过的、休息日一律不碰。
     * 新规则在某天排不出来（错峰越界之类）时，那天保持原样，不会把排期弄丢。
     *
     * @return array{rebuilt: string[], kept: int, failed: string[]}
     */
    /**
     * 按当前规则重排 [fromDate, fromDate+days-1] 这段时间。
     * 勾选过、手动改过、当日不排的日子保持原样；新规则排不出来的日子也保持原样；
     * 这段时间里还没有规则的日子不动（可能本来就该空着）。
     */
    public function replanRange(int $accountId, string $fromDate, int $days): array
    {
        if (!Clock::isValidDate($fromDate)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        $days = max(1, min(366, $days));
        $toDate = Clock::addDays($fromDate, $days - 1);
        $today = Clock::today();
        $pdo = Db::pdo();

        $account = null;
        foreach (Repo::accounts(true) as $row) {
            if ((int) $row['id'] === $accountId) {
                $account = $row;
                break;
            }
        }
        if ($account === null) {
            throw ApiException::notFound('账号不存在');
        }
        if ($account['status'] !== 'active') {
            throw ApiException::unprocessable('账号已暂停或归档，先恢复再重排');
        }

        $stmt = $pdo->prepare(
            "SELECT d.id, d.plan_date,
                    (d.day_type <> 'normal'
                     OR EXISTS (SELECT 1 FROM slots s WHERE s.plan_id = d.id AND s.checked_at IS NOT NULL)
                     OR EXISTS (SELECT 1 FROM operations o WHERE o.plan_id = d.id)) AS locked
             FROM day_plans d
             WHERE d.account_id = ? AND d.plan_date BETWEEN ? AND ?
             ORDER BY d.plan_date"
        );
        $stmt->execute([$accountId, $fromDate, $toDate]);
        $existing = [];
        foreach ($stmt->fetchAll() as $row) {
            $existing[(string) $row['plan_date']] = [
                'id' => (int) $row['id'],
                'locked' => (int) $row['locked'] === 1,
            ];
        }

        $accounts = Repo::accounts(false);
        $rulesByAccount = Repo::rulesOverlapping($fromDate, $toDate);

        $deleteIds = [];
        $rebuilt = [];
        $created = [];
        $failed = [];
        $noRule = [];
        $kept = 0;

        $date = $fromDate;
        while ($date <= $toDate) {
            $generated = $this->generateDay($accounts, $rulesByAccount, $date, $today);
            $entry = $generated[$accountId] ?? null;
            $has = isset($existing[$date]);

            if ($entry === null) {
                // 这天没有规则覆盖：已有的排期可能是手工排的，不能碰
                if ($has) {
                    $kept++;
                }
                $noRule[] = $date;
            } elseif (!$entry['result']->ok()) {
                // 新规则排不出来：保持原样，交给用户去调规则
                if ($has) {
                    $kept++;
                }
                $failed[] = $date;
            } elseif ($has && $existing[$date]['locked']) {
                $kept++;
            } elseif ($has) {
                $deleteIds[] = $existing[$date]['id'];
                $rebuilt[] = $date;
            } else {
                $created[] = $date;
            }
            $date = Clock::addDays($date, 1);
        }

        if ($deleteIds !== []) {
            $place = implode(',', array_fill(0, count($deleteIds), '?'));
            $pdo->prepare("DELETE FROM day_plans WHERE id IN ({$place})")->execute($deleteIds);
        }
        if ($rebuilt !== [] || $created !== []) {
            $this->ensure($fromDate, $toDate);
        }

        return [
            'from' => $fromDate,
            'to' => $toDate,
            'rebuilt' => $rebuilt,
            'created' => $created,
            'kept' => $kept,
            'failed' => $failed,
            'no_rule' => $noRule,
        ];
    }

    /**
     * 只重排某一天（给「特殊日历」用）：勾选过、手动改过、休息日的排期一律不碰。
     * 新规则或例外在这天排不出来时保持原样。
     *
     * @return array{action: string, reason?: string, day_type?: string, errors?: array}
     */
    public function rebuildDay(int $accountId, string $date): array
    {
        if (!Clock::isValidDate($date)) {
            return ['action' => 'none', 'reason' => 'bad_date'];
        }
        $today = Clock::today();
        if ($date < $today) {
            return ['action' => 'none', 'reason' => 'past'];
        }
        $pdo = Db::pdo();

        $accounts = Repo::accounts(false);
        $rulesByAccount = Repo::rulesOverlapping($date, $date);
        $generated = $this->generateDay($accounts, $rulesByAccount, $date, $today);
        $entry = $generated[$accountId] ?? null;
        if ($entry === null) {
            return ['action' => 'none', 'reason' => 'no_rule'];
        }
        if (!$entry['result']->ok()) {
            return ['action' => 'kept', 'reason' => 'failed', 'errors' => $entry['result']->errors];
        }

        $stmt = $pdo->prepare(
            "SELECT d.id, d.day_type,
                    (d.day_type <> 'normal'
                     OR EXISTS (SELECT 1 FROM slots s WHERE s.plan_id = d.id AND s.checked_at IS NOT NULL)
                     OR EXISTS (SELECT 1 FROM operations o WHERE o.plan_id = d.id)) AS locked
             FROM day_plans d
             WHERE d.account_id = ? AND d.plan_date = ?"
        );
        $stmt->execute([$accountId, $date]);
        $plan = $stmt->fetch();
        if ($plan !== false && (int) $plan['locked'] === 1) {
            return ['action' => 'kept', 'reason' => 'locked'];
        }
        if ($plan !== false) {
            $pdo->prepare('DELETE FROM day_plans WHERE id = ?')->execute([(int) $plan['id']]);
        }

        $this->ensure($date, $date);

        return ['action' => $plan !== false ? 'rebuilt' : 'created', 'day_type' => (string) $entry['day_type']];
    }

    public function rebuildUntouched(int $accountId, string $fromDate): array
    {
        if (!Clock::isValidDate($fromDate)) {
            return ['rebuilt' => [], 'kept' => 0, 'failed' => []];
        }
        $pdo = Db::pdo();
        $stmt = $pdo->prepare(
            "SELECT d.id, d.plan_date,
                    (d.day_type <> 'normal'
                     OR EXISTS (SELECT 1 FROM slots s WHERE s.plan_id = d.id AND s.checked_at IS NOT NULL)
                     OR EXISTS (SELECT 1 FROM operations o WHERE o.plan_id = d.id)) AS locked
             FROM day_plans d
             WHERE d.account_id = ? AND d.plan_date >= ?
             ORDER BY d.plan_date"
        );
        $stmt->execute([$accountId, $fromDate]);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            return ['rebuilt' => [], 'kept' => 0, 'failed' => []];
        }

        $deleteIds = [];
        $deleteDates = [];
        $kept = 0;
        foreach ($rows as $row) {
            if ((int) $row['locked'] === 1) {
                $kept++;
                continue;
            }
            $deleteIds[] = (int) $row['id'];
            $deleteDates[] = (string) $row['plan_date'];
        }
        if ($deleteIds === []) {
            return ['rebuilt' => [], 'kept' => $kept, 'failed' => []];
        }

        // 先预演：新规则在这些日子排得出来才删，排不出来的那天保持原样
        $lastDate = (string) $rows[count($rows) - 1]['plan_date'];
        $accounts = Repo::accounts(false);
        $rulesByAccount = Repo::rulesOverlapping($fromDate, $lastDate);
        $today = Clock::today();
        $safeIds = [];
        $safeDates = [];
        $failed = [];
        foreach ($deleteDates as $index => $date) {
            $generated = $this->generateDay($accounts, $rulesByAccount, $date, $today);
            $entry = $generated[$accountId] ?? null;
            if ($entry === null || !$entry['result']->ok()) {
                $failed[] = $date;
                continue;
            }
            $safeIds[] = $deleteIds[$index];
            $safeDates[] = $date;
        }
        if ($safeIds === []) {
            return ['rebuilt' => [], 'kept' => $kept, 'failed' => $failed];
        }

        $place = implode(',', array_fill(0, count($safeIds), '?'));
        $pdo->prepare("DELETE FROM day_plans WHERE id IN ({$place})")->execute($safeIds);

        // 删掉的排期按新规则重新生成（slot 随 plan 级联删除）
        $this->ensure($fromDate, $lastDate);

        $check = $pdo->prepare(
            'SELECT plan_date FROM day_plans WHERE account_id = ? AND plan_date >= ? AND plan_date <= ?'
        );
        $check->execute([$accountId, $fromDate, $lastDate]);
        $exists = [];
        foreach ($check->fetchAll() as $row) {
            $exists[(string) $row['plan_date']] = true;
        }
        $rebuilt = [];
        foreach ($safeDates as $date) {
            if (isset($exists[$date])) {
                $rebuilt[] = $date;
            }
        }

        return ['rebuilt' => $rebuilt, 'kept' => $kept, 'failed' => $failed];
    }

    /**
     * 某天各参与账号的生成结果（含错峰平移），只算不写库。
     *
     * @return array<int, array{account: array, rule: array, result: \App\Support\GenResult, day_type: string, override: ?array}>
     */
    private function generateDay(array $accounts, array $rulesByAccount, string $date, string $today): array
    {
        $participants = $this->participantsFor($accounts, $rulesByAccount, $date, $today);
        $shifts = $this->staggerShifts($participants);
        $out = [];
        foreach ($participants as $p) {
            $accountId = (int) $p['account']['id'];
            if ($p['rest']) {
                // 节假日停更：不生成时间，落一条休息日计划（不计入漏发）
                $result = new GenResult();
            } elseif ($p['override_error'] !== null) {
                $result = (new GenResult())->fail(
                    'override',
                    (string) $p['override_error'],
                    [],
                    '请调整这一天的例外安排，或改用「自定义当天」'
                );
            } else {
                $result = TimeGen::generate($p['effective'], $shifts[$accountId] ?? 0);
            }
            $out[$accountId] = [
                'account' => $p['account'],
                'rule' => $p['rule'],
                'result' => $result,
                'day_type' => $p['rest'] ? 'rest' : 'normal',
                'override' => $p['override'],
                'statutory' => !empty($p['statutory']),
            ];
        }
        return $out;
    }

    /**
     * 某天参与自动生成的账号及其规则配置（按固定账号顺序）。
     * 过去日期只在规则恰好从当天生效时补齐，避免给历史凭空造任务。
     *
     * 每条参与记录里带两份配置：
     * - config：账号规则原样（错峰序号按它算，不受当天例外影响）；
     * - effective：当天真正生效的配置（星期规则 + 特殊日历叠加后的结果）。
     */
    private function participantsFor(array $accounts, array $rulesByAccount, string $date, string $today): array
    {
        $participants = [];
        foreach ($accounts as $account) {
            if ($account['status'] !== 'active') {
                continue;
            }
            $accountId = (int) $account['id'];
            $rule = Repo::ruleForDate($accountId, $date, $rulesByAccount);
            if ($rule === null) {
                continue;
            }
            $config = $rule['config'] ?? [];
            $dailyRepeat = array_key_exists('daily_repeat', $config) ? (bool) $config['daily_repeat'] : true;
            if (!$dailyRepeat && $rule['valid_from'] !== $date) {
                continue;
            }
            if ($date < $today && $rule['valid_from'] !== $date) {
                continue;
            }

            $override = $this->calendar->resolve($accountId, $date);
            $effective = TimeGen::forDate($config, $date);
            $rest = false;
            $statutory = false;
            $overrideError = null;
            if ($override !== null) {
                if ($override['type'] === CalendarService::TYPE_HOLIDAY) {
                    $rest = true;
                } else {
                    $applied = $this->calendar->applyTo($effective, $override);
                    $effective = $applied['config'];
                    $overrideError = $applied['error'];
                }
            } elseif (HolidayService::isStatutoryRest($date)) {
                // 法定节假日（开关打开）：没有单独安排例外就按休息日处理，不强制更新排期。
                // 已经排好的日子不动：这里只影响「自动生成」，手工排的排期一律不碰。
                $rest = true;
                $statutory = true;
            }

            $participants[] = [
                'account' => $account,
                'rule' => $rule,
                'config' => $config,
                'effective' => $effective,
                'rest' => $rest,
                'statutory' => $statutory,
                'override' => $override,
                'override_error' => $overrideError,
            ];
        }
        return $participants;
    }

    /**
     * 账号错峰：按勾选错峰的账号固定顺序，第 k 个账号整组时间平移 k × 偏移量。
     * 节假日停更的账号当天不占错峰序号。
     *
     * @return array<int, int> account_id => 平移分钟
     */
    private function staggerShifts(array $participants): array
    {
        $shifts = [];
        $k = 0;
        foreach ($participants as $p) {
            if (!empty($p['rest'])) {
                continue;
            }
            $config = $p['config'];
            $offset = (int) ($config['stagger_offset'] ?? 0);
            if (!empty($config['stagger_enabled']) && $offset > 0) {
                $accountId = (int) $p['account']['id'];
                $shifts[$accountId] = $k * $offset;
                $k++;
            }
        }
        return $shifts;
    }

    /**
     * 写入日计划与时间格（同一事务）。遇到重复键返回 false，不清空重建。
     */
    private function insertPlan(int $accountId, string $date, ?int $ruleId, array $minutes, string $dayType = 'normal'): bool
    {
        $pdo = Db::pdo();
        $now = Clock::utcNow();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO day_plans (account_id, plan_date, rule_id, day_type, version, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 1, ?, ?)'
            );
            $stmt->execute([$accountId, $date, $ruleId, $dayType, $now, $now]);
        } catch (PDOException $e) {
            if ($this->isDuplicate($e)) {
                return false;
            }
            throw $e;
        }
        $planId = (int) $pdo->lastInsertId();

        if ($minutes !== []) {
            $values = [];
            $params = [];
            foreach ($minutes as $minute) {
                $values[] = '(?, ?, NULL, ?, ?)';
                $params[] = $planId;
                $params[] = (int) $minute;
                $params[] = $now;
                $params[] = $now;
            }
            $sql = 'INSERT INTO slots (plan_id, minute_of_day, checked_at, created_at, updated_at) VALUES '
                . implode(', ', $values);
            $pdo->prepare($sql)->execute($params);
        }

        return true;
    }

    private function isDuplicate(PDOException $e): bool
    {
        return ((int) ($e->errorInfo[1] ?? 0)) === 1062;
    }

    /**
     * 幂等键加上用户维度：两个成员碰巧用了同一个 request_id 时，
     * 不会被误判成「对方已经提交过」而悄悄返回别人的结果。
     */
    private function scopeRequestId(string $requestId): string
    {
        $userId = \App\Core\Auth::userId();
        if ($userId === null) {
            return $requestId; // 命令行补齐之类的场景没有登录用户
        }
        return substr(hash('sha256', $userId . '|' . $requestId), 0, 64);
    }

    /** 给页面用的例外摘要（不含配置细节，避免把整份规则塞进每一行）。 */
    private function overrideBrief(int $accountId, string $date): ?array
    {
        $override = $this->calendar->resolve($accountId, $date);
        if ($override === null) {
            return null;
        }
        return [
            'id' => $override['id'],
            'account_id' => $override['account_id'],
            'type' => $override['type'],
            'type_label' => $override['type_label'],
            'note' => $override['note'],
        ];
    }

    // ------------------------------------------------------------------
    // 读取
    // ------------------------------------------------------------------

    /**
     * @param int|null $tagId 只看某个标签下的账号；统计条（时间格 / 已完成 / 完成率）也只算筛选结果
     */
    /**
     * 这份排期是不是「按旧规则生成」的。
     *
     * 比的是规则内容（摘要），不是规则编号：把规则原样点一次保存，系统会新存一版、编号跟着变，
     * 按编号比就会把没变的排期全标成过时。绑定的那版规则已经被删掉时没法比内容，才退回按编号判断。
     */
    private function isRuleStale(?int $boundRuleId, ?array $boundConfig, ?array $rule, ?string $currentText): bool
    {
        if ($boundRuleId === null || $rule === null) {
            return false;
        }
        if ($boundConfig !== null) {
            return TimeGen::describe($boundConfig) !== (string) $currentText;
        }
        return (int) $rule['id'] !== $boundRuleId;
    }

    public function getDay(string $date, ?int $tagId = null, ?int $accountId = null): array
    {
        if (!Clock::isValidDate($date)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        $pdo = Db::pdo();
        $today = Clock::today();
        $nowMinute = Clock::nowMinute();

        $tagService = new TagService();
        $allTags = $tagService->listAll();
        $tagsByAccount = $tagService->tagsByAccount();
        $filterTag = null;
        $accounts = Repo::accounts(false);
        if ($tagId !== null && $tagId > 0) {
            foreach ($allTags as $tag) {
                if ($tag['id'] === $tagId) {
                    $filterTag = ['id' => $tag['id'], 'name' => $tag['name']];
                    break;
                }
            }
            $allowed = $tagService->accountIdsForTag($tagId);
            $accounts = array_values(array_filter(
                $accounts,
                static fn (array $account): bool => isset($allowed[(int) $account['id']])
            ));
        }
        if ($accountId !== null && $accountId > 0) {
            Repo::requireAccount($accountId);
            $accounts = array_values(array_filter(
                $accounts,
                static fn (array $account): bool => (int) $account['id'] === $accountId
            ));
        }
        $plans = [];
        $planIds = [];
        $stmt = $pdo->prepare('SELECT id, account_id, plan_date, rule_id, day_type, version FROM day_plans WHERE plan_date = ?');
        $stmt->execute([$date]);
        foreach ($stmt->fetchAll() as $row) {
            $plans[(int) $row['account_id']] = $row;
            $planIds[] = (int) $row['id'];
        }

        // 排期绑定的规则快照：摘要要说「这份排期实际依据的规则」，不能拿当前规则顶替
        $boundConfigs = [];
        $boundIds = [];
        foreach ($plans as $row) {
            if ($row['rule_id'] !== null) {
                $boundIds[(int) $row['rule_id']] = true;
            }
        }
        if ($boundIds !== []) {
            $place = implode(',', array_fill(0, count($boundIds), '?'));
            $boundStmt = $pdo->prepare("SELECT id, config_json FROM rules WHERE id IN ({$place})");
            $boundStmt->execute(array_keys($boundIds));
            foreach ($boundStmt->fetchAll() as $row) {
                $boundConfigs[(int) $row['id']] = Repo::decodeJson($row['config_json']);
            }
        }

        $slotsByPlan = [];
        if ($planIds !== []) {
            $place = implode(',', array_fill(0, count($planIds), '?'));
            $slotStmt = $pdo->prepare(
                "SELECT id, plan_id, minute_of_day, checked_at FROM slots
                 WHERE plan_id IN ({$place}) ORDER BY minute_of_day ASC, id ASC"
            );
            $slotStmt->execute($planIds);
            foreach ($slotStmt->fetchAll() as $row) {
                $slotsByPlan[(int) $row['plan_id']][] = $row;
            }
        }

        // 内容槽：一次取全，别让每个格子各查一次
        $contentsBySlot = [];
        if ($planIds !== []) {
            $allSlotIds = [];
            foreach ($slotsByPlan as $rows) {
                foreach ($rows as $row) {
                    $allSlotIds[] = (int) $row['id'];
                }
            }
            try {
                $contentsBySlot = (new ContentService())->forSlots($allSlotIds);
            } catch (\Throwable $e) {
                // 内容是可选增强：内容表没建好也绝不能把今日排期页拖垮
                $contentsBySlot = [];
            }
        }

        // 发布助手：每个格子有没有「已经跳转过」，以及各平台的后台地址。
        // 表或列没建好时安静降级：排期页照常显示，只是不带这两个字段。
        $publishBySlot = [];
        $backendUrls = [];
        try {
            $publishService = new PublishService();
            $slotIdsForPublish = [];
            foreach ($slotsByPlan as $rows) {
                foreach ($rows as $row) {
                    $slotIdsForPublish[] = (int) $row['id'];
                }
            }
            $publishBySlot = $publishService->forSlots($slotIdsForPublish);
            $backendUrls = $publishService->backendUrls();
        } catch (\Throwable $e) {
            $publishBySlot = [];
            $backendUrls = [];
        }

        $rulesByAccount = Repo::rulesOverlapping($date, $date);

        $groups = [];
        $groupIndex = [];
        $totalAll = 0;
        $doneAll = 0;
        $accountsWithPlan = 0;
        $accountsDone = 0;
        $accountsPending = 0;
        $restCount = 0;
        $accountsListed = 0;

        foreach ($accounts as $account) {
            $accountId = (int) $account['id'];
            $plan = $plans[$accountId] ?? null;
            if ($account['status'] === 'archived' && $plan === null) {
                continue;
            }
            $accountsListed++;

            $slots = [];
            $done = 0;
            $total = 0;
            $nextFound = false;
            if ($plan !== null) {
                foreach ($slotsByPlan[(int) $plan['id']] ?? [] as $slot) {
                    $minute = (int) $slot['minute_of_day'];
                    $checked = $slot['checked_at'] !== null;
                    $isNext = false;
                    if (!$checked && !$nextFound) {
                        $isNext = true;
                        $nextFound = true;
                    }
                    $measured = Punctuality::measure($date, $minute, $slot['checked_at']);
                    $slots[] = [
                        'id' => (int) $slot['id'],
                        'minute' => $minute,
                        'time' => Clock::minuteToTime($minute),
                        'checked' => $checked,
                        'checked_at' => Clock::toBeijing($slot['checked_at']),
                        'past' => !$checked && $date === $today && $minute < $nowMinute,
                        'next' => $isNext,
                        // 勾了不等于按时发了：把偏差直接标在格子上
                        'delay_minutes' => $measured !== null ? $measured['delay'] : null,
                        'delay_level' => $measured !== null ? $measured['level'] : null,
                        'delay_label' => $measured !== null ? Punctuality::label($measured['level'], $measured['delay']) : null,
                        // 发什么：内容槽与勾选互不影响，没有内容就是 null
                        'content' => $contentsBySlot[(int) $slot['id']] ?? null,
                        // 发布助手有没有被打开过（打开过几次、最后一次什么时候）
                        'publish' => $publishBySlot[(int) $slot['id']] ?? null,
                    ];
                    $total++;
                    if ($checked) {
                        $done++;
                    }
                }
            }

            $hasPlan = $plan !== null && $plan['day_type'] === 'normal' && $total > 0;
            $isRest = $plan !== null && $plan['day_type'] === 'rest';
            if ($isRest) {
                $restCount++;
            }
            if ($hasPlan) {
                $accountsWithPlan++;
                $totalAll += $total;
                $doneAll += $done;
                if ($done === $total) {
                    $accountsDone++;
                } else {
                    $accountsPending++;
                }
            }

            $rule = Repo::ruleForDate($accountId, $date, $rulesByAccount);
            $boundRuleId = $plan !== null && $plan['rule_id'] !== null ? (int) $plan['rule_id'] : null;
            $boundConfig = $boundRuleId !== null ? ($boundConfigs[$boundRuleId] ?? null) : null;
            // 排期绑了规则就按绑定的那版写摘要；手动排的（没绑规则）才回退到当前规则
            $summaryConfig = $boundConfig ?? ($rule !== null ? ($rule['config'] ?? null) : null);
            $currentText = $rule !== null ? TimeGen::describe($rule['config'] ?? []) : null;
            $summaryText = is_array($summaryConfig) ? TimeGen::describe($summaryConfig) : null;
            $ruleStale = $this->isRuleStale($boundRuleId, $boundConfig, $rule, $currentText);
            $entry = [
                'account_id' => $accountId,
                'name' => $account['name'],
                'memo' => $account['memo'],
                'status' => $account['status'],
                'platform_id' => (int) $account['platform_id'],
                'platform_name' => $account['platform_name'],
                // 发布助手的「去后台」按钮用；平台没配就是 null
                'backend_url' => $backendUrls[(int) $account['platform_id']] ?? null,
                'plan_id' => $plan !== null ? (int) $plan['id'] : null,
                'version' => $plan !== null ? (int) $plan['version'] : null,
                'day_type' => $plan !== null ? $plan['day_type'] : null,
                'rule_id' => $boundRuleId,
                'rule_summary' => $summaryText,
                'rule_current_summary' => $currentText,
                // 这份排期依据的规则已经不是当前规则了（改过规则但排期被勾选/改过，系统不会自动重排）
                'rule_stale' => $ruleStale,
                'slots' => $slots,
                'done' => $done,
                'total' => $total,
                'has_plan' => $hasPlan,
                'rest' => $isRest,
                'row_done' => $hasPlan && $done === $total,
                'overdue' => $hasPlan && $date < $today && $done < $total,
                'can_rest' => $done === 0,
                'can_copy_yesterday' => false,
                // 这一天的特殊日历（节假日停更 / 大促加更 / 自定义当天），没有就是 null
                'override' => $this->overrideBrief($accountId, $date),
                'tags' => $tagsByAccount[$accountId] ?? [],
            ];

            $platformId = (int) $account['platform_id'];
            if (!isset($groupIndex[$platformId])) {
                $groupIndex[$platformId] = count($groups);
                $groups[] = [
                    'platform_id' => $platformId,
                    'platform_name' => $account['platform_name'],
                    'accounts' => [],
                ];
            }
            $groups[$groupIndex[$platformId]]['accounts'][] = $entry;
        }

        // 昨天是否有排期：用于"复制昨日"按钮是否可用
        $yesterday = Clock::addDays($date, -1);
        $yStmt = $pdo->prepare(
            'SELECT dp.account_id, COUNT(s.id) AS total
             FROM day_plans dp JOIN slots s ON s.plan_id = dp.id
             WHERE dp.plan_date = ? AND dp.day_type = ?
             GROUP BY dp.account_id'
        );
        $yStmt->execute([$yesterday, 'normal']);
        $yesterdayHas = [];
        foreach ($yStmt->fetchAll() as $row) {
            if ((int) $row['total'] > 0) {
                $yesterdayHas[(int) $row['account_id']] = true;
            }
        }
        foreach ($groups as &$group) {
            foreach ($group['accounts'] as &$entry) {
                $entry['can_copy_yesterday'] = isset($yesterdayHas[$entry['account_id']]);
            }
            unset($entry);
        }
        unset($group);

        return [
            'date' => $date,
            'weekday' => Clock::weekday($date),
            'weekday_label' => Clock::weekdayLabel(Clock::weekday($date)),
            'is_today' => $date === $today,
            'is_past' => $date < $today,
            'is_future' => $date > $today,
            'today' => $today,
            'now_minute' => $nowMinute,
            'now_time' => Clock::minuteToTime($nowMinute),
            'empty_workspace' => $accountsListed === 0,
            // 当天的全局例外（账号级的在各自行里）
            'overrides' => $this->calendar->listFor($date, $date),
            // 标签：筛选器用；成员没有 /api/tags 权限，也能从这里拿到
            'tags' => $allTags,
            'filter_tag' => $filterTag,
            'stats' => [
                'accounts' => $accountsWithPlan,
                'accounts_listed' => $accountsListed,
                'total' => $totalAll,
                'done' => $doneAll,
                'rate' => Repo::rate($doneAll, $totalAll),
                'accounts_done' => $accountsDone,
                'accounts_pending' => $accountsPending,
                'rest' => $restCount,
                'has_plan' => $totalAll > 0,
            ],
            'groups' => $groups,
            'last_operation' => $this->lastUndoableOperation($date),
        ];
    }

    /** 当天最近一次可撤销的勾选操作（必须是所属计划的最新操作）。 */
    private function lastUndoableOperation(string $date): ?array
    {
        $stmt = Db::pdo()->prepare(
            "SELECT o.id, o.plan_id, o.op_type, o.version_after, dp.account_id, dp.version AS plan_version
             FROM operations o
             JOIN day_plans dp ON dp.id = o.plan_id
             WHERE dp.plan_date = ?
               AND o.op_type IN ('slot_toggle', 'row_complete')
               AND o.id = (SELECT MAX(o2.id) FROM operations o2 WHERE o2.plan_id = o.plan_id)
             ORDER BY o.id DESC
             LIMIT 1"
        );
        $stmt->execute([$date]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $undoable = (int) $row['version_after'] === (int) $row['plan_version'];
        return [
            'id' => (int) $row['id'],
            'plan_id' => (int) $row['plan_id'],
            'account_id' => (int) $row['account_id'],
            'type' => $row['op_type'],
            'undoable' => $undoable,
        ];
    }

    /**
     * @param int|null $tagId 只看某个标签下的账号
     */
    public function getWeek(string $start, ?int $tagId = null): array
    {
        if (!Clock::isValidDate($start)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        $pdo = Db::pdo();
        $monday = Clock::mondayOf($start);
        $end = Clock::addDays($monday, 6);
        $today = Clock::today();

        $tagService = new TagService();
        $allTags = $tagService->listAll();
        $tagsByAccount = $tagService->tagsByAccount();
        $filterTag = null;
        $accounts = Repo::accounts(false);
        if ($tagId !== null && $tagId > 0) {
            foreach ($allTags as $tag) {
                if ($tag['id'] === $tagId) {
                    $filterTag = ['id' => $tag['id'], 'name' => $tag['name']];
                    break;
                }
            }
            $allowed = $tagService->accountIdsForTag($tagId);
            $accounts = array_values(array_filter(
                $accounts,
                static fn (array $account): bool => isset($allowed[(int) $account['id']])
            ));
        }
        $rows = [];
        $stmt = $pdo->prepare(
            'SELECT dp.id, dp.account_id, dp.plan_date, dp.rule_id, dp.day_type, dp.version,
                    COUNT(s.id) AS total,
                    COALESCE(SUM(CASE WHEN s.checked_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS done
             FROM day_plans dp
             LEFT JOIN slots s ON s.plan_id = dp.id
             WHERE dp.plan_date BETWEEN ? AND ?
             GROUP BY dp.id, dp.account_id, dp.plan_date, dp.rule_id, dp.day_type, dp.version'
        );
        $stmt->execute([$monday, $end]);
        foreach ($stmt->fetchAll() as $row) {
            $rows[(int) $row['account_id']][$row['plan_date']] = $row;
        }

        // 排期绑定的规则快照：周视图也得能看出「这份排期是按旧规则排的」，
        // 否则同一份数据在今日排期页有提醒、在日历页看不出来，两个页面说法不一致。
        $boundConfigs = [];
        $boundIds = [];
        foreach ($rows as $byDate) {
            foreach ($byDate as $row) {
                if ($row['rule_id'] !== null) {
                    $boundIds[(int) $row['rule_id']] = true;
                }
            }
        }
        if ($boundIds !== []) {
            $place = implode(',', array_fill(0, count($boundIds), '?'));
            $boundStmt = $pdo->prepare("SELECT id, config_json FROM rules WHERE id IN ({$place})");
            $boundStmt->execute(array_keys($boundIds));
            foreach ($boundStmt->fetchAll() as $row) {
                $boundConfigs[(int) $row['id']] = Repo::decodeJson($row['config_json']);
            }
        }
        $rulesByAccount = Repo::rulesOverlapping($monday, $end);

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = Clock::addDays($monday, $i);
            $weekday = Clock::weekday($d);
            $days[] = [
                'date' => $d,
                'weekday' => $weekday,
                'weekday_short' => ['一', '二', '三', '四', '五', '六', '日'][$weekday - 1],
                'day' => (int) substr($d, 8, 2),
                'is_today' => $d === $today,
                'is_past' => $d < $today,
            ];
        }

        $out = [];
        foreach ($accounts as $account) {
            $accountId = (int) $account['id'];
            $accountRows = $rows[$accountId] ?? [];
            if ($account['status'] === 'archived' && $accountRows === []) {
                continue;
            }
            $cells = [];
            foreach ($days as $day) {
                $row = $accountRows[$day['date']] ?? null;
                $total = $row !== null ? (int) $row['total'] : 0;
                $done = $row !== null ? (int) $row['done'] : 0;
                $rest = $row !== null && $row['day_type'] === 'rest';
                $boundRuleId = $row !== null && $row['rule_id'] !== null ? (int) $row['rule_id'] : null;
                $rule = Repo::ruleForDate($accountId, $day['date'], $rulesByAccount);
                $boundConfig = $boundRuleId !== null ? ($boundConfigs[$boundRuleId] ?? null) : null;
                $currentText = $rule !== null ? TimeGen::describe($rule['config'] ?? []) : null;
                $cells[] = [
                    'date' => $day['date'],
                    'plan_id' => $row !== null ? (int) $row['id'] : null,
                    'version' => $row !== null ? (int) $row['version'] : null,
                    'total' => $total,
                    'done' => $done,
                    'rest' => $rest,
                    'has_plan' => !$rest && $total > 0,
                    'overdue' => !$rest && $total > 0 && $done < $total && $day['date'] < $today,
                    'rule_id' => $boundRuleId,
                    'rule_summary' => is_array($boundConfig) ? TimeGen::describe($boundConfig) : null,
                    'rule_current_summary' => $currentText,
                    'rule_stale' => $this->isRuleStale($boundRuleId, $boundConfig, $rule, $currentText),
                ];
            }
            $out[] = [
                'account_id' => $accountId,
                'name' => $account['name'],
                'status' => $account['status'],
                'platform_id' => (int) $account['platform_id'],
                'platform_name' => $account['platform_name'],
                'tags' => $tagsByAccount[$accountId] ?? [],
                'days' => $cells,
            ];
        }

        return [
            'start' => $monday,
            'end' => $end,
            'today' => $today,
            'days' => $days,
            'accounts' => $out,
            'tags' => $allTags,
            'filter_tag' => $filterTag,
        ];
    }

    // ------------------------------------------------------------------
    // 预览
    // ------------------------------------------------------------------

    public function preview(array $payload): array
    {
        $operation = (string) ($payload['operation'] ?? 'rule');
        $date = $payload['date'] ?? Clock::today();
        if (!is_string($date) || !Clock::isValidDate($date)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        $items = $payload['accounts'] ?? null;
        if (!is_array($items) || $items === []) {
            throw ApiException::unprocessable('请选择至少一个账号');
        }

        switch ($operation) {
            case 'rule':
            case 'apply':
                return $this->previewGenerate($operation, $date, $items);
            case 'recompute':
                return $this->previewRecompute($date, $items);
            case 'rest':
                return $this->previewRest($date, $items, true);
            case 'unrest':
                return $this->previewRest($date, $items, false);
            case 'copy_yesterday':
                return $this->previewCopyYesterday($date, $items);
            case 'custom':
                return $this->previewCustom($date, $items);
            default:
                throw ApiException::unprocessable('不支持的预览类型：' . $operation);
        }
    }

    /**
     * 规则预览 / 应用到所选日期。
     * 已勾格始终保留：结果 = 新生成时间 ∪ 已勾时间。
     */
    private function previewGenerate(string $operation, string $date, array $items): array
    {
        $accounts = Repo::accounts(true);
        $accountMap = [];
        foreach ($accounts as $account) {
            $accountMap[(int) $account['id']] = $account;
        }
        $rulesByAccount = Repo::rulesOverlapping($date, $date);

        // 归一化传入的配置；结构错误按账号收集，不中断整体预览
        $pending = [];
        foreach ($items as $index => $item) {
            $accountId = isset($item['account_id']) && $item['account_id'] !== null && $item['account_id'] !== ''
                ? (int) $item['account_id']
                : null;
            $entry = [
                'account_id' => $accountId,
                'account' => $accountId !== null ? ($accountMap[$accountId] ?? null) : null,
                'config' => null,
                'errors' => [],
            ];
            if ($accountId !== null && $entry['account'] === null) {
                $entry['errors'][] = ['code' => 'account', 'message' => '账号不存在'];
            }
            try {
                $entry['config'] = TimeGen::normalizeConfig(
                    is_array($item['config'] ?? null) ? $item['config'] : [],
                    $this->rules->maxCount()
                );
            } catch (ApiException $e) {
                $entry['errors'][] = ['code' => 'config', 'message' => $e->getMessage(), 'details' => $e->details];
            }
            $pending[$index] = $entry;
        }

        // 错峰顺序：现有账号按固定顺序，待生效配置覆盖其规则；新账号排在最后
        $participants = [];
        foreach ($accounts as $account) {
            $accountId = (int) $account['id'];
            $config = null;
            foreach ($pending as $entry) {
                if ($entry['account_id'] === $accountId && $entry['config'] !== null) {
                    $config = $entry['config'];
                    break;
                }
            }
            if ($config === null) {
                $rule = Repo::ruleForDate($accountId, $date, $rulesByAccount);
                if ($rule === null) {
                    continue;
                }
                $config = $rule['config'] ?? [];
            }
            $override = $this->calendar->resolve($accountId, $date);
            $participants[] = [
                'account' => $account,
                'config' => $config,
                // 节假日停更的账号当天不占错峰序号
                'rest' => $override !== null && $override['type'] === CalendarService::TYPE_HOLIDAY,
            ];
        }
        $newIndex = -1;
        foreach ($pending as $index => $entry) {
            if ($entry['account_id'] === null && $entry['config'] !== null) {
                $pending[$index]['placeholder_id'] = $newIndex;
                $participants[] = [
                    'account' => ['id' => $newIndex, 'name' => '新账号'],
                    'config' => $entry['config'],
                    'rest' => false,
                ];
                $newIndex--;
            }
        }
        $shifts = $this->staggerShifts($participants);
        $shiftByIndex = [];
        foreach ($pending as $index => $entry) {
            if ($entry['account_id'] !== null) {
                $shiftByIndex[$index] = $shifts[$entry['account_id']] ?? 0;
            } else {
                $shiftByIndex[$index] = $shifts[$entry['placeholder_id'] ?? 0] ?? 0;
            }
        }

        $out = [];
        foreach ($pending as $index => $entry) {
            $item = $this->basePreviewItem($entry['account'], $date);
            if ($entry['errors'] !== []) {
                $item['errors'] = array_merge($item['errors'], $entry['errors']);
                $item['ok'] = false;
                $out[] = $item;
                continue;
            }

            // 星期规则与特殊日历都要在预览里体现，免得「预览一套、生成另一套」
            $accountId = $entry['account_id'];
            $override = $accountId !== null ? $this->calendar->resolve((int) $accountId, $date) : null;
            if ($override !== null) {
                $item['override'] = [
                    'type' => $override['type'],
                    'type_label' => $override['type_label'],
                    'note' => $override['note'],
                ];
            }
            if ($override !== null && $override['type'] === CalendarService::TYPE_HOLIDAY) {
                $item['shift'] = 0;
                $this->fillProposed($item, [], 'rest');
                $out[] = $item;
                continue;
            }

            $config = TimeGen::forDate($entry['config'], $date);
            if ($override !== null) {
                $applied = $this->calendar->applyTo($config, $override);
                $config = $applied['config'];
                if ($applied['error'] !== null) {
                    $item['errors'][] = ['code' => 'override', 'message' => $applied['error']];
                    $item['ok'] = false;
                    $out[] = $item;
                    continue;
                }
            }

            $result = TimeGen::generate($config, $shiftByIndex[$index] ?? 0);
            if (!$result->ok()) {
                $item['errors'] = array_merge($item['errors'], $result->errors);
                $item['ok'] = false;
                $out[] = $item;
                continue;
            }
            $item['shift'] = $shiftByIndex[$index] ?? 0;
            $this->fillProposed($item, $result->minutes, 'normal');
            $out[] = $item;
        }

        return [
            'operation' => $operation,
            'date' => $date,
            'ok' => $this->allOk($out),
            'items' => $out,
        ];
    }

    /** 从现在开始重排：仅今天，保留已勾格，剩余数量重新均分。 */
    private function previewRecompute(string $date, array $items): array
    {
        $today = Clock::today();
        if ($date !== $today) {
            throw ApiException::unprocessable('重算时间只能在今天进行');
        }
        $nowCeil = Clock::ceilMinute();
        $rulesByAccount = Repo::rulesOverlapping($date, $date);

        $out = [];
        foreach ($items as $item) {
            $accountId = (int) ($item['account_id'] ?? 0);
            $account = Repo::accountById($accountId);
            if ($account === null) {
                throw ApiException::notFound('账号不存在');
            }
            $entry = $this->basePreviewItem($account, $date);
            $plan = Repo::planFor($accountId, $date);
            if ($plan === null || $plan['day_type'] === 'rest') {
                $entry['errors'][] = ['code' => 'no_plan', 'message' => '今天没有可重排的排期'];
                $entry['ok'] = false;
                $out[] = $entry;
                continue;
            }
            $slots = Repo::slotsOf((int) $plan['id']);
            $checked = [];
            $unchecked = 0;
            foreach ($slots as $slot) {
                if ($slot['checked_at'] !== null) {
                    $checked[] = (int) $slot['minute_of_day'];
                } else {
                    $unchecked++;
                }
            }
            if ($unchecked === 0) {
                $entry['errors'][] = ['code' => 'nothing', 'message' => '今天已全部勾选，无需重排'];
                $entry['ok'] = false;
                $out[] = $entry;
                continue;
            }

            $rule = Repo::ruleForDate($accountId, $date, $rulesByAccount);
            $config = $rule['config'] ?? [];
            $originalStart = (int) ($config['start'] ?? 0);
            $end = (int) ($config['end'] ?? 1439);
            $start = max($nowCeil, $originalStart);
            $entry['recompute'] = [
                'now' => Clock::minuteToTime($nowCeil),
                'start' => Clock::minuteToTime($start),
                'end' => Clock::minuteToTime($end),
                'remaining' => $unchecked,
            ];

            $result = TimeGen::recompute($checked, $unchecked, $start, $end);
            if (!$result->ok()) {
                $entry['errors'] = array_merge($entry['errors'], $result->errors);
                $entry['ok'] = false;
                $out[] = $entry;
                continue;
            }
            $this->fillProposed($entry, $result->minutes, 'normal');
            $out[] = $entry;
        }

        return [
            'operation' => 'recompute',
            'date' => $date,
            'ok' => $this->allOk($out),
            'items' => $out,
        ];
    }

    /** 当日不排 / 撤销休息。 */
    private function previewRest(string $date, array $items, bool $rest): array
    {
        $rulesByAccount = Repo::rulesOverlapping($date, $date);
        $accounts = Repo::accounts(true);
        $accountMap = [];
        foreach ($accounts as $account) {
            $accountMap[(int) $account['id']] = $account;
        }

        $out = [];
        foreach ($items as $item) {
            $accountId = (int) ($item['account_id'] ?? 0);
            $account = $accountMap[$accountId] ?? null;
            if ($account === null) {
                throw ApiException::notFound('账号不存在');
            }
            $entry = $this->basePreviewItem($account, $date);
            $plan = Repo::planFor($accountId, $date);

            if ($rest) {
                if ($entry['checked_count'] > 0) {
                    $entry['errors'][] = [
                        'code' => 'checked',
                        'message' => '该日期已有勾选，不能设为休息日',
                        'suggestion' => '请先取消勾选，或选择其他日期',
                    ];
                    $entry['ok'] = false;
                    $out[] = $entry;
                    continue;
                }
                $this->fillProposed($entry, [], 'rest');
                $out[] = $entry;
                continue;
            }

            if ($plan !== null && $plan['day_type'] !== 'rest') {
                $entry['errors'][] = ['code' => 'not_rest', 'message' => '该日期不是休息日'];
                $entry['ok'] = false;
                $out[] = $entry;
                continue;
            }

            $rule = Repo::ruleForDate($accountId, $date, $rulesByAccount);
            if ($rule === null) {
                $entry['errors'][] = [
                    'code' => 'no_rule',
                    'message' => '该日期没有生效的时间规则，无法重新生成',
                    'suggestion' => '请先在账号管理中恢复账号或调整生效日期',
                ];
                $entry['ok'] = false;
                $out[] = $entry;
                continue;
            }
            $participants = [];
            foreach ($accounts as $acc) {
                $id = (int) $acc['id'];
                $r = Repo::ruleForDate($id, $date, $rulesByAccount);
                if ($r === null) {
                    continue;
                }
                $participants[] = ['account' => $acc, 'config' => $r['config'] ?? []];
            }
            $shifts = $this->staggerShifts($participants);
            $result = TimeGen::generate($rule['config'] ?? [], $shifts[$accountId] ?? 0);
            if (!$result->ok()) {
                $entry['errors'] = array_merge($entry['errors'], $result->errors);
                $entry['ok'] = false;
                $out[] = $entry;
                continue;
            }
            $this->fillProposed($entry, $result->minutes, 'normal');
            $out[] = $entry;
        }

        return [
            'operation' => $rest ? 'rest' : 'unrest',
            'date' => $date,
            'ok' => $this->allOk($out),
            'items' => $out,
        ];
    }

    /** 复制昨日：只复制同一账号昨天的时间，替换未勾格。 */
    private function previewCopyYesterday(string $date, array $items): array
    {
        $yesterday = Clock::addDays($date, -1);
        $out = [];

        foreach ($items as $item) {
            $accountId = (int) ($item['account_id'] ?? 0);
            $account = Repo::accountById($accountId);
            if ($account === null) {
                throw ApiException::notFound('账号不存在');
            }
            $entry = $this->basePreviewItem($account, $date);
            $yPlan = Repo::planFor($accountId, $yesterday);
            $yMinutes = [];
            if ($yPlan !== null && $yPlan['day_type'] === 'normal') {
                foreach (Repo::slotsOf((int) $yPlan['id']) as $slot) {
                    $yMinutes[] = (int) $slot['minute_of_day'];
                }
            }
            if ($yMinutes === []) {
                $entry['errors'][] = [
                    'code' => 'no_yesterday',
                    'message' => '昨天（' . $yesterday . '）没有排期，无法复制',
                    'suggestion' => '请选择其他日期或手动生成',
                ];
                $entry['ok'] = false;
                $out[] = $entry;
                continue;
            }
            $entry['yesterday'] = ['date' => $yesterday, 'minutes' => $yMinutes, 'times' => Repo::times($yMinutes)];
            $this->fillProposed($entry, $yMinutes, 'normal');
            $out[] = $entry;
        }

        return [
            'operation' => 'copy_yesterday',
            'date' => $date,
            'ok' => $this->allOk($out),
            'items' => $out,
        ];
    }

    /**
     * 自定义时间：直接给出每个账号当天要用的时间点。
     * 已勾格同样保留；休息日会被改回正常排期。
     * 时间支持分钟数（0..1439）或 "HH:MM" 字符串。
     */
    private function previewCustom(string $date, array $items): array
    {
        $accounts = Repo::accounts(true);
        $accountMap = [];
        foreach ($accounts as $account) {
            $accountMap[(int) $account['id']] = $account;
        }
        $maxCount = $this->rules->maxCount();

        $out = [];
        foreach ($items as $item) {
            $accountId = (int) ($item['account_id'] ?? 0);
            $account = $accountMap[$accountId] ?? null;
            $entry = $this->basePreviewItem($account, $date);
            if ($account === null) {
                $entry['errors'][] = ['code' => 'account', 'message' => '账号不存在'];
                $entry['ok'] = false;
                $out[] = $entry;
                continue;
            }

            $raw = $item['minutes'] ?? $item['times'] ?? [];
            if (!is_array($raw)) {
                $raw = [$raw];
            }
            $minutes = [];
            $seen = [];
            $failed = false;
            foreach (array_values($raw) as $index => $value) {
                $minute = null;
                if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                    $candidate = (int) $value;
                    if ($candidate >= 0 && $candidate <= 1439) {
                        $minute = $candidate;
                    }
                } elseif (is_string($value)) {
                    $minute = Clock::timeToMinute($value);
                }
                if ($minute === null) {
                    $entry['errors'][] = [
                        'code' => 'time',
                        'message' => '第 ' . ($index + 1) . ' 个时间格式不正确（应为 HH:MM）',
                    ];
                    $failed = true;
                    continue;
                }
                if (isset($seen[$minute])) {
                    $entry['errors'][] = [
                        'code' => 'duplicate',
                        'message' => '时间 ' . Clock::minuteToTime($minute) . ' 重复',
                    ];
                    $failed = true;
                    continue;
                }
                $seen[$minute] = true;
                $minutes[] = $minute;
            }
            if ($failed) {
                $entry['ok'] = false;
                $out[] = $entry;
                continue;
            }
            if ($minutes === []) {
                $entry['errors'][] = ['code' => 'empty', 'message' => '请至少选择一个时间'];
                $entry['ok'] = false;
                $out[] = $entry;
                continue;
            }
            if (count($minutes) > $maxCount) {
                $entry['errors'][] = [
                    'code' => 'too_many',
                    'message' => "每天最多排 {$maxCount} 条，请减少时间点",
                    'suggestion' => '可以删除部分时间，或改用规则生成',
                ];
                $entry['ok'] = false;
                $out[] = $entry;
                continue;
            }

            sort($minutes);
            $this->fillProposed($entry, $minutes, 'normal');
            $out[] = $entry;
        }

        return [
            'operation' => 'custom',
            'date' => $date,
            'ok' => $this->allOk($out),
            'items' => $out,
        ];
    }

    private function basePreviewItem(?array $account, string $date): array
    {
        $entry = [
            'account_id' => $account !== null ? (int) $account['id'] : null,
            'account_name' => $account !== null ? $account['name'] : '新账号',
            'platform_name' => $account !== null ? $account['platform_name'] : null,
            'plan_id' => null,
            'version' => null,
            'day_type' => null,
            'current' => ['minutes' => [], 'times' => [], 'checked' => []],
            'checked_count' => 0,
            'proposed' => ['minutes' => [], 'times' => [], 'day_type' => 'normal'],
            'diff' => ['added' => [], 'removed' => [], 'kept_checked' => []],
            'errors' => [],
            'ok' => true,
        ];
        if ($account === null) {
            return $entry;
        }
        $plan = Repo::planFor((int) $account['id'], $date);
        if ($plan === null) {
            return $entry;
        }
        $minutes = [];
        $checked = [];
        foreach (Repo::slotsOf((int) $plan['id']) as $slot) {
            $m = (int) $slot['minute_of_day'];
            $minutes[] = $m;
            if ($slot['checked_at'] !== null) {
                $checked[] = $m;
            }
        }
        sort($minutes);
        sort($checked);
        $entry['plan_id'] = (int) $plan['id'];
        $entry['version'] = (int) $plan['version'];
        $entry['day_type'] = $plan['day_type'];
        $entry['current'] = ['minutes' => $minutes, 'times' => Repo::times($minutes), 'checked' => $checked];
        $entry['checked_count'] = count($checked);
        return $entry;
    }

    /** 填充建议结果：已勾格始终保留。 */
    private function fillProposed(array &$entry, array $generated, string $dayType): void
    {
        $checked = $entry['current']['checked'] ?? [];
        if ($dayType === 'rest') {
            $proposed = [];
        } else {
            $proposed = array_values(array_unique(array_merge($generated, $checked)));
            sort($proposed);
        }
        $current = $entry['current']['minutes'] ?? [];
        $added = array_values(array_diff($proposed, $current));
        $removed = array_values(array_diff($current, $proposed));
        sort($added);
        sort($removed);

        $entry['proposed'] = [
            'minutes' => $proposed,
            'times' => Repo::times($proposed),
            'day_type' => $dayType,
        ];
        $entry['diff'] = [
            'added' => $added,
            'removed' => $removed,
            'kept_checked' => $checked,
        ];
    }

    private function allOk(array $items): bool
    {
        foreach ($items as $item) {
            if (empty($item['ok'])) {
                return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------------
    // 保存
    // ------------------------------------------------------------------

    /**
     * 提交已确认的时间列表。服务端复验后原样保存，批量冲突整批回滚。
     */
    public function apply(array $payload): array
    {
        $requestId = $payload['request_id'] ?? null;
        if (!is_string($requestId) || !preg_match('/^[A-Za-z0-9_.:-]{8,96}$/', $requestId)) {
            throw ApiException::unprocessable('缺少或格式不正确的请求标识 request_id');
        }
        $operation = (string) ($payload['operation'] ?? 'apply');
        $allowed = ['apply', 'rule', 'recompute', 'rest', 'unrest', 'copy_yesterday', 'custom'];
        if (!in_array($operation, $allowed, true)) {
            throw ApiException::unprocessable('不支持的保存类型：' . $operation);
        }
        $date = $payload['date'] ?? null;
        if (!is_string($date) || !Clock::isValidDate($date)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        // 历史只读：过去的日期不能再排期，写进去会污染完成率、漏发统计和 AI 记忆
        if ($date < Clock::today()) {
            throw ApiException::unprocessable('过去的日期不能再排期，历史只能查看和补勾');
        }
        $items = $payload['items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw ApiException::unprocessable('请提交至少一个账号的时间列表');
        }

        // 归一化并计算幂等参数
        $normalized = [];
        foreach ($items as $raw) {
            if (!is_array($raw)) {
                throw ApiException::unprocessable('提交项格式不正确');
            }
            $accountId = (int) ($raw['account_id'] ?? 0);
            if ($accountId <= 0) {
                throw ApiException::unprocessable('提交项缺少账号');
            }
            $minutes = $raw['minutes'] ?? [];
            if (!is_array($minutes)) {
                throw ApiException::unprocessable('时间列表格式不正确');
            }
            $clean = [];
            foreach ($minutes as $m) {
                if (!is_numeric($m) || (int) $m != $m || (int) $m < 0 || (int) $m > 1439) {
                    throw ApiException::unprocessable('时间必须是 0 至 1439 之间的分钟数');
                }
                $clean[] = (int) $m;
            }
            if (count(array_unique($clean)) !== count($clean)) {
                throw ApiException::unprocessable('同一账号同一天不能出现重复分钟');
            }
            sort($clean);

            $version = $raw['version'] ?? null;
            if ($version !== null && $version !== '') {
                if (!is_numeric($version) || (int) $version != $version || (int) $version < 1) {
                    throw ApiException::unprocessable('版本号格式不正确');
                }
                $version = (int) $version;
            } else {
                $version = null;
            }

            $dayType = (string) ($raw['day_type'] ?? 'normal');
            if (!in_array($dayType, ['normal', 'rest'], true)) {
                throw ApiException::unprocessable('日期类型不正确');
            }

            $normalized[] = [
                'account_id' => $accountId,
                'version' => $version,
                'minutes' => $clean,
                'day_type' => $dayType,
                'key' => $this->scopeRequestId($requestId) . ':' . $accountId,
                'params_hash' => hash('sha256', Repo::encodeJson([
                    'operation' => $operation,
                    'date' => $date,
                    'account_id' => $accountId,
                    'version' => $version,
                    'minutes' => $clean,
                    'day_type' => $dayType,
                ])),
            ];
        }

        $pdo = Db::pdo();

        // 批次重试：已成功的操作直接返回原结果
        $keys = array_column($normalized, 'key');
        $place = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $pdo->prepare("SELECT request_id, params_hash, result_json FROM operations WHERE request_id IN ({$place})");
        $stmt->execute($keys);
        $found = [];
        foreach ($stmt->fetchAll() as $row) {
            $found[$row['request_id']] = $row;
        }
        if ($found !== []) {
            if (count($found) !== count($normalized)) {
                throw ApiException::conflict('同一批次标识已用于其他保存，请重新发起');
            }
            $results = [];
            foreach ($normalized as $item) {
                $row = $found[$item['key']] ?? null;
                if ($row === null || !hash_equals($row['params_hash'], $item['params_hash'])) {
                    throw ApiException::conflict('同一请求标识携带了不同参数，已拒绝');
                }
                $results[] = Repo::decodeJson($row['result_json']) ?: [];
            }
            return ['ok' => true, 'replayed' => true, 'date' => $date, 'items' => $results];
        }

        $result = Db::tx(function () use ($normalized, $operation, $date, $requestId): array {
            $pdo = Db::pdo();
            $rulesByAccount = Repo::rulesOverlapping($date, $date);

            // 先确认账号存在，并按计划 ID 升序加锁
            $locks = [];
            foreach ($normalized as $index => $item) {
                $account = Repo::requireAccount($item['account_id']);
                $plan = Repo::planFor($item['account_id'], $date);
                $locks[$index] = ['account' => $account, 'plan' => $plan];
            }
            $order = [];
            foreach ($locks as $index => $lock) {
                $order[$index] = $lock['plan'] !== null ? (int) $lock['plan']['id'] : PHP_INT_MAX;
            }
            asort($order);

            foreach ($order as $index => $_) {
                $lock = &$locks[$index];
                if ($lock['plan'] !== null) {
                    $fresh = Repo::planById((int) $lock['plan']['id'], true);
                    if ($fresh === null) {
                        throw ApiException::conflict('排期已被其他设备删除，请刷新后重试');
                    }
                    $lock['plan'] = $fresh;
                }
                unset($lock);
            }

            $results = [];
            foreach ($order as $index => $_) {
                $item = $normalized[$index];
                $lock = $locks[$index];
                $results[] = $this->applyOne($item, $lock, $operation, $date, $rulesByAccount);
            }

            return ['ok' => true, 'replayed' => false, 'date' => $date, 'items' => $results];
        });

        // 排期结构变了，当天提醒和本周周报得重新生成
        Repo::invalidateAi($date);

        // 事务已经提交，这里才通知外部系统；发失败也不会影响保存结果
        if (empty($result['replayed'])) {
            $this->emitWebhook('plan.changed', [
                'date' => $date,
                'operation' => $operation,
                'items' => $result['items'],
            ]);
        }

        return $result;
    }

    /** Webhook 事件出口：任何异常都吞掉，绝不影响排期保存。 */
    private function emitWebhook(string $event, array $data): void
    {
        try {
            (new WebhookService())->emit($event, $data);
        } catch (\Throwable $e) {
            // WebhookService 自己也会兜底，这里再保险一层
        }
    }

    private function applyOne(array $item, array $lock, string $operation, string $date, array $rulesByAccount): array
    {
        $pdo = Db::pdo();
        $now = Clock::utcNow();
        $account = $lock['account'];
        $accountId = (int) $account['id'];
        $plan = $lock['plan'];

        if ($plan === null) {
            if ($item['version'] !== null) {
                throw ApiException::conflict('排期不存在或已被删除，请刷新后重试', ['account_id' => $accountId]);
            }
            $rule = Repo::ruleForDate($accountId, $date, $rulesByAccount);
            $stmt = $pdo->prepare(
                'INSERT INTO day_plans (account_id, plan_date, rule_id, day_type, version, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 1, ?, ?)'
            );
            try {
                $stmt->execute([$accountId, $date, $rule !== null ? (int) $rule['id'] : null, 'normal', $now, $now]);
            } catch (\PDOException $e) {
                if ($this->isDuplicate($e)) {
                    throw ApiException::conflict('排期已被其他设备创建，请刷新后重试', ['account_id' => $accountId]);
                }
                throw $e;
            }
            $planId = (int) $pdo->lastInsertId();
            $plan = ['id' => $planId, 'version' => 1, 'day_type' => 'normal', 'account_id' => $accountId, 'plan_date' => $date];
            $existed = false;
        } else {
            $planId = (int) $plan['id'];
            if ($item['version'] === null || (int) $plan['version'] !== $item['version']) {
                throw ApiException::conflict(
                    '「' . $account['name'] . '」的排期已被其他设备改动',
                    ['account_id' => $accountId, 'plan_id' => $planId, 'version' => (int) $plan['version'], 'state' => $this->planState($planId)]
                );
            }
            $existed = true;
        }

        $currentSlots = Repo::slotsOf($planId, true);
        $before = [];
        $checkedMinutes = [];
        foreach ($currentSlots as $slot) {
            $minute = (int) $slot['minute_of_day'];
            $before[$minute] = ['id' => (int) $slot['id'], 'checked_at' => $slot['checked_at']];
            if ($slot['checked_at'] !== null) {
                $checkedMinutes[] = $minute;
            }
        }

        if ($item['day_type'] === 'rest') {
            if ($checkedMinutes !== []) {
                throw ApiException::unprocessable(
                    '「' . $account['name'] . '」在 ' . $date . ' 已有勾选，不能设为休息日',
                    ['account_id' => $accountId, 'conflicts' => Repo::times($checkedMinutes)]
                );
            }
            $target = [];
        } else {
            $missing = array_values(array_diff($checkedMinutes, $item['minutes']));
            if ($missing !== []) {
                throw ApiException::unprocessable(
                    '「' . $account['name'] . '」的已勾格不能被覆盖：' . implode('、', Repo::times($missing)),
                    ['account_id' => $accountId, 'conflicts' => $missing]
                );
            }
            $target = $item['minutes'];
        }

        // 删除未被勾选且不在目标列表中的格
        $deleteIds = [];
        foreach ($before as $minute => $info) {
            if (!in_array($minute, $target, true) && $info['checked_at'] === null) {
                $deleteIds[] = $info['id'];
            }
        }
        if ($deleteIds !== []) {
            $place = implode(',', array_fill(0, count($deleteIds), '?'));
            $pdo->prepare("DELETE FROM slots WHERE id IN ({$place})")->execute($deleteIds);
        }

        // 补充目标列表中缺失的格（已勾格保持原 ID 与原时间戳）
        $insertMinutes = [];
        foreach ($target as $minute) {
            if (!isset($before[$minute])) {
                $insertMinutes[] = $minute;
            }
        }
        if ($insertMinutes !== []) {
            $values = [];
            $params = [];
            foreach ($insertMinutes as $minute) {
                $values[] = '(?, ?, NULL, ?, ?)';
                $params[] = $planId;
                $params[] = $minute;
                $params[] = $now;
                $params[] = $now;
            }
            $pdo->prepare(
                'INSERT INTO slots (plan_id, minute_of_day, checked_at, created_at, updated_at) VALUES ' . implode(', ', $values)
            )->execute($params);
        }

        $newVersion = $existed ? (int) $plan['version'] + 1 : 1;
        $dayTypeChanged = $plan['day_type'] !== $item['day_type'];
        if ($existed) {
            $pdo->prepare('UPDATE day_plans SET day_type = ?, version = ?, updated_at = ? WHERE id = ?')
                ->execute([$item['day_type'], $newVersion, $now, $planId]);
        } else {
            $pdo->prepare('UPDATE day_plans SET day_type = ?, updated_at = ? WHERE id = ?')
                ->execute([$item['day_type'], $now, $planId]);
        }

        $afterSlots = Repo::slotsOf($planId);
        $after = [];
        foreach ($afterSlots as $slot) {
            $after[] = ['minute' => (int) $slot['minute_of_day'], 'checked_at' => $slot['checked_at']];
        }
        $counts = Repo::counts($planId);

        $result = [
            'account_id' => $accountId,
            'account_name' => $account['name'],
            'plan_id' => $planId,
            'version' => $newVersion,
            'day_type' => $item['day_type'],
            'done' => $counts['done'],
            'total' => $counts['total'],
            'minutes' => $target,
            'times' => Repo::times($target),
            'operation_id' => null,
        ];

        $changes = [
            'day_type_before' => $plan['day_type'],
            'day_type_after' => $item['day_type'],
            'before' => array_map(
                static fn (int $minute, array $info): array => ['minute' => $minute, 'checked_at' => $info['checked_at']],
                array_keys($before),
                array_values($before)
            ),
            'after' => $after,
            'deleted_slot_ids' => $deleteIds,
        ];

        $opStmt = $pdo->prepare(
            'INSERT INTO operations (request_id, plan_id, version_after, op_type, params_hash, changes_json, result_json, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $opStmt->execute([
            $item['key'],
            $planId,
            $newVersion,
            $operation,
            $item['params_hash'],
            Repo::encodeJson($changes),
            Repo::encodeJson($result),
            $now,
        ]);
        $operationId = (int) $pdo->lastInsertId();
        $result['operation_id'] = $operationId;

        $pdo->prepare('UPDATE operations SET result_json = ? WHERE id = ?')
            ->execute([Repo::encodeJson($result), $operationId]);

        return $result;
    }

    // ------------------------------------------------------------------
    // 勾选、整行完成、撤销
    // ------------------------------------------------------------------

    /**
     * 勾选 / 取消勾选；$checkedAt 用来修正「实际发布时间」（先发后补勾的场景）。
     */
    public function toggleSlot(int $slotId, bool $checked, ?int $version, string $requestId, ?string $checkedAt = null): array
    {
        if ($version === null) {
            throw ApiException::unprocessable('缺少版本号 version');
        }
        if ($checkedAt !== null && !$checked) {
            throw ApiException::unprocessable('只有勾选状态的时间格才能修正实际发布时间');
        }
        $paramsHash = hash('sha256', Repo::encodeJson([
            'op' => 'slot_toggle',
            'slot_id' => $slotId,
            'checked' => $checked,
            'version' => $version,
            'checked_at' => $checkedAt,
        ]));

        $requestId = $this->scopeRequestId($requestId);
        $replay = $this->replay($requestId, $paramsHash);
        if ($replay !== null) {
            return $replay;
        }

        $result = Db::tx(function () use ($slotId, $checked, $version, $requestId, $paramsHash, $checkedAt): array {
            $pdo = Db::pdo();
            $stmt = $pdo->prepare(
                'SELECT s.id, s.plan_id, s.minute_of_day, s.checked_at,
                        dp.account_id, dp.plan_date, dp.version, dp.day_type
                 FROM slots s JOIN day_plans dp ON dp.id = s.plan_id
                 WHERE s.id = ? FOR UPDATE'
            );
            $stmt->execute([$slotId]);
            $slot = $stmt->fetch();
            if ($slot === false) {
                throw ApiException::notFound('时间格不存在或已被移除');
            }
            $planId = (int) $slot['plan_id'];
            if ((int) $slot['version'] !== $version) {
                throw ApiException::conflict(
                    '该行已被其他设备改动，请刷新后再操作',
                    ['plan_id' => $planId, 'version' => (int) $slot['version'], 'state' => $this->planState($planId)]
                );
            }

            $before = $slot['checked_at'];
            $after = null;
            if ($checked) {
                $after = $checkedAt !== null ? $this->parseBeijing($checkedAt) : Clock::utcNow();
            }
            $counts = Repo::counts($planId);
            $newVersion = (int) $slot['version'];

            // 已经是目标状态：只有「修正实际时间且时间确实变了」才算一次变更
            $sameState = ($checked && $before !== null) || (!$checked && $before === null);
            if ($sameState && ($checkedAt === null || $before === $after)) {
                // 已经是目标状态：不产生变更，也不占用请求标识
                return [
                    'slot_id' => $slotId,
                    'plan_id' => $planId,
                    'account_id' => (int) $slot['account_id'],
                    'date' => $slot['plan_date'],
                    'version' => $newVersion,
                    'checked' => $checked,
                    'done' => $counts['done'],
                    'total' => $counts['total'],
                    'operation_id' => null,
                    'changed' => false,
                ];
            }

            $now = Clock::utcNow();
            $pdo->prepare('UPDATE slots SET checked_at = ?, updated_at = ? WHERE id = ?')->execute([$after, $now, $slotId]);
            $pdo->prepare('UPDATE day_plans SET version = version + 1, updated_at = ? WHERE id = ?')->execute([$now, $planId]);
            $newVersion = (int) $slot['version'] + 1;
            $counts = Repo::counts($planId);

            $measured = Punctuality::measure((string) $slot['plan_date'], (int) $slot['minute_of_day'], $after);
            $result = [
                'slot_id' => $slotId,
                'plan_id' => $planId,
                'account_id' => (int) $slot['account_id'],
                'date' => $slot['plan_date'],
                'version' => $newVersion,
                'checked' => $checked,
                'checked_at' => Clock::toBeijing($after),
                'delay_minutes' => $measured !== null ? $measured['delay'] : null,
                'delay_level' => $measured !== null ? $measured['level'] : null,
                'delay_label' => $measured !== null ? Punctuality::label($measured['level'], $measured['delay']) : null,
                'done' => $counts['done'],
                'total' => $counts['total'],
                'operation_id' => null,
                'changed' => true,
            ];
            $changes = [[
                'slot_id' => $slotId,
                'minute' => (int) $slot['minute_of_day'],
                'before' => $before,
                'after' => $after,
            ]];

            $operationId = $this->recordOperation($requestId, $planId, $newVersion, 'slot_toggle', $paramsHash, $changes, $result);
            $result['operation_id'] = $operationId;
            $pdo->prepare('UPDATE operations SET result_json = ? WHERE id = ?')
                ->execute([Repo::encodeJson($result), $operationId]);

            return $result;
        });

        if (!empty($result['changed'])) {
            $this->emitWebhook('slot.checked', [
                'slot_id' => $result['slot_id'],
                'plan_id' => $result['plan_id'],
                'account_id' => $result['account_id'],
                'date' => $result['date'],
                'checked' => $result['checked'],
                'checked_at' => $result['checked_at'] ?? null,
                'version' => $result['version'],
                'done' => $result['done'],
                'total' => $result['total'],
            ]);
        }

        return $result;
    }

    /** 把用户填的北京时间（YYYY-MM-DD HH:mm[:ss]）转成 UTC 存储值。 */
    private function parseBeijing(string $value): string
    {
        $value = trim(str_replace('T', ' ', $value));
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{1,2}:\d{2}(:\d{2})?$/', $value)) {
            throw ApiException::unprocessable('实际发布时间格式不正确（应为 年-月-日 时:分）');
        }
        if (strlen($value) === 16) {
            $value .= ':00';
        }
        try {
            $dt = new \DateTimeImmutable($value, Clock::tz());
        } catch (\Exception $e) {
            throw ApiException::unprocessable('实际发布时间格式不正确');
        }
        if ($dt->getTimestamp() > Clock::now()->getTimestamp() + 300) {
            throw ApiException::unprocessable('实际发布时间不能晚于现在');
        }
        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public function completeRow(int $planId, ?int $version, string $requestId): array
    {
        if ($version === null) {
            throw ApiException::unprocessable('缺少版本号 version');
        }
        $paramsHash = hash('sha256', Repo::encodeJson([
            'op' => 'row_complete',
            'plan_id' => $planId,
            'version' => $version,
        ]));

        $requestId = $this->scopeRequestId($requestId);
        $replay = $this->replay($requestId, $paramsHash);
        if ($replay !== null) {
            return $replay;
        }

        $result = Db::tx(function () use ($planId, $version, $requestId, $paramsHash): array {
            $pdo = Db::pdo();
            $plan = Repo::planById($planId, true);
            if ($plan === null) {
                throw ApiException::notFound('排期不存在');
            }
            if ((int) $plan['version'] !== $version) {
                throw ApiException::conflict(
                    '该行已被其他设备改动，请刷新后再操作',
                    ['plan_id' => $planId, 'version' => (int) $plan['version'], 'state' => $this->planState($planId)]
                );
            }

            $slots = Repo::slotsOf($planId, true);
            $pending = [];
            foreach ($slots as $slot) {
                if ($slot['checked_at'] === null) {
                    $pending[] = $slot;
                }
            }
            $counts = Repo::counts($planId);

            if ($pending === []) {
                return [
                    'plan_id' => $planId,
                    'account_id' => (int) $plan['account_id'],
                    'date' => $plan['plan_date'],
                    'version' => (int) $plan['version'],
                    'done' => $counts['done'],
                    'total' => $counts['total'],
                    'changed' => 0,
                    'operation_id' => null,
                ];
            }

            $now = Clock::utcNow();
            $changes = [];
            foreach ($pending as $slot) {
                $changes[] = [
                    'slot_id' => (int) $slot['id'],
                    'minute' => (int) $slot['minute_of_day'],
                    'before' => null,
                    'after' => $now,
                ];
            }
            $ids = array_column($changes, 'slot_id');
            $place = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("UPDATE slots SET checked_at = ?, updated_at = ? WHERE id IN ({$place})")
                ->execute(array_merge([$now, $now], $ids));
            $pdo->prepare('UPDATE day_plans SET version = version + 1, updated_at = ? WHERE id = ?')->execute([$now, $planId]);

            $newVersion = (int) $plan['version'] + 1;
            $counts = Repo::counts($planId);

            $result = [
                'plan_id' => $planId,
                'account_id' => (int) $plan['account_id'],
                'date' => $plan['plan_date'],
                'version' => $newVersion,
                'done' => $counts['done'],
                'total' => $counts['total'],
                'changed' => count($ids),
                'checked_at' => Clock::toBeijing($now),
                'operation_id' => null,
            ];

            $operationId = $this->recordOperation($requestId, $planId, $newVersion, 'row_complete', $paramsHash, $changes, $result);
            $result['operation_id'] = $operationId;
            $pdo->prepare('UPDATE operations SET result_json = ? WHERE id = ?')
                ->execute([Repo::encodeJson($result), $operationId]);

            return $result;
        });

        if (!empty($result['changed'])) {
            $this->emitWebhook('slot.checked', [
                'plan_id' => $result['plan_id'],
                'account_id' => $result['account_id'],
                'date' => $result['date'],
                'checked' => true,
                'changed' => $result['changed'],
                'version' => $result['version'],
                'done' => $result['done'],
                'total' => $result['total'],
            ]);
        }

        return $result;
    }

    public function undo(int $operationId, string $requestId): array
    {
        $paramsHash = hash('sha256', Repo::encodeJson(['op' => 'undo', 'operation_id' => $operationId]));

        $requestId = $this->scopeRequestId($requestId);
        $replay = $this->replay($requestId, $paramsHash);
        if ($replay !== null) {
            return $replay;
        }

        $result = Db::tx(function () use ($operationId, $requestId, $paramsHash): array {
            $pdo = Db::pdo();
            $stmt = $pdo->prepare('SELECT * FROM operations WHERE id = ? FOR UPDATE');
            $stmt->execute([$operationId]);
            $op = $stmt->fetch();
            if ($op === false) {
                throw ApiException::notFound('操作记录不存在');
            }
            if (!in_array($op['op_type'], ['slot_toggle', 'row_complete'], true)) {
                throw ApiException::unprocessable('该操作不支持撤销');
            }

            $planId = (int) $op['plan_id'];
            $plan = Repo::planById($planId, true);
            if ($plan === null) {
                throw ApiException::notFound('排期不存在');
            }

            $latest = $pdo->prepare('SELECT id FROM operations WHERE plan_id = ? ORDER BY id DESC LIMIT 1');
            $latest->execute([$planId]);
            $latestId = $latest->fetchColumn();
            if ((int) $latestId !== $operationId) {
                throw ApiException::conflict('只能撤销最近一次勾选操作');
            }
            if ((int) $plan['version'] !== (int) $op['version_after']) {
                throw ApiException::conflict(
                    '该行已被其他设备改动，请刷新后再操作',
                    ['plan_id' => $planId, 'version' => (int) $plan['version'], 'state' => $this->planState($planId)]
                );
            }

            $changes = Repo::decodeJson($op['changes_json']) ?: [];
            $now = Clock::utcNow();
            $reversed = [];
            foreach ($changes as $change) {
                $slotId = (int) ($change['slot_id'] ?? 0);
                if ($slotId <= 0) {
                    continue;
                }
                $pdo->prepare('UPDATE slots SET checked_at = ?, updated_at = ? WHERE id = ?')
                    ->execute([$change['before'] ?? null, $now, $slotId]);
                $reversed[] = [
                    'slot_id' => $slotId,
                    'minute' => (int) ($change['minute'] ?? 0),
                    'before' => $change['after'] ?? null,
                    'after' => $change['before'] ?? null,
                ];
            }

            $pdo->prepare('UPDATE day_plans SET version = version + 1, updated_at = ? WHERE id = ?')->execute([$now, $planId]);
            $newVersion = (int) $plan['version'] + 1;
            $counts = Repo::counts($planId);

            $result = [
                'plan_id' => $planId,
                'account_id' => (int) $plan['account_id'],
                'date' => $plan['plan_date'],
                'version' => $newVersion,
                'done' => $counts['done'],
                'total' => $counts['total'],
                'undone_operation_id' => $operationId,
                'restored' => count($reversed),
                'operation_id' => null,
            ];

            $newOperationId = $this->recordOperation($requestId, $planId, $newVersion, 'undo', $paramsHash, $reversed, $result);
            $result['operation_id'] = $newOperationId;
            $pdo->prepare('UPDATE operations SET result_json = ? WHERE id = ?')
                ->execute([Repo::encodeJson($result), $newOperationId]);

            return $result;
        });

        $this->emitWebhook('slot.checked', [
            'plan_id' => $result['plan_id'],
            'account_id' => $result['account_id'],
            'date' => $result['date'],
            'undone_operation_id' => $result['undone_operation_id'],
            'restored' => $result['restored'],
            'version' => $result['version'],
            'done' => $result['done'],
            'total' => $result['total'],
        ]);

        return $result;
    }

    /** 请求重试：已成功的操作直接返回原结果；同标识不同参数则拒绝。 */
    private function replay(string $requestId, string $paramsHash): ?array
    {
        $stmt = Db::pdo()->prepare('SELECT params_hash, result_json FROM operations WHERE request_id = ?');
        $stmt->execute([$requestId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        if (!hash_equals($row['params_hash'], $paramsHash)) {
            throw ApiException::conflict('同一请求标识携带了不同参数，已拒绝');
        }
        $result = Repo::decodeJson($row['result_json']) ?: [];
        $result['replayed'] = true;
        return $result;
    }

    private function recordOperation(
        string $requestId,
        int $planId,
        int $versionAfter,
        string $opType,
        string $paramsHash,
        array $changes,
        array $result
    ): int {
        $stmt = Db::pdo()->prepare(
            'INSERT INTO operations (request_id, plan_id, version_after, op_type, params_hash, changes_json, result_json, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $requestId,
            $planId,
            $versionAfter,
            $opType,
            $paramsHash,
            Repo::encodeJson($changes),
            Repo::encodeJson($result),
            Clock::utcNow(),
        ]);
        return (int) Db::pdo()->lastInsertId();
    }

    /** 冲突时附带的最新状态，供页面直接刷新该行。 */
    private function planState(int $planId): array
    {
        $plan = Repo::planById($planId);
        if ($plan === null) {
            return [];
        }
        $slots = [];
        foreach (Repo::slotsOf($planId) as $slot) {
            $slots[] = [
                'id' => (int) $slot['id'],
                'minute' => (int) $slot['minute_of_day'],
                'time' => Clock::minuteToTime((int) $slot['minute_of_day']),
                'checked' => $slot['checked_at'] !== null,
                'checked_at' => Clock::toBeijing($slot['checked_at']),
            ];
        }
        $counts = Repo::counts($planId);
        return [
            'plan_id' => $planId,
            'account_id' => (int) $plan['account_id'],
            'date' => $plan['plan_date'],
            'version' => (int) $plan['version'],
            'day_type' => $plan['day_type'],
            'done' => $counts['done'],
            'total' => $counts['total'],
            'slots' => $slots,
        ];
    }
}
