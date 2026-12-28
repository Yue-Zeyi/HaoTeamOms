<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\Rbac;
use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\http\ChannelHttpException;
use app\service\ImageStore;
use app\service\ProductType;
use think\facade\Db;
use think\Request;

/**
 * 产品管理：本地 CRUD + 上游产品导入
 */
class Product extends BaseController
{
    /** GET /admin/product/list 分页 + 筛选 */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'product.view')) {
            return $deny;
        }
        $query = Db::name('products');

        // 独立字段筛选（支持多条件组合）
        $title = trim((string) $request->get('title', ''));
        if ($title !== '') {
            $query->whereLike('title', "%{$title}%");
        }
        $productCode = trim((string) $request->get('productCode', ''));
        if ($productCode !== '') {
            $query->whereLike('channel_product_code', "%{$productCode}%");
        }
        /**
         * 关键词：标题 / 描述（subtitle）/ 卖点标签 模糊匹配
         *
         * 上游编码有独立的精确/模糊筛选框（productCode），不并进关键词，
         * 否则搜「567」会同时命中编码与标题，结果不可控。
         * selling_points 是 JSON 数组，LIKE 匹配足够（数据量小、非主查询）。
         */
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $like = "%{$keyword}%";
                $q->whereLike('title', $like)
                  ->whereOr('subtitle', 'like', $like)
                  ->whereOr('selling_points', 'like', $like);
            });
        }
        foreach (['status' => 0, 'product_type' => 1, 'channel_id' => 0] as $field => $isString) {
            $val = $request->get($field);
            if ($val !== null && $val !== '') {
                $query->where($field, $isString ? (string) $val : (int) $val);
            }
        }
        // 运营商：号卡/宽带按单值匹配，设备按支持运营商数组匹配
        $operator = (string) $request->get('operator', '');
        if ($operator !== '' && isset(ProductType::OPERATORS[$operator])) {
            $query->where(function ($q) use ($operator) {
                $q->where('operator', $operator)
                  ->whereOrRaw('JSON_CONTAINS(`supported_operators`, ?)', [json_encode($operator)]);
            });
        }
        // 结算模式 / 是否需三照 / 是否需选号 / 来源类型
        foreach (['rebateType' => 'rebate_type', 'needPhoto' => 'need_idcard_photos',
                  'needSelect' => 'need_select_number', 'sourceType' => 'source_type'] as $param => $field) {
            $val = $request->get($param, '');
            if ($val !== '' && $val !== null) {
                $query->where($field, (int) $val);
            }
        }
        // 月租区间
        $feeMin = (string) $request->get('feeMin', '');
        $feeMax = (string) $request->get('feeMax', '');
        if ($feeMin !== '') {
            $query->where('monthly_fee', '>=', (float) $feeMin);
        }
        if ($feeMax !== '') {
            $query->where('monthly_fee', '<=', (float) $feeMax);
        }
        // 佣金区间
        $cMin = (string) $request->get('commissionMin', '');
        $cMax = (string) $request->get('commissionMax', '');
        if ($cMin !== '') {
            $query->where('upstream_commission', '>=', (float) $cMin);
        }
        if ($cMax !== '') {
            $query->where('upstream_commission', '<=', (float) $cMax);
        }
        // ---- 以下为「产品管理」筛选完善新增 ----

        // 下单验证方式：0无 1短信 2三要素 3两者都要
        $verifyMode = (string) $request->get('verifyMode', '');
        if ($verifyMode !== '') {
            $query->where('verify_mode', (int) $verifyMode);
        }

        // 第四照：1需要 0不需要
        $needPhoto4 = (string) $request->get('needPhoto4', '');
        if ($needPhoto4 !== '') {
            $query->where('need_photo4', (int) $needPhoto4);
        }

        // 归属地（模糊）
        $location = trim((string) $request->get('location', ''));
        if ($location !== '') {
            $query->whereLike('location_desc', "%{$location}%");
        }

        // 可发省份
        // 语义：全国可发（service_regions 为 NULL 或空对象）也算命中，
        // 因为运营问的是「这个省能卖哪些产品」，全国可发的当然能卖。
        // JSON_CONTAINS_PATH 用于判断是否明确包含该省。
        $province = trim((string) $request->get('province', ''));
        if ($province !== '') {
            // service_regions 的 key 是国标 6 位省码；前端传省名时先转码（也兼容直接传 6 位码）
            $pcode = preg_match('/^\d{6}$/', $province)
                ? $province
                : (\app\service\Region::codeByName($province, 1)
                    ?: \app\service\Region::codeByShortName($province, 1));
            if ($pcode !== '') {
                $path = '$."' . $pcode . '"';
                $query->where(function ($q) use ($path) {
                    $q->whereNull('service_regions')
                      ->whereOr('service_regions', '')
                      ->whereOr('service_regions', '[]')
                      ->whereOr('service_regions', '{}')
                      ->whereOrRaw('JSON_LENGTH(service_regions) = 0')
                      ->whereOrRaw('JSON_CONTAINS_PATH(service_regions, "one", ?)', [$path]);
                });
            }
        }

        // 客户年龄：产品能覆盖该年龄即可（区间重叠判定，不是简单的 >= / <=）
        $age = (string) $request->get('age', '');
        if ($age !== '') {
            $a = (int) $age;
            // age_min 为空视为不限下限，age_max 为空视为不限上限
            $query->where(function ($q) use ($a) {
                $q->whereNull('age_min')->whereOr('age_min', '<=', $a);
            })->where(function ($q) use ($a) {
                $q->whereNull('age_max')->whereOr('age_max', '>=', $a);
            });
        }

        // 销售价区间（0=免费申领）
        $priceMin = (string) $request->get('priceMin', '');
        $priceMax = (string) $request->get('priceMax', '');
        if ($priceMin !== '') {
            $query->where('sale_price', '>=', (float) $priceMin);
        }
        if ($priceMax !== '') {
            $query->where('sale_price', '<=', (float) $priceMax);
        }

        // 创建时间区间
        $createdStart = trim((string) $request->get('createdStart', ''));
        $createdEnd = trim((string) $request->get('createdEnd', ''));
        if ($createdStart !== '') {
            $query->where('created_at', '>=', $createdStart . ' 00:00:00');
        }
        if ($createdEnd !== '') {
            $query->where('created_at', '<=', $createdEnd . ' 23:59:59');
        }

        // 定时下架：1已设置 / 0未设置
        $hasTakeDown = (string) $request->get('hasTakeDown', '');
        if ($hasTakeDown === '1') {
            $query->whereNotNull('take_down_time');
        } elseif ($hasTakeDown === '0') {
            $query->whereNull('take_down_time');
        }

        // 开放 API：1已开放 / 0未开放
        $openapiEnabled = (string) $request->get('openapiEnabled', '');
        if (in_array($openapiEnabled, ['0', '1'], true)) {
            $query->where('openapi_enabled', (int) $openapiEnabled);
        }

        $page    = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('pageSize', 15)));

        $total = (clone $query)->count();
        $rows  = $query->order('is_top', 'desc')->order('sort', 'desc')->order('id', 'desc')
            ->page($page, $pageSize)
            ->field($this->listFields())
            ->select();

        // 整页批量补齐：渠道名 / 订单表现 / 访问量，避免逐行查询
        $rowArray = $rows->toArray();
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r['id'] ?? 0),
            $rowArray
        ))));
        $channelIds = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r['channel_id'] ?? 0),
            $rowArray
        ))));
        $channelMap = $channelIds
            ? Db::name('channels')->whereIn('id', $channelIds)->column('name', 'id')
            : [];
        $performanceMap = $this->productPerformanceMap($ids);

        $list = $rows->each(function (&$row) use ($channelMap, $performanceMap) {
            $id = (int) $row['id'];
            $row['selling_points'] = $this->decode($row['selling_points'] ?? null);
            $row['supported_operators'] = ProductType::normalizeOperators($row['supported_operators'] ?? null);
            $row['cover_img']      = (string) ($row['cover_img'] ?? '');
            $row['rebateText']     = [1 => '月返', 2 => '秒返'][(int) ($row['rebate_type'] ?? 0)] ?? '';
            $row['statusText']     = [0 => '草稿', 1 => '上架', 2 => '下架'][(int) $row['status']] ?? '';
            $row['typeText']       = ProductType::label((string) ($row['product_type'] ?? ''));
            $row['sourceText']     = (int) $row['source_type'] === 2 ? '上游导入' : '本地创建';
            $row['operatorText']   = ProductType::isDevice((string) ($row['product_type'] ?? ''))
                ? ProductType::operatorsText($row['supported_operators'])
                : (ProductType::OPERATORS[$row['operator'] ?? ''] ?? '');
            $channelId = (int) ($row['channel_id'] ?? 0);
            $row['channelName'] = $channelId > 0 ? (string) ($channelMap[$channelId] ?? '') : '';

            $perf = $performanceMap[$id] ?? [];
            $orders = (int) ($perf['orders'] ?? 0);
            $visits = (int) ($perf['visits'] ?? 0);
            $trackedOrders = (int) ($perf['tracked_orders'] ?? 0);
            $paidTotal = (int) ($perf['paid_total'] ?? 0);
            $refunded = (int) ($perf['refunded'] ?? 0);
            $shipped = (int) ($perf['shipped'] ?? 0);
            $active = (int) ($perf['active'] ?? 0);
            $exceptions = (int) ($perf['exceptions'] ?? 0);
            $row['orders_total']   = $orders;
            $row['shipped_total']  = $shipped;
            $row['active_total']   = $active;
            $row['visits_total']   = $visits;
            $row['conversion_rate'] = $visits >= 5 ? min(100.0, round($trackedOrders / $visits * 100, 1)) : null;
            $row['refund_rate']     = $paidTotal > 0 ? round($refunded / $paidTotal * 100, 1) : null;
            $row['exception_rate']  = $orders > 0 ? round($exceptions / $orders * 100, 1) : null;
            unset($row['upstream_raw']);
            return $row;
        });

        return json_ok(['list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /admin/product/detail?id= */
    public function detail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'product.view')) {
            return $deny;
        }
        $row = Db::name('products')->where('id', (int) $request->get('id', 0))->find();
        if (!$row) {
            return json_fail(404, '产品不存在');
        }
        foreach (['selling_points', 'service_regions', 'supported_operators', 'upstream_raw'] as $f) {
            $row[$f] = $this->decode($row[$f] ?? null);
        }
        $row['supported_operators'] = ProductType::normalizeOperators($row['supported_operators'] ?? null);
        // 老数据可能已经存了未净化 HTML，输出前再净化一次
        foreach (['activation_desc', 'first_charge_desc', 'delivery_desc', 'detail_content', 'popup_content'] as $richField) {
            if (array_key_exists($richField, $row) && $row[$richField] !== null) {
                $row[$richField] = \app\service\HtmlSanitizer::clean((string) $row[$richField]);
            }
        }

        // 派生展示字段：详情弹窗直接消费，产品页/订单页不用各自再拼一遍
        $row['rebateText']   = [1 => '月返', 2 => '秒返'][(int) ($row['rebate_type'] ?? 0)] ?? '';
        $row['statusText']   = [0 => '草稿', 1 => '上架', 2 => '下架'][(int) ($row['status'] ?? 0)] ?? '';
        $row['typeText']     = ProductType::label((string) ($row['product_type'] ?? ''));
        $row['sourceText']   = (int) ($row['source_type'] ?? 0) === 2 ? '上游导入' : '本地创建';
        $row['operatorText'] = ProductType::isDevice((string) ($row['product_type'] ?? ''))
            ? ProductType::operatorsText($row['supported_operators'])
            : (ProductType::OPERATORS[$row['operator'] ?? ''] ?? '');
        $row['channelName']  = (int) ($row['channel_id'] ?? 0) > 0
            ? (string) (Db::name('channels')->where('id', (int) $row['channel_id'])->value('name') ?? '')
            : '';

        return json_ok($row);
    }

    /**
     * POST /admin/product/clone {id}
     * 克隆产品为草稿：复制全部配置，标题追加「（副本）」，销量归零
     */
    public function clone(Request $request)
    {
        $id = (int) $request->post('id', 0);
        $row = Db::name('products')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '产品不存在');
        }

        $originalTitle = (string) $row['title'];
        unset($row['id'], $row['created_at'], $row['updated_at']);
        $row['title'] = mb_substr($originalTitle, 0, 96) . '（副本）';
        $row['status'] = 0;
        $row['sold_count'] = 0;
        $row['is_top'] = 0;
        $row['take_down_time'] = null;
        $row['created_at'] = date('Y-m-d H:i:s');
        $row['updated_at'] = $row['created_at'];

        $newId = (int) Db::name('products')->insertGetId($row);
        \app\service\AuditLog::write($request, 'product.clone', '克隆产品', [
            'source_id' => $id,
            'source_title' => $originalTitle,
            'new_id' => $newId,
        ], ['category' => 'product', 'target_type' => 'product', 'target_id' => $newId]);

        return json_ok(['id' => $newId, 'title' => $row['title']], '已克隆为草稿');
    }

    /**
     * POST /admin/product/top {id, is_top}
     * 设置/取消 C 端置顶
     */
    public function top(Request $request)
    {
        $id = (int) $request->post('id', 0);
        $isTop = (int) $request->post('is_top', 0) === 1 ? 1 : 0;
        $row = Db::name('products')->where('id', $id)->field('id, title')->find();
        if (!$row) {
            return json_fail(404, '产品不存在');
        }
        Db::name('products')->where('id', $id)->update([
            'is_top' => $isTop,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        \app\service\AuditLog::write($request, 'product.top', $isTop ? '置顶产品' : '取消产品置顶', [
            'title' => (string) $row['title'],
            'is_top' => $isTop,
        ], ['category' => 'product', 'target_type' => 'product', 'target_id' => $id]);

        return json_ok(['is_top' => $isTop], $isTop ? '已置顶，C端将优先展示' : '已取消置顶');
    }

    /**
     * POST /admin/product/sortMove {id, action: up|down|top|bottom}
     * 单产品排序：上移/下移在当前分组内重排；置顶/移到底部跨分组。
     */
    public function sortMove(Request $request)
    {
        $id = (int) $request->post('id', 0);
        $action = trim((string) $request->post('action', ''));
        if (!in_array($action, ['up', 'down', 'top', 'bottom'], true)) {
            return json_fail(422, '不支持的排序操作');
        }
        $row = Db::name('products')->where('id', $id)->field('id,title,is_top,sort')->find();
        if (!$row) {
            return json_fail(404, '产品不存在');
        }
        $now = date('Y-m-d H:i:s');
        $isTop = (int) $row['is_top'];

        if ($action === 'top' || $action === 'bottom') {
            $targetTop = $action === 'top' ? 1 : 0;
            $max = (int) Db::name('products')->where('is_top', $targetTop)->max('sort');
            $min = (int) Db::name('products')->where('is_top', $targetTop)->min('sort');
            $newSort = $action === 'top' ? $max + 10 : $min - 10;
            Db::name('products')->where('id', $id)->update([
                'is_top' => $targetTop,
                'sort' => $newSort,
                'updated_at' => $now,
            ]);
            $isTop = $targetTop;
        } else {
            // 只在同一分组内移动：置顶组 / 普通组，避免上移直接穿过置顶区
            $ids = Db::name('products')
                ->where('is_top', $isTop)
                ->order('sort', 'desc')->order('id', 'desc')
                ->column('id');
            $ids = array_values(array_map('intval', $ids));
            $index = array_search($id, $ids, true);
            if ($index === false) {
                return json_fail(404, '产品不存在');
            }
            $target = $action === 'up' ? $index - 1 : $index + 1;
            if ($target < 0 || $target >= count($ids)) {
                return json_ok([
                    'id' => $id,
                    'sort' => (int) $row['sort'],
                    'is_top' => $isTop,
                ], '已经到分组边界');
            }
            [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
            $this->reassignSortGroup($ids);
        }

        $fresh = Db::name('products')->where('id', $id)->field('id,is_top,sort')->find();
        \app\service\AuditLog::write($request, 'product.sort', '调整产品排序', [
            'title' => (string) $row['title'],
            'action' => $action,
            'is_top' => (int) ($fresh['is_top'] ?? 0),
            'sort' => (int) ($fresh['sort'] ?? 0),
        ], ['category' => 'product', 'target_type' => 'product', 'target_id' => $id]);

        return json_ok([
            'id' => $id,
            'sort' => (int) ($fresh['sort'] ?? 0),
            'is_top' => (int) ($fresh['is_top'] ?? 0),
        ], '排序已更新');
    }

    /**
     * POST /admin/product/sortBatch {ids, action: top|untop|first|last|set_sort, sort?}
     * 批量排序：置顶/取消置顶/移到最前/最后/统一排序值。
     */
    public function sortBatch(Request $request)
    {
        $ids = $this->batchIds($request);
        $action = trim((string) $request->post('action', ''));
        if ($ids === []) {
            return json_fail(422, '请先选择产品');
        }
        if (!in_array($action, ['top', 'untop', 'first', 'last', 'set_sort'], true)) {
            return json_fail(422, '不支持的排序操作');
        }
        $rows = Db::name('products')->whereIn('id', $ids)
            ->field('id,title,is_top,sort')->select()->toArray();
        if ($rows === []) {
            return json_fail(404, '产品不存在');
        }
        $now = date('Y-m-d H:i:s');
        // 按当前排序值排，保证批量操作后相对顺序不丢
        usort($rows, static function ($a, $b) {
            $cmp = (int) $b['sort'] <=> (int) $a['sort'];
            return $cmp !== 0 ? $cmp : (int) $b['id'] <=> (int) $a['id'];
        });
        $order = array_map(static fn ($r) => (int) $r['id'], $rows);

        if ($action === 'set_sort') {
            $sort = (int) $request->post('sort', 0);
            Db::name('products')->whereIn('id', $ids)->update([
                'sort' => $sort,
                'updated_at' => $now,
            ]);
        } elseif ($action === 'top' || $action === 'untop') {
            $targetTop = $action === 'top' ? 1 : 0;
            $max = (int) Db::name('products')->where('is_top', $targetTop)->max('sort');
            Db::name('products')->whereIn('id', $ids)->update([
                'is_top' => $targetTop,
                'updated_at' => $now,
            ]);
            foreach ($order as $i => $pid) {
                Db::name('products')->where('id', $pid)->update([
                    'sort' => $max + (count($order) - $i) * 10,
                    'updated_at' => $now,
                ]);
            }
        } else {
            // first / last：按每个产品当前所在分组分别排到组首/组尾
            $groups = [];
            foreach ($rows as $r) {
                $groups[(int) $r['is_top']][] = (int) $r['id'];
            }
            foreach ($groups as $groupTop => $groupIds) {
                $max = (int) Db::name('products')->where('is_top', $groupTop)->max('sort');
                $min = (int) Db::name('products')->where('is_top', $groupTop)->min('sort');
                foreach ($groupIds as $i => $pid) {
                    $sort = $action === 'first'
                        ? $max + (count($groupIds) - $i) * 10
                        : $min - (count($groupIds) - $i) * 10;
                    Db::name('products')->where('id', $pid)->update([
                        'sort' => $sort,
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        \app\service\AuditLog::write($request, 'product.sort_batch', '批量调整产品排序', [
            'ids' => $ids,
            'action' => $action,
            'sort' => $action === 'set_sort' ? (int) $request->post('sort', 0) : null,
            'count' => count($ids),
        ], ['category' => 'product', 'target_type' => 'product']);

        return json_ok(['count' => count($ids)], '排序已更新');
    }

    /**
     * POST /admin/product/sortSave {groups:{top:[],normal:[]}}
     * 排序管理一次性保存：同时写入置顶状态与两组顺序。
     */
    public function sortSave(Request $request)
    {
        $groups = $request->post('groups', []);
        if (!is_array($groups)) {
            return json_fail(422, '排序数据格式不正确');
        }
        $normalize = static function ($raw): array {
            return array_values(array_unique(array_filter(
                array_map('intval', is_array($raw) ? $raw : []),
                static fn ($v) => $v > 0
            )));
        };
        $topIds = $normalize($groups['top'] ?? []);
        $normalIds = $normalize($groups['normal'] ?? []);
        if (count($topIds) > 500 || count($normalIds) > 500) {
            return json_fail(422, '单次最多排序 500 个产品');
        }
        if (array_intersect($topIds, $normalIds) !== []) {
            return json_fail(422, '置顶产品与普通产品不能重复');
        }
        $allIds = array_merge($topIds, $normalIds);
        if ($allIds === []) {
            return json_fail(422, '排序列表不能为空');
        }
        $exists = array_map('intval', Db::name('products')->whereIn('id', $allIds)->column('id'));
        if (count($exists) !== count($allIds)) {
            return json_fail(404, '部分产品不存在，请刷新后重试');
        }
        $now = date('Y-m-d H:i:s');
        Db::startTrans();
        try {
            foreach ($topIds as $i => $pid) {
                Db::name('products')->where('id', $pid)->update([
                    'is_top' => 1,
                    'sort' => (count($topIds) - $i) * 10,
                    'updated_at' => $now,
                ]);
            }
            foreach ($normalIds as $i => $pid) {
                Db::name('products')->where('id', $pid)->update([
                    'is_top' => 0,
                    'sort' => (count($normalIds) - $i) * 10,
                    'updated_at' => $now,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return json_fail(500, '排序保存失败，请稍后重试');
        }
        \app\service\AuditLog::write($request, 'product.sort_save', '保存产品排序', [
            'top' => count($topIds),
            'normal' => count($normalIds),
        ], ['category' => 'product', 'target_type' => 'product']);

        return json_ok(['top' => count($topIds), 'normal' => count($normalIds)], '排序已保存');
    }

    /**
     * POST /admin/product/sortReorder {ids: number[]}
     * 拖拽排序后按传入顺序重排；ids 必须来自同一分组（置顶/普通）。
     */
    public function sortReorder(Request $request)
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', (array) $request->post('ids', [])),
            static fn ($v) => $v > 0
        )));
        if ($ids === []) {
            return json_fail(422, '排序列表不能为空');
        }
        if (count($ids) > 500) {
            return json_fail(422, '单次最多排序 500 个产品');
        }
        $rows = Db::name('products')->whereIn('id', $ids)->field('id,is_top')->select()->toArray();
        if ($rows === []) {
            return json_fail(404, '产品不存在');
        }
        $tops = array_values(array_unique(array_map(static fn ($r) => (int) $r['is_top'], $rows)));
        if (count($tops) > 1) {
            return json_fail(422, '置顶产品与普通产品请分开排序');
        }
        $now = date('Y-m-d H:i:s');
        $total = count($ids);
        Db::startTrans();
        try {
            foreach ($ids as $i => $pid) {
                Db::name('products')->where('id', $pid)->update([
                    'sort' => ($total - $i) * 10,
                    'updated_at' => $now,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return json_fail(500, '排序保存失败，请稍后重试');
        }
        \app\service\AuditLog::write($request, 'product.sort_reorder', '拖拽调整产品排序', [
            'ids' => $ids,
            'count' => $total,
            'is_top' => $tops[0] ?? 0,
        ], ['category' => 'product', 'target_type' => 'product']);

        return json_ok(['count' => $total], '排序已保存');
    }

    /** POST /admin/product/sortRule {rule: sales|commission|monthly_fee|newest} */
    public function sortRule(Request $request)
    {
        $rule = trim((string) $request->post('rule', ''));
        $query = Db::name('products')->field('id');
        switch ($rule) {
            case 'sales':
                $query->order('sold_count', 'desc')->order('id', 'desc');
                break;
            case 'commission':
                $query->order('upstream_commission', 'desc')->order('id', 'desc');
                break;
            case 'monthly_fee':
                $query->orderRaw('monthly_fee IS NULL ASC')->order('monthly_fee', 'asc')->order('id', 'desc');
                break;
            case 'newest':
                $query->order('id', 'desc');
                break;
            default:
                return json_fail(422, '不支持的排序规则');
        }
        $ids = array_values(array_map('intval', $query->column('id')));
        if ($ids === []) {
            return json_ok(['count' => 0], '没有可排序的产品');
        }
        $now = date('Y-m-d H:i:s');
        $total = count($ids);
        Db::startTrans();
        try {
            foreach ($ids as $i => $pid) {
                Db::name('products')->where('id', $pid)->update([
                    'sort' => ($total - $i) * 10,
                    'updated_at' => $now,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return json_fail(500, '重排失败，请稍后重试');
        }
        \app\service\AuditLog::write($request, 'product.sort_rule', '按规则重排产品', [
            'rule' => $rule,
            'count' => $total,
        ], ['category' => 'product', 'target_type' => 'product']);

        return json_ok(['count' => $total], '已按规则重排');
    }

    /** GET /admin/product/sortList 排序管理列表（最多 500 个） */
    public function sortList(Request $request)
    {
        if ($deny = Rbac::guard($request, 'product.view')) {
            return $deny;
        }
        $query = Db::name('products');
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('title', '%' . $keyword . '%')
                    ->whereOr('channel_product_code', 'like', '%' . $keyword . '%');
            });
        }
        $status = $request->get('status', '');
        if ($status !== '' && $status !== null) {
            $query->where('status', (int) $status);
        }
        $operator = trim((string) $request->get('operator', ''));
        if ($operator !== '') {
            $query->where('operator', $operator);
        }
        $isTop = $request->get('isTop', '');
        if ($isTop !== '' && $isTop !== null) {
            $query->where('is_top', (int) $isTop);
        }
        $limit = min(500, max(1, (int) $request->get('limit', 300)));
        $total = (clone $query)->count();
        $rows = $query->order('is_top', 'desc')->order('sort', 'desc')->order('id', 'desc')
            ->limit($limit)
            ->field('id,title,cover_img,status,is_top,sort,operator,product_type,channel_id,sold_count,upstream_commission')
            ->select()->toArray();
        $channelIds = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r['channel_id'] ?? 0), $rows
        ))));
        $channelMap = $channelIds
            ? Db::name('channels')->whereIn('id', $channelIds)->column('name', 'id')
            : [];
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['status'] = (int) $r['status'];
            $r['is_top'] = (int) $r['is_top'];
            $r['sort'] = (int) $r['sort'];
            $r['channelName'] = (int) ($r['channel_id'] ?? 0) > 0
                ? (string) ($channelMap[(int) $r['channel_id']] ?? '') : '';
        }
        unset($r);
        return json_ok(['list' => $rows, 'total' => $total, 'limit' => $limit]);
    }

    /** 重排一个分组内的 sort 值（10 的步长，保证顺序稳定） */
    private function reassignSortGroup(array $ids): void
    {
        $ids = array_values(array_map('intval', $ids));
        $total = count($ids);
        if ($total === 0) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        Db::startTrans();
        try {
            foreach ($ids as $i => $pid) {
                Db::name('products')->where('id', $pid)->update([
                    'sort' => ($total - $i) * 10,
                    'updated_at' => $now,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /** POST /admin/product/save 新增或编辑（编辑为部分更新：只改请求中携带的字段） */
    public function save(Request $request)
    {
        $data = $request->post();
        $id   = (int) ($data['id'] ?? 0);
        $isNew = $id <= 0;

        // 字段名 → 转换类型：str 文本截断 / nstr 空转NULL / int / int01 布尔转0/1 / jsonArr / jsonObj / dec
        $fieldMap = [
            'product_type' => 'str100', 'title' => 'str100', 'subtitle' => 'str200',
            'operator' => 'nstr', 'supported_operators' => 'jsonStrArr', 'cover_img' => 'nstr',
            'selling_points' => 'jsonStrArr', 'sort' => 'int',
            'monthly_fee' => 'dec', 'data_general' => 'nstr50', 'data_directional' => 'nstr50',
            'location_desc' => 'nstr100',
            'broadband_rate' => 'nstr50', 'broadband_up_rate' => 'nstr50', 'broadband_extra' => 'nstr100',
            'broadband_install_cost' => 'dec', 'broadband_payment_model' => 'int01', 'is_converged' => 'int01',
            'voice_minutes' => 'nstr50', 'contract_period' => 'nstr50',
            'age_min' => 'intNull', 'age_max' => 'intNull',
            'rebate_type' => 'intNull', 'settlement_note' => 'nstr255', 'channel_note' => 'nstr255', 'sale_price' => 'dec2', 'verify_mode' => 'int',
            // 佣金可由运营手工调整（上游快照只是导入时的初始值）
            'upstream_commission' => 'dec2',
            'need_select_number' => 'int01',
            // 选号接口专用编码（留空则用 channel_product_code）
            'select_number_code' => 'nstr50',
            'need_idcard_photos' => 'int01', 'need_photo4' => 'int01',
            'photo4_title' => 'nstr100', 'photo4_prompt' => 'nstr255',
            // 自定义照片示例图（三照示例图是系统级统一配置，不进产品表）
            'photo4_demo' => 'nstr255',
            'service_regions' => 'jsonObj',
            'region_mode' => 'int',
            'activation_desc' => 'textNull', 'first_charge_desc' => 'textNull', 'delivery_desc' => 'textNull', 'detail_content' => 'textNull',
            'tariff_desc' => 'textNull',
            'popup_content' => 'textNull',
            'delivery_method' => 'nstr50', 'status' => 'int',
            'forbidden_regions' => 'nstr255',
            'take_down_time' => 'nstr',
            // 上游关联（留空 = 纯本地产品）
            'channel_id' => 'intNull', 'channel_product_code' => 'nstr50',
            'follow_flow_id' => 'intNull',
            'openapi_enabled' => 'int01', 'openapi_price' => 'dec', 'openapi_commission' => 'dec',
        ];

        // 编辑（id>0）为部分更新：仅校验携带的字段；新建 title 必填
        try {
            validate(array_key_exists('id', $data)
                ? ['title|标题' => 'max:100']
                : ['title|标题' => 'require|max:100'])->check($data);
        } catch (\think\exception\ValidateException $e) {
            return json_fail(422, $e->getError());
        }
        if (isset($data['age_min'], $data['age_max']) && (int) $data['age_min'] > (int) $data['age_max']) {
            return json_fail(422, '年龄下限不能大于上限');
        }

        $row = [];
        foreach ($fieldMap as $field => $type) {
            if (!array_key_exists($field, $data)) {
                continue; // 未携带的字段不覆盖
            }
            $row[$field] = $this->cast($data[$field], $type);
        }
        // 富文本白名单净化：运营/上游 HTML 不能带 script、on* 或 javascript:
        foreach (['activation_desc', 'first_charge_desc', 'delivery_desc', 'detail_content', 'popup_content'] as $richField) {
            if (array_key_exists($richField, $row) && $row[$richField] !== null) {
                $row[$richField] = \app\service\HtmlSanitizer::clean((string) $row[$richField]);
            }
        }
        // 资费说明改为 JSON 存储：原套餐 / 资费说明 / 综上所述 / 温馨提示补充
        if (array_key_exists('tariff_desc', $row)) {
            $row['tariff_desc'] = $this->normalizeTariffDesc($row['tariff_desc']);
        }
        if (array_key_exists('first_charge_desc', $row)) {
            $row['first_charge_desc'] = $this->normalizePlainText($row['first_charge_desc'], 500);
        }
        if ($row === []) {
            return json_fail(422, '没有可保存的字段');
        }
        if (isset($row['region_mode']) && !in_array((int) $row['region_mode'], [1, 2], true)) {
            return json_fail(422, '配送范围配置方式不正确');
        }
        if (array_key_exists('status', $row) && !in_array((int) $row['status'], [0, 1, 2], true)) {
            return json_fail(422, '产品状态仅支持 0草稿 / 1上架 / 2下架');
        }

        $effType = array_key_exists('product_type', $row)
            ? (string) $row['product_type']
            : ($id > 0 ? (string) Db::name('products')->where('id', $id)->value('product_type') : '');
        if ($effType !== '' && !in_array($effType, [ProductType::SIM, ProductType::BROADBAND, ProductType::DEVICE], true)) {
            return json_fail(422, 'product_type 仅支持 sim/broadband/device');
        }

        if ($effType === ProductType::DEVICE) {
            $ops = array_key_exists('supported_operators', $row)
                ? ProductType::normalizeOperators($row['supported_operators'])
                : ProductType::normalizeOperators(
                    $id > 0 ? Db::name('products')->where('id', $id)->value('supported_operators') : null
                );
            if ($ops === []) {
                return json_fail(422, '设备商品至少选择一个支持运营商');
            }
            $row['supported_operators'] = json_encode($ops, JSON_UNESCAPED_UNICODE);
            $row['operator'] = null;
            // 设备为纯本地商品：不绑定上游、不选号、不要照片、不做实名核验
            $row['source_type'] = 1;
            $row['channel_id'] = null;
            $row['channel_product_code'] = null;
            $row['need_select_number'] = 0;
            $row['need_idcard_photos'] = 0;
            $row['need_photo4'] = 0;
            $row['verify_mode'] = 0;
            // 配送范围与号卡/宽带一致：支持「按禁发」「按可发」两种配置方式
        } elseif (array_key_exists('product_type', $row)) {
            // 从设备切回号卡/宽带时清空设备多选运营商
            $row['supported_operators'] = null;
        }
        if ($effType === ProductType::BROADBAND) {
            // 宽带不选号：忽略历史残留值，避免 C 端隐藏选号后后端仍要求必填
            $row['need_select_number'] = 0;
            if (array_key_exists('broadband_payment_model', $row)) {
                $row['broadband_payment_model'] = (int) $row['broadband_payment_model'] === 1 ? 1 : 0;
            }
        } else {
            $row['broadband_payment_model'] = 0;
        }

        if (array_key_exists('follow_flow_id', $row) && !empty($row['follow_flow_id'])) {
            $flow = Db::name('follow_flows')->where('id', (int) $row['follow_flow_id'])->find();
            if (!$flow || (int) $flow['status'] !== 1 || (int) $flow['current_version'] <= 0) {
                return json_fail(422, '选中的跟进流程不存在或尚未发布');
            }
        }

        // 上游关联校验：选了渠道就必须填上游编码
        if (array_key_exists('channel_id', $row)) {
            if (!empty($row['channel_id'])) {
                $ch = Db::name('channels')->where('id', (int) $row['channel_id'])->find();
                if (!$ch) {
                    return json_fail(422, '选中的上游渠道不存在');
                }
                if (empty($row['channel_product_code'])) {
                    return json_fail(422, '选择上游渠道后必须填写「上游产品编码」');
                }
                $row['source_type'] = 2; // 上游产品
            } else {
                $row['channel_id'] = null;
                $row['channel_product_code'] = null;
                $row['source_type'] = 1; // 纯本地
            }
        }

        // 选号能力校验：纯本地产品不具备选号能力；渠道不支持选号时也不允许开启
        $effChannelId = array_key_exists('channel_id', $row)
            ? (int) ($row['channel_id'] ?? 0)
            : ($id > 0 ? (int) (Db::name('products')->where('id', $id)->value('channel_id') ?? 0) : 0);
        $effNeedSelect = array_key_exists('need_select_number', $row)
            ? (int) $row['need_select_number']
            : ($id > 0 ? (int) (Db::name('products')->where('id', $id)->value('need_select_number') ?? 0) : 0);
        if ($effNeedSelect === 1) {
            if ($effChannelId <= 0) {
                return json_fail(422, '纯本地产品不支持选号，请关闭「需要选号」');
            }
            if (!ChannelManager::capable($effChannelId, ChannelInterface::CAP_NUMBERS)) {
                return json_fail(422, '该上游渠道不支持选号，请关闭「需要选号」');
            }
        }

        $wasOpenApi = false;
        if ($id > 0) {
            $oldProduct = Db::name('products')->where('id', $id)->find();
            if (!$oldProduct) {
                return json_fail(404, '产品不存在');
            }
            $wasOpenApi = (int) ($oldProduct['openapi_enabled'] ?? 0) === 1;
            Db::name('products')->where('id', $id)->update($row);

            /**
             * 换图后清理不再被引用的旧文件，避免存储里堆孤儿文件。
             *
             * 注意：必须在 update 之后调用 —— ImageGc::referenced() 会查 products 表，
             * 更新前的数据还在库里时会命中自己，导致永远删不掉。
             */
            \app\service\ImageGc::gcProductImages($oldProduct, $row);
        } else {
            // 新建必填项
            if (!isset($row['product_type']) || !in_array($row['product_type'], [ProductType::SIM, ProductType::BROADBAND, ProductType::DEVICE], true)) {
                return json_fail(422, 'product_type 必填（sim/broadband/device）');
            }
            $row['source_type'] = $row['source_type'] ?? 1;
            $row['status']      = $row['status'] ?? 0;
            $id = (int) Db::name('products')->insertGetId($row);
        }

        $freshProduct = Db::name('products')->where('id', $id)->find();
        if ($freshProduct && ($wasOpenApi || (int) ($freshProduct['openapi_enabled'] ?? 0) === 1)) {
            try {
                \app\service\openapi\CallbackService::enqueueProduct($id);
            } catch (\Throwable) {
            }
        }

        // 审计
        \app\service\AuditLog::write(
            $request,
            $isNew ? 'product.create' : 'product.update',
            $isNew ? '新建产品' : '编辑产品',
            [
                'title'   => (string) ($row['title'] ?? ''),
                'status'  => $row['status'] ?? null,
                'fields'  => array_keys($row),
            ],
            ['category' => 'product', 'target_type' => 'product', 'target_id' => (int) $id]
        );

        return json_ok(['id' => $id]);
    }

    /** POST /admin/product/del（有订单引用时拒绝） */
    public function del(Request $request)
    {
        $id = (int) $request->post('id', 0);
        if (!Db::name('products')->where('id', $id)->count()) {
            return json_fail(404, '产品不存在');
        }
        $used = Db::name('orders')->where('product_id', $id)->count();
        if ($used > 0) {
            return json_fail(422, "该产品已有 {$used} 笔订单，禁止删除，可下架处理");
        }
        $product = Db::name('products')->where('id', $id)->find();
        if ($product && (int) ($product['openapi_enabled'] ?? 0) === 1) {
            try { \app\service\openapi\CallbackService::enqueueProduct($id, 'product.status_changed', true); } catch (\Throwable) {}
        }
        Db::name('products')->where('id', $id)->delete();

        // 先删记录再清图（referenced 会查表，顺序反了会永远删不掉）
        if ($product) {
            \app\service\ImageGc::gcDeletedProduct($product);
        }
        return json_ok();
    }

    /** POST /admin/product/status 上下架 body: {id, status: 1|2} */
    public function status(Request $request)
    {
        $id     = (int) $request->post('id', 0);
        $status = (int) $request->post('status', 0);
        if (!in_array($status, [1, 2], true)) {
            return json_fail(422, 'status 仅支持 1上架 2下架');
        }
        if (!Db::name('products')->where('id', $id)->count()) {
            return json_fail(404, '产品不存在');
        }
        Db::name('products')->where('id', $id)->update(['status' => $status]);
        try { \app\service\openapi\CallbackService::enqueueProduct($id); } catch (\Throwable) {}
        \app\service\AuditLog::write($request, 'product.status', '变更产品上下架状态', [
            'status'     => $status,
            'statusText' => [1 => '上架', 2 => '下架'][$status] ?? '',
        ], ['category' => 'product', 'target_type' => 'product', 'target_id' => $id]);
        return json_ok();
    }

    /** POST /admin/product/batchStatus 批量上下架 body: {ids: number[], status: 1|2} */
    public function batchStatus(Request $request)
    {
        $ids    = $this->batchIds($request);
        $status = (int) $request->post('status', 0);
        if (!$ids) {
            return json_fail(422, '请先选择产品');
        }
        if (!in_array($status, [1, 2], true)) {
            return json_fail(422, 'status 仅支持 1上架 2下架');
        }

        $count = Db::name('products')->whereIn('id', $ids)->update(['status' => $status]);
        foreach (Db::name('products')->whereIn('id', $ids)->where('openapi_enabled', 1)->column('id') as $pid) {
            try { \app\service\openapi\CallbackService::enqueueProduct((int) $pid); } catch (\Throwable) {}
        }
        \app\service\AuditLog::write($request, 'product.batch_status', '批量变更产品状态', [
            'ids'        => $ids,
            'status'     => $status,
            'statusText' => [1 => '上架', 2 => '下架'][$status] ?? '',
            'count'      => $count,
        ], ['category' => 'product', 'target_type' => 'product']);

        return json_ok(['count' => (int) $count]);
    }

    /**
     * POST /admin/product/batchDel 批量删除 body: {ids: number[]}
     * 有订单引用的产品逐个跳过并返回原因；成功删除的同步清理孤儿图片。
     */
    public function batchDel(Request $request)
    {
        $ids = $this->batchIds($request);
        if (!$ids) {
            return json_fail(422, '请先选择产品');
        }

        $deleted = 0;
        $skipped = [];
        foreach ($ids as $id) {
            $product = Db::name('products')->where('id', $id)->find();
            if (!$product) {
                $skipped[] = ['id' => $id, 'title' => '', 'reason' => '产品不存在'];
                continue;
            }
            $used = Db::name('orders')->where('product_id', $id)->count();
            if ($used > 0) {
                $skipped[] = ['id' => $id, 'title' => (string) $product['title'], 'reason' => "已有 {$used} 笔订单"];
                continue;
            }
            if ((int) ($product['openapi_enabled'] ?? 0) === 1) {
                try { \app\service\openapi\CallbackService::enqueueProduct($id, 'product.status_changed', true); } catch (\Throwable) {}
            }
            Db::name('products')->where('id', $id)->delete();
            // 先删记录再清图（referenced 会查表，顺序反了永远删不掉）
            \app\service\ImageGc::gcDeletedProduct($product);
            $deleted++;
        }

        \app\service\AuditLog::write($request, 'product.batch_del', '批量删除产品', [
            'ids'     => $ids,
            'deleted' => $deleted,
            'skipped' => $skipped,
        ], ['category' => 'product', 'target_type' => 'product']);

        return json_ok(['deleted' => $deleted, 'skipped' => $skipped]);
    }

    /** 批量接口的 ids 归一化：去重、转 int、最多 200 条 */
    private function batchIds(Request $request): array
    {
        $raw = (array) $request->post('ids', []);
        $ids = array_values(array_unique(array_filter(array_map('intval', $raw), static fn($v) => $v > 0)));
        return array_slice($ids, 0, 200);
    }

    /**
     * GET /admin/product/import-list 上游产品列表（标准化后返回，标记已导入）
     * 参数：channel_id, page, pageSize, keyword, operator
     */
    public function importList(Request $request)
    {
        if ($deny = Rbac::guard($request, 'product.import')) {
            return $deny;
        }
        $channelId = (int) $request->get('channel_id', 0);
        try {
            $channel = ChannelManager::makeById($channelId);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        }
        if (!ChannelManager::capable($channelId, ChannelInterface::CAP_CATALOG)) {
            return json_fail(422, '该渠道不支持产品拉取，请手工创建产品');
        }

        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(20, max(1, (int) $request->get('pageSize', 10))); // 上游单次最大20

        $keyword = mb_substr(trim((string) $request->get('keyword', '')), 0, 50);
        $operator = trim((string) $request->get('operator', ''));
        if (!in_array($operator, ['', 'mobile', 'unicom', 'telecom', 'broadcast'], true)) {
            $operator = '';
        }
        $filters = ['isOnSale' => 1];
        if ($keyword !== '') {
            $filters['keyword'] = $keyword;
        }
        if ($operator !== '') {
            $filters['operator'] = $operator;
        }

        try {
            $res = $channel->queryProducts($page, $pageSize, $filters);
        } catch (ChannelHttpException $e) {
            return json_fail(500, '上游拉取失败: ' . $e->getMessage());
        }

        // 已导入判定按「渠道账户 + 产品编码」隔离（同上游不同账户的产品编码可能重复）
        $importedCodes = Db::name('products')
            ->where('source_type', 2)
            ->where('channel_id', $channelId)
            ->column('channel_product_code');
        $list = array_map(function ($raw) use ($channel, $importedCodes) {
            $draft = $this->normalizeDraft($channel->normalizeProduct($raw));
            $draft['imported'] = in_array($draft['channel_product_code'], $importedCodes, true);
            return $draft;
        }, $res['list']);

        return json_ok(['list' => $list, 'total' => $res['total'], 'page' => $page]);
    }

    /**
     * POST /admin/product/import 导入单个上游产品为本地草稿
     * body: {channel_id, product_code}
     */
    public function import(Request $request)
    {
        $channelId = (int) $request->post('channel_id', 0);
        $status    = (int) $request->post('status', 0);
        $transferImages = (bool) $request->post('transfer_images', true);
        if (!in_array($status, [0, 1, 2], true)) {
            $status = 0;
        }

        // 兼容单条（product_code）与批量（product_codes[]）
        $codes = $request->post('product_codes', []);
        if (!is_array($codes)) {
            $codes = [];
        }
        $single = trim((string) $request->post('product_code', ''));
        if ($single !== '') {
            $codes[] = $single;
        }
        $codes = array_values(array_unique(array_filter(array_map(
            fn($c) => trim((string) $c),
            $codes
        ))));
        if ($codes === []) {
            return json_fail(422, '请选择要导入的产品');
        }
        // 单次上限，防止误选整页/整库
        $codes = array_slice($codes, 0, 100);

        try {
            $channel = ChannelManager::makeById($channelId);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        }
        if (!ChannelManager::capable($channelId, ChannelInterface::CAP_CATALOG)) {
            return json_fail(422, '该渠道不支持产品拉取，请手工创建产品');
        }

        // 同一渠道账户下产品编码不可重复（批量一次查完）
        $existing = Db::name('products')
            ->where('channel_id', $channelId)
            ->whereIn('channel_product_code', $codes)
            ->column('channel_product_code');
        $existingMap = array_fill_keys(array_map('strval', $existing), true);

        $imported = [];
        $skipped  = [];
        foreach ($codes as $code) {
            if (isset($existingMap[$code])) {
                $skipped[] = ['code' => $code, 'reason' => '该账户下已导入过'];
                continue;
            }

            try {
                $res = $channel->queryProducts(1, 1, ['productNumber' => $code, 'isOnSale' => 1]);
            } catch (ChannelHttpException $e) {
                $skipped[] = ['code' => $code, 'reason' => '上游拉取失败: ' . $e->getMessage()];
                continue;
            } catch (\Throwable $e) {
                $skipped[] = ['code' => $code, 'reason' => '上游拉取异常: ' . $e->getMessage()];
                continue;
            }
            if (!count($res['list'])) {
                $skipped[] = ['code' => $code, 'reason' => '上游产品不存在或已下架'];
                continue;
            }

            $draft = $this->normalizeDraft($channel->normalizeProduct($res['list'][0]));
            if (!empty($draft['is_sku'])) {
                $skipped[] = ['code' => $code, 'reason' => '多规格产品暂不支持，已跳过'];
                continue;
            }
            if (trim((string) $draft['title']) === '') {
                $skipped[] = ['code' => $code, 'reason' => '上游返回的产品标题为空'];
                continue;
            }

            try {
                $id = $this->insertImportedDraft($draft, $channelId, $status, $transferImages);
            } catch (\Throwable $e) {
                $skipped[] = ['code' => $code, 'reason' => '写入失败: ' . $e->getMessage()];
                continue;
            }

            $imported[] = ['id' => $id, 'code' => $code, 'title' => $draft['title']];
        }

        // 单条导入失败时保持旧接口的报错语义
        if ($imported === [] && count($codes) === 1) {
            return json_fail(422, $skipped[0]['reason'] ?? '导入失败');
        }

        return json_ok([
            'imported' => $imported,
            'skipped'  => $skipped,
            'count'    => count($imported),
            'status'   => $status,
            // 兼容旧前端单条导入
            'id'       => $imported[0]['id'] ?? null,
            'title'    => $imported[0]['title'] ?? null,
        ]);
    }

    /** 根据白名单规模推断后台配置方式：覆盖大部分省份 → 禁发模式 */
    private function inferRegionMode(mixed $regions): int
    {
        if (is_string($regions)) {
            $regions = json_decode($regions, true) ?: [];
        }
        if (!is_array($regions) || $regions === []) {
            return 2;
        }
        return count($regions) >= 15 ? 2 : 1;
    }

    /** 把标准化草稿写入 products（可选图片转存与富文本拼装） */
    private function insertImportedDraft(array $draft, int $channelId, int $status, bool $transferImages = true): int
    {
        // 图片转存（仅开启时；失败回退使用原始 URL，不阻塞导入）
        if ($transferImages) {
            foreach (['cover_img', 'photo4_demo', 'detail_img', 'activation_img'] as $imgKey) {
                if (empty($draft[$imgKey])) {
                    continue;
                }
                try {
                    $draft[$imgKey] = ImageStore::saveFromUrl($draft[$imgKey]);
                } catch (\Throwable $e) {
                    // 单张失败保留原 URL
                }
            }
        }
        // 详情图 → 详情图文（上游没有富文本，只有一张详情图）
        if (empty($draft['detail_content']) && !empty($draft['detail_img'])) {
            $draft['detail_content'] = '<p><img src="'
                . htmlspecialchars((string) $draft['detail_img'], ENT_QUOTES, 'UTF-8')
                . '" style="max-width:100%"></p>';
        }
        // 激活说明图 → 追加到激活说明
        if (!empty($draft['activation_img'])) {
            $draft['activation_desc'] = (string) ($draft['activation_desc'] ?? '')
                . '<p><img src="' . htmlspecialchars((string) $draft['activation_img'], ENT_QUOTES, 'UTF-8')
                . '" style="max-width:100%"></p>';
        }
        // 富文本内联图片转存（号易等上游的详情图文本身是 <img> HTML）
        if ($transferImages) {
            $draft['detail_content']  = $this->transferRichImages($draft['detail_content'] ?? null);
            $draft['activation_desc'] = $this->transferRichImages($draft['activation_desc'] ?? null);
        }
        // 上游富文本同样不可信：入库前统一白名单净化
        foreach (['activation_desc', 'first_charge_desc', 'delivery_desc', 'detail_content', 'popup_content'] as $richField) {
            if (array_key_exists($richField, $draft) && $draft[$richField] !== null) {
                $draft[$richField] = \app\service\HtmlSanitizer::clean((string) $draft[$richField]);
            }
        }
        // 首充说明是纯文本，模板角标会从中提取金额
        $draft['first_charge_desc'] = $this->normalizePlainText($draft['first_charge_desc'] ?? null, 500);

        $now = date('Y-m-d H:i:s');
        return (int) Db::name('products')->insertGetId([
            'product_type'        => $draft['product_type'],
            'title'               => $draft['title'],
            'subtitle'            => $draft['subtitle'],
            'operator'            => $draft['operator'],
            'supported_operators' => ($draft['product_type'] === ProductType::DEVICE && !empty($draft['supported_operators']))
                ? json_encode(ProductType::normalizeOperators($draft['supported_operators']), JSON_UNESCAPED_UNICODE) : null,
            'cover_img'           => $draft['cover_img'],
            'selling_points'      => json_encode($draft['selling_points'], JSON_UNESCAPED_UNICODE),
            'monthly_fee'         => $draft['monthly_fee'] !== null && $draft['monthly_fee'] !== '' ? (float) $draft['monthly_fee'] : null,
            'data_general'        => $draft['data_general'],
            'data_directional'    => $draft['data_directional'],
            'broadband_rate'      => $draft['broadband_rate'] ?? null,
            'broadband_up_rate'   => $draft['broadband_up_rate'] ?? null,
            'broadband_extra'     => $draft['broadband_extra'] ?? null,
            'broadband_install_cost' => ($draft['broadband_install_cost'] ?? null) !== null && $draft['broadband_install_cost'] !== ''
                ? (float) $draft['broadband_install_cost'] : null,
            'broadband_payment_model' => (int) ($draft['broadband_payment_model'] ?? 0) === 1 ? 1 : 0,
            'is_converged'        => (int) ($draft['is_converged'] ?? 0),
            'voice_minutes'       => $draft['voice_minutes'],
            'contract_period'     => $draft['contract_period'],
            'age_min'             => $draft['age_min'],
            'age_max'             => $draft['age_max'],
            'rebate_type'         => $draft['rebate_type'],
            'settlement_note'     => $draft['settlement_note'],
            'channel_note'        => $draft['channel_note'] ?? null,
            'upstream_commission' => $draft['upstream_commission'],
            'source_type'         => 2,
            'channel_id'          => $channelId,
            'channel_product_code' => $draft['channel_product_code'],
            'upstream_raw'        => json_encode($draft['upstream_raw'], JSON_UNESCAPED_UNICODE),
            'location_desc'       => $draft['location_desc'],
            'forbidden_regions'   => $draft['forbidden_regions'],
            'delivery_method'     => $draft['delivery_method'],
            'service_regions'     => !empty($draft['service_regions'])
                ? json_encode($draft['service_regions'], JSON_UNESCAPED_UNICODE) : null,
            'region_mode'         => $this->inferRegionMode($draft['service_regions'] ?? null),
            'need_select_number'  => $draft['need_select_number'],
            'select_number_code'  => $draft['select_number_code'],
            // 上游要求短信验证 → 自动开启 C 端短信验证（verify_mode=1）；设备无实名/验证
            'verify_mode'         => $draft['product_type'] === ProductType::DEVICE ? 0 : (!empty($draft['need_sms_code']) ? 1 : 0),
            'need_idcard_photos'  => $draft['need_idcard_photos'],
            'need_photo4'         => $draft['need_photo4'],
            'photo4_title'        => $draft['photo4_title'],
            'photo4_prompt'       => $draft['photo4_prompt'],
            'photo4_demo'         => $draft['photo4_demo'],
            'activation_desc'     => $draft['activation_desc'],
            'first_charge_desc'   => $draft['first_charge_desc'],
            'delivery_desc'       => $draft['delivery_desc'],
            'detail_content'      => $draft['detail_content'],
            'tariff_desc'         => $this->normalizeTariffDesc($draft['tariff_desc'] ?? null),
            'popup_content'       => $draft['popup_content'] ?? null,
            'take_down_time'      => $draft['take_down_time'],
            'status'              => $status,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);
    }

    // ---------- 内部工具 ----------

    /**
     * 富文本内联图片转存
     *
     * 上游详情图文常是 <img src="上游CDN">，直接入库会在上游换图/防盗链后破图。
     * 逐张下载到当前存储驱动；单张失败保留原 URL，不阻塞导入。最多处理 12 张。
     */
    private function transferRichImages(?string $html): ?string
    {
        if ($html === null || $html === '' || !str_contains($html, '<img')) {
            return $html;
        }
        $count = 0;
        $seen  = [];
        $out = preg_replace_callback(
            '/<img\b[^>]*\bsrc=(["\'])([^"\']+)\1[^>]*>/i',
            function (array $m) use (&$count, &$seen): string {
                if ($count >= 12) {
                    return $m[0];
                }
                $src = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!preg_match('#^https?://#i', $src)) {
                    return $m[0];
                }
                if (isset($seen[$src])) {
                    return str_replace($m[2], $seen[$src], $m[0]);
                }
                try {
                    $new = ImageStore::saveFromUrl($src);
                } catch (\Throwable) {
                    return $m[0];
                }
                if ($new === '' || $new === $src) {
                    return $m[0];
                }
                $seen[$src] = htmlspecialchars($new, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $count++;
                return str_replace($m[2], $seen[$src], $m[0]);
            },
            $html
        );
        return $out ?? $html;
    }

    /**
     * 上游草稿补默认值
     *
     * 不同适配器 normalizeProduct() 返回的键并不完全一致（有的没有 age/settlement/
     * location/delivery/photo4 等）。导入前统一补齐，避免「未定义数组键」导致 500。
     */
    private function normalizeDraft(array $draft): array
    {
        $defaults = [
            'product_type'         => 'sim',
            'title'                => '',
            'subtitle'             => '',
            'operator'             => null,
            'supported_operators'  => [],
            'cover_img'            => '',
            'selling_points'       => [],
            'monthly_fee'          => null,
            'data_general'         => null,
            'data_directional'     => null,
            'broadband_rate'       => null,
            'broadband_up_rate'    => null,
            'broadband_extra'      => null,
            'broadband_install_cost' => null,
            'broadband_payment_model' => 0,
            'is_converged'         => 0,
            'voice_minutes'        => null,
            'contract_period'      => null,
            'age_min'              => null,
            'age_max'              => null,
            'rebate_type'          => null,
            'settlement_note'      => null,
            'channel_note'         => null,
            'upstream_commission'  => null,
            'channel_product_code' => '',
            'is_sku'               => false,
            'upstream_raw'         => [],
            'location_desc'        => null,
            'forbidden_regions'    => null,
            'delivery_method'      => null,
            'service_regions'      => null,
            'need_select_number'   => 0,
            'need_sms_code'        => 0,
            'need_idcard_photos'   => 0,
            'need_photo4'          => 0,
            'photo4_title'         => null,
            'photo4_prompt'        => null,
            'photo4_demo'          => null,
            'select_number_code'   => null,
            'activation_desc'      => null,
            'first_charge_desc'    => null,
            'delivery_desc'        => null,
            'detail_content'       => null,
            'tariff_desc'          => null,
            'popup_content'        => null,
            'detail_img'           => null,
            'activation_img'       => null,
            'take_down_time'       => null,
        ];
        $merged = array_replace($defaults, array_intersect_key($draft, $defaults));
        // 上游宽带草稿兼容：历史适配器把速率放在 data_general、附加说明放在 data_directional
        if ((string) $merged['product_type'] === 'broadband') {
            $merged['need_select_number'] = 0;
            $merged['broadband_payment_model'] = (int) ($merged['broadband_payment_model'] ?? 0) === 1 ? 1 : 0;
            if (trim((string) ($merged['broadband_rate'] ?? '')) === '' && trim((string) ($merged['data_general'] ?? '')) !== '') {
                $merged['broadband_rate'] = $merged['data_general'];
                $merged['data_general'] = null;
            }
            if (trim((string) ($merged['broadband_extra'] ?? '')) === '' && trim((string) ($merged['data_directional'] ?? '')) !== '') {
                $merged['broadband_extra'] = $merged['data_directional'];
                $merged['data_directional'] = null;
            }
        }
        if (!is_array($merged['selling_points'])) {
            $merged['selling_points'] = [];
        }
        if (!is_array($merged['upstream_raw'])) {
            $merged['upstream_raw'] = [];
        }
        if ((string) $merged['product_type'] === ProductType::DEVICE) {
            $merged['operator'] = null;
            $merged['supported_operators'] = ProductType::normalizeOperators($merged['supported_operators'] ?? []);
            $merged['need_select_number'] = 0;
            $merged['need_idcard_photos'] = 0;
            $merged['need_photo4'] = 0;
            $merged['need_sms_code'] = 0;
        }
        return $merged;
    }

    /**
     * 商品级累计表现：订单/退款/异常/访问量
     *
     * 转化率 = 访问统计上线后的订单量 / 商品详情访问量（访问量 ≥ 5 才计算）
     * 退款率 = 已退款订单 / 已支付订单（含已退款）
     * 异常率 = 失败或异常订单 / 订单量
     *
     * @param int[] $ids
     * @return array<int, array{orders:int,paid_total:int,refunded:int,shipped:int,active:int,exceptions:int,visits:int,tracked_orders:int}>
     */
    private function productPerformanceMap(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $map = [];
        $orderRows = Db::name('orders')
            ->whereIn('product_id', $ids)
            ->field(
                'product_id, COUNT(*) AS orders,'
                . ' SUM(CASE WHEN pay_status IN (1,2) THEN 1 ELSE 0 END) AS paid_total,'
                . ' SUM(CASE WHEN pay_status = 2 THEN 1 ELSE 0 END) AS refunded,'
                . ' SUM(CASE WHEN ship_status >= 2 OR active_status = 2 THEN 1 ELSE 0 END) AS shipped,'
                . ' SUM(CASE WHEN active_status = 2 THEN 1 ELSE 0 END) AS active,'
                . ' SUM(CASE WHEN status IN (4,5) THEN 1 ELSE 0 END) AS exceptions'
            )
            ->group('product_id')
            ->select()->toArray();
        foreach ($orderRows as $row) {
            $id = (int) $row['product_id'];
            $map[$id] = [
                'orders' => (int) $row['orders'],
                'paid_total' => (int) $row['paid_total'],
                'refunded' => (int) $row['refunded'],
                'shipped' => (int) $row['shipped'],
                'active' => (int) $row['active'],
                'exceptions' => (int) $row['exceptions'],
                'visits' => 0,
                'tracked_orders' => 0,
            ];
        }

        $visitRows = Db::name('visit_daily_stats')
            ->where('dimension_type', 'product')
            ->whereIn('dimension_id', $ids)
            ->field('dimension_id, SUM(product_pv) AS pv')
            ->group('dimension_id')
            ->select()->toArray();
        foreach ($visitRows as $row) {
            $id = (int) $row['dimension_id'];
            $map[$id] ??= ['orders' => 0, 'paid_total' => 0, 'refunded' => 0, 'shipped' => 0, 'active' => 0, 'exceptions' => 0, 'visits' => 0, 'tracked_orders' => 0];
            $map[$id]['visits'] = (int) $row['pv'];
        }

        // 转化率必须与访问统计同区间：访问埋点上线前的历史订单不能算进来
        $visitSince = (string) (Db::name('visit_daily_stats')->min('stat_date') ?? '');
        if ($visitSince !== '') {
            $trackedRows = Db::name('orders')
                ->whereIn('product_id', $ids)
                ->where('created_at', '>=', $visitSince . ' 00:00:00')
                ->field('product_id, COUNT(*) AS orders')
                ->group('product_id')
                ->select()->toArray();
            foreach ($trackedRows as $row) {
                $id = (int) $row['product_id'];
                if (isset($map[$id])) {
                    $map[$id]['tracked_orders'] = (int) $row['orders'];
                }
            }
        }

        return $map;
    }

    private function listFields(): string
    {
        return 'id, product_type, title, subtitle, selling_points, operator, supported_operators, cover_img,
            sort, is_top, sold_count, monthly_fee, data_general, data_directional, voice_minutes, contract_period,
            is_converged, broadband_rate, broadband_up_rate, broadband_extra, broadband_install_cost, broadband_payment_model,
            age_min, age_max, rebate_type, settlement_note, channel_note, sale_price, verify_mode, upstream_commission,
            source_type, channel_id, channel_product_code, follow_flow_id, location_desc,
            need_select_number, select_number_code, need_idcard_photos, need_photo4,
            photo4_title, photo4_prompt, photo4_demo,
            service_regions, region_mode, delivery_method,
            activation_desc, first_charge_desc, delivery_desc, detail_content,
            openapi_enabled, openapi_price, openapi_commission,
            status, take_down_time, created_at, updated_at';
    }

    private function decode(mixed $value): mixed
    {
        return is_string($value) ? (json_decode($value, true) ?? $value) : $value;
    }

    /** 按字段类型规整值 */
    /** 详情模板资费 JSON：兼容历史纯文本，统一清洗后存 JSON */
    private function normalizeTariffDesc(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }
        $decoded = null;
        if (str_starts_with($raw, '{')) {
            $decoded = json_decode($raw, true);
        }
        if (!is_array($decoded)) {
            $decoded = ['lines' => $raw];
        }
        $clean = static function (mixed $v, int $max): string {
            $text = html_entity_decode(strip_tags((string) $v), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = str_replace(["\r\n", "\r"], "\n", $text);
            $text = trim(preg_replace('/[ \t]+/u', ' ', $text) ?? '');
            return mb_substr($text, 0, $max);
        };
        $lines = static function (mixed $v, int $max) use ($clean): array {
            $items = is_array($v) ? $v : (preg_split('/\r?\n/u', (string) $v) ?: []);
            $out = [];
            foreach ($items as $item) {
                $text = $clean($item, 500);
                if ($text !== '') {
                    $out[] = $text;
                }
                if (count($out) >= $max) {
                    break;
                }
            }
            return $out;
        };
        $out = [
            'original_plan' => $clean($decoded['original_plan'] ?? '', 200),
            'lines'         => $lines($decoded['lines'] ?? '', 20),
            'summary'       => $clean($decoded['summary'] ?? '', 1000),
            'extra_tips'    => $lines($decoded['extra_tips'] ?? '', 10),
        ];
        if ($out['original_plan'] === '' && $out['lines'] === [] && $out['summary'] === '' && $out['extra_tips'] === []) {
            return null;
        }
        return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
    }

    /** 模板资费说明：纯文本、保留换行、去 HTML、最多 3000 字 */
    private function normalizePlainText(mixed $value, int $max = 3000): ?string
    {
        $text = strip_tags((string) ($value ?? ''));
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = array_map(
            static fn (string $line): string => trim($line),
            explode("\n", $text)
        );
        $lines = array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
        $text = trim(implode("\n", $lines));
        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private function cast(mixed $value, string $type): mixed
    {
        return match ($type) {
            'str100'  => mb_substr(trim((string) $value), 0, 100),
            'str200'  => mb_substr(trim((string) $value), 0, 200),
            'nstr'    => trim((string) $value) === '' ? null : trim((string) $value),
            'nstr50'  => trim((string) $value) === '' ? null : mb_substr(trim((string) $value), 0, 50),
            'nstr100' => trim((string) $value) === '' ? null : mb_substr(trim((string) $value), 0, 100),
            'nstr255' => trim((string) $value) === '' ? null : mb_substr(trim((string) $value), 0, 255),
            'textNull' => trim((string) $value) === '' ? null : (string) $value,
            'int'     => (int) $value,
            'intNull' => $value === null || $value === '' ? null : (int) $value,
            'int01'   => !empty($value) ? 1 : 0,
            'dec'     => $value === null || $value === '' ? null : round((float) $value, 2),
            'dec2'    => round((float) ($value ?? 0), 2),
            'jsonArr' => json_encode(array_values((array) $value), JSON_UNESCAPED_UNICODE),
            'jsonStrArr' => json_encode(array_values(array_map('strval', (array) $value)), JSON_UNESCAPED_UNICODE),
            'jsonObj' => ($value === null || $value === '' || $value === []) ? null : json_encode($value, JSON_UNESCAPED_UNICODE),
            default   => $value,
        };
    }
}
