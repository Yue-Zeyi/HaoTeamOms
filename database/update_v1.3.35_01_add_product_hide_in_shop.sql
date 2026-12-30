-- v1.3.35：产品支持店铺隐藏（仅通过单独分享的产品链接访问下单）
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `hide_in_shop` TINYINT NOT NULL DEFAULT 0 COMMENT ''店铺隐藏：1仅通过链接访问 0正常展示'' AFTER `is_top`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'hide_in_shop');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
