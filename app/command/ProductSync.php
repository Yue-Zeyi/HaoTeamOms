<?php
declare(strict_types=1);

namespace app\command;

use app\service\AuditLog;
use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\http\ChannelHttpException;
use app\service\system\CronHeartbeat;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 上游商品状态同步（无商品下架回调的渠道）
 *
 * 背景：只有卡业联盟提供商品上下架回调；172/广梦/号易/极团/敢探号没有。
 * 这些渠道需要定时主动查上游在售商品编码，本地有、上游没有的商品 → 同步下架。
 *
 * 安全策略：
 *   1. 只处理「本地已上架 + 属于该渠道账户」的商品
 *   2. 上游返回空列表时默认跳过（防止接口异常把整店商品误下架），需 --allow-empty 才继续
 *   3. 只下架，不自动上架（与商品回调策略一致：人工上架，避免运营主动下架被悄悄恢复）
 *   4. 支持 --dry-run 预览
 *
 * crontab 建议（每天凌晨 4 点）：
 *   php think product:sync >> runtime/product_sync.log 2>&1
 */
class ProductSync extends Command
{
    protected function configure(): void
    {
        $this->setName('product:sync')
            ->addOption('channel', null, Option::VALUE_OPTIONAL, '只同步指定渠道账户 ID', 0)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只列出不执行')
            ->addOption('allow-empty', null, Option::VALUE_NONE, '上游返回空列表时仍继续（危险，不建议）')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '每个渠道单次最多检查条数', 500)
            ->setDescription('主动查询上游在售商品，把已下架商品同步为本地下架');
    }

    protected function execute(Input $input, Output $output): void
    {
        $onlyChannel = (int) $input->getOption('channel');
        $dryRun      = (bool) $input->getOption('dry-run');
        $allowEmpty  = (bool) $input->getOption('allow-empty');
        $limit       = max(1, (int) $input->getOption('limit'));
        $query = Db::name('channels')->where('status', 1);
        if ($onlyChannel > 0) {
            $query->where('id', $onlyChannel);
        }
        $channels = $query->field('id, code, name')->select()->toArray();

        if ($channels === []) {
            $output->writeln(date('Y-m-d H:i:s') . ' 没有启用的渠道账户');
            return;
        }

        $totalDown = 0;
        foreach ($channels as $channelRow) {
            $channelId = (int) $channelRow['id'];
            $label     = "#{$channelId} {$channelRow['name']}（{$channelRow['code']}）";

            if (!ChannelManager::capable($channelId, ChannelInterface::CAP_PRODUCT_SYNC)) {
                if ($onlyChannel > 0) {
                    $output->writeln("{$label} 不支持商品状态同步");
                }
                continue;
            }

            try {
                $channel = ChannelManager::makeById($channelId);
                $onSaleCodes = $channel->productCodesOnSale();
            } catch (ChannelHttpException $e) {
                $output->writeln("<error>{$label} 查询上游失败：{$e->getMessage()}</error>");
                continue;
            } catch (\Throwable $e) {
                $output->writeln("<error>{$label} 同步异常：{$e->getMessage()}</error>");
                continue;
            }

            if ($onSaleCodes === [] && !$allowEmpty) {
                $output->writeln("<error>{$label} 上游返回空列表，已跳过（防止误下架；确认无误可加 --allow-empty）</error>");
                continue;
            }

            $onSale = array_fill_keys($onSaleCodes, true);
            $down   = [];
            $checked = 0;
            $lastId = 0;
            $batchSize = max(1, min(1000, $limit));
            // 按主键游标分批遍历全部已上架产品，避免 limit=500 时后面的产品永远漏检
            while (true) {
                $products = Db::name('products')
                    ->where('channel_id', $channelId)
                    ->where('source_type', 2)
                    ->where('status', 1)
                    ->where('id', '>', $lastId)
                    ->field('id, title, channel_product_code')
                    ->order('id', 'asc')
                    ->limit($batchSize)
                    ->select()
                    ->toArray();
                if ($products === []) {
                    break;
                }
                $lastId = (int) end($products)['id'];
                $checked += count($products);
                foreach ($products as $product) {
                    $code = (string) $product['channel_product_code'];
                    if ($code === '' || isset($onSale[$code])) {
                        continue;
                    }
                    $down[] = $product;
                }
                if (count($products) < $batchSize) {
                    break;
                }
            }

            if ($checked === 0) {
                $output->writeln("{$label} 没有已上架的上游产品");
                continue;
            }
            if ($down === []) {
                $output->writeln("{$label} 无需同步（检查 {$checked} 个产品）");
                continue;
            }

            if ($dryRun) {
                $output->writeln("{$label} 待下架 " . count($down) . ' 个（dry-run）');
                foreach ($down as $product) {
                    $output->writeln("  #{$product['id']} {$product['title']}（{$product['channel_product_code']}）");
                }
                continue;
            }

            $downCodes = [];
            $now = date('Y-m-d H:i:s');
            foreach ($down as $product) {
                $affected = Db::name('products')
                    ->where('id', (int) $product['id'])
                    ->where('status', 1)
                    ->update(['status' => 2, 'updated_at' => $now]);
                if (!$affected) {
                    continue;
                }
                try { \app\service\openapi\CallbackService::enqueueProduct((int) $product['id']); } catch (\Throwable) {}
                $downCodes[] = (string) $product['channel_product_code'];
                $totalDown++;

                $output->writeln("  #{$product['id']} {$product['title']} → 已下架");
            }

            if ($downCodes !== []) {
                AuditLog::system('product.sync', '同步上游商品下架', [
                    'channel_id' => $channelId,
                    'channel'    => $channelRow['name'],
                    'count'      => count($downCodes),
                    'codes'      => $downCodes,
                ], ['category' => 'product', 'target_type' => 'channel', 'target_id' => $channelId]);
            }

            $output->writeln("{$label} 同步完成：下架 " . count($downCodes) . ' 个');
        }

        if (!$dryRun) {
            CronHeartbeat::touch('product:sync');
        }
        $output->writeln(sprintf('%s 商品状态同步结束：共下架 %d 个%s',
            date('Y-m-d H:i:s'), $totalDown, $dryRun ? '（dry-run，未执行）' : ''));
    }
}
