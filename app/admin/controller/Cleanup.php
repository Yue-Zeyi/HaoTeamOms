<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\Cleanup as CleanupService;
use app\service\CleanupConfig;
use app\service\Rbac;
use think\Request;

/**
 * 数据清理中心
 *
 * 统一管理：7 类日志 / 材料照片 / 孤儿图片
 * 所有保留天数与开关都在 config 里，后台可自由配置。
 */
class Cleanup extends BaseController
{
    /** GET /admin/cleanup/config 策略 + 各类型可清理条数 */
    public function config(Request $request)
    {
        if (!Rbac::canAny((int) $request->adminId, ['setting.cleanup', 'setting.view'])) {
            return json_fail(403, '没有该操作权限，请联系管理员开通');
        }

        return json_ok([
            'config'  => CleanupConfig::get(),
            'stats'   => CleanupConfig::stats(),
            'types'   => CleanupConfig::TYPES,
            'crontab' => self::crontabHint(),
        ]);
    }

    /** POST /admin/cleanup/saveConfig */
    public function saveConfig(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.cleanup')) return $deny;

        $cfg = CleanupConfig::save($request->post());
        AuditLog::write($request, 'setting.cleanup_config', '修改数据清理策略', [
            'auto_enabled' => $cfg['auto_enabled'],
            'batch_limit'  => $cfg['batch_limit'],
            'policies'     => array_map(fn($p) => "{$p['days']}天/" . ($p['enabled'] ? '开' : '关'), $cfg['policies']),
        ], ['category' => 'setting']);

        return json_ok($cfg);
    }

    /** GET /admin/cleanup/preview?scope=all|logs|photo|orphan */
    public function preview(Request $request)
    {
        if (!Rbac::canAny((int) $request->adminId, ['setting.cleanup', 'setting.view'])) {
            return json_fail(403, '没有该操作权限，请联系管理员开通');
        }
        $scope = (string) $request->get('scope', 'all');
        return json_ok(CleanupService::preview($scope));
    }

    /** POST /admin/cleanup/run  body: {scope, dry_run} */
    public function run(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.cleanup')) return $deny;

        $scope = (string) $request->post('scope', 'all');
        $onlyType = trim((string) $request->post('type', ''));
        $dryRun = (bool) $request->post('dry_run', false);

        $result = CleanupService::run((string) $request->adminName, $dryRun, 1, $scope, $onlyType);

        AuditLog::write($request, 'setting.cleanup_run', $dryRun ? '预览数据清理' : '执行数据清理', [
            'scope'   => $scope,
            'type'    => $onlyType,
            'deleted' => $result['deleted'],
            'freed'   => $result['freed_bytes'],
            'failed'  => $result['failed'],
            'dry_run' => $dryRun,
        ], ['category' => 'setting', 'level' => $result['failed'] > 0 ? 2 : 1]);

        return json_ok($result);
    }

    /** GET /admin/cleanup/logs?page&pageSize&scope */
    public function logs(Request $request)
    {
        if (!Rbac::canAny((int) $request->adminId, ['setting.cleanup', 'setting.view'])) {
            return json_fail(403, '没有该操作权限，请联系管理员开通');
        }
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        $scope = trim((string) $request->get('scope', ''));
        return json_ok(CleanupService::logs($page, $pageSize, $scope));
    }

    /**
     * 宝塔计划任务配置提示
     *
     * 直接给出可复制的命令，运营不用问开发。
     */
    private static function crontabHint(): array
    {
        $root = rtrim(root_path(), '/');
        $php = PHP_BINARY ?: 'php';
        return [
            // 推荐只配置这一条统一调度；data:clean 由 schedule:run 在每天 3:00 自动执行
            'command'   => "cd {$root} && {$php} think schedule:run >> runtime/schedule.log 2>&1",
            'preview'   => "cd {$root} && {$php} think data:clean --dry-run",
            'schedule'  => '* * * * *',
            'frequency' => '每分钟（统一调度）',
        ];
    }
}
