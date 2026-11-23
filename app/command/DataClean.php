<?php
declare(strict_types=1);

namespace app\command;

use app\service\Cleanup;
use app\service\CleanupConfig;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 数据清理（宝塔计划任务）
 *
 * 用法：
 *   php think data:clean                    按配置执行全部（受 auto_enabled 控制）
 *   php think data:clean --dry-run          只统计不删除
 *   php think data:clean --type=logs        只清日志
 *   php think data:clean --type=photo       只清照片
 *   php think data:clean --type=orphan      只清孤儿文件
 *   php think data:clean --force            忽略 auto_enabled 强制执行
 */
class DataClean extends Command
{
    protected function configure(): void
    {
        $this->setName('data:clean')
            ->addOption('dry-run', null, Option::VALUE_NONE, '只统计不删除')
            ->addOption('type', null, Option::VALUE_OPTIONAL, 'logs|photo|orphan|all', 'all')
            ->addOption('force', null, Option::VALUE_NONE, '忽略 auto_enabled 强制执行')
            ->setDescription('数据清理：日志 / 材料照片 / 孤儿文件');
    }

    protected function execute(Input $input, Output $output): void
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $scope  = (string) $input->getOption('type');
        $force  = (bool) $input->getOption('force');

        if (!in_array($scope, ['all', 'logs', 'photo', 'orphan'], true)) {
            $output->writeln('<error>--type 只能是 logs / photo / orphan / all</error>');
            return;
        }

        $cfg = CleanupConfig::get();

        // auto_enabled 关闭时，定时任务只做预览（防止误配后半夜把数据删了）
        // --force 或 --dry-run 可绕过
        if (!$dryRun && !$force && empty($cfg['auto_enabled'])) {
            $output->writeln(date('Y-m-d H:i:s') . ' 自动清理未启用（系统设置 → 数据清理），本次仅预览');
            $dryRun = true;
        }

        $result = Cleanup::run('system', $dryRun, 2, $scope);

        $output->writeln(sprintf(
            '%s 数据清理[%s]：%s %d 条%s，失败 %d，耗时 %dms%s',
            date('Y-m-d H:i:s'),
            $scope,
            $dryRun ? '可清理' : '已删除',
            $result['deleted'],
            $result['freed_bytes'] > 0 ? '，释放 ' . $this->fmtSize($result['freed_bytes']) : '',
            $result['failed'],
            $result['cost_ms'],
            $dryRun ? '（dry-run，未真正删除）' : ''
        ));

        // 各类型明细
        foreach ($result['details'] as $k => $v) {
            if ($v === 0 || $v === '0') continue;
            $output->writeln("  - {$k}: " . (is_int($v) ? "{$v} 条" : $v));
        }
        foreach ($result['skipped'] as $k => $reason) {
            $output->writeln("  - {$k}: 跳过（{$reason}）");
        }
    }

    private function fmtSize(int $b): string
    {
        if ($b < 1024) return $b . ' B';
        if ($b < 1048576) return round($b / 1024, 1) . ' KB';
        return round($b / 1048576, 2) . ' MB';
    }
}
