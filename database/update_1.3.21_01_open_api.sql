-- v1.3.21：开放 API 应用（独立于销售渠道）、产品开放字段与订单来源（幂等）

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `openapi_enabled` TINYINT NOT NULL DEFAULT 0 COMMENT ''是否对开放 API 暴露''',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'openapi_enabled');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `openapi_price` DECIMAL(10,2) NULL COMMENT ''产品级 API 价格''',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'openapi_price');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `openapi_commission` DECIMAL(10,2) NULL COMMENT ''产品级 API 佣金''',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'openapi_commission');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `order_source` VARCHAR(20) NOT NULL DEFAULT ''h5'' COMMENT ''订单来源 h5/api''',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'order_source');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `open_api_client_id` BIGINT UNSIGNED NULL COMMENT ''开放 API 应用 ID''',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'open_api_client_id');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `api_order_id` VARCHAR(64) NULL COMMENT ''下游 API 订单号''',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'api_order_id');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `balance_refunded` TINYINT NOT NULL DEFAULT 0 COMMENT ''API 余额是否已退回''',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'balance_refunded');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD KEY `idx_order_source` (`order_source`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'idx_order_source');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD UNIQUE KEY `uk_openapi_order` (`open_api_client_id`, `api_order_id`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND INDEX_NAME = 'uk_openapi_order');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

CREATE TABLE IF NOT EXISTS `open_api_clients` (
  `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`               VARCHAR(50)     NOT NULL               COMMENT '开放 API 应用名称（下游同行名称）',
  `sales_channel_id`   INT UNSIGNED    NULL                   COMMENT '关联销售渠道 ID（自动创建，用于订单归因统计）',
  `api_key`            VARCHAR(32)     NOT NULL               COMMENT 'AppKey',
  `api_secret_cipher`  VARCHAR(512)    NOT NULL               COMMENT 'AppSecret 密文',
  `api_enabled`        TINYINT         NOT NULL DEFAULT 1     COMMENT '是否启用 API',
  `api_scopes`         VARCHAR(500)    NULL                   COMMENT '接口权限范围 JSON',
  `api_allowed_ips`    VARCHAR(500)    NULL                   COMMENT 'IP 白名单',
  `api_order_callback_url`   VARCHAR(255) NULL                COMMENT '订单回调地址',
  `api_product_callback_url` VARCHAR(255) NULL                COMMENT '商品上下架回调地址',
  `api_rate_limit`     INT UNSIGNED    NOT NULL DEFAULT 120   COMMENT '每分钟请求上限',
  `api_photo_mode`     VARCHAR(10)     NOT NULL DEFAULT 'transfer' COMMENT '照片处理 transfer转存/direct直接存URL',
  `api_balance`        DECIMAL(12,2)   NOT NULL DEFAULT 0     COMMENT '预充值余额',
  `api_last_used_at`   DATETIME        NULL                   COMMENT '最近调用时间',
  `remark`             VARCHAR(255)    NULL,
  `created_at`         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_api_key` (`api_key`),
  UNIQUE KEY `uk_sales_channel` (`sales_channel_id`),
  KEY `idx_enabled` (`api_enabled`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '开放 API 应用（下游同行接入）';

-- ------------------------------------------------------------------
-- 8.22 open_api_logs 开放 API 入站请求 / 出站回调日志
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `open_api_logs` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `client_id`     BIGINT UNSIGNED NULL,
  `direction`     TINYINT         NOT NULL DEFAULT 1      COMMENT '1入站请求 2出站回调',
  `endpoint`      VARCHAR(120)    NOT NULL DEFAULT '',
  `method`        VARCHAR(10)     NOT NULL DEFAULT 'POST',
  `request_id`    VARCHAR(64)     NULL,
  `request_body`  MEDIUMTEXT      NULL,
  `response_body` TEXT            NULL,
  `http_code`     INT             NULL,
  `cost_ms`       INT             NULL,
  `ip`            VARCHAR(45)     NULL,
  `status`        TINYINT         NOT NULL DEFAULT 1      COMMENT '1成功 0失败',
  `error_msg`     VARCHAR(255)    NULL,
  `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_client_created` (`client_id`, `created_at`),
  KEY `idx_direction_created` (`direction`, `created_at`),
  KEY `idx_created` (`created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '开放 API 调用日志';

-- ------------------------------------------------------------------
-- 8.23 open_api_callbacks 开放 API 回调队列（订单 / 商品）
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `open_api_callbacks` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `client_id`      BIGINT UNSIGNED NOT NULL,
  `event_type`     VARCHAR(20)     NOT NULL               COMMENT 'order/product',
  `event_code`     VARCHAR(40)     NOT NULL               COMMENT 'order.updated/product.status_changed',
  `biz_id`         BIGINT UNSIGNED NULL                   COMMENT '订单ID/产品ID',
  `api_order_id`   VARCHAR(64)     NULL                   COMMENT '下游订单号',
  `url`            VARCHAR(255)    NULL,
  `payload`        MEDIUMTEXT      NOT NULL,
  `status`         TINYINT         NOT NULL DEFAULT 0     COMMENT '0待发送 1成功 2失败',
  `attempts`       INT UNSIGNED    NOT NULL DEFAULT 0,
  `next_retry_at`  DATETIME        NULL,
  `last_http_code` INT             NULL,
  `last_error`     VARCHAR(255)    NULL,
  `response_body`  TEXT            NULL,
  `delivered_at`   DATETIME        NULL,
  `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status_next` (`status`, `next_retry_at`),
  KEY `idx_client_created` (`client_id`, `created_at`),
  KEY `idx_biz` (`event_type`, `biz_id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '开放 API 回调队列';

-- ------------------------------------------------------------------
-- 8.24 open_api_product_prices 开放 API 应用专属价格/佣金
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `open_api_product_prices` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `client_id`      BIGINT UNSIGNED NOT NULL,
  `product_id`     INT UNSIGNED    NOT NULL,
  `api_price`      DECIMAL(10,2)   NULL                   COMMENT '应用专属API价格，NULL回退产品级',
  `api_commission` DECIMAL(10,2)   NULL                   COMMENT '应用专属API佣金，NULL回退产品级',
  `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_client_product` (`client_id`, `product_id`),
  KEY `idx_product` (`product_id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '开放 API 应用专属产品价格/佣金';

-- ------------------------------------------------------------------
-- 8.25 open_api_balance_logs 开放 API 应用余额流水
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `open_api_balance_logs` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `client_id`      BIGINT UNSIGNED NOT NULL,
  `type`           VARCHAR(20)     NOT NULL               COMMENT 'recharge/order_deduct/order_refund/manual_adjust',
  `order_id`       BIGINT UNSIGNED NULL,
  `order_no`       VARCHAR(32)     NULL,
  `amount`         DECIMAL(12,2)   NOT NULL,
  `balance_before` DECIMAL(12,2)   NOT NULL,
  `balance_after`  DECIMAL(12,2)   NOT NULL,
  `operator_id`    INT UNSIGNED    NULL,
  `operator_name`  VARCHAR(50)     NULL,
  `remark`         VARCHAR(255)    NULL,
  `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_client_created` (`client_id`, `created_at`),
  KEY `idx_order_type` (`order_id`, `type`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '开放 API 应用余额流水';
INSERT IGNORE INTO `settings` (`s_key`, `s_value`) VALUES ('openapi_doc_password', '"HaoTeam2026"');

