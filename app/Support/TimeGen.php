<?php
declare(strict_types=1);

namespace App\Support;

use App\Core\ApiException;
use App\Core\Clock;

/**
 * 发布时间计算（北京时间，精确到分钟）。
 *
 * 约定：开始、结束时间换算成当天第 S、E 分钟；计划条数 N；时间范围包含两端；
 * 同一账号同一天不允许出现重复分钟。生成失败时返回错误说明，绝不静默删条或跨天。
 */
final class TimeGen
{
    public const MODE_EVEN = 'even';
    public const MODE_FIXED = 'fixed';
    public const MODE_RANDOM = 'random';
    public const MODE_MANUAL = 'manual';

    public const MODES = [self::MODE_EVEN, self::MODE_FIXED, self::MODE_RANDOM, self::MODE_MANUAL];

    public const MODE_LABELS = [
        self::MODE_EVEN => '均匀分配',
        self::MODE_FIXED => '固定间隔',
        self::MODE_RANDOM => '随机间隔',
        self::MODE_MANUAL => '指定时间',
    ];

    /** ISO 星期：1 = 周一 … 7 = 周日。 */
    public const WEEKDAY_LABELS = [
        1 => '周一',
        2 => '周二',
        3 => '周三',
        4 => '周四',
        5 => '周五',
        6 => '周六',
        7 => '周日',
    ];

    /** 最多允许几套星期规则（一周七天，最多七套）。 */
    public const MAX_WEEKDAY_SETS = 7;

    /** 读取已入库配置时用的条数上限（保存期已经按真实上限校验过）。 */
    private const RUNTIME_MAX_COUNT = 100000;

    /**
     * 规范化按星期的差异化规则。
     *
     * 传入形如：
     *   [{days:[1,2,3,4,5], count:3, start:'08:00', end:'21:00'}, {days:[6,7], count:1}]
     * 未填的字段沿用基础规则；星期没被任何一套覆盖时，同样按基础规则执行。
     * 留空表示「每天一样」，返回空数组。
     */
    public static function normalizeWeekdays($raw, int $maxCount, array $base): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        if (!is_array($raw)) {
            throw ApiException::unprocessable('星期规则格式不正确');
        }
        $raw = array_values($raw);
        if (count($raw) > self::MAX_WEEKDAY_SETS) {
            throw ApiException::unprocessable('星期规则最多 ' . self::MAX_WEEKDAY_SETS . ' 套');
        }

        $sets = [];
        $used = [];
        foreach ($raw as $index => $set) {
            $no = $index + 1;
            if (!is_array($set)) {
                throw ApiException::unprocessable("第 {$no} 套星期规则格式不正确");
            }
            $days = $set['days'] ?? null;
            if (!is_array($days) || $days === []) {
                throw ApiException::unprocessable("第 {$no} 套星期规则没有选择星期");
            }
            $list = [];
            foreach (array_values($days) as $day) {
                if (!is_numeric($day) || (int) $day != $day || (int) $day < 1 || (int) $day > 7) {
                    throw ApiException::unprocessable("第 {$no} 套星期规则的星期只能是 1 到 7");
                }
                $day = (int) $day;
                if (isset($used[$day])) {
                    throw ApiException::unprocessable(
                        self::WEEKDAY_LABELS[$day] . ' 被第 ' . $used[$day] . ' 套和第 ' . $no . ' 套规则重复指定'
                    );
                }
                $used[$day] = $no;
                $list[] = $day;
            }
            sort($list);

            $hasTimes = isset($set['times']) && is_array($set['times']) && $set['times'] !== [];
            if (!$hasTimes && !isset($set['count'])) {
                throw ApiException::unprocessable("第 {$no} 套星期规则缺少每日条数");
            }

            $merged = self::mergeWeekdaySet($base, $set, $maxCount, $no);
            self::assertGeneratable($merged);

            $entry = ['days' => $list];
            if ($hasTimes) {
                $entry['times'] = $merged['times'];
            } else {
                $entry['count'] = (int) $merged['count'];
            }
            // 只有真的和基础规则不一样才记下来，页面回显更干净
            if ((int) $merged['start'] !== (int) $base['start']) {
                $entry['start'] = (int) $merged['start'];
            }
            if ((int) $merged['end'] !== (int) $base['end']) {
                $entry['end'] = (int) $merged['end'];
            }
            $sets[] = $entry;
        }

