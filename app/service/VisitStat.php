<?php
declare(strict_types=1);

namespace app\service;

use DateTimeImmutable;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

/**
 * C 端页面访问日聚合
 *
 * 设计原则（见 AGENTS.md「网站访问统计」）：
 *   - 只落一张日聚合表，不存任何访问明细；
 *   - 每次上报按「日期 + 维度」做原子累加；
 *   - 维度：全站 total / 产品 product / 推广用户 shop_user / 销售渠道 channel；
 *   - 页面：首页 / 产品详情 / 下单页 / 支付页 / 结果页；
 *   - 转化：首页→产品、产品→下单、下单→支付、下单→结果、支付→结果。
 *
 * 该服务不做权限判断，权限由控制器负责。
 */
final class VisitStat
{
    public const PAGES = ['home', 'product', 'order', 'pay', 'result'];

    /** 页面 → 计数字段 */
    public const PAGE_FIELDS = [
        'home'    => 'home_pv',
        'product' => 'product_pv',
        'order'   => 'order_pv',
        'pay'     => 'pay_pv',
        'result'  => 'result_pv',
    ];

    /** 合法页面跳转 → 转化字段 */
    public const TRANSITIONS = [
        'home>product'  => 'home_to_product',
        'product>order' => 'product_to_order',
        'order>pay'     => 'order_to_pay',
        'order>result'  => 'order_to_result',
        'pay>result'    => 'pay_to_result',
    ];

    /** 全部计数字段（顺序即建表顺序） */
    public const COUNTERS = [
        'home_pv', 'product_pv', 'order_pv', 'pay_pv', 'result_pv',
        'home_to_product', 'product_to_order', 'order_to_pay', 'order_to_result', 'pay_to_result',
    ];

    /** 单次上报最多事件数，避免恶意大包 */
    public const MAX_EVENTS = 30;

    /** 单 IP 10 分钟最多上报次数（每次最多 30 事件，足够正常站点） */
    private const IP_LIMIT = 1200;
    private const IP_WINDOW = 600;

