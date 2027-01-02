<?php
declare(strict_types=1);

namespace app\command;

use app\service\system\CronHeartbeat;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Console;
use think\facade\Log;

/**
 * 统一定时任务调度（推荐 crontab 只配这一条，每分钟执行）
 *
 * 好处：宝塔里只维护一条命令，具体任务由本命令按时间判断；
 * 单独任务命令仍然保留，便于手动排障。
 *
 *   * * * * * cd /站点目录 && php think schedule:run >> runtime/schedule.log 2>&1
 */
class ScheduleRun extends Command
{
    protected function configure(): void
    {
        $this->setName('schedule:run')
            ->addOption('task', null, Option::VALUE_OPTIONAL, '只执行指定任务（排障用），如 product:offline', '')
            ->setDescription('统一调度：定时下架/关单/通知/清理/商品同步/全量导入/经营日报');
    }

    protected function execute(Input $input, Output $output): void
    {
        $lockFile = root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'schedule.lock';
        $dir = dirname($lockFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $fp = @fopen($lockFile, 'c');
        if ($fp === false) {
            $output->writeln('<error>无法创建调度锁：' . $lockFile . '</error>');
            return;
        }
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            $output->writeln(date('Y-m-d H:i:s') . ' 上一轮调度仍在执行，跳过');
            fclose($fp);
            return;
        }

        try {
            CronHeartbeat::touch('schedule:run');
            $forced = trim((string) $input->getOption('task'));
            $tasks = $forced !== '' ? [$forced => []] : $this->dueTasks();

            if ($tasks === []) {
                $output->writeln(date('Y-m-d H:i:s') . ' 本轮无到期任务');
                return;
            }

            foreach ($tasks as $command => $params) {
                $output->writeln(sprintf('===== %s %s =====', date('Y-m-d H:i:s'), $command));
                try {
                    $result = Console::call($command, $params);
                    $text = (string) $result->fetch();
                    if (trim($text) !== '') {
                        $output->write($text);
                    }
                } catch (\Throwable $e) {
                    $msg = sprintf('任务 %s 执行失败：%s', $command, $e->getMessage());
                    $output->writeln('<error>' . $msg . '</error>');
                    Log::error('[schedule] ' . $msg);
                }
            }
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /** 当前分钟应执行的任务（按本机时区，Asia/Shanghai） */
    private function dueTasks(): array
    {
        $minute = (int) date('i');
        $hm = date('H:i');
        $tasks = [
            // 每分钟
            'product:offline' => [],
            'notify:dispatch' => [],
            'follow:tick' => [],
            'export:run' => [],
            'product:import-run' => [],
            'product:sync-run' => [],
            'openapi:push' => [],
            'openapi:dispatch' => [],
        ];
        // 每 5 分钟
        if ($minute % 5 === 0) {
            $tasks['order:close'] = [];
            $tasks['wecom:retry-events'] = [];
        }
        // 每天固定时间：按「当日是否已执行」判断，被长任务占用锁错过整点也会在后续分钟补跑
        if ($this->dailyDue('wecom:sync-contacts', '02:30')) {
            $tasks['wecom:sync-contacts'] = [];
        }
        if ($this->dailyDue('data:clean', '03:00')) {
            $tasks['data:clean'] = [];
        }
        if ($this->dailyDue('product:sync', '04:00')) {
            $tasks['product:sync'] = [];
        }
        if ($this->dailyDue('license:heartbeat', '05:00')) {
            $tasks['license:heartbeat'] = [];
        }
        if ($this->dailyDue('notify:report', '09:00')) {
            $tasks['notify:report'] = [];
        }
        return $tasks;
    }

    /** 每日任务到期判断：今天过了计划时间且今天尚未执行过（错过整点可补跑一次） */
    private function dailyDue(string $task, string $hm): bool
    {
        $scheduled = strtotime(date('Y-m-d') . ' ' . $hm . ':00');
        if ($scheduled === false || time() < $scheduled) {
            return false;
        }
        $dir = root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'daily';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $file = $dir . DIRECTORY_SEPARATOR . preg_replace('/[^a-z0-9]+/i', '_', $task) . '.date';
        $today = date('Y-m-d');
        $last = is_file($file) ? trim((string) file_get_contents($file)) : '';
        if ($last === $today) {
            return false;
        }
        @file_put_contents($file, $today, LOCK_EX);
        return true;
    }
}
