# database/update_*.sql 编写规则

在线更新会在每次升级时执行本目录下**全部** `update_*.sql`，不维护迁移状态表。
因此每条 SQL 必须幂等：重复执行不报错、不重复写入数据。

## 命名

```text
update_v1.1.0_01_add_orders_flag.sql
update_v1.1.0_02_create_update_logs.sql
update_v1.1.1_01_add_product_field.sql
```

同版本按序号执行，跨版本按版本号排序。

## 新增字段

```sql
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD COLUMN `update_flag` tinyint NOT NULL DEFAULT 0',
  'SELECT 1'
) FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'orders'
  AND COLUMN_NAME = 'update_flag');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
```

## 新增索引

```sql
SET @sql = (SELECT IF(
  COUNT(*) = 0,
  'ALTER TABLE `orders` ADD INDEX `idx_update_flag` (`update_flag`)',
  'SELECT 1'
) FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'orders'
  AND INDEX_NAME = 'idx_update_flag');

PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
```

## 新增表

```sql
CREATE TABLE IF NOT EXISTS `表名` (
  ...
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

## 初始化数据

```sql
INSERT INTO `settings` (`s_key`, `s_value`)
VALUES ('xxx', '...')
ON DUPLICATE KEY UPDATE `s_value` = VALUES(`s_value`);
```

## 禁止

- 不带 `WHERE` 的 `DELETE` / `UPDATE`
- 不带存在性判断的 `ADD COLUMN`
- `DROP TABLE` 不做存在性判断
- 依赖“只执行一次”的逻辑
- 存储过程、触发器、`DELIMITER`
