<?php
declare(strict_types=1);

/**
 * 初始化管理员：php bin/init-admin.php [登录名] [密码]
 * 系统只允许一个管理员；已存在时拒绝重复初始化。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Clock;
use App\Core\Db;

$pdo = Db::pdo();
$count = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
if ($count > 0) {
    fwrite(STDERR, "已存在管理员账号，初始化入口已关闭。\n");
    exit(1);
}

$login = $argv[1] ?? '';
$password = $argv[2] ?? '';

if ($login === '') {
    fwrite(STDOUT, '登录名：');
    $login = trim((string) fgets(STDIN));
}
if ($password === '') {
    fwrite(STDOUT, '密码（至少 8 位）：');
    $password = trim((string) fgets(STDIN));
}

$login = trim($login);
if ($login === '' || mb_strlen($login) > 64) {
    fwrite(STDERR, "登录名不能为空，且不超过 64 个字符。\n");
    exit(1);
}
if (mb_strlen($password) < 8) {
    fwrite(STDERR, "密码至少 8 位。\n");
    exit(1);
}

$now = Clock::utcNow();
$stmt = $pdo->prepare(
    'INSERT INTO users (login, password_hash, preferences_json, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
);
$stmt->execute([
    $login,
    password_hash($password, PASSWORD_DEFAULT),
    json_encode(['compact' => false], JSON_UNESCAPED_UNICODE),
    $now,
    $now,
]);

echo "管理员「{$login}」已创建。\n";
