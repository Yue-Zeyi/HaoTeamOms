<?php
declare(strict_types=1);

namespace app\service\openapi;

use app\service\OrderService;
use DateTimeImmutable;
use RuntimeException;
use think\facade\Db;

/**
 * 单个开放 API 应用的数据分析
 *
 * 数据范围按 orders.open_api_client_id 归因，仅返回聚合数据与必要订单摘要，不返回客户 PII。
 */
final class OpenApiAnalytics
{
    public const MAX_DAYS = 366;

    public static function report(int $clientId, string $start = '', string $end = '', string $dimension = 'day'): array
    {
        $client = Db::name('open_api_clients')->where('id', $clientId)->find();
        if (!$client) {
            throw new RuntimeException('开放 API 应用不存在');
        }

        [$start, $end, $days] = self::range($start, $end);
        $dimension = $dimension === 'month' ? 'month' : 'day';
        if ($days > 90) {
            $dimension = 'month';
        }

        $prevEnd = date('Y-m-d', strtotime($start . ' -1 day'));
        $prevStart = date('Y-m-d', strtotime($prevEnd . ' -' . ($days - 1) . ' days'));

        $summary = self::summary($clientId, $start, $end);
        $previous = self::summary($clientId, $prevStart, $prevEnd);
        $lifetime = self::lifetime($clientId, $client);
        $trend = self::trend($clientId, $start, $end, $dimension);

        $channel = null;
        if (!empty($client['sales_channel_id'])) {
            $channel = Db::name('sales_channels')->where('id', (int) $client['sales_channel_id'])
                ->field('id,code,name,platform,status')->find();
        }

        $callbackRow = Db::name('open_api_callbacks')->where('client_id', $clientId)
            ->field(
                'SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) AS pending,'
                . ' SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS success,'
                . ' SUM(CASE WHEN status = 2 THEN 1 ELSE 0 END) AS failed'
            )->find() ?: [];

        $products = self::products($clientId, $start, $end);
        $endpoints = self::endpoints($clientId, $start, $end);
        $recentOrders = self::recentOrders($clientId, $start, $end);

        return [
            'client' => [
                'id'                   => (int) $client['id'],
                'name'                 => (string) $client['name'],
                'api_key'              => (string) ($client['api_key'] ?? ''),
                'api_enabled'          => (int) ($client['api_enabled'] ?? 0),
                'api_balance'          => number_format((float) ($client['api_balance'] ?? 0), 2, '.', ''),
                'scopes'               => OpenApiHelper::scopesOf($client),
                'rate_limit'           => (int) ($client['api_rate_limit'] ?? 120),
                'photo_mode'           => (string) ($client['api_photo_mode'] ?? 'transfer'),
                'order_callback_url'   => (string) ($client['api_order_callback_url'] ?? ''),
                'product_callback_url' => (string) ($client['api_product_callback_url'] ?? ''),
                'allowed_ips'          => (string) ($client['api_allowed_ips'] ?? ''),
                'api_last_used_at'     => (string) ($client['api_last_used_at'] ?? ''),
                'sales_channel_code'   => (string) ($channel['code'] ?? ''),
                'sales_channel_name'   => (string) ($channel['name'] ?? ''),
                'remark'               => (string) ($client['remark'] ?? ''),
            ],
            'range' => [
                'start'      => $start,
                'end'        => $end,
                'prev_start' => $prevStart,
                'prev_end'   => $prevEnd,
                'days'       => $days,
                'dimension'  => $dimension,
            ],
            'summary' => $summary,
            'previous' => $previous,
            'lifetime' => $lifetime,
            'growth' => [
                'orders'     => self::growth($summary['orders'], $previous['orders']),
                'paid'       => self::growth($summary['paid'], $previous['paid']),
                'pay_amount' => self::growth($summary['pay_amount'], $previous['pay_amount']),
                'commission' => self::growth($summary['commission'], $previous['commission']),
                'customers'  => self::growth($summary['customers'], $previous['customers']),
                'calls'      => self::growth($summary['calls'], $previous['calls']),
            ],
            'trend' => $trend,
            'funnel' => self::funnel($summary),
            'status_distribution' => [
                ['key' => 'pending', 'label' => '待处理', 'value' => $summary['pending']],
                ['key' => 'submitted', 'label' => '已提交', 'value' => $summary['submitted']],
                ['key' => 'completed', 'label' => '已完成', 'value' => $summary['completed']],
                ['key' => 'failed', 'label' => '订单失败', 'value' => $summary['failed']],
                ['key' => 'critical', 'label' => '异常', 'value' => $summary['critical']],
            ],
            'products' => $products,
            'endpoints' => $endpoints,
            'recent_orders' => $recentOrders,
            'callbacks' => [
                'pending' => (int) ($callbackRow['pending'] ?? 0),
                'success' => (int) ($callbackRow['success'] ?? 0),
                'failed'  => (int) ($callbackRow['failed'] ?? 0),
            ],
        ];
    }

