-- v1.3.30：加宽产品图片 URL 字段，兼容号码之家等上游较长的图片地址
SET @sql = (SELECT IF(
  COUNT(*) > 0,
  'ALTER TABLE `products` MODIFY COLUMN `cover_img` VARCHAR(1000) NULL COMMENT ''封面图（兼容较长的上游图片 URL）''',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'cover_img'
  AND CHARACTER_MAXIMUM_LENGTH < 1000);

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) > 0,
  'ALTER TABLE `products` MODIFY COLUMN `photo4_demo` VARCHAR(1000) NULL COMMENT ''自定义照片示例图 URL（留空用系统默认）''',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'photo4_demo'
  AND CHARACTER_MAXIMUM_LENGTH < 1000);

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
