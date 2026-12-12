<?php
declare(strict_types=1);

namespace app\command;

use app\service\wecom\ContactSync;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 企业微信客户同步
 *
 * php think wecom:sync-contacts [--admin=1] [--limit=100] [--dry-run]
 */
class WecomSyncContacts extends Command
{
    protected function configure(): void
    {
        $this->setName('wecom:sync-contacts')
            ->addOption('admin', null, Option::VALUE_OPTIONAL, '只同步指定账户 admin_id', 0)
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '每个员工最多同步客户数', 100)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只预览不写库')
            ->setDescription('按员工拉取企业微信外部联系人，补齐客户档案');
    }

    protected function execute(Input $input, Output $output): void
    {
        $onlyAdmin = (int) $input->getOption('admin');
        $limit = max(1, (int) $input->getOption('limit'));
        $dryRun = (bool) $input->getOption('dry-run');

        $r = ContactSync::run($onlyAdmin, $limit, $dryRun);
        $output->writeln(sprintf(
            '%s 账户 %d / 客户 %d / 新增 %d / 更新 %d / 失败 %d / 跳过 %d',
            date('Y-m-d H:i:s'),
            $r['admins'],
            $r['seen'],
            $r['created'],
            $r['updated'],
            $r['failed'],
            $r['skipped'] ?? 0
        ));
        foreach ($r['messages'] as $msg) {
            $output->writeln('  - ' . $msg);
        }
    }
}
