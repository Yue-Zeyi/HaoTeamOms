-- v1.3.21_02：字段语义整理（客户状态拆分 / 订单状态默认值归一 / 注释与类型对齐，全部幂等）
-- 1) 客户状态：3=已合并（有合并备注）、4=已停用（原停用记录从 3 迁移到 4）
UPDATE `customers`
SET `status` = 4
WHERE `status` = 3
  AND (`remark` IS NULL OR `remark` NOT LIKE '%[已合并到 #%');

-- 2) 订单履约/财务状态回填：先由历史 number_status 反推 active/charge，再统一补 1 默认值
UPDATE `orders`
SET `active_status` = CASE WHEN `number_status` IN (2, 3) THEN 2 ELSE 1 END
WHERE `active_status` IS NULL;

UPDATE `orders`
SET `charge_status` = CASE WHEN `number_status` = 3 THEN 2 ELSE 1 END
WHERE `charge_status` IS NULL;

UPDATE `orders`
SET `number_status` = CASE
    WHEN `charge_status` = 2 THEN 3
    WHEN `active_status` = 2 THEN 2
    ELSE 1
  END
WHERE `number_status` IS NULL
   OR `number_status` <> CASE
        WHEN `charge_status` = 2 THEN 3
        WHEN `active_status` = 2 THEN 2
        ELSE 1
      END;

