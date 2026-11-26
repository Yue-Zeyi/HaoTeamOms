<?php
declare(strict_types=1);

namespace app\service\system;

use think\facade\Db;

/**
 * 定时任务健康检测
 *
 * 部署时最容易漏配 crontab，导致对账、清理、通知全都不跑，
 * 而且不会有任何报错——表现是「订单状态不同步」「通知收不到」这类难查的问题。
 *
 * 检测方式：从各命令的「副作用」反推最后执行时间，不依赖额外的状态表。
 *   已有记录 → 判断距今是否超过建议间隔的 N 倍
 *   没有记录 → 状态 unknown（可能是还没到该跑的时候，不误报）
 */
final class CronHealth
{
    /**
     * 任务定义
     *
     * interval   建议间隔（秒）
     * tolerance  容差倍数：超过 interval * tolerance 才告警
     */
    public const TASKS = [
        'product:offline' => [
            'label'     => '定时下架',
            'command'   => 'php think product:offline',
            'cron'      => '* * * * *',
            'log'       => 'product_offline.log',
            'desc'      => '把到达 take_down_time 的已上架产品自动下架',
            'interval'  => 60,
            'tolerance' => 5,
        ],
        'product:sync' => [
            'label'     => '商品同步',
            'command'   => 'php think product:sync',
            'cron'      => '0 4 * * *',
            'log'       => 'product_sync.log',
            'desc'      => '无下架回调的渠道，主动同步上游在售状态',
            'interval'  => 86400,
            'tolerance' => 3,
        ],
        'data:clean' => [
            'label'     => '数据清理',
            'command'   => 'php think data:clean',
            'cron'      => '0 3 * * *',
            'log'       => 'clean.log',
            'desc'      => '按保留策略清理日志、材料照片、孤儿文件',
            'interval'  => 86400,
            'tolerance' => 3,
        ],
        'notify:dispatch' => [
            'label'     => '通知分发',
            'command'   => 'php think notify:dispatch',
            'cron'      => '* * * * *',
            'log'       => 'notify.log',
            'desc'      => '补发未发送的通知 + 重试失败的投递',
            'interval'  => 60,
            'tolerance' => 5,
        ],
        'notify:report' => [
            'label'     => '经营日报',
            'command'   => 'php think notify:report --type=daily',
            'cron'      => '0 9 * * *',
            'log'       => 'notify.log',
            'desc'      => '汇总前一日经营数据并推送',
            'interval'  => 86400,
            'tolerance' => 3,
        ],
    ];

    /**
     * 检测结果
     *
     * @return array<int, array{
     *   task:string, label:string, command:string, cron:string, desc:string,
     *   lastAt:?string, lastAgo:?string, status:string, warn:string
     * }>
     */
    public static function check(): array
    {
        $out = [];
        $root = escapeshellarg(rtrim(root_path(), DIRECTORY_SEPARATOR));
        foreach (self::TASKS as $task => $meta) {
            $lastAt = self::lastRunOf($task);
            $status = 'unknown';
            $warn = '';
            $ago = null;

            if ($lastAt !== null && $lastAt !== '') {
                $ts = strtotime($lastAt);
                if ($ts !== false) {
                    $diff = time() - $ts;
                    $ago = ServerInfo::duration($diff);
                    $limit = (int) $meta['interval'] * (int) $meta['tolerance'];
                    if ($diff > $limit) {
                        $status = 'stale';
                        $warn = '超过预计间隔 ' . self::humanInterval($limit) . ' 未执行，请检查宝塔计划任务';
                    } else {
                        $status = 'ok';
                    }
                }
            } else {
                $warn = '还没有执行记录（可能是新装还没到执行时间）';
            }

            $out[] = [
                'task'    => $task,
                'label'   => $meta['label'],
                'command' => $meta['command'],
                'cron'    => $meta['cron'],
                'desc'    => $meta['desc'],
                'copyCommand' => 'cd ' . $root . ' && ' . $meta['command']
                    . ' >> runtime/' . $meta['log'] . ' 2>&1',
                'lastAt'  => $lastAt,
                'lastAgo' => $ago,
                'status'  => $status,
                'warn'    => $warn,
            ];
        }
        return $out;
    }

    /** 是否所有已配置的任务都正常（未知不算异常） */
    public static function healthy(array $rows): bool
    {
        foreach ($rows as $r) {
            if (($r['status'] ?? '') === 'stale') {
                return false;
            }
        }
        return true;
    }

    /**
     * 反推某任务最后执行时间
     *
     * 有可靠数据库副作用的直接查表；没有的（商品下架/商品同步）读 runtime 心跳文件。
     *   data:clean       → cleanup_logs
     *   notify:dispatch  → notification_deliveries（有 sent_at 的）
     *   notify:report    → notifications（event=report.daily）
     *   product:offline  → runtime/cron/product:offline.txt
     *   product:sync     → runtime/cron/product:sync.txt
     *
     * ⚠️ 用 order()->value() 而不是 max()：
     * TP8 的 max() 对 datetime 字段只返回年份（实测拿到 "2026"），
     * 会导致距今时间算错、健康判定全部失效。
     */
    private static function lastRunOf(string $task): ?string
    {
        try {
            return match ($task) {
                'product:offline', 'product:sync' => CronHeartbeat::lastRun($task),
                'data:clean' => self::val(
                    Db::name('cleanup_logs')->order('created_at', 'desc')->value('created_at')
                ),
                'notify:dispatch' => self::val(
                    Db::name('notification_deliveries')->where('status', 1)
                        ->whereNotNull('sent_at')->order('sent_at', 'desc')->value('sent_at')
                ),
                'notify:report' => self::val(
                    Db::name('notifications')->where('event', 'report.daily')
                        ->order('created_at', 'desc')->value('created_at')
                ),
                default => null,
            };
        } catch (\Throwable) {
            return null;
        }
    }

    private static function val(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        return (string) $v;
    }

    /** 秒 → 「30 分钟」 */
    private static function humanInterval(int $seconds): string
    {
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . ' 分钟';
        }
        if ($seconds < 86400) {
            return intdiv($seconds, 3600) . ' 小时';
        }
        return intdiv($seconds, 86400) . ' 天';
    }
}
