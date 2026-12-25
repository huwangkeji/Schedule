-- 排期本 · 多账号定时发布管理系统
-- 迁移 008：多用户与操作日志
-- users 新增角色、状态、显示名、最后登录时间；audit_logs 记录谁在什么时候改了什么。
-- ALTER 用 information_schema 判断后再执行，重复跑不会报「列已存在」。

SET NAMES utf8mb4;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `users` ADD COLUMN `role` VARCHAR(16) NOT NULL DEFAULT ''admin'' COMMENT ''admin 管理员 / member 普通成员'' AFTER `password_hash`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `users` ADD COLUMN `status` VARCHAR(16) NOT NULL DEFAULT ''active'' COMMENT ''active 正常 / disabled 已停用'' AFTER `role`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'status');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `users` ADD COLUMN `display_name` VARCHAR(64) NULL AFTER `status`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'display_name');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `users` ADD COLUMN `last_login_at` DATETIME NULL AFTER `display_name`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'last_login_at');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NULL,
  `user_login` VARCHAR(64) NOT NULL DEFAULT '',
  `action` VARCHAR(48) NOT NULL COMMENT '如 account.delete / backup.restore / user.password',
  `target_type` VARCHAR(32) NOT NULL DEFAULT '',
  `target_id` VARCHAR(64) NOT NULL DEFAULT '',
  `summary` VARCHAR(255) NOT NULL DEFAULT '',
  `before_json` JSON NULL COMMENT '变更前（已去掉密码、密钥等敏感字段）',
  `after_json` JSON NULL COMMENT '变更后（已去掉密码、密钥等敏感字段）',
  `ip` VARCHAR(45) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_audit_created` (`created_at`, `id`),
  KEY `idx_audit_user` (`user_id`, `created_at`),
  KEY `idx_audit_target` (`target_type`, `target_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
