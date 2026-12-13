-- v1.3.16：订单退款状态字段（退款并发抢占，避免同单重复退款）
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `refund_state` TINYINT NOT NULL DEFAULT 0 COMMENT ''退款状态 0未退 1退款处理中 2已退款（并发抢占用）'' AFTER `pay_status`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'orders'
  AND COLUMN_NAME = 'refund_state');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

-- 回填历史：已全额退款的订单标为「已退款」，便于与新逻辑一致
UPDATE `orders` SET `refund_state` = 2 WHERE `pay_status` = 2 AND `refund_state` = 0;