    /** 区间订单 + 接口调用汇总 */
    private static function summary(int $clientId, string $start, string $end): array
    {
        $order = self::orderSummary($clientId, $start, $end);
        $call = self::callSummary($clientId, $start, $end);
        return $order + $call;
    }

    private static function orderSummary(int $clientId, ?string $start, ?string $end): array
    {
        $q = Db::name('orders')->where('open_api_client_id', $clientId);
        if ($start !== null && $end !== null) {
            $q->where('created_at', '>=', $start . ' 00:00:00')
                ->where('created_at', '<=', $end . ' 23:59:59');
        }
        $row = $q->field(
            'COUNT(*) AS orders,'
            . ' SUM(CASE WHEN pay_status = 1 THEN 1 ELSE 0 END) AS paid,'
            . ' SUM(CASE WHEN pay_status = 1 THEN pay_amount ELSE 0 END) AS pay_amount,'
            . ' ' . OrderService::commissionSumSql() . ' AS commission,'
            . ' SUM(CASE WHEN pay_status = 2 OR balance_refunded = 1 THEN 1 ELSE 0 END) AS refunded,'
            . ' SUM(CASE WHEN pay_status = 2 OR balance_refunded = 1 THEN pay_amount ELSE 0 END) AS refund_amount,'
            . ' SUM(CASE WHEN push_status = 1 THEN 1 ELSE 0 END) AS accepted,'
            . ' SUM(CASE WHEN ship_status >= 2 THEN 1 ELSE 0 END) AS shipped,'
            . ' SUM(CASE WHEN active_status = 2 THEN 1 ELSE 0 END) AS active,'
            . ' SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS pending,'
            . ' SUM(CASE WHEN status = 2 THEN 1 ELSE 0 END) AS submitted,'
            . ' SUM(CASE WHEN status = 3 THEN 1 ELSE 0 END) AS completed,'
            . ' SUM(CASE WHEN status = 4 THEN 1 ELSE 0 END) AS failed,'
            . ' SUM(CASE WHEN status = 5 THEN 1 ELSE 0 END) AS critical,'
            . ' COUNT(DISTINCT receiver_phone) AS customers'
        )->find() ?: [];

        $orders = (int) ($row['orders'] ?? 0);
        $paid = (int) ($row['paid'] ?? 0);
        $payAmount = (float) ($row['pay_amount'] ?? 0);
        $accepted = (int) ($row['accepted'] ?? 0);
        $shipped = (int) ($row['shipped'] ?? 0);
        $active = (int) ($row['active'] ?? 0);

        return [
            'orders'      => $orders,
            'paid'        => $paid,
            'paid_rate'   => self::rate($paid, $orders),
            'pay_amount'  => round($payAmount, 2),
            'avg_amount'  => $paid > 0 ? round($payAmount / $paid, 2) : 0.0,
            'commission'  => round((float) ($row['commission'] ?? 0), 2),
            'refunded'    => (int) ($row['refunded'] ?? 0),
            'refund_amount' => round((float) ($row['refund_amount'] ?? 0), 2),
            'accepted'    => $accepted,
            'accepted_rate' => self::rate($accepted, $orders),
            'shipped'     => $shipped,
            'shipped_rate' => self::rate($shipped, $orders),
            'active'      => $active,
            'active_rate' => self::rate($active, $shipped),
            'pending'     => (int) ($row['pending'] ?? 0),
            'submitted'   => (int) ($row['submitted'] ?? 0),
            'completed'   => (int) ($row['completed'] ?? 0),
            'failed'      => (int) ($row['failed'] ?? 0),
            'critical'    => (int) ($row['critical'] ?? 0),
            'customers'   => (int) ($row['customers'] ?? 0),
        ];
    }

