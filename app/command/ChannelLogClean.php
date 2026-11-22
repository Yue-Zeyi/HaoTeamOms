<?php
declare(strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 渠道日志清理（crontab 每日）：channel_logs 保留 N 天
 */
class ChannelLogClean extends Command
{
    protected function configure(): void
    {
        $this->setName('log:clean')
            ->addOption('days', null, Option::VALUE_OPTIONAL, '日志保留天数', 30)
            ->setDescription('清理过期的渠道请求/回调日志');
    }

    protected function execute(Input $input, Output $output): void
    {
        $days = max(1, (int) $input->getOption('days'));
        $before = date('Y-m-d H:i:s', time() - $days * 86400);
        $deleted = Db::name('channel_logs')->where('created_at', '<', $before)->delete(true);
        $output->writeln(date('Y-m-d H:i:s') . " 渠道日志清理完成：删除 {$days} 天前的 {$deleted} 条记录");
    }
}
