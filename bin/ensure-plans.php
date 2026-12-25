<?php
declare(strict_types=1);

/**
 * 补齐日计划（定时任务入口）：
 *   php bin/ensure-plans.php              补齐今天
 *   php bin/ensure-plans.php 2026-12-24   补齐指定日期
 *   php bin/ensure-plans.php 2026-12-24 2026-12-30  补齐区间
 *
 * 建议在北京时间 00:00 执行一次；即使不配定时任务，打开页面时也会按需补齐。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Clock;
use App\Services\PlanService;

$from = $argv[1] ?? Clock::today();
$to = $argv[2] ?? $from;

if (!Clock::isValidDate($from) || !Clock::isValidDate($to)) {
    fwrite(STDERR, "日期格式应为 YYYY-MM-DD\n");
    exit(1);
}

$result = (new PlanService())->ensure($from, $to);

echo sprintf(
    "%s 补齐 %s 至 %s：新建 %d 个日计划，已存在 %d 个，失败 %d 个\n",
    Clock::utcNow(),
    $from,
    $to,
    $result['created'],
    $result['existing'],
    count($result['failed'])
);

foreach ($result['failed'] as $failure) {
    foreach ($failure['errors'] as $error) {
        fwrite(STDERR, sprintf(
            "  %s %s：%s\n",
            $failure['date'],
            $failure['account_name'],
            $error['message']
        ));
    }
}

exit($result['failed'] === [] ? 0 : 2);
