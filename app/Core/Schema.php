<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 轻量自检：确保便签表带有「专业便签」所需字段、AI 相关表存在。
 * 只在字段或表缺失时补齐，重复调用无副作用；部署时忘记跑迁移也不会把页面弄坏。
 */
final class Schema
{
    private const AI_TABLES = ['ai_channels', 'ai_usage', 'ai_documents', 'account_memories'];
    private const CONTENT_TABLES = ['content_library', 'slot_contents'];
    private const NOTIFY_TABLES = ['notification_settings', 'notification_channels', 'notification_logs'];
    /** 七天免登录与微信绑定要用到的两张表。 */
    private const AUTH_TABLES = ['remember_tokens', 'wechat_bindings'];
    /** 日期算法要用到的两张表：法定节假日库 + 开关。 */
    private const HOLIDAY_TABLES = ['holidays', 'holiday_settings'];

    /** 本请求内已经确认过内容表存在，避免每次都查 information_schema。 */
    private static bool $contentReady = false;
    /** 通知表是否可用；不可用时页面轮询安静返回空，设置页给出明确提示。 */
    private static ?bool $notifyReady = null;
    /** 免登录与微信绑定两张表是否可用。 */
    private static ?bool $authReady = null;
    /** 日期算法两张表是否可用。 */
    private static ?bool $holidayReady = null;
    /** 内容库 V1.7.1 新增列是否可用（已发标记 + AI 分析）。 */
    private static ?bool $contentColumnsReady = null;
    private const CONTENT_LIBRARY_COLUMNS = [
        'published_at' => "ALTER TABLE `content_library` ADD COLUMN `published_at` DATETIME NULL COMMENT '标记已发的时间' AFTER `tags`",
        'analysis_status' => "ALTER TABLE `content_library` ADD COLUMN `analysis_status` VARCHAR(16) NOT NULL DEFAULT 'none' COMMENT 'none 未分析 / queued 排队中 / running 分析中 / done 已完成 / failed 失败' AFTER `published_at`",
        'analysis_requested_at' => 'ALTER TABLE `content_library` ADD COLUMN `analysis_requested_at` DATETIME NULL AFTER `analysis_status`',
        'analysis_started_at' => 'ALTER TABLE `content_library` ADD COLUMN `analysis_started_at` DATETIME NULL AFTER `analysis_requested_at`',
        'analysis_finished_at' => 'ALTER TABLE `content_library` ADD COLUMN `analysis_finished_at` DATETIME NULL AFTER `analysis_started_at`',
        'analysis_error' => 'ALTER TABLE `content_library` ADD COLUMN `analysis_error` VARCHAR(255) NULL AFTER `analysis_finished_at`',
        'analysis_model' => 'ALTER TABLE `content_library` ADD COLUMN `analysis_model` VARCHAR(128) NULL AFTER `analysis_error`',
        'analysis_score' => 'ALTER TABLE `content_library` ADD COLUMN `analysis_score` SMALLINT UNSIGNED NULL AFTER `analysis_model`',
        'analysis_heat' => 'ALTER TABLE `content_library` ADD COLUMN `analysis_heat` SMALLINT UNSIGNED NULL AFTER `analysis_score`',
        'analysis_json' => 'ALTER TABLE `content_library` ADD COLUMN `analysis_json` MEDIUMTEXT NULL AFTER `analysis_heat`',
    ];
    private const NOTE_COLUMNS = [
        'title' => "ALTER TABLE `notes` ADD COLUMN `title` VARCHAR(200) NOT NULL DEFAULT '' AFTER `body`",
        'color' => "ALTER TABLE `notes` ADD COLUMN `color` VARCHAR(16) NOT NULL DEFAULT '' AFTER `title`",
        'items_json' => 'ALTER TABLE `notes` ADD COLUMN `items_json` JSON NULL AFTER `color`',
    ];

    public static function ensureNotes(): void
    {
        $pdo = Db::pdo();
        $stmt = $pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute(['notes']);
        $existing = [];
        foreach ($stmt->fetchAll() as $row) {
            $existing[strtolower((string) $row['COLUMN_NAME'])] = true;
        }
        if ($existing === []) {
            return; // 表都还没有，交给迁移处理
        }

        foreach (self::NOTE_COLUMNS as $column => $alter) {
            if (isset($existing[$column])) {
                continue;
            }
            try {
                $pdo->exec($alter);
            } catch (\Throwable $e) {
                // 没有 ALTER 权限时交给迁移脚本处理，这里不阻断请求
                return;
            }
        }
    }

