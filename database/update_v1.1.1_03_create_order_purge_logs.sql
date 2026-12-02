-- 订单物理删除墓碑（幂等）
-- 保存被删除的订单号，防止 genOrderNo() 重新生成同一个号。
CREATE TABLE IF NOT EXISTS `order_purge_logs` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id`         BIGINT UNSIGNED NOT NULL               COMMENT '被删除的订单 ID',
  `order_no`         VARCHAR(32)     NOT NULL               COMMENT '被删除的订单号（唯一，永不复用）',
  `status`           TINYINT         NOT NULL DEFAULT 0     COMMENT '删除时的主状态快照',
  `product_id`       INT UNSIGNED    NULL                   COMMENT '产品 ID 快照',
  `order_created_at` DATETIME        NULL                   COMMENT '订单创建时间快照',
  `purged_by`        INT UNSIGNED    NULL                   COMMENT '操作人 ID',
  `purged_by_name`   VARCHAR(50)     NULL                   COMMENT '操作人名称快照',
  `reason`           VARCHAR(255)    NULL                   COMMENT '删除原因（可选）',
  `purged_at`        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_no` (`order_no`),
  KEY `idx_purged_at` (`purged_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '订单物理删除墓碑';
