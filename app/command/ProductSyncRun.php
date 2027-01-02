<?php
declare(strict_types=1);

namespace app\command;

use app\service\product\ProductSyncService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 商品目录同步任务执行器（schedule:run 每分钟续跑）
 *
 *   php think product:sync-run [--limit=2] [--seconds=25]
 */
class ProductSyncRun extends Command
{
    protected function configure(): void
    {
        $this->setName('product:sync-run')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多处理任务数', 1)
            ->addOption('seconds', null, Option::VALUE_OPTIONAL, '单个任务本轮最多执行秒数', 25)
            ->setDescription('执行上游商品目录同步任务（分页、限频自动续跑）');
    }

    protected function execute(Input $input, Output $output): void
    {
        $limit = max(1, (int) $input->getOption('limit'));
        $seconds = max(5, min(60, (int) $input->getOption('seconds')));
        $done = ProductSyncService::runPending($limit, $seconds);
        $output->writeln(sprintf('%s 商品同步：处理任务 %d 个', date('Y-m-d H:i:s'), $done));
    }
}
