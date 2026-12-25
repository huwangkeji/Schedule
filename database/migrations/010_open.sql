-- 排期本 · 多账号定时发布管理系统
-- 迁移 010：开放接口与 Webhook、iCal 订阅、发布助手
-- api_keys / webhooks.secret / ical_tokens 都是凭据：备份导出时整表排除，页面只显示掩码。

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `api_keys` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(64) NOT NULL,
  `key_prefix` VARCHAR(24) NOT NULL COMMENT '只用于页面显示，如 pqb_live_ab12',
  `key_hash` CHAR(64) NOT NULL COMMENT 'SHA-256，明文只在创建时返回一次',
  `scope` VARCHAR(16) NOT NULL DEFAULT 'read' COMMENT 'read 只读 / write 读写',
  `revoked_at` DATETIME NULL,
  `last_used_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_api_keys_hash` (`key_hash`),
  KEY `idx_api_keys_active` (`revoked_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `webhooks` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(64) NOT NULL,
  `url` VARCHAR(500) NOT NULL,
  `secret` VARCHAR(255) NULL COMMENT 'HMAC 签名密钥，加密存储',
  `events` VARCHAR(255) NOT NULL DEFAULT 'plan.changed,slot.checked',
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `last_delivery_at` DATETIME NULL,
  `last_status` VARCHAR(16) NULL,
  `last_error` VARCHAR(500) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_webhooks_enabled` (`enabled`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `webhook_deliveries` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `webhook_id` BIGINT UNSIGNED NOT NULL,
  `event` VARCHAR(32) NOT NULL,
  `payload_json` JSON NOT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT 'pending 待发 / sent 已发 / failed 失败',
  `attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `last_error` VARCHAR(500) NULL,
  `next_retry_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `sent_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `idx_webhook_deliveries_retry` (`status`, `next_retry_at`),
  KEY `idx_webhook_deliveries_hook` (`webhook_id`, `created_at`),
  CONSTRAINT `fk_webhook_deliveries_hook` FOREIGN KEY (`webhook_id`) REFERENCES `webhooks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ical_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NULL,
  `token_hash` CHAR(64) NOT NULL,
  `revoked_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_ical_tokens_hash` (`token_hash`),
  KEY `idx_ical_tokens_active` (`revoked_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `slot_publish` (
  `slot_id` BIGINT UNSIGNED NOT NULL,
  `opened_at` DATETIME NOT NULL,
  `opened_count` INT UNSIGNED NOT NULL DEFAULT 1,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`slot_id`),
  CONSTRAINT `fk_slot_publish_slot` FOREIGN KEY (`slot_id`) REFERENCES `slots` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 平台后台地址（发布助手「去后台」按钮用）
SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `platforms` ADD COLUMN `backend_url` VARCHAR(500) NULL COMMENT ''发布后台地址，发布助手跳转用''',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'platforms' AND COLUMN_NAME = 'backend_url');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