    /**
     * AI 相关表缺失时按 003 迁移文件补建。
     * 表都在时只做一次 information_schema 查询，开销可以忽略。
     */
    public static function ensureAi(): void
    {
        $pdo = Db::pdo();
        $placeholders = implode(', ', array_fill(0, count(self::AI_TABLES), '?'));
        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')'
        );
        $stmt->execute(self::AI_TABLES);
        $existing = [];
        foreach ($stmt->fetchAll() as $row) {
            $existing[strtolower((string) $row['TABLE_NAME'])] = true;
        }
        if (count($existing) >= count(self::AI_TABLES)) {
            return;
        }

        $file = APP_ROOT . '/database/migrations/003_ai.sql';
        if (!is_file($file)) {
            return; // 迁移文件不在，交给人工处理
        }
        try {
            foreach (self::splitStatements((string) file_get_contents($file)) as $statement) {
                $pdo->exec($statement);
            }
        } catch (\Throwable $e) {
            // 没有建表权限时交给迁移脚本处理
        }

        // 建完再确认一次：还缺就是没有建表权限，给一句能看懂的话，别让后面的查询报 500
        $stmt->execute(self::AI_TABLES);
        if (count($stmt->fetchAll()) < count(self::AI_TABLES)) {
            throw ApiException::unprocessable(
                'AI 数据表还没建好：请在 phpMyAdmin 里执行 database/migrations/003_ai.sql，或给数据库账号建表权限'
            );
        }
    }

    /**
     * 内容槽与内容库表缺失时按 004 迁移文件补建。
     * 部署时忘记跑迁移也不会把页面弄坏：能建就自动建，建不了就给一句能看懂的话。
     */
    public static function ensureContent(): void
    {
        if (self::$contentReady) {
            return;
        }
        $pdo = Db::pdo();
        $placeholders = implode(', ', array_fill(0, count(self::CONTENT_TABLES), '?'));
        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')'
        );
        $stmt->execute(self::CONTENT_TABLES);
        if (count($stmt->fetchAll()) >= count(self::CONTENT_TABLES)) {
            self::$contentReady = true;
            return;
        }

        $file = APP_ROOT . '/database/migrations/004_content.sql';
        if (is_file($file)) {
            try {
                foreach (self::splitStatements((string) file_get_contents($file)) as $statement) {
                    $pdo->exec($statement);
                }
            } catch (\Throwable $e) {
                // 没有建表权限时交给迁移脚本处理
            }
        }

        $stmt->execute(self::CONTENT_TABLES);
        if (count($stmt->fetchAll()) < count(self::CONTENT_TABLES)) {
            throw ApiException::unprocessable(
                '内容库数据表还没建好：请在 phpMyAdmin 里执行 database/migrations/004_content.sql，或给数据库账号建表权限'
            );
        }
        self::$contentReady = true;
    }

    /**
     * 内容库 V1.7.1 新增列（已发标记 + AI 分析结果）缺哪列补哪列。
     * 忘记跑 014 迁移也不会把内容库弄坏：能补就自动补，补不了返回 false，由调用方安静降级。
     */
    public static function ensureContentColumns(): bool
    {
        if (self::$contentColumnsReady !== null) {
            return self::$contentColumnsReady;
        }
        $pdo = Db::pdo();
        $stmt = $pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute(['content_library']);
        $existing = [];
        foreach ($stmt->fetchAll() as $row) {
            $existing[strtolower((string) $row['COLUMN_NAME'])] = true;
        }
        if ($existing === []) {
            return self::$contentColumnsReady = false; // 表都还没有，交给迁移处理
        }

        $missing = [];
        foreach (self::CONTENT_LIBRARY_COLUMNS as $column => $alter) {
            if (!isset($existing[$column])) {
                $missing[$column] = $alter;
            }
        }
        if ($missing !== []) {
            foreach ($missing as $alter) {
                try {
                    $pdo->exec($alter);
                } catch (\Throwable $e) {
                    return self::$contentColumnsReady = false;
                }
            }
        }

        // 排队取任务用的索引，建不上不影响功能
        try {
            $idx = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
            );
            $idx->execute(['content_library', 'idx_content_library_analysis']);
            if ((int) $idx->fetchColumn() === 0) {
                $pdo->exec(
                    'ALTER TABLE `content_library` ADD KEY `idx_content_library_analysis` (`analysis_status`, `analysis_requested_at`)'
                );
            }
        } catch (\Throwable $e) {
            // 忽略
        }

        return self::$contentColumnsReady = true;
    }

    /**
     * 推送提醒三张表缺失时按 005 迁移文件补建。
     * 返回是否可用：建不了（比如数据库账号没有建表权限）就返回 false，由调用方决定是报错还是安静降级。
     */
    public static function ensureNotifications(): bool
    {
        if (self::$notifyReady !== null) {
            return self::$notifyReady;
        }
        $pdo = Db::pdo();
        $placeholders = implode(', ', array_fill(0, count(self::NOTIFY_TABLES), '?'));
        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')'
        );
        $stmt->execute(self::NOTIFY_TABLES);
        if (count($stmt->fetchAll()) >= count(self::NOTIFY_TABLES)) {
            self::$notifyReady = true;
            return true;
        }

        $file = APP_ROOT . '/database/migrations/005_notify.sql';
        if (is_file($file)) {
            try {
                foreach (self::splitStatements((string) file_get_contents($file)) as $statement) {
                    $pdo->exec($statement);
                }
            } catch (\Throwable $e) {
                // 没有建表权限时交给迁移脚本处理
            }
        }

        $stmt->execute(self::NOTIFY_TABLES);
        self::$notifyReady = count($stmt->fetchAll()) >= count(self::NOTIFY_TABLES);
        return self::$notifyReady;
    }

    /**
     * 七天免登录、微信绑定两张表缺失时按 012 迁移文件补建。
     * 返回是否可用：建不了（没有建表权限）就返回 false，调用方安静降级，不把登录弄挂。
     */
    public static function ensureAuthTables(): bool
    {
        if (self::$authReady !== null) {
            return self::$authReady;
        }
        try {
            $pdo = Db::pdo();
            $placeholders = implode(', ', array_fill(0, count(self::AUTH_TABLES), '?'));
            $stmt = $pdo->prepare(
                'SELECT TABLE_NAME FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')'
            );
            $stmt->execute(self::AUTH_TABLES);
            if (count($stmt->fetchAll()) >= count(self::AUTH_TABLES)) {
                self::$authReady = true;
                return true;
            }

            $file = APP_ROOT . '/database/migrations/012_login_wechat.sql';
            if (is_file($file)) {
                foreach (self::splitStatements((string) file_get_contents($file)) as $statement) {
                    $pdo->exec($statement);
                }
            }

            $stmt->execute(self::AUTH_TABLES);
            self::$authReady = count($stmt->fetchAll()) >= count(self::AUTH_TABLES);
        } catch (\Throwable $e) {
            self::$authReady = false;
        }
        return self::$authReady;
    }

    /**
     * 日期算法两张表缺失时按 013 迁移文件补建。
     * 返回是否可用：建不了（没有建表权限）就返回 false，调用方安静降级，不影响排期与提醒。
     */
    public static function ensureHolidays(): bool
    {
        if (self::$holidayReady !== null) {
            return self::$holidayReady;
        }
        try {
            $pdo = Db::pdo();
            $placeholders = implode(', ', array_fill(0, count(self::HOLIDAY_TABLES), '?'));
            $stmt = $pdo->prepare(
                'SELECT TABLE_NAME FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')'
            );
            $stmt->execute(self::HOLIDAY_TABLES);
            if (count($stmt->fetchAll()) >= count(self::HOLIDAY_TABLES)) {
                self::$holidayReady = true;
                return true;
            }

            $file = APP_ROOT . '/database/migrations/013_holidays.sql';
            if (is_file($file)) {
                foreach (self::splitStatements((string) file_get_contents($file)) as $statement) {
                    $pdo->exec($statement);
                }
            }

            $stmt->execute(self::HOLIDAY_TABLES);
            self::$holidayReady = count($stmt->fetchAll()) >= count(self::HOLIDAY_TABLES);
        } catch (\Throwable $e) {
            self::$holidayReady = false;
        }
        return self::$holidayReady;
    }

    /** 按分号切分迁移文件里的语句（跳过空行与 -- 注释行）。 */
    private static function splitStatements(string $sql): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $sql) ?: [];
        $clean = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            $clean[] = $line;
        }
        $parts = preg_split('/;\s*\r\n|;\s*\n|;\s*\r/', implode("\n", $clean)) ?: [];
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
}
