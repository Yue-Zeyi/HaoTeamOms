-- ------------------------------------------------------------------
-- v1.1.8 / 01：orders.device_no 唯一索引
--
-- 设备号是售后定位凭证，应用层已在编辑订单/发货时查重；
-- 唯一索引用于兜住并发提交，允许 NULL（未登记设备号的普通订单）。
--
-- 幂等：索引已存在时跳过。
-- ------------------------------------------------------------------

SET @db := DATABASE();

SET @has_index := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'orders'
    AND INDEX_NAME = 'uk_orders_device_no'
);

SET @sql := IF(
  @has_index = 0,
  'ALTER TABLE `orders` ADD UNIQUE KEY `uk_orders_device_no` (`device_no`)',
  'SET @noop = 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
