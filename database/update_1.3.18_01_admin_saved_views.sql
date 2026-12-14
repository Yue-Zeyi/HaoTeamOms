-- ------------------------------------------------------------------
-- v1.3.18 / 01：管理员保存的列表筛选视图
--
-- 只存筛选条件，不存权限；应用视图后仍走原有 RBAC / 数据范围。
-- 幂等：表已存在时跳过。
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `admin_saved_views` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id`   INT UNSIGNED    NOT NULL                COMMENT '所属管理员',
  `module`     VARCHAR(20)     NOT NULL                COMMENT 'order/product/customer/log/risk',
  `name`       VARCHAR(30)     NOT NULL                COMMENT '视图名称',
  `query_json` TEXT            NOT NULL                COMMENT '筛选条件 JSON',
  `is_default` TINYINT         NOT NULL DEFAULT 0      COMMENT '是否该模块默认视图',
  `sort`       INT             NOT NULL DEFAULT 0,
  `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_module_name` (`admin_id`, `module`, `name`),
  KEY `idx_admin_module_default` (`admin_id`, `module`, `is_default`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '管理员保存的列表筛选视图';
