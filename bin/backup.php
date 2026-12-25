<?php
declare(strict_types=1);

/**
 * 命令行导出备份：php bin/backup.php [输出路径]
 * 导出内容与设置页的"导出备份"一致（不含密码与会话）。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Clock;
use App\Core\Config;
use App\Services\BackupService;

$backup = new BackupService();
$export = $backup->export();

$dir = (string) Config::get('storage_dir', APP_ROOT . '/storage/backups');
if (!is_dir($dir)) {
    mkdir($dir, 0750, true);
}

$path = $argv[1] ?? ($dir . '/paiqiben-' . Clock::now()->format('Ymd-His') . '.json');
$json = (string) json_encode($export, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

if (file_put_contents($path, $json) === false) {
    fwrite(STDERR, "写入备份文件失败：{$path}\n");
    exit(1);
}

echo "备份已写入：{$path}\n";
