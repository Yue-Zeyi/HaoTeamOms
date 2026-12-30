<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\DataScope;
use app\service\OrderService;
use app\service\FieldPermission;
use app\service\pay\PayService;
use app\service\Rbac;
use app\service\refund\RefundRequestService;
use think\facade\Db;
use think\Request;

/**
 * 后台：客户退款申请审核
 */
class Refund extends BaseController
{
    /** GET /admin/refund/list */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.refund')) {
            return $deny;
        }

        $query = $this->baseQuery($request);

        $status = $request->get('status', '');
        if ($status !== '' && $status !== null) {
            $query->where('r.status', (int) $status);
        }
        $orderNo = trim((string) $request->get('orderNo', ''));
        if ($orderNo !== '') {
            $query->whereLike('r.order_no', "%{$orderNo}%");
        }
        $phone = preg_replace('/\D/', '', (string) $request->get('receiverPhone', ''));
        if ($phone !== '') {
            $query->where('o.receiver_phone', $phone);
        }
        $start = (string) $request->get('createdAtStart', '');
        $end = (string) $request->get('createdAtEnd', '');
        if ($start !== '') {
            $query->where('r.created_at', '>=', $start . ' 00:00:00');
        }
        if ($end !== '') {
            $query->where('r.created_at', '<=', $end . ' 23:59:59');
        }

        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('pageSize', 15)));
        $total = (clone $query)->count();
        $rows = $query
            ->field('r.*, o.receiver_name, o.receiver_phone, o.product_snapshot, o.status AS order_status, '
                . 'o.pay_status, o.pay_amount, o.pay_method, o.pay_transaction_id, o.pay_time, o.created_at AS order_created_at')
            ->order('r.id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $row) {
            $snapshot = is_string($row['product_snapshot'] ?? null)
                ? (json_decode((string) $row['product_snapshot'], true) ?: [])
                : [];
            unset($row['product_snapshot']);
            $row['product_title'] = (string) ($snapshot['title'] ?? '');
            $row['statusText'] = RefundRequestService::STATUS_LABELS[(int) $row['status']] ?? '';
            $row['reasonLabel'] = RefundRequestService::REASON_LABELS[(string) $row['reason_code']] ?? '其他';
            $row['orderStatusText'] = OrderService::STATUS_LABELS[(int) $row['order_status']] ?? '';
            $row['payMethodText'] = PayService::methodLabel((string) ($row['pay_method'] ?? ''));
            $list[] = $row;
        }
        FieldPermission::sanitizeOrderPayload($list, (int) $request->adminId);

        $stats = [];
        foreach (RefundRequestService::STATUS_LABELS as $k => $label) {
            $stats[$k] = 0;
        }
        $statRows = $this->baseQuery($request)
            ->group('r.status')
            ->column('COUNT(*) AS n', 'r.status');
        foreach ($statRows as $k => $n) {
            $stats[(int) $k] = (int) $n;
        }

        return json_ok([
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'stats' => $stats,
            'labels' => RefundRequestService::STATUS_LABELS,
        ]);
    }

    /** GET /admin/refund/detail?id= */
    public function detail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.refund')) {
            return $deny;
        }
        $row = Db::name('refund_requests')->where('id', (int) $request->get('id', 0))->find();
        if (!$row) {
            return json_fail(404, '退款申请不存在');
        }
        $order = Db::name('orders')->where('id', (int) $row['order_id'])->find();
        if (!$order || !DataScope::canAccessOrder((int) $row['order_id'], $request)) {
            return json_fail(403, '无权查看该退款申请');
        }
        $row['statusText'] = RefundRequestService::STATUS_LABELS[(int) $row['status']] ?? '';
        $row['reasonLabel'] = RefundRequestService::REASON_LABELS[(string) $row['reason_code']] ?? '其他';

        $snapshot = is_string($order['product_snapshot'] ?? null)
            ? (json_decode((string) $order['product_snapshot'], true) ?: [])
            : [];
        $out = [
            'request' => $row,
            'order' => [
                'id' => (int) $order['id'],
                'order_no' => (string) $order['order_no'],
                'status' => (int) $order['status'],
                'statusText' => OrderService::STATUS_LABELS[(int) $order['status']] ?? '',
                'receiver_name' => (string) $order['receiver_name'],
                'receiver_phone' => (string) $order['receiver_phone'],
                'receiver_address' => (string) ($order['receiver_province'] . $order['receiver_city'] . $order['receiver_district'] . $order['receiver_address']),
                'product_title' => (string) ($snapshot['title'] ?? ''),
                'pay_status' => (int) $order['pay_status'],
                'pay_amount' => (float) $order['pay_amount'],
                'pay_method' => (string) ($order['pay_method'] ?? ''),
                'payMethodText' => PayService::methodLabel((string) ($order['pay_method'] ?? '')),
                'pay_transaction_id' => (string) ($order['pay_transaction_id'] ?? ''),
                'pay_time' => (string) ($order['pay_time'] ?? ''),
                'express_no' => (string) ($order['express_no'] ?? ''),
                'created_at' => (string) $order['created_at'],
            ],
        ];
        FieldPermission::sanitizeOrderPayload($out, (int) $request->adminId);
        return json_ok($out);
    }

    /** POST /admin/refund/approve {id} */
    public function approve(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.refund')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        $row = Db::name('refund_requests')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '退款申请不存在');
        }
        if (!DataScope::canAccessOrder((int) $row['order_id'], $request)) {
            return json_fail(403, '无权审核该退款申请');
        }

        $res = RefundRequestService::approve($id, (int) $request->adminId, (string) $request->adminName);
        AuditLog::write($request, 'order.refund_approve', $res['ok'] ? '退款申请通过并退款成功' : '退款申请通过但退款失败', [
            'request_id' => $id,
            'order_no' => (string) $row['order_no'],
            'amount' => (float) $row['amount'],
            'ok' => $res['ok'],
            'msg' => $res['msg'],
        ], [
            'category' => 'order',
            'target_type' => 'order',
            'target_id' => (int) $row['order_id'],
            'order_no' => (string) $row['order_no'],
            'level' => $res['ok'] ? 1 : 3,
        ]);

        return $res['ok'] ? json_ok(null, $res['msg']) : json_fail(422, $res['msg']);
    }

    /** POST /admin/refund/reject {id, reject_reason, admin_note?} */
    public function reject(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.refund')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        $reason = trim((string) $request->post('reject_reason', ''));
        $note = trim((string) $request->post('admin_note', ''));
        $row = Db::name('refund_requests')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '退款申请不存在');
        }
        if (!DataScope::canAccessOrder((int) $row['order_id'], $request)) {
            return json_fail(403, '无权审核该退款申请');
        }

        $res = RefundRequestService::reject($id, $reason, $note, (int) $request->adminId, (string) $request->adminName);
        AuditLog::write($request, 'order.refund_reject', $res['ok'] ? '拒绝退款申请' : '拒绝退款申请失败', [
            'request_id' => $id,
            'order_no' => (string) $row['order_no'],
            'amount' => (float) $row['amount'],
            'reject_reason' => $reason,
            'ok' => $res['ok'],
            'msg' => $res['msg'],
        ], [
            'category' => 'order',
            'target_type' => 'order',
            'target_id' => (int) $row['order_id'],
            'order_no' => (string) $row['order_no'],
            'level' => $res['ok'] ? 1 : 2,
        ]);

        return $res['ok'] ? json_ok(null, $res['msg']) : json_fail(422, $res['msg']);
    }

    /** 带数据范围的退款申请查询 */
    private function baseQuery(Request $request)
    {
        $query = Db::name('refund_requests')->alias('r')
            ->join('orders o', 'o.id = r.order_id');
        if (!DataScope::orderAll($request)) {
            $query->where('o.promo_user_id', (int) $request->adminId);
        }
        return $query;
    }
}
