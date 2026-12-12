<?php
declare(strict_types=1);

namespace app\command;

use app\service\wecom\EventProcessor;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 重放处理失败的企业微信回调事件
 *
 * php think wecom:retry-events [--limit=50] [--id=123]
 */
class WecomRetryEvents extends Command
{
    protected function configure(): void
    {
        $this->setName('wecom:retry-events')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多处理条数', 50)
            ->addOption('id', null, Option::VALUE_OPTIONAL, '只处理指定事件 ID', 0)
            ->setDescription('重放 wecom_events 中处理失败（processed=2）的回调事件');
    }

    protected function execute(Input $input, Output $output): void
    {
        $limit = max(1, (int) $input->getOption('limit'));
        $id = (int) $input->getOption('id');

        $res = EventProcessor::retryFailed($limit, $id);
        if ($res['total'] === 0) {
            $output->writeln(date('Y-m-d H:i:s') . ' 没有待重放的失败事件');
            return;
        }
        $output->writeln(sprintf(
            '%s 重放成功 %d / 失败 %d',
            date('Y-m-d H:i:s'),
            $res['ok'],
            $res['failed']
        ));
    }
}
