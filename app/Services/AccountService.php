<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Support\TimeGen;
use PDO;

final class AccountService
{
    private RuleService $rules;

    public function __construct()
    {
        $this->rules = new RuleService();
    }

    public function listAll(): array
    {
        $tagsByAccount = (new TagService())->tagsByAccount();
        $out = [];
        foreach (Repo::accounts(true) as $account) {
            $id = (int) $account['id'];
            $rule = $this->rules->currentRule($id);
            // 「还没生效」的最近一条规则也一并带出：复制/批量/调休之后，账号列表要能看出即将生效的新规则
            $next = $this->rules->nextRule($id);
            $item = $this->present($account, $rule, $next);
            $item['tags'] = $tagsByAccount[$id] ?? [];
            $out[] = $item;
        }
        return $out;
    }

    public function create(array $payload): array
    {
        $platformId = isset($payload['platform_id']) && $payload['platform_id'] !== '' && $payload['platform_id'] !== null
            ? (int) $payload['platform_id']
            : null;
        $platformName = trim((string) ($payload['platform_name'] ?? ''));
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw ApiException::unprocessable('请填写账号名称');
        }
        if (mb_strlen($name) > 64) {
            throw ApiException::unprocessable('账号名称不能超过 64 个字符');
        }
        if ($platformId === null && $platformName === '') {
            throw ApiException::unprocessable('请选择平台或填写新平台名称');
        }
        if (mb_strlen($platformName) > 64) {
            throw ApiException::unprocessable('平台名称不能超过 64 个字符');
        }

        $effectiveDate = $payload['effective_date'] ?? Clock::today();
        if (!is_string($effectiveDate) || !Clock::isValidDate($effectiveDate)) {
            throw ApiException::unprocessable('生效日期格式不正确');
        }
        $config = $payload['config'] ?? null;
        if (!is_array($config)) {
            throw ApiException::unprocessable('缺少时间规则配置');
        }
        $memo = isset($payload['memo']) && $payload['memo'] !== null ? trim((string) $payload['memo']) : null;
        if ($memo !== null && mb_strlen($memo) > 255) {
            throw ApiException::unprocessable('备注不能超过 255 个字符');
        }
        $initialMinutes = isset($payload['initial_minutes']) && is_array($payload['initial_minutes'])
            ? $payload['initial_minutes']
            : null;

        return Db::tx(function () use ($platformId, $platformName, $name, $effectiveDate, $config, $memo, $initialMinutes): array {
            $pdo = Db::pdo();
            if ($platformId === null) {
                $platformId = $this->findOrCreatePlatform($platformName);
            } else {
                $stmt = $pdo->prepare('SELECT id, name FROM platforms WHERE id = ? FOR UPDATE');
                $stmt->execute([$platformId]);
                if ($stmt->fetch() === false) {
                    throw ApiException::unprocessable('所选平台不存在');
                }
            }

            $dup = $pdo->prepare('SELECT id FROM accounts WHERE platform_id = ? AND name = ?');
            $dup->execute([$platformId, $name]);
            if ($dup->fetch() !== false) {
                throw ApiException::unprocessable('该平台下已存在同名账号「' . $name . '」');
            }

            $sortStmt = $pdo->prepare('SELECT COALESCE(MAX(sort_no), 0) + 10 AS next FROM accounts WHERE platform_id = ?');
            $sortStmt->execute([$platformId]);
            $sortNo = (int) $sortStmt->fetchColumn();

            $now = Clock::utcNow();
            $ins = $pdo->prepare(
                'INSERT INTO accounts (platform_id, name, status, sort_no, memo, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([$platformId, $name, 'active', $sortNo, $memo, $now, $now]);
            $accountId = (int) $pdo->lastInsertId();

            $this->rules->createVersion($accountId, $effectiveDate, $config, $initialMinutes);

            $account = Repo::requireAccount($accountId);
            $rule = $this->rules->currentRule($accountId, $effectiveDate);
            $created = $this->present($account, $rule);
            AuditService::log('account.create', 'account', (string) $accountId, '新增账号「' . $name . '」', null, [
                'name' => $name,
                'platform_id' => $platformId,
                'memo' => $memo,
                'effective_date' => $effectiveDate,
                'rule_summary' => $created['rule_summary'] ?? null,
            ]);
            return $created;
        });
    }

