-- v1.3.32：产品套餐规格表 + 订单规格快照字段
CREATE TABLE IF NOT EXISTS `product_specs` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id`    INT UNSIGNED    NOT NULL               COMMENT '所属产品',
  `spec_name`     VARCHAR(100)    NOT NULL               COMMENT '规格名称（如 300M/500M/1000M）',
  `spec_desc`     VARCHAR(255)    NULL                   COMMENT '规格描述（展示说明）',
  `upstream_code` VARCHAR(100)    NULL                   COMMENT '规格对应的上游编码（留空沿用商品上游编码）',
  `commission`    DECIMAL(10,2)   NULL                   COMMENT '规格佣金（留空沿用商品佣金）',
  `status`        TINYINT         NOT NULL DEFAULT 1     COMMENT '1启用 0停用',
  `sort`          INT             NOT NULL DEFAULT 0     COMMENT '排序（越小越靠前）',
  `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_product_spec_name` (`product_id`, `spec_name`),
  KEY `idx_product_sort` (`product_id`, `status`, `sort`, `id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '产品套餐规格';

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `spec_id` BIGINT UNSIGNED NULL COMMENT ''所选规格 ID'' AFTER `product_id`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'spec_id');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `spec_name` VARCHAR(100) NULL COMMENT ''所选规格名称快照'' AFTER `spec_id`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'spec_name');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `spec_desc` VARCHAR(255) NULL COMMENT ''所选规格描述快照'' AFTER `spec_name`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'spec_desc');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD KEY `idx_spec_id` (`spec_id`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_spec_id');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
