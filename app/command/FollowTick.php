<?php
declare(strict_types=1);

namespace app\command;

use app\service\follow\FollowEngine;
use app\service\system\CronHeartbeat;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * 跟进流程补偿：延后回访恢复、等待节点唤醒、订单终态收口、逾期扫描
 */
class FollowTick extends Command
{
    protected function configure(): void
    {
        $this->setName('follow:tick')
            ->setDescription('客服跟进流程补偿任务');
    }

    protected function execute(Input $input, Output $output): void
    {
        CronHeartbeat::touch('follow:tick');
        $res = FollowEngine::tick();
        $output->writeln(sprintf(
            '%s follow:tick 恢复 %d，推进 %d，取消 %d，逾期提醒 %d',
            date('Y-m-d H:i:s'),
            $res['resumed'] ?? 0,
            $res['advanced'] ?? 0,
            $res['cancelled'] ?? 0,
            $res['overdue_notified'] ?? 0
        ));
    }
}
