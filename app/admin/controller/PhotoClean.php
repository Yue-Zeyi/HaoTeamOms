<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\PhotoCleanup;
use app\service\Rbac;
use app\service\SettingService;
use think\Request;

/**
 * 材料照片清理（风控/运维）
 *
 * 两步式：先 scan 预览（不删），确认后 run 执行。
 * 所有执行都写 photo_cleanup_logs，可追溯。
 */
class PhotoClean extends BaseController
{
    /** GET /admin/photo_clean/stats 当前占用与策略 */
    public function stats(Request $request)
    {
        if ($deny = Rbac::guard($request, 'risk.view')) return $deny;
        return json_ok([
            'stats'  => PhotoCleanup::stats(),
            'policy' => PhotoCleanup::config(),
        ]);
    }

    /** GET /admin/photo_clean/scan 扫描候选（只读，不删） */
    public function scan(Request $request)
    {
        if ($deny = Rbac::guard($request, 'risk.view')) return $deny;
        return json_ok(PhotoCleanup::scan());
    }

    /** POST /admin/photo_clean/run body: {dry_run:bool} */
    public function run(Request $request)
    {
        if ($deny = Rbac::guard($request, 'risk.write')) return $deny;

        $dryRun = (bool) $request->post('dry_run', false);
        $result = PhotoCleanup::run((string) $request->adminName, $dryRun, 1);

        AuditLog::write($request, 'risk.photo_clean', $dryRun ? '预览照片清理' : '执行照片清理', [
            'scanned'     => $result['scanned'],
            'deleted'     => $result['deleted'],
            'freed_bytes' => $result['freed_bytes'],
            'failed'      => $result['failed'],
            'dry_run'     => $dryRun,
        ], [
            'category' => 'risk',
            'level'    => $result['failed'] > 0 ? 2 : 1,
        ]);

        return json_ok($result);
    }

    /** GET /admin/photo_clean/logs?page=1&pageSize=20 */
    public function logs(Request $request)
    {
        if ($deny = Rbac::guard($request, 'risk.view')) return $deny;
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        return json_ok(PhotoCleanup::logs($page, $pageSize));
    }

    /** POST /admin/photo_clean/savePolicy body: {retain_days, batch_limit, keep_failed_push, enabled} */
    public function savePolicy(Request $request)
    {
        if ($deny = Rbac::guard($request, 'risk.write')) return $deny;

        $in = $request->only([
            'enabled', 'retain_days', 'batch_limit', 'keep_failed_push',
        ]);
        $policy = array_merge(PhotoCleanup::defaults(), [
            'enabled'          => (bool) ($in['enabled'] ?? false),
            'retain_days'      => max(1, min(3650, (int) ($in['retain_days'] ?? 90))),
            'batch_limit'      => max(1, min(10000, (int) ($in['batch_limit'] ?? 500))),
            'keep_failed_push' => (bool) ($in['keep_failed_push'] ?? true),
        ]);
        SettingService::set('photo_cleanup', $policy);

        AuditLog::write($request, 'risk.photo_clean_policy', '修改照片清理规则', $policy, [
            'category' => 'risk',
        ]);
        return json_ok($policy);
    }
}
