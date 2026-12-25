<?php
declare(strict_types=1);

/**
 * 主动告警（定时任务入口，建议每 10 分钟跑一次）：
 *   php bin/alert.php
 *
 * 扫三条规则：账号连续 3 天有排期没发完、某钟点连续 3 次漏发、模型通道连续 3 次失败。
 * 命中就往通知渠道里推；同一条告警 24 小时内不重复。
 *
 * 小皮面板「计划任务」里加一条：执行周期 10 分钟，脚本内容填
 *   php /你的站点目录/bin/alert.php
 * （路径换成你站点根目录的实际位置）。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Clock;
use App\Services\AlertService;

$lockDir = APP_ROOT . '/storage/locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}
$lock = fopen($lockDir . '/alert.lock', 'c');
if ($lock === false) {
    fwrite(STDERR, "打不开锁文件，跳过本次\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    echo Clock::utcNow() . " 上一轮还在跑，本次跳过\n";
    exit(0);
}

$alerts = new AlertService();
if (!$alerts->ready()) {
    flock($lock, LOCK_UN);
    fclose($lock);
    fwrite(STDERR, Clock::utcNow() . " 还没有执行告警升级 SQL（011_alerts），本次跳过\n");
    exit(1);
}

try {
    $summary = $alerts->scan();
} catch (\Throwable $e) {
    fwrite(STDERR, Clock::utcNow() . ' 告警扫描出错：' . $e->getMessage() . "\n");
    flock($lock, LOCK_UN);
    fclose($lock);
    exit(1);
}

flock($lock, LOCK_UN);
fclose($lock);
@file_put_contents($lockDir . '/alert.last', Clock::utcNow());

echo sprintf(
    "%s 命中%d 已发%d 失败%d 延后%d 仅站内%d 跳过%d\n",
    Clock::utcNow(),
    $summary['detected'],
    $summary['sent'],
    $summary['failed'],
    $summary['deferred'],
    $summary['in_app'],
    $summary['skipped']
);
foreach ($summary['alerts'] as $alert) {
    echo '  [' . $alert['status'] . '] ' . $alert['title'] . "\n";
}

exit(0);
