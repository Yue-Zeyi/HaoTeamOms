<?php
declare(strict_types=1);

namespace app\service\admin;

use app\service\follow\FollowEngine;
use app\service\OrderService;
use DateTimeImmutable;
use RuntimeException;
use think\facade\Db;

/**
 * 账户业绩分析
 *
 * 两个独立维度，不混在一起：
 *   推广业绩：orders.promo_user_id（谁推广的）
 *   跟进业绩：order_follow_runs.assignee_id（谁负责服务）
 *
 * 只返回聚合数据，不返回客户手机号/身份证/地址等 PII。
 */
final class AdminPerformance
{
    public const MAX_DAYS = 366;

    public static function report(int $adminId, string $start = '', string $end = '', string $dimension = 'day'): array
    {
        $account = Db::name('admins')->where('id', $adminId)->field(
            'id, username, name, shop_code, status, is_super, created_at, last_login_at'
        )->find();
        if (!$account) {
            throw new RuntimeException('账户不存在');
        }

        [$start, $end, $days] = self::range($start, $end);
        $dimension = $dimension === 'month' ? 'month' : 'day';
        // 超过 90 天按月展示，避免图表点数过多
        if ($days > 90) {
            $dimension = 'month';
        }

        $prevEnd = date('Y-m-d', strtotime($start . ' -1 day'));
        $prevStart = date('Y-m-d', strtotime($prevEnd . ' -' . ($days - 1) . ' days'));

        $summary = self::summary($adminId, $start, $end);
        $previous = self::summary($adminId, $prevStart, $prevEnd);
        $lifetime = self::summary($adminId, null, null);
        $trend = self::trend($adminId, $start, $end, $dimension);
        $products = self::products($adminId, $start, $end);
        $channels = self::channels($adminId, $start, $end);
        $follow = self::follow($adminId, $start, $end);
        $rank = self::rank($adminId, (int) $account['status'], $start, $end);

        return [
            'account' => [
                'id' => (int) $account['id'],
                'username' => (string) $account['username'],
                'name' => (string) ($account['name'] ?: $account['username']),
                'shop_code' => (string) ($account['shop_code'] ?? ''),
                'status' => (int) $account['status'],
                'is_super' => (int) $account['is_super'] === 1,
                'created_at' => (string) ($account['created_at'] ?? ''),
                'last_login_at' => (string) ($account['last_login_at'] ?? ''),
            ],
            'range' => [
                'start' => $start,
                'end' => $end,
                'prev_start' => $prevStart,
                'prev_end' => $prevEnd,
                'days' => $days,
                'dimension' => $dimension,
            ],
            'summary' => $summary,
            'previous' => $previous,
            'lifetime' => $lifetime,
            'growth' => [
                'orders' => self::growth($summary['orders'], $previous['orders']),
                'paid' => self::growth($summary['paid'], $previous['paid']),
                'pay_amount' => self::growth($summary['pay_amount'], $previous['pay_amount']),
                'commission' => self::growth($summary['commission'], $previous['commission']),
                'customers' => self::growth($summary['customers'], $previous['customers']),
            ],
            'trend' => $trend,
            'funnel' => self::funnel($summary),
            'products' => $products,
            'channels' => $channels,
            'follow' => $follow,
            'rank' => $rank,
            'status_distribution' => [
                ['key' => 'pending', 'label' => '待处理', 'value' => $summary['pending']],
                ['key' => 'submitted', 'label' => '已提交', 'value' => $summary['submitted']],
                ['key' => 'completed', 'label' => '已完成', 'value' => $summary['completed']],
                ['key' => 'failed', 'label' => '订单失败', 'value' => $summary['failed']],
                ['key' => 'critical', 'label' => '异常', 'value' => $summary['critical']],
            ],
        ];
    }

