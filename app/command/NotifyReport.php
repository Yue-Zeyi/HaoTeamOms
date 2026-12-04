<?php
declare(strict_types=1);

namespace app\command;

use app\service\notify\Manager;
use app\service\notify\NotifyService;
use app\service\OrderService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

/**
 * 经营日报（crontab 每天 9:00：php think notify:report）
 *
 * 统计口径与数据概览的「本月」一致：
 *   已激活必须同时满足 ship_status >= 2（否则会出现「激活 > 发货」的脏数据）
 *
 * 为什么要独立统计而不复用 Stats 控制器：
 * 那个方法是为页面服务的 private 方法，含大量展示逻辑；
 * 报表只需要 9 个数字，单独查更清晰、也不受页面改动影响。
 */
class NotifyReport extends Command
{
    protected function configure(): void
    {
        $this->setName('notify:report')
            ->addOption('date', null, Option::VALUE_OPTIONAL, '统计日期 YYYY-MM-DD，默认昨天', '')
            ->addOption('type', null, Option::VALUE_OPTIONAL, '兼容旧版参数，忽略', 'daily')
            ->setDescription('生成经营日报并推送');
    }

    protected function execute(Input $input, Output $output): void
    {
        if (!Manager::enabled()) {
            $output->writeln(date('Y-m-d H:i:s') . ' 通知功能未启用，跳过');
            return;
        }

        $date = (string) $input->getOption('date');
        if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d', strtotime('-1 day'));
        }

        $start = $date . ' 00:00:00';
        $end   = $date . ' 23:59:59';

        $stats = $this->collect($start, $end);

        NotifyService::dailyReport($stats, $date);

        $output->writeln(sprintf(
            '%s 日报已生成：%s 订单 %d / 收款 ¥%s',
            date('Y-m-d H:i:s'),
            $date,
            $stats['created'],
            $stats['pay_amount']
        ));
    }

    /** 统计某天的经营数据 */
    private function collect(string $start, string $end): array
    {
        $q = fn() => Db::name('orders')->where('created_at', '>=', $start)->where('created_at', '<=', $end);

        $created = (int) $q()->count();
        $paid    = (int) $q()->where('pay_status', 1)->count();
        $upstreamPaid = (int) $q()->whereNotNull('channel_id')->where('pay_status', 1)->count();
        $pushed  = (int) $q()->whereNotNull('channel_id')->where('push_status', 1)->count();
        $shipped = (int) $q()->where('ship_status', '>=', 2)->count();
        // 已激活 = 已发货且已激活（与漏斗口径一致）
        $active  = (int) $q()->where('ship_status', '>=', 2)->where('active_status', 2)->count();

        $payAmount  = round((float) $q()->where('pay_status', 1)->sum('pay_amount'), 2);
        $commission = round((float) $q()
            ->where('pay_status', 1)
            ->whereNotIn('status', OrderService::COMMISSION_EXCLUDE_STATUS)
            ->sum('commission'), 2);

        // 待推送只看有渠道的已支付订单：设备/纯本地订单没有上游，不能挂账
        $pending     = (int) Db::name('orders')->whereNotNull('channel_id')->where('status', 1)->count();
        $pushFailed  = (int) $q()->whereNotNull('channel_id')->where('push_status', 2)->count();

        return [
            'date'        => '',
            'created'     => $created,
            'paid'        => $paid,
            'pushed'      => $pushed,
            'shipped'     => $shipped,
            'active'      => $active,
            'pay_amount'  => number_format($payAmount, 2, '.', ''),
            'commission'  => number_format($commission, 2, '.', ''),
            'pending'     => $pending,
            'push_failed' => $pushFailed,
            'pay_rate'    => $created > 0 ? round($paid / $created * 100, 1) . '%' : '-',
            'push_rate'   => $upstreamPaid > 0 ? round($pushed / $upstreamPaid * 100, 1) . '%' : '-',
        ];
    }
}
