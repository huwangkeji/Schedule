<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Db;
use App\Support\TimeGen;

/**
 * 特殊日历：某一天的例外安排。
 *
 * - holiday 节假日停更：当天不生成排期，生成一条休息日计划，不计入漏发；
 * - boost   大促加更：只改条数（可选改时间段），其余沿用账号当天的规则；
 * - custom  自定义当天：完全按给的一份规则配置生成。
 *
 * account_id = 0 表示「全部账号」，账号级例外优先于全局。
 */
final class CalendarService
{
    public const TYPE_HOLIDAY = 'holiday';
    public const TYPE_BOOST = 'boost';
    public const TYPE_CUSTOM = 'custom';

    public const TYPES = [self::TYPE_HOLIDAY, self::TYPE_BOOST, self::TYPE_CUSTOM];

    public const TYPE_LABELS = [
        self::TYPE_HOLIDAY => '节假日停更',
        self::TYPE_BOOST => '大促加更',
        self::TYPE_CUSTOM => '自定义当天',
    ];

    /** 本请求内的全表缓存：表很小，生成排期时按天查会反复用到。 */
    private static ?array $cache = null;

    public static function resetCache(): void
    {
        self::$cache = null;
    }

    private function maxCount(): int
    {
        return (int) Config::get('max_daily_count', 100);
    }

