-- 产品置顶字段（幂等）
-- 置顶商品在 C 端列表优先展示，多个置顶商品之间仍按 sort / id 排序。

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `is_top` TINYINT NOT NULL DEFAULT 0 COMMENT ''C端置顶：1是 0否'' AFTER `sort`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'is_top');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD INDEX `idx_status_top_sort` (`status`, `is_top`, `sort`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND INDEX_NAME = 'idx_status_top_sort');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
