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
        if ($deny = Rbac::guard($request, 'setting.write')) {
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

    /** GET /admin/storage/info 当前生效的驱动（排查用） */
    public function info(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.view')) {
            return $deny;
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
