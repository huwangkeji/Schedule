<?php
declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;
use DateTimeZone;

/**
 * 时间工具：业务日期与"今天"按北京时间，存储时间戳按 UTC。
 */
final class Clock
{
    private static ?DateTimeImmutable $frozen = null;

    public static function tz(): DateTimeZone
    {
        return new DateTimeZone(Config::get('timezone', 'Asia/Shanghai'));
    }

    public static function utcNow(): string
    {
        return self::now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** UTC 时间往前推若干分钟（存库用），跟随时钟覆盖，测试和线上口径一致。 */
    public static function utcAgo(int $minutes): string
    {
        $now = new DateTimeImmutable(self::utcNow(), new DateTimeZone('UTC'));
        return $now->modify('-' . $minutes . ' minutes')->format('Y-m-d H:i:s');
    }

    public static function now(): DateTimeImmutable
    {
        if (self::$frozen instanceof DateTimeImmutable) {
            return self::$frozen;
        }
        $override = Config::get('clock_override');
        if (is_string($override) && $override !== '') {
            try {
                self::$frozen = new DateTimeImmutable($override, self::tz());
                return self::$frozen;
            } catch (\Exception $e) {
                // 覆盖值无效时按真实时间
            }
        }
        return new DateTimeImmutable('now', self::tz());
    }

    public static function today(): string
    {
        return self::now()->format('Y-m-d');
    }

    /** 当前北京时间（HH:mm），用于前端显示与初始化。 */
    public static function nowTime(): string
    {
        return self::now()->format('H:i');
    }

    /** 当前北京时间在当天的分钟数（向下取整）。 */
    public static function nowMinute(): int
    {
        $n = self::now();
        return ((int) $n->format('H')) * 60 + (int) $n->format('i');
    }

    /** 当前时间向上取整到分钟，用于"从现在开始重排"。 */
    public static function ceilMinute(): int
    {
        $n = self::now();
        $m = ((int) $n->format('H')) * 60 + (int) $n->format('i');
        if ((int) $n->format('s') > 0) {
            $m += 1;
        }
        return min($m, 1439);
    }

    public static function isValidDate(string $date): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $date));
        return checkdate($m, $d, $y);
    }

    public static function addDays(string $date, int $days): string
    {
        $dt = new DateTimeImmutable($date . ' 00:00:00', self::tz());
        return $dt->modify(sprintf('%+d day', $days))->format('Y-m-d');
    }

    /** 1 = 周一 … 7 = 周日 */
    public static function weekday(string $date): int
    {
        $dt = new DateTimeImmutable($date . ' 00:00:00', self::tz());
        return (int) $dt->format('N');
    }

    public static function weekdayLabel(int $weekday): string
    {
        $labels = [1 => '星期一', 2 => '星期二', 3 => '星期三', 4 => '星期四', 5 => '星期五', 6 => '星期六', 7 => '星期日'];
        return $labels[$weekday] ?? '';
    }

    public static function mondayOf(string $date): string
    {
        return self::addDays($date, -(self::weekday($date) - 1));
    }

    public static function minuteToTime(int $minute): string
    {
        $minute = max(0, min(1439, $minute));
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }

    /** "HH:mm" → 当天分钟数；非法返回 null。 */
    public static function timeToMinute(string $time): ?int
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $m)) {
            return null;
        }
        $h = (int) $m[1];
        $i = (int) $m[2];
        if ($h > 23 || $i > 59) {
            return null;
        }
        return $h * 60 + $i;
    }

    /** UTC 存储时间 → 北京时间展示字符串。 */
    public static function toBeijing(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }
        $dt = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        return $dt->setTimezone(self::tz())->format('Y-m-d H:i:s');
    }
}