        return $sets;
    }

    /** 把一套星期规则叠到基础配置上，得到那天真正生效的配置。 */
    private static function mergeWeekdaySet(array $base, array $set, int $maxCount, int $no): array
    {
        $cfg = $base;
        unset($cfg['weekdays']);
        // 读取已入库配置时没有序号，报错文案里按第 1 套显示
        $no = $no > 0 ? $no : 1;

        $times = $set['times'] ?? null;
        if (is_array($times) && $times !== []) {
            if (count($times) > $maxCount) {
                throw ApiException::unprocessable("第 {$no} 套星期规则的发布时间不能超过 {$maxCount} 个");
            }
            $list = [];
            $seen = [];
            foreach (array_values($times) as $i => $t) {
                $minute = self::toMinute($t, "第 {$no} 套星期规则的第 " . ($i + 1) . ' 个时间');
                if (isset($seen[$minute])) {
                    throw ApiException::unprocessable(
                        '第 ' . $no . ' 套星期规则里时间 ' . Clock::minuteToTime($minute) . ' 重复'
                    );
                }
                $seen[$minute] = true;
                $list[] = $minute;
            }
            sort($list);
            $cfg['mode'] = self::MODE_MANUAL;
            $cfg['times'] = $list;
            $cfg['count'] = count($list);
            $cfg['start'] = $list[0];
            $cfg['end'] = $list[count($list) - 1];
            $cfg['interval'] = null;
            $cfg['rand_min'] = null;
            $cfg['rand_max'] = null;
            foreach ($list as $minute) {
                if ($minute > (int) $cfg['latest']) {
                    throw ApiException::unprocessable(
                        '第 ' . $no . ' 套星期规则的发布时间 ' . self::label($minute) .
                        ' 晚于最晚允许时间 ' . self::label((int) $cfg['latest'])
                    );
                }
            }
            return $cfg;
        }

        if (isset($set['count'])) {
            if (($cfg['mode'] ?? '') === self::MODE_MANUAL) {
                throw ApiException::unprocessable(
                    '基础规则是「指定时间」，按星期调整时请直接给那一天的时间列表（times）'
                );
            }
            $count = $set['count'];
            if (!is_numeric($count) || (int) $count != $count || (int) $count < 1) {
                throw ApiException::unprocessable("第 {$no} 套星期规则的每日条数必须是不小于 1 的整数");
            }
            if ((int) $count > $maxCount) {
                throw ApiException::unprocessable("第 {$no} 套星期规则的每日条数不能超过 {$maxCount} 条");
            }
            $cfg['count'] = (int) $count;
        }
        if (isset($set['start']) && $set['start'] !== '' && $set['start'] !== null) {
            $cfg['start'] = self::toMinute($set['start'], "第 {$no} 套星期规则的开始时间");
        }
        if (isset($set['end']) && $set['end'] !== '' && $set['end'] !== null) {
            $cfg['end'] = self::toMinute($set['end'], "第 {$no} 套星期规则的结束时间");
        }
        // 固定间隔模式下「结束时间」是推出来的：条数变了就得跟着重新推
        if (($cfg['mode'] ?? '') === self::MODE_FIXED && !isset($set['end'])) {
            $cfg['end'] = min(1439, (int) $cfg['start'] + ((int) $cfg['count'] - 1) * (int) $cfg['interval']);
        }

        return $cfg;
    }

    /** 某一天是周几（1 = 周一 … 7 = 周日）。 */
    public static function weekdayOf(string $date): int
    {
        $ts = strtotime($date . ' 12:00:00');
        if ($ts === false) {
            return 1;
        }
        return (int) date('N', $ts);
    }

    /**
     * 取出某天真正生效的配置：命中的星期规则叠在基础配置上。
     * 没有星期规则、或那天没被任何一套覆盖时，原样返回。
     */
    public static function forDate(array $cfg, string $date): array
    {
        $sets = $cfg['weekdays'] ?? [];
        if (!is_array($sets) || $sets === []) {
            return $cfg;
        }
        $weekday = self::weekdayOf($date);
        foreach ($sets as $set) {
            if (!is_array($set)) {
                continue;
            }
            $days = $set['days'] ?? [];
            if (!is_array($days) || !in_array($weekday, array_map('intval', $days), true)) {
                continue;
            }
            $base = $cfg;
            unset($base['weekdays']);
            // 已入库的配置在保存期校验过，这里给一个足够大的上限，只为复用同一套合并逻辑
            return self::mergeWeekdaySet($base, $set, self::RUNTIME_MAX_COUNT, 0);
        }
        return $cfg;
    }

    /** 星期规则的一句话摘要，追加在规则说明后面。 */
    public static function describeWeekdays(array $cfg): string
    {
        $sets = $cfg['weekdays'] ?? [];
        if (!is_array($sets) || $sets === []) {
            return '';
        }
        $parts = [];
        foreach ($sets as $set) {
            if (!is_array($set) || empty($set['days'])) {
                continue;
            }
            $days = array_map('intval', (array) $set['days']);
            sort($days);
            $label = self::dayRangeLabel($days);
            if (isset($set['times']) && is_array($set['times']) && $set['times'] !== []) {
                $times = array_map([Clock::class, 'minuteToTime'], array_map('intval', $set['times']));
                $parts[] = $label . ' ' . implode('、', $times);
                continue;
            }
            $text = $label . ' ' . (int) ($set['count'] ?? 0) . ' 条';
            $start = isset($set['start']) ? (int) $set['start'] : null;
            $end = isset($set['end']) ? (int) $set['end'] : null;
            if ($start !== null || $end !== null) {
                $baseStart = (int) ($cfg['start'] ?? 0);
                $baseEnd = (int) ($cfg['end'] ?? 1439);
                $text .= '（' . Clock::minuteToTime($start ?? $baseStart) . ' 至 ' .
                    Clock::minuteToTime($end ?? $baseEnd) . '）';
            }
            $parts[] = $text;
        }
        return $parts === [] ? '' : '；按星期：' . implode('，', $parts);
    }

    /** [1,2,3,4,5] → 周一至周五；[6,7] → 周六周日；[1] → 周一。 */
    private static function dayRangeLabel(array $days): string
    {
        $days = array_values(array_unique(array_map('intval', $days)));
        sort($days);
        $names = array_map(static fn (int $d): string => self::WEEKDAY_LABELS[$d] ?? (string) $d, $days);
        if (count($days) >= 2) {
            $continuous = true;
            for ($i = 1, $n = count($days); $i < $n; $i++) {
                if ($days[$i] !== $days[$i - 1] + 1) {
                    $continuous = false;
                    break;
                }
            }
            if ($continuous) {
                return $names[0] . '至' . $names[count($names) - 1];
            }
        }
        return implode('', $names);
    }

    /**
     * 规范化并做表单级校验。结构性问题直接抛 422；容量、冲突等生成期问题由 generate 返回。
     */
    public static function normalizeConfig(array $raw, int $maxCount): array
    {
        $mode = strtolower(trim((string) ($raw['mode'] ?? self::MODE_EVEN)));
        if (!in_array($mode, self::MODES, true)) {
            throw ApiException::unprocessable('时间规则方式不正确');
        }

        $cfg = [
            'mode' => $mode,
            'count' => 0,
            'start' => 0,
            'end' => 1439,
            'interval' => null,
            'rand_min' => null,
            'rand_max' => null,
            'times' => null,
            'stagger_enabled' => (bool) ($raw['stagger_enabled'] ?? false),
            'stagger_offset' => 0,
            'latest' => 1439,
            'daily_repeat' => array_key_exists('daily_repeat', $raw) ? (bool) $raw['daily_repeat'] : true,
        ];

        if ($cfg['stagger_enabled']) {
            $offset = $raw['stagger_offset'] ?? 0;
            if (!is_numeric($offset) || (int) $offset <= 0) {
                throw ApiException::unprocessable('启用错峰时，错峰偏移必须大于 0 分钟');
            }
            $cfg['stagger_offset'] = (int) $offset;
        }

        if (isset($raw['latest']) && $raw['latest'] !== '' && $raw['latest'] !== null) {
            $cfg['latest'] = self::toMinute($raw['latest'], '最晚允许时间');
        }

        if ($mode === self::MODE_MANUAL) {
            $times = $raw['times'] ?? [];
            if (!is_array($times) || $times === []) {
                throw ApiException::unprocessable('请至少填写一个发布时间');
            }
            if (count($times) > $maxCount) {
                throw ApiException::unprocessable("发布时间不能超过 {$maxCount} 个");
            }
            $list = [];
            $seen = [];
            foreach (array_values($times) as $i => $t) {
                $minute = self::toMinute($t, '第 ' . ($i + 1) . ' 个时间');
                if (isset($seen[$minute])) {
                    throw ApiException::unprocessable(
                        '时间 ' . Clock::minuteToTime($minute) . ' 重复，请修改第 ' . ($i + 1) . ' 个输入框',
                        ['field_index' => $i, 'minute' => $minute]
                    );
                }
                $seen[$minute] = true;
                $list[] = $minute;
            }
            sort($list);
            $cfg['times'] = $list;
            $cfg['count'] = count($list);
            if (isset($raw['start']) && $raw['start'] !== '' && $raw['start'] !== null) {
                $cfg['start'] = self::toMinute($raw['start'], '开始时间');
            } else {
                $cfg['start'] = $list[0];
            }
            if (isset($raw['end']) && $raw['end'] !== '' && $raw['end'] !== null) {
                $cfg['end'] = self::toMinute($raw['end'], '结束时间');
            } else {
                $cfg['end'] = $list[count($list) - 1];
            }
            // 最晚允许时间对「指定时间」同样生效：填了就不得晚于它
            foreach ($list as $minute) {
                if ($minute > $cfg['latest']) {
                    throw ApiException::unprocessable(
                        '发布时间 ' . self::label($minute) . ' 晚于最晚允许时间 ' . self::label($cfg['latest'])
                    );
                }
            }
            $cfg['weekdays'] = self::normalizeWeekdays($raw['weekdays'] ?? null, $maxCount, $cfg);
            return $cfg;
        }

        $cfg['start'] = self::toMinute($raw['start'] ?? null, '开始时间');

        $count = $raw['count'] ?? null;
        if (!is_numeric($count) || (int) $count != $count || (int) $count < 1) {
            throw ApiException::unprocessable('每日条数必须是不小于 1 的整数');
        }
        $count = (int) $count;
        if ($count > $maxCount) {
            throw ApiException::unprocessable("每日条数不能超过 {$maxCount} 条");
        }
        $cfg['count'] = $count;

        if ($mode === self::MODE_FIXED) {
            $interval = $raw['interval'] ?? null;
            if (!is_numeric($interval) || (int) $interval != $interval || (int) $interval <= 0) {
                throw ApiException::unprocessable('固定间隔必须大于 0 分钟');
            }
            $cfg['interval'] = (int) $interval;
        }

        if ($mode === self::MODE_RANDOM) {
            $min = $raw['rand_min'] ?? null;
            $max = $raw['rand_max'] ?? null;
            if (!is_numeric($min) || !is_numeric($max) || (int) $min != $min || (int) $max != $max) {
                throw ApiException::unprocessable('随机间隔的最小、最大间隔必须填写整数分钟');
            }
            $min = (int) $min;
            $max = (int) $max;
            if ($min < 1) {
                throw ApiException::unprocessable('随机间隔的最小间隔必须大于 0 分钟');
            }
            if ($max < $min) {
                throw ApiException::unprocessable('随机间隔的最大间隔不能小于最小间隔');
            }
            $cfg['rand_min'] = $min;
            $cfg['rand_max'] = $max;
        }

        // 固定间隔的表单里没有「结束时间」输入框：没传就按「开始 + 间隔 ×（条数 − 1）」推出来，
        // 最后一格就是自然上限，不再强制填写。
        $hasEnd = isset($raw['end']) && $raw['end'] !== '' && $raw['end'] !== null;
        if ($mode === self::MODE_FIXED && !$hasEnd) {
            $cfg['end'] = min(1439, $cfg['start'] + ($count - 1) * (int) $cfg['interval']);
        } else {
            $cfg['end'] = self::toMinute($raw['end'] ?? null, '结束时间');
        }

        // 保存规则时就把明显排不出来的配置拦下，别等到生成排期那天才报错
        self::assertGeneratable($cfg);

        $cfg['weekdays'] = self::normalizeWeekdays($raw['weekdays'] ?? null, $maxCount, $cfg);

        return $cfg;
    }

    /**
     * 保存期校验：起止顺序、容量、固定间隔是否越界、随机间隔是否放得下。
     * 最晚允许时间会收紧结束时间，按收紧后的窗口算。
     */
    private static function assertGeneratable(array $cfg): void
    {
        $mode = (string) $cfg['mode'];
        $start = (int) $cfg['start'];
        $end = (int) $cfg['end'];
        $latest = (int) ($cfg['latest'] ?? 1439);
        $count = (int) $cfg['count'];

        if ($latest < $start) {
            throw ApiException::unprocessable(
                '最晚允许时间 ' . self::label($latest) . ' 早于开始时间 ' . self::label($start) . '，请调整'
            );
        }
        if ($start > $end) {
            throw ApiException::unprocessable(
                '开始时间 ' . self::label($start) . ' 不能晚于结束时间 ' . self::label($end)
            );
        }

        $effectiveEnd = min($end, $latest);
        $capacity = $effectiveEnd - $start + 1;
        if ($count > $capacity) {
            throw ApiException::unprocessable(
                "最多可排 {$capacity} 条，请减少 " . ($count - $capacity) . ' 条或延长结束时间'
            );
        }

        if ($mode === self::MODE_FIXED) {
            $last = $start + ($count - 1) * (int) $cfg['interval'];
            if ($last > $effectiveEnd) {
                throw ApiException::unprocessable(
                    '最后一格 ' . self::label($last) . ' 超过' .
                    ($latest < $end ? '最晚允许时间 ' . self::label($latest) : '结束时间 ' . self::label($end)) .
                    '，请缩短间隔或减少条数'
                );
            }
        }

        if ($mode === self::MODE_RANDOM) {
            $need = ($count - 1) * (int) $cfg['rand_min'];
            if ($need > ($effectiveEnd - $start)) {
                throw ApiException::unprocessable(
                    "{$count} 条至少需要间隔 {$need} 分钟，" . self::label($start) . ' 至 ' .
                    self::label($effectiveEnd) . ' 只有 ' . ($effectiveEnd - $start) . ' 分钟'
                );
            }
        }
    }

    /** 分钟数 → 展示文本；跨过午夜的标「次日」。 */
    public static function label(int $minute): string
    {
        if ($minute >= 1440) {
            return '次日 ' . Clock::minuteToTime($minute - 1440);
        }
        return Clock::minuteToTime(max(0, $minute));
    }

    /** 表单输入（"HH:mm" 或分钟数）→ 当天分钟数。 */
    public static function toMinute($value, string $field): int
    {
        if (is_int($value)) {
            if ($value < 0 || $value > 1439) {
                throw ApiException::unprocessable("{$field}超出 00:00 至 23:59 的范围");
            }
            return $value;
        }
        if (is_string($value) && trim($value) !== '') {
            $trimmed = trim($value);
            if (preg_match('/^\d{1,4}$/', $trimmed)) {
                $n = (int) $trimmed;
                if ($n < 0 || $n > 1439) {
                    throw ApiException::unprocessable("{$field}超出 00:00 至 23:59 的范围");
                }
                return $n;
            }
            $minute = Clock::timeToMinute($trimmed);
            if ($minute !== null) {
                return $minute;
            }
        }
        throw ApiException::unprocessable("{$field}格式不正确，请使用 HH:mm");
    }

    /**
     * 按规则生成分钟列表，并叠加错峰平移。
     */
    public static function generate(array $cfg, int $shift = 0): GenResult
    {
        $res = new GenResult();
        $mode = (string) ($cfg['mode'] ?? self::MODE_EVEN);
        $n = (int) ($cfg['count'] ?? 0);
        $s = (int) ($cfg['start'] ?? 0);
        $e = (int) ($cfg['end'] ?? 1439);
        $latest = (int) ($cfg['latest'] ?? 1439);

        if ($mode !== self::MODE_MANUAL) {
            // 最晚允许时间是硬上限：先把结束时间收紧到它，再判断放不放得下
            if ($latest < $s) {
                return $res->fail(
                    'latest',
                    '最晚允许时间 ' . self::label($latest) . ' 早于开始时间 ' . self::label($s),
                    [],
                    '请把最晚允许时间推后，或把开始时间提前'
                );
            }
            if ($latest < $e) {
                $e = $latest;
            }
            if ($s > $e) {
                return $res->fail(
                    'range',
                    '开始时间 ' . self::label($s) . ' 晚于结束时间 ' . self::label($e),
                    [],
                    '请把开始时间提前，或把结束时间推后'
                );
            }
            $capacity = $e - $s + 1;
            if ($n > $capacity) {
                return $res->fail(
                    'capacity',
                    "最多可排 {$capacity} 条，请减少 " . ($n - $capacity) . ' 条或延长结束时间',
                    [],
                    '减少条数，或把结束时间延后'
                );
            }
        }

        $minutes = [];
        switch ($mode) {
            case self::MODE_EVEN:
                $minutes = self::evenMinutes($s, $e, $n);
                break;

            case self::MODE_FIXED:
                $interval = (int) $cfg['interval'];
                if ($interval <= 0) {
                    return $res->fail('interval', '固定间隔必须大于 0 分钟', [], '请填写大于 0 的间隔分钟数');
                }
                $last = $s + ($n - 1) * $interval;
                if ($last > $e) {
                    return $res->fail(
                        'overflow',
                        '最后一格 ' . self::label($last) . ' 超过结束时间 ' . self::label($e),
                        [['minute' => $last, 'time' => self::label($last)]],
                        '请缩短间隔或减少条数'
                    );
                }
                for ($i = 0; $i < $n; $i++) {
                    $minutes[] = $s + $i * $interval;
                }
                break;

            case self::MODE_RANDOM:
                $min = (int) $cfg['rand_min'];
                $max = (int) $cfg['rand_max'];
                if ($min < 1 || $max < $min) {
                    return $res->fail('interval', '随机间隔范围不正确', [], '请确认最小间隔大于 0 且不大于最大间隔');
                }
                $need = ($n - 1) * $min;
                if ($need > ($e - $s)) {
                    return $res->fail(
                        'capacity',
                        "{$n} 条至少需要间隔 {$need} 分钟，" . self::label($s) . ' 至 ' . self::label($e) . ' 只有 ' . ($e - $s) . ' 分钟',
                        [],
                        '请减少条数、缩小最小间隔，或延长结束时间'
                    );
                }
                $minutes = [$s];
                for ($j = 1; $j < $n; $j++) {
                    $prev = $minutes[$j - 1];
                    $remainingAfter = $n - 1 - $j;
                    $lo = $prev + $min;
                    $hi = min($prev + $max, $e - $remainingAfter * $min);
                    if ($lo > $hi) {
                        return $res->fail(
                            'capacity',
                            '从 ' . Clock::minuteToTime($prev) . ' 起放不下剩余 ' . ($remainingAfter + 1) . ' 条',
                            [],
                            '请减少条数或延长结束时间'
                        );
                    }
                    $minutes[] = random_int($lo, $hi);
                }
                break;

            case self::MODE_MANUAL:
                $minutes = array_map('intval', (array) ($cfg['times'] ?? []));
                break;

            default:
                return $res->fail('mode', '时间规则方式不正确');
        }

        // 重复分钟检查（同一账号同一天不允许重复）
        $unique = [];
        foreach ($minutes as $m) {
            if (isset($unique[$m])) {
                return $res->fail(
                    'duplicate',
                    '时间 ' . Clock::minuteToTime($m) . ' 重复，同一账号同一天不能出现重复分钟',
                    [['minute' => $m, 'time' => Clock::minuteToTime($m)]],
                    '请调整条数或起止时间'
                );
            }
            $unique[$m] = true;
        }

        // 错峰：整组时间平移，并校验最晚允许时间
        if ($shift !== 0) {
            $shifted = [];
            foreach ($minutes as $m) {
                $shifted[] = $m + $shift;
            }
            $maxMinute = max($shifted);
            if ($maxMinute > $latest) {
                return $res->fail(
                    'latest',
                    '错峰后 ' . self::label($maxMinute) . ' 超出最晚允许时间 ' . self::label($latest),
                    [['minute' => $maxMinute, 'time' => self::label($maxMinute)]],
                    '请减小错峰偏移、提前开始时间，或放宽最晚允许时间'
                );
            }
            $minutes = $shifted;
        }

        sort($minutes);
        $res->minutes = array_values($minutes);
        return $res;
    }

    /**
     * 从现在开始重排：保留已勾格，剩余数量在 [start, end] 之间重新均分。
     * 新时间与已勾分钟冲突时报错，不覆盖已勾格。
     *
     * @param int[] $checkedMinutes 已勾选的时间（保持不动）
     */
    public static function recompute(array $checkedMinutes, int $remaining, int $start, int $end): GenResult
    {
        $res = new GenResult();
        if ($start > $end) {
            return $res->fail(
                'range',
                '重排开始时间 ' . Clock::minuteToTime($start) . ' 晚于结束时间 ' . Clock::minuteToTime($end),
                [],
                '请把结束时间延后'
            );
        }
        if ($remaining <= 0) {
            return $res;
        }

        $checkedInRange = 0;
        $checkedSet = [];
        foreach ($checkedMinutes as $m) {
            $checkedSet[$m] = true;
            if ($m >= $start && $m <= $end) {
                $checkedInRange++;
            }
        }
        $free = ($end - $start + 1) - $checkedInRange;
        if ($remaining > $free) {
            return $res->fail(
                'capacity',
                "最多可排 {$free} 条，请减少 " . ($remaining - $free) . ' 条或延长结束时间',
                [],
                '减少待处理条数，或把结束时间延后'
            );
        }

        $minutes = self::evenMinutes($start, $end, $remaining);
        $conflicts = [];
        $seen = [];
        foreach ($minutes as $m) {
            if (isset($seen[$m])) {
                return $res->fail(
                    'duplicate',
                    '重排后出现重复分钟 ' . Clock::minuteToTime($m),
                    [['minute' => $m, 'time' => Clock::minuteToTime($m)]],
                    '请调整条数或结束时间'
                );
            }
            $seen[$m] = true;
            if (isset($checkedSet[$m])) {
                $conflicts[] = ['minute' => $m, 'time' => Clock::minuteToTime($m)];
            }
        }
        if ($conflicts !== []) {
            $names = implode('、', array_column($conflicts, 'time'));
            return $res->fail(
                'conflict',
                '新时间 ' . $names . ' 与已勾格冲突，已勾格不会被覆盖',
                $conflicts,
                '请调整结束时间或先取消相关勾选后再重排'
            );
        }

        sort($minutes);
        $res->minutes = array_values($minutes);
        return $res;
    }

    /**
     * 均匀分配：N 为 1 时取 S，否则第 i 格取 S + round(i × (E − S) / (N − 1))，按分钟四舍五入。
     *
     * @return int[]
     */
    public static function evenMinutes(int $s, int $e, int $n): array
    {
        if ($n <= 0) {
            return [];
        }
        if ($n === 1) {
            return [$s];
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $s + (int) floor($i * ($e - $s) / ($n - 1) + 0.5);
        }
        return $out;
    }

    /** 供页面展示的规则摘要。 */
    public static function describe(array $cfg): string
    {
        $mode = (string) ($cfg['mode'] ?? self::MODE_EVEN);
        $label = self::MODE_LABELS[$mode] ?? $mode;
        $startMinute = (int) ($cfg['start'] ?? 0);
        $endMinute = (int) ($cfg['end'] ?? 1439);
        $latestMinute = (int) ($cfg['latest'] ?? 1439);
        $count = (int) ($cfg['count'] ?? 0);
        $start = Clock::minuteToTime($startMinute);
        // 最晚允许时间会收紧结束时间：摘要直接显示真正生效的窗口，免得看着对、排出来不对
        $end = Clock::minuteToTime(min($endMinute, max($latestMinute, $startMinute)));

        switch ($mode) {
            case self::MODE_FIXED:
                $text = "{$label}：{$start} 起每隔 " . (int) $cfg['interval'] . " 分钟，共 {$count} 条";
                break;
            case self::MODE_RANDOM:
                $text = "{$label}：{$start} 至 {$end}，间隔 " . (int) $cfg['rand_min'] . '～' . (int) $cfg['rand_max'] . " 分钟，共 {$count} 条";
                break;
            case self::MODE_MANUAL:
                $times = array_map([Clock::class, 'minuteToTime'], (array) ($cfg['times'] ?? []));
                $text = $label . '：' . implode('、', $times);
                break;
            default:
                $text = "{$label}：{$start} 至 {$end}，共 {$count} 条";
        }

        if (!empty($cfg['stagger_enabled'])) {
            $text .= '；错峰 ' . (int) $cfg['stagger_offset'] . ' 分钟（第 1 个参与的账号不平移）';
        }
        if ($latestMinute < 1439) {
            $text .= '；最晚 ' . Clock::minuteToTime($latestMinute);
        }
        if (array_key_exists('daily_repeat', $cfg) && !$cfg['daily_repeat']) {
            $text .= '；仅生效日当天';
        }
        $text .= self::describeWeekdays($cfg);
        return $text;
    }
}
