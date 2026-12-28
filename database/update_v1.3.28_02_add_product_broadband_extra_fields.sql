-- v1.3.28：宽带上下行/安装费字段
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `broadband_up_rate` VARCHAR(50) NULL COMMENT ''宽带上行速率（如 20M）'' AFTER `broadband_rate`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'broadband_up_rate');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `broadband_install_cost` DECIMAL(10,2) NULL COMMENT ''宽带安装/调测费（元）'' AFTER `broadband_extra`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'broadband_install_cost');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
