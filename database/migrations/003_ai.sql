-- 排期本 · 多账号定时发布管理系统
-- 迁移 003：AI 接入（模型通道、Token 消耗、AI 文档缓存、账号记忆）
-- 每张表都用 IF NOT EXISTS，重复执行不会报错。

CREATE TABLE IF NOT EXISTS `ai_channels` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(64) NOT NULL,
  `type` VARCHAR(32) NOT NULL DEFAULT 'openai',
  `protocol` VARCHAR(32) NOT NULL DEFAULT 'openai',
  `base_url` VARCHAR(255) NOT NULL,
  `api_key` VARCHAR(512) NOT NULL DEFAULT '',
  `model` VARCHAR(128) NOT NULL DEFAULT '',
  `max_tokens` INT UNSIGNED NOT NULL DEFAULT 4096,
  `max_output_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
  `context_window` INT UNSIGNED NOT NULL DEFAULT 0,
  `temperature` DECIMAL(3,2) NOT NULL DEFAULT 0.70,
  `top_p` DECIMAL(3,2) NOT NULL DEFAULT 1.00,
  `thinking` TINYINT(1) NOT NULL DEFAULT 0,
  `thinking_effort` VARCHAR(16) NOT NULL DEFAULT 'medium',
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `is_default` TINYINT(1) NOT NULL DEFAULT 0,
  `sort_no` INT NOT NULL DEFAULT 0,
  `last_test_at` DATETIME NULL,
  `last_test_ok` TINYINT(1) NULL,
  `last_test_message` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ai_channels_order` (`enabled`, `is_default`, `sort_no`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_usage` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `channel_id` BIGINT UNSIGNED NULL,
  `channel_name` VARCHAR(64) NOT NULL DEFAULT '',
  `scene` VARCHAR(32) NOT NULL DEFAULT 'other',
  `model` VARCHAR(128) NOT NULL DEFAULT '',
  `prompt_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
  `completion_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
  `ok` TINYINT(1) NOT NULL DEFAULT 1,
  `error_message` VARCHAR(255) NULL,
  `duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ai_usage_time` (`created_at`, `id`),
  KEY `idx_ai_usage_channel` (`channel_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_documents` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kind` VARCHAR(32) NOT NULL,
  `scope_key` VARCHAR(32) NOT NULL,
  `payload_json` LONGTEXT NULL,
  `raw_text` MEDIUMTEXT NULL,
  `channel_id` BIGINT UNSIGNED NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'ok',
  `error_message` VARCHAR(255) NULL,
  `generated_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_ai_documents` (`kind`, `scope_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `account_memories` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `ai_summary` TEXT NULL,
  `manual_notes` TEXT NULL,
  `metrics_json` TEXT NULL,
  `highlights_json` TEXT NULL,
  `version` INT UNSIGNED NOT NULL DEFAULT 1,
  `last_analyzed_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_account_memories` (`account_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