    private static function callSummary(int $clientId, ?string $start, ?string $end): array
    {
        $q = Db::name('open_api_logs')->where('client_id', $clientId)->where('direction', 1);
        if ($start !== null && $end !== null) {
            $q->where('created_at', '>=', $start . ' 00:00:00')
                ->where('created_at', '<=', $end . ' 23:59:59');
        }
        $row = $q->field(
            'COUNT(*) AS calls,'
            . ' SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS call_success,'
            . ' SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) AS call_failed,'
            . ' AVG(cost_ms) AS avg_cost_ms'
        )->find() ?: [];

        $calls = (int) ($row['calls'] ?? 0);
        $ok = (int) ($row['call_success'] ?? 0);
        return [
            'calls'             => $calls,
            'call_success'      => $ok,
            'call_failed'       => (int) ($row['call_failed'] ?? 0),
            'call_success_rate' => self::rate($ok, $calls),
            'avg_cost_ms'       => round((float) ($row['avg_cost_ms'] ?? 0), 1),
        ];
    }

    private static function lifetime(int $clientId, array $client): array
    {
        $orders = self::orderSummary($clientId, null, null);
        $calls = self::callSummary($clientId, null, null);
        $balance = Db::name('open_api_balance_logs')->where('client_id', $clientId)->field(
            "SUM(CASE WHEN type = 'recharge' THEN amount ELSE 0 END) AS recharge_total,"
            . " SUM(CASE WHEN type = 'order_deduct' THEN -amount ELSE 0 END) AS deduct_total,"
            . " SUM(CASE WHEN type = 'order_refund' THEN amount ELSE 0 END) AS refund_total"
        )->find() ?: [];

        return [
            'orders'        => $orders['orders'],
            'paid'          => $orders['paid'],
            'pay_amount'    => $orders['pay_amount'],
            'commission'    => $orders['commission'],
            'customers'     => $orders['customers'],
            'calls'         => $calls['calls'],
            'call_failed'   => $calls['call_failed'],
            'balance'       => round((float) ($client['api_balance'] ?? 0), 2),
            'recharge_total' => round((float) ($balance['recharge_total'] ?? 0), 2),
            'deduct_total'  => round((float) ($balance['deduct_total'] ?? 0), 2),
            'refund_total'  => round((float) ($balance['refund_total'] ?? 0), 2),
        ];
    }

