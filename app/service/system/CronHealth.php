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
 * 现在只配置一条 `schedule:run`，它每分钟执行并写心跳；
 * 子任务命令仍保留，便于手动排障。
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
        'schedule:run' => [
            'label'     => '统一调度',
            'command'   => 'php think schedule:run',
            'cron'      => '* * * * *',
            'log'       => 'schedule.log',
            'desc'      => '每分钟调度：定时下架、通知分发、超时关单；每天 3/4/9 点执行清理、商品同步、经营日报',
            'interval'  => 60,
            'tolerance' => 5,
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
                'schedule:run' => CronHeartbeat::lastRun($task),
                'product:offline', 'product:sync', 'order:close' => CronHeartbeat::lastRun($task),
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
