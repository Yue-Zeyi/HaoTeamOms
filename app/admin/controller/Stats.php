<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\DataScope;
use app\service\OrderService;
use app\service\FieldPermission;
use app\service\Rbac;
use think\facade\Cache;
use think\facade\Db;
use think\Request;

/**
 * 数据统计（数据概览页）
 */
class Stats extends BaseController
{
    /** 当前请求（用于数据范围），由各接口入口赋值 */
    private ?Request $scopeReq = null;

    /** 带数据范围的订单查询：没有 dashboard.view.all 只看自己推广的订单 */
    private function orders()
    {
        $q = Db::name('orders');
        if ($this->scopeReq !== null) {
            DataScope::applyDashboard($q, $this->scopeReq);
        }
        return $q;
    }

    /** GET /admin/stats/daily?days=7 近 N 天订单量趋势（按日补零） */
    public function daily(Request $request)
    {
        if ($deny = Rbac::guard($request, 'dashboard.view')) {
            return $deny;
        }
        $this->scopeReq = $request;
        $days = min(30, max(7, (int) $request->get('days', 7)));
        $start = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));

        $rows = $this->orders()
            ->where('created_at', '>=', $start)
            ->field('DATE(created_at) AS d, COUNT(*) AS c')
            ->group('d')
            ->select()->toArray();
        $countByDate = array_column($rows, 'c', 'd');

        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = date('Y-m-d', strtotime("-{$i} days"));
            $out[] = [
                'date'  => date('m-d', strtotime($date)),
                'count' => (int) ($countByDate[$date] ?? 0),
            ];
        }
        return json_ok($out);
    }

    /** GET /admin/stats/summary 概览聚合（一次拉全工作台所需数字） */
    public function summary(Request $request)
    {
        if ($deny = Rbac::guard($request, 'dashboard.view')) {
            return $deny;
        }
        $this->scopeReq = $request;
        $today = date('Y-m-d 00:00:00');
        $badges = $this->orders()->group('status')->column('COUNT(*) AS n', 'status');
        $summary = [
            'scope'        => DataScope::dashboardAll($request) ? 'all' : 'own',
            'today'        => $this->orders()->where('created_at', '>=', $today)->count(),
            'badges'       => [
                1 => $badges[1] ?? 0, 2 => $badges[2] ?? 0, 3 => $badges[3] ?? 0,
                4 => $badges[4] ?? 0, 5 => $badges[5] ?? 0,
            ],
            'total'        => $this->orders()->count(),
            'product_total' => Db::name('products')->count(),
            'product_on_sale' => Db::name('products')->where('status', 1)->count(),
            'channel_total' => Db::name('channels')->where('status', 1)->count(),
            'commission_total' => (float) $this->orders()
                ->where('pay_status', 1)
                ->whereNotIn('status', OrderService::COMMISSION_EXCLUDE_STATUS)
                ->sum('commission'),
            // 支付统计（只统计付费单：pay_amount > 0）
            'pay_amount_today' => (float) $this->orders()
                ->where('pay_status', 1)->where('pay_amount', '>', 0)
                ->where('pay_time', '>=', $today)->sum('pay_amount'),
            'pay_amount_total' => (float) $this->orders()
                ->where('pay_status', 1)->where('pay_amount', '>', 0)->sum('pay_amount'),
            'pay_pending' => $this->orders()->where('pay_status', 0)->count(),
            'paid_count'  => $this->orders()->where('pay_status', 1)->count(),
        ];
        FieldPermission::sanitizeOrderPayload($summary, (int) $request->adminId);
        return json_ok($summary);
    }

    /** 单个时间区间的统计（抽取公用，避免重复代码） */
    private function periodStats(?string $start, ?string $end): array
    {
        $q = function () use ($start, $end) {
            $x = $this->orders();
            if ($start !== null) {
                $x->where('created_at', '>=', $start);
            }
            if ($end !== null) {
                $x->where('created_at', '<=', $end);
            }
            return $x;
        };

        // 一次聚合完成所有指标，避免每个时间维度重复十几条 COUNT
        $row = $q()->fieldRaw(
            'COUNT(*) AS orders,'            . ' SUM(CASE WHEN pay_status = 1 THEN 1 ELSE 0 END) AS paid,'
            . ' SUM(CASE WHEN channel_id IS NOT NULL THEN 1 ELSE 0 END) AS upstream_orders,'
            . ' SUM(CASE WHEN channel_id IS NOT NULL AND pay_status = 1 THEN 1 ELSE 0 END) AS upstream_paid,'
            . ' SUM(CASE WHEN channel_id IS NOT NULL AND push_status = 1 THEN 1 ELSE 0 END) AS pushed,'
            . ' SUM(CASE WHEN channel_id IS NOT NULL AND ship_status >= 2 THEN 1 ELSE 0 END) AS upstream_shipped,'
            . ' SUM(CASE WHEN channel_id IS NOT NULL AND ship_status >= 2 AND active_status = 2 THEN 1 ELSE 0 END) AS upstream_active,'
            . ' SUM(CASE WHEN channel_id IS NULL THEN 1 ELSE 0 END) AS local_orders,'
            . ' SUM(CASE WHEN channel_id IS NULL AND ship_status >= 2 THEN 1 ELSE 0 END) AS local_shipped,'
            . ' SUM(CASE WHEN channel_id IS NULL AND status = 3 THEN 1 ELSE 0 END) AS local_completed,'
            . ' SUM(CASE WHEN ship_status >= 2 THEN 1 ELSE 0 END) AS shipped,'
            . ' SUM(CASE WHEN ship_status >= 2 AND active_status = 2 THEN 1 ELSE 0 END) AS active,'
            . ' SUM(CASE WHEN status = 4 THEN 1 ELSE 0 END) AS failed,'
            . ' SUM(CASE WHEN status = 5 THEN 1 ELSE 0 END) AS critical,'
            . ' SUM(CASE WHEN pay_status = 1 AND pay_amount > 0 THEN pay_amount ELSE 0 END) AS pay_amount,'
            . ' SUM(CASE WHEN pay_status = 1 AND pay_amount > 0 THEN 1 ELSE 0 END) AS paid_amount_count,'
            . ' ' . OrderService::commissionSumSql() . ' AS commission'
        )->select()->toArray()[0] ?? [];

        $orders = (int) ($row['orders'] ?? 0);
        $paid = (int) ($row['paid'] ?? 0);
        $upstreamOrders = (int) ($row['upstream_orders'] ?? 0);
        $upstreamPaid = (int) ($row['upstream_paid'] ?? 0);
        $pushed = (int) ($row['pushed'] ?? 0);
        $upstreamShipped = (int) ($row['upstream_shipped'] ?? 0);
        $upstreamActive = (int) ($row['upstream_active'] ?? 0);
        $localOrders = (int) ($row['local_orders'] ?? 0);
        $localShipped = (int) ($row['local_shipped'] ?? 0);
        $localCompleted = (int) ($row['local_completed'] ?? 0);
        $shipped = (int) ($row['shipped'] ?? 0);
        $active = (int) ($row['active'] ?? 0);
        $failed = (int) ($row['failed'] ?? 0);
        $critical = (int) ($row['critical'] ?? 0);
        $payAmount = round((float) ($row['pay_amount'] ?? 0), 2);
        $commission = round((float) ($row['commission'] ?? 0), 2);
        $paidAmountCount = (int) ($row['paid_amount_count'] ?? 0);

        return [
            'orders'    => $orders,
            'paid'      => $paid,
            'pushed'    => $pushed,
            'shipped'   => $shipped,
            'active'    => $active,
            'failed'    => $failed,
            'critical'  => $critical,
            // 上游漏斗基数（前端转化链使用）
            'upstream_orders'  => $upstreamOrders,
            'upstream_paid'    => $upstreamPaid,
            'upstream_shipped' => $upstreamShipped,
            'upstream_active'  => $upstreamActive,
            // 本地/设备履约
            'local_orders'     => $localOrders,
            'local_shipped'    => $localShipped,
            'local_completed'  => $localCompleted,
            // 金额
            'pay_amount' => $payAmount,
            'commission' => $commission,
            // 上游转化率：分母只取有渠道的订单，设备/本地订单不参与
            'pay_rate'   => $orders > 0 ? round($paid / $orders * 100, 1) : 0,
            'push_rate'  => $upstreamPaid > 0 ? round($pushed / $upstreamPaid * 100, 1) : 0,
            'ship_rate'  => $pushed > 0 ? round($upstreamShipped / $pushed * 100, 1) : 0,
            'active_rate' => $upstreamShipped > 0 ? round($upstreamActive / $upstreamShipped * 100, 1) : 0,
            // 客单价
            'avg_amount' => $paidAmountCount > 0 ? round($payAmount / $paidAmountCount, 2) : 0,
        ];
    }

    /** 环比（本期 vs 上期） */
    private function growth(float $cur, float $prev): array
    {
        if ($prev == 0) {
            return ['value' => $cur, 'prev' => $prev, 'rate' => $cur > 0 ? 100.0 : 0.0, 'trend' => $cur > 0 ? 'up' : 'flat'];
        }
        $rate = round(($cur - $prev) / $prev * 100, 1);
        return ['value' => $cur, 'prev' => $prev, 'rate' => $rate, 'trend' => $rate > 0 ? 'up' : ($rate < 0 ? 'down' : 'flat')];
    }

    /**
     * GET /admin/stats/overview  数据概览（按时间维度分层统计）
     *
     * 维度：总数据 / 本年度 / 本月 / 上月（各自独立统计，不累加）
     */
    public function overview(Request $request)
    {
        if ($deny = Rbac::guard($request, 'dashboard.view')) {
            return $deny;
        }
        $this->scopeReq = $request;
        $cacheKey = 'stats_overview:' . (DataScope::dashboardAll($request) ? 'all' : 'own:' . (int) $request->adminId);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            FieldPermission::sanitizeOrderPayload($cached, (int) $request->adminId);
            return json_ok($cached);
        }
        $now = time();
        $todayStart = date('Y-m-d 00:00:00');

        // 时间边界
        $yearStart  = date('Y-01-01 00:00:00');
        $monthStart = date('Y-m-01 00:00:00');
        $lastMonthStart = date('Y-m-01 00:00:00', strtotime('first day of last month'));
        $lastMonthEnd   = date('Y-m-t 23:59:59', strtotime('first day of last month'));
        $lastYearStart  = date('Y-01-01 00:00:00', strtotime('-1 year'));
        $lastYearEnd    = date('Y-12-31 23:59:59', strtotime('-1 year'));

        // ---------- 四个维度 ----------
        $periods = [
            'total' => $this->periodStats(null, null),
            'year'  => $this->periodStats($yearStart, null),
            'month' => $this->periodStats($monthStart, null),
            'lastMonth' => $this->periodStats($lastMonthStart, $lastMonthEnd),
        ];

        // 对比基准（算增长用）
        $lastYear = $this->periodStats($lastYearStart, $lastYearEnd);
        $prevMonth = $periods['lastMonth'];
        $prevMonthDaily = null; // 不做月内日均，避免概念过多

        // 本月 vs 上月 增长
        $cmp = [
            'orders'     => $this->growth((float) $periods['month']['orders'], (float) $prevMonth['orders']),
            'pay_amount' => $this->growth($periods['month']['pay_amount'], $prevMonth['pay_amount']),
            'commission' => $this->growth($periods['month']['commission'], $prevMonth['commission']),
        ];

        // 本年 vs 去年
        $cmpYear = [
            'orders'     => $this->growth((float) $periods['year']['orders'], (float) $lastYear['orders']),
            'pay_amount' => $this->growth($periods['year']['pay_amount'], $lastYear['pay_amount']),
            'commission' => $this->growth($periods['year']['commission'], $lastYear['commission']),
        ];

        // ---------- 今日 ----------
        $todayOrders = (int) $this->orders()->where('created_at', '>=', $todayStart)->count();
        $yestStart = date('Y-m-d 00:00:00', strtotime('-1 day'));
        $yestEnd   = date('Y-m-d 23:59:59', strtotime('-1 day'));
        $yestOrders = (int) $this->orders()->whereBetween('created_at', [$yestStart, $yestEnd])->count();

        // 今日 / 昨日「已提交」订单：只算真正进了运营商生产的
        //   status=2 已提交（履约中） / status=3 已完成  ← 这两个才是推上游成功的
        //   排除 1 待处理（未推）、4 订单失败（上游驳回）、5 异常（推送失败）
        //   排除设备/纯本地订单：它们没有 submitted_at 与上游提交动作
        // 用 submitted_at 判定「今天提交的」：昨天下单、今天推成功的也应计入今日
        $todaySubmitted = (int) $this->orders()
            ->whereNotNull('channel_id')
            ->where('submitted_at', '>=', $todayStart)
            ->whereIn('status', [2, 3])
            ->count();
        $yestSubmitted = (int) $this->orders()
            ->whereNotNull('channel_id')
            ->whereBetween('submitted_at', [$yestStart, $yestEnd])
            ->whereIn('status', [2, 3])
            ->count();

        // ---------- 今日 / 昨日 收款与预估佣金 ----------
        // 收款按支付时间（pay_time）判定，佣金按订单归属日（created_at）判定
        $todayPay = round((float) $this->orders()
            ->where('pay_status', 1)->where('pay_amount', '>', 0)
            ->where('pay_time', '>=', $todayStart)->sum('pay_amount'), 2);
        $yestPay = round((float) $this->orders()
            ->where('pay_status', 1)->where('pay_amount', '>', 0)
            ->whereBetween('pay_time', [$yestStart, $yestEnd])->sum('pay_amount'), 2);

        $todayCommission = round((float) $this->orders()
            ->where('pay_status', 1)
            ->where('created_at', '>=', $todayStart)
            ->whereNotIn('status', OrderService::COMMISSION_EXCLUDE_STATUS)
            ->sum('commission'), 2);
        $yestCommission = round((float) $this->orders()
            ->where('pay_status', 1)
            ->whereBetween('created_at', [$yestStart, $yestEnd])
            ->whereNotIn('status', OrderService::COMMISSION_EXCLUDE_STATUS)
            ->sum('commission'), 2);

        // ---------- 订单状态分布（全量）----------
        $badges = $this->orders()->group('status')->column('COUNT(*) AS n', 'status');
        $byStatus = [];
        foreach ([1, 2, 3, 4, 5] as $st) {
            $byStatus[] = [
                'status' => $st,
                'label'  => \app\service\OrderService::STATUS_LABELS[$st],
                'count'  => (int) ($badges[$st] ?? 0),
            ];
        }

        // ---------- 渠道（仅统计规模，渠道表现模块已下线）----------
        $channelCount    = (int) Db::name('channels')->count();
        $channelOnCount  = (int) Db::name('channels')->where('status', 1)->count();

        // ---------- 近 12 个月趋势 ----------
        $start12 = date('Y-m-01 00:00:00', strtotime('-11 months'));
        $monthRows = $this->orders()
            ->where('created_at', '>=', $start12)
            ->field("DATE_FORMAT(created_at, '%Y-%m') AS m, COUNT(*) AS c, SUM(CASE WHEN pay_status=1 THEN pay_amount ELSE 0 END) AS amt, "
                . OrderService::commissionSumSql() . " AS comm, SUM(CASE WHEN ship_status>=2 THEN 1 ELSE 0 END) AS shp")
            ->group('m')->select()->toArray();
        $byMonth = array_column($monthRows, null, 'm');
        $monthly = [];
        for ($i = 11; $i >= 0; $i--) {
            $m = date('Y-m', strtotime("-{$i} months"));
            $monthly[] = [
                'month'      => $m,
                'label'      => date('n月', strtotime($m . '-01')),
                'orders'     => (int) ($byMonth[$m]['c'] ?? 0),
                'shipped'    => (int) ($byMonth[$m]['shp'] ?? 0),
                'amount'     => round((float) ($byMonth[$m]['amt'] ?? 0), 2),
                'commission' => round((float) ($byMonth[$m]['comm'] ?? 0), 2),
            ];
        }

        // ---------- 近 30 天趋势 ----------
        $start30 = date('Y-m-d 00:00:00', strtotime('-29 days'));
        $dayRows = $this->orders()
            ->where('created_at', '>=', $start30)
            ->field('DATE(created_at) AS d, COUNT(*) AS c, SUM(CASE WHEN ship_status>=2 THEN 1 ELSE 0 END) AS shp')
            ->group('d')->select()->toArray();
        $byDay = array_column($dayRows, null, 'd');
        $daily = [];
        for ($i = 29; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            $daily[] = [
                'date'    => date('m-d', strtotime($d)),
                'orders'  => (int) ($byDay[$d]['c'] ?? 0),
                'shipped' => (int) ($byDay[$d]['shp'] ?? 0),
            ];
        }

        // ---------- 产品数据（右侧栏）----------
        // 每种类型都拆出 上架(status=1) / 下架，保证 上架 + 下架 = 该类型总数
        $productTotal = (int) Db::name('products')->count();
        $productOn    = (int) Db::name('products')->where('status', 1)->count();
        $simTotal     = (int) Db::name('products')->where('product_type', 'sim')->count();
        $simOn        = (int) Db::name('products')->where('product_type', 'sim')->where('status', 1)->count();
        $bbTotal      = (int) Db::name('products')->where('product_type', 'broadband')->count();
        $bbOn         = (int) Db::name('products')->where('product_type', 'broadband')->where('status', 1)->count();
        $devTotal     = (int) Db::name('products')->where('product_type', 'device')->count();
        $devOn        = (int) Db::name('products')->where('product_type', 'device')->where('status', 1)->count();
        $productStats = [
            'total'     => $productTotal,
            'on'        => $productOn,
            'off'       => max(0, $productTotal - $productOn),
            'sim'       => $simTotal,
            'sim_on'    => $simOn,
            'sim_off'   => max(0, $simTotal - $simOn),
            'broadband' => $bbTotal,
            'bb_on'     => $bbOn,
            'bb_off'    => max(0, $bbTotal - $bbOn),
            'device'    => $devTotal,
            'device_on' => $devOn,
            'device_off'=> max(0, $devTotal - $devOn),
        ];

        // ---------- 系统规模 ----------
        $scale = [
            'products'    => (int) Db::name('products')->count(),
            'products_on' => (int) Db::name('products')->where('status', 1)->count(),
            'channels'    => $channelCount,
            'channels_on' => $channelOnCount,
            'blacklist'   => (int) Db::name('blacklists')->where('status', 1)->count(),
            'customers'   => (int) $this->orders()->distinct(true)->count('receiver_phone'),
        ];

        // ---------- 上游状态（全量，仅统计有渠道的订单）----------
        $upstream = [
            'pushed'   => (int) $this->orders()->whereNotNull('channel_id')->where('push_status', 1)->count(),
            'failed'   => (int) $this->orders()->whereNotNull('channel_id')->where('push_status', 2)->count(),
            // 待推送 = 已支付但未推送；设备/纯本地订单没有上游，不能计入
            'pending'  => (int) $this->orders()->whereNotNull('channel_id')
                ->where('push_status', 0)->where('pay_status', 1)->count(),
            'critical' => (int) $this->orders()->where('status', 5)->count(),
        ];

        $data = [
            'scope'          => DataScope::dashboardAll($request) ? 'all' : 'own',
            'today'          => $todayOrders,
            'yesterday'      => $yestOrders,
            'todayRate'      => $this->growth((float) $todayOrders, (float) $yestOrders),
            'todaySubmitted' => $todaySubmitted,
            'yesterSubmitted'=> $yestSubmitted,
            'submittedRate'  => $this->growth((float) $todaySubmitted, (float) $yestSubmitted),
            // 今日 / 昨日 收款与佣金
            'todayPay'        => $todayPay,
            'yestPay'         => $yestPay,
            'payRate'         => $this->growth($todayPay, $yestPay),
            'todayCommission' => $todayCommission,
            'yestCommission'  => $yestCommission,
            'commissionRate'  => $this->growth($todayCommission, $yestCommission),
            'periods'    => $periods,
            'compare'    => ['month' => $cmp, 'year' => $cmpYear],
            'byStatus'   => $byStatus,
            'monthly'    => $monthly,
            'daily'      => $daily,
            'productStats' => $productStats,
            'scale'      => $scale,
            'upstream'   => $upstream,
        ];
        // 概览约 30 条聚合 SQL，60 秒缓存足够；订单变化可接受最多 1 分钟延迟
        Cache::set($cacheKey, $data, 60);
        FieldPermission::sanitizeOrderPayload($data, (int) $request->adminId);
        return json_ok($data);
    }

    /**
     * 时间维度解析：本周 / 本月 / 上月 / 本年度 / 全站
     * 返回 [start, end, label]，start/end 为 null 表示不限（全站）
     */
    private function resolvePeriod(string $p): array
    {
        $now = time();
        switch ($p) {
            case 'week':
                // 本周（周一为首日）
                $mon = strtotime('monday this week', $now);
                if (date('N', $now) === '1') {
                    $mon = strtotime('today', $now);
                }
                return [date('Y-m-d 00:00:00', $mon), null, '本周'];
            case 'lastMonth':
                return [
                    date('Y-m-01 00:00:00', strtotime('first day of last month')),
                    date('Y-m-t 23:59:59', strtotime('first day of last month')),
                    '上月',
                ];
            case 'year':
                return [date('Y-01-01 00:00:00'), null, '本年度'];
            case 'all':
                return [null, null, '全站'];
            case 'month':
            default:
                return [date('Y-m-01 00:00:00'), null, '本月'];
        }
    }

    /** 时间维度合法值 */
    private const PERIODS = ['week', 'month', 'lastMonth', 'year', 'all'];

    /**
     * GET /admin/stats/productRank?period=month
     * 产品销量排行（抽屉：产品销量数据分析）
     */
    public function productRank(Request $request)
    {
        if ($deny = Rbac::guard($request, 'dashboard.view')) {
            return $deny;
        }
        $this->scopeReq = $request;
        $key = (string) $request->get('period', 'month');
        if (!in_array($key, self::PERIODS, true)) {
            $key = 'month';
        }
        [$start, $end, $label] = $this->resolvePeriod($key);

        $q = $this->orders();
        if ($start !== null) {
            $q->where('created_at', '>=', $start);
        }
        if ($end !== null) {
            $q->where('created_at', '<=', $end);
        }

        // 按产品聚合：单量 / 已提交 / 已发货 / 已激活 / 收款 / 佣金
        $rows = $q
            ->field('product_id, COUNT(*) AS cnt,'
                . ' SUM(CASE WHEN push_status = 1 THEN 1 ELSE 0 END) AS submitted,'
                . ' SUM(CASE WHEN ship_status >= 2 THEN 1 ELSE 0 END) AS shipped,'
                . ' SUM(CASE WHEN ship_status >= 2 AND active_status = 2 THEN 1 ELSE 0 END) AS active,'
                . ' SUM(CASE WHEN pay_status = 1 THEN pay_amount ELSE 0 END) AS amount,'
                . ' ' . OrderService::commissionSumSql() . ' AS comm')
            ->group('product_id')
            ->order('cnt', 'desc')
            ->select()->toArray();

        $totalOrders = 0;
        foreach ($rows as $r) {
            $totalOrders += (int) $r['cnt'];
        }

        $list = [];
        foreach ($rows as $i => $r) {
            $p = Db::name('products')
                ->where('id', (int) $r['product_id'])
                ->field('title, cover_img, product_type, operator, monthly_fee, data_general, status')
                ->find();
            $cnt = (int) $r['cnt'];
            $list[] = [
                'rank'         => $i + 1,
                'product_id'   => (int) $r['product_id'],
                'title'        => (string) ($p['title'] ?? '已删除产品'),
                'cover'        => (string) ($p['cover_img'] ?? ''),
                'product_type' => (string) ($p['product_type'] ?? 'sim'),
                'operator'     => (string) ($p['operator'] ?? ''),
                'monthly_fee'  => (string) ($p['monthly_fee'] ?? ''),
                'data_general' => (string) ($p['data_general'] ?? ''),
                'status'       => (int) ($p['status'] ?? 0),
                'orders'       => $cnt,
                'submitted'    => (int) $r['submitted'],
                'shipped'      => (int) $r['shipped'],
                'active'       => (int) $r['active'],
                'amount'       => round((float) $r['amount'], 2),
                'commission'   => round((float) $r['comm'], 2),
                'share'        => $totalOrders > 0 ? round($cnt / $totalOrders * 100, 1) : 0,
                // 三轮转化：推送成功/订单 · 发货/推送成功 · 激活/发货
                'push_rate'    => $cnt > 0 ? round((int) $r['submitted'] / $cnt * 100, 1) : 0,
                'ship_rate'    => (int) $r['submitted'] > 0
                    ? round((int) $r['shipped'] / (int) $r['submitted'] * 100, 1) : 0,
                'active_rate'  => (int) $r['shipped'] > 0
                    ? round((int) $r['active'] / (int) $r['shipped'] * 100, 1) : 0,
            ];
        }

        // 汇总
        $sum = [
            'products'   => count($list),
            'orders'     => $totalOrders,
            'submitted'  => array_sum(array_column($list, 'submitted')),
            'shipped'    => array_sum(array_column($list, 'shipped')),
            'active'     => array_sum(array_column($list, 'active')),
            'amount'     => round(array_sum(array_column($list, 'amount')), 2),
            'commission' => round(array_sum(array_column($list, 'commission')), 2),
        ];

        FieldPermission::sanitizeOrderPayload($list, (int) $request->adminId);
        FieldPermission::sanitizeOrderPayload($sum, (int) $request->adminId);
        return json_ok([
            'period'    => $key,
            'periodLabel' => $label,
            'list'      => $list,
            'summary'   => $sum,
        ]);
    }

    /**
     * GET /admin/stats/channelAnalysis?period=month
     * 上游渠道数据分析（抽屉：对接渠道的数据情况）
     */
    public function channelAnalysis(Request $request)
    {
        if ($deny = Rbac::guard($request, 'dashboard.view')) {
            return $deny;
        }
        $this->scopeReq = $request;
        $key = (string) $request->get('period', 'month');
        if (!in_array($key, self::PERIODS, true)) {
            $key = 'month';
        }
        [$start, $end, $label] = $this->resolvePeriod($key);

        $channels = Db::name('channels')
            ->field('id, code, name, status')
            ->order('id', 'asc')->select()->toArray();

        $list = [];
        $sumOrders = 0;
        foreach ($channels as $c) {
            $cid = (int) $c['id'];
            $base = function () use ($cid, $start, $end) {
                $x = $this->orders()->where('channel_id', $cid);
                if ($start !== null) {
                    $x->where('created_at', '>=', $start);
                }
                if ($end !== null) {
                    $x->where('created_at', '<=', $end);
                }
                return $x;
            };

            $orders     = (int) $base()->count();
            // 推送成功统一用 push_status=1（与概览、产品排行同口径）
            $submitted  = (int) $base()->where('push_status', 1)->count();
            $shipped    = (int) $base()->where('ship_status', '>=', 2)->count();
            $active     = (int) $base()->where('ship_status', '>=', 2)->where('active_status', 2)->count();
            $failed     = (int) $base()->whereIn('status', [4, 5])->count();
            $amount     = round((float) $base()->where('pay_status', 1)->sum('pay_amount'), 2);
            $commission = round((float) $base()
                ->where('pay_status', 1)
                ->whereNotIn('status', OrderService::COMMISSION_EXCLUDE_STATUS)
                ->sum('commission'), 2);

            // 该渠道当期调用的上游接口次数（排查对接是否正常）
            $calls = 0;
            if ($start !== null) {
                $calls = (int) Db::name('channel_logs')
                    ->where('channel_id', $cid)->where('created_at', '>=', $start)->count();
            } else {
                $calls = (int) Db::name('channel_logs')->where('channel_id', $cid)->count();
            }

            $sumOrders += $orders;

            $list[] = [
                'id'          => $cid,
                'code'        => (string) $c['code'],
                'name'        => (string) $c['name'],
                'status'      => (int) $c['status'],
                'products'    => (int) Db::name('products')->where('channel_id', $cid)->count(),
                'orders'      => $orders,
                'submitted'   => $submitted,
                'shipped'     => $shipped,
                'active'      => $active,
                'failed'      => $failed,
                'amount'      => $amount,
                'commission'  => $commission,
                'calls'       => $calls,
                // 三轮转化：推送成功/订单 · 发货/推送成功 · 激活/发货
                'push_rate'   => $orders > 0 ? round($submitted / $orders * 100, 1) : 0,
                'ship_rate'   => $submitted > 0 ? round($shipped / $submitted * 100, 1) : 0,
                'active_rate' => $shipped > 0 ? round($active / $shipped * 100, 1) : 0,
                'fail_rate'   => $orders > 0 ? round($failed / $orders * 100, 1) : 0,
                'avg_amount'  => $orders > 0 ? round($amount / $orders, 2) : 0,
            ];
        }

        // 按单量倒序，便于一眼看出主力渠道
        usort($list, fn($a, $b) => $b['orders'] <=> $a['orders']);
        foreach ($list as $i => &$row) {
            $row['share'] = $sumOrders > 0 ? round($row['orders'] / $sumOrders * 100, 1) : 0;
        }
        unset($row);

        $sum = [
            'channels'   => count($list),
            'channelsOn' => array_sum(array_map(fn($r) => $r['status'] === 1 ? 1 : 0, $list)),
            'products'   => array_sum(array_column($list, 'products')),
            'orders'     => $sumOrders,
            'submitted'  => array_sum(array_column($list, 'submitted')),
            'shipped'    => array_sum(array_column($list, 'shipped')),
            'active'     => array_sum(array_column($list, 'active')),
            'failed'     => array_sum(array_column($list, 'failed')),
            'amount'     => round(array_sum(array_column($list, 'amount')), 2),
            'commission' => round(array_sum(array_column($list, 'commission')), 2),
            'calls'      => array_sum(array_column($list, 'calls')),
        ];

        // 整体转化率（同样是三轮口径）
        $sum['push_rate']   = $sum['orders'] > 0 ? round($sum['submitted'] / $sum['orders'] * 100, 1) : 0;
        $sum['ship_rate']   = $sum['submitted'] > 0 ? round($sum['shipped'] / $sum['submitted'] * 100, 1) : 0;
        $sum['active_rate'] = $sum['shipped'] > 0 ? round($sum['active'] / $sum['shipped'] * 100, 1) : 0;

        FieldPermission::sanitizeOrderPayload($list, (int) $request->adminId);
        FieldPermission::sanitizeOrderPayload($sum, (int) $request->adminId);
        if (!FieldPermission::canUpstreamInfo((int) $request->adminId)) {
            foreach ($list as &$row) {
                $row['name'] = '渠道 #' . (int) ($row['id'] ?? 0);
                $row['code'] = '';
            }
            unset($row);
        }
        return json_ok([
            'period'      => $key,
            'periodLabel' => $label,
            'list'        => $list,
            'summary'     => $sum,
        ]);
    }

}
