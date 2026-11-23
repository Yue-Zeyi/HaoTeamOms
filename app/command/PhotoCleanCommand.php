<?php
declare(strict_types=1);

namespace app\command;

use app\service\PhotoCleanup;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 材料照片清理（crontab 每日）
 *
 * 前置条件：settings.photo_cleanup.enabled = true（后台默认关闭）
 * 未启用时只输出提示并退出，不会删任何文件。
 *
 * 用法：
 *   php think photo:clean               按配置执行
 *   php think photo:clean --dry-run   只统计不删除
 *   php think photo:clean --days=30     临时覆盖保留天数
 */
class PhotoCleanCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('photo:clean')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只统计不删除')
            ->addOption('days', null, Option::VALUE_OPTIONAL, '覆写保留天数')
            ->setDescription('清理终态订单过期的材料照片');
    }

    protected function execute(Input $input, Output $output): void
    {
        $policy = PhotoCleanup::config();
        $dryRun = (bool) $input->getOption('dry-run');

        // --days 临时覆盖（只影响本次，不改配置）
        if ($input->getOption('days') !== null) {
            $policy['retain_days'] = max(1, (int) $input->getOption('days'));
        }

        if (!$dryRun && empty($policy['enabled'])) {
            $output->writeln(date('Y-m-d H:i:s') . ' 照片清理未启用（系统设置 → 存储/清理 中开启），本次跳过');
            return;
        }

        $result = PhotoCleanup::run('system', $dryRun, 2);

        $output->writeln(sprintf(
            '%s 照片清理完成：扫描 %d，%s %d，释放 %s，失败 %d，耗时 %dms%s',
            date('Y-m-d H:i:s'),
            $result['scanned'],
            $dryRun ? '可清理' : '已删除',
            $result['deleted'],
            $this->fmtSize($result['freed_bytes']),
            $result['failed'],
            $result['cost_ms'],
            $dryRun ? '（dry-run，未真正删除）' : ''
        ));
    }

    private function fmtSize(int $b): string
    {
        if ($b < 1024) return $b . ' B';
        if ($b < 1048576) return round($b / 1024, 1) . ' KB';
        return round($b / 1048576, 2) . ' MB';
    }
}
