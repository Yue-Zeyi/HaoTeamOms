-- 设备销售：products 增加设备支持运营商多选（幂等）
SET @exists = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'products'
    AND COLUMN_NAME = 'supported_operators'
);
SET @sql = IF(
  @exists = 0,
  'ALTER TABLE `products` ADD COLUMN `supported_operators` JSON NULL COMMENT ''设备支持运营商数组；号卡/宽带仍用 operator'' AFTER `operator`',
  'SET @noop = 1'
);
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