UPDATE `orders` SET `ship_status` = 1 WHERE `ship_status` IS NULL;
UPDATE `orders` SET `financial_status` = 1 WHERE `financial_status` IS NULL;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `orders` MODIFY COLUMN `ship_status` TINYINT NOT NULL DEFAULT 1 COMMENT ''发货状态 1未发货 2已发货 3已签收'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'ship_status'
  AND (NOT (COLUMN_TYPE <=> 'tinyint') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '1') OR NOT (COLUMN_COMMENT <=> '发货状态 1未发货 2已发货 3已签收')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `orders` MODIFY COLUMN `active_status` TINYINT NOT NULL DEFAULT 1 COMMENT ''激活状态 1未激活 2已激活'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'active_status'
  AND (NOT (COLUMN_TYPE <=> 'tinyint') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '1') OR NOT (COLUMN_COMMENT <=> '激活状态 1未激活 2已激活')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `orders` MODIFY COLUMN `charge_status` TINYINT NOT NULL DEFAULT 1 COMMENT ''充值状态 1未充值 2已充值'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'charge_status'
  AND (NOT (COLUMN_TYPE <=> 'tinyint') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '1') OR NOT (COLUMN_COMMENT <=> '充值状态 1未充值 2已充值')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `orders` MODIFY COLUMN `number_status` TINYINT NOT NULL DEFAULT 1 COMMENT ''历史合并字段（由 active_status/charge_status 派生：1未激活 2已激活 3激活且充值；新代码不再直接写入）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'number_status'
  AND (NOT (COLUMN_TYPE <=> 'tinyint') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '1') OR NOT (COLUMN_COMMENT <=> '历史合并字段（由 active_status/charge_status 派生：1未激活 2已激活 3激活且充值；新代码不再直接写入）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `orders` MODIFY COLUMN `financial_status` TINYINT NOT NULL DEFAULT 1 COMMENT ''财务状态 1待结算 2已结算 3数据修正 4拒绝结算'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'financial_status'
  AND (NOT (COLUMN_TYPE <=> 'tinyint') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '1') OR NOT (COLUMN_COMMENT <=> '财务状态 1待结算 2已结算 3数据修正 4拒绝结算')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `orders` MODIFY COLUMN `pay_status` TINYINT NOT NULL DEFAULT 0 COMMENT ''支付状态 0待支付 1已支付 2已退款 3支付失败（免费单创建时显式写1）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'pay_status'
  AND (NOT (COLUMN_TYPE <=> 'tinyint') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '0') OR NOT (COLUMN_COMMENT <=> '支付状态 0待支付 1已支付 2已退款 3支付失败（免费单创建时显式写1）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `orders` MODIFY COLUMN `pay_method` VARCHAR(20) NULL COMMENT ''alipay/wxpay/epay/balance/free'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'pay_method'
  AND (NOT (COLUMN_TYPE <=> 'varchar') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> 'alipay/wxpay/epay/balance/free')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `orders` MODIFY COLUMN `push_count` TINYINT NOT NULL DEFAULT 0 COMMENT ''已推送次数（与 order_pushes 最大 push_no 一致）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'push_count'
  AND (NOT (COLUMN_TYPE <=> 'tinyint') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '0') OR NOT (COLUMN_COMMENT <=> '已推送次数（与 order_pushes 最大 push_no 一致）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `order_pushes` MODIFY COLUMN `api_order_id` VARCHAR(64) NOT NULL COMMENT ''提交给上游的我方系统订单号（固定 orders.order_no，重推不变；版本号见 push_no）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_pushes' AND COLUMN_NAME = 'api_order_id'
  AND (NOT (COLUMN_TYPE <=> 'varchar') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> '提交给上游的我方系统订单号（固定 orders.order_no，重推不变；版本号见 push_no）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `admins` MODIFY COLUMN `shop_config` JSON NULL COMMENT ''C 端展示覆盖（site_name/site_logo/site_contact/site_service_qr/h5_notice/h5_footer/h5_slogan），空项回落主系统'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'shop_config'
  AND (NOT (COLUMN_TYPE <=> 'json') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> 'C 端展示覆盖（site_name/site_logo/site_contact/site_service_qr/h5_notice/h5_footer/h5_slogan），空项回落主系统')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `products` MODIFY COLUMN `sold_count` INT NOT NULL DEFAULT 0 COMMENT ''销量冗余（下单即累加，含后续失败/退款单，仅作展示排序参考）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'sold_count'
  AND (NOT (COLUMN_TYPE <=> 'int') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '0') OR NOT (COLUMN_COMMENT <=> '销量冗余（下单即累加，含后续失败/退款单，仅作展示排序参考）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `products` MODIFY COLUMN `forbidden_regions` VARCHAR(255) NULL COMMENT ''禁发区域原始文本（仅后台内部参考；C 端展示与下单校验一律使用 service_regions）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'forbidden_regions'
  AND (NOT (COLUMN_TYPE <=> 'varchar') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> '禁发区域原始文本（仅后台内部参考；C 端展示与下单校验一律使用 service_regions）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `products` MODIFY COLUMN `need_idcard_photos` TINYINT NOT NULL DEFAULT 0 COMMENT ''是否三照（身份证人像面/国徽面/手持身份证照）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'need_idcard_photos'
  AND (NOT (COLUMN_TYPE <=> 'tinyint') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '0') OR NOT (COLUMN_COMMENT <=> '是否三照（身份证人像面/国徽面/手持身份证照）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `products` MODIFY COLUMN `tariff_desc` TEXT NULL COMMENT ''资费说明 JSON（original_plan/lines/summary/extra_tips），兼容纯文本'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'tariff_desc'
  AND (NOT (COLUMN_TYPE <=> 'text') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> '资费说明 JSON（original_plan/lines/summary/extra_tips），兼容纯文本')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `sales_channels` MODIFY COLUMN `platform` VARCHAR(20) NULL COMMENT ''平台名称（自由文本，如 小红书/抖音/微信，可空）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_channels' AND COLUMN_NAME = 'platform'
  AND (NOT (COLUMN_TYPE <=> 'varchar') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> '平台名称（自由文本，如 小红书/抖音/微信，可空）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `order_events` MODIFY COLUMN `type` VARCHAR(30) NOT NULL COMMENT ''事件类型：h5_create/push/push_fail/photo_resend/callback/callback_reject/reconcile/refund_request/refund_review/manual 等'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_events' AND COLUMN_NAME = 'type'
  AND (NOT (COLUMN_TYPE <=> 'varchar') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> '事件类型：h5_create/push/push_fail/photo_resend/callback/callback_reject/reconcile/refund_request/refund_review/manual 等')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `refund_requests` MODIFY COLUMN `gateway` VARCHAR(20) NULL COMMENT ''alipay/wxpay/epay/balance'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'refund_requests' AND COLUMN_NAME = 'gateway'
  AND (NOT (COLUMN_TYPE <=> 'varchar') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> 'alipay/wxpay/epay/balance')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `order_follow_runs` MODIFY COLUMN `status` TINYINT NOT NULL DEFAULT 0 COMMENT ''0待处理 1处理中 2延后处理 3已完成 4已跳过 5已取消 6执行失败'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_follow_runs' AND COLUMN_NAME = 'status'
  AND (NOT (COLUMN_TYPE <=> 'tinyint') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '0') OR NOT (COLUMN_COMMENT <=> '0待处理 1处理中 2延后处理 3已完成 4已跳过 5已取消 6执行失败')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `audit_logs` MODIFY COLUMN `category` VARCHAR(20) NOT NULL DEFAULT ''system'' COMMENT ''分类：auth/admin/order/product/customer/follow/channel/pay/risk/setting/openapi/system 等'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'category'
  AND (NOT (COLUMN_TYPE <=> 'varchar') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> 'system') OR NOT (COLUMN_COMMENT <=> '分类：auth/admin/order/product/customer/follow/channel/pay/risk/setting/openapi/system 等')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `notification_deliveries` MODIFY COLUMN `channel` VARCHAR(20) NOT NULL DEFAULT '''' COMMENT ''site站内信/webhook/mail邮件/wecom_app企业微信应用'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_deliveries' AND COLUMN_NAME = 'channel'
  AND (NOT (COLUMN_TYPE <=> 'varchar') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '') OR NOT (COLUMN_COMMENT <=> 'site站内信/webhook/mail邮件/wecom_app企业微信应用')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `customers` MODIFY COLUMN `source_type` VARCHAR(20) NULL COMMENT ''客户来源 contact_way/manual/import（历史 order 保留兼容）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'source_type'
  AND (NOT (COLUMN_TYPE <=> 'varchar') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> '客户来源 contact_way/manual/import（历史 order 保留兼容）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `customers` MODIFY COLUMN `status` TINYINT NOT NULL DEFAULT 1 COMMENT ''1正常 2已删除 3已合并 4已停用'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'status'
  AND (NOT (COLUMN_TYPE <=> 'tinyint') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '1') OR NOT (COLUMN_COMMENT <=> '1正常 2已删除 3已合并 4已停用')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `customer_phones` MODIFY COLUMN `verified_at` DATETIME NULL COMMENT ''预留字段（当前未使用）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_phones' AND COLUMN_NAME = 'verified_at'
  AND (NOT (COLUMN_TYPE <=> 'datetime') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> '预留字段（当前未使用）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `customer_tags` MODIFY COLUMN `color` VARCHAR(20) NULL COMMENT ''预留字段（当前未使用）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_tags' AND COLUMN_NAME = 'color'
  AND (NOT (COLUMN_TYPE <=> 'varchar') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> '预留字段（当前未使用）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `wecom_link_tokens` MODIFY COLUMN `product_id` INT UNSIGNED NULL COMMENT ''生成链接时指定的产品 ID（用于链接路径）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wecom_link_tokens' AND COLUMN_NAME = 'product_id'
  AND (NOT (COLUMN_TYPE <=> 'int unsigned') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> '生成链接时指定的产品 ID（用于链接路径）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `wecom_link_tokens` MODIFY COLUMN `used_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''链接打开次数（打开即累加）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wecom_link_tokens' AND COLUMN_NAME = 'used_count'
  AND (NOT (COLUMN_TYPE <=> 'int unsigned') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '0') OR NOT (COLUMN_COMMENT <=> '链接打开次数（打开即累加）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `open_api_callbacks` MODIFY COLUMN `delivered_at` DATETIME NULL COMMENT ''首次送达时间（保留字段；当前以 status=1 + updated_at 表示）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'open_api_callbacks' AND COLUMN_NAME = 'delivered_at'
  AND (NOT (COLUMN_TYPE <=> 'datetime') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> '首次送达时间（保留字段；当前以 status=1 + updated_at 表示）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `verify_records` MODIFY COLUMN `result` TINYINT NULL COMMENT ''短信：NULL待验证 1通过 0失败/过期；三要素：1通过 0未通过'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'verify_records' AND COLUMN_NAME = 'result'
  AND (NOT (COLUMN_TYPE <=> 'tinyint') OR NOT (IS_NULLABLE <=> 'YES') OR NOT (COLUMN_DEFAULT <=> NULL) OR NOT (COLUMN_COMMENT <=> '短信：NULL待验证 1通过 0失败/过期；三要素：1通过 0未通过')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `apizes_logs` MODIFY COLUMN `order_id` BIGINT UNSIGNED NULL COMMENT ''关联 orders.id（订单页查询时）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'apizes_logs' AND COLUMN_NAME = 'order_id'
  AND (NOT (COLUMN_TYPE <=> 'bigint unsigned') OR NOT (COLUMN_COMMENT <=> '关联 orders.id（订单页查询时）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `export_tasks` MODIFY COLUMN `admin_id` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''创建人 admin_id（系统/开放 API 任务为 0）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'export_tasks' AND COLUMN_NAME = 'admin_id'
  AND (NOT (COLUMN_TYPE <=> 'int unsigned') OR NOT (IS_NULLABLE <=> 'NO') OR NOT (COLUMN_DEFAULT <=> '0') OR NOT (COLUMN_COMMENT <=> '创建人 admin_id（系统/开放 API 任务为 0）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'SELECT 1',
  'ALTER TABLE `export_tasks` MODIFY COLUMN `scope_all` TINYINT NOT NULL DEFAULT 0 COMMENT ''创建时数据范围快照（预留；执行时按创建时权限重新校验）'''
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'export_tasks' AND COLUMN_NAME = 'scope_all'
  AND (NOT (COLUMN_COMMENT <=> '创建时数据范围快照（预留；执行时按创建时权限重新校验）')));
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
