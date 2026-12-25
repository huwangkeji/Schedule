-- 排期本 · 多账号定时发布管理系统
-- 迁移 011：主动告警、开放接口补充字段
-- 每张表都用 IF NOT EXISTS，重复执行不会报错。

SET NAMES utf8mb4;

-- 主动告警：同一条告警 24 小时内不重复发。
-- alert_key 是幂等键，例如 streak:12（账号 12 连续漏发）、hour:12:9（账号 12 的 9 点档连漏 3 次）、ai:3（通道 3 连败）。
CREATE TABLE IF NOT EXISTS `alerts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `alert_key` VARCHAR(120) NOT NULL,
  `alert_type` VARCHAR(24) NOT NULL COMMENT 'streak 连续漏发 / hour 时段连漏 / ai 通道异常',
  `account_id` BIGINT UNSIGNED NULL,
  `title` VARCHAR(200) NOT NULL DEFAULT '',
  `body` TEXT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT 'pending 待发 / sent 已发 / failed 失败 / deferred 免打扰中',
  `channels_json` JSON NULL COMMENT '每个渠道的发送结果',
  `error_message` VARCHAR(500) NULL,
  `first_seen_at` DATETIME NOT NULL,
  `last_sent_at` DATETIME NULL,
  `sent_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `read_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_alerts_key` (`alert_key`),
  KEY `idx_alerts_status` (`status`, `updated_at`),
  KEY `idx_alerts_read` (`read_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- API Key 记一下是谁创建的：开放接口写操作要能落到具体的人头上
SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `api_keys` ADD COLUMN `user_id` BIGINT UNSIGNED NULL COMMENT ''创建人''',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_keys' AND COLUMN_NAME = 'user_id');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- iCal 令牌记一下最近一次被订阅的时间，方便判断「日历还连着吗」
SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `ical_tokens` ADD COLUMN `last_used_at` DATETIME NULL',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ical_tokens' AND COLUMN_NAME = 'last_used_at');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
