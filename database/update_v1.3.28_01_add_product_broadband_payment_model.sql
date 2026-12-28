-- v1.3.28：宽带付费方式（包月 / 包年）
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `broadband_payment_model` TINYINT NOT NULL DEFAULT 0 COMMENT ''宽带付费方式：0包月 1包年'' AFTER `broadband_extra`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'broadband_payment_model');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
