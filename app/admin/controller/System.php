<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\Rbac;
use app\service\SettingService;
use app\service\system\AppInfo;
use app\service\system\CronHealth;
use app\service\system\EnvInfo;
use app\service\system\ServerInfo;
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
    private const MASK = '••••••';

    /**
     * GET /admin/system/info
     *
     * @param bool reveal 是否显示敏感信息（前端点「显示详情」时传 1）
     */
    public function info(Request $request)
    {
        if ($deny = Rbac::guard($request, 'system.info')) {
            return $deny;
        }

        $reveal = (bool) $request->get('reveal', false);
        if ($reveal) {
            // 展开敏感信息要留痕：谁在什么时候看了服务器详情
            AuditLog::write($request, 'system.info.reveal', '查看系统敏感信息', [
                'ip' => $request->ip(),
            ], ['category' => 'system', 'level' => 2]);
        }

        // ---- 版本 ----
        $version = [
            'version' => (string) config('app.app_version', '-'),
            'release' => (string) config('app.app_release', '-'),
            'name'    => (string) (SettingService::get('site_name', '') ?: '号卡极团Mini'),
            'siteUrl' => (string) (SettingService::get('site_url', '') ?: ''),
            'timezone' => date_default_timezone_get(),
            'installedAt' => AppInfo::installedAt(),
            'storage' => AppInfo::storageDriver(),
        ];

        // ---- 服务器资源 ----
        $os = ServerInfo::os();
        $server = [
            'osFamily' => $os['family'],
            'osName'   => $os['name'],
            // 内核版本 / 主机名属于敏感项
            'osRelease' => $reveal ? $os['release'] : self::MASK,
            'osMachine' => $os['machine'],
            'hostname'  => $reveal ? $os['hostname'] : self::MASK,
            'cpuCores'  => ServerInfo::cpuCores(),
            'memory'    => self::fmtUsage(ServerInfo::memory()),
            'disk'      => self::fmtUsage(ServerInfo::disk(root_path())),
            'load'      => ServerInfo::load(),
            'uptime'    => ServerInfo::duration((int) (ServerInfo::uptime() ?? 0)),
            'phpMemory' => EnvInfo::requestMemory(),
            // 站点绝对路径属于敏感项
            'rootPath'  => $reveal ? root_path() : self::MASK,
        ];

        // ---- 环境版本 ----
        $db = EnvInfo::database();
        $env = [
            'php'       => EnvInfo::php(),
            'framework' => EnvInfo::framework(),
            'webServer' => EnvInfo::webServer(),
            'extensions' => EnvInfo::extensions(),
            'database'  => [
                'version' => $db['version'],
                // 库名属于敏感项
                'name'    => $reveal ? $db['name'] : self::MASK,
                'tables'  => $db['tables'],
                'size'    => $db['size'],
                'sizeText' => $db['sizeText'],
                'charset' => $db['charset'],
            ],
        ];

        // ---- 应用数据 ----
        $app = [
            'tables'   => AppInfo::tables(),
            'channels' => AppInfo::channels(),
        ];

        // ---- 定时任务 ----
        $cron = CronHealth::check();

        return json_ok([
            'reveal'  => $reveal,
            'version' => $version,
            'server'  => $server,
            'env'     => $env,
            'app'     => $app,
            'cron'    => $cron,
            'cronHealthy' => CronHealth::healthy($cron),
        ]);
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
