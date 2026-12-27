<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Clock;
use App\Core\Request;
use App\Services\HolidayService;

/**
 * 日期算法：法定节假日库 + 四个开关（仅管理员）。
 */
final class HolidayController
{
    /** GET /api/holidays?year=2026 */
    public function state(Request $request): array
    {
        if (!HolidayService::ready()) {
            return [
                'ready' => false,
                'message' => '日期算法的数据表还没建好：请在 phpMyAdmin 里执行 database/migrations/013_holidays.sql，或给数据库账号建表权限',
            ];
        }
        $holidays = new HolidayService();
        $year = $request->queryParam('year');
        $year = is_numeric($year) && (int) $year > 2000 ? (int) $year : null;

        return [
            'ready' => true,
            'today' => Clock::today(),
            'current_year' => (int) substr(Clock::today(), 0, 4),
            'years' => $holidays->years(),
            'settings' => $holidays->settings(),
            'holidays' => $holidays->listHolidays($year),
        ];
    }

    /** PATCH /api/holidays/settings */
    public function saveSettings(Request $request): array
    {
        $holidays = new HolidayService();
        return ['settings' => $holidays->saveSettings($request->body)];
    }

    /** POST /api/holidays */
    public function add(Request $request): array
    {
        $holidays = new HolidayService();
        return $holidays->add($request->body);
    }

    /** DELETE /api/holidays/{id} */
    public function remove(Request $request, array $args): array
    {
        $holidays = new HolidayService();
        return $holidays->remove((int) ($args['id'] ?? 0));
    }

    /** POST /api/holidays/ai {year: 2026} */
    public function fetch(Request $request): array
    {
        // 调模型可能要一两分钟：先把会话锁放开，别把页面上的其它请求卡住
        Auth::releaseSession();
        $holidays = new HolidayService();
        $year = $request->body['year'] ?? $request->queryParam('year');
        $year = is_numeric($year) ? (int) $year : (int) substr(Clock::today(), 0, 4);
        return $holidays->fetchFromAi($year);
    }
}
