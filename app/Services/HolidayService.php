<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AiException;
use App\Core\ApiException;
use App\Core\Clock;
use App\Core\Db;
use App\Core\Schema;

/**
 * 日期算法：法定节假日库 + 四个开关。
 *
 * - holidays 表是「哪些天是法定节假日」的唯一依据，AI 获取或手工添加；
 * - 四个开关决定节假日当天的行为：
 *     ai_fetch         允许用 AI 获取法定节假日（关掉就不能一键获取，也不自动补齐）
 *     skip_notify      节假日不推送提醒（到点提醒、逾期提醒都停）
 *     skip_plan_update 节假日不强制更新排期（自动生成时按休息日处理；手工排的不动）
 *     skip_missed      节假日不计入漏发与完成率
 * - AI 拿到节假日后直接写进特殊日历（calendar_overrides，全局、节假日停更），
 *   已经存在的例外一律不覆盖：账号自己排好的日子优先。
 *
 * 其它服务只调静态方法（policy / isHoliday / datesBetween）：表没建好时安静降级，
 * 不会把排期、提醒、看板弄挂。
 */
final class HolidayService
{
    public const SWITCHES = ['ai_fetch', 'skip_notify', 'skip_plan_update', 'skip_missed'];

    private const DEFAULTS = [
        'ai_fetch' => true,
        'skip_notify' => true,
        'skip_plan_update' => true,
        'skip_missed' => true,
    ];

    /** 一次最多接收多少天节假日：一年正常 30 天上下，留足余量也挡掉模型胡说的长列表。 */
    private const MAX_PER_YEAR = 80;

    private static ?bool $ready = null;
    private static ?array $settingsCache = null;
    private static ?array $datesCache = null;

    public function __construct()
    {
        $this->requireReady();
    }

    private function requireReady(): void
    {
        if (!self::ready()) {
            throw ApiException::unprocessable(
                '日期算法的数据表还没建好：请在 phpMyAdmin 里执行 database/migrations/013_holidays.sql，或给数据库账号建表权限'
            );
        }
    }

    // ------------------------------------------------------------ 静态：给别的服务用

