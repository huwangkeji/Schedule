<?php
declare(strict_types=1);

/**
 * 数据库迁移：php bin/migrate.php
 * 在空库上执行全部迁移；已执行过的迁移不会重复执行。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Clock;
use App\Core\Db;

$pdo = Db::pdo();
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS schema_migrations (
        filename VARCHAR(191) NOT NULL,
        applied_at DATETIME NOT NULL,
        PRIMARY KEY (filename)
     ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);

$dir = APP_ROOT . '/database/migrations';
$files = glob($dir . '/*.sql') ?: [];
sort($files);

$applied = [];
foreach ($pdo->query('SELECT filename FROM schema_migrations')->fetchAll() as $row) {
    $applied[$row['filename']] = true;
}

/** 按分号切分 SQL 语句（迁移文件不含存储过程）。 */
function splitStatements(string $sql): array
{
    // 注意：不能用 \R，它在非 UTF-8 模式下会把汉字字节误判为换行
    $lines = preg_split('/\r\n|\r|\n/', $sql) ?: [];
    $clean = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }
        $clean[] = $line;
    }
    $joined = implode("\n", $clean);
    $parts = preg_split('/;\s*\r\n|;\s*\n|;\s*\r/', $joined) ?: [];
    $statements = [];
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part === '' || $part === ';') {
            continue;
        }
        $statements[] = rtrim($part, ';');
    }
    return $statements;
}

$ran = 0;
foreach ($files as $file) {
    $name = basename($file);
    if (isset($applied[$name])) {
        echo "跳过（已执行）：{$name}\n";
        continue;
    }
    $sql = (string) file_get_contents($file);
    foreach (splitStatements($sql) as $statement) {
        $pdo->exec($statement);
    }
    $stmt = $pdo->prepare('INSERT INTO schema_migrations (filename, applied_at) VALUES (?, ?)');
    $stmt->execute([$name, Clock::utcNow()]);
    echo "已执行：{$name}\n";
    $ran++;
}

echo $ran === 0 ? "没有新的迁移需要执行。\n" : "迁移完成，共执行 {$ran} 个文件。\n";
