-- 企业微信阶段 1：员工绑定 + 回调事件 + 应用消息记录（幂等）

-- admins 企微绑定字段
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `admins` ADD COLUMN `wecom_userid` VARCHAR(64) NULL COMMENT ''企业微信成员 UserID'' AFTER `notify_email`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'wecom_userid');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `admins` ADD COLUMN `wecom_name` VARCHAR(50) NULL COMMENT ''企业微信成员姓名'' AFTER `wecom_userid`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'wecom_name');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `admins` ADD COLUMN `wecom_status` TINYINT NOT NULL DEFAULT 0 COMMENT ''0未绑定 1已绑定 2已失效'' AFTER `wecom_name`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'wecom_status');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `admins` ADD COLUMN `wecom_bound_at` DATETIME NULL AFTER `wecom_status`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'wecom_bound_at');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `admins` ADD COLUMN `wecom_synced_at` DATETIME NULL AFTER `wecom_bound_at`',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'wecom_synced_at');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `admins` ADD UNIQUE KEY `uk_wecom_userid` (`wecom_userid`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND INDEX_NAME = 'uk_wecom_userid');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

CREATE TABLE IF NOT EXISTS `wecom_events` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_key`       VARCHAR(64)     NOT NULL                COMMENT '幂等键（MsgId/事件唯一标识）',
  `event_type`      VARCHAR(50)     NOT NULL                COMMENT 'change_external_contact 等',
  `change_type`     VARCHAR(50)     NULL                    COMMENT 'add_external_contact/del_external_contact 等',
  `external_userid` VARCHAR(64)     NULL,
  `userid`          VARCHAR(64)     NULL,
  `state`           VARCHAR(64)     NULL,
  `raw`             JSON            NULL                    COMMENT '解密后的明文事件',
  `processed`       TINYINT         NOT NULL DEFAULT 0      COMMENT '0待处理 1成功 2失败',
  `error`           VARCHAR(500)    NULL,
  `created_at`      DATETIME        NOT NULL,
  `processed_at`    DATETIME        NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_event_key` (`event_key`),
  KEY `idx_external` (`external_userid`),
  KEY `idx_processed` (`processed`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '企业微信回调事件';

CREATE TABLE IF NOT EXISTS `wecom_messages` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `msgid`      VARCHAR(100)    NULL,
  `admin_id`   INT UNSIGNED    NOT NULL,
  `event`      VARCHAR(50)     NOT NULL,
  `title`      VARCHAR(200)    NOT NULL,
  `content`    TEXT            NULL,
  `link`       VARCHAR(500)    NULL,
  `status`     TINYINT         NOT NULL DEFAULT 0      COMMENT '0待发 1成功 2失败',
  `attempts`   TINYINT         NOT NULL DEFAULT 0,
  `error`      VARCHAR(500)    NULL,
  `created_at` DATETIME        NOT NULL,
  `sent_at`    DATETIME        NULL,
  PRIMARY KEY (`id`),
  KEY `idx_admin` (`admin_id`, `created_at`),
  KEY `idx_status` (`status`, `created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '企业微信应用消息记录';
