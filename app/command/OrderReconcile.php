<?php
declare(strict_types=1);

namespace app\command;

use app\service\OrderService;
use app\service\channel\ChannelManager;
use app\service\http\ChannelHttpException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 订单对账任务（crontab 每 10 分钟：php think order:reconcile）
 * 兜底上游回调丢失：对已推送且状态长时间未更新的订单批量 selectOrder 修正
 */
class OrderReconcile extends Command
{
    protected function configure(): void
    {
        $this->setName('order:reconcile')
            ->addOption('minutes', null, Option::VALUE_OPTIONAL, '订单多久未更新才参与对账', 30)
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多对账订单数', 200)
            ->setDescription('上游订单对账：批量查单修正回调丢失的状态');
    }

    protected function execute(Input $input, Output $output): void
    {
        $minutes = max(5, (int) $input->getOption('minutes'));
        $limit   = max(1, (int) $input->getOption('limit'));
        $before  = date('Y-m-d H:i:s', time() - $minutes * 60);

        // 已推送成功、处于 处理中/已发货、且超时未更新的订单
        $orders = Db::name('orders')
            ->where('push_status', 1)
            ->whereIn('status', [2, 3])
            ->where('updated_at', '<=', $before)
            ->order('updated_at', 'asc')
            ->limit($limit)
            ->field('id, channel_id')
            ->select();

        if (empty($orders)) {
            $output->writeln(date('Y-m-d H:i:s') . ' 无需对账的订单');
            return;
        }

        // 按渠道分组，取各单最新 api_order_id
        $byChannel = [];
        foreach ($orders as $order) {
            $apiOrderId = Db::name('order_pushes')
                ->where('order_id', (int) $order['id'])
                ->order('id', 'desc')
                ->value('api_order_id');
            if ($apiOrderId) {
                $byChannel[(int) $order['channel_id']][(int) $order['id']] = (string) $apiOrderId;
            }
        }

        $checked = 0;
        $updated = 0;
        foreach ($byChannel as $channelId => $apiOrderIds) {
            try {
                $channel = ChannelManager::makeById($channelId);
            } catch (\InvalidArgumentException $e) {
                $output->writeln("渠道 #{$channelId} 跳过: {$e->getMessage()}");
                continue;
            }
            foreach (array_chunk($apiOrderIds, 50, true) as $chunk) { // 上游单次最多 50
                try {
                    $results = $channel->queryOrders(array_values($chunk));
                } catch (ChannelHttpException $e) {
                    $output->writeln("渠道 #{$channelId} 查单失败: {$e->getMessage()}");
                    continue;
                }
                foreach ($results as $apiOrderId => $normalized) {
                    $normalized['api_order_id'] = $apiOrderId;
                    if (OrderService::applyUpstreamState($normalized, 'reconcile')) {
                        $updated++;
                    }
                    $checked++;
                }
            }
        }

        $output->writeln(date('Y-m-d H:i:s') . " 对账完成：扫描 " . count($orders) . " 单，查询 {$checked}，更新 {$updated}");
    }
}
