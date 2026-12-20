-- ------------------------------------------------------------------
-- v1.3.20 / 01：数据导出任务与历史
-- 幂等：表已存在时跳过。
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `export_tasks` (
  `id`                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id`                INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT '创建人 admin_id',
  `object`                  VARCHAR(20)     NOT NULL DEFAULT 'order' COMMENT '导出对象（当前仅 order）',
  `format`                  VARCHAR(10)     NOT NULL DEFAULT 'csv' COMMENT '导出格式 csv/xlsx',
  `time_field`              VARCHAR(20)     NOT NULL DEFAULT 'created_at' COMMENT 'created_at/pay_time/completed_at/updated_at',
  `preset`                  VARCHAR(20)     NOT NULL DEFAULT 'custom' COMMENT 'week/month/last_month/prev_last_month/last30/custom',
  `range_start`             DATETIME        NULL,
  `range_end`               DATETIME        NULL,
  `filters_json`            TEXT            NULL                    COMMENT '筛选条件 JSON',
  `columns_json`            TEXT            NULL                    COMMENT '导出列 key 数组 JSON',
  `summary_dim`             VARCHAR(20)     NOT NULL DEFAULT 'none' COMMENT '汇总维度',
  `masked`                  TINYINT         NOT NULL DEFAULT 1      COMMENT '1脱敏 0明文（需 export.pii_full）',
  `scope_all`               TINYINT         NOT NULL DEFAULT 0      COMMENT '创建时数据范围快照（预留；执行时按创建时权限重新校验）',
  `status`                  TINYINT         NOT NULL DEFAULT 0      COMMENT '0排队 1处理中 2已完成 3失败',
  `total_rows`              INT UNSIGNED    NOT NULL DEFAULT 0,
  `file_name`               VARCHAR(255)    NULL,
  `file_path`               VARCHAR(255)    NULL,
  `file_size`               BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `summary_file_name`       VARCHAR(255)    NULL,
  `summary_file_path`       VARCHAR(255)    NULL,
  `summary_file_size`       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `error_msg`               VARCHAR(500)    NULL,
  `started_at`              DATETIME        NULL,
  `finished_at`             DATETIME        NULL,
  `created_at`              DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`              DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_admin_id` (`admin_id`, `id`),
  KEY `idx_status_id` (`status`, `id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '数据导出任务与历史';

-- 兼容已存在但缺少 format 列的表（幂等）
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `export_tasks` ADD COLUMN `format` VARCHAR(10) NOT NULL DEFAULT ''csv'' COMMENT ''导出格式 csv/xlsx'' AFTER `object`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'export_tasks'
  AND COLUMN_NAME = 'format');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
