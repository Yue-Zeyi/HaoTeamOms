<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\customer\CustomerService;
use app\service\DataScope;
use app\service\follow\FollowEngine;
use app\service\OrderService;
use app\service\Rbac;
use app\service\wecom\Config;
use think\facade\Db;
use think\Request;

/**
 * 企业微信聊天侧边栏
 *
 * 所有接口先校验登录员工绑定的客户关系：
 *   customer_staff 有效关系，或拥有 customer.view.all。
 */
class WecomSidebar extends BaseController
{
    protected function initialize(): void
    {
        if (!Config::all()['sidebar_enabled']) {
            throw new \think\exception\HttpResponseException(json_fail(403, '聊天侧边栏未启用'));
        }
    }

    /** GET /admin/wecomSidebar/context?external_userid= */
    public function context(Request $request)
    {
        if ($deny = Rbac::guard($request, 'wecom.sidebar')) {
            return $deny;
        }
        $customer = $this->customerByExternal((string) $request->get('external_userid', ''));
        if ($customer === null) {
            return json_ok([
                'found'   => false,
                'message' => '该客户尚未进入本系统客户档案，请先在客户管理同步或让客户重新扫码添加',
            ]);
        }
        if ($deny = $this->accessGuard($customer, $request)) {
            return $deny;
        }
        $caps = $this->caps($request);

        try {
            CustomerService::refreshStats((int) $customer['id']);
            $customer = Db::name('customers')->where('id', (int) $customer['id'])->find();
        } catch (\Throwable) {
        }
        if (!$caps['commission']) {
            unset($customer['order_commission']);
        }

        $tags = Db::name('customer_tags')->where('customer_id', (int) $customer['id'])
            ->order('tag_type', 'asc')->order('id', 'asc')->select()->toArray();
        $phones = Db::name('customer_phones')->where('customer_id', (int) $customer['id'])
            ->order('is_primary', 'desc')->select()->toArray();
        $orders = Db::name('orders')->where('customer_id', (int) $customer['id'])
            ->field('id,order_no,product_snapshot,status,pay_status,pay_amount,commission,select_number,express_no,created_at')
            ->order('id', 'desc')->limit(10)->select()->toArray();
        foreach ($orders as &$o) {
            $snap = is_string($o['product_snapshot']) ? (json_decode($o['product_snapshot'], true) ?: []) : [];
            $o['product_title'] = (string) ($snap['title'] ?? '');
            $o['status_text'] = OrderService::STATUS_LABELS[(int) $o['status']] ?? '';
            if (!$caps['commission']) {
                unset($o['commission']);
            }
            unset($o['product_snapshot']);
        }
        unset($o);

        $follow = Db::name('order_follow_runs')->alias('r')
            ->join('order_follow_instances i', 'i.id = r.instance_id')
            ->join('orders o', 'o.id = r.order_id')
            ->where('o.customer_id', (int) $customer['id'])
            ->whereIn('r.status', [FollowEngine::RUN_PENDING, FollowEngine::RUN_PROCESSING, FollowEngine::RUN_DEFERRED])
            ->field('r.id,r.order_id,r.node_key,r.node_title,r.status,r.due_at,r.next_at,r.assignee_id,o.order_no')
            ->order('r.id', 'desc')->find();

        $service = $customer['service_admin_id']
            ? Db::name('admins')->where('id', (int) $customer['service_admin_id'])->field('id,name,username')->find() : null;
        $notes = Db::name('customer_notes')->alias('n')
            ->leftJoin('admins a', 'a.id = n.admin_id')
            ->where('n.customer_id', (int) $customer['id'])
            ->field('n.id,n.content,n.source,n.created_at,a.name AS admin_name')
            ->order('n.id', 'desc')->limit(20)->select()->toArray();

        // 快捷链接：店铺 / 查单 / 最近一单的材料补传
        $base = Config::siteBase();
        $shop = (string) Db::name('admins')->where('id', (int) $request->adminId)->value('shop_code');
        $quick = [];
        if ($base !== '' && $shop !== '') {
            $quick['shop'] = $base . '/site/s/' . rawurlencode($shop);
            $quick['query'] = $base . '/site/query';
        }
        $latest = Db::name('orders')->where('customer_id', (int) $customer['id'])
            ->field('receiver_province,receiver_city,receiver_district,photo_link_token,photo_link_expires_at')
            ->order('id', 'desc')->find();
        if ($latest && !empty($latest['photo_link_token'])
            && !empty($latest['photo_link_expires_at'])
            && strtotime((string) $latest['photo_link_expires_at']) > time()
            && $base !== '') {
            $quick['photo'] = $base . '/site/photo/' . $latest['photo_link_token'];
        }
        $addedDays = null;
        if (!empty($customer['wecom_added_at'])) {
            $addedDays = max(0, (int) floor((time() - strtotime((string) $customer['wecom_added_at'])) / 86400));
        }

        return json_ok([
            'found'    => true,
            'customer' => $customer,
            'service_admin' => $service,
            'tags'     => $tags,
            'phones'   => $phones,
            'orders'   => $orders,
            'order_total' => (int) Db::name('orders')->where('customer_id', (int) $customer['id'])->count(),
            'notes'    => $notes,
            'follow'   => $follow ?: null,
            'can'      => $caps,
            'customer_uid' => 'U' . (int) $customer['id'],
            'added_days' => $addedDays,
            'region'   => $latest ? [
                'province' => (string) ($latest['receiver_province'] ?? ''),
                'city' => (string) ($latest['receiver_city'] ?? ''),
                'district' => (string) ($latest['receiver_district'] ?? ''),
            ] : null,
            'quick_links' => $quick,
        ]);
    }

