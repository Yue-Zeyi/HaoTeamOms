<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\customer\CustomerService;
use app\service\DataScope;
use app\service\FieldPermission;
use app\service\Rbac;
use think\facade\Db;
use think\Request;

/**
 * 客户管理（企业微信外部联系人 / 订单客户档案）
 */
class Customer extends BaseController
{
    /** GET /admin/customer/list */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.view')) {
            return $deny;
        }

        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));

        $q = Db::name('customers')->alias('c')
            ->leftJoin('admins sa', 'sa.id = c.service_admin_id')
            ->leftJoin('admins pa', 'pa.id = c.promo_admin_id')
            ->leftJoin('sales_channels sc', 'sc.id = c.source_channel_id')
            ->field('c.*, sa.name AS service_admin_name, sa.username AS service_admin_username,'
                . ' pa.name AS promo_admin_name, pa.username AS promo_admin_username,'
                . ' sc.name AS source_channel_name');

        DataScope::applyCustomer($q, $request, 'c');

        // 关键词仅保留向后兼容；页面使用下面的独立字段筛选
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $q->where(function ($w) use ($keyword) {
                $w->whereLike('c.name', '%' . $keyword . '%')
                    ->whereOr('c.remark', 'like', '%' . $keyword . '%')
                    ->whereOr('c.staff_remark', 'like', '%' . $keyword . '%')
                    ->whereOr('c.primary_phone', 'like', '%' . $keyword . '%')
                    ->whereOr('c.external_userid', 'like', '%' . $keyword . '%');
            });
        }
        $name = trim((string) $request->get('name', ''));
        if ($name !== '') {
            $q->whereLike('c.name', '%' . $name . '%');
        }
        $phone = \app\service\customer\CustomerService::normalizePhone((string) $request->get('phone', ''));
        if ($phone !== '') {
            $q->where(function ($w) use ($phone) {
                $w->where('c.primary_phone', $phone)
                    ->whereOrRaw(
                        'EXISTS (SELECT 1 FROM customer_phones cp WHERE cp.customer_id = c.id AND cp.phone_normalized = ?)',
                        [$phone]
                    );
            });
        }
        $externalUserid = trim((string) $request->get('externalUserid', ''));
        if ($externalUserid !== '') {
            $q->whereLike('c.external_userid', '%' . $externalUserid . '%');
        }
        $remark = trim((string) $request->get('remark', ''));
        if ($remark !== '') {
            $q->whereLike('c.remark', '%' . $remark . '%');
        }
        $staffRemark = trim((string) $request->get('staffRemark', ''));
        if ($staffRemark !== '') {
            $q->whereLike('c.staff_remark', '%' . $staffRemark . '%');
        }
        $serviceId = (int) $request->get('serviceAdminId', 0);
        if ($serviceId > 0) {
            $q->where('c.service_admin_id', $serviceId);
        }
        $promoId = (int) $request->get('promoAdminId', 0);
        if ($promoId > 0) {
            $q->where('c.promo_admin_id', $promoId);
        }
        $channelId = (int) $request->get('channelId', 0);
        if ($channelId > 0) {
            $q->where('c.source_channel_id', $channelId);
        }
        $status = $request->get('status', '');
        if ($status !== '' && $status !== null) {
            $q->where('c.status', (int) $status);
        } else {
            $q->where('c.status', 1);
        }
        $source = trim((string) $request->get('sourceType', ''));
        if ($source !== '') {
            $q->where('c.source_type', $source);
        }
        $hasOrder = $request->get('hasOrder', '');
        if ($hasOrder === '1') {
            $q->where('c.order_count', '>', 0);
        } elseif ($hasOrder === '0') {
            $q->where('c.order_count', 0);
        }
        $tag = trim((string) $request->get('tag', ''));
        if ($tag !== '') {
            $q->whereRaw('EXISTS (SELECT 1 FROM customer_tags ct WHERE ct.customer_id = c.id AND ct.tag = ?)', [$tag]);
        }
        $start = trim((string) $request->get('createdAtStart', ''));
        $end = trim((string) $request->get('createdAtEnd', ''));
        if ($start !== '') {
            $q->where('c.created_at', '>=', $start . ' 00:00:00');
        }
        if ($end !== '') {
            $q->where('c.created_at', '<=', $end . ' 23:59:59');
        }

        $total = (clone $q)->count();
        $rows = $q->order('c.id', 'desc')->page($page, $pageSize)->select()->toArray();

        $ids = array_column($rows, 'id');
        $tags = [];
        if ($ids !== []) {
            foreach (Db::name('customer_tags')->whereIn('customer_id', $ids)->select()->toArray() as $t) {
                $tags[(int) $t['customer_id']][] = (string) $t['tag'];
            }
        }
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['order_count'] = (int) $row['order_count'];
            $row['order_amount'] = (float) $row['order_amount'];
            $row['order_commission'] = (float) $row['order_commission'];
            $row['tags'] = $tags[(int) $row['id']] ?? [];
            $row['service_admin_name'] = $row['service_admin_name'] ?: $row['service_admin_username'];
            $row['promo_admin_name'] = $row['promo_admin_name'] ?: $row['promo_admin_username'];
            unset($row['service_admin_username'], $row['promo_admin_username']);
        }
        unset($row);

        FieldPermission::sanitizeOrderPayload($rows, (int) $request->adminId);
        return json_ok(['list' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /admin/customer/stats 客户看板 */
    public function stats(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.view')) {
            return $deny;
        }

        $base = Db::name('customers')->alias('c');
        DataScope::applyCustomer($base, $request, 'c');
        $total = (clone $base)->where('c.status', 1)->count();

        $monthStart = date('Y-m-01 00:00:00');
        $newMonth = (clone $base)->where('c.status', 1)->where('c.created_at', '>=', $monthStart)->count();

        $linked = (clone $base)->where('c.status', 1)->where('c.order_count', '>', 0)->count();
        $linkRate = $total > 0 ? round($linked / $total * 100, 1) : 0;

        // 跟进逾期统计：直接用 JOIN + 数据范围，避免先取出全部客户 ID 再 whereIn
        $runBase = Db::name('order_follow_runs')->alias('r')
            ->join('orders o', 'o.id = r.order_id')
            ->join('customers c', 'c.id = o.customer_id')
            ->where('c.status', 1)
            ->whereIn('r.status', [0, 1, 2]);
        DataScope::applyCustomer($runBase, $request, 'c');
        $activeRuns = (int) (clone $runBase)->count();
        $overdue = (int) $runBase
            ->whereNotNull('r.due_at')
            ->where('r.due_at', '<', date('Y-m-d H:i:s'))
            ->count();
        $overdueRate = $activeRuns > 0 ? round($overdue / $activeRuns * 100, 1) : 0;

        // 服务人业绩：客户数 / 订单数 / 收款 / 佣金
        $serviceRows = Db::name('customers')->alias('c')
            ->leftJoin('orders o', 'o.customer_id = c.id')
            ->where('c.status', 1)
            ->field('c.service_admin_id, COUNT(DISTINCT c.id) AS customers, COUNT(o.id) AS orders,'
                . ' SUM(CASE WHEN o.pay_status = 1 THEN o.pay_amount ELSE 0 END) AS amount,'
                . ' SUM(COALESCE(o.commission, 0)) AS commission')
            ->group('c.service_admin_id')
            ->order('orders', 'desc')->limit(10)->select()->toArray();
        // 普通员工只能看自己作为服务人的业绩，不能借“推广过我”的客户看到其他服务人
        if (!DataScope::customerAll($request)) {
            $serviceRows = Db::name('customers')->alias('c')
                ->leftJoin('orders o', 'o.customer_id = c.id')
                ->where('c.status', 1)
                ->where('c.service_admin_id', (int) $request->adminId);
            $serviceRows = $serviceRows
                ->field('c.service_admin_id, COUNT(DISTINCT c.id) AS customers, COUNT(o.id) AS orders,'
                    . ' SUM(CASE WHEN o.pay_status = 1 THEN o.pay_amount ELSE 0 END) AS amount,'
                    . ' SUM(COALESCE(o.commission, 0)) AS commission')
                ->group('c.service_admin_id')->order('orders', 'desc')->limit(10)->select()->toArray();
        }
        $adminIds = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r['service_admin_id'] ?? 0),
            $serviceRows
        ))));
        $adminMap = $adminIds === [] ? [] : Db::name('admins')->whereIn('id', $adminIds)->column('name', 'id');
        foreach ($serviceRows as &$r) {
            $r['service_admin_id'] = $r['service_admin_id'] ? (int) $r['service_admin_id'] : null;
            $r['name'] = $r['service_admin_id'] ? (string) ($adminMap[$r['service_admin_id']] ?? '未知') : '未分配';
            $r['customers'] = (int) $r['customers'];
            $r['orders'] = (int) $r['orders'];
            $r['amount'] = (float) $r['amount'];
            $r['commission'] = (float) $r['commission'];
        }
        unset($r);

        $sources = (clone $base)->where('c.status', 1)
            ->field('c.source_type, COUNT(*) AS n')->group('c.source_type')->select()->toArray();
        $sourceMap = [];
        foreach ($sources as $s) {
            $sourceMap[(string) ($s['source_type'] ?: 'unknown')] = (int) $s['n'];
        }

        FieldPermission::sanitizeOrderPayload($serviceRows, (int) $request->adminId);
        return json_ok([
            'total' => $total,
            'new_month' => $newMonth,
            'linked' => $linked,
            'link_rate' => $linkRate,
            'overdue_follow' => $overdue,
            'overdue_rate' => $overdueRate,
            'active_follow' => $activeRuns,
            'service_perf' => $serviceRows,
            'sources' => $sourceMap,
        ]);
    }

    /** GET /admin/customer/timeline?id= 客户统一时间线 */
    public function timeline(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.view')) {
            return $deny;
        }
        $id = (int) $request->get('id', 0);
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权查看');
        }
        $customer = Db::name('customers')->where('id', $id)->find();
        if (!$customer) {
            return json_fail(404, '客户不存在');
        }

        $sourceLabels = [
            'contact_way' => '活码添加',
            'manual' => '手工/导入',
            'import' => '通讯录同步',
            'order' => '订单匹配',
        ];
        $sourceType = (string) ($customer['source_type'] ?? '');
        $items = [];
        $items[] = [
            'type' => 'customer', 'time' => (string) ($customer['wecom_added_at'] ?: $customer['created_at']),
            'title' => '客户进入档案', 'desc' => '来源：' . ($sourceLabels[$sourceType] ?? ($sourceType !== '' ? $sourceType : '未知')),
        ];

        foreach (Db::name('customer_notes')->alias('n')->leftJoin('admins a', 'a.id = n.admin_id')
            ->where('n.customer_id', $id)->field('n.content,n.created_at,a.name AS admin_name')
            ->order('n.id', 'desc')->limit(50)->select()->toArray() as $n) {
            $items[] = [
                'type' => 'note', 'time' => (string) $n['created_at'],
                'title' => '客户备注', 'desc' => (string) $n['content'],
            ];
        }

        $orders = Db::name('orders')->where('customer_id', $id)
            ->field('id,order_no,created_at')->order('id', 'desc')->limit(50)->select()->toArray();
        $orderIds = array_column($orders, 'id');
        $orderNoMap = array_column($orders, 'order_no', 'id');
        foreach ($orders as $o) {
            $items[] = [
                'type' => 'order', 'time' => (string) $o['created_at'],
                'title' => '客户下单 ' . $o['order_no'], 'desc' => '',
            ];
        }
        if ($orderIds !== []) {
            foreach (Db::name('order_events')->whereIn('order_id', $orderIds)
                ->field('order_id,title,created_at')->order('id', 'desc')->limit(100)->select()->toArray() as $ev) {
                $items[] = [
                    'type' => 'order_event', 'time' => (string) $ev['created_at'],
                    'title' => (string) $ev['title'],
                    'desc' => '订单 ' . (string) ($orderNoMap[(int) $ev['order_id']] ?? ''),
                ];
            }
            $runStatus = [0 => '待处理', 1 => '处理中', 2 => '已延后', 3 => '已完成', 4 => '已跳过', 5 => '已取消', 6 => '执行失败'];
            foreach (Db::name('order_follow_runs')->whereIn('order_id', $orderIds)
                ->field('order_id,node_title,status,created_at,completed_at')->order('id', 'desc')->limit(50)->select()->toArray() as $run) {
                $items[] = [
                    'type' => 'follow', 'time' => (string) ($run['completed_at'] ?: $run['created_at']),
                    'title' => '跟进：' . $run['node_title'],
                    'desc' => '状态：' . ($runStatus[(int) $run['status']] ?? '—') . ' · 订单 ' . (string) ($orderNoMap[(int) $run['order_id']] ?? ''),
                ];
            }
        }

        foreach (Db::name('audit_logs')->where('target_type', 'customer')->where('target_id', $id)
            ->field('action,title,admin_name,created_at')->order('id', 'desc')->limit(50)->select()->toArray() as $log) {
            $items[] = [
                'type' => 'audit', 'time' => (string) $log['created_at'],
                'title' => (string) $log['title'], 'desc' => (string) ($log['admin_name'] ?? 'system'),
            ];
        }

        usort($items, static fn($a, $b) => strcmp((string) $b['time'], (string) $a['time']));
        return json_ok(['list' => array_slice($items, 0, 100)]);
    }

    /** GET /admin/customer/detail?id= */
    public function detail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.view')) {
            return $deny;
        }
        $id = (int) $request->get('id', 0);
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权查看');
        }

        CustomerService::refreshStats($id);
        $customer = Db::name('customers')->where('id', $id)->find();
        if (!$customer) {
            return json_fail(404, '客户不存在');
        }

        $service = $customer['service_admin_id']
            ? Db::name('admins')->where('id', (int) $customer['service_admin_id'])->field('id,name,username')->find() : null;
        $promo = $customer['promo_admin_id']
            ? Db::name('admins')->where('id', (int) $customer['promo_admin_id'])->field('id,name,username')->find() : null;
        $staff = Db::name('customer_staff')->alias('s')
            ->leftJoin('admins a', 'a.id = s.admin_id')
            ->where('s.customer_id', $id)
            ->field('s.*, a.name AS admin_name, a.username')
            ->order('s.is_primary', 'desc')->select()->toArray();
        $phones = Db::name('customer_phones')->where('customer_id', $id)->order('is_primary', 'desc')->select()->toArray();
        $tags = Db::name('customer_tags')->where('customer_id', $id)->order('id', 'asc')->select()->toArray();
        $notes = Db::name('customer_notes')->alias('n')
            ->leftJoin('admins a', 'a.id = n.admin_id')
            ->where('n.customer_id', $id)
            ->field('n.*, a.name AS admin_name, a.username')
            ->order('n.id', 'desc')->limit(50)->select()->toArray();
        $orders = Db::name('orders')
            ->where('customer_id', $id)
            ->field('id,order_no,product_id,receiver_name,receiver_phone,select_number,status,pay_status,pay_amount,commission,express_no,created_at')
            ->order('id', 'desc')->limit(20)->select()->toArray();
        $orderTotal = (int) Db::name('orders')->where('customer_id', $id)->count();

        $customer['id'] = (int) $customer['id'];
        $customer['order_count'] = (int) $customer['order_count'];
        $customer['order_amount'] = (float) $customer['order_amount'];
        $customer['order_commission'] = (float) $customer['order_commission'];
        $out = [
            'customer' => $customer,
            'service_admin' => $service,
            'promo_admin' => $promo,
            'staff' => $staff,
            'phones' => $phones,
            'tags' => $tags,
            'notes' => $notes,
            'orders' => $orders,
            'order_total' => $orderTotal,
        ];
        FieldPermission::sanitizeOrderPayload($out, (int) $request->adminId);
        return json_ok($out);
    }

    /** POST /admin/customer/save */
    public function save(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.edit')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权编辑');
        }
        $customer = Db::name('customers')->where('id', $id)->find();
        if (!$customer) {
            return json_fail(404, '客户不存在');
        }

        $name = trim((string) $request->post('name', (string) $customer['name']));
        $remark = trim((string) $request->post('remark', (string) ($customer['remark'] ?? '')));
        $staffRemark = trim((string) $request->post('staff_remark', (string) ($customer['staff_remark'] ?? '')));
        $ageRaw = $request->post('age', null);
        $age = ($ageRaw === null || $ageRaw === '') ? null : max(0, min(120, (int) $ageRaw));
        $gender = max(0, min(2, (int) $request->post('gender', $customer['gender'] ?? 0)));
        $phone = trim((string) $request->post('primary_phone', (string) ($customer['primary_phone'] ?? '')));
        $phoneNorm = $phone !== '' ? CustomerService::normalizePhone($phone) : '';
        if ($phoneNorm !== '' && !preg_match('/^1[3-9]\d{9}$/', $phoneNorm)) {
            return json_fail(422, '手机号格式不正确');
        }

        $update = [
            'name' => mb_substr($name, 0, 100),
            'remark' => mb_substr($remark, 0, 500),
            'staff_remark' => mb_substr($staffRemark, 0, 100),
            'age' => $age,
            'gender' => $gender,
            'primary_phone' => $phoneNorm !== '' ? $phoneNorm : null,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        Db::name('customers')->where('id', $id)->update($update);

        if ($phoneNorm !== '') {
            $norm = $phoneNorm;
            Db::name('customer_phones')->where('customer_id', $id)->update(['is_primary' => 0]);
            $exists = Db::name('customer_phones')->where('customer_id', $id)->where('phone_normalized', $norm)->find();
            if ($exists) {
                Db::name('customer_phones')->where('id', (int) $exists['id'])->update(['is_primary' => 1]);
            } else {
                CustomerService::addPhone($id, $phone, 'manual', true);
            }
        }

        AuditLog::write($request, 'customer.save', '编辑客户资料', [
            'customer_id' => $id,
            'fields' => array_keys($update),
        ], ['category' => 'customer', 'target_type' => 'customer', 'target_id' => $id]);
        return json_ok(['id' => $id]);
    }

    /** POST /admin/customer/note */
    public function note(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.edit')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        $content = trim((string) $request->post('content', ''));
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权操作');
        }
        if ($content === '') {
            return json_fail(422, '备注内容不能为空');
        }
        $now = date('Y-m-d H:i:s');
        $noteId = (int) Db::name('customer_notes')->insertGetId([
            'customer_id' => $id,
            'admin_id' => (int) $request->adminId,
            'content' => mb_substr($content, 0, 2000),
            'source' => 'admin',
            'created_at' => $now,
        ]);
        Db::name('customers')->where('id', $id)->update(['updated_at' => $now]);
        AuditLog::write($request, 'customer.note', '新增客户备注', ['customer_id' => $id, 'note_id' => $noteId], [
            'category' => 'customer', 'target_type' => 'customer', 'target_id' => $id,
        ]);
        return json_ok(['id' => $noteId]);
    }

    /** POST /admin/customer/tags {id, tags:[]} 覆盖式设置手工标签 */
    public function tags(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.tags')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权操作');
        }
        $tags = array_values(array_unique(array_filter(array_map(
            fn($v) => mb_substr(trim((string) $v), 0, 50),
            (array) $request->post('tags', [])
        ))));

        // customer_tags 的唯一键是 (customer_id, tag)，不区分 tag_type；
        // 手工标签与自动/企微标签同名时先给出明确提示，避免插入时 500 并丢掉原手工标签
        $conflicts = $tags === [] ? [] : Db::name('customer_tags')
            ->where('customer_id', $id)
            ->where('tag_type', '<>', 'manual')
            ->whereIn('tag', $tags)
            ->column('tag');
        if ($conflicts !== []) {
            return json_fail(422, '标签已存在（自动/企微标签）：' . implode('、', array_unique($conflicts)));
        }

        $oldTags = Db::name('customer_tags')->where('customer_id', $id)->where('tag_type', 'manual')->column('tag');
        $now = date('Y-m-d H:i:s');
        Db::startTrans();
        try {
            Db::name('customer_tags')->where('customer_id', $id)->where('tag_type', 'manual')->delete();
            if ($tags !== []) {
                $rows = [];
                foreach ($tags as $tag) {
                    $rows[] = [
                        'customer_id' => $id,
                        'tag' => $tag,
                        'tag_type' => 'manual',
                        'created_by' => (int) $request->adminId,
                        'created_at' => $now,
                    ];
                }
                Db::name('customer_tags')->insertAll($rows);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return json_fail(422, '标签保存失败，请稍后重试');
        }
        try {
            $sync = \app\service\wecom\TagSync::pushCustomerTags($id, $oldTags, $tags, (int) $request->adminId);
        } catch (\Throwable $e) {
            $sync = ['ok' => false, 'msg' => '企微同步异常：' . $e->getMessage()];
        }
        AuditLog::write($request, 'customer.tags', '修改客户标签', [
            'customer_id' => $id, 'tags' => $tags, 'wecom_sync' => $sync,
        ], [
            'category' => 'customer', 'target_type' => 'customer', 'target_id' => $id,
        ]);
        return json_ok(['tags' => $tags, 'wecom_sync' => $sync]);
    }

    /** POST /admin/customer/pushTags {id} 把本地手工标签补齐到企微 */
    public function pushTags(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.tags')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权操作');
        }
        $tags = Db::name('customer_tags')->where('customer_id', $id)->where('tag_type', 'manual')->column('tag');
        try {
            $sync = \app\service\wecom\TagSync::pushCustomerTags($id, [], $tags, (int) $request->adminId);
        } catch (\Throwable $e) {
            $sync = ['ok' => false, 'msg' => '企微同步异常：' . $e->getMessage()];
        }
        AuditLog::write($request, 'customer.push_tags', '同步客户标签到企微', [
            'customer_id' => $id, 'tags' => $tags, 'wecom_sync' => $sync,
        ], ['category' => 'customer', 'target_type' => 'customer', 'target_id' => $id]);
        return json_ok(['wecom_sync' => $sync]);
    }

    /** POST /admin/customer/transfer {id, service_admin_id} */
    public function transfer(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.transfer')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        $target = (int) $request->post('service_admin_id', 0);
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权操作');
        }
        if ($target > 0) {
            $admin = Db::name('admins')->where('id', $target)->where('status', 1)->find();
            if (!$admin) {
                return json_fail(422, '目标账户不存在或已停用');
            }
            CustomerService::upsertStaff($id, $target, 'service');
        }
        $oldService = (int) Db::name('customers')->where('id', $id)->value('service_admin_id');
        $update = [
            'service_admin_id' => $target > 0 ? $target : null,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        // 合并归属：转交后推广归属也跟新服务人；分开归属：保留原推广人
        if ($target > 0 && \app\service\wecom\Config::all()['attribution_mode'] === 'combined') {
            $update['promo_admin_id'] = $target;
        }
        Db::name('customers')->where('id', $id)->update($update);
        try {
            \app\service\customer\CustomerNotify::transfer($id, $oldService, $target);
        } catch (\Throwable) {
            // 通知失败不影响转交
        }
        AuditLog::write($request, 'customer.transfer', '转交客户', [
            'customer_id' => $id, 'service_admin_id' => $target,
        ], ['category' => 'customer', 'target_type' => 'customer', 'target_id' => $id]);
        return json_ok(['id' => $id]);
    }

    /** POST /admin/customer/merge {id, target_id} 把 id 合并进 target_id */
    public function merge(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.merge')) {
            return $deny;
        }
        $source = (int) $request->post('id', 0);
        $target = (int) $request->post('target_id', 0);
        if ($source <= 0 || $target <= 0 || $source === $target) {
            return json_fail(422, '请选择两个不同的客户');
        }
        if (!DataScope::canAccessCustomer($source, $request) || !DataScope::canAccessCustomer($target, $request)) {
            return json_fail(403, '客户不存在或无权操作');
        }
        $s = Db::name('customers')->where('id', $source)->find();
        $t = Db::name('customers')->where('id', $target)->find();
        if (!$s || !$t) {
            return json_fail(404, '客户不存在');
        }
        if ((int) $s['status'] !== 1 || (int) $t['status'] !== 1) {
            return json_fail(422, '只能合并状态正常的客户');
        }
        // 合并会迁移订单，必须确保调用者对这些订单有数据范围权限，
        // 不能只校验客户可访问就绕过订单的 DataScope。
        if (!DataScope::orderAll($request)) {
            $totalOrders = (int) Db::name('orders')->where('customer_id', $source)->count();
            $orderQuery = Db::name('orders')->where('customer_id', $source);
            DataScope::applyOrder($orderQuery, $request);
            $accessibleOrders = (int) $orderQuery->count();
            if ($accessibleOrders < $totalOrders) {
                return json_fail(403, '存在无权操作的订单，无法合并');
            }
        }

        Db::startTrans();
        try {
            // 订单、手机号、备注、标签迁移；手机号与标签按唯一键去重
            Db::name('orders')->where('customer_id', $source)->update([
                'customer_id' => $target,
                'customer_match_status' => 'manual',
                'customer_link_source' => 'manual',
            ]);
            foreach (Db::name('customer_phones')->where('customer_id', $source)->select()->toArray() as $p) {
                $exists = Db::name('customer_phones')->where('customer_id', $target)
                    ->where('phone_normalized', $p['phone_normalized'])->find();
                if (!$exists) {
                    Db::name('customer_phones')->where('id', (int) $p['id'])->update(['customer_id' => $target]);
                }
            }
            Db::name('customer_notes')->where('customer_id', $source)->update(['customer_id' => $target]);
            foreach (Db::name('customer_tags')->where('customer_id', $source)->select()->toArray() as $tagRow) {
                $exists = Db::name('customer_tags')->where('customer_id', $target)->where('tag', $tagRow['tag'])->find();
                if (!$exists) {
                    Db::name('customer_tags')->where('id', (int) $tagRow['id'])->update(['customer_id' => $target]);
                }
            }
            // 目标客户没有主手机号时，用迁移过来的号码补上，避免列表显示空手机号
            if (empty($t['primary_phone'])) {
                $primaryPhone = Db::name('customer_phones')
                    ->where('customer_id', $target)
                    ->order('is_primary', 'desc')
                    ->order('id', 'asc')
                    ->value('phone_normalized');
                if ($primaryPhone) {
                    Db::name('customers')->where('id', $target)->update([
                        'primary_phone' => (string) $primaryPhone,
                    ]);
                }
            }
            // 目标客户已有同号/同标签时，源记录已在上面保留，这里清掉残留
            Db::name('customer_phones')->where('customer_id', $source)->delete();
            Db::name('customer_tags')->where('customer_id', $source)->delete();
            Db::name('customer_staff')->where('customer_id', $source)->update(['status' => 0, 'deleted_at' => date('Y-m-d H:i:s')]);
            Db::name('customers')->where('id', $source)->update([
                'status' => 3,
                'remark' => mb_substr(trim((string) ($s['remark'] ?? '') . ' [已合并到 #' . $target . ']'), 0, 500),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return json_fail(422, '合并失败：' . $e->getMessage());
        }

        CustomerService::refreshStats($target);
        AuditLog::write($request, 'customer.merge', '合并客户', [
            'source_id' => $source, 'target_id' => $target,
        ], ['category' => 'customer', 'target_type' => 'customer', 'target_id' => $target, 'level' => 2]);
        return json_ok(['target_id' => $target]);
    }

    /** POST /admin/customer/status {id, status:1|4} 停用/恢复客户（3=已合并不可改） */
    public function status(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.edit')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        $status = (int) $request->post('status', 0);
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权操作');
        }
        if (!in_array($status, [1, 4], true)) {
            return json_fail(422, '状态仅支持 1正常 / 4停用');
        }
        $current = (int) Db::name('customers')->where('id', $id)->value('status');
        if ($current === 3) {
            return json_fail(422, '已合并客户不可修改状态');
        }
        if ($current === 2) {
            return json_fail(422, '已删除客户不可修改状态');
        }
        Db::name('customers')->where('id', $id)->update([
            'status' => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        AuditLog::write($request, 'customer.status', $status === 1 ? '恢复客户' : '停用客户', [
            'customer_id' => $id, 'status' => $status,
        ], ['category' => 'customer', 'target_type' => 'customer', 'target_id' => $id]);
        return json_ok(['id' => $id, 'status' => $status]);
    }

    /** POST /admin/customer/unbindOrders {id, order_ids:[]} 解绑已关联订单 */
    public function unbindOrders(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.bind')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        $orderIds = array_values(array_unique(array_filter(array_map('intval', (array) $request->post('order_ids', [])))));
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权操作');
        }
        if ($orderIds === []) {
            return json_fail(422, '请选择要解绑的订单');
        }
        $ok = 0;
        $skipped = [];
        foreach (Db::name('orders')->whereIn('id', $orderIds)->field('id,customer_id')->select()->toArray() as $o) {
            if ((int) ($o['customer_id'] ?? 0) !== $id
                || !DataScope::canAccessOrder((int) $o['id'], $request)) {
                $skipped[] = (int) $o['id'];
                continue;
            }
            Db::name('orders')->where('id', (int) $o['id'])->update([
                'customer_id' => null,
                'service_admin_id' => null,
                'service_admin_name' => null,
                'customer_match_status' => 'unmatched',
                'customer_link_source' => null,
                'customer_phone_mismatch' => 0,
                'attribution_conflict' => 0,
                'customer_linked_at' => null,
            ]);
            $ok++;
        }
        CustomerService::refreshStats($id);
        AuditLog::write($request, 'customer.unbind_orders', '解绑客户订单', [
            'customer_id' => $id, 'unbound' => $ok, 'skipped' => $skipped,
        ], ['category' => 'customer', 'target_type' => 'customer', 'target_id' => $id]);
        return json_ok(['unbound' => $ok, 'skipped' => $skipped]);
    }

    /** GET /admin/customer/matchPreview?id= 预览可绑定的历史订单 */
    public function matchPreview(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.view')) {
            return $deny;
        }
        $id = (int) $request->get('id', 0);
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权查看');
        }
        $phones = Db::name('customer_phones')->where('customer_id', $id)->column('phone_normalized');
        $primary = Db::name('customers')->where('id', $id)->value('primary_phone');
        if ($primary) {
            $phones[] = CustomerService::normalizePhone((string) $primary);
        }
        $phones = array_values(array_unique(array_filter($phones)));
        if ($phones === []) {
            return json_ok(['list' => [], 'total' => 0]);
        }
        $q = Db::name('orders')
            ->whereIn('receiver_phone', $phones)
            ->where(function ($q) {
                $q->whereNull('customer_id')->whereOr('customer_id', 0);
            });
        // 预览历史订单也必须遵守订单数据范围，不能只靠客户权限
        DataScope::applyOrder($q, $request);
        $rows = $q
            ->field('id,order_no,receiver_name,receiver_phone,status,pay_amount,created_at')
            ->order('id', 'desc')->limit(100)->select()->toArray();
        \app\service\FieldPermission::sanitizeOrderPayload($rows, (int) $request->adminId);
        return json_ok(['list' => $rows, 'total' => count($rows)]);
    }

    /** POST /admin/customer/bindOrders {id, order_ids:[]} */
    public function bindOrders(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.bind')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        $orderIds = array_values(array_unique(array_filter(array_map('intval', (array) $request->post('order_ids', [])))));
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权操作');
        }
        if ($orderIds === []) {
            return json_fail(422, '请选择要绑定的订单');
        }
        $customer = Db::name('customers')->where('id', $id)->find();
        if (!$customer) {
            return json_fail(404, '客户不存在');
        }
        $phones = Db::name('customer_phones')->where('customer_id', $id)->column('phone_normalized');
        if (!empty($customer['primary_phone'])) {
            $phones[] = CustomerService::normalizePhone((string) $customer['primary_phone']);
        }
        $phones = array_values(array_unique(array_filter($phones)));
        if ($phones === []) {
            return json_fail(422, '该客户还没有手机号，请先补充');
        }

        $ok = 0;
        $skipped = [];
        foreach (Db::name('orders')->whereIn('id', $orderIds)->field('id,receiver_phone,customer_id')->select()->toArray() as $o) {
            if (!DataScope::canAccessOrder((int) $o['id'], $request)) {
                $skipped[] = (int) $o['id'];
                continue;
            }
            $phone = CustomerService::normalizePhone((string) $o['receiver_phone']);
            if (!in_array($phone, $phones, true)) {
                $skipped[] = (int) $o['id'];
                continue;
            }
            if ((int) ($o['customer_id'] ?? 0) > 0 && (int) $o['customer_id'] !== $id) {
                $skipped[] = (int) $o['id'];
                continue;
            }
            Db::name('orders')->where('id', (int) $o['id'])->update([
                'customer_id' => $id,
                'service_admin_id' => $customer['service_admin_id'] ?: null,
                'service_admin_name' => $customer['service_admin_id']
                    ? (string) Db::name('admins')->where('id', (int) $customer['service_admin_id'])->value('name') : null,
                'customer_match_status' => 'manual',
                'customer_link_source' => 'manual',
                'customer_linked_at' => date('Y-m-d H:i:s'),
            ]);
            $ok++;
        }
        CustomerService::refreshStats($id);
        AuditLog::write($request, 'customer.bind_orders', '绑定客户历史订单', [
            'customer_id' => $id, 'bound' => $ok, 'skipped' => $skipped,
        ], ['category' => 'customer', 'target_type' => 'customer', 'target_id' => $id]);
        return json_ok(['bound' => $ok, 'skipped' => $skipped]);
    }

    /** POST /admin/customer/link {id, product_id?, days?} */
    public function link(Request $request)
    {
        if ($deny = Rbac::guard($request, 'customer.link')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        if ($id <= 0 || !DataScope::canAccessCustomer($id, $request)) {
            return json_fail(403, '客户不存在或无权操作');
        }
        $adminId = (int) $request->adminId;
        $customer = Db::name('customers')->where('id', $id)->find();
        // 有全部权限时可以指定以某员工店铺生成链接；否则只能用自己的
        if (DataScope::customerAll($request)) {
            $adminId = (int) $request->post('admin_id', $adminId) ?: $adminId;
        }
        try {
            $link = CustomerService::createLink(
                $id,
                $adminId,
                (int) $request->post('product_id', 0) ?: null,
                (int) $request->post('days', 7)
            );
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
        AuditLog::write($request, 'customer.link', '生成客户专属链接', [
            'customer_id' => $id, 'admin_id' => $adminId, 'expires_at' => $link['expires_at'],
        ], ['category' => 'customer', 'target_type' => 'customer', 'target_id' => $id]);
        return json_ok($link);
    }
}
