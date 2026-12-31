<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\OrderService;
use app\service\FieldPermission;
use app\service\Rbac;
use app\service\DataScope;
use think\facade\Db;
use think\Request;

/**
 * 销售渠道（推广来源）
 *
 * 与「渠道管理」（上游供应商账户 channels）完全是两回事：
 *   本模块 = 我方推广链接的来源标记，用于归因
 *   channels = 上游供应商账户，用于提单
 *
 * code 创建后不可修改（已印在推广链接里），要改就新建。
 */
class Sales extends BaseController
{
    /** 平台字典 */
    /**
     * 常用平台预设（前端做快捷点选，platform 本身是自由文本）
     * 新增平台不需要改代码，前端可直接输入自定义名称
     */
    public const COMMON_PLATFORMS = [
        '小红书', '抖音', '快手', '微信', '视频号',
        'B站', '知乎', '微博', '贴吧', '其他',
    ];

    /** GET /admin/sales/list 列表 + 统计 */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'sales.view')) {
            return $deny;
        }

        $keyword  = trim((string) $request->get('keyword', ''));
        $platform = trim((string) $request->get('platform', ''));
        $status   = (string) $request->get('status', '');

        $query = Db::name('sales_channels');
        // 数据范围：无 sales.view.all 时只看自己的渠道
        DataScope::applySales($query, $request);
        if ($keyword !== '') {
            $query->where('name|code', 'like', "%{$keyword}%");
        }
        if ($platform !== '') {
            $query->where('platform', $platform);
        }
        if ($status !== '') {
            $query->where('status', (int) $status);
        }

        $page     = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        $total    = (clone $query)->count();
        $rows     = $query->order('sort', 'desc')->order('id', 'desc')
            ->page($page, $pageSize)->select()->toArray();

        $ids = array_column($rows, 'id');

        // 订单统计：累计 + 本月（一次分组查询，避免 N+1）
        $monthStart = date('Y-m-01 00:00:00');
        $totalMap = [];
        $monthMap = [];
        if ($ids) {
            $agg = Db::name('orders')
                ->whereIn('promo_channel_id', $ids)
                ->field('promo_channel_id AS cid, COUNT(*) AS cnt, '
                    . OrderService::commissionSumSql() . ' AS comm')
                ->group('cid')->select()->toArray();
            foreach ($agg as $a) {
                $totalMap[(int) $a['cid']] = [
                    'orders' => (int) $a['cnt'],
                    'commission' => round((float) $a['comm'], 2),
                ];
            }
            $aggM = Db::name('orders')
                ->whereIn('promo_channel_id', $ids)
                ->where('created_at', '>=', $monthStart)
                ->field('promo_channel_id AS cid, COUNT(*) AS cnt, '
                    . OrderService::commissionSumSql() . ' AS comm')
                ->group('cid')->select()->toArray();
            foreach ($aggM as $a) {
                $monthMap[(int) $a['cid']] = [
                    'orders' => (int) $a['cnt'],
                    'commission' => round((float) $a['comm'], 2),
                ];
            }
        }

        // 开放 API 应用自动创建的归因渠道（只读，不允许在此编辑/启停/删除）
        $linkedIds = $ids
            ? Db::name('open_api_clients')->whereIn('sales_channel_id', $ids)->column('sales_channel_id')
            : [];
        $linkedIdMap = array_fill_keys(array_map('intval', $linkedIds), true);

        // 负责人姓名
        $ownerIds = array_values(array_unique(array_filter(array_column($rows, 'owner_id'))));
        $ownerMap = $ownerShopMap = [];
        if ($ownerIds) {
            $ownerMap = Db::name('admins')->whereIn('id', $ownerIds)->column('name', 'id');
            $ownerShopMap = Db::name('admins')->whereIn('id', $ownerIds)->column('shop_code', 'id');
        }

        // 站点域名（拼完整推广链接）
        $siteUrl = (string) \app\service\SettingService::get('site_url', '');
        $siteUrl = rtrim($siteUrl, '/');

        foreach ($rows as &$r) {
            $id = (int) $r['id'];
            $r['id']              = $id;
            $r['status']          = (int) $r['status'];
            $r['owner_id']        = $r['owner_id'] === null ? null : (int) $r['owner_id'];
            $r['owner_name']      = $r['owner_id'] ? ($ownerMap[$r['owner_id']] ?? '已删除用户') : '';
            $r['platform']        = (string) ($r['platform'] ?? '');
            $r['platform_text']   = $r['platform'] !== '' ? $r['platform'] : '—';
            $r['is_mine']         = $r['owner_id'] !== null && $r['owner_id'] === (int) $request->adminId;
            $r['is_openapi_linked'] = isset($linkedIdMap[$id]);
            $r['owner_name']      = $r['owner_name'] ?: '未指定';
            $r['total_orders']    = $totalMap[$id]['orders'] ?? 0;
            $r['total_commission'] = $totalMap[$id]['commission'] ?? 0;
            $r['month_orders']    = $monthMap[$id]['orders'] ?? 0;
            $r['month_commission'] = $monthMap[$id]['commission'] ?? 0;
            // 完整推广链接：必须有负责人店铺码；无负责人的渠道不生成公开链接
            $base = $siteUrl !== '' ? $siteUrl : $request->domain();
            $ownerShop = $r['owner_id'] ? (string) ($ownerShopMap[$r['owner_id']] ?? '') : '';
            $r['full_url'] = $ownerShop !== ''
                ? $base . '/site/s/' . $ownerShop . '/c/' . $r['code']
                : '';
        }

        // 月度归因订单也按数据范围统计
        $monthQuery = function (Request $req, bool $all, string $from) {
            $q = Db::name('orders')->where('created_at', '>=', $from);
            if (!$all) {
                $q->where('promo_user_id', (int) $req->adminId);
            }
            return $q;
        };

        // 顶部统计（同样受数据范围限制）
        $all = DataScope::salesAll($request);
        $statsBase = function () use ($request, $all) {
            $q = Db::name('sales_channels');
            if (!$all) {
                $q->where('owner_id', (int) $request->adminId);
            }
            return $q;
        };
        $stats = [
            'total'          => (int) $statsBase()->count(),
            'enabled'        => (int) $statsBase()->where('status', 1)->count(),
            'month_orders'   => (int) $monthQuery($request, $all, $monthStart)->whereNotNull('promo_channel_id')->count(),
            'month_commission' => round((float) $monthQuery($request, $all, $monthStart)
                ->whereNotNull('promo_channel_id')
                ->where('pay_status', 1)
                ->whereNotIn('status', OrderService::COMMISSION_EXCLUDE_STATUS)
                ->sum('commission'), 2),
        ];

        FieldPermission::sanitizeOrderPayload($rows, (int) $request->adminId);
        FieldPermission::sanitizeOrderPayload($stats, (int) $request->adminId);
        return json_ok([
            'list'      => $rows,
            'total'     => $total,
            'page'      => $page,
            'stats'     => $stats,
            'platforms' => self::COMMON_PLATFORMS,
        ]);
    }

    /** GET /admin/sales/all 下拉选项（订单筛选/编辑用） */
    public function all(Request $request)
    {
        if ($deny = Rbac::guard($request, 'sales.view')) {
            return $deny;
        }
        $query = Db::name('sales_channels')
            ->where('status', 1)
            ->field('id, code, name, platform, owner_id');
        DataScope::applySales($query, $request);
        $rows = $query->order('sort', 'desc')->order('id', 'desc')->select()->toArray();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['label'] = $r['name'] . '（' . $r['code'] . '）';
        }
        return json_ok(['list' => $rows]);
    }

    /**
     * GET /admin/sales/analytics?id=&start=&end=
     * 销售渠道投放分析（访问 → 下单 → 支付 → 佣金）
     */
    public function analytics(Request $request)
    {
        if ($deny = Rbac::guard($request, 'sales.view')) {
            return $deny;
        }
        $id = (int) $request->get('id', 0);
        if ($id <= 0) {
            return json_fail(404, '销售渠道不存在');
        }
        if (!DataScope::canAccessSales($id, $request)) {
            return json_fail(403, '无权查看该销售渠道');
        }
        $channel = Db::name('sales_channels')->where('id', $id)->find();
        if (!$channel) {
            return json_fail(404, '销售渠道不存在');
        }
        $ownerId = (int) ($channel['owner_id'] ?? 0);
        $channel['owner_name'] = $ownerId > 0
            ? (string) (Db::name('admins')->where('id', $ownerId)->value('name') ?: '已删除用户')
            : '未指定';
        try {
            $data = \app\service\sales\SalesAnalytics::report(
                $channel,
                (string) $request->get('start', ''),
                (string) $request->get('end', ''),
            );
        } catch (\RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }
        FieldPermission::sanitizeOrderPayload($data, (int) $request->adminId);
        return json_ok($data);
    }

    /** GET /admin/sales/detail?id= 编辑回填 */
    public function detail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'sales.view')) {
            return $deny;
        }
        $id = (int) $request->get('id', 0);
        if (!DataScope::canAccessSales($id, $request)) {
            return json_fail(403, '无权查看该销售渠道');
        }
        $row = Db::name('sales_channels')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '销售渠道不存在');
        }
        $row['id']       = (int) $row['id'];
        $row['status']   = (int) $row['status'];
        $row['owner_id'] = $row['owner_id'] === null ? null : (int) $row['owner_id'];
        return json_ok($row);
    }

    /**
     * POST /admin/sales/save 新建/编辑
     * body: {id?, name, code?, platform, owner_id?, remark?, status, sort?}
     */
    public function save(Request $request)
    {
        if ($deny = Rbac::guard($request, 'sales.write')) {
            return $deny;
        }

        $id       = (int) $request->post('id', 0);
        $name     = trim((string) $request->post('name', ''));
        $code     = strtolower(trim((string) $request->post('code', '')));
        $platform = (string) $request->post('platform', '');
        $ownerId  = (int) $request->post('owner_id', 0);
        // 数据范围：不能给别人的名下建渠道（除非有 sales.view.all）
        if (!DataScope::salesAll($request)) {
            $ownerId = (int) $request->adminId;
        }
        if ($ownerId === 0) {
            $ownerId = (int) $request->adminId;
        }
        $remark   = trim((string) $request->post('remark', ''));
        $status   = (int) $request->post('status', 1) === 1 ? 1 : 0;
        $sort     = (int) $request->post('sort', 0);

        if ($name === '') {
            return json_fail(422, '请填写渠道名称');
        }
        if (mb_strlen($name) > 50) {
            return json_fail(422, '渠道名称最多 50 字');
        }
        if ($platform !== '' && mb_strlen($platform) > 20) {
            return json_fail(422, '平台名称最多 20 字');
        }
        if ($ownerId > 0 && !Db::name('admins')->where('id', $ownerId)->count()) {
            return json_fail(422, '负责人不存在');
        }

        // code 自动生成（新建时）
        if ($id === 0 && $code === '') {
            $code = $this->genCode($platform);
        }
        if ($code !== '') {
            if (!preg_match('/^[a-z0-9_-]{2,32}$/', $code)) {
                return json_fail(422, '标识只能是小写字母、数字、下划线、短横线，2-32 位');
            }
            $dupQuery = Db::name('sales_channels')->where('code', $code);
            if ($id > 0) {
                $dupQuery->where('id', '<>', $id);
            }
            if ($dupQuery->count() > 0) {
                return json_fail(422, "标识 {$code} 已被占用，请换一个");
            }
        }

        if ($id === 0) {
            if ($code === '') {
                return json_fail(422, '自动生成标识失败，请手动填写');
            }
            $newId = (int) Db::name('sales_channels')->insertGetId([
                'code'       => $code,
                'name'       => $name,
                'platform'   => $platform ?: null,
                'owner_id'   => $ownerId ?: null,
                'remark'     => $remark ?: null,
                'status'     => $status,
                'sort'       => $sort,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            AuditLog::write($request, 'sales.create', '新增销售渠道', [
                'name' => $name, 'code' => $code,
            ], ['category' => 'channel', 'target_type' => 'sales', 'target_id' => $newId]);
            return json_ok(['id' => $newId, 'code' => $code]);
        }

        $row = Db::name('sales_channels')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '销售渠道不存在');
        }
        if (Db::name('open_api_clients')->where('sales_channel_id', $id)->count() > 0) {
            return json_fail(422, '该销售渠道由开放 API 自动创建，请到「开放 API」管理中修改');
        }
        // 数据范围：非全部可见时只能改自己的渠道
        if (!DataScope::canAccessSales($id, $request)) {
            return json_fail(403, '无权修改该销售渠道');
        }
        // code 不可改（已用于历史归因与已发出的链接）
        if ($code !== '' && $code !== (string) $row['code']) {
            return json_fail(422, '推广标识创建后不可修改（已印在链接里），如需更换请新建渠道');
        }

        Db::name('sales_channels')->where('id', $id)->update([
            'name'       => $name,
            'platform'   => $platform ?: null,
            'owner_id'   => $ownerId ?: null,
            'remark'     => $remark ?: null,
            'status'     => $status,
            'sort'       => $sort,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        AuditLog::write($request, 'sales.update', '编辑销售渠道', [
            'name' => $name, 'status' => $status,
        ], ['category' => 'channel', 'target_type' => 'sales', 'target_id' => $id]);

        return json_ok(['id' => $id, 'code' => $row['code']]);
    }

    /** POST /admin/sales/status 启停 */
    public function status(Request $request)
    {
        if ($deny = Rbac::guard($request, 'sales.write')) {
            return $deny;
        }
        $id     = (int) $request->post('id', 0);
        $status = (int) $request->post('status', 0);
        if (!in_array($status, [0, 1], true)) {
            return json_fail(422, 'status 仅支持 1启用 0停用');
        }
        $row = Db::name('sales_channels')->where('id', $id)->field('id, name')->find();
        if (!$row) {
            return json_fail(404, '销售渠道不存在');
        }
        if (Db::name('open_api_clients')->where('sales_channel_id', $id)->count() > 0) {
            return json_fail(422, '该销售渠道由开放 API 自动创建，请到「开放 API」管理中启停');
        }
        if (!DataScope::canAccessSales($id, $request)) {
            return json_fail(403, '无权操作该销售渠道');
        }
        Db::name('sales_channels')->where('id', $id)->update([
            'status' => $status, 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        AuditLog::write($request, 'sales.status', $status === 1 ? '启用销售渠道' : '停用销售渠道', [
            'name' => $row['name'],
        ], ['category' => 'channel', 'target_type' => 'sales', 'target_id' => $id]);
        return json_ok();
    }

    /** POST /admin/sales/del 删除（有订单引用则拒绝） */
    public function del(Request $request)
    {
        if ($deny = Rbac::guard($request, 'sales.del')) {
            return $deny;
        }
        $id    = (int) $request->post('id', 0);
        $row   = Db::name('sales_channels')->where('id', $id)->field('id, name, code')->find();
        if (!$row) {
            return json_fail(404, '销售渠道不存在');
        }
        if (!DataScope::canAccessSales($id, $request)) {
            return json_fail(403, '无权删除该销售渠道');
        }
        if (Db::name('open_api_clients')->where('sales_channel_id', $id)->count() > 0) {
            return json_fail(422, '该销售渠道由开放 API 自动创建，请到「开放 API」管理中删除应用');
        }
        $used = Db::name('orders')->where('promo_channel_id', $id)->count();
        if ($used > 0) {
            return json_fail(422, "该渠道已产生 {$used} 笔订单，禁止删除，可改为停用");
        }
        Db::name('sales_channels')->where('id', $id)->delete();
        AuditLog::write($request, 'sales.delete', '删除销售渠道', [
            'name' => $row['name'], 'code' => $row['code'],
        ], ['category' => 'channel', 'target_type' => 'sales', 'target_id' => $id]);
        return json_ok();
    }

    /**
     * 生成唯一 code：平台前缀 + 3 位序号
     * 如 xhs001 / dy001 / ks001 / wx001
     */
    private function genCode(string $platform): string
    {
        // 平台是自由文本，仅对常见几个给出可读前缀，其余用 ch
        $prefixMap = [
            '小红书' => 'xhs',
            '抖音'   => 'dy',
            '快手'   => 'ks',
            '微信'   => 'wx',
            '视频号' => 'sph',
            'B站'    => 'bili',
            '知乎'   => 'zh',
            '微博'   => 'wb',
        ];
        $prefix = $prefixMap[$platform] ?? 'ch';

        for ($i = 1; $i <= 999; $i++) {
            $code = $prefix . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            if (Db::name('sales_channels')->where('code', $code)->count() === 0) {
                return $code;
            }
        }
        // 序号用尽，退化为随机后缀
        return $prefix . substr(bin2hex(random_bytes(4)), 0, 6);
    }
}
