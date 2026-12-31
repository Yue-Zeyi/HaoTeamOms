-- v1.3.36：跳转办理产品禁用开放 API；历史空 api_scopes 客户端一次性回填为当前全量 scope
UPDATE `products`
SET `openapi_enabled` = 0
WHERE `service_mode` <> 0 AND `openapi_enabled` = 1;

UPDATE `open_api_clients`
SET `api_scopes` = '["product","number","order","photo","query","balance"]'
WHERE (`api_scopes` IS NULL OR `api_scopes` = '' OR `api_scopes` = '[]')
  AND NOT EXISTS (SELECT 1 FROM `settings` WHERE `s_key` = 'openapi_scope_backfill_v1');

INSERT IGNORE INTO `settings` (`s_key`, `s_value`) VALUES ('openapi_scope_backfill_v1', '1');
