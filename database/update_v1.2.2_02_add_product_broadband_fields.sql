-- v1.2.2：宽带单宽/融合宽带字段
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `is_converged` TINYINT NOT NULL DEFAULT 0 COMMENT ''宽带类型：0单宽 1融合宽带'' AFTER `product_type`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'is_converged');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `broadband_rate` VARCHAR(50) NULL COMMENT ''宽带速率（宽带专用）'' AFTER `data_directional`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'broadband_rate');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `broadband_extra` VARCHAR(100) NULL COMMENT ''宽带附加说明（如送IPTV、含光猫）'' AFTER `broadband_rate`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'broadband_extra');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

-- 历史宽带：把速率从 data_general、附加说明从 data_directional 迁移到新字段
UPDATE `products`
SET `broadband_rate` = `data_general`
WHERE `product_type` = 'broadband'
  AND `is_converged` = 0
  AND (`broadband_rate` IS NULL OR `broadband_rate` = '')
  AND `data_general` IS NOT NULL
  AND `data_general` <> '';

UPDATE `products`
SET `data_general` = NULL
WHERE `product_type` = 'broadband'
  AND `is_converged` = 0
  AND `data_general` IS NOT NULL
  AND `broadband_rate` IS NOT NULL
  AND `broadband_rate` <> '';

UPDATE `products`
SET `broadband_extra` = `data_directional`
WHERE `product_type` = 'broadband'
  AND `is_converged` = 0
  AND (`broadband_extra` IS NULL OR `broadband_extra` = '')
  AND `data_directional` IS NOT NULL
  AND `data_directional` <> '';

UPDATE `products`
SET `data_directional` = NULL
WHERE `product_type` = 'broadband'
  AND `is_converged` = 0
  AND `data_directional` IS NOT NULL
  AND `broadband_extra` IS NOT NULL
  AND `broadband_extra` <> '';

-- 仍没有速率的宽带，从标题补一次（1000M / 千兆）
UPDATE `products`
SET `broadband_rate` = REGEXP_SUBSTR(`title`, '[0-9]+M')
WHERE `product_type` = 'broadband'
  AND (`broadband_rate` IS NULL OR `broadband_rate` = '')
  AND `title` REGEXP '[0-9]+M';

UPDATE `products`
SET `broadband_rate` = '1000M'
WHERE `product_type` = 'broadband'
  AND (`broadband_rate` IS NULL OR `broadband_rate` = '')
  AND `title` LIKE '%千兆%';
