-- v1.3.34：产品办理方式（系统下单 / 直接跳转外链 / 下单后跳转外链）
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `service_mode` TINYINT NOT NULL DEFAULT 0 COMMENT ''办理方式：0系统内下单 1直接跳转外链 2下单后跳转外链'' AFTER `channel_product_code`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'service_mode');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `redirect_url` VARCHAR(1000) NULL COMMENT ''跳转链接（service_mode=1/2 使用）'' AFTER `service_mode`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'redirect_url');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `product_specs` ADD COLUMN `redirect_url` VARCHAR(1000) NULL COMMENT ''规格跳转链接（留空沿用商品跳转链接）'' AFTER `upstream_code`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_specs' AND COLUMN_NAME = 'redirect_url');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
