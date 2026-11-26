<?php
declare(strict_types=1);

namespace app\service\system;

/**
 * 定时任务心跳
 *
 * 有些命令没有可靠的数据库副作用（例如 product:offline 在“没有到期产品”时
 * 什么也不会写），无法像 data:clean 那样反推最后执行时间。这里用 runtime 下的
 * 一个轻量文件记录命令最后一次真正执行的时间，供「关于系统 → 定时任务」展示。
 *
 * 不写数据库，避免每分钟一条审计/状态记录；runtime 本来就必须可写。
 */
final class CronHeartbeat
{
    public static function touch(string $task): void
    {
        $file = self::fileOf($task);
        $dir  = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($file, date('Y-m-d H:i:s'));
    }

    public static function lastRun(string $task): ?string
    {
        $file = self::fileOf($task);
        if (!is_file($file)) {
            return null;
        }
        $ts = @filemtime($file);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }

    private static function fileOf(string $task): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_:-]/', '_', $task) ?: 'task';
        // 固定用项目根 runtime，不能 runtime_path()：多应用下 admin/h5 可能各自不同
        return root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . $safe . '.txt';
    }
}
