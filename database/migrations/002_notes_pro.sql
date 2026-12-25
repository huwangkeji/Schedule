-- 排期本 · 多账号定时发布管理系统
-- 迁移 002：便签升级为「专业便签」
-- 新增字段：title（标题）、color（颜色）、items_json（待办清单）。
-- 每段都先检查字段是否已存在，重复执行不会报错。

SET @sql = (SELECT IF(COUNT(*) = 0, "ALTER TABLE `notes` ADD COLUMN `title` VARCHAR(200) NOT NULL DEFAULT '' AFTER `body`", "SET @noop = 1") FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notes' AND COLUMN_NAME = 'title');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = (SELECT IF(COUNT(*) = 0, "ALTER TABLE `notes` ADD COLUMN `color` VARCHAR(16) NOT NULL DEFAULT '' AFTER `title`", "SET @noop = 1") FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notes' AND COLUMN_NAME = 'color');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = (SELECT IF(COUNT(*) = 0, "ALTER TABLE `notes` ADD COLUMN `items_json` JSON NULL AFTER `color`", "SET @noop = 1") FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notes' AND COLUMN_NAME = 'items_json');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
