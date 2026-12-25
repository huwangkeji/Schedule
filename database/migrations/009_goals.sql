-- 排期本 · 多账号定时发布管理系统
-- 迁移 009：目标（周目标 / 月目标）
-- account_id = 0 表示「全部账号」；同一周期同一账号只保留一条目标。

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `goals` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `scope` VARCHAR(16) NOT NULL DEFAULT 'month' COMMENT 'week 本周 / month 本月',
  `period_start` DATE NOT NULL COMMENT '周：周一；月：1 号',
  `account_id` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = 全部账号',
  `target_count` INT UNSIGNED NOT NULL,
  `note` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_goals_period_account` (`scope`, `period_start`, `account_id`),
  KEY `idx_goals_period` (`period_start`, `scope`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
