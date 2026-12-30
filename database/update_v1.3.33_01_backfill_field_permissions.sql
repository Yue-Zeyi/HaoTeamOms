-- v1.3.33：新增敏感字段可见权限，并为老账户按升级前可见范围补授权
-- 只执行一次：完成后写入 settings 标记，后续升级再次执行本文件不会重复补授
INSERT IGNORE INTO `admin_permissions` (`admin_id`, `permission`)
SELECT DISTINCT ap.`admin_id`, 'product.commission_view'
FROM `admin_permissions` ap
JOIN `admins` a ON a.`id` = ap.`admin_id` AND a.`is_super` = 0
WHERE ap.`permission` IN ('product.view', 'product.write', 'product.import', 'product.del', 'product.commission_view')
  AND NOT EXISTS (SELECT 1 FROM `settings` WHERE `s_key` = 'field_permission_backfill_v1');

INSERT IGNORE INTO `admin_permissions` (`admin_id`, `permission`)
SELECT DISTINCT ap.`admin_id`, 'product.api_pricing_view'
FROM `admin_permissions` ap
JOIN `admins` a ON a.`id` = ap.`admin_id` AND a.`is_super` = 0
WHERE ap.`permission` IN ('product.view', 'product.write', 'product.import', 'openapi.view', 'openapi.manage')
  AND NOT EXISTS (SELECT 1 FROM `settings` WHERE `s_key` = 'field_permission_backfill_v1');

INSERT IGNORE INTO `admin_permissions` (`admin_id`, `permission`)
SELECT DISTINCT ap.`admin_id`, 'product.upstream_info_view'
FROM `admin_permissions` ap
JOIN `admins` a ON a.`id` = ap.`admin_id` AND a.`is_super` = 0
WHERE ap.`permission` IN ('product.view', 'product.write', 'product.import', 'order.view', 'order.view.all', 'channel.view')
  AND NOT EXISTS (SELECT 1 FROM `settings` WHERE `s_key` = 'field_permission_backfill_v1');

INSERT IGNORE INTO `admin_permissions` (`admin_id`, `permission`)
SELECT DISTINCT ap.`admin_id`, 'order.commission_view'
FROM `admin_permissions` ap
JOIN `admins` a ON a.`id` = ap.`admin_id` AND a.`is_super` = 0
WHERE ap.`permission` IN (
  'order.view', 'order.view.all', 'order.edit', 'order.commission', 'order.export',
  'dashboard.view', 'dashboard.view.all', 'sales.view', 'sales.view.all',
  'customer.view', 'customer.view.all', 'openapi.view', 'openapi.manage'
)
  AND NOT EXISTS (SELECT 1 FROM `settings` WHERE `s_key` = 'field_permission_backfill_v1');

INSERT IGNORE INTO `admin_permissions` (`admin_id`, `permission`)
SELECT DISTINCT ap.`admin_id`, 'order.finance_view'
FROM `admin_permissions` ap
JOIN `admins` a ON a.`id` = ap.`admin_id` AND a.`is_super` = 0
WHERE ap.`permission` IN (
  'order.view', 'order.view.all', 'order.edit', 'order.refund', 'order.settle', 'order.export',
  'dashboard.view', 'dashboard.view.all', 'sales.view', 'sales.view.all',
  'customer.view', 'customer.view.all', 'openapi.view', 'openapi.manage'
)
  AND NOT EXISTS (SELECT 1 FROM `settings` WHERE `s_key` = 'field_permission_backfill_v1');

INSERT IGNORE INTO `settings` (`s_key`, `s_value`) VALUES ('field_permission_backfill_v1', '1');
