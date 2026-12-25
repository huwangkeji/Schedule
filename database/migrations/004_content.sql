-- 排期本 · 多账号定时发布管理系统
-- 迁移 004：排期格内容槽 + 内容库
-- 每张表都用 IF NOT EXISTS，重复执行不会报错。
-- 内容槽与勾选完全解耦：只写 slot_contents，不碰 day_plans.version。

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `content_library` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account_id` BIGINT UNSIGNED NULL COMMENT 'NULL 表示通用内容，所有账号都能选',
  `title` VARCHAR(200) NOT NULL DEFAULT '',
  `body` TEXT NULL,
  `cover_url` VARCHAR(500) NULL,
  `tags` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_content_library_account` (`account_id`, `updated_at`),
  CONSTRAINT `fk_content_library_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `slot_contents` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slot_id` BIGINT UNSIGNED NOT NULL,
  `title` VARCHAR(200) NOT NULL DEFAULT '' COMMENT '与便签标题上限一致',
  `body` TEXT NULL,
  `cover_url` VARCHAR(500) NULL COMMENT '只允许 https:// 开头',
  `note` VARCHAR(255) NULL,
  `source` VARCHAR(16) NOT NULL DEFAULT 'manual' COMMENT 'manual 手工 / library 内容库 / reuse 复用上次',
  `library_id` BIGINT UNSIGNED NULL COMMENT '从内容库挂的：记来源，内容是复制的一份',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_slot_contents_slot` (`slot_id`),
  KEY `idx_slot_contents_library` (`library_id`),
  CONSTRAINT `fk_slot_contents_slot` FOREIGN KEY (`slot_id`) REFERENCES `slots` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_slot_contents_library` FOREIGN KEY (`library_id`) REFERENCES `content_library` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
