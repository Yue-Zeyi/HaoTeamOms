-- 客服跟进流程：流程定义、版本、订单实例、节点执行、操作日志（幂等）
CREATE TABLE IF NOT EXISTS `follow_flows` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`             VARCHAR(50)     NULL,
  `name`             VARCHAR(100)    NOT NULL,
  `flow_type`        VARCHAR(20)     NOT NULL DEFAULT 'main',
  `description`      VARCHAR(500)    NULL,
  `status`           TINYINT         NOT NULL DEFAULT 0,
  `draft_definition` JSON            NULL,
  `current_version`  INT             NOT NULL DEFAULT 0,
  `created_by`       BIGINT UNSIGNED NULL,
  `created_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_status_type` (`status`, `flow_type`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '客服跟进流程';

CREATE TABLE IF NOT EXISTS `follow_flow_versions` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `flow_id`      BIGINT UNSIGNED NOT NULL,
  `version`      INT             NOT NULL,
  `definition`   JSON            NOT NULL,
  `note`         VARCHAR(255)    NULL,
  `published_by` BIGINT UNSIGNED NULL,
  `published_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_flow_version` (`flow_id`, `version`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '跟进流程发布版本';

CREATE TABLE IF NOT EXISTS `order_follow_instances` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`         BIGINT UNSIGNED NOT NULL,
  `flow_id`          BIGINT UNSIGNED NOT NULL,
  `flow_type`        VARCHAR(20)     NOT NULL DEFAULT 'main',
  `flow_version`     INT             NOT NULL,
  `current_node_key` VARCHAR(64)     NULL,
  `current_run_id`   BIGINT UNSIGNED NULL,
  `status`           TINYINT         NOT NULL DEFAULT 1,
  `assignee_id`      BIGINT UNSIGNED NULL,
  `next_due_at`      DATETIME        NULL,
  `started_at`       DATETIME        NULL,
  `ended_at`         DATETIME        NULL,
  `created_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_flow` (`order_id`, `flow_id`),
  KEY `idx_status_due` (`status`, `next_due_at`),
  KEY `idx_flow_version` (`flow_id`, `flow_version`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '订单跟进实例';

CREATE TABLE IF NOT EXISTS `order_follow_runs` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `instance_id`     BIGINT UNSIGNED NOT NULL,
  `order_id`        BIGINT UNSIGNED NOT NULL,
  `node_key`        VARCHAR(64)     NOT NULL,
  `node_title`      VARCHAR(100)    NOT NULL DEFAULT '',
  `node_type`       VARCHAR(20)     NOT NULL DEFAULT 'manual',
  `visit_no`        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  `status`          TINYINT         NOT NULL DEFAULT 0,
  `assignee_id`     BIGINT UNSIGNED NULL,
  `due_at`          DATETIME        NULL,
  `next_at`         DATETIME        NULL,
  `acknowledged_at` DATETIME        NULL,
  `acknowledged_by` BIGINT UNSIGNED NULL,
  `started_at`      DATETIME        NULL,
  `completed_at`    DATETIME        NULL,
  `completed_by`    BIGINT UNSIGNED NULL,
  `skip_reason`     VARCHAR(255)    NULL,
  `force_reason`    VARCHAR(255)    NULL,
  `result`          JSON            NULL,
  `error_msg`       VARCHAR(500)    NULL,
  `created_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_instance_node_visit` (`instance_id`, `node_key`, `visit_no`),
  KEY `idx_queue` (`status`, `assignee_id`, `next_at`),
  KEY `idx_due` (`status`, `due_at`),
  KEY `idx_order` (`order_id`),
  KEY `idx_assignee` (`assignee_id`, `node_type`, `status`),
  KEY `idx_instance` (`instance_id`, `status`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '订单跟进节点执行/待办';

CREATE TABLE IF NOT EXISTS `order_follow_logs` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `instance_id`   BIGINT UNSIGNED NOT NULL,
  `run_id`        BIGINT UNSIGNED NULL,
  `order_id`      BIGINT UNSIGNED NOT NULL,
  `node_key`      VARCHAR(64)     NOT NULL DEFAULT '',
  `action_type`   VARCHAR(30)     NOT NULL,
  `operator_id`   BIGINT UNSIGNED NULL,
  `operator_name` VARCHAR(50)     NOT NULL DEFAULT '',
  `content`       JSON            NULL,
  `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_run` (`run_id`, `created_at`),
  KEY `idx_order` (`order_id`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '订单跟进操作日志';

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `products` ADD COLUMN `follow_flow_id` BIGINT UNSIGNED NULL COMMENT ''绑定的客服跟进流程'' AFTER `channel_note`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'products'
  AND COLUMN_NAME = 'follow_flow_id');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

-- 跟进任务按负责人聚合（账户管理工作进度）索引（幂等，兼容已存在旧表）
SET @idx_exists := (
  SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE()
    AND table_name = 'order_follow_runs'
    AND index_name = 'idx_assignee'
);

SET @idx_sql := IF(
  @idx_exists = 0,
  'ALTER TABLE `order_follow_runs` ADD INDEX `idx_assignee` (`assignee_id`, `node_type`, `status`)',
  'SELECT 1'
);

PREPARE idx_stmt FROM @idx_sql;

EXECUTE idx_stmt;

DEALLOCATE PREPARE idx_stmt;
