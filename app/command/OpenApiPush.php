<?php
declare(strict_types=1);

namespace app\command;

use app\service\openapi\OrderApiService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class OpenApiPush extends Command
{
    protected function configure(): void
    {
        $this->setName('openapi:push')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多处理订单数', 30)
            ->setDescription('开放 API 订单异步推送上游（兜底）');
    }

    protected function execute(Input $input, Output $output): void
    {
        $n = OrderApiService::pushPending((int) $input->getOption('limit'));
        $output->writeln(sprintf('%s 开放 API 推送：处理 %d 单', date('Y-m-d H:i:s'), $n));
    }
}
