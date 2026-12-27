<?php
declare(strict_types=1);

use App\Core\Env;

/**
 * 应用配置。数据库凭据等敏感项全部从环境变量读取。
 */
$env = Env::get('APP_ENV', 'production');

return [
    'app_name' => '排期本',
    'timezone' => Env::get('APP_TIMEZONE', 'Asia/Shanghai'),
    'env' => $env,
    // 仅供开发与验收测试使用：固定"现在"，生产环境不会生效
    'clock_override' => $env === 'production' ? null : Env::get('APP_CLOCK_OVERRIDE'),
    // 渠道凭据的加密密钥；不填就按数据库凭据派生（换库或改密码后需要重填一次渠道）
    'app_key' => Env::get('APP_KEY', ''),
    'session_name' => Env::get('SESSION_NAME', 'paiqiben_sid'),
    // 「七天免登录」令牌 Cookie 的名字；同一台服务器放多个站点时改成不同的
    'remember_cookie' => Env::get('REMEMBER_COOKIE', 'pqb_remember'),
    // 微信扫码登录（微信开放平台 · 网站应用）。AppID/Secret 不填就不启用，登录页不显示扫码按钮
    'wechat_appid' => Env::get('WECHAT_APPID', ''),
    'wechat_secret' => Env::get('WECHAT_SECRET', ''),
    // 回调地址；留空就按当前站点自动拼成 https://你的域名/api/wechat/callback
    'wechat_redirect' => Env::get('WECHAT_REDIRECT_URI', ''),
    'wechat_login_enabled' => Env::bool('WECHAT_LOGIN_ENABLED', true),
    'max_daily_count' => Env::int('MAX_DAILY_COUNT', 100),
    'max_ensure_days' => Env::int('MAX_ENSURE_DAYS', 366),
    'storage_dir' => APP_ROOT . '/storage/backups',
    'log_dir' => APP_ROOT . '/storage/logs',
    'db' => [
        'host' => Env::get('DB_HOST', '127.0.0.1'),
        'port' => Env::int('DB_PORT', 3306),
        'name' => Env::get('DB_NAME', 'paiqiben'),
        'user' => Env::get('DB_USER', 'paiqiben'),
        'pass' => Env::get('DB_PASS', ''),
        'charset' => 'utf8mb4',
    ],
];
