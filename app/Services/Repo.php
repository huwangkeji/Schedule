<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;

/**
 * 公共读取：账号、规则、日计划、时间格。
 */
final class Repo
{
    /** 全部账号，按平台顺序、账号顺序排列。 */
    public static function accounts(bool $includeArchived = true): array
    {
        $sql = 'SELECT a.id, a.platform_id, a.name, a.status, a.sort_no, a.memo, a.created_at, a.updated_at,
                       p.name AS platform_name, p.sort_no AS platform_sort
                FROM accounts a
                JOIN platforms p ON p.id = a.platform_id';
        if (!$includeArchived) {
            $sql .= " WHERE a.status <> 'archived'";
        }
        $sql .= ' ORDER BY p.sort_no ASC, p.id ASC, a.sort_no ASC, a.id ASC';
        return Db::pdo()->query($sql)->fetchAll();
    }

    public static function accountById(int $id): ?array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT a.id, a.platform_id, a.name, a.status, a.sort_no, a.memo, a.created_at, a.updated_at,
                    p.name AS platform_name, p.sort_no AS platform_sort
             FROM accounts a JOIN platforms p ON p.id = a.platform_id
             WHERE a.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public static function requireAccount(int $id): array
    {
        $account = self::accountById($id);
        if ($account === null) {
            throw ApiException::notFound('账号不存在');
        }
        return $account;
    }

    /** 与 [from, to] 有交集的规则，按账号分组。 */
    public static function rulesOverlapping(string $from, string $to): array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT id, account_id, valid_from, valid_to, mode, config_json, created_at, updated_at
             FROM rules
             WHERE valid_from <= ? AND valid_to >= ?
             ORDER BY account_id ASC, valid_from ASC, id ASC'
        );
        $stmt->execute([$to, $from]);
        $grouped = [];
        foreach ($stmt->fetchAll() as $row) {
            $row['config'] = self::decodeJson($row['config_json']) ?: [];
            $grouped[(int) $row['account_id']][] = $row;
        }
        return $grouped;
    }

    public static function rulesOfAccount(int $accountId): array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT id, account_id, valid_from, valid_to, mode, config_json, created_at, updated_at
             FROM rules WHERE account_id = ? ORDER BY valid_from ASC, id ASC'
        );
        $stmt->execute([$accountId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['config'] = self::decodeJson($row['config_json']) ?: [];
        }
        unset($row);
        return $rows;
    }

    /** 覆盖指定日期的规则（可能为空）。 */
    public static function ruleForDate(int $accountId, string $date, ?array $rulesByAccount = null): ?array
    {
        $rules = $rulesByAccount[$accountId] ?? self::rulesOfAccount($accountId);
        foreach ($rules as $rule) {
            if ($rule['valid_from'] <= $date && $rule['valid_to'] >= $date) {
                return $rule;
            }
        }
        return null;
    }

    public static function planFor(int $accountId, string $date, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT id, account_id, plan_date, rule_id, day_type, version, created_at, updated_at
                FROM day_plans WHERE account_id = ? AND plan_date = ?';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = Db::pdo()->prepare($sql);
        $stmt->execute([$accountId, $date]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public static function planById(int $planId, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT id, account_id, plan_date, rule_id, day_type, version, created_at, updated_at
                FROM day_plans WHERE id = ?';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = Db::pdo()->prepare($sql);
        $stmt->execute([$planId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<int, array{id:int, plan_id:int, minute_of_day:int, checked_at:?string}> */
    public static function slotsOf(int $planId, bool $forUpdate = false): array
    {
        $sql = 'SELECT id, plan_id, minute_of_day, checked_at, created_at, updated_at
                FROM slots WHERE plan_id = ? ORDER BY minute_of_day ASC, id ASC';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = Db::pdo()->prepare($sql);
        $stmt->execute([$planId]);
        return $stmt->fetchAll();
    }

    public static function counts(int $planId): array
    {
        $stmt = Db::pdo()->prepare(
            'SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN checked_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS done
             FROM slots WHERE plan_id = ?'
        );
        $stmt->execute([$planId]);
        $row = $stmt->fetch() ?: ['total' => 0, 'done' => 0];
        return ['total' => (int) $row['total'], 'done' => (int) $row['done']];
    }

    public static function decodeJson(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
    }

    public static function encodeJson(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** 百分比：保留至多一位小数，整数时不带小数点。 */
    public static function rate(int $done, int $total): ?string
    {
        if ($total <= 0) {
            return null;
        }
        $rate = round($done * 100 / $total, 1);
        if (abs($rate - round($rate)) < 0.05) {
            return (string) (int) round($rate);
        }
        return number_format($rate, 1, '.', '');
    }

    /** 展示用：把分钟列表转成 HH:mm 列表。 */
    public static function times(array $minutes): array
    {
        return array_map([Clock::class, 'minuteToTime'], $minutes);
    }

    /**
     * 排期/规则变了，AI 提醒和周报的缓存就得作废，下次打开重新生成。
     *
     * @param string|null $date 只失效这一天的提醒和所在周的周报；传 null 全部失效
     */
    public static function invalidateAi(?string $date = null): void
    {
        try {
            $pdo = Db::pdo();
            $now = Clock::utcNow();
            if ($date === null) {
                $pdo->prepare("UPDATE ai_documents SET expires_at = ? WHERE kind IN ('daily', 'weekly')")->execute([$now]);
                return;
            }
            $pdo->prepare("UPDATE ai_documents SET expires_at = ? WHERE kind = 'daily' AND scope_key = ?")
                ->execute([$now, $date]);
            $pdo->prepare("UPDATE ai_documents SET expires_at = ? WHERE kind = 'weekly' AND scope_key = ?")
                ->execute([$now, Clock::mondayOf($date)]);
        } catch (\Throwable $e) {
            // AI 表还没建（老库）时静默跳过，不影响排期本身
        }
    }
}
