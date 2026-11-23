<?php
declare(strict_types=1);

namespace app\command;

use app\service\notify\Dispatch;
use app\service\notify\Manager;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 通知分发（crontab 每分钟：php think notify:dispatch）
 *
 * 两个职责：
 *   1. 兜底：回调时的异步发送如果没跑成功（FPM 未启用 / 进程被杀），这里补发
 *   2. 重试：按指数退避（1分/5分/30分/2小时）重试失败的投递
 *
 * 为什么还需要定时任务：register_shutdown_function 依赖请求正常结束，
 * 若请求被客户端中断或 FPM 强杀，通知就永远停在 dispatch=0。
 */
class NotifyDispatch extends Command
{
    protected function configure(): void
    {
        $this->setName('notify:dispatch')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单批最多处理条数', 50)
            ->setDescription('通知分发：补发未发送的通知 + 重试失败的投递');
    }

    protected function execute(Input $input, Output $output): void
    {
        if (!Manager::enabled()) {
            $output->writeln(date('Y-m-d H:i:s') . ' 通知功能未启用（系统设置 → 消息通知），跳过');
            return;
        }

        $limit = max(1, (int) $input->getOption('limit'));

        $r = Dispatch::runPending($limit);

        $output->writeln(sprintf(
            '%s 通知分发：待发 %d 条，重试 %d 条，失败 %d 条',
            date('Y-m-d H:i:s'),
            $r['notifications'],
            $r['retries'],
            $r['failed']
        ));
    }
}