    public function update(int $accountId, array $payload): array
    {
        $account = Repo::requireAccount($accountId);
        $ruleChanged = isset($payload['config']) && is_array($payload['config']);
        $effectiveDate = null;
        $hasInitialPlan = false;

        $result = Db::tx(function () use ($accountId, $account, $payload, $ruleChanged, &$effectiveDate, &$hasInitialPlan): array {
            $pdo = Db::pdo();
            $lock = $pdo->prepare('SELECT id, platform_id, name, memo FROM accounts WHERE id = ? FOR UPDATE');
            $lock->execute([$accountId]);
            $current = $lock->fetch();
            if ($current === false) {
                throw ApiException::notFound('账号不存在');
            }

            $platformId = (int) $current['platform_id'];
            if (isset($payload['platform_id']) && $payload['platform_id'] !== null && $payload['platform_id'] !== '') {
                $platformId = (int) $payload['platform_id'];
                $check = $pdo->prepare('SELECT id FROM platforms WHERE id = ?');
                $check->execute([$platformId]);
                if ($check->fetch() === false) {
                    throw ApiException::unprocessable('所选平台不存在');
                }
            }

            $name = isset($payload['name']) ? trim((string) $payload['name']) : (string) $current['name'];
            if ($name === '') {
                throw ApiException::unprocessable('账号名称不能为空');
            }
            if (mb_strlen($name) > 64) {
                throw ApiException::unprocessable('账号名称不能超过 64 个字符');
            }

            $dup = $pdo->prepare('SELECT id FROM accounts WHERE platform_id = ? AND name = ? AND id <> ?');
            $dup->execute([$platformId, $name, $accountId]);
            if ($dup->fetch() !== false) {
                throw ApiException::unprocessable('该平台下已存在同名账号「' . $name . '」');
            }

            $memo = array_key_exists('memo', $payload)
                ? (($payload['memo'] === null || $payload['memo'] === '') ? null : trim((string) $payload['memo']))
                : $current['memo'];
            if ($memo !== null && mb_strlen($memo) > 255) {
                throw ApiException::unprocessable('备注不能超过 255 个字符');
            }

            $pdo->prepare('UPDATE accounts SET platform_id = ?, name = ?, memo = ?, updated_at = ? WHERE id = ?')
                ->execute([$platformId, $name, $memo, Clock::utcNow(), $accountId]);

            if ($ruleChanged) {
                $effectiveDate = $payload['effective_date'] ?? Clock::addDays(Clock::today(), 1);
                if (!is_string($effectiveDate) || !Clock::isValidDate($effectiveDate)) {
                    throw ApiException::unprocessable('生效日期格式不正确');
                }
                $initialMinutes = isset($payload['initial_minutes']) && is_array($payload['initial_minutes'])
                    ? $payload['initial_minutes']
                    : null;
                $hasInitialPlan = $initialMinutes !== null;
                $this->rules->createVersion($accountId, $effectiveDate, $payload['config'], $initialMinutes);
            }

            $fresh = Repo::requireAccount($accountId);
            $rule = $this->rules->currentRule($accountId);
            return $this->present($fresh, $rule);
        });

        // 规则变了：把还没人动过的排期按新规则重排（勾选过、手动排过的不碰）
        if ($ruleChanged && is_string($effectiveDate)) {
            $result['replanned'] = $this->replanAfterRuleChange($accountId, $effectiveDate, $hasInitialPlan);
        }

        AuditService::log(
            'account.update',
            'account',
            (string) $accountId,
            '修改账号「' . $result['name'] . '」' . ($ruleChanged ? '（含时间规则）' : ''),
            [
                'name' => (string) $account['name'],
                'memo' => $account['memo'] ?? null,
                'platform_id' => (int) $account['platform_id'],
            ],
            [
                'name' => (string) $result['name'],
                'memo' => $result['memo'] ?? null,
                'platform_id' => (int) $result['platform_id'],
                'rule_summary' => $result['rule_summary'] ?? null,
                'effective_date' => is_string($effectiveDate) ? $effectiveDate : null,
            ]
        );

        return $result;
    }

    /**
     * 规则改完后重排「还没人动过」的排期。
     * 生效日早于今天时从今天算起：历史只读，不改过去的排期。
     * 生效日当天如果已经按预览确认的时间排好了，就从第二天开始重排（随机间隔重排会换一组时间）。
     *
     * @return array{rebuilt: string[], kept: int, failed: string[]}
     */
    private function replanAfterRuleChange(int $accountId, string $effectiveDate, bool $hasInitialPlan): array
    {
        $today = Clock::today();
        $from = $effectiveDate < $today ? $today : $effectiveDate;
        if ($hasInitialPlan && $from === $effectiveDate) {
            $from = Clock::addDays($from, 1);
        }
        $rebuild = (new PlanService())->rebuildUntouched($accountId, $from);
        Repo::invalidateAi(null);
        return $rebuild;
    }

