-- 修正系统默认产品海报主图区域（幂等）
-- 旧默认值：x0.05 y0.03 w0.90 h0.66（800x1100 下为 720x726，左右留白）
-- 新默认值：x0 y0 w1 h0.7273（800x800，铺满海报宽度且 1:1）
SET @migrated = (SELECT COUNT(*) FROM `settings` WHERE `s_key` = 'migrated_poster_product_img_v1');
SET @sql = IF(
  @migrated = 0,
  'UPDATE `settings` SET `s_value` = JSON_SET(`s_value`, "$.product_img.x", 0, "$.product_img.y", 0, "$.product_img.w", 1, "$.product_img.h", 0.7273) WHERE `s_key` = "poster_config" AND JSON_EXTRACT(`s_value`, "$.product_img.x") = 0.05 AND JSON_EXTRACT(`s_value`, "$.product_img.y") = 0.03 AND JSON_EXTRACT(`s_value`, "$.product_img.w") = 0.90 AND JSON_EXTRACT(`s_value`, "$.product_img.h") = 0.66',
  'SELECT 1'
);
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;

INSERT INTO `settings` (`s_key`, `s_value`)
VALUES ('migrated_poster_product_img_v1', '1')
ON DUPLICATE KEY UPDATE `s_key` = `s_key`;
