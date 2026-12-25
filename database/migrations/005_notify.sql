-- 排期本 · 多账号定时发布管理系统
-- 迁移 005：到点推送提醒（通知设置、通知渠道、推送记录）
-- 每张表都用 IF NOT EXISTS，重复执行不会报错。
-- 渠道配置里可能带 Webhook 地址和邮箱密码：加密存储，备份导出时整表排除。

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `notification_settings` (
  `user_id` BIGINT UNSIGNED NOT NULL,
  `lead_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '提前量：0 准点 / 5 / 15 / 30',
  `overdue_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 30 COMMENT '过点多久没勾算逾期',
  `dnd_start` SMALLINT UNSIGNED NULL COMMENT '免打扰开始（当天分钟数），NULL 表示不启用',
  `dnd_end` SMALLINT UNSIGNED NULL COMMENT '免打扰结束（当天分钟数）',
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notification_channels` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NULL,
  `type` VARCHAR(16) NOT NULL COMMENT 'browser / wecom / feishu / email',
  `name` VARCHAR(64) NOT NULL DEFAULT '',
  `config_json` TEXT NULL COMMENT '加密后的配置，页面只回显掩码',
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `last_test_at` DATETIME NULL,
  `last_test_ok` TINYINT(1) NULL,
  `last_test_message` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_notify_channels_enabled` (`enabled`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notification_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slot_id` BIGINT UNSIGNED NULL,
  `plan_date` DATE NULL,
  `account_id` BIGINT UNSIGNED NULL,
  `event` VARCHAR(16) NOT NULL DEFAULT 'upcoming' COMMENT 'upcoming 到点 / overdue 逾期 / test 渠道测试',
  `lead_minutes` SMALLINT UNSIGNED NULL,
  `channel_id` BIGINT UNSIGNED NULL,
  `channel_type` VARCHAR(16) NOT NULL DEFAULT '',
  `dedupe_key` VARCHAR(160) NOT NULL COMMENT '幂等键：同一时间格同一事件同一渠道只推一次',
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT 'pending 待展示 / sent 已发 / failed 失败 / skipped 跳过',
  `title` VARCHAR(200) NOT NULL DEFAULT '',
  `body` TEXT NULL,
  `error_message` VARCHAR(500) NULL,
  `created_at` DATETIME NOT NULL,
  `sent_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_notify_logs_dedupe` (`dedupe_key`),
  KEY `idx_notify_logs_status` (`status`, `created_at`),
  KEY `idx_notify_logs_slot` (`slot_id`, `plan_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
