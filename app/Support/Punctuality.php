<?php
declare(strict_types=1);

namespace App\Support;

use App\Core\Clock;
use DateTimeImmutable;
use DateTimeZone;

/**
 * 准时率：把「勾了」和「按时发了」区分开。
 *
 * 偏差 = 实际勾选时间 − 计划时间（分钟，负数表示提前）。
 * 「提前勾选」和「隔天补勾」各单列一档，既不算准时也不算迟到，也不进准时率的分母，
 * 这样历史数据不会被改口径，完成率也照旧保留。
 */
final class Punctuality
{
    public const EARLY = 'early';                   // 提前勾选
    public const ON_TIME = 'on_time';               // 0–15 分钟
    public const SLIGHTLY_LATE = 'slightly_late';   // 15–60 分钟
    public const LATE = 'late';                     // 超过 60 分钟
    public const CROSS_DAY = 'cross_day';           // 隔天才补勾

    /** 进准时率分母的档位。 */
    public const COUNTED = [self::ON_TIME, self::SLIGHTLY_LATE, self::LATE];

    /** 全部档位，按展示顺序。 */
    public const LEVELS = [self::EARLY, self::ON_TIME, self::SLIGHTLY_LATE, self::LATE, self::CROSS_DAY];

    /**
     * @return array{level:string, delay:int}|null 未勾选或时间无法解析时返回 null
     */
    public static function measure(string $planDate, int $minute, ?string $checkedAtUtc): ?array
    {
        if ($checkedAtUtc === null || $checkedAtUtc === '') {
            return null;
        }
        try {
            $planAt = new DateTimeImmutable(
                $planDate . ' ' . Clock::minuteToTime($minute) . ':00',
                Clock::tz()
            );
            $checkedAt = (new DateTimeImmutable($checkedAtUtc, new DateTimeZone('UTC')))
                ->setTimezone(Clock::tz());
        } catch (\Exception $e) {
            return null;
        }

        $delay = (int) round(($checkedAt->getTimestamp() - $planAt->getTimestamp()) / 60);

        if ($checkedAt->format('Y-m-d') > $planDate) {
            return ['level' => self::CROSS_DAY, 'delay' => $delay];
        }
        if ($delay < 0) {
            return ['level' => self::EARLY, 'delay' => $delay];
        }
        if ($delay <= 15) {
            return ['level' => self::ON_TIME, 'delay' => $delay];
        }
        if ($delay <= 60) {
            return ['level' => self::SLIGHTLY_LATE, 'delay' => $delay];
        }
        return ['level' => self::LATE, 'delay' => $delay];
    }

    /** 给用户看的一句话，例如「迟到 2 小时」「准时」「提前 5 分钟」「补勾」。 */
    public static function label(string $level, int $delay): string
    {
        switch ($level) {
            case self::EARLY:
                return '提前 ' . self::duration(-$delay);
            case self::ON_TIME:
                return '准时';
            case self::SLIGHTLY_LATE:
                return '略迟 ' . self::duration($delay);
            case self::LATE:
                return '迟到 ' . self::duration($delay);
            case self::CROSS_DAY:
                return '补勾';
            default:
                return '';
        }
    }

    public static function levelLabel(string $level): string
    {
        $map = [
            self::EARLY => '提前勾选',
            self::ON_TIME => '准时',
            self::SLIGHTLY_LATE => '略迟',
            self::LATE => '迟到',
            self::CROSS_DAY => '跨天补勾',
        ];
        return $map[$level] ?? $level;
    }

    public static function duration(int $minutes): string
    {
        $minutes = abs($minutes);
        if ($minutes < 60) {
            return $minutes . ' 分钟';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $h . ' 小时' . ($m > 0 ? ' ' . $m . ' 分' : '');
    }
}
