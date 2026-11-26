<?php
declare(strict_types=1);

namespace app\command;

use app\service\OrderAccess;
use app\service\OrderService;
use app\service\system\CronHeartbeat;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 关闭超时未支付订单（crontab 建议每 5 分钟）
 *
 * 只处理「待处理 + 未推送 + 未支付 + 有应付金额」的订单；
 * 已推送/处理中的未支付单不自动关闭，避免误伤人工补单。
 *
 * 使用 php think order:close [--minutes=15] [--dry-run]
 */
class OrderClose extends Command
{
    protected function configure(): void
    {
        $this->setName('order:close')
            ->addOption('minutes', null, Option::VALUE_OPTIONAL, '支付窗口（分钟），默认取后台支付配置', '')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只统计不修改')
            ->setDescription('关闭超时未支付订单');
    }

    protected function execute(Input $input, Output $output): void
    {
        CronHeartbeat::touch('order:close');
        $minutes = (int) $input->getOption('minutes');
        if ($minutes <= 0) {
            $minutes = OrderAccess::payTimeoutMinutes();
        }
        $minutes = min(1440, max(1, $minutes));
        $dry = (bool) $input->getOption('dry-run');
        $cutoff = date('Y-m-d H:i:s', time() - $minutes * 60);

        $base = function () use ($cutoff) {
            return Db::name('orders')
                ->where('pay_status', 0)
                ->where('pay_amount', '>', 0)
                ->where('status', 1)
                ->where('push_status', 0)
                ->where('created_at', '<', $cutoff);
        };

        $total = (int) $base()->count();
        if ($dry) {
            $output->writeln(sprintf('%s 预览：%d 笔超过 %d 分钟未支付', date('Y-m-d H:i:s'), $total, $minutes));
            return;
        }
        if ($total === 0) {
            $output->writeln(date('Y-m-d H:i:s') . ' 没有需要关闭的超时订单');
            return;
        }

        $rows = $base()->field('id, order_no')->limit(2000)->select()->toArray();
        $closed = 0;
        foreach ($rows as $row) {
            // 逐单带条件更新，避免「查询后用户刚好支付」被误关
            $affected = Db::name('orders')
                ->where('id', (int) $row['id'])
                ->where('pay_status', 0)
                ->where('status', 1)
                ->where('push_status', 0)
                ->update([
                    'status'        => 4,
                    'reject_reason' => '支付超时未支付，系统自动关闭',
                    'updated_at'    => date('Y-m-d H:i:s'),
                ]);
            if ($affected === 0) {
                continue;
            }
            OrderService::addEvent((int) $row['id'], 'order_close', '支付超时，系统自动关闭订单', [
                'minutes' => $minutes,
            ], 'system');
            $closed++;
        }

        $output->writeln(sprintf(
            '%s 已关闭 %d 笔超时未支付订单（窗口 %d 分钟）',
            date('Y-m-d H:i:s'),
            $closed,
            $minutes
        ));
    }
}