    /** 暂停：从所选日期起停止自动生成，已有排期保留。 */
    public function pause(int $accountId, string $fromDate): array
    {
        return $this->stop($accountId, $fromDate, 'paused');
    }

    /** 归档：从所选日期起停止自动生成，账号不再出现在日常清单。 */
    public function archive(int $accountId, string $fromDate): array
    {
        return $this->stop($accountId, $fromDate, 'archived');
    }

    private function stop(int $accountId, string $fromDate, string $status): array
    {
        if (!Clock::isValidDate($fromDate)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        Repo::requireAccount($accountId);
        return Db::tx(function () use ($accountId, $fromDate, $status): array {
            $this->rules->closeFrom($accountId, $fromDate);
            Db::pdo()->prepare('UPDATE accounts SET status = ?, updated_at = ? WHERE id = ?')
                ->execute([$status, Clock::utcNow(), $accountId]);
            $account = Repo::requireAccount($accountId);
            $rule = $this->rules->currentRule($accountId);
            $stopped = $this->present($account, $rule, $rule === null ? $this->rules->nextRule($accountId) : null);
            AuditService::log(
                $status === 'archived' ? 'account.archive' : 'account.pause',
                'account',
                (string) $accountId,
                ($status === 'archived' ? '归档' : '暂停') . '账号「' . $account['name'] . '」，自 ' . $fromDate . ' 起停止自动生成',
                ['status' => 'active'],
                ['status' => $status, 'from_date' => $fromDate]
            );
            return $stopped;
        });
    }

    /** 恢复：从新生效日继续，不补暂停期间的空档。 */
    public function resume(int $accountId, string $fromDate, ?array $config = null): array
    {
        if (!Clock::isValidDate($fromDate)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        Repo::requireAccount($accountId);

        $result = Db::tx(function () use ($accountId, $fromDate, $config): array {
            if ($config === null || $config === []) {
                $last = $this->rules->currentRule($accountId);
                if ($last === null) {
                    throw ApiException::unprocessable('该账号没有可沿用的时间规则，请重新填写');
                }
                $config = $last['config'];
            }
            $this->rules->createVersion($accountId, $fromDate, $config);
            Db::pdo()->prepare("UPDATE accounts SET status = 'active', updated_at = ? WHERE id = ?")
                ->execute([Clock::utcNow(), $accountId]);
            $account = Repo::requireAccount($accountId);
            $rule = $this->rules->currentRule($accountId, $fromDate);
            return $this->present($account, $rule, $rule === null ? $this->rules->nextRule($accountId, $fromDate) : null);
        });

        // 恢复后把还没人动过的排期按规则补齐/重排
        $result['replanned'] = $this->replanAfterRuleChange($accountId, $fromDate, false);

        AuditService::log(
            'account.resume',
            'account',
            (string) $accountId,
            '恢复账号「' . $result['name'] . '」，自 ' . $fromDate . ' 起继续生成',
            ['status' => 'paused'],
            ['status' => 'active', 'from_date' => $fromDate, 'rule_summary' => $result['rule_summary'] ?? null]
        );

        return $result;
    }

    /**
     * 彻底删除账号：连同规则、排期、时间格、操作记录和记忆一起清掉。
     * 只允许删已归档的账号——先归档再删，免得手滑把正在用的号删了。
     */
    public function delete(int $accountId): array
    {
        $account = Repo::requireAccount($accountId);
        if (($account['status'] ?? '') !== 'archived') {
            throw ApiException::unprocessable('先把这个账号归档，再彻底删除');
        }

        return Db::tx(function () use ($accountId, $account): array {
            $pdo = Db::pdo();
            $pdo->prepare('DELETE o FROM operations o JOIN day_plans dp ON dp.id = o.plan_id WHERE dp.account_id = ?')
                ->execute([$accountId]);
            $pdo->prepare('DELETE FROM day_plans WHERE account_id = ?')->execute([$accountId]);
            $pdo->prepare('DELETE FROM rules WHERE account_id = ?')->execute([$accountId]);
            try {
                $pdo->prepare('DELETE FROM account_memories WHERE account_id = ?')->execute([$accountId]);
            } catch (\Throwable $e) {
                // 老库还没建记忆表时跳过
            }
            try {
                // 特殊日历与账号标签都是后加的表：老库没有就跳过
                $pdo->prepare('DELETE FROM calendar_overrides WHERE account_id = ?')->execute([$accountId]);
                $pdo->prepare('DELETE FROM account_tags WHERE account_id = ?')->execute([$accountId]);
            } catch (\Throwable $e) {
                // 没跑 006 / 007 迁移时跳过
            }
            $pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([$accountId]);
            Repo::invalidateAi(null);

            // 彻底删除不可逆：日志和删除放在同一个事务里，一起成功、一起回滚
            AuditService::log(
                'account.delete',
                'account',
                (string) $accountId,
                '彻底删除账号「' . $account['name'] . '」（连同规则、排期、时间格、操作记录）',
                [
                    'name' => (string) $account['name'],
                    'platform_id' => (int) $account['platform_id'],
                    'status' => (string) $account['status'],
                    'memo' => $account['memo'] ?? null,
                ],
                null
            );

            return [
                'deleted' => true,
                'account_id' => $accountId,
                'name' => (string) $account['name'],
            ];
        });
    }

    /** 组内排序：按给定顺序重排。 */
    public function reorder(int $platformId, array $orderedIds): array
    {
        if ($orderedIds === []) {
            throw ApiException::unprocessable('缺少排序列表');
        }
        $pdo = Db::pdo();
        return Db::tx(function () use ($platformId, $orderedIds, $pdo): array {
            $stmt = $pdo->prepare('SELECT id FROM accounts WHERE platform_id = ? FOR UPDATE');
            $stmt->execute([$platformId]);
            $existing = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            foreach ($orderedIds as $id) {
                if (!in_array((int) $id, $existing, true)) {
                    throw ApiException::unprocessable('排序列表中包含不属于该平台的账号');
                }
            }
            $now = Clock::utcNow();
            $upd = $pdo->prepare('UPDATE accounts SET sort_no = ?, updated_at = ? WHERE id = ?');
            $sort = 10;
            foreach ($orderedIds as $id) {
                $upd->execute([$sort, $now, (int) $id]);
                $sort += 10;
            }
            // 未出现在列表中的账号排在后面
            foreach ($existing as $id) {
                if (!in_array($id, array_map('intval', $orderedIds), true)) {
                    $upd->execute([$sort, $now, $id]);
                    $sort += 10;
                }
            }
            AuditService::log(
                'account.reorder',
                'platform',
                (string) $platformId,
                '调整账号顺序，共 ' . count($orderedIds) . ' 个账号',
                null,
                ['ordered_ids' => array_map('intval', $orderedIds)]
            );
            return $this->listAll();
        });
    }

    private function findOrCreatePlatform(string $name): int
    {
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT id FROM platforms WHERE name = ?');
        $stmt->execute([$name]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }
        $sort = $pdo->query('SELECT COALESCE(MAX(sort_no), 0) + 10 FROM platforms')->fetchColumn();
        $now = Clock::utcNow();
        $ins = $pdo->prepare('INSERT INTO platforms (name, sort_no, created_at, updated_at) VALUES (?, ?, ?, ?)');
        $ins->execute([$name, (int) $sort, $now, $now]);
        return (int) $pdo->lastInsertId();
    }

    public function present(array $account, ?array $rule, ?array $next = null): array
    {
        $config = $rule['config'] ?? null;
        $nextConfig = $next['config'] ?? null;
        return [
            'id' => (int) $account['id'],
            'platform_id' => (int) $account['platform_id'],
            'platform_name' => $account['platform_name'],
            'name' => $account['name'],
            'status' => $account['status'],
            'sort_no' => (int) $account['sort_no'],
            'memo' => $account['memo'],
            'rule' => $rule !== null ? $this->rules->present($rule) : null,
            'rule_summary' => $config !== null ? TimeGen::describe($config) : null,
            // 账号今天没有生效规则时，要说清楚是「根本没有」还是「还没到生效日」
            'rule_state' => $rule !== null ? 'active' : ($next !== null ? 'future' : 'none'),
            'rule_from' => $next !== null ? (string) $next['valid_from'] : null,
            'rule_next_summary' => $nextConfig !== null ? TimeGen::describe($nextConfig) : null,
            // 即将生效的那条规则（含起止日期），给「复制 / 批量 / 临时调休」后的列表用
            'rule_next' => $next !== null ? $this->rules->present($next) : null,
            'created_at' => $account['created_at'] ?? null,
        ];
    }
}