    /** 全表（已按日期排序）。表还没建时当作没有任何例外，不影响生成逻辑。 */
    private function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $rows = [];
        try {
            $stmt = Db::pdo()->query(
                'SELECT id, account_id, `date`, type, config_json, note, created_at, updated_at
                 FROM calendar_overrides
                 ORDER BY `date` ASC, account_id ASC, id ASC'
            );
            foreach ($stmt->fetchAll() as $row) {
                $rows[] = $this->present($row);
            }
        } catch (\PDOException $e) {
            // 没跑 006 迁移时安静降级：按「没有任何例外」处理
            $rows = [];
        }
        self::$cache = $rows;
        return $rows;
    }

    private function present(array $row): array
    {
        $config = Repo::decodeJson($row['config_json'] ?? null);
        return [
            'id' => (int) $row['id'],
            'account_id' => (int) $row['account_id'],
            'date' => (string) $row['date'],
            'type' => (string) $row['type'],
            'type_label' => self::TYPE_LABELS[(string) $row['type']] ?? (string) $row['type'],
            'config' => is_array($config) ? $config : [],
            'note' => (string) ($row['note'] ?? ''),
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /** 某账号某天的例外：账号级优先，其次全局。 */
    public function resolve(int $accountId, string $date): ?array
    {
        $global = null;
        foreach ($this->all() as $row) {
            if ($row['date'] !== $date) {
                continue;
            }
            if ($row['account_id'] === $accountId) {
                return $row;
            }
            if ($row['account_id'] === 0 && $global === null) {
                $global = $row;
            }
        }
        return $global;
    }

    /**
     * 区间内的例外。传账号时同时返回该账号自己的和全局的。
     */
    public function listFor(string $from, string $to, ?int $accountId = null): array
    {
        if (!Clock::isValidDate($from) || !Clock::isValidDate($to)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        if ($from > $to) {
            throw ApiException::unprocessable('开始日期不能晚于结束日期');
        }
        $out = [];
        foreach ($this->all() as $row) {
            if ($row['date'] < $from || $row['date'] > $to) {
                continue;
            }
            if ($accountId !== null && $row['account_id'] !== 0 && $row['account_id'] !== $accountId) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    public function find(int $id): ?array
    {
        foreach ($this->all() as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    /**
     * 新增或覆盖某账号某天的例外（同账号同一天只保留一条）。
     */
    public function upsert(array $payload): array
    {
        $accountId = (int) ($payload['account_id'] ?? 0);
        if ($accountId < 0) {
            throw ApiException::unprocessable('账号不正确');
        }
        $accountName = '全部账号';
        if ($accountId > 0) {
            $accountName = (string) Repo::requireAccount($accountId)['name'];
        }

        $date = $payload['date'] ?? null;
        if (!is_string($date) || !Clock::isValidDate($date)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        if ($date < Clock::today()) {
            throw ApiException::unprocessable('过去的日期不能再设置例外，历史只能查看');
        }

        $type = strtolower(trim((string) ($payload['type'] ?? self::TYPE_HOLIDAY)));
        if (!in_array($type, self::TYPES, true)) {
            throw ApiException::unprocessable('例外类型不正确');
        }

        $note = trim((string) ($payload['note'] ?? ''));
        if (mb_strlen($note) > 255) {
            throw ApiException::unprocessable('备注最多 255 个字');
        }

        $config = $this->normalizeOverrideConfig($type, $payload['config'] ?? null);
        $now = Clock::utcNow();
        $pdo = Db::pdo();

        $id = Db::tx(function () use ($pdo, $accountId, $date, $type, $config, $note, $now): int {
            $stmt = $pdo->prepare('SELECT id FROM calendar_overrides WHERE account_id = ? AND `date` = ? FOR UPDATE');
            $stmt->execute([$accountId, $date]);
            $existing = $stmt->fetch();
            if ($existing !== false) {
                $pdo->prepare(
                    'UPDATE calendar_overrides SET type = ?, config_json = ?, note = ?, updated_at = ? WHERE id = ?'
                )->execute([$type, $config === [] ? null : Repo::encodeJson($config), $note, $now, (int) $existing['id']]);
                return (int) $existing['id'];
            }
            $pdo->prepare(
                'INSERT INTO calendar_overrides (account_id, `date`, type, config_json, note, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$accountId, $date, $type, $config === [] ? null : Repo::encodeJson($config), $note, $now, $now]);
            return (int) $pdo->lastInsertId();
        });

        self::$cache = null;
        $row = $this->find($id);
        if ($row === null) {
            throw ApiException::notFound('例外不存在');
        }
        $row['account_name'] = $accountName;
        AuditService::log(
            'calendar.upsert',
            'calendar',
            (string) $id,
            '设置特殊日历：' . $date . ' ' . $accountName . '「' . $row['type_label'] . '」',
            null,
            [
                'date' => $date,
                'account_id' => $accountId,
                'account_name' => $accountName,
                'type' => $type,
                'config' => $row['config'],
                'note' => $note,
            ]
        );
        return $row;
    }

    public function delete(int $id): array
    {
        $row = $this->find($id);
        if ($row === null) {
            throw ApiException::notFound('例外不存在');
        }
        Db::pdo()->prepare('DELETE FROM calendar_overrides WHERE id = ?')->execute([$id]);
        self::$cache = null;
        AuditService::log(
            'calendar.delete',
            'calendar',
            (string) $id,
            '删除特殊日历：' . $row['date'] . '（' . $row['type_label'] . '）',
            ['date' => $row['date'], 'account_id' => $row['account_id'], 'type' => $row['type'], 'note' => $row['note']],
            null
        );
        return ['deleted' => true, 'id' => $id, 'date' => $row['date'], 'account_id' => $row['account_id']];
    }

    /** 删除账号时顺手清掉它的例外（全局的不动）。 */
    public function deleteForAccount(int $accountId): int
    {
        $stmt = Db::pdo()->prepare('DELETE FROM calendar_overrides WHERE account_id = ?');
        $stmt->execute([$accountId]);
        self::$cache = null;
        return $stmt->rowCount();
    }

    /** 校验并规范化例外当天的配置。 */
    private function normalizeOverrideConfig(string $type, $raw): array
    {
        if ($type === self::TYPE_HOLIDAY) {
            return [];
        }
        if (!is_array($raw)) {
            throw ApiException::unprocessable('请填写这一天的安排');
        }
        if ($type === self::TYPE_BOOST) {
            $count = $raw['count'] ?? null;
            if (!is_numeric($count) || (int) $count != $count || (int) $count < 1) {
                throw ApiException::unprocessable('加更条数必须是不小于 1 的整数');
            }
            if ((int) $count > $this->maxCount()) {
                throw ApiException::unprocessable('加更条数不能超过 ' . $this->maxCount() . ' 条');
            }
            $cfg = ['count' => (int) $count];
            if (isset($raw['start']) && $raw['start'] !== '' && $raw['start'] !== null) {
                $cfg['start'] = TimeGen::toMinute($raw['start'], '开始时间');
            }
            if (isset($raw['end']) && $raw['end'] !== '' && $raw['end'] !== null) {
                $cfg['end'] = TimeGen::toMinute($raw['end'], '结束时间');
            }
            if (isset($cfg['start'], $cfg['end']) && $cfg['start'] > $cfg['end']) {
                throw ApiException::unprocessable('开始时间不能晚于结束时间');
            }
            return $cfg;
        }
        // custom：一整套规则配置
        return TimeGen::normalizeConfig($raw, $this->maxCount());
    }

    /**
     * 把例外叠到当天生效的配置上（weekdays 已由调用方解析过）。
     *
     * @return array{config: array, error: ?string}
     */
    public function applyTo(array $config, array $override): array
    {
        $type = (string) ($override['type'] ?? '');
        $own = is_array($override['config'] ?? null) ? $override['config'] : [];

        if ($type === self::TYPE_BOOST) {
            $mode = (string) ($config['mode'] ?? TimeGen::MODE_EVEN);
            if ($mode === TimeGen::MODE_MANUAL) {
                return [
                    'config' => $config,
                    'error' => '这条规则是「指定时间」，没法直接加更；请把这一天的例外改成「自定义当天」并给出时间列表',
                ];
            }
            $cfg = $config;
            unset($cfg['weekdays']);
            $cfg['count'] = (int) ($own['count'] ?? $cfg['count'] ?? 1);
            if (isset($own['start'])) {
                $cfg['start'] = (int) $own['start'];
            }
            if (isset($own['end'])) {
                $cfg['end'] = (int) $own['end'];
            } elseif ($mode === TimeGen::MODE_FIXED) {
                $cfg['end'] = min(1439, (int) $cfg['start'] + ((int) $cfg['count'] - 1) * (int) $cfg['interval']);
            }
            return ['config' => $cfg, 'error' => null];
        }

        if ($type === self::TYPE_CUSTOM) {
            $cfg = $own;
            // 错峰按账号自己的规则算，例外当天不改变错峰参与情况
            $cfg['stagger_enabled'] = (bool) ($config['stagger_enabled'] ?? false);
            $cfg['stagger_offset'] = (int) ($config['stagger_offset'] ?? 0);
            return ['config' => $cfg, 'error' => null];
        }

        return ['config' => $config, 'error' => null];
    }
}
