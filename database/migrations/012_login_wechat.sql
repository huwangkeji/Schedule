-- 排期本 · 多账号定时发布管理系统
-- 迁移 012：七天免登录 + 微信扫码登录
-- remember_tokens：勾了「七天免登录」才写，一条令牌对应一个浏览器；
-- wechat_bindings：一个微信号只能绑一个系统账号，扫码登录靠它认人。
-- 两张表都是 CREATE TABLE IF NOT EXISTS，重复执行不会报错。

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `remember_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `selector` CHAR(32) NOT NULL COMMENT '令牌前半段，用来查库',
  `validator_hash` CHAR(64) NOT NULL COMMENT '令牌后半段的 sha256，库里不存明文',
  `pwd_sig` CHAR(32) NOT NULL DEFAULT '' COMMENT '签发时的密码指纹，改密码后旧令牌自动作废',
  `expires_at` DATETIME NOT NULL COMMENT 'UTC 时间',
  `created_at` DATETIME NOT NULL,
  `last_used_at` DATETIME NOT NULL,
  `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
  `ip` VARCHAR(45) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_remember_selector` (`selector`),
  KEY `idx_remember_user` (`user_id`, `expires_at`),
  KEY `idx_remember_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `wechat_bindings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `openid` VARCHAR(64) NOT NULL,
  `unionid` VARCHAR(64) NULL,
  `nickname` VARCHAR(64) NOT NULL DEFAULT '',
  `avatar` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_wechat_openid` (`openid`),
  UNIQUE KEY `uk_wechat_user` (`user_id`),
  KEY `idx_wechat_unionid` (`unionid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
