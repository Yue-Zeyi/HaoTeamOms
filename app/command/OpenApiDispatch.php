<?php
declare(strict_types=1);

namespace app\command;

use app\service\openapi\CallbackService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

class OpenApiDispatch extends Command
{
    protected function configure(): void
    {
        $this->setName('openapi:dispatch')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多发送回调数', 50)
            ->setDescription('开放 API 下游回调发送与重试');
    }

    protected function execute(Input $input, Output $output): void
    {
        $n = CallbackService::dispatchPending((int) $input->getOption('limit'));
        $output->writeln(sprintf('%s 开放 API 回调：处理 %d 条', date('Y-m-d H:i:s'), $n));
    }
}
