-- ------------------------------------------------------------------
-- v1.1.9 / 01：产品详情页进入弹窗（富文本）
--
-- 留空不显示；仅影响 C 端详情页展示。
-- 幂等：列已存在时跳过。
-- ------------------------------------------------------------------

SET @db := DATABASE();

SET @has_col := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db
    AND TABLE_NAME = 'products'
    AND COLUMN_NAME = 'popup_content'
);

SET @sql := IF(
  @has_col = 0,
  'ALTER TABLE `products` ADD COLUMN `popup_content` MEDIUMTEXT NULL COMMENT ''进入详情页弹窗提示（富文本 HTML）'' AFTER `detail_content`',
  'SET @noop = 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