    /**
     * 推广业绩汇总
     *
     * @return array<string,int|float>
     */
    private static function summary(int $adminId, ?string $start, ?string $end): array
    {
        $q = Db::name('orders')->where('promo_user_id', $adminId);
        if ($start !== null && $end !== null) {
            $q->where('created_at', '>=', $start . ' 00:00:00')
                ->where('created_at', '<=', $end . ' 23:59:59');
        }

        $row = $q->field(
            'COUNT(*) AS orders,'
            . ' SUM(CASE WHEN pay_status = 1 THEN 1 ELSE 0 END) AS paid,'
            . ' SUM(CASE WHEN pay_status = 1 THEN pay_amount ELSE 0 END) AS pay_amount,'
            . ' ' . OrderService::commissionSumSql() . ' AS commission,'
            . ' SUM(CASE WHEN push_status = 1 THEN 1 ELSE 0 END) AS pushed,'
            . ' SUM(CASE WHEN ship_status >= 2 THEN 1 ELSE 0 END) AS shipped,'
            . ' SUM(CASE WHEN ship_status >= 2 AND active_status = 2 THEN 1 ELSE 0 END) AS active,'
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
        $pushed = (int) ($row['pushed'] ?? 0);
        $shipped = (int) ($row['shipped'] ?? 0);
        $active = (int) ($row['active'] ?? 0);

        return [
            'orders' => $orders,
            'paid' => $paid,
            'paid_rate' => self::rate($paid, $orders),
            'pay_amount' => round($payAmount, 2),
            'avg_amount' => $paid > 0 ? round($payAmount / $paid, 2) : 0,
            'commission' => round((float) ($row['commission'] ?? 0), 2),
            'pushed' => $pushed,
            'push_rate' => self::rate($pushed, $orders),
            'shipped' => $shipped,
            'ship_rate' => self::rate($shipped, $pushed),
            'active' => $active,
            'active_rate' => self::rate($active, $shipped),
            'pending' => (int) ($row['pending'] ?? 0),
            'submitted' => (int) ($row['submitted'] ?? 0),
            'completed' => (int) ($row['completed'] ?? 0),
            'failed' => (int) ($row['failed'] ?? 0),
            'critical' => (int) ($row['critical'] ?? 0),
            'customers' => (int) ($row['customers'] ?? 0),
        ];
    }

    /** 趋势：按天/月分组，缺失周期补 0 */
    private static function trend(int $adminId, string $start, string $end, string $dimension): array
    {
        $expr = $dimension === 'month'
            ? "DATE_FORMAT(created_at, '%Y-%m')"
            : 'DATE(created_at)';

        $rows = Db::name('orders')
            ->where('promo_user_id', $adminId)
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->field(
                $expr . ' AS period,'
                . ' COUNT(*) AS orders,'
                . ' SUM(CASE WHEN pay_status = 1 THEN 1 ELSE 0 END) AS paid,'
                . ' SUM(CASE WHEN pay_status = 1 THEN pay_amount ELSE 0 END) AS pay_amount,'
                . ' ' . OrderService::commissionSumSql() . ' AS commission,'
                . ' SUM(CASE WHEN ship_status >= 2 THEN 1 ELSE 0 END) AS shipped,'
                . ' SUM(CASE WHEN ship_status >= 2 AND active_status = 2 THEN 1 ELSE 0 END) AS active'
            )
            ->group('period')
            ->order('period', 'asc')
            ->select()->toArray();

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['period']] = $row;
        }

