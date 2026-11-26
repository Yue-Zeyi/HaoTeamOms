<?php
declare(strict_types=1);

namespace app\service\system;

use think\facade\Db;

/**
 * 应用数据概况
 *
 * 各表行数用 information_schema 一次查出来（比 count(*) 每表一次快得多），
 * 但要区分「近似值」和「精确值」：
 *   InnoDB 的 TABLE_ROWS 是统计信息里的估算值，可能有 ±5% 误差。
 * 所以这里对核心表（订单/产品/用户）额外跑 count(*) 拿精确值，
 * 其余表用估算值并标注 approximate。
 */
final class AppInfo
{
    /** 需要精确计数的核心表 */
    private const EXACT_TABLES = ['orders', 'products', 'admins', 'channels'];

    /** 展示用的表清单（顺序即前端展示顺序，必须覆盖全部表） */
    private const DISPLAY_TABLES = [
        'orders'                  => '订单',
        'products'                => '产品',
        'admins'                  => '管理员',
        'admin_permissions'       => '权限绑定',
        'channels'                => '渠道账户',
        'sales_channels'          => '销售渠道',
        'order_events'            => '订单事件',
        'order_pushes'            => '推送记录',
        'notifications'           => '通知记录',
        'notification_deliveries' => '通知投递',
        'risk_hits'               => '风控命中',
        'channel_logs'            => '渠道日志',
        'audit_logs'              => '操作日志',
        'apizes_logs'             => 'ApiZes 日志',
        'verify_records'          => '验证记录',
        'blacklists'              => '黑名单',
        'poster_templates'        => '海报模板',
        'cleanup_logs'            => '清理日志',
        'settings'                => '系统设置',
    ];

    /**
     * 各表行数与占用
     *
     * @return array<int, array{name:string, label:string, rows:int, size:int, sizeText:string, exact:bool}>
     */
    public static function tables(): array
    {
        $stats = [];
        try {
            $rows = Db::query(
                'SELECT TABLE_NAME AS t, TABLE_ROWS AS r,
                        COALESCE(data_length + index_length, 0) AS s
                 FROM information_schema.TABLES
                 WHERE table_schema = DATABASE()'
            );
            foreach ($rows as $row) {
                $stats[(string) $row['t']] = [
                    'rows' => (int) $row['r'],
                    'size' => (int) $row['s'],
                ];
            }
        } catch (\Throwable) {
        }

        $out = [];
        $listed = [];
        foreach (self::DISPLAY_TABLES as $table => $label) {
            if (!isset($stats[$table])) {
                continue;
            }
            $listed[$table] = true;
            $exact = in_array($table, self::EXACT_TABLES, true);
            $count = $stats[$table]['rows'];
            if ($exact) {
                try {
                    $count = (int) Db::name($table)->count();
                } catch (\Throwable) {
                }
            }
            $out[] = [
                'name'     => $table,
                'label'    => $label,
                'rows'     => $count,
                'size'     => $stats[$table]['size'],
                'sizeText' => ServerInfo::bytes($stats[$table]['size']),
                'exact'    => $exact,
            ];
        }

        /**
         * 兜底：DISPLAY_TABLES 漏掉的表也列出来
         *
         * 加表时忘了同步这个常量，会导致「数据表 17 张」与实际 19 张对不上——
         * 用户看到数字不符会怀疑功能有 bug。这里自动补齐未登记的表。
         */
        foreach ($stats as $table => $row) {
            if (isset($listed[$table])) {
                continue;
            }
            $out[] = [
                'name'     => $table,
                'label'    => $table,
                'rows'     => (int) $row['rows'],
                'size'     => (int) $row['size'],
                'sizeText' => ServerInfo::bytes((int) $row['size']),
                'exact'    => false,
            ];
        }

        // 按占用排序，方便看谁最占空间
        usort($out, fn($a, $b) => $b['size'] <=> $a['size']);

        return $out;
    }

    /** 存储驱动 */
    public static function storageDriver(): array
    {
        $cfg = \app\service\storage\Manager::config();
        $driver = (string) ($cfg['driver'] ?? 'local');
        $labels = [
            'local'   => '本地磁盘',
            'aliyun'  => '阿里云 OSS',
            'tencent' => '腾讯云 COS',
            'qiniu'   => '七牛云 Kodo',
        ];
        return [
            'code'  => $driver,
            'label' => $labels[$driver] ?? $driver,
        ];
    }

    /**
     * 安装信息
     *
     * 优先读 install/install.lock（安装向导写入 installed_at），
     * 老站点没有 lock 时回退到最早管理员创建时间。
     *
     * installedDays 按 Asia/Shanghai 自然日计算，避免用秒数除法出现差一天。
     *
     * @return array{installedAt:string,installedDays:?int,source:string}
     */
    public static function installMeta(): array
    {
        $installedAt = '';
        $source = 'none';

        $lock = root_path() . 'install' . DIRECTORY_SEPARATOR . 'install.lock';
        if (is_file($lock)) {
            $raw = (string) @file_get_contents($lock);
            if (preg_match('/^\s*installed_at\s*=\s*([0-9]{4}-[0-9]{2}-[0-9]{2}(?:\s+[0-9]{2}:[0-9]{2}:[0-9]{2})?)/mi', $raw, $m)) {
                $installedAt = trim($m[1]);
                $source = 'install.lock';
            }
        }

        if ($installedAt === '') {
            try {
                $t = Db::name('admins')->order('created_at', 'asc')->value('created_at');
                if ($t !== null && $t !== '') {
                    $installedAt = (string) $t;
                    $source = 'admin';
                }
            } catch (\Throwable) {
                // 数据库不可用时保持未知，不阻塞关于系统页
            }
        }

        $days = null;
        if ($installedAt !== '') {
            try {
                $tz = new \DateTimeZone('Asia/Shanghai');
                $from = new \DateTimeImmutable(substr($installedAt, 0, 10), $tz);
                $today = new \DateTimeImmutable('today', $tz);
                $days = max(0, (int) $from->diff($today)->format('%a'));
            } catch (\Throwable) {
                $days = null;
            }
        }

        return [
            'installedAt'   => $installedAt,
            'installedDays' => $days,
            'source'        => $source,
        ];
    }

    /**
     * 安装时间：兼容旧调用，内部改用 installMeta()
     */
    public static function installedAt(): string
    {
        return self::installMeta()['installedAt'];
    }
}
