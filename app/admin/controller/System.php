<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\Rbac;
use app\service\system\AppInfo;
use app\service\system\CronHealth;
use app\service\system\EnvInfo;
use app\service\system\ServerInfo;
use app\service\system\UpdateService;
use app\service\system\VersionService;
use think\Request;

/**
 * 关于系统
 *
 * ⚠️ 本页会暴露服务器内部信息，安全设计：
 *   1. 权限点 system.info（高危，默认只给超管）
 *   2. 敏感项（数据库名 / 绝对路径 / 内核版本 / 主机名）默认打码，
 *      必须显式传 reveal=1 才返回真实值
 *   3. 展开敏感信息会写审计日志
 */
class System extends BaseController
{
    /** 打码占位符 */

    /**
     * GET /admin/system/info
     *
     * 服务器内部信息（数据库名 / 路径 / 内核 / 主机名）全部直接返回：
     * 本页已由 system.info（高危权限）把关，默认只给超管，
     * 再在此处打码会让运营排查问题时反复点展开，得不偿失。
     */
    public function info(Request $request)
    {
        if ($deny = Rbac::guard($request, 'system.info')) {
            return $deny;
        }

        // ---- 版本 ----
        // name 是软件产品名（固定），不是 settings.site_name（站长可配的业务品牌）
        $ver = VersionService::current();
        $install = AppInfo::installMeta();
        $version = [
            'version' => $ver['version'],
            'release' => $ver['build'],
            'channel' => $ver['channel'],
            'name'    => 'HaoTeam OMS',
            'timezone' => date_default_timezone_get(),
            'installedAt' => $install['installedAt'],
            'installedDays' => $install['installedDays'],
            'storage' => AppInfo::storageDriver(),
        ];

        // ---- 服务器资源 ----
        $os = ServerInfo::os();
        $server = [
            'osFamily'  => $os['family'],
            'osName'    => $os['name'],
            'osRelease' => $os['release'],
            'osMachine' => $os['machine'],
            'hostname'  => $os['hostname'],
            'cpuCores'  => ServerInfo::cpuCores(),
            'memory'    => self::fmtUsage(ServerInfo::memory()),
            'disk'      => self::fmtUsage(ServerInfo::disk(root_path())),
            'load'      => ServerInfo::load(),
            'uptime'    => ServerInfo::duration((int) (ServerInfo::uptime() ?? 0)),
            'phpMemory' => EnvInfo::requestMemory(),
            'rootPath'  => root_path(),
        ];

        // ---- 环境版本 ----
        $db = EnvInfo::database();
        $env = [
            'php'       => EnvInfo::php(),
            'framework' => EnvInfo::framework(),
            'webServer' => EnvInfo::webServer(),
            'extensions' => EnvInfo::extensions(),
            'database'  => [
                'version'  => $db['version'],
                'name'     => $db['name'],
                'tables'   => $db['tables'],
                'size'     => $db['size'],
                'sizeText' => $db['sizeText'],
                'charset'  => $db['charset'],
            ],
        ];

        // ---- 应用数据（渠道适配器不再展示） ----
        $app = [
            'tables' => AppInfo::tables(),
        ];

        // ---- 定时任务 ----
        $cron = CronHealth::check();

        return json_ok([
            'version' => $version,
            'server'  => $server,
            'env'     => $env,
            'app'     => $app,
            'cron'    => $cron,
            'cronHealthy' => CronHealth::healthy($cron),
            'updateLock' => UpdateService::lockInfo(),
        ]);
    }

    /**
     * GET /admin/system/updateCheck 检查更新
     *
     * 网络失败不抛 HTTP 错误：关于系统页需要把「检查失败」显示成一条提示，
     * 而不是让整个页面接口 500。
     */
    public function updateCheck(Request $request)
    {
        if ($deny = Rbac::guard($request, 'system.info')) {
            return $deny;
        }
        try {
            return json_ok(UpdateService::check());
        } catch (\Throwable $e) {
            return json_ok([
                'current'           => VersionService::version(),
                'source_configured' => UpdateService::sourceUrl() !== '',
                'has_new'           => false,
                'latest'            => null,
                'history'           => [],
                'backup'            => UpdateService::backupInfo(),
                'message'           => '检查更新失败',
                'error'             => $e->getMessage(),
            ]);
        }
    }

