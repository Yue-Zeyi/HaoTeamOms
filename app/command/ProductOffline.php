<?php
declare(strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use app\service\system\CronHeartbeat;

/**
 * 定时下架（建议 crontab 每分钟：php think product:offline）
 *
 * 扫描 products.take_down_time <= 当前时间 且仍处于上架状态（status=1）的产品，
 * 自动改为下架（status=2）并清空 take_down_time。
 *
 * 为什么清空 take_down_time：下架动作只该发生一次。
 * 如果不清空，每次扫描都会重复命中这条产品（虽然 status 已经不是 1 了，
 * 但保留一个过去的时间会让「定时下架=已设置」的筛选产生误导）。
 */
class ProductOffline extends Command
{
    protected function configure(): void
    {
        $this->setName('product:offline')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只列出不执行')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次最多处理条数', 200)
            ->setDescription('定时下架：把到期的上架产品自动改为下架');
    }

    protected function execute(Input $input, Output $output): void
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $limit  = max(1, (int) $input->getOption('limit'));
        $now    = date('Y-m-d H:i:s');
        if (!$dryRun) {
            CronHeartbeat::touch('product:offline');
        }

        $rows = Db::name('products')
            ->where('status', 1)
            ->whereNotNull('take_down_time')
            ->where('take_down_time', '<=', $now)
            ->field('id,title,take_down_time')
            ->limit($limit)
            ->select()
            ->toArray();

        if ($rows === []) {
            $output->writeln(date('Y-m-d H:i:s') . ' 无到期待下架产品');
            return;
        }

        if ($dryRun) {
            $output->writeln(date('Y-m-d H:i:s') . " 待下架 " . count($rows) . ' 条（dry-run）');
            foreach ($rows as $r) {
                $output->writeln("  #{$r['id']} {$r['title']}（定时 {$r['take_down_time']}）");
            }
            return;
        }

        $ids = array_column($rows, 'id');
        $n = 0;
        try {
            // 只改 status=1 的，避免与人工操作竞争（并发时不会把人工下架的又改一遍）
            $n = Db::name('products')
                ->whereIn('id', $ids)
                ->where('status', 1)
                ->update([
                    'status'         => 2,
                    'auto_down'      => 0,
                    'take_down_time' => null,
                    'updated_at'     => $now,
                ]);
        } catch (\Throwable $e) {
            $output->writeln('<error>' . date('Y-m-d H:i:s') . ' 定时下架失败：' . $e->getMessage() . '</error>');
            return;
        }

        foreach ($rows as $r) {
            try { \app\service\openapi\CallbackService::enqueueProduct((int) $r['id']); } catch (\Throwable) {}
        }
        $output->writeln(sprintf('%s 定时下架完成：%d 条', date('Y-m-d H:i:s'), $n));
        foreach ($rows as $r) {
            $output->writeln("  #{$r['id']} {$r['title']}");
        }
    }
}
