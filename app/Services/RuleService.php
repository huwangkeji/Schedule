<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Db;
use App\Support\TimeGen;

/**
 * 规则版本管理。
 *
 * 规则按生效区间保存，同一账号的区间不重叠。修改默认规则时关闭旧规则、新增版本，
 * 暂停时结束旧规则有效期，恢复时新增规则，从而避免补齐暂停期间的空档。
 */
final class RuleService
{
    public const OPEN_END = '9999-12-31';

    private int $maxCount;

    public function __construct()
    {
        $this->maxCount = (int) Config::get('max_daily_count', 100);
    }

    public function maxCount(): int
    {
        return $this->maxCount;
    }

    public function listFor(int $accountId): array
    {
        Repo::requireAccount($accountId);
        $rules = Repo::rulesOfAccount($accountId);
        $out = [];
        foreach ($rules as $rule) {
            $out[] = $this->present($rule);
        }
        return $out;
    }

    public function present(array $rule): array
    {
        $config = $rule['config'] ?? [];
        return [
            'id' => (int) $rule['id'],
            'account_id' => (int) $rule['account_id'],
            'valid_from' => $rule['valid_from'],
            'valid_to' => $rule['valid_to'],
            'mode' => $rule['mode'],
            'config' => $config,
            'summary' => TimeGen::describe($config),
            'created_at' => $rule['created_at'] ?? null,
        ];
    }

