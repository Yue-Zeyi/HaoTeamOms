-- 企业微信标签映射（P1 预留；本地标签已可用，双向同步后续启用）
CREATE TABLE IF NOT EXISTS `wecom_tag_map` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `wecom_tag_id` VARCHAR(64)    NOT NULL,
  `local_tag`    VARCHAR(50)    NOT NULL,
  `status`       TINYINT        NOT NULL DEFAULT 1,
  `synced_at`    DATETIME       NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_wecom_tag` (`wecom_tag_id`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '企业微信标签映射';