    private static function trend(int $clientId, string $start, string $end, string $dimension): array
    {
        $expr = $dimension === 'month' ? "DATE_FORMAT(created_at, '%Y-%m')" : 'DATE(created_at)';
        $rows = Db::name('orders')
            ->where('open_api_client_id', $clientId)
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->field(
                $expr . ' AS period,'
                . ' COUNT(*) AS orders,'
                . ' SUM(CASE WHEN pay_status = 1 THEN 1 ELSE 0 END) AS paid,'
                . ' SUM(CASE WHEN pay_status = 1 THEN pay_amount ELSE 0 END) AS pay_amount,'
                . ' ' . OrderService::commissionSumSql() . ' AS commission,'
                . ' SUM(CASE WHEN push_status = 1 THEN 1 ELSE 0 END) AS accepted'
            )
            ->group('period')->order('period', 'asc')->select()->toArray();
        $orderMap = [];
        foreach ($rows as $row) {
            $orderMap[(string) $row['period']] = $row;
        }

        $callRows = Db::name('open_api_logs')
            ->where('client_id', $clientId)->where('direction', 1)
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->field(
                $expr . ' AS period, COUNT(*) AS calls,'
                . ' SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) AS call_failed'
            )
            ->group('period')->order('period', 'asc')->select()->toArray();
        $callMap = [];
        foreach ($callRows as $row) {
            $callMap[(string) $row['period']] = $row;
        }

        $trend = [];
        foreach (self::periods($start, $end, $dimension) as $period) {
            $o = $orderMap[$period] ?? [];
            $c = $callMap[$period] ?? [];
            $trend[] = [
                'period'      => $period,
                'orders'      => (int) ($o['orders'] ?? 0),
                'paid'        => (int) ($o['paid'] ?? 0),
                'pay_amount'  => round((float) ($o['pay_amount'] ?? 0), 2),
                'commission'  => round((float) ($o['commission'] ?? 0), 2),
                'accepted'    => (int) ($o['accepted'] ?? 0),
                'calls'       => (int) ($c['calls'] ?? 0),
                'call_failed' => (int) ($c['call_failed'] ?? 0),
            ];
        }
        return $trend;
    }

