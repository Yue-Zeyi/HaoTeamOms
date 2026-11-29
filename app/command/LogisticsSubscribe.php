<?php
declare(strict_types=1);

namespace app\command;

use app\service\logistics\ExpressSubscribeService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 补订阅历史运单（手动执行）
 *
 * 新订单在填写/回调得到物流单号时会自动订阅；开启功能前就已有物流单号的历史订单
 * 不会被自动补订阅——因为订阅按运单号计费，一次性补几千单会产生不可控费用。
 *
 * 用法：
 *   php think logistics:subscribe --dry-run          # 只列出待补数量
 *   php think logistics:subscribe --limit=200        # 补 200 单
 *
 * 已订阅/已签收的运单不会重复提交；失败记录超过 10 分钟才会重试。
 */
class LogisticsSubscribe extends Command
{
    protected function configure(): void
    {
        $this->setName('logistics:subscribe')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只列出不执行')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多处理运单数', 200)
            ->setDescription('补订阅历史运单的物流轨迹（手动执行，按运单计费）');
    }

    protected function execute(Input $input, Output $output): void
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $limit  = min(1000, max(1, (int) $input->getOption('limit')));

        $cfg = ExpressSubscribeService::config();
        if (!$cfg['enabled']) {
            $output->writeln('<error>物流轨迹订阅未启用，请先在「系统设置 → API 接口」开启</error>');
            return;
        }

        try {
            // 一个单号只订阅一次：按 express_no 去重，取最早的一单做触发
            $rows = Db::name('orders')->alias('o')
                ->where('o.express_no', '<>', '')
                ->whereRaw(
                    'NOT EXISTS (SELECT 1 FROM logistics_subscriptions s WHERE s.express_no = o.express_no'
                    . ' AND (s.status <> 2 OR s.updated_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)))'
                )
                ->field('MAX(o.id) AS id, MAX(o.order_no) AS order_no, o.express_no')
                ->group('o.express_no')
                ->order('id', 'desc')
                ->limit($limit)
                ->select()
                ->toArray();
        } catch (\Throwable $e) {
            $output->writeln('<error>查询历史运单失败（是否未执行数据库更新脚本？）：' . $e->getMessage() . '</error>');
            return;
        }

        if ($rows === []) {
            $output->writeln(date('Y-m-d H:i:s') . ' 没有待补订阅的运单');
            return;
        }

        if ($dryRun) {
            $output->writeln(date('Y-m-d H:i:s') . ' 待补订阅 ' . count($rows) . ' 个运单（dry-run，未调用上游）');
            foreach ($rows as $r) {
                $output->writeln("  #{$r['id']} {$r['order_no']} / {$r['express_no']}");
            }
            return;
        }

        $ok = 0;
        $fail = 0;
        foreach ($rows as $r) {
            $res = ExpressSubscribeService::ensureForOrder((int) $r['id']);
            if (!empty($res['ok'])) {
                $ok++;
                $output->writeln("  ✓ {$r['express_no']} {$res['msg']}");
            } elseif (!empty($res['skipped'])) {
                $output->writeln("  - {$r['express_no']} 跳过：{$res['msg']}");
            } else {
                $fail++;
                $output->writeln("  ✗ {$r['express_no']} 失败：{$res['msg']}");
            }
        }
        $output->writeln(sprintf(
            '%s 补订阅完成：成功 %d / 失败 %d / 总数 %d',
            date('Y-m-d H:i:s'),
            $ok,
            $fail,
            count($rows)
        ));
    }
}
