<?php
declare(strict_types=1);

namespace app\command;

use app\service\License;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * 授权心跳（建议由 schedule:run 每天执行一次）
 *
 *   php think license:heartbeat
 *
 * 成功会刷新本地签名授权文件；到期/吊销/域名不符会在本地写入拦截状态；
 * 网络异常不改变现有状态（继续按本地签名文件判断）。
 */
class LicenseHeartbeat extends Command
{
    protected function configure(): void
    {
        $this->setName('license:heartbeat')->setDescription('向授权中心上报并刷新本地授权文件');
    }

    protected function execute(Input $input, Output $output): void
    {
        $status = License::status();
        if (License::licenseNo() === '') {
            $output->writeln('<error>未配置授权编号（.env 的 [LICENSE] CODE）</error>');
            return;
        }

        $result = License::heartbeat();
        if ($result['ok']) {
            $payload = $result['payload'] ?? [];
            $output->writeln('授权正常：' . License::licenseNo()
                . ' · ' . (string) ($payload['domain'] ?? '')
                . ' · 到期 ' . (string) ($payload['expires_at'] ?? ''));
            return;
        }

        if (!empty($result['offline'])) {
            $output->writeln('<comment>授权中心暂不可达，沿用本地授权文件：' . $status['message'] . '</comment>');
            return;
        }
        $output->writeln('<error>授权校验失败：' . $result['msg'] . '</error>');
    }
}
