-- 排期本 · 多账号定时发布管理系统
-- 迁移 014：内容库「已发标记」与「AI 分析结果」
-- published_at 记录标记已发的时间；analysis_* 保存分析状态和结果。
-- 分析结果跟内容放在同一行：内容删了，分析数据跟着一起删。
-- ALTER 用 information_schema 判断后再执行，重复跑不会报「列已存在」。

SET NAMES utf8mb4;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `content_library` ADD COLUMN `published_at` DATETIME NULL COMMENT ''标记已发的时间'' AFTER `tags`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_library' AND COLUMN_NAME = 'published_at');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `content_library` ADD COLUMN `analysis_status` VARCHAR(16) NOT NULL DEFAULT ''none'' COMMENT ''none 未分析 / queued 排队中 / running 分析中 / done 已完成 / failed 失败'' AFTER `published_at`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_library' AND COLUMN_NAME = 'analysis_status');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `content_library` ADD COLUMN `analysis_requested_at` DATETIME NULL AFTER `analysis_status`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_library' AND COLUMN_NAME = 'analysis_requested_at');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `content_library` ADD COLUMN `analysis_started_at` DATETIME NULL AFTER `analysis_requested_at`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_library' AND COLUMN_NAME = 'analysis_started_at');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `content_library` ADD COLUMN `analysis_finished_at` DATETIME NULL AFTER `analysis_started_at`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_library' AND COLUMN_NAME = 'analysis_finished_at');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `content_library` ADD COLUMN `analysis_error` VARCHAR(255) NULL AFTER `analysis_finished_at`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_library' AND COLUMN_NAME = 'analysis_error');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `content_library` ADD COLUMN `analysis_model` VARCHAR(128) NULL AFTER `analysis_error`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_library' AND COLUMN_NAME = 'analysis_model');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `content_library` ADD COLUMN `analysis_score` SMALLINT UNSIGNED NULL COMMENT ''内容质量分 0-100'' AFTER `analysis_model`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_library' AND COLUMN_NAME = 'analysis_score');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `content_library` ADD COLUMN `analysis_heat` SMALLINT UNSIGNED NULL COMMENT ''火爆潜力分 0-100'' AFTER `analysis_score`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_library' AND COLUMN_NAME = 'analysis_heat');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `content_library` ADD COLUMN `analysis_json` MEDIUMTEXT NULL COMMENT ''AI 分析结果（JSON）'' AFTER `analysis_heat`',
  'DO 0')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_library' AND COLUMN_NAME = 'analysis_json');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `content_library` ADD KEY `idx_content_library_analysis` (`analysis_status`, `analysis_requested_at`)',
  'DO 0')
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_library' AND INDEX_NAME = 'idx_content_library_analysis');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
