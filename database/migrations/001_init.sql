-- 排期本 · 多账号定时发布管理系统
-- 迁移 001：初始化全部业务表
-- 约定：主键 BIGINT；业务日期 DATE；时间格为当天分钟数 0..1439；
--       所有时间戳按 UTC 存储，展示时转北京时间。

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `login` VARCHAR(64) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `preferences_json` JSON NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_users_login` (`login`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `platforms` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(64) NOT NULL,
  `sort_no` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_platforms_name` (`name`),
  KEY `idx_platforms_sort` (`sort_no`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `accounts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `platform_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(64) NOT NULL,
  `status` ENUM('active','paused','archived') NOT NULL DEFAULT 'active',
  `sort_no` INT NOT NULL DEFAULT 0,
  `memo` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_accounts_platform_name` (`platform_id`, `name`),
  KEY `idx_accounts_platform_sort` (`platform_id`, `sort_no`, `id`),
  CONSTRAINT `fk_accounts_platform` FOREIGN KEY (`platform_id`) REFERENCES `platforms` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rules` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `valid_from` DATE NOT NULL,
  `valid_to` DATE NOT NULL,
  `mode` ENUM('even','fixed','random','manual') NOT NULL,
  `config_json` JSON NOT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_rules_account_range` (`account_id`, `valid_from`, `valid_to`),
  CONSTRAINT `fk_rules_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `day_plans` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `plan_date` DATE NOT NULL,
  `rule_id` BIGINT UNSIGNED NULL,
  `day_type` ENUM('normal','rest') NOT NULL DEFAULT 'normal',
  `version` INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_day_plans_account_date` (`account_id`, `plan_date`),
  KEY `idx_day_plans_date_account` (`plan_date`, `account_id`),
  CONSTRAINT `fk_day_plans_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`),
  CONSTRAINT `fk_day_plans_rule` FOREIGN KEY (`rule_id`) REFERENCES `rules` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `slots` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `plan_id` BIGINT UNSIGNED NOT NULL,
  `minute_of_day` SMALLINT UNSIGNED NOT NULL,
  `checked_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_slots_plan_minute` (`plan_id`, `minute_of_day`),
  KEY `idx_slots_plan` (`plan_id`, `minute_of_day`),
  CONSTRAINT `fk_slots_plan` FOREIGN KEY (`plan_id`) REFERENCES `day_plans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `operations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` VARCHAR(96) NOT NULL,
  `plan_id` BIGINT UNSIGNED NULL,
  `version_after` INT UNSIGNED NULL,
  `op_type` VARCHAR(32) NOT NULL,
  `params_hash` CHAR(64) NOT NULL,
  `changes_json` JSON NOT NULL,
  `result_json` JSON NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_operations_request` (`request_id`),
  KEY `idx_operations_plan` (`plan_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `body` TEXT NOT NULL,
  `pinned` TINYINT(1) NOT NULL DEFAULT 0,
  `version` INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_notes_order` (`pinned`, `updated_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 预置平台：今日头条、微信公众号
INSERT INTO `platforms` (`name`, `sort_no`, `created_at`, `updated_at`)
SELECT '今日头条', 10, UTC_TIMESTAMP(), UTC_TIMESTAMP()
WHERE NOT EXISTS (SELECT 1 FROM `platforms` WHERE `name` = '今日头条');

INSERT INTO `platforms` (`name`, `sort_no`, `created_at`, `updated_at`)
SELECT '微信公众号', 20, UTC_TIMESTAMP(), UTC_TIMESTAMP()
WHERE NOT EXISTS (SELECT 1 FROM `platforms` WHERE `name` = '微信公众号');
