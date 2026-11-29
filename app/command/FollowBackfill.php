<?php
declare(strict_types=1);

namespace app\command;

use app\service\follow\FollowEngine;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 历史在途订单补建跟进实例（手动执行，默认 dry-run）
 *
 *   php think follow:backfill --flow=1 --dry-run
 *   php think follow:backfill --flow=1 --limit=200
 */
class FollowBackfill extends Command
{
    protected function configure(): void
    {
        $this->setName('follow:backfill')
            ->addOption('flow', null, Option::VALUE_OPTIONAL, '只处理绑定该流程的产品', 0)
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多处理订单数', 200)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只列出不执行')
            ->setDescription('历史在途订单补建跟进流程实例');
    }

    protected function execute(Input $input, Output $output): void
    {
        $flowId = (int) $input->getOption('flow');
        $limit = max(1, (int) $input->getOption('limit'));
        $dryRun = (bool) $input->getOption('dry-run');

        $query = Db::name('orders')->alias('o')
            ->join('products p', 'p.id = o.product_id')
            ->whereIn('o.status', [1, 2, 5])
            ->where('p.follow_flow_id', '>', 0)
            ->whereRaw('NOT EXISTS (SELECT 1 FROM order_follow_instances i WHERE i.order_id = o.id AND i.flow_id = p.follow_flow_id)');
        if ($flowId > 0) {
            $query->where('p.follow_flow_id', $flowId);
        }
        $rows = $query->field('o.id,o.order_no,p.follow_flow_id')->order('o.id', 'desc')->limit($limit)->select()->toArray();
        if ($rows === []) {
            $output->writeln(date('Y-m-d H:i:s') . ' 没有待补建实例的订单');
            return;
        }
        if ($dryRun) {
            $output->writeln(date('Y-m-d H:i:s') . ' 待补建 ' . count($rows) . ' 单（dry-run）');
            foreach ($rows as $row) {
                $output->writeln("  #{$row['id']} {$row['order_no']} flow={$row['follow_flow_id']}");
            }
            return;
        }

        $ok = 0;
        $fail = 0;
        foreach ($rows as $row) {
            $res = FollowEngine::startForOrder((int) $row['id'], (int) $row['follow_flow_id'], null, 'system');
            if (!empty($res['ok'])) {
                $ok++;
                $output->writeln("  ✓ {$row['order_no']} {$res['msg']}");
            } else {
                $fail++;
                $output->writeln("  ✗ {$row['order_no']} {$res['msg']}");
            }
        }
        $output->writeln(sprintf('%s 补建完成：成功 %d / 失败 %d / 总数 %d', date('Y-m-d H:i:s'), $ok, $fail, count($rows)));
    }
}
