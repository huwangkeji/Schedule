-- 排期本 · 多账号定时发布管理系统
-- 迁移 006：规则表达力扩展（特殊日历、规则模板）
-- 每张表都用 IF NOT EXISTS，重复执行不会报错。
--
-- calendar_overrides：某一天的例外安排。
--   account_id = 0 表示「全部账号」，否则只对某个账号生效（账号级优先于全局）。
--   type = holiday 节假日停更（当天不生成排期、不计漏发）
--        = boost   大促加更（只改条数，可选改时间段，其余沿用账号规则）
--        = custom  完全自定义（当天用这份完整配置）
-- rule_templates：常用的规则组合，新增账号或复制规则时可直接套用。

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `calendar_overrides` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account_id` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = 全部账号',
  `date` DATE NOT NULL,
  `type` VARCHAR(16) NOT NULL DEFAULT 'holiday' COMMENT 'holiday 停更 / boost 加更 / custom 自定义',
  `config_json` JSON NULL COMMENT 'boost：{count,start?,end?}；custom：完整规则配置',
  `note` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_calendar_account_date` (`account_id`, `date`),
  KEY `idx_calendar_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rule_templates` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(64) NOT NULL,
  `config_json` JSON NOT NULL,
  `note` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_rule_templates_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
