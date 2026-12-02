-- 订单归档字段（幂等）
-- 归档只影响默认列表可见性，不改变订单业务数据。

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `archived_at` DATETIME NULL COMMENT ''归档时间（NULL=未归档）'' AFTER `completed_at`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'orders'
  AND COLUMN_NAME = 'archived_at');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `archived_by` INT UNSIGNED NULL COMMENT ''归档操作人ID'' AFTER `archived_at`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'orders'
  AND COLUMN_NAME = 'archived_by');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `archive_reason` VARCHAR(255) NULL COMMENT ''归档原因'' AFTER `archived_by`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'orders'
  AND COLUMN_NAME = 'archive_reason');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD INDEX `idx_archived_created` (`archived_at`, `created_at`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'orders'
  AND INDEX_NAME = 'idx_archived_created');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
