-- v1.3.16：订单列表查询索引
-- 背景：列表固定 ORDER BY id DESC，而原索引都是 (状态, created_at)，
--       导致按状态筛选后仍要 filesort；号码/财务状态没有索引，会退化成主键扫描。
-- 说明：MySQL 8 加二级索引为 Online DDL，不锁写；大表建议低峰执行。

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD INDEX `idx_status_id` (`status`, `id`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_status_id');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD INDEX `idx_pay_status_id` (`pay_status`, `id`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_pay_status_id');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD INDEX `idx_number_status_id` (`number_status`, `id`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_number_status_id');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD INDEX `idx_financial_status_id` (`financial_status`, `id`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_financial_status_id');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD INDEX `idx_iccid` (`iccid`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_iccid');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
