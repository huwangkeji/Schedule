-- 排期本 · 多账号定时发布管理系统
-- 迁移 013：日期算法（法定节假日库 + 四个开关）
-- 每张表都用 IF NOT EXISTS，重复执行不会报错。
--
-- holidays：法定节假日库。AI 获取或手工添加，日期唯一。
-- holiday_settings：日期算法的开关，整站一份（id 固定为 1）。
--   ai_fetch         允许用 AI 获取法定节假日
--   skip_notify      节假日不推送提醒
--   skip_plan_update 节假日不强制更新排期（自动生成时按休息日处理）
--   skip_missed      节假日不计入漏发与完成率

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `holidays` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `date` DATE NOT NULL,
  `name` VARCHAR(64) NOT NULL DEFAULT '',
  `source` VARCHAR(16) NOT NULL DEFAULT 'ai',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_holidays_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `holiday_settings` (
  `id` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `ai_fetch` TINYINT(1) NOT NULL DEFAULT 1,
  `skip_notify` TINYINT(1) NOT NULL DEFAULT 1,
  `skip_plan_update` TINYINT(1) NOT NULL DEFAULT 1,
  `skip_missed` TINYINT(1) NOT NULL DEFAULT 1,
  `last_fetch_year` SMALLINT UNSIGNED NULL,
  `last_fetch_at` DATETIME NULL,
  `last_fetch_message` VARCHAR(255) NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
