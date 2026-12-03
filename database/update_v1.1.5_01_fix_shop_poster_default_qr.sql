-- 修正系统默认店铺海报二维码区域（v3，幂等）
-- v1.1.4 包内 _06 使用的坐标仍偏小，这里统一为实际白色卡片区域：
-- x0.262 y0.146 w0.480 h0.350（1070x1470 底图）
-- 同时兼容上一轮临时坐标 x0.253 y0.140 w0.500 h0.362
SET @migrated = (SELECT COUNT(*) FROM `settings` WHERE `s_key` = 'migrated_shop_poster_qr_v3');

UPDATE `settings`
SET `s_value` = JSON_SET(`s_value`, "$.shop_qr.x", 0.262, "$.shop_qr.y", 0.146, "$.shop_qr.w", 0.480, "$.shop_qr.h", 0.350)
WHERE `s_key` = 'poster_config'
  AND @migrated = 0
  AND (
    (JSON_EXTRACT(`s_value`, "$.shop_qr.x") = 0.2458
      AND JSON_EXTRACT(`s_value`, "$.shop_qr.y") = 0.1429
      AND JSON_EXTRACT(`s_value`, "$.shop_qr.w") = 0.4925
      AND JSON_EXTRACT(`s_value`, "$.shop_qr.h") = 0.3544)
    OR
    (JSON_EXTRACT(`s_value`, "$.shop_qr.x") = 0.253
      AND JSON_EXTRACT(`s_value`, "$.shop_qr.y") = 0.140
      AND JSON_EXTRACT(`s_value`, "$.shop_qr.w") = 0.500
      AND JSON_EXTRACT(`s_value`, "$.shop_qr.h") = 0.362)
  );

INSERT INTO `settings` (`s_key`, `s_value`)
VALUES ('migrated_shop_poster_qr_v3', '1')
ON DUPLICATE KEY UPDATE `s_key` = `s_key`;

-- 仍停留在旧默认坐标或上一轮临时坐标的自定义店铺模板一并修正
UPDATE `poster_templates`
SET `qr_box` = JSON_OBJECT('x', 0.262, 'y', 0.146, 'w', 0.480, 'h', 0.350),
    `updated_at` = CURRENT_TIMESTAMP
WHERE `type` = 1
  AND `bg_image` = '/storage/poster/shop-default.png'
  AND (
    (JSON_EXTRACT(`qr_box`, '$.x') BETWEEN 0.244 AND 0.247
      AND JSON_EXTRACT(`qr_box`, '$.y') BETWEEN 0.141 AND 0.145
      AND JSON_EXTRACT(`qr_box`, '$.w') BETWEEN 0.490 AND 0.495
      AND JSON_EXTRACT(`qr_box`, '$.h') BETWEEN 0.352 AND 0.356)
    OR
    (JSON_EXTRACT(`qr_box`, '$.x') BETWEEN 0.250 AND 0.255
      AND JSON_EXTRACT(`qr_box`, '$.y') BETWEEN 0.138 AND 0.142
      AND JSON_EXTRACT(`qr_box`, '$.w') BETWEEN 0.495 AND 0.505
      AND JSON_EXTRACT(`qr_box`, '$.h') BETWEEN 0.358 AND 0.365)
  );