    /** GET /admin/wecomSidebar/orders?external_userid=&status=&page= */
    public function orders(Request $request)
    {
        if ($deny = Rbac::guard($request, 'wecom.sidebar')) {
            return $deny;
        }
        $customer = $this->customerByExternal((string) $request->get('external_userid', ''));
        if ($customer === null) {
            return json_fail(404, '客户档案不存在');
        }
        if ($deny = $this->accessGuard($customer, $request)) {
            return $deny;
        }
        $commissionView = Rbac::can((int) $request->adminId, 'product.commission_view');
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('pageSize', 10)));
        $q = Db::name('orders')->where('customer_id', (int) $customer['id']);
        $status = $request->get('status', '');
        if ($status !== '' && $status !== null) {
            $q->where('status', (int) $status);
        }
        $total = (clone $q)->count();
        $rows = $q->field('id,order_no,product_snapshot,status,pay_status,pay_amount,commission,select_number,express_no,created_at')
            ->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        foreach ($rows as &$o) {
            $snap = is_string($o['product_snapshot']) ? (json_decode($o['product_snapshot'], true) ?: []) : [];
            $o['product_title'] = (string) ($snap['title'] ?? '');
            $o['status_text'] = OrderService::STATUS_LABELS[(int) $o['status']] ?? '';
            if (!$commissionView) {
                unset($o['commission']);
            }
            unset($o['product_snapshot']);
        }
        unset($o);
        return json_ok(['list' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /admin/wecomSidebar/products?external_userid=&keyword=&operator= */
    public function products(Request $request)
    {
        if ($deny = Rbac::guard($request, 'wecom.sidebar')) {
            return $deny;
        }
        $customer = $this->customerByExternal((string) $request->get('external_userid', ''));
        if ($customer === null) {
            return json_fail(404, '客户档案不存在');
        }
        if ($deny = $this->accessGuard($customer, $request)) {
            return $deny;
        }

        $commissionView = Rbac::can((int) $request->adminId, 'product.commission_view');
        $q = Db::name('products')->where('status', 1);
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $q->where(function ($w) use ($keyword) {
                $w->whereLike('title', '%' . $keyword . '%')->whereOr('subtitle', 'like', '%' . $keyword . '%');
            });
        }
        $operator = trim((string) $request->get('operator', ''));
        if ($operator !== '') {
            $q->where('operator', $operator);
        }
        $age = $customer['age'] !== null ? (int) $customer['age'] : null;
        if ($age !== null && $age >= 0) {
            $q->where(function ($w) use ($age) {
                $w->whereNull('age_min')->whereOr('age_min', '<=', $age);
            })->where(function ($w) use ($age) {
                $w->whereNull('age_max')->whereOr('age_max', '>=', $age);
            });
        }

        // 客户最近一单的收货地 → 过滤可发地区（省/市级，国标码）
        $latest = Db::name('orders')->where('customer_id', (int) $customer['id'])
            ->field('receiver_province,receiver_city')->order('id', 'desc')->find();
        $region = $latest ? [
            'province' => (string) ($latest['receiver_province'] ?? ''),
            'city' => (string) ($latest['receiver_city'] ?? ''),
        ] : null;
        if ($region && $region['province'] !== '') {
            $this->applyRegionFilter($q, $region['province'], $region['city']);
        }

        $q = $q->field('id,title,subtitle,cover_img,operator,product_type,monthly_fee,data_general,data_directional,voice_minutes,contract_period,sale_price,upstream_commission,rebate_type,selling_points,age_min,age_max,sold_count,is_top,sort');
        $sort = (string) $request->get('sort', '');
        if ($sort === 'commission' && $commissionView) {
            $q->order('upstream_commission', 'desc')->order('id', 'desc');
        } else {
            $q->order('is_top', 'desc')->order('sort', 'desc')->order('sold_count', 'desc')->order('id', 'desc');
        }
        $rows = $q->limit(30)->select()->toArray();
        foreach ($rows as &$p) {
            $p['selling_points'] = is_string($p['selling_points'])
                ? (json_decode($p['selling_points'], true) ?: []) : (array) ($p['selling_points'] ?? []);
            if (!$commissionView) {
                unset($p['upstream_commission'], $p['rebate_type']);
            }
        }
        unset($p);

        return json_ok([
            'list' => $rows,
            'commission_view' => $commissionView,
            'customer_age' => $age,
            'region' => $region,
        ]);
    }

    /** GET /admin/wecomSidebar/admins 可转交员工（仅启用账户） */
    public function admins(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.transfer')) {
            return $deny;
        }
        $rows = Db::name('admins')->where('status', 1)
            ->field('id,name,username')
            ->order('id', 'asc')->select()->toArray();
        foreach ($rows as &$r) {
            $r['label'] = $r['name'] ?: $r['username'];
        }
        unset($r);
        return json_ok(['list' => $rows]);
    }

    /** POST /admin/wecomSidebar/tags {external_userid, tags:[]} */
    public function tags(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.tags')) {
            return $deny;
        }
        $customer = $this->customerByExternal((string) $request->post('external_userid', ''));
        if ($customer === null) {
            return json_fail(404, '客户档案不存在');
        }
        if ($deny = $this->accessGuard($customer, $request)) {
            return $deny;
        }
        $tags = array_values(array_unique(array_filter(array_map(
            fn($v) => mb_substr(trim((string) $v), 0, 50),
            (array) $request->post('tags', [])
        ))));
        Db::name('customer_tags')->where('customer_id', (int) $customer['id'])->where('tag_type', 'manual')->delete();
        if ($tags !== []) {
            $rows = [];
            $now = date('Y-m-d H:i:s');
            foreach ($tags as $tag) {
                $rows[] = [
                    'customer_id' => (int) $customer['id'],
                    'tag' => $tag,
                    'tag_type' => 'manual',
                    'created_by' => (int) $request->adminId,
                    'created_at' => $now,
                ];
            }
            Db::name('customer_tags')->insertAll($rows);
        }
        AuditLog::write($request, 'wecom.sidebar_tags', '侧边栏修改客户标签', [
            'customer_id' => (int) $customer['id'], 'tags' => $tags,
        ], ['category' => 'customer', 'target_type' => 'customer', 'target_id' => (int) $customer['id']]);
        return json_ok(['tags' => $tags]);
    }

    /** POST /admin/wecomSidebar/note {external_userid, content} */
    public function note(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.edit')) {
            return $deny;
        }
        $customer = $this->customerByExternal((string) $request->post('external_userid', ''));
        if ($customer === null) {
            return json_fail(404, '客户档案不存在');
        }
        if ($deny = $this->accessGuard($customer, $request)) {
            return $deny;
        }
        $content = trim((string) $request->post('content', ''));
        if ($content === '') {
            return json_fail(422, '备注内容不能为空');
        }
        $now = date('Y-m-d H:i:s');
        Db::name('customer_notes')->insert([
            'customer_id' => (int) $customer['id'],
            'admin_id' => (int) $request->adminId,
            'content' => mb_substr($content, 0, 2000),
            'source' => 'sidebar',
            'created_at' => $now,
        ]);
        Db::name('customers')->where('id', (int) $customer['id'])->update(['updated_at' => $now]);
        return json_ok();
    }

    /** POST /admin/wecomSidebar/transfer {external_userid, service_admin_id} */
    public function transfer(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.transfer')) {
            return $deny;
        }
        $customer = $this->customerByExternal((string) $request->post('external_userid', ''));
        if ($customer === null) {
            return json_fail(404, '客户档案不存在');
        }
        if ($deny = $this->accessGuard($customer, $request)) {
            return $deny;
        }
        $target = (int) $request->post('service_admin_id', 0);
        if ($target <= 0 || !Db::name('admins')->where('id', $target)->where('status', 1)->count()) {
            return json_fail(422, '目标员工不存在或已禁用');
        }
        $oldService = (int) ($customer['service_admin_id'] ?? 0);
        CustomerService::upsertStaff((int) $customer['id'], $target, 'service');
        $update = [
            'service_admin_id' => $target,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if (Config::all()['attribution_mode'] === 'combined') {
            $update['promo_admin_id'] = $target;
        }
        Db::name('customers')->where('id', (int) $customer['id'])->update($update);
        try {
            \app\service\customer\CustomerNotify::transfer((int) $customer['id'], $oldService, $target);
        } catch (\Throwable) {
            // 通知失败不影响转交
        }
        AuditLog::write($request, 'wecom.sidebar_transfer', '侧边栏转交客户', [
            'customer_id' => (int) $customer['id'], 'service_admin_id' => $target,
        ], ['category' => 'customer', 'target_type' => 'customer', 'target_id' => (int) $customer['id']]);
        return json_ok();
    }

    /** POST /admin/wecomSidebar/complete {external_userid, run_id} */
    public function complete(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.handle')) {
            return $deny;
        }
        $customer = $this->customerByExternal((string) $request->post('external_userid', ''));
        if ($customer === null) {
            return json_fail(404, '客户档案不存在');
        }
        if ($deny = $this->accessGuard($customer, $request)) {
            return $deny;
        }
        $run = $this->runOfCustomer($customer, (int) $request->post('run_id', 0));
        if ($run === null) {
            return json_fail(404, '跟进任务不存在或不属于该客户');
        }
        $this->assertAssignee($run, $request);
        $res = FollowEngine::complete((int) $run['id'], [], (int) $request->adminId, (string) ($request->adminRealName ?: $request->adminName));
        return $res['ok'] ? json_ok(null, $res['msg']) : json_fail(422, $res['msg']);
    }

    /** POST /admin/wecomSidebar/defer {external_userid, run_id, next_at, reason} */
    public function defer(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.handle')) {
            return $deny;
        }
        $customer = $this->customerByExternal((string) $request->post('external_userid', ''));
        if ($customer === null) {
            return json_fail(404, '客户档案不存在');
        }
        if ($deny = $this->accessGuard($customer, $request)) {
            return $deny;
        }
        $run = $this->runOfCustomer($customer, (int) $request->post('run_id', 0));
        if ($run === null) {
            return json_fail(404, '跟进任务不存在或不属于该客户');
        }
        $this->assertAssignee($run, $request);
        $res = FollowEngine::defer(
            (int) $run['id'],
            (string) $request->post('next_at', ''),
            (string) $request->post('reason', ''),
            (int) $request->adminId,
            (string) ($request->adminRealName ?: $request->adminName)
        );
        return $res['ok'] ? json_ok(null, $res['msg']) : json_fail(422, $res['msg']);
    }

    /** POST /admin/wecomSidebar/link {external_userid, product_id?, days?} */
    public function link(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.link')) {
            return $deny;
        }
        $customer = $this->customerByExternal((string) $request->post('external_userid', ''));
        if ($customer === null) {
            return json_fail(404, '客户档案不存在');
        }
        if ($deny = $this->accessGuard($customer, $request)) {
            return $deny;
        }
        $productId = (int) $request->post('product_id', 0) ?: null;
        if ($productId && !Db::name('products')->where('id', $productId)->where('status', 1)->count()) {
            return json_fail(422, '产品不存在或已下架');
        }
        try {
            $link = CustomerService::createLink(
                (int) $customer['id'],
                (int) $request->adminId,
                $productId,
                (int) $request->post('days', 7)
            );
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
        return json_ok($link);
    }

    /** POST /admin/wecomSidebar/productCard {external_userid, product_id} */
    public function productCard(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.link')) {
            return $deny;
        }
        $customer = $this->customerByExternal((string) $request->post('external_userid', ''));
        if ($customer === null) {
            return json_fail(404, '客户档案不存在');
        }
        if ($deny = $this->accessGuard($customer, $request)) {
            return $deny;
        }
        $productId = (int) $request->post('product_id', 0);
        $product = Db::name('products')->where('id', $productId)->where('status', 1)->find();
        if (!$product) {
            return json_fail(422, '产品不存在或已下架');
        }
        $link = CustomerService::createLink((int) $customer['id'], (int) $request->adminId, $productId, 7);
        $commissionView = Rbac::can((int) $request->adminId, 'product.commission_view');
        return json_ok([
            'product' => [
                'id' => (int) $product['id'],
                'title' => (string) $product['title'],
                'subtitle' => (string) $product['subtitle'],
                'cover_img' => (string) ($product['cover_img'] ?? ''),
                'monthly_fee' => $product['monthly_fee'],
                'data_general' => $product['data_general'],
                'contract_period' => $product['contract_period'],
                'sale_price' => $product['sale_price'],
                'commission' => $commissionView ? $product['upstream_commission'] : null,
                'rebate_type' => $commissionView ? $product['rebate_type'] : null,
            ],
            'link' => $link,
        ]);
    }

    /** 按客户收货省/市过滤产品的可发地区（service_regions 省码为 key） */
    private function applyRegionFilter($q, string $province, string $city): void
    {
        $pcode = \app\service\Region::codeByName($province, 1);
        if ($pcode === '') {
            $pcode = \app\service\Region::codeByShortName($province, 1);
        }
        if ($pcode === '') {
            return; // 识别不了就不限制，宁可多给
        }
        $path = '$."' . $pcode . '"';
        if ($city !== '') {
            $ccode = \app\service\Region::codeByName($city, 2, $pcode);
            if ($ccode === '') {
                $siblings = \app\service\Region::cities($pcode);
                $ccode = count($siblings) === 1 ? (string) $siblings[0] : '';
            }
            if ($ccode !== '') {
                $codeJson = json_encode($ccode);
                $q->whereRaw(
                    '(service_regions IS NULL OR JSON_LENGTH(service_regions) = 0'
                    . " OR (JSON_CONTAINS_PATH(service_regions, 'one', ?)"
                    . ' AND (JSON_LENGTH(JSON_EXTRACT(service_regions, ?)) = 0'
                    . ' OR JSON_CONTAINS(JSON_EXTRACT(service_regions, ?), ?))))',
                    [$path, $path, $path, $codeJson]
                );
                return;
            }
        }
        $q->whereRaw(
            '(service_regions IS NULL OR JSON_LENGTH(service_regions) = 0'
            . " OR JSON_CONTAINS_PATH(service_regions, 'one', ?))",
            [$path]
        );
    }

    private function customerByExternal(string $external): ?array
    {
        $external = trim($external);
        if ($external === '') {
            return null;
        }
        $corp = (string) Config::all()['corp_id'];
        return Db::name('customers')->where('corp_id', $corp)->where('external_userid', $external)->find();
    }

    private function accessGuard(array $customer, Request $request): ?\think\Response
    {
        if (!DataScope::canAccessCustomer((int) $customer['id'], $request)) {
            return json_fail(403, '该客户不属于你，无法查看');
        }
        return null;
    }

    private function caps(Request $request): array
    {
        $id = (int) $request->adminId;
        return [
            'tags'       => Rbac::can($id, 'customer.tags'),
            'note'       => Rbac::can($id, 'customer.edit'),
            'transfer'   => Rbac::can($id, 'customer.transfer'),
            'link'       => Rbac::can($id, 'customer.link'),
            'follow'     => Rbac::can($id, 'follow.handle'),
            'commission' => Rbac::can($id, 'product.commission_view'),
        ];
    }

    private function runOfCustomer(array $customer, int $runId): ?array
    {
        if ($runId <= 0) {
            return null;
        }
        return Db::name('order_follow_runs')->alias('r')
            ->join('orders o', 'o.id = r.order_id')
            ->where('r.id', $runId)
            ->where('o.customer_id', (int) $customer['id'])
            ->field('r.*')
            ->find();
    }

    private function assertAssignee(array $run, Request $request): void
    {
        $assignee = (int) ($run['assignee_id'] ?? 0);
        if ($assignee > 0 && $assignee !== (int) $request->adminId
            && !Rbac::can((int) $request->adminId, 'follow.view.all')) {
            throw new \think\exception\HttpResponseException(json_fail(403, '该任务已分配给其他同事'));
        }
    }
}
