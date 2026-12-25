<?php
declare(strict_types=1);

/**
 * Webhook 重试（定时任务入口，建议每 5 分钟跑一次）：
 *   php bin/webhooks.php
 *
 * 把到期的失败投递再发一次（1 / 5 / 30 分钟 / 2 小时 / 6 小时，最多 5 次）。
 * 第一次投递是排期保存时当场发的，这里只管重试。
 *
 * 小皮面板「计划任务」里加一条：执行周期 5 分钟，脚本内容填
 *   php /你的站点目录/bin/webhooks.php
 * （路径换成你站点根目录的实际位置）。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Clock;
use App\Services\WebhookService;

$lockDir = APP_ROOT . '/storage/locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}
$lock = fopen($lockDir . '/webhook.lock', 'c');
if ($lock === false) {
    fwrite(STDERR, "打不开锁文件，跳过本次\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    echo Clock::utcNow() . " 上一轮还在跑，本次跳过\n";
    exit(0);
}

$hooks = new WebhookService();
if (!$hooks->ready()) {
    flock($lock, LOCK_UN);
    fclose($lock);
    fwrite(STDERR, Clock::utcNow() . " 还没有执行开放接口升级 SQL（010_open），本次跳过\n");
    exit(1);
}

try {
    $summary = $hooks->retryDue(50);
} catch (\Throwable $e) {
    fwrite(STDERR, Clock::utcNow() . ' Webhook 重试出错：' . $e->getMessage() . "\n");
    flock($lock, LOCK_UN);
    fclose($lock);
    exit(1);
}

flock($lock, LOCK_UN);
fclose($lock);

echo sprintf(
    "%s 重试%d 成功%d 仍失败%d\n",
    Clock::utcNow(),
    $summary['checked'],
    $summary['sent'],
    $summary['failed']
);

exit(0);
