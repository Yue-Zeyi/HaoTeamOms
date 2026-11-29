-- 客服跟进节点库（幂等）
CREATE TABLE IF NOT EXISTS `follow_nodes` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`         VARCHAR(100)    NOT NULL,
  `node_type`     VARCHAR(20)     NOT NULL DEFAULT 'manual',
  `description`   VARCHAR(500)    NULL,
  `assignee_type` VARCHAR(20)     NOT NULL DEFAULT 'order_owner',
  `assignee_id`   BIGINT UNSIGNED NULL,
  `sla_minutes`   INT UNSIGNED    NOT NULL DEFAULT 0,
  `allow_skip`    TINYINT         NOT NULL DEFAULT 0,
  `actions`       JSON            NULL,
  `fields`        JSON            NULL,
  `wait`          JSON            NULL,
  `auto`          JSON            NULL,
  `status`        TINYINT         NOT NULL DEFAULT 1,
  `created_by`    BIGINT UNSIGNED NULL,
  `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status_type` (`status`, `node_type`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '跟进节点库';
