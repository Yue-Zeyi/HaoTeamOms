-- 阶段 3 上线：把旧配置里占位的 sidebar_enabled=false 打开（只执行一次）
SET @done = (SELECT COUNT(*) FROM `settings` WHERE `s_key` = 'migrated_wecom_sidebar_v1');
SET @hasCfg = (SELECT COUNT(*) FROM `settings` WHERE `s_key` = 'wecom_config');
SET @sql = IF(
  @done = 0 AND @hasCfg > 0,
  'UPDATE `settings` SET `s_value` = JSON_SET(`s_value`, ''$.sidebar_enabled'', TRUE) WHERE `s_key` = ''wecom_config''',
  'SELECT 1'
);
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

INSERT INTO `settings` (`s_key`, `s_value`)
VALUES ('migrated_wecom_sidebar_v1', '1')
ON DUPLICATE KEY UPDATE `s_key` = `s_key`;
