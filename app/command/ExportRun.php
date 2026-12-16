<?php
declare(strict_types=1);

namespace app\command;

use app\service\export\OrderExportService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 数据导出任务执行器（crontab 每分钟兜底）
 *
 *   php think export:run [--limit=5]
 */
class ExportRun extends Command
{
    protected function configure(): void
    {
        $this->setName('export:run')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多处理任务数', 5)
            ->setDescription('执行待处理的数据导出任务，并恢复超时的僵尸任务');
    }

    protected function execute(Input $input, Output $output): void
    {
        $limit = max(1, (int) $input->getOption('limit'));
        $done = OrderExportService::runPending($limit);
        $output->writeln(sprintf('%s 数据导出：处理任务 %d 个', date('Y-m-d H:i:s'), $done));
    }
}