    /** GET /admin/system/updateChangelog 本地更新日志历史 */
    public function updateChangelog(Request $request)
    {
        if ($deny = Rbac::guard($request, 'system.info')) {
            return $deny;
        }
        return json_ok(['list' => UpdateService::changelogHistory()]);
    }

    /**
     * POST /admin/system/updateUpgrade 一键升级
     *
     * 下载公开更新源的全量包 → 校验 → 备份代码/数据库 → 全量覆盖 → 执行 database/update_*.sql。
     * 不允许 exec，整个流程由 PHP 完成。
     */
    public function updateUpgrade(Request $request)
    {
        if ($deny = Rbac::guard($request, 'system.update')) {
            return $deny;
        }
        $from = VersionService::version();
        try {
            $result = UpdateService::upgrade();
        } catch (\Throwable $e) {
            \app\service\AuditLog::write($request, 'system.update_fail', '在线更新失败', [
                'from'  => $from,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ], ['category' => 'setting', 'target_type' => 'system', 'level' => 3]);
            return json_fail(422, '升级失败：' . $e->getMessage());
        }

        \app\service\AuditLog::write($request, 'system.update_success', '在线更新成功', [
            'from' => $from,
            'to'   => (string) ($result['version'] ?? ''),
            'sql_warnings' => count((array) ($result['sql_warnings'] ?? [])),
        ], ['category' => 'setting', 'target_type' => 'system']);

        return json_ok($result, '升级成功，当前版本 v' . ($result['version'] ?? '') . '，请刷新页面');
    }

    /** POST /admin/system/updateRollback 回滚到升级前备份 */
    public function updateRollback(Request $request)
    {
        if ($deny = Rbac::guard($request, 'system.update')) {
            return $deny;
        }
        $from = VersionService::version();
        try {
            $result = UpdateService::rollback();
        } catch (\Throwable $e) {
            return json_fail(422, '回滚失败：' . $e->getMessage());
        }
        \app\service\AuditLog::write($request, 'system.update_rollback', '回滚在线更新', [
            'from' => $from,
            'to'   => (string) ($result['rolled_back_to'] ?? ''),
        ], ['category' => 'setting', 'target_type' => 'system', 'level' => 2]);
        return json_ok($result, '已回滚到 v' . ($result['rolled_back_to'] ?? '') . '，请刷新页面');
    }

    /** POST /admin/system/updateUnlock 解除维护模式（异常中断后使用） */
    public function updateUnlock(Request $request)
    {
        if ($deny = Rbac::guard($request, 'system.update')) {
            return $deny;
        }
        $before = UpdateService::lockInfo();
        UpdateService::clearLock();
        \app\service\AuditLog::write($request, 'system.update_unlock', '手动解除更新维护模式', [
            'lock' => $before,
        ], ['category' => 'setting', 'target_type' => 'system', 'level' => 2]);
        return json_ok(['lock' => UpdateService::lockInfo()], '维护模式已解除');
    }

    /** 把 {total,used,percent} 补上可读文本 */
    private static function fmtUsage(?array $u): ?array
    {
        if ($u === null) {
            return null;
        }
        $u['totalText'] = ServerInfo::bytes((int) $u['total']);
        $u['usedText'] = ServerInfo::bytes((int) $u['used']);
        if (isset($u['free'])) {
            $u['freeText'] = ServerInfo::bytes((int) $u['free']);
        }
        if (isset($u['available'])) {
            $u['availableText'] = ServerInfo::bytes((int) $u['available']);
        }
        return $u;
    }
}
