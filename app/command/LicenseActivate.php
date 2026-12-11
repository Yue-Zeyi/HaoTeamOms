<?php
declare(strict_types=1);

namespace app\command;

use app\service\License;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 授权激活（安装完成后补激活 / 换域名后重新激活）
 *
 *   php think license:activate --no=HT-XXXX-XXXX-XXXX-XXXX --domain=oms.example.com
 */
class LicenseActivate extends Command
{
    protected function configure(): void
    {
        $this->setName('license:activate')
            ->addOption('no', null, Option::VALUE_REQUIRED, '授权编号')
            ->addOption('domain', null, Option::VALUE_OPTIONAL, '授权域名（默认取 .env 的 LICENSE.DOMAIN 或当前主机名）', '')
            ->addOption('center', null, Option::VALUE_OPTIONAL, '授权中心地址（默认 .env 或 https://omslicense.haokajituan.com）', '')
            ->setDescription('向授权中心激活并写入本地授权文件');
    }

    protected function execute(Input $input, Output $output): void
    {
        $no = strtoupper(trim((string) $input->getOption('no')));
        $domain = trim((string) $input->getOption('domain'));
        $center = trim((string) $input->getOption('center'));
        if ($domain === '') {
            $domain = License::configuredDomain();
        }
        if ($domain === '') {
            $domain = License::currentDomain();
        }
        if ($no === '' || $domain === '') {
            $output->writeln('<error>用法：php think license:activate --no=HT-... [--domain=oms.example.com]</error>');
            return;
        }

        $result = License::activate($no, $domain, 8, $center !== '' ? $center : null);
        if (!$result['ok']) {
            $output->writeln('<error>激活失败：' . $result['msg'] . '</error>');
            return;
        }
        $payload = $result['payload'] ?? [];
        $output->writeln('激活成功：' . $no . ' · ' . (string) ($payload['domain'] ?? $domain)
            . ' · 到期 ' . (string) ($payload['expires_at'] ?? ''));
        $output->writeln('已写入 .env 与 ' . License::licenseFile());
    }
}
