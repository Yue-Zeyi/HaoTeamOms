-- 修正系统默认店铺海报二维码区域（幂等）
-- 新底图为 1070x1470，二维码白色卡片位于上方；旧坐标仍指向旧版底图中部。
SET @migrated = (SELECT COUNT(*) FROM `settings` WHERE `s_key` = 'migrated_shop_poster_qr_v1');
SET @sql = IF(
  @migrated = 0,
  'UPDATE `settings` SET `s_value` = JSON_SET(`s_value`, "$.shop_qr.x", 0.2458, "$.shop_qr.y", 0.1429, "$.shop_qr.w", 0.4925, "$.shop_qr.h", 0.3544) WHERE `s_key` = "poster_config" AND ((JSON_EXTRACT(`s_value`, "$.shop_qr.x") = 0.241 AND JSON_EXTRACT(`s_value`, "$.shop_qr.y") = 0.343) OR (JSON_EXTRACT(`s_value`, "$.shop_qr.x") = 0.266 AND JSON_EXTRACT(`s_value`, "$.shop_qr.y") = 0.348))',
  'SELECT 1'
);
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

INSERT INTO `settings` (`s_key`, `s_value`)
VALUES ('migrated_shop_poster_qr_v1', '1')
ON DUPLICATE KEY UPDATE `s_key` = `s_key`;

-- 使用旧默认底图、且二维码仍停留在旧默认坐标的自定义模板，一并修正
UPDATE `poster_templates`
SET `qr_box` = JSON_OBJECT('x', 0.2458, 'y', 0.1429, 'w', 0.4925, 'h', 0.3544),
    `updated_at` = CURRENT_TIMESTAMP
WHERE `type` = 1
  AND `bg_image` = '/storage/poster/shop-default.png'
  AND JSON_EXTRACT(`qr_box`, '$.x') BETWEEN 0.23 AND 0.25
  AND JSON_EXTRACT(`qr_box`, '$.y') BETWEEN 0.33 AND 0.36
  AND JSON_EXTRACT(`qr_box`, '$.w') BETWEEN 0.50 AND 0.52
  AND JSON_EXTRACT(`qr_box`, '$.h') BETWEEN 0.35 AND 0.37;
