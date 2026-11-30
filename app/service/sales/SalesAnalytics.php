<?php
declare(strict_types=1);

namespace app\service\sales;

use app\service\OrderService;
use app\service\VisitStat;
use think\facade\Db;

/**
 * 销售渠道投放分析
 *
 * 访问数据来自 visit_daily_stats 的 channel 维度；
 * 订单数据按 orders.promo_channel_id 归因。
 */
final class SalesAnalytics
{
    public static function report(array $channel, string $start = '', string $end = ''): array
    {
        [$start, $end] = VisitStat::range($start, $end);
        $id = (int) $channel['id'];

        $visit = VisitStat::summary('channel', $id, $start, $end);
        $visitTrend = VisitStat::trend('channel', $id, $start, $end);

        $orderSummary = self::orderSummary($id, $start, $end);
        $orderTrendRows = Db::name('orders')
            ->where('promo_channel_id', $id)
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->field(
                'DATE(created_at) AS date, COUNT(*) AS orders,'
                . ' SUM(CASE WHEN pay_status = 1 THEN 1 ELSE 0 END) AS paid,'
                . ' SUM(CASE WHEN pay_status = 1 THEN pay_amount ELSE 0 END) AS pay_amount,'
                . ' ' . OrderService::commissionSumSql() . ' AS commission'
            )
            ->group('date')
            ->order('date', 'asc')
            ->select()->toArray();

        $orderByDate = [];
        foreach ($orderTrendRows as $row) {
            $orderByDate[(string) $row['date']] = $row;
        }
        $trend = [];
        foreach ($visitTrend as $row) {
            $date = (string) $row['date'];
            $o = $orderByDate[$date] ?? [];
            $trend[] = [
                'date' => $date,
                'home_pv' => (int) ($row['home_pv'] ?? 0),
                'product_pv' => (int) ($row['product_pv'] ?? 0),
                'order_pv' => (int) ($row['order_pv'] ?? 0),
                'pay_pv' => (int) ($row['pay_pv'] ?? 0),
                'result_pv' => (int) ($row['result_pv'] ?? 0),
                'orders' => (int) ($o['orders'] ?? 0),
                'paid' => (int) ($o['paid'] ?? 0),
                'pay_amount' => round((float) ($o['pay_amount'] ?? 0), 2),
                'commission' => round((float) ($o['commission'] ?? 0), 2),
            ];
        }

        $productRows = Db::name('orders')
            ->where('promo_channel_id', $id)
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->field(
                'product_id, COUNT(*) AS orders,'
                . ' SUM(CASE WHEN pay_status = 1 THEN 1 ELSE 0 END) AS paid,'
                . ' SUM(CASE WHEN pay_status = 1 THEN pay_amount ELSE 0 END) AS pay_amount,'
                . ' ' . OrderService::commissionSumSql() . ' AS commission,'
                . ' MAX(product_snapshot) AS snapshot'
            )
            ->group('product_id')
            ->order('orders', 'desc')
            ->limit(10)
            ->select()->toArray();
        $productIds = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r['product_id'] ?? 0),
            $productRows
        ))));
        $productTitles = $productIds
            ? Db::name('products')->whereIn('id', $productIds)->column('title', 'id')
            : [];
        $products = [];
        foreach ($productRows as $row) {
            $snapshot = is_string($row['snapshot'] ?? null)
                ? (json_decode((string) $row['snapshot'], true) ?: [])
                : (is_array($row['snapshot'] ?? null) ? $row['snapshot'] : []);
            $pid = (int) ($row['product_id'] ?? 0);
            $products[] = [
                'product_id' => $pid,
                'title' => (string) ($snapshot['title'] ?? $productTitles[$pid] ?? ('产品 #' . $pid)),
                'orders' => (int) ($row['orders'] ?? 0),
                'paid' => (int) ($row['paid'] ?? 0),
                'pay_amount' => round((float) ($row['pay_amount'] ?? 0), 2),
                'commission' => round((float) ($row['commission'] ?? 0), 2),
            ];
        }

        $productPv = (int) ($visit['product_pv'] ?? 0);
        $orderPv = (int) ($visit['order_pv'] ?? 0);
        $resultPv = (int) ($visit['result_pv'] ?? 0);
        $totalVisits = (int) ($visit['home_pv'] ?? 0) + $productPv + $orderPv
            + (int) ($visit['pay_pv'] ?? 0) + $resultPv;

        return [
            'channel' => [
                'id' => $id,
                'name' => (string) ($channel['name'] ?? ''),
                'code' => (string) ($channel['code'] ?? ''),
                'platform' => (string) ($channel['platform'] ?? ''),
                'owner_name' => (string) ($channel['owner_name'] ?? ''),
                'status' => (int) ($channel['status'] ?? 0),
            ],
            'range' => ['start' => $start, 'end' => $end],
            'visit' => $visit + ['total_visits' => $totalVisits],
            'orders' => $orderSummary,
            'conversion' => [
                // 访问漏斗按「页面跳转次数 / 上一级访问次数」计算，均为访问口径
                'browse_rate' => self::rate((int) ($visit['home_to_product'] ?? 0), (int) ($visit['home_pv'] ?? 0)),
                'product_to_order_page' => self::rate((int) ($visit['product_to_order'] ?? 0), $productPv),
                'order_page_result' => self::rate($resultPv, $orderPv),
                // 订单漏斗按订单状态计算
                'order_pay_rate' => self::rate((int) $orderSummary['paid'], (int) $orderSummary['orders']),
                'order_ship_rate' => self::rate((int) $orderSummary['shipped'], (int) $orderSummary['orders']),
                'order_active_rate' => self::rate((int) $orderSummary['active'], (int) $orderSummary['shipped']),
            ],
            'trend' => $trend,
            'products' => $products,
        ];
    }

    private static function orderSummary(int $channelId, string $start, string $end): array
    {
        $row = Db::name('orders')
            ->where('promo_channel_id', $channelId)
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->field(
                'COUNT(*) AS orders,'
                . ' SUM(CASE WHEN pay_status = 1 THEN 1 ELSE 0 END) AS paid,'
                . ' SUM(CASE WHEN pay_status = 1 THEN pay_amount ELSE 0 END) AS pay_amount,'
                . ' ' . OrderService::commissionSumSql() . ' AS commission,'
                . ' SUM(CASE WHEN push_status = 1 THEN 1 ELSE 0 END) AS pushed,'
                . ' SUM(CASE WHEN ship_status >= 2 THEN 1 ELSE 0 END) AS shipped,'
                . ' SUM(CASE WHEN ship_status >= 2 AND active_status = 2 THEN 1 ELSE 0 END) AS active,'
                . ' SUM(CASE WHEN status = 4 THEN 1 ELSE 0 END) AS failed,'
                . ' SUM(CASE WHEN status = 5 THEN 1 ELSE 0 END) AS critical,'
                . ' COUNT(DISTINCT receiver_phone) AS customers'
            )
            ->find() ?: [];

        return [
            'orders' => (int) ($row['orders'] ?? 0),
            'paid' => (int) ($row['paid'] ?? 0),
            'pay_amount' => round((float) ($row['pay_amount'] ?? 0), 2),
            'commission' => round((float) ($row['commission'] ?? 0), 2),
            'pushed' => (int) ($row['pushed'] ?? 0),
            'shipped' => (int) ($row['shipped'] ?? 0),
            'active' => (int) ($row['active'] ?? 0),
            'failed' => (int) ($row['failed'] ?? 0),
            'critical' => (int) ($row['critical'] ?? 0),
            'customers' => (int) ($row['customers'] ?? 0),
        ];
    }

    private static function rate(int $value, int $base): float
    {
        // 转化率统一封顶 100%，避免归因缺失/访问埋点不完整时出现 2000% 这类异常值
        return $base > 0 ? min(100.0, round($value / $base * 100, 1)) : 0.0;
    }
}
