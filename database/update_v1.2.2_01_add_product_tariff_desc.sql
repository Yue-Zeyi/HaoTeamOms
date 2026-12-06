-- v1.2.2：产品详情模板资费说明字段
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `tariff_desc` TEXT NULL COMMENT ''资费说明（详情模板专用，纯文本多行）'' AFTER `detail_content`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'tariff_desc');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
