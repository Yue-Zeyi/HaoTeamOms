<?php
declare(strict_types=1);

namespace app\command;

use app\service\product\ProductImportService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 上游产品全量导入任务执行器（crontab 每分钟续跑）
 *
 * 处理请求结束后未跑完的任务，以及上游限频后让出的任务。
 *   php think product:import-run [--limit=2]
 */
class ProductImportRun extends Command
{
    protected function configure(): void
    {
        $this->setName('product:import-run')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多处理任务数', 1)
            ->setDescription('执行上游产品全量导入任务（支持分页与限频续跑）');
    }

    protected function execute(Input $input, Output $output): void
    {
        $limit = max(1, (int) $input->getOption('limit'));
        $done = ProductImportService::runPending($limit, 30);
        $output->writeln(sprintf('%s 全量导入：处理任务 %d 个', date('Y-m-d H:i:s'), $done));
    }
}