    public static function ready(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }
        try {
            self::$ready = Schema::ensureHolidays();
        } catch (\Throwable $e) {
            self::$ready = false;
        }
        return self::$ready;
    }

    /** 写完数据后清掉本请求内的缓存。 */
    public static function reset(): void
    {
        self::$settingsCache = null;
        self::$datesCache = null;
    }

    /** 某个开关是否打开；表没建好时一律按「关」处理。 */
    public static function policy(string $key): bool
    {
        $row = self::settingsRow();
        return !empty($row[$key]);
    }

    public static function isHoliday(string $date): bool
    {
        $dates = self::allDates();
        return isset($dates[$date]);
    }

    /** 自动生成排期时，这一天是否按法定节假日休息（开关关掉就永远 false）。 */
    public static function isStatutoryRest(string $date): bool
    {
        return self::policy('skip_plan_update') && self::isHoliday($date);
    }

    /** 统计口径：这一天是否不计入漏发与完成率（开关关掉就永远 false）。 */
    public static function isExcludedFromStats(string $date): bool
    {
        return self::policy('skip_missed') && self::isHoliday($date);
    }

    /** @return array<string, string> 区间内的节假日：日期 => 节日名 */
    public static function datesBetween(string $from, string $to): array
    {
        $out = [];
        foreach (self::allDates() as $date => $name) {
            if ($date >= $from && $date <= $to) {
                $out[$date] = $name;
            }
        }
        return $out;
    }

    /** @return array<string, string> 全部节假日：日期 => 节日名 */
    public static function allDates(): array
    {
        if (self::$datesCache !== null) {
            return self::$datesCache;
        }
        $dates = [];
        if (self::ready()) {
            try {
                foreach (Db::pdo()->query('SELECT `date`, name FROM holidays ORDER BY `date` ASC')->fetchAll() as $row) {
                    $dates[(string) $row['date']] = (string) $row['name'];
                }
            } catch (\Throwable $e) {
                $dates = [];
            }
        }
        self::$datesCache = $dates;
        return $dates;
    }

    /** @return array<string, mixed> 开关与上次获取情况（整站一份） */
    public static function settingsRow(): array
    {
        if (self::$settingsCache !== null) {
            return self::$settingsCache;
        }
        $row = self::DEFAULTS;
        $row['last_fetch_year'] = null;
        $row['last_fetch_at'] = null;
        $row['last_fetch_message'] = null;

        if (self::ready()) {
            try {
                $found = Db::pdo()->query('SELECT * FROM holiday_settings WHERE id = 1')->fetch();
                if ($found !== false) {
                    foreach (self::SWITCHES as $key) {
                        $row[$key] = (bool) (int) ($found[$key] ?? 0);
                    }
                    $row['last_fetch_year'] = $found['last_fetch_year'] === null ? null : (int) $found['last_fetch_year'];
                    $row['last_fetch_at'] = $found['last_fetch_at'] === null ? null : (string) $found['last_fetch_at'];
                    $row['last_fetch_message'] = $found['last_fetch_message'] === null ? null : (string) $found['last_fetch_message'];
                }
            } catch (\Throwable $e) {
                // 读不到就全部按「关」处理：宁可少做，不可多做
                foreach (self::SWITCHES as $key) {
                    $row[$key] = false;
                }
            }
        } else {
            // 表都没建好：四个开关一律当关，排期、提醒、统计保持原样
            foreach (self::SWITCHES as $key) {
                $row[$key] = false;
            }
        }

        self::$settingsCache = $row;
        return $row;
    }

    // ------------------------------------------------------------ 设置

    public function settings(): array
    {
        $row = self::settingsRow();
        return [
            'ai_fetch' => (bool) $row['ai_fetch'],
            'skip_notify' => (bool) $row['skip_notify'],
            'skip_plan_update' => (bool) $row['skip_plan_update'],
            'skip_missed' => (bool) $row['skip_missed'],
            'last_fetch_year' => $row['last_fetch_year'],
            'last_fetch_at' => Clock::toBeijing($row['last_fetch_at']),
            'last_fetch_message' => $row['last_fetch_message'],
        ];
    }

    public function saveSettings(array $payload): array
    {
        $current = $this->settings();
        $next = [];
        foreach (self::SWITCHES as $key) {
            if (!array_key_exists($key, $payload)) {
                $next[$key] = $current[$key];
                continue;
            }
            $next[$key] = $this->boolValue($payload[$key], $key);
        }

        $now = Clock::utcNow();
        Db::pdo()->prepare(
            'INSERT INTO holiday_settings (id, ai_fetch, skip_notify, skip_plan_update, skip_missed, updated_at)
             VALUES (1, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE ai_fetch = VALUES(ai_fetch), skip_notify = VALUES(skip_notify),
                                     skip_plan_update = VALUES(skip_plan_update), skip_missed = VALUES(skip_missed),
                                     updated_at = VALUES(updated_at)'
        )->execute([
            $next['ai_fetch'] ? 1 : 0,
            $next['skip_notify'] ? 1 : 0,
            $next['skip_plan_update'] ? 1 : 0,
            $next['skip_missed'] ? 1 : 0,
            $now,
        ]);

        self::reset();
        CalendarService::resetCache();
        $after = $this->settings();
        AuditService::log('holiday.settings', 'holiday', '1', '修改日期算法开关', $current, $after);
        return $after;
    }

    // ------------------------------------------------------------ 节假日库

    /** @return array<int, array> */
    public function listHolidays(?int $year = null): array
    {
        $pdo = Db::pdo();
        $sql = 'SELECT h.id, h.`date`, h.name, h.source, h.created_at, h.updated_at,
                       (SELECT COUNT(*) FROM calendar_overrides c
                         WHERE c.account_id = 0 AND c.`date` = h.`date` AND c.type = ?) AS in_calendar
                FROM holidays h';
        $params = [CalendarService::TYPE_HOLIDAY];
        if ($year !== null) {
            $sql .= ' WHERE h.`date` >= ? AND h.`date` <= ?';
            $params[] = $year . '-01-01';
            $params[] = $year . '-12-31';
        }
        $sql .= ' ORDER BY h.`date` ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'date' => (string) $row['date'],
                'name' => (string) $row['name'],
                'source' => (string) $row['source'],
                'source_label' => (string) $row['source'] === 'manual' ? '手工添加' : 'AI 获取',
                'in_calendar' => ((int) $row['in_calendar']) > 0,
                'weekday' => Clock::weekdayLabel(Clock::weekday((string) $row['date'])),
            ];
        }
        return $out;
    }

    /** 已有年份（给前端做年份下拉）。 */
    public function years(): array
    {
        $rows = Db::pdo()->query('SELECT DISTINCT YEAR(`date`) AS y FROM holidays ORDER BY y ASC')->fetchAll();
        $years = [];
        foreach ($rows as $row) {
            $years[] = (int) $row['y'];
        }
        $now = (int) substr(Clock::today(), 0, 4);
        if (!in_array($now, $years, true)) {
            $years[] = $now;
        }
        sort($years);
        return $years;
    }

    /** 手工加一天节假日：进节假日库，同时写进特殊日历（已有的例外不覆盖）。 */
    public function add(array $payload): array
    {
        $date = $payload['date'] ?? null;
        if (!is_string($date) || !Clock::isValidDate($date)) {
            throw ApiException::unprocessable('日期格式不正确');
        }
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            $name = '法定节假日';
        }
        if (mb_strlen($name) > 64) {
            throw ApiException::unprocessable('节日名最多 64 个字');
        }

        $pdo = Db::pdo();
        $exists = $pdo->prepare('SELECT id FROM holidays WHERE `date` = ?');
        $exists->execute([$date]);
        if ($exists->fetch() !== false) {
            throw ApiException::unprocessable($date . ' 已经在节假日库里了');
        }

        $now = Clock::utcNow();
        $pdo->prepare(
            'INSERT INTO holidays (`date`, name, source, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([$date, $name, 'manual', $now, $now]);
        $id = (int) $pdo->lastInsertId();

        self::reset();
        $calendar = $this->writeCalendar([$date => $name]);
        $rebuilt = $this->rebuildFuture([$date]);

        AuditService::log('holiday.add', 'holiday', (string) $id, '添加法定节假日：' . $date . ' ' . $name, null, ['date' => $date, 'name' => $name]);
        return [
            'holiday' => [
                'id' => $id,
                'date' => $date,
                'name' => $name,
                'source' => 'manual',
                'source_label' => '手工添加',
                'in_calendar' => in_array($date, $calendar['written'], true),
                'weekday' => Clock::weekdayLabel(Clock::weekday($date)),
            ],
            'calendar' => $calendar,
            'rebuilt' => $rebuilt,
        ];
    }

    /** 删一天节假日：顺带把 AI / 手工写进特殊日历的全局「节假日停更」去掉（备注对得上才删）。 */
    public function remove(int $id): array
    {
        if ($id <= 0) {
            throw ApiException::unprocessable('节假日编号不正确');
        }
        $pdo = Db::pdo();
        $stmt = $pdo->prepare('SELECT id, `date`, name FROM holidays WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw ApiException::notFound('节假日不存在');
        }
        $date = (string) $row['date'];
        $name = (string) $row['name'];

        $pdo->prepare('DELETE FROM holidays WHERE id = ?')->execute([$id]);
        self::reset();

        $calendarRemoved = false;
        $del = $pdo->prepare(
            'DELETE FROM calendar_overrides WHERE account_id = 0 AND `date` = ? AND type = ? AND note = ?'
        );
        $del->execute([$date, CalendarService::TYPE_HOLIDAY, $name]);
        $calendarRemoved = $del->rowCount() > 0;
        if ($calendarRemoved) {
            CalendarService::resetCache();
        }

        $rebuilt = $calendarRemoved ? $this->rebuildFuture([$date]) : ['days' => 0, 'accounts' => 0];

        AuditService::log('holiday.delete', 'holiday', (string) $id, '删除法定节假日：' . $date . ' ' . $name, ['date' => $date, 'name' => $name], null);
        return [
            'deleted' => true,
            'id' => $id,
            'date' => $date,
            'calendar_removed' => $calendarRemoved,
            'rebuilt' => $rebuilt,
        ];
    }

    // ------------------------------------------------------------ AI 获取

    /**
     * 让模型给出某一年的法定节假日，写进节假日库和特殊日历。
     *
     * @return array<string, mixed>
     */
    public function fetchFromAi(int $year): array
    {
        if ($year < 2000 || $year > 2100) {
            throw ApiException::unprocessable('年份不正确');
        }
        if (!$this->settings()['ai_fetch']) {
            throw ApiException::unprocessable('「AI 自动获取节假日」开关是关的，先打开再获取');
        }

        $channels = new AiChannelService();
        $channel = $channels->resolveForUse();
        if ($channel === null) {
            throw ApiException::unprocessable('还没有可用的 AI 通道：先到系统设置的「AI 模型通道」里配一个并启用');
        }

        if (function_exists('set_time_limit')) {
            // 稳妥版调用最多试 3 次，每次最多 120 秒
            @set_time_limit(400);
        }

        $system = '你是中国法定节假日数据助手。只输出 JSON，不要任何解释文字、不要代码块标记。';
        $user = '请列出 ' . $year . ' 年中国大陆的法定节假日（实际放假的日子，含调休放假日；不要列调休上班的周末）。'
            . '严格按这个格式输出：{"holidays":[{"date":"YYYY-MM-DD","name":"节日名"}]}。'
            . '日期必须落在 ' . $year . ' 年内，name 用中文短名（如 元旦、春节、国庆节）。';

        try {
            // 不再自己压 Max Tokens（压到 2000 会把深度思考模型的额度吃光，只回思考不回答案）；
            // 空回答或被截断时 AiClient 会自动换姿势重试
            $res = AiClient::chatRobust($channel, $system, $user, ['timeout' => 120, 'allow_reasoning' => true]);
        } catch (AiException $e) {
            AiUsageService::record(
                (int) $channel['id'],
                (string) $channel['name'],
                'holidays',
                (string) $channel['model'],
                [],
                false,
                $e->getMessage(),
                0
            );
            $this->rememberFetch($year, '模型调用失败：' . $e->getMessage());
            throw ApiException::unprocessable('模型调用失败：' . $e->getMessage());
        }

        AiUsageService::record(
            (int) $channel['id'],
            (string) $channel['name'],
            'holidays',
            (string) $res['model'],
            $res['usage'],
            true,
            null,
            (int) $res['duration_ms']
        );

        $list = $this->parseHolidays((string) $res['text'], $year);
        if ($list === []) {
            $hint = !empty($res['partial'])
                ? '模型的回答被 Max Tokens 截断了，没拿到完整的日期表。请到「AI 模型通道」把 Max Tokens 调大（建议 8000 以上），或关掉深度思考后再试。'
                : '可以再试一次，或手工添加。';
            $this->rememberFetch($year, '模型没有返回可用的节假日日期');
            throw ApiException::unprocessable('模型没有返回可用的节假日日期：' . $hint);
        }

        $pdo = Db::pdo();
        $now = Clock::utcNow();
        $insert = $pdo->prepare(
            'INSERT INTO holidays (`date`, name, source, created_at, updated_at) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE name = VALUES(name), source = VALUES(source), updated_at = VALUES(updated_at)'
        );
        foreach ($list as $date => $name) {
            $insert->execute([$date, $name, 'ai', $now, $now]);
        }

        self::reset();
        $calendar = $this->writeCalendar($list);
        $rebuilt = $this->rebuildFuture(array_keys($list));

        $message = 'AI 获取到 ' . count($list) . ' 天，写入特殊日历 ' . count($calendar['written']) . ' 天';
        if ($calendar['kept'] !== []) {
            $message .= '，' . count($calendar['kept']) . ' 天已有例外没覆盖';
        }
        $this->rememberFetch($year, $message);
        Repo::invalidateAi(null);

        AuditService::log(
            'holiday.ai',
            'holiday',
            (string) $year,
            'AI 获取 ' . $year . ' 年法定节假日：' . $message,
            null,
            ['year' => $year, 'dates' => array_keys($list)]
        );

        return [
            'year' => $year,
            'holidays' => $this->listHolidays($year),
            'fetched' => count($list),
            'calendar' => $calendar,
            'rebuilt' => $rebuilt,
            'message' => $message,
            'model' => (string) $res['model'],
        ];
    }

    // ------------------------------------------------------------ 内部

    /** 把节假日写进特殊日历：全局（全部账号）、节假日停更；已有的例外一律不覆盖。 */
    private function writeCalendar(array $dates): array
    {
        $written = [];
        $kept = [];
        if ($dates === []) {
            return ['written' => $written, 'kept' => $kept];
        }
        $pdo = Db::pdo();
        $now = Clock::utcNow();
        $check = $pdo->prepare('SELECT id FROM calendar_overrides WHERE account_id = 0 AND `date` = ?');
        $insert = $pdo->prepare(
            'INSERT INTO calendar_overrides (account_id, `date`, type, config_json, note, created_at, updated_at)
             VALUES (0, ?, ?, NULL, ?, ?, ?)'
        );
        foreach ($dates as $date => $name) {
            $check->execute([$date]);
            if ($check->fetch() !== false) {
                $kept[] = $date;
                continue;
            }
            $insert->execute([$date, CalendarService::TYPE_HOLIDAY, $name, $now, $now]);
            $written[] = $date;
        }
        CalendarService::resetCache();
        return ['written' => $written, 'kept' => $kept];
    }

    /** 未来的日子按新安排重建：勾选过、手动改过的排期不动。 */
    private function rebuildFuture(array $dates): array
    {
        $today = Clock::today();
        $future = array_values(array_filter($dates, static fn (string $d): bool => $d >= $today));
        if ($future === []) {
            return ['days' => 0, 'accounts' => 0];
        }
        $accountIds = [];
        foreach (Repo::accounts(false) as $account) {
            if (($account['status'] ?? '') === 'active') {
                $accountIds[] = (int) $account['id'];
            }
        }
        if ($accountIds === []) {
            return ['days' => count($future), 'accounts' => 0];
        }

        $plans = new PlanService();
        $touched = 0;
        foreach ($future as $date) {
            foreach ($accountIds as $accountId) {
                try {
                    $plans->rebuildDay($accountId, $date);
                    $touched++;
                } catch (\Throwable $e) {
                    // 某一天重建失败不影响其它天：排期本身没被破坏，下次补齐会再处理
                }
            }
        }
        return ['days' => count($future), 'accounts' => $touched];
    }

    /** 记下这次获取的结果：设置页要显示，也用来避免自动获取太频繁。 */
    private function rememberFetch(int $year, string $message): void
    {
        try {
            Db::pdo()->prepare(
                'INSERT INTO holiday_settings (id, ai_fetch, skip_notify, skip_plan_update, skip_missed, last_fetch_year, last_fetch_at, last_fetch_message, updated_at)
                 VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE last_fetch_year = VALUES(last_fetch_year), last_fetch_at = VALUES(last_fetch_at),
                                         last_fetch_message = VALUES(last_fetch_message), updated_at = VALUES(updated_at)'
            )->execute([
                self::policy('ai_fetch') ? 1 : 0,
                self::policy('skip_notify') ? 1 : 0,
                self::policy('skip_plan_update') ? 1 : 0,
                self::policy('skip_missed') ? 1 : 0,
                $year,
                Clock::utcNow(),
                mb_substr($message, 0, 250),
                Clock::utcNow(),
            ]);
            self::reset();
        } catch (\Throwable $e) {
            // 记不上不影响本次结果
        }
    }

    /** 从模型回答里抠出 JSON，整理成 日期 => 节日名。 */
    private function parseHolidays(string $text, int $year): array
    {
        $raw = trim($text);
        $raw = preg_replace('/^```[a-zA-Z]*\s*|\s*```$/u', '', $raw) ?? $raw;

        // 先按整段试；模型偶尔会在 JSON 前后带一句说明，再按第一个 { 或 [ 到最后一个 } 或 ] 截出来
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            $start = strcspn($raw, '{[');
            $endBrace = strrpos($raw, '}');
            $endBracket = strrpos($raw, ']');
            $end = max($endBrace === false ? -1 : $endBrace, $endBracket === false ? -1 : $endBracket);
            if ($start >= strlen($raw) || $end <= $start) {
                return [];
            }
            $json = json_decode(substr($raw, $start, $end - $start + 1), true);
        }
        if (!is_array($json)) {
            return [];
        }

        if (isset($json['holidays']) && is_array($json['holidays'])) {
            $items = $json['holidays'];
        } elseif (isset($json['date'])) {
            $items = [$json]; // 模型只给了一天
        } else {
            $items = $json; // 顶层就是数组
        }
        if (!is_array($items)) {
            return [];
        }

        $out = [];
        foreach ($items as $item) {
            if (count($out) >= self::MAX_PER_YEAR) {
                break;
            }
            if (!is_array($item)) {
                continue;
            }
            $date = isset($item['date']) ? trim((string) $item['date']) : '';
            if (!Clock::isValidDate($date) || (int) substr($date, 0, 4) !== $year) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? ''));
            if ($name === '') {
                $name = '法定节假日';
            }
            if (mb_strlen($name) > 64) {
                $name = mb_substr($name, 0, 64);
            }
            $out[$date] = $name;
        }
        ksort($out);
        return $out;
    }

    private function boolValue($value, string $key): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_string($value)) {
            $filtered = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($filtered !== null) {
                return $filtered;
            }
        }
        throw ApiException::unprocessable('开关 ' . $key . ' 只能是开或关');
    }
}