        $out = [];
        foreach (self::periods($start, $end, $dimension) as $period) {
            $row = $map[$period] ?? [];
            $out[] = [
                'period' => $period,
                'orders' => (int) ($row['orders'] ?? 0),
                'paid' => (int) ($row['paid'] ?? 0),
                'pay_amount' => round((float) ($row['pay_amount'] ?? 0), 2),
                'commission' => round((float) ($row['commission'] ?? 0), 2),
                'shipped' => (int) ($row['shipped'] ?? 0),
                'active' => (int) ($row['active'] ?? 0),
            ];
        }
        return $out;
    }

    /** 商品贡献 TOP 10 */
    private static function products(int $adminId, string $start, string $end): array
    {
        $rows = Db::name('orders')
            ->where('promo_user_id', $adminId)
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

        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r['product_id'] ?? 0),
            $rows
        ))));
        $titles = $ids ? Db::name('products')->whereIn('id', $ids)->column('title', 'id') : [];

        $out = [];
        foreach ($rows as $row) {
            $snapshot = is_string($row['snapshot'] ?? null)
                ? (json_decode((string) $row['snapshot'], true) ?: [])
                : (is_array($row['snapshot'] ?? null) ? $row['snapshot'] : []);
            $productId = (int) ($row['product_id'] ?? 0);
            $out[] = [
                'product_id' => $productId,
                'title' => (string) ($snapshot['title'] ?? $titles[$productId] ?? ('产品 #' . $productId)),
                'orders' => (int) ($row['orders'] ?? 0),
                'paid' => (int) ($row['paid'] ?? 0),
                'pay_amount' => round((float) ($row['pay_amount'] ?? 0), 2),
                'commission' => round((float) ($row['commission'] ?? 0), 2),
            ];
        }
        return $out;
    }

    /** 销售渠道贡献 TOP 10 */
    private static function channels(int $adminId, string $start, string $end): array
    {
        $rows = Db::name('orders')
            ->where('promo_user_id', $adminId)
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->field(
                'promo_channel_id, MAX(promo_channel_name) AS channel_name, COUNT(*) AS orders,'
                . ' SUM(CASE WHEN pay_status = 1 THEN 1 ELSE 0 END) AS paid,'
                . ' SUM(CASE WHEN pay_status = 1 THEN pay_amount ELSE 0 END) AS pay_amount,'
                . ' ' . OrderService::commissionSumSql() . ' AS commission'
            )
            ->group('promo_channel_id')
            ->order('orders', 'desc')
            ->limit(10)
            ->select()->toArray();

        return array_map(static function ($row) {
            $id = (int) ($row['promo_channel_id'] ?? 0);
            return [
                'channel_id' => $id,
                'name' => $id > 0 ? (string) ($row['channel_name'] ?? ('渠道 #' . $id)) : '无渠道 / 直接下单',
                'orders' => (int) ($row['orders'] ?? 0),
                'paid' => (int) ($row['paid'] ?? 0),
                'pay_amount' => round((float) ($row['pay_amount'] ?? 0), 2),
                'commission' => round((float) ($row['commission'] ?? 0), 2),
            ];
        }, $rows);
    }

    /** 跟进/服务业绩（与推广业绩分开） */
    private static function follow(int $adminId, string $start, string $end): array
    {
        $base = static fn () => Db::name('order_follow_runs')
            ->where('assignee_id', $adminId)
            ->where('node_type', 'manual');

        $created = (int) $base()
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->whereIn('status', [
                FollowEngine::RUN_PENDING, FollowEngine::RUN_PROCESSING,
                FollowEngine::RUN_DEFERRED, FollowEngine::RUN_DONE, FollowEngine::RUN_SKIPPED,
            ])->count();

        // 本期完成（可能包含本期之前创建的任务）
        $done = (int) $base()
            ->where('completed_at', '>=', $start . ' 00:00:00')
            ->where('completed_at', '<=', $end . ' 23:59:59')
            ->whereIn('status', [FollowEngine::RUN_DONE, FollowEngine::RUN_SKIPPED])
            ->count();

        // 本期新增且本期完成，用于计算完成率（避免完成率超过 100%）
        $doneOfCreated = (int) $base()
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->where('completed_at', '>=', $start . ' 00:00:00')
            ->where('completed_at', '<=', $end . ' 23:59:59')
            ->whereIn('status', [FollowEngine::RUN_DONE, FollowEngine::RUN_SKIPPED])
            ->count();

        $pending = (int) $base()
            ->whereIn('status', [
                FollowEngine::RUN_PENDING, FollowEngine::RUN_PROCESSING, FollowEngine::RUN_DEFERRED,
            ])->count();

        $now = date('Y-m-d H:i:s');
        $overdue = (int) $base()
            ->whereIn('status', [
                FollowEngine::RUN_PENDING, FollowEngine::RUN_PROCESSING, FollowEngine::RUN_DEFERRED,
            ])
            ->whereRaw(
                '((status = ? AND next_at IS NOT NULL AND next_at < ?) OR (status <> ? AND due_at IS NOT NULL AND due_at < ?))',
                [FollowEngine::RUN_DEFERRED, $now, FollowEngine::RUN_DEFERRED, $now]
            )
            ->count();

        $avgRow = $base()
            ->where('completed_at', '>=', $start . ' 00:00:00')
            ->where('completed_at', '<=', $end . ' 23:59:59')
            ->whereIn('status', [FollowEngine::RUN_DONE, FollowEngine::RUN_SKIPPED])
            ->field('AVG(TIMESTAMPDIFF(MINUTE, created_at, completed_at)) AS avg_minutes')
            ->find() ?: [];

        return [
            'created' => $created,
            'done' => $done,
            'pending' => $pending,
            'overdue' => $overdue,
            'completion_rate' => $created > 0 ? min(100.0, round($doneOfCreated / $created * 100, 1)) : 0,
            'overdue_rate' => $pending > 0 ? round($overdue / $pending * 100, 1) : 0,
            'avg_minutes' => $avgRow['avg_minutes'] !== null ? (int) round((float) $avgRow['avg_minutes']) : null,
        ];
    }

    /**
     * 账户排名：所有启用账户参与（含零订单账户），禁用账户不参与
     */
    private static function rank(int $adminId, int $status, string $start, string $end): array
    {
        $accounts = Db::name('admins')->where('status', 1)
            ->field('id, name, username, shop_code')
            ->select()->toArray();
        $ids = array_map(static fn ($a) => (int) $a['id'], $accounts);
        if ($ids === []) {
            return [
                'orders_rank' => null, 'commission_rank' => null, 'account_count' => 0,
                'avg_orders' => 0, 'avg_commission' => 0, 'scope' => 'enabled',
            ];
        }

        $rows = Db::name('orders')
            ->whereIn('promo_user_id', $ids)
            ->where('created_at', '>=', $start . ' 00:00:00')
            ->where('created_at', '<=', $end . ' 23:59:59')
            ->field(
                'promo_user_id AS uid, COUNT(*) AS orders, '
                . OrderService::commissionSumSql() . ' AS commission'
            )
            ->group('uid')
            ->select()->toArray();

        $map = [];
        foreach ($ids as $id) {
            $map[$id] = ['id' => $id, 'orders' => 0, 'commission' => 0.0];
        }
        foreach ($rows as $row) {
            $id = (int) $row['uid'];
            if (isset($map[$id])) {
                $map[$id]['orders'] = (int) $row['orders'];
                $map[$id]['commission'] = round((float) $row['commission'], 2);
            }
        }

        $board = array_values($map);
        $ordersRank = self::rankMap($board, 'orders');
        $commissionRank = self::rankMap($board, 'commission');

        $count = count($board);
        $totalOrders = array_sum(array_column($board, 'orders'));
        $totalCommission = array_sum(array_column($board, 'commission'));

        return [
            'orders_rank' => $status === 1 ? ($ordersRank[$adminId] ?? null) : null,
            'commission_rank' => $status === 1 ? ($commissionRank[$adminId] ?? null) : null,
            'account_count' => $count,
            'avg_orders' => $count > 0 ? round($totalOrders / $count, 1) : 0,
            'avg_commission' => $count > 0 ? round($totalCommission / $count, 2) : 0,
            'scope' => 'enabled',
        ];
    }

    /** @return array<int,int> id => 名次（并列同名次） */
    private static function rankMap(array $board, string $key): array
    {
        usort($board, static function ($a, $b) use ($key) {
            $cmp = $b[$key] <=> $a[$key];
            if ($cmp !== 0) {
                return $cmp;
            }
            return $a['id'] <=> $b['id'];
        });

        $out = [];
        $rank = 0;
        $prev = null;
        foreach ($board as $index => $row) {
            $value = $row[$key];
            if ($prev === null || $value != $prev) {
                $rank = $index + 1;
                $prev = $value;
            }
            $out[(int) $row['id']] = $rank;
        }
        return $out;
    }

    private static function funnel(array $summary): array
    {
        $steps = [
            ['key' => 'orders', 'label' => '下单', 'value' => $summary['orders']],
            ['key' => 'paid', 'label' => '已支付', 'value' => $summary['paid']],
            ['key' => 'pushed', 'label' => '已推上游', 'value' => $summary['pushed']],
            ['key' => 'shipped', 'label' => '已发货', 'value' => $summary['shipped']],
            ['key' => 'active', 'label' => '已激活', 'value' => $summary['active']],
        ];
        $base = max(1, (int) $summary['orders']);
        return array_map(static fn ($step) => $step + [
            'rate' => round($step['value'] / $base * 100, 1),
        ], $steps);
    }

    /** 日期区间校验 */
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

    /** 生成完整周期列表（补零用） */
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
