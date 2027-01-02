-- v1.3.39：渠道级商品自动同步（自动上架/恢复上架开关、同步下架任务）
-- 1) products：自动下架标记 + 上游辅助编码（号码之家 contractId）
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `auto_down` TINYINT NOT NULL DEFAULT 0 COMMENT ''上游自动下架标记：1是 0否/人工'' AFTER `status`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'auto_down');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `upstream_contract_id` VARCHAR(64) NULL COMMENT ''上游附加/合同ID（号码之家 contractId）'' AFTER `channel_product_code`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'upstream_contract_id');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD INDEX `idx_channel_contract` (`channel_id`, `upstream_contract_id`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND INDEX_NAME = 'idx_channel_contract');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

-- 2) channels：渠道级自动上架 / 恢复上架开关
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `channels` ADD COLUMN `auto_publish` TINYINT NOT NULL DEFAULT 0 COMMENT ''自动上架：1开启 0关闭'' AFTER `status`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channels' AND COLUMN_NAME = 'auto_publish');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `channels` ADD COLUMN `auto_restore` TINYINT NOT NULL DEFAULT 0 COMMENT ''自动恢复上架：1开启 0关闭（需 auto_publish=1）'' AFTER `auto_publish`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channels' AND COLUMN_NAME = 'auto_restore');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

-- 3) product_sync_tasks：可续跑的商品同步任务
CREATE TABLE IF NOT EXISTS `product_sync_tasks` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `channel_id`      INT UNSIGNED    NOT NULL                COMMENT '渠道账户 ID',
  `admin_id`        INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '触发人 admin_id（定时任务为 0）',
  `trigger_type`    VARCHAR(20)     NOT NULL DEFAULT 'auto' COMMENT 'auto定时 manual_offline手动同步下架 manual_full手动完整同步 callback回调触发',
  `mode`            VARCHAR(20)     NOT NULL DEFAULT 'full' COMMENT 'full按渠道开关完整同步 offline仅比对下架',
  `status`          TINYINT         NOT NULL DEFAULT 0      COMMENT '0排队 1处理中 2已完成 3失败 4已取消',
  `auto_publish`    TINYINT         NOT NULL DEFAULT 0      COMMENT '任务创建时自动上架开关快照',
  `auto_restore`    TINYINT         NOT NULL DEFAULT 0      COMMENT '任务创建时恢复上架开关快照',
  `page_cursor`     INT UNSIGNED    NOT NULL DEFAULT 1      COMMENT '下一页待拉取页码',
  `total_pages`     INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '上游总页数',
  `total_upstream`  INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '上游在售产品总数',
  `scanned`         INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '已扫描产品数',
  `imported`        INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '自动导入并上架数',
  `restored`        INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '自动恢复上架数',
  `offlined`        INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '同步下架数',
  `skipped`         INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '跳过数',
  `failed`          INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '失败数',
  `result`          MEDIUMTEXT      NULL                    COMMENT '结果明细 JSON（导入/恢复/下架列表，最多保留部分）',
  `last_error`      VARCHAR(500)    NULL                    COMMENT '最近一次错误说明',
  `message`         VARCHAR(500)    NULL                    COMMENT '当前状态说明',
  `started_at`      DATETIME        NULL,
  `finished_at`     DATETIME        NULL,
  `created_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_channel_status` (`channel_id`, `status`),
  KEY `idx_status_id` (`status`, `id`),
  KEY `idx_channel_created` (`channel_id`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '上游商品自动同步任务';

-- 4) 回填号码之家商品的上游 contractId（幂等）
UPDATE `products` p
JOIN `channels` c ON c.id = p.channel_id
SET p.upstream_contract_id = JSON_UNQUOTE(JSON_EXTRACT(p.upstream_raw, '$.contractId'))
WHERE c.code = 'haomazhijia'
  AND p.source_type = 2
  AND (p.upstream_contract_id IS NULL OR p.upstream_contract_id = '')
  AND p.upstream_raw IS NOT NULL
  AND JSON_EXTRACT(p.upstream_raw, '$.contractId') IS NOT NULL;
