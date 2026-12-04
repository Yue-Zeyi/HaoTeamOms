-- 设备订单：orders 增加设备号备注（幂等）
SET @exists = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'orders'
    AND COLUMN_NAME = 'device_no'
);
SET @sql = IF(
  @exists = 0,
  'ALTER TABLE `orders` ADD COLUMN `device_no` VARCHAR(64) NULL COMMENT ''设备号（设备订单发货备注）'' AFTER `iccid`',
  'SET @noop = 1'
);
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
