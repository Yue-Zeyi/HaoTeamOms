<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\Rbac;
use app\service\storage\Manager as StorageManager;
use think\Request;

/**
 * 存储配置（对象存储连通性测试）
 *
 * 只做「测试连接」：用当前保存的配置上传一个探针文件再删除，
 * 验证 AccessKey / Bucket / 域名 / 权限是否都正确。
 *
 * 注意：测试用的是**数据库里已保存的配置**，不是前端当前输入框的值。
 * 所以后台流程是「先保存、再测试」，避免测试通过但保存失败。
 */
class Storage extends BaseController
{
    /** POST /admin/storage/test */
    public function test(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.storage')) {
            return $deny;
        }

        StorageManager::flush();          // 清进程缓存，确保读到最新配置
        $driver = StorageManager::driver();
        $result = $driver->test();

        AuditLog::write($request, 'setting.storage_test', '测试存储连接', [
            'driver' => $driver::code(),
            'ok'     => $result['ok'],
            'msg'    => $result['msg'],
        ], [
            'category' => 'setting',
            'level'    => $result['ok'] ? 1 : 3,
        ]);

        return $result['ok']
            ? json_ok(['msg' => $result['msg'], 'driver' => $driver::code()])
            : json_fail(422, $result['msg']);
    }

    /**
     * GET /admin/storage/orphans?execute=0
     *
     * 扫描本地存储里的孤儿文件（历史遗留兜底）。
     * 删除范围仅限 public/storage 下的本地文件，云端对象不在此处理。
     */
    public function orphans(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.storage')) {
            return $deny;
        }
        $execute = (int) $request->get('execute', 0) === 1;
        $limit = min(5000, max(1, (int) $request->get('limit', 2000)));

        $result = \app\service\ImageGc::scanOrphans($execute, $limit);

        if ($execute && $result['deleted'] > 0) {
            AuditLog::write($request, 'setting.orphan_clean', '清理孤儿图片', [
                'scanned'     => $result['scanned'],
                'deleted'     => $result['deleted'],
                'freed_bytes' => $result['freed_bytes'],
            ], ['category' => 'setting']);
        }

        return json_ok($result);
    }

    /** GET /admin/storage/info 当前生效的驱动（排查用） */
    public function info(Request $request)
    {
        if (!Rbac::canAny((int) $request->adminId, ['setting.storage', 'setting.view'])) {
            return json_fail(403, '没有该操作权限，请联系管理员开通');
        }
        $driver = StorageManager::driver();
        return json_ok([
            'driver'    => $driver::code(),
            'label'     => $driver::label(),
            // 配置的驱动 vs 实际生效的驱动（配置不全时会回退 local）
            'configured' => (string) (StorageManager::config()['driver'] ?? 'local'),
        ]);
    }
}
