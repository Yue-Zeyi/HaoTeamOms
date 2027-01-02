<?php
declare(strict_types=1);

namespace app\command;

use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\product\ProductSyncService;
use app\service\system\CronHeartbeat;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 上游商品目录同步任务创建入口（定时/手动）
 *
 * 每天 04:00 由 schedule:run 调用，为所有启用的、有商品列表能力的渠道账户创建同步任务；
 * 任务由 product:sync-run 每分钟分片续跑，避免号码之家等限频上游长时间阻塞调度。
 *
 * 单个渠道的自动上架/恢复上架开关在「对接渠道」中配置：
 *   channels.auto_publish 自动上架（新商品自动导入并上架）
 *   channels.auto_restore 恢复上架（仅恢复系统自动下架的商品，需自动上架开启）
 * 自动下架对账始终执行，不受这两个开关影响。
 *
 * 手动排障：
 *   php think product:sync --channel=5            为该渠道创建定时完整同步任务
 *   php think product:sync --channel=5 --offline  只同步下架（等同后台「同步下架」按钮）
 *   php think product:sync --dry-run               预览符合条件的渠道
 */
class ProductSync extends Command
{
    protected function configure(): void
    {
        $this->setName('product:sync')
            ->addOption('channel', null, Option::VALUE_OPTIONAL, '只处理指定渠道账户 ID', 0)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只列出渠道，不创建任务')
            ->addOption('offline', null, Option::VALUE_NONE, '只执行同步下架（不自动导入/上架/恢复）')
            ->setDescription('创建上游商品目录同步任务（定时/手动；由 product:sync-run 续跑）');
    }

    protected function execute(Input $input, Output $output): void
    {
        $onlyChannel = (int) $input->getOption('channel');
        $dryRun = (bool) $input->getOption('dry-run');
        $offline = (bool) $input->getOption('offline');

        $query = Db::name('channels')->where('status', 1)->order('id', 'asc');
        if ($onlyChannel > 0) {
            $query->where('id', $onlyChannel);
        }
        $channels = $query->field('id, code, name, status, credentials, auto_publish, auto_restore')->select()->toArray();

        if ($dryRun) {
            $output->writeln(date('Y-m-d H:i:s') . ' 商品同步渠道预览（dry-run，不创建任务）：');
            foreach ($channels as $ch) {
                $channelId = (int) $ch['id'];
                $label = "#{$channelId} {$ch['name']}（{$ch['code']}）";
                if (!ChannelManager::capable($channelId, ChannelInterface::CAP_CATALOG)) {
                    $output->writeln("  {$label} 跳过：无商品列表接口");
                    continue;
                }
                $output->writeln(sprintf(
                    '  %s 自动上架=%s 恢复上架=%s%s',
                    $label,
                    (int) ($ch['auto_publish'] ?? 0) === 1 ? '开' : '关',
                    (int) ($ch['auto_restore'] ?? 0) === 1 ? '开' : '关',
                    $offline ? '（仅同步下架）' : ''
                ));
            }
            return;
        }

        if ($offline) {
            $created = [];
            $skipped = [];
            foreach ($channels as $ch) {
                $channelId = (int) $ch['id'];
                if (!ChannelManager::capable($channelId, ChannelInterface::CAP_CATALOG)) {
                    $skipped[] = "#{$channelId} {$ch['name']}：无商品列表接口";
                    continue;
                }
                try {
                    $task = ProductSyncService::createTask($channelId, 'manual_offline', $ch, 0);
                    $created[] = "#{$channelId} {$ch['name']} → 任务 #{$task['id']}";
                } catch (\Throwable $e) {
                    $skipped[] = "#{$channelId} {$ch['name']}：{$e->getMessage()}";
                }
            }
            foreach ($created as $line) {
                $output->writeln(date('Y-m-d H:i:s') . ' 已创建同步下架任务：' . $line);
            }
            foreach ($skipped as $line) {
                $output->writeln(date('Y-m-d H:i:s') . ' 跳过：' . $line);
            }
            return;
        }

        $result = ProductSyncService::enqueueAutoTasks($onlyChannel);
        $createdCount = 0;
        foreach ($result['created'] as $task) {
            $createdCount++;
            $output->writeln(sprintf(
                '%s 已创建同步任务：渠道 #%d %s → 任务 #%d（%s，自动上架=%s，恢复上架=%s）',
                date('Y-m-d H:i:s'),
                (int) $task['channel_id'],
                (string) (Db::name('channels')->where('id', (int) $task['channel_id'])->value('name') ?? ''),
                (int) $task['id'],
                (string) $task['trigger_type'],
                (int) $task['auto_publish'] === 1 ? '开' : '关',
                (int) $task['auto_restore'] === 1 ? '开' : '关'
            ));
        }
        foreach ($result['skipped'] as $s) {
            $output->writeln(sprintf(
                '%s 跳过渠道 #%d %s：%s',
                date('Y-m-d H:i:s'),
                (int) $s['channel_id'],
                (string) $s['name'],
                (string) $s['reason']
            ));
        }
        $output->writeln(sprintf('%s 商品同步任务创建完成：%d 个', date('Y-m-d H:i:s'), $createdCount));
        CronHeartbeat::touch('product:sync');
    }
}
