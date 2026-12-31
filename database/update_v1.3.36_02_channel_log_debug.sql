-- v1.3.36：渠道日志受控调试模式（原始报文加密存储，24 小时自动过期）
CREATE TABLE IF NOT EXISTS `channel_log_debug` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `log_id`       BIGINT UNSIGNED NOT NULL               COMMENT '对应 channel_logs.id',
  `channel_id`   INT UNSIGNED    NULL                   COMMENT '渠道账户 ID（空=支付/物流等公共回调）',
  `api_path`     VARCHAR(100)    NOT NULL DEFAULT '',
  `request_enc`  MEDIUMTEXT      NULL                   COMMENT 'AES-256-GCM 加密的原始请求',
  `response_enc` MEDIUMTEXT      NULL                   COMMENT 'AES-256-GCM 加密的原始响应',
  `expires_at`   DATETIME        NOT NULL               COMMENT '过期时间（24小时）',
  `created_at`   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_log_id` (`log_id`),
  KEY `idx_expires_at` (`expires_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '渠道日志受控调试原文';
