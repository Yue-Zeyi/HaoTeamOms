-- 企业微信阶段 2：客户档案 / 专属链接 / 订单客户关联（幂等）

-- orders 客户关联字段
SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `customer_id` BIGINT UNSIGNED NULL COMMENT ''关联客户档案 ID'' AFTER `promo_user_code`',
  'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'customer_id');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `service_admin_id` INT UNSIGNED NULL COMMENT ''服务人 admin_id'' AFTER `customer_id`',
  'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'service_admin_id');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `service_admin_name` VARCHAR(50) NULL COMMENT ''服务人姓名快照'' AFTER `service_admin_id`',
  'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'service_admin_name');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `customer_match_status` VARCHAR(20) NULL COMMENT ''unmatched/pending/auto/manual/link'' AFTER `service_admin_name`',
  'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'customer_match_status');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `customer_link_source` VARCHAR(20) NULL COMMENT ''link/phone/manual'' AFTER `customer_match_status`',
  'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'customer_link_source');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `customer_phone_mismatch` TINYINT NOT NULL DEFAULT 0 COMMENT ''1=链接客户与下单手机号不一致'' AFTER `customer_link_source`',
  'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'customer_phone_mismatch');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `attribution_conflict` TINYINT NOT NULL DEFAULT 0 COMMENT ''1=推广人与服务人不一致'' AFTER `customer_phone_mismatch`',
  'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'attribution_conflict');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `customer_linked_at` DATETIME NULL COMMENT ''客户关联时间'' AFTER `attribution_conflict`',
  'SELECT 1') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'customer_linked_at');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `orders` ADD KEY `idx_customer` (`customer_id`, `created_at`)',
  'SELECT 1') FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_customer');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `orders` ADD KEY `idx_service` (`service_admin_id`, `created_at`)',
  'SELECT 1') FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_service');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `orders` ADD KEY `idx_customer_match` (`customer_match_status`, `created_at`)',
  'SELECT 1') FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_customer_match');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

CREATE TABLE IF NOT EXISTS `customers` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `corp_id`          VARCHAR(64)     NOT NULL DEFAULT '',
  `external_userid`  VARCHAR(64)     NULL,
  `unionid`          VARCHAR(64)     NULL,
  `name`             VARCHAR(100)    NOT NULL DEFAULT '',
  `avatar`           VARCHAR(500)    NULL,
  `gender`           TINYINT         NOT NULL DEFAULT 0,
  `staff_remark`     VARCHAR(100)    NULL,
  `primary_phone`    VARCHAR(20)     NULL,
  `age`              TINYINT         NULL,
  `service_admin_id` INT UNSIGNED    NULL,
  `promo_admin_id`   INT UNSIGNED    NULL,
  `source_channel_id` INT UNSIGNED   NULL,
  `source_state`     VARCHAR(64)     NULL,
  `source_type`      VARCHAR(20)     NULL,
  `status`           TINYINT         NOT NULL DEFAULT 1,
  `remark`           VARCHAR(500)    NULL,
  `wecom_added_at`   DATETIME        NULL,
  `last_active_at`   DATETIME        NULL,
  `order_count`      INT UNSIGNED    NOT NULL DEFAULT 0,
  `order_amount`     DECIMAL(12,2)   NOT NULL DEFAULT 0,
  `order_commission` DECIMAL(12,2)   NOT NULL DEFAULT 0,
  `last_order_at`    DATETIME        NULL,
  `created_at`       DATETIME        NOT NULL,
  `updated_at`       DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_corp_external` (`corp_id`, `external_userid`),
  KEY `idx_phone` (`primary_phone`),
  KEY `idx_service` (`service_admin_id`, `last_order_at`),
  KEY `idx_promo` (`promo_admin_id`, `last_order_at`),
  KEY `idx_channel` (`source_channel_id`),
  KEY `idx_status_added` (`status`, `wecom_added_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户档案（企业微信外部联系人）';

CREATE TABLE IF NOT EXISTS `customer_staff` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id`   BIGINT UNSIGNED NOT NULL,
  `admin_id`      INT UNSIGNED    NOT NULL,
  `relation_type` VARCHAR(20)     NOT NULL,
  `is_primary`    TINYINT         NOT NULL DEFAULT 0,
  `added_at`      DATETIME        NOT NULL,
  `deleted_at`    DATETIME        NULL,
  `status`        TINYINT         NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_customer_admin` (`customer_id`, `admin_id`),
  KEY `idx_admin_status` (`admin_id`, `status`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户-员工关系';

CREATE TABLE IF NOT EXISTS `customer_phones` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id`      BIGINT UNSIGNED NOT NULL,
  `phone`            VARCHAR(20)     NOT NULL,
  `phone_normalized` VARCHAR(20)     NOT NULL,
  `source`           VARCHAR(20)     NOT NULL,
  `is_primary`       TINYINT         NOT NULL DEFAULT 0,
  `verified_at`      DATETIME        NULL,
  `created_at`       DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_customer_phone` (`customer_id`, `phone_normalized`),
  KEY `idx_phone_norm` (`phone_normalized`),
  KEY `idx_customer` (`customer_id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户手机号';

CREATE TABLE IF NOT EXISTS `customer_notes` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `admin_id`    INT UNSIGNED    NULL,
  `content`     TEXT            NOT NULL,
  `source`      VARCHAR(20)     NOT NULL DEFAULT 'admin',
  `created_at`  DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_customer` (`customer_id`, `id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户备注';

CREATE TABLE IF NOT EXISTS `customer_tags` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `tag`         VARCHAR(50)     NOT NULL,
  `tag_type`    VARCHAR(20)     NOT NULL DEFAULT 'manual',
  `color`       VARCHAR(20)     NULL,
  `created_by`  INT UNSIGNED    NULL,
  `created_at`  DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_customer_tag` (`customer_id`, `tag`),
  KEY `idx_tag` (`tag`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户标签';

CREATE TABLE IF NOT EXISTS `wecom_contact_ways` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id`    INT UNSIGNED    NOT NULL,
  `shop_code`   VARCHAR(16)     NOT NULL,
  `channel_id`  INT UNSIGNED    NULL,
  `state_short` VARCHAR(32)     NOT NULL,
  `config_id`   VARCHAR(100)    NULL,
  `qr_code`     VARCHAR(500)    NULL,
  `name`        VARCHAR(100)    NULL,
  `type`        TINYINT         NOT NULL DEFAULT 1,
  `status`      TINYINT         NOT NULL DEFAULT 1,
  `add_count`   INT UNSIGNED    NOT NULL DEFAULT 0,
  `created_at`  DATETIME        NOT NULL,
  `updated_at`  DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_state` (`state_short`),
  KEY `idx_admin` (`admin_id`, `status`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '企业微信联系我活码';

CREATE TABLE IF NOT EXISTS `wecom_link_tokens` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `token_hash`  CHAR(64)        NOT NULL,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `admin_id`    INT UNSIGNED    NOT NULL,
  `shop_code`   VARCHAR(16)     NOT NULL,
  `product_id`  INT UNSIGNED    NULL,
  `expires_at`  DATETIME        NOT NULL,
  `used_count`  INT UNSIGNED    NOT NULL DEFAULT 0,
  `created_at`  DATETIME        NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_token_hash` (`token_hash`),
  KEY `idx_customer` (`customer_id`, `expires_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客户专属下单链接 token';