    private static function products(int $clientId, string $start, string $end): array
    {
        $rows = Db::name('orders')
            ->where('open_api_client_id', $clientId)
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->field(
                'product_id, COUNT(*) AS orders,'
                . ' SUM(CASE WHEN pay_status = 1 THEN 1 ELSE 0 END) AS paid,'
                . ' SUM(CASE WHEN pay_status = 1 THEN pay_amount ELSE 0 END) AS pay_amount,'
                . ' ' . OrderService::commissionSumSql() . ' AS commission,'
                . ' MAX(product_snapshot) AS snapshot'
            )
            ->group('product_id')->order('orders', 'desc')->limit(10)->select()->toArray();
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r['product_id'] ?? 0), $rows
        ))));
        $titles = $ids ? Db::name('products')->whereIn('id', $ids)->column('title', 'id') : [];
        $out = [];
        foreach ($rows as $row) {
            $snapshot = is_string($row['snapshot'] ?? null)
                ? (json_decode((string) $row['snapshot'], true) ?: [])
                : (is_array($row['snapshot'] ?? null) ? $row['snapshot'] : []);
            $pid = (int) ($row['product_id'] ?? 0);
            $out[] = [
                'product_id'  => $pid,
                'title'       => (string) ($snapshot['title'] ?? $titles[$pid] ?? ('产品 #' . $pid)),
                'orders'      => (int) ($row['orders'] ?? 0),
                'paid'        => (int) ($row['paid'] ?? 0),
                'pay_amount'  => round((float) ($row['pay_amount'] ?? 0), 2),
                'commission'  => round((float) ($row['commission'] ?? 0), 2),
            ];
        }
        return $out;
    }

    private static function endpoints(int $clientId, string $start, string $end): array
    {
        $rows = Db::name('open_api_logs')
            ->where('client_id', $clientId)->where('direction', 1)
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->field(
                'endpoint, COUNT(*) AS calls,'
                . ' SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS success,'
                . ' SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) AS failed,'
                . ' AVG(cost_ms) AS avg_ms'
            )
            ->group('endpoint')->order('calls', 'desc')->limit(10)->select()->toArray();
        $out = [];
        foreach ($rows as $row) {
            $calls = (int) ($row['calls'] ?? 0);
            $ok = (int) ($row['success'] ?? 0);
            $out[] = [
                'endpoint'     => (string) ($row['endpoint'] ?? ''),
                'calls'        => $calls,
                'success'      => $ok,
                'failed'       => (int) ($row['failed'] ?? 0),
                'success_rate' => self::rate($ok, $calls),
                'avg_ms'       => round((float) ($row['avg_ms'] ?? 0), 1),
            ];
        }
        return $out;
    }

    private static function recentOrders(int $clientId, string $start, string $end): array
    {
        $rows = Db::name('orders')
            ->where('open_api_client_id', $clientId)
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->order('id', 'desc')->limit(10)
            ->field('order_no,api_order_id,product_snapshot,status,pay_status,pay_amount,commission,ship_status,active_status,created_at')
            ->select()->toArray();
        $out = [];
        foreach ($rows as $row) {
            $snapshot = is_string($row['product_snapshot'] ?? null)
                ? (json_decode((string) $row['product_snapshot'], true) ?: [])
                : [];
            $status = (int) ($row['status'] ?? 0);
            $out[] = [
                'order_no'     => (string) ($row['order_no'] ?? ''),
                'api_order_id' => (string) ($row['api_order_id'] ?? ''),
                'product_title' => (string) ($snapshot['title'] ?? ''),
                'status'       => $status,
                'status_text'  => OrderService::STATUS_LABELS[$status] ?? '',
                'pay_status'   => (int) ($row['pay_status'] ?? 0),
                'pay_amount'   => round((float) ($row['pay_amount'] ?? 0), 2),
                'commission'   => round((float) ($row['commission'] ?? 0), 2),
                'ship_status'  => (int) ($row['ship_status'] ?? 0),
                'active_status' => (int) ($row['active_status'] ?? 0),
                'created_at'   => (string) ($row['created_at'] ?? ''),
            ];
        }
        return $out;
    }

    private static function funnel(array $s): array
    {
        $base = max(1, (int) $s['orders']);
        $steps = [
            ['key' => 'orders', 'label' => '下单', 'value' => $s['orders']],
            ['key' => 'paid', 'label' => '已支付', 'value' => $s['paid']],
            ['key' => 'accepted', 'label' => '已受理', 'value' => $s['accepted']],
            ['key' => 'shipped', 'label' => '已发货', 'value' => $s['shipped']],
            ['key' => 'active', 'label' => '已激活', 'value' => $s['active']],
            ['key' => 'completed', 'label' => '已完成', 'value' => $s['completed']],
        ];
        return array_map(static fn ($step) => $step + [
            'rate' => round($step['value'] / $base * 100, 1),
        ], $steps);
    }

    private static function range(string $start, string $end): array
    {
        $start = trim($start) !== '' ? trim($start) : date('Y-m-01');
        $end = trim($end) !== '' ? trim($end) : date('Y-m-d');
        $s = self::parseDate($start);
        $e = self::parseDate($end);
        if ($s === null || $e === null) {
            throw new RuntimeException('日期格式不正确，应为 YYYY-MM-DD');
        }
        if ($s > $e) {
            throw new RuntimeException('开始日期不能晚于结束日期');
        }
        $days = (int) ((strtotime($e) - strtotime($s)) / 86400) + 1;
        if ($days > self::MAX_DAYS) {
            throw new RuntimeException('日期范围不能超过 ' . self::MAX_DAYS . ' 天');
        }
        return [$s, $e, $days];
    }

    private static function parseDate(string $value): ?string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $d !== false && $d->format('Y-m-d') === $value ? $value : null;
    }

    private static function periods(string $start, string $end, string $dimension): array
    {
        $out = [];
        if ($dimension === 'month') {
            $cursor = date('Y-m-01', strtotime($start));
            $last = date('Y-m-01', strtotime($end));
            while ($cursor <= $last) {
                $out[] = date('Y-m', strtotime($cursor));
                $cursor = date('Y-m-01', strtotime($cursor . ' +1 month'));
            }
            return $out;
        }
        for ($ts = strtotime($start); $ts <= strtotime($end); $ts = strtotime('+1 day', $ts)) {
            $out[] = date('Y-m-d', $ts);
        }
        return $out;
    }

    private static function rate(int $value, int $base): float
    {
        return $base > 0 ? round($value / $base * 100, 1) : 0.0;
    }

    private static function growth(float|int $current, float|int $previous): float
    {
        if ((float) $previous == 0.0) {
            return (float) $current > 0 ? 100.0 : 0.0;
        }
        return round(((float) $current - (float) $previous) / (float) $previous * 100, 1);
    }
}
