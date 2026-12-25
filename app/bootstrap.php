<?php
declare(strict_types=1);

/**
 * 排期本 · 应用引导
 * 负责自动加载、环境变量、配置、时区与错误处理。
 */

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, 4));
    $file = APP_ROOT . '/app/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

require_once APP_ROOT . '/app/Core/Env.php';
App\Core\Env::load(APP_ROOT . '/.env');

$config = require APP_ROOT . '/config/config.php';
App\Core\Config::init($config);

date_default_timezone_set((string) ($config['timezone'] ?? 'Asia/Shanghai'));
mb_internal_encoding('UTF-8');

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
