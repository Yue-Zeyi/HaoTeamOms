-- v1.0.6：节点库拆分为独立权限 follow.node。
-- 兼容已有“流程配置”管理员：升级时自动补节点库权限，避免升级后看不到节点库。
-- 幂等：唯一键 (admin_id, permission) 保证重复执行不重复插入。
INSERT IGNORE INTO `admin_permissions` (`admin_id`, `permission`)
SELECT DISTINCT `admin_id`, 'follow.node'
FROM `admin_permissions`
WHERE `permission` = 'follow.flow';
