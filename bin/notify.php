<?php
declare(strict_types=1);

/**
 * 到点推送提醒（定时任务入口，建议每分钟跑一次）：
 *   php bin/notify.php
 *
 * 扫今天还没勾的时间格，按设置生成到点提醒和逾期提醒：
 * - 企微 / 飞书 / 邮件：这里直接发出去；
 * - 浏览器通知：先排队，页面打开时取走再弹出来。
 *
 * 小皮面板「计划任务」里加一条：执行周期 1 分钟，脚本内容填
 *   php /你的站点目录/bin/notify.php
 * （路径换成你站点根目录的实际位置）。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Clock;
use App\Services\NotificationService;

$lockDir = APP_ROOT . '/storage/locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}
$lock = fopen($lockDir . '/notify.lock', 'c');
if ($lock === false) {
    fwrite(STDERR, "打不开锁文件，跳过本次\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    // 上一轮还没跑完（比如某个 SMTP 卡住了），这一轮不重复扫
    echo Clock::utcNow() . " 上一轮还在跑，本次跳过\n";
    exit(0);
}

try {
    $summary = (new NotificationService())->dispatch();
} catch (\Throwable $e) {
    fwrite(STDERR, Clock::utcNow() . ' 推送提醒出错：' . $e->getMessage() . "\n");
    flock($lock, LOCK_UN);
    fclose($lock);
    exit(1);
}

flock($lock, LOCK_UN);
fclose($lock);

echo sprintf(
    "%s %s %s 渠道%d 待推%d 已发%d 排队%d 失败%d 重复%d 免打扰%d 作废%d\n",
    Clock::utcNow(),
    $summary['date'],
    $summary['now'],
    $summary['channels'],
    $summary['candidates'],
    $summary['sent'],
    $summary['queued'],
    $summary['failed'],
    $summary['duplicated'],
    $summary['dnd_skipped'],
    $summary['expired']
);

exit(0);