    /**
     * 新增规则版本：关闭与新区间重叠的旧规则。
     *
     * @param int[]|null $initialMinutes 已确认的预览时间；传入时按原值保存生效日当天的排期，
     *                                   避免随机间隔在保存时重新随机。
     * @param string|null $validTo 结束日期；传入时作为「临时调休」版本，到期后自动接回原规则。
     */
    public function createVersion(
        int $accountId,
        string $validFrom,
        array $rawConfig,
        ?array $initialMinutes = null,
        ?string $validTo = null
    ): array {
        if (!Clock::isValidDate($validFrom)) {
            throw ApiException::unprocessable('生效日期格式不正确');
        }
        if ($validTo !== null && $validTo !== '') {
            if (!Clock::isValidDate($validTo)) {
                throw ApiException::unprocessable('结束日期格式不正确');
            }
            if ($validTo < $validFrom) {
                throw ApiException::unprocessable('结束日期不能早于生效日期');
            }
            if ($validTo < Clock::today()) {
                throw ApiException::unprocessable('临时调休的结束日期不能早于今天');
            }
            // 临时调休必须每天生效，否则区间里只有第一天会生成排期
            $rawConfig['daily_repeat'] = true;
        } else {
            $validTo = null;
        }
        $config = TimeGen::normalizeConfig($rawConfig, $this->maxCount);
        $validTo = $validTo ?? ($config['daily_repeat'] ? self::OPEN_END : $validFrom);
        $minutes = $initialMinutes === null ? null : $this->cleanMinutes($initialMinutes);

        return Db::tx(function () use ($accountId, $validFrom, $validTo, $config, $minutes): array {
            $pdo = Db::pdo();
            $lock = $pdo->prepare('SELECT id FROM accounts WHERE id = ? FOR UPDATE');
            $lock->execute([$accountId]);
            if ($lock->fetch() === false) {
                throw ApiException::notFound('账号不存在');
            }

            $this->closeOverlap($accountId, $validFrom, $validTo);

            $now = Clock::utcNow();
            $stmt = $pdo->prepare(
                'INSERT INTO rules (account_id, valid_from, valid_to, mode, config_json, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $accountId,
                $validFrom,
                $validTo,
                $config['mode'],
                Repo::encodeJson($config),
                $now,
                $now,
            ]);
            $id = (int) $pdo->lastInsertId();

            if ($minutes !== null) {
                $this->insertInitialPlan($accountId, $validFrom, $id, $minutes);
            }

            $row = $pdo->prepare('SELECT * FROM rules WHERE id = ?');
            $row->execute([$id]);
            $rule = $row->fetch();
            $rule['config'] = $config;
            $created = $this->present($rule);
            AuditService::log(
                'rule.create',
                'rule',
                (string) $id,
                '新增时间规则（账号 #' . $accountId . '）：' . ($created['summary'] ?? ''),
                null,
                [
                    'account_id' => $accountId,
                    'valid_from' => $validFrom,
                    'valid_to' => $validTo,
                    'summary' => $created['summary'] ?? null,
                    'config' => $config,
                ]
            );
            return $created;
        });
    }

    /**
     * 按已确认的预览时间保存生效日当天的排期（已有排期时不覆盖）。
     *
     * @param int[] $minutes
     */
    private function insertInitialPlan(int $accountId, string $date, int $ruleId, array $minutes): void
    {
        // 历史只读：生效日早于今天时不补排期，免得往过去的日期里写数据
        if ($date < Clock::today()) {
            return;
        }
        $pdo = Db::pdo();
        $exists = $pdo->prepare('SELECT id FROM day_plans WHERE account_id = ? AND plan_date = ?');
        $exists->execute([$accountId, $date]);
        if ($exists->fetch() !== false) {
            return;
        }
        $now = Clock::utcNow();
        $pdo->prepare(
            'INSERT INTO day_plans (account_id, plan_date, rule_id, day_type, version, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, ?, ?)'
        )->execute([$accountId, $date, $ruleId, 'normal', $now, $now]);
        $planId = (int) $pdo->lastInsertId();

        if ($minutes === []) {
            return;
        }
        $values = [];
        $params = [];
        foreach ($minutes as $minute) {
            $values[] = '(?, ?, NULL, ?, ?)';
            $params[] = $planId;
            $params[] = (int) $minute;
            $params[] = $now;
            $params[] = $now;
        }
        $pdo->prepare(
            'INSERT INTO slots (plan_id, minute_of_day, checked_at, created_at, updated_at) VALUES ' . implode(', ', $values)
        )->execute($params);
    }

    /**
     * @param array $minutes
     * @return int[]
     */
    private function cleanMinutes(array $minutes): array
    {
        $clean = [];
        foreach ($minutes as $minute) {
            if (!is_numeric($minute) || (int) $minute != $minute || (int) $minute < 0 || (int) $minute > 1439) {
                throw ApiException::unprocessable('时间必须是 0 至 1439 之间的分钟数');
            }
            $clean[] = (int) $minute;
        }
        if (count(array_unique($clean)) !== count($clean)) {
            throw ApiException::unprocessable('同一账号同一天不能出现重复分钟');
        }
        sort($clean);
        return $clean;
    }

    /**
     * 原地修改：仅当该规则尚未生成任何日计划时允许，否则请新增规则版本。
     */
    public function updateInPlace(int $ruleId, array $rawConfig): array
    {
        $config = TimeGen::normalizeConfig($rawConfig, $this->maxCount);
        return Db::tx(function () use ($ruleId, $config): array {
            $pdo = Db::pdo();
            $stmt = $pdo->prepare('SELECT * FROM rules WHERE id = ? FOR UPDATE');
            $stmt->execute([$ruleId]);
            $rule = $stmt->fetch();
            if ($rule === false) {
                throw ApiException::notFound('规则不存在');
            }
            $ref = $pdo->prepare('SELECT COUNT(*) FROM day_plans WHERE rule_id = ?');
            $ref->execute([$ruleId]);
            if ((int) $ref->fetchColumn() > 0) {
                throw ApiException::conflict('该规则已生成排期，请新增规则版本（默认从明天生效）');
            }
            $validTo = $config['daily_repeat'] ? $rule['valid_to'] : $rule['valid_from'];
            $upd = $pdo->prepare('UPDATE rules SET mode = ?, config_json = ?, valid_to = ?, updated_at = ? WHERE id = ?');
            $upd->execute([$config['mode'], Repo::encodeJson($config), $validTo, Clock::utcNow(), $ruleId]);

            $before = $this->present($rule);
            $rule['mode'] = $config['mode'];
            $rule['valid_to'] = $validTo;
            $rule['config'] = $config;
            $after = $this->present($rule);
            AuditService::log(
                'rule.update',
                'rule',
                (string) $ruleId,
                '改写时间规则（账号 #' . (int) $rule['account_id'] . '）：' . ($after['summary'] ?? ''),
                ['summary' => $before['summary'] ?? null, 'config' => $before['config'] ?? null],
                ['summary' => $after['summary'] ?? null, 'config' => $config]
            );
            return $after;
        });
    }

    /**
     * 从指定日期起停止生成（暂停、归档时调用）。返回受影响的规则数。
     */
    public function closeFrom(int $accountId, string $fromDate): int
    {
        if (!Clock::isValidDate($fromDate)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        return Db::tx(function () use ($accountId, $fromDate): int {
            $pdo = Db::pdo();
            $lock = $pdo->prepare('SELECT id FROM accounts WHERE id = ? FOR UPDATE');
            $lock->execute([$accountId]);
            if ($lock->fetch() === false) {
                throw ApiException::notFound('账号不存在');
            }
            return $this->closeOverlap($accountId, $fromDate, self::OPEN_END);
        });
    }

    /** 当前生效（或最近一条）规则，用于账号列表展示与恢复账号。 */
    public function currentRule(int $accountId, ?string $date = null): ?array
    {
        $date = $date ?? Clock::today();
        $rules = Repo::rulesOfAccount($accountId);
        foreach ($rules as $rule) {
            if ($rule['valid_from'] <= $date && $rule['valid_to'] >= $date) {
                return $rule;
            }
        }
        $last = null;
        foreach ($rules as $rule) {
            if ($rule['valid_from'] <= $date) {
                $last = $rule;
            }
        }
        return $last;
    }

    /** 最早一条「还没生效」的规则：账号今天没有生效规则时，用它说明规则什么时候开始。 */
    public function nextRule(int $accountId, ?string $date = null): ?array
    {
        $date = $date ?? Clock::today();
        foreach (Repo::rulesOfAccount($accountId) as $rule) {
            // 已经被关掉的规则（有效区间为空）不算「还没生效」
            if ($rule['valid_to'] < $rule['valid_from']) {
                continue;
            }
            if ($rule['valid_from'] > $date) {
                return $rule;
            }
        }
        return null;
    }

    /**
     * 关闭与 [from, to] 重叠的规则区间。
     * 若旧规则在新区间之后仍有剩余日期，则在新区间结束后接续一条同配置的规则，
     * 避免单日规则把后续日期的生成一并掐断。
     */
    private function closeOverlap(int $accountId, string $from, string $to): int
    {
        $pdo = Db::pdo();
        $stmt = $pdo->prepare(
            'SELECT id, valid_from, valid_to, mode, config_json FROM rules
             WHERE account_id = ? AND valid_to >= ? AND valid_from <= ?
             ORDER BY valid_from ASC, id ASC FOR UPDATE'
        );
        $stmt->execute([$accountId, $from, $to]);
        $rows = $stmt->fetchAll();
        $affected = 0;
        $now = Clock::utcNow();
        $before = Clock::addDays($from, -1);

        foreach ($rows as $row) {
            $ruleId = (int) $row['id'];
            $rFrom = (string) $row['valid_from'];
            $rTo = (string) $row['valid_to'];
            $affected++;

            // 前半段：截断到新区间之前；区间为空时，无排期引用就删除
            if ($before >= $rFrom) {
                $pdo->prepare('UPDATE rules SET valid_to = ?, updated_at = ? WHERE id = ?')
                    ->execute([$before, $now, $ruleId]);
            } else {
                $ref = $pdo->prepare('SELECT COUNT(*) FROM day_plans WHERE rule_id = ?');
                $ref->execute([$ruleId]);
                if ((int) $ref->fetchColumn() === 0) {
                    $pdo->prepare('DELETE FROM rules WHERE id = ?')->execute([$ruleId]);
                } else {
                    $pdo->prepare('UPDATE rules SET valid_to = ?, updated_at = ? WHERE id = ?')
                        ->execute([$before, $now, $ruleId]);
                }
            }

            // 后半段：新区间结束后仍有剩余日期时接续一条同配置规则
            if ($rTo > $to) {
                $tailFrom = Clock::addDays($to, 1);
                $pdo->prepare(
                    'INSERT INTO rules (account_id, valid_from, valid_to, mode, config_json, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([$accountId, $tailFrom, $rTo, $row['mode'], $row['config_json'], $now, $now]);
            }
        }

        return $affected;
    }
}
