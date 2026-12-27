<?php
declare(strict_types=1);

/**
 * 内容库 AI 分析队列（定时任务入口，建议每分钟跑一次）：
 *   php bin/analyze.php
 *
 * 页面里点「分析」只是把内容排进队，真正调模型在这里（页面开着时，页面也会顺手驱动一条）。
 * 一次最多处理 5 条，按点「分析」的先后顺序；上一轮还没跑完就跳过本次。
 *
 * 小皮面板「计划任务」里加一条：执行周期 1 分钟，脚本内容填
 *   php /你的站点目录/bin/analyze.php
 * （路径换成你站点根目录的实际位置）。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Clock;
use App\Services\ContentAnalysisService;

$lockDir = APP_ROOT . '/storage/locks';
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0775, true);
}
$lock = fopen($lockDir . '/analyze.lock', 'c');
if ($lock === false) {
    fwrite(STDERR, "打不开锁文件，跳过本次\n");
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    // 上一轮还在跑（比如模型响应慢），这一轮不重复扫
    echo Clock::utcNow() . " 上一轮还在跑，本次跳过\n";
    exit(0);
}

try {
    $res = (new ContentAnalysisService())->pump(ContentAnalysisService::MAX_BATCH);
} catch (\Throwable $e) {
    fwrite(STDERR, Clock::utcNow() . ' 内容分析出错：' . $e->getMessage() . "\n");
    flock($lock, LOCK_UN);
    fclose($lock);
    exit(1);
}

flock($lock, LOCK_UN);
fclose($lock);

if ($res === null) {
    echo Clock::utcNow() . " 队列是空的\n";
    exit(0);
}

foreach ($res['processed'] as $item) {
    $line = $item['ok']
        ? sprintf('分析完成 质量%d 火爆%d', (int) $item['score'], (int) $item['heat'])
        : '失败：' . (string) $item['error'];
    echo sprintf("%s 内容#%d %s\n", Clock::utcNow(), (int) $item['id'], $line);
}
echo sprintf(
    "%s 剩余排队%d 分析中%d\n",
    Clock::utcNow(),
    (int) ($res['queue']['queued'] ?? 0),
    (int) ($res['queue']['running'] ?? 0)
);

exit(0);