    /**
     * 写入一批访问事件
     *
     * @param array $events 前端上报的 events 数组
     * @return int 实际接受的事件数
     */
    public static function report(array $events): int
    {
        if (!$events) {
            return 0;
        }

        $events = array_slice($events, 0, self::MAX_EVENTS);

        // 先收集所有推广码，批量解析，避免每条事件查一次库
        $shopCodes = [];
        $channelCodes = [];
        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }
            $u = self::normalizeCode($event['u'] ?? '', 16);
            $c = self::normalizeCode($event['c'] ?? '', 32);
            if ($u !== '') {
                $shopCodes[$u] = true;
            }
            if ($c !== '') {
                $channelCodes[$c] = true;
            }
        }
        $shopMap = self::resolveShopCodes(array_keys($shopCodes));
        $channelMap = self::resolveChannelCodes(array_keys($channelCodes));

        /** @var array<string, array<string, int|string>> $rows */
        $rows = [];
        $accepted = 0;
        $today = date('Y-m-d');

        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }

            $page = strtolower(trim((string) ($event['p'] ?? '')));
            if (!in_array($page, self::PAGES, true)) {
                continue;
            }

            $from = strtolower(trim((string) ($event['f'] ?? '')));
            if ($from !== '' && !in_array($from, self::PAGES, true)) {
                $from = '';
            }
            if ($from === $page) {
                $from = '';
            }
            $transition = $from !== '' ? (self::TRANSITIONS[$from . '>' . $page] ?? '') : '';

            $productId = max(0, (int) ($event['pid'] ?? 0));
            $u = self::normalizeCode($event['u'] ?? '', 16);
            $c = self::normalizeCode($event['c'] ?? '', 32);
            $shopId = $u !== '' ? (int) ($shopMap[$u] ?? 0) : 0;
            $channelId = $c !== '' ? (int) ($channelMap[$c] ?? 0) : 0;

            $date = self::eventDate($event['t'] ?? 0, $today);
            $pageField = self::PAGE_FIELDS[$page];

            // 全站维度：所有页面都计数
            self::bump($rows, $date, 'total', 0, $pageField, $transition);

            // 产品维度：首页不计入产品访问；从支付页/结果页开始没有产品上下文时只进全站
            if ($productId > 0 && $page !== 'home') {
                self::bump($rows, $date, 'product', $productId, $pageField, $transition);
            }

            if ($shopId > 0) {
                self::bump($rows, $date, 'shop_user', $shopId, $pageField, $transition);
            }

            if ($channelId > 0) {
                self::bump($rows, $date, 'channel', $channelId, $pageField, $transition);
            }

            $accepted++;
        }

        if ($rows) {
            self::upsert(array_values($rows));
        }

        return $accepted;
    }

    /**
     * 单 IP 限频。返回 false 时静默丢弃，不向前端暴露限制细节。
     */
    public static function allowReport(string $ip): bool
    {
        $ip = trim($ip) !== '' ? trim($ip) : '0.0.0.0';
        $bucket = (int) floor(time() / self::IP_WINDOW);
        $key = 'visit_report:' . md5($ip) . ':' . $bucket;
        try {
            $cache = Cache::store('file');
            $count = (int) $cache->get($key, 0);
            if ($count >= self::IP_LIMIT) {
                return false;
            }
            $cache->set($key, $count + 1, self::IP_WINDOW + 60);
            return true;
        } catch (\Throwable $e) {
            // 统计不是关键路径，缓存不可用时放行，不要影响用户浏览
            Log::warning('[visit] 限频缓存不可用：' . $e->getMessage());
            return true;
        }
    }

    /**
     * 校验并规范化日期范围
     *
     * @return array{0:string,1:string}
     */
    public static function range(mixed $start, mixed $end): array
    {
        $today = date('Y-m-d');
        $s = self::normalizeDate($start);
        $e = self::normalizeDate($end);
        $s ??= date('Y-m-d', strtotime('-6 days'));
        $e ??= $today;

        if ($s > $e) {
            [$s, $e] = [$e, $s];
        }
        if ($e > $today) {
            $e = $today;
        }
        if ($s > $e) {
            $s = $e;
        }
        // 最多 366 天，防止一次拉全历史拖慢查询
        $min = date('Y-m-d', strtotime($e . ' -365 days'));
        if ($s < $min) {
            $s = $min;
        }
        return [$s, $e];
    }

    /**
     * 汇总某个维度在日期区间内的计数
     *
     * @param string $type total / product / shop_user / channel
     */
    public static function summary(string $type, int $id, string $start, string $end): array
    {
        $row = Db::name('visit_daily_stats')
            ->where('dimension_type', $type)
            ->where('dimension_id', $id)
            ->whereBetween('stat_date', [$start, $end])
            ->field(self::sumFields())
            ->find();

        return self::normalizeRow($row);
    }

    /**
     * 按日趋势（缺数据的日期补零）
     *
     * @return array<int, array<string, int|string>>
     */
    public static function trend(string $type, int $id, string $start, string $end): array
    {
        $rows = Db::name('visit_daily_stats')
            ->where('dimension_type', $type)
            ->where('dimension_id', $id)
            ->whereBetween('stat_date', [$start, $end])
            ->field('stat_date,' . self::sumFields())
            ->group('stat_date')
            ->select()
            ->toArray();

        $byDate = [];
        foreach ($rows as $row) {
            $byDate[(string) $row['stat_date']] = self::normalizeRow($row);
        }

        $out = [];
        $cur = new DateTimeImmutable($start);
        $last = new DateTimeImmutable($end);
        while ($cur <= $last) {
            $date = $cur->format('Y-m-d');
            $out[] = ['date' => $date] + ($byDate[$date] ?? self::normalizeRow(null));
            $cur = $cur->modify('+1 day');
        }
        return $out;
    }

    /**
     * 维度明细（产品 / 店铺用户 / 销售渠道）
     *
     * @param int $ownId >0 时只查该推广用户（没有 visit.view.all 的普通用户）
     * @return array{list: array, total: int, page: int, pageSize: int}
     */
    public static function dimensions(
        string $type,
        string $start,
        string $end,
        string $keyword,
        string $sort,
        string $order,
        int $page,
        int $pageSize,
        int $ownId = 0
    ): array {
        $type = in_array($type, ['product', 'shop_user', 'channel'], true) ? $type : 'product';
        $keyword = trim($keyword);
        $page = max(1, $page);
        $pageSize = min(50, max(5, $pageSize));

        $join = match ($type) {
            'product'  => ['products p', 'p.id = v.dimension_id', 'p'],
            'shop_user' => ['admins a', 'a.id = v.dimension_id', 'a'],
            default    => ['sales_channels s', 's.id = v.dimension_id', 's'],
        };

        $make = function () use ($type, $start, $end, $keyword, $join, $ownId) {
            $q = Db::name('visit_daily_stats')
                ->alias('v')
                ->where('v.dimension_type', $type)
                ->where('v.dimension_id', '>', 0)
                ->whereBetween('v.stat_date', [$start, $end])
                ->leftJoin($join[0], $join[1]);

            if ($ownId > 0) {
                $q->where('v.dimension_id', $ownId);
            }

            if ($keyword !== '') {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $keyword) . '%';
                $kwId = ctype_digit($keyword) ? (int) $keyword : 0;
                $q->where(function ($w) use ($type, $like, $keyword, $kwId) {
                    if ($type === 'product') {
                        $w->whereLike('p.title', $like);
                        if ($kwId > 0) {
                            $w->whereOr('p.id', $kwId);
                        }
                    } elseif ($type === 'shop_user') {
                        $w->whereLike('a.name', $like)
                            ->whereOr('a.username', $like)
                            ->whereOr('a.shop_code', $keyword);
                    } else {
                        $w->whereLike('s.name', $like)->whereOr('s.code', $keyword);
                    }
                });
            }

            return $q;
        };

        $total = (int) ($make()
            ->field('COUNT(DISTINCT v.dimension_id) AS total')
            ->find()['total'] ?? 0);

        $sortMap = [
            'visits'     => 'SUM(v.home_pv + v.product_pv + v.order_pv + v.pay_pv + v.result_pv)',
            'home_pv'    => 'SUM(v.home_pv)',
            'product_pv' => 'SUM(v.product_pv)',
            'order_pv'   => 'SUM(v.order_pv)',
            'pay_pv'     => 'SUM(v.pay_pv)',
            'result_pv'  => 'SUM(v.result_pv)',
        ];
        $sortSql = $sortMap[$sort] ?? $sortMap['visits'];
        $dir = strtolower($order) === 'asc' ? 'ASC' : 'DESC';

        $rows = $make()
            ->field('v.dimension_id,' . self::sumFields('v.'))
            ->group('v.dimension_id')
            ->orderRaw($sortSql . ' ' . $dir . ', v.dimension_id DESC')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $ids = array_map(static fn($r) => (int) $r['dimension_id'], $rows);
        $meta = self::loadMeta($type, $ids);

        $list = [];
        foreach ($rows as $row) {
            $id = (int) $row['dimension_id'];
            $item = ['dimension_id' => $id] + self::normalizeRow($row);
            $m = $meta[$id] ?? [];
            if ($type === 'product') {
                $item['title'] = (string) ($m['title'] ?? '');
                $item['product_type'] = (string) ($m['product_type'] ?? '');
                $item['operator'] = (string) ($m['operator'] ?? '');
                $item['status'] = isset($m['status']) ? (int) $m['status'] : null;
            } elseif ($type === 'shop_user') {
                $item['name'] = (string) ($m['name'] ?? '');
                $item['username'] = (string) ($m['username'] ?? '');
                $item['shop_code'] = (string) ($m['shop_code'] ?? '');
                $item['status'] = isset($m['status']) ? (int) $m['status'] : null;
            } else {
                $item['name'] = (string) ($m['name'] ?? '');
                $item['code'] = (string) ($m['code'] ?? '');
                $item['status'] = isset($m['status']) ? (int) $m['status'] : null;
            }
            $list[] = $item;
        }

        return compact('list', 'total', 'page', 'pageSize');
    }

    /** 某日某维度累加一个页面和一个转化 */
    private static function bump(
        array &$rows,
        string $date,
        string $type,
        int $id,
        string $pageField,
        string $transition
    ): void {
        $key = $date . '|' . $type . '|' . $id;
        if (!isset($rows[$key])) {
            $row = [
                'stat_date'      => $date,
                'dimension_type' => $type,
                'dimension_id'   => $id,
            ];
            foreach (self::COUNTERS as $field) {
                $row[$field] = 0;
            }
            $rows[$key] = $row;
        }
        $rows[$key][$pageField] = (int) $rows[$key][$pageField] + 1;
        if ($transition !== '') {
            $rows[$key][$transition] = (int) $rows[$key][$transition] + 1;
        }
    }

    /** 批量 upsert，按唯一键累加 */
    private static function upsert(array $rows): void
    {
        $duplicate = [];
        foreach (self::COUNTERS as $field) {
            $duplicate[$field] = Db::raw('`' . $field . '` + VALUES(`' . $field . '`)');
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            try {
                Db::name('visit_daily_stats')->duplicate($duplicate)->insertAll($chunk);
            } catch (\Throwable $e) {
                Log::error('[visit] 写入统计失败：' . $e->getMessage());
            }
        }
    }

    /** 解析店铺标识码 → admin id */
    private static function resolveShopCodes(array $codes): array
    {
        if (!$codes) {
            return [];
        }
        $rows = Db::name('admins')
            ->whereIn('shop_code', $codes)
            ->field('id,shop_code')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $code = strtolower((string) $row['shop_code']);
            if ($code !== '') {
                $map[$code] = (int) $row['id'];
            }
        }
        return $map;
    }

    /** 解析销售渠道 code → sales_channels id */
    private static function resolveChannelCodes(array $codes): array
    {
        if (!$codes) {
            return [];
        }
        $rows = Db::name('sales_channels')
            ->whereIn('code', $codes)
            ->field('id,code')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $code = strtolower((string) $row['code']);
            if ($code !== '') {
                $map[$code] = (int) $row['id'];
            }
        }
        return $map;
    }

    /** 维度名称（当前名称，改名后历史统计也显示新名称） */
    private static function loadMeta(string $type, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $rows = match ($type) {
            'product' => Db::name('products')->whereIn('id', $ids)
                ->field('id,title,product_type,operator,status')->select()->toArray(),
            'shop_user' => Db::name('admins')->whereIn('id', $ids)
                ->field('id,username,name,shop_code,status')->select()->toArray(),
            default => Db::name('sales_channels')->whereIn('id', $ids)
                ->field('id,name,code,status')->select()->toArray(),
        };
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['id']] = $row;
        }
        return $map;
    }

    /** 事件时间：只接受最近 10 分钟内的客户端时间，避免伪造历史日期 */
    private static function eventDate(mixed $timestamp, string $today): string
    {
        $ts = (int) $timestamp;
        if ($ts <= 0) {
            return $today;
        }
        // 前端传毫秒；兼容秒
        $sec = $ts > 9999999999 ? (int) floor($ts / 1000) : $ts;
        $now = time();
        if ($sec < $now - 600 || $sec > $now + 60) {
            return $today;
        }
        $date = date('Y-m-d', $sec);
        // 客户端时钟略快时可能跨到明天，禁止写入未来日期
        return $date > $today ? $today : $date;
    }

    private static function normalizeCode(mixed $value, int $maxLen): string
    {
        $code = strtolower(trim((string) $value));
        if ($code === '' || strlen($code) > $maxLen) {
            return '';
        }
        return preg_match('/^[a-z0-9_-]+$/', $code) === 1 ? $code : '';
    }

    private static function normalizeDate(mixed $value): ?string
    {
        $value = trim((string) $value);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return null;
        }
        $y = (int) $m[1];
        $mo = (int) $m[2];
        $d = (int) $m[3];
        if ($y < 2000 || $y > 2100 || !checkdate($mo, $d, $y)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    private static function sumFields(string $prefix = ''): string
    {
        $parts = [];
        foreach (self::COUNTERS as $field) {
            $parts[] = 'COALESCE(SUM(' . $prefix . $field . '),0) AS ' . $field;
        }
        return implode(',', $parts);
    }

    private static function normalizeRow(?array $row): array
    {
        $out = [];
        foreach (self::COUNTERS as $field) {
            $out[$field] = (int) ($row[$field] ?? 0);
        }
        $out['total_pv'] = $out['home_pv'] + $out['product_pv'] + $out['order_pv']
            + $out['pay_pv'] + $out['result_pv'];
        return $out;
    }
}
