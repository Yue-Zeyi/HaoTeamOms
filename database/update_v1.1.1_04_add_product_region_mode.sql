-- 产品配送范围配置方式（幂等）
-- 1=按可发地区（白名单） 2=按禁发地区（后台反选，底层仍存 service_regions 补集）
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `region_mode` TINYINT NOT NULL DEFAULT 2 COMMENT ''配送范围配置方式：1按可发地区 2按禁发地区'' AFTER `service_regions`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'region_mode');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

-- 一次性迁移：白名单很小的商品保留「按可发地区」，其余改为「按禁发地区」
SET @migrated = (SELECT COUNT(*) FROM `settings` WHERE `s_key` = 'migrated_product_region_mode_v1');
SET @sql = IF(
  @migrated = 0,
  'UPDATE `products` SET `region_mode` = CASE WHEN `service_regions` IS NOT NULL AND JSON_LENGTH(`service_regions`) BETWEEN 1 AND 14 THEN 1 ELSE 2 END',
  'SELECT 1'
);
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

INSERT INTO `settings` (`s_key`, `s_value`)
VALUES ('migrated_product_region_mode_v1', '1')
ON DUPLICATE KEY UPDATE `s_key` = `s_key`;
