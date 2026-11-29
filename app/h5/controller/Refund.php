<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\OrderAccess;
use app\service\refund\RefundRequestService;
use think\facade\Cache;
use think\facade\Db;
use think\Request;

/**
 * C 端：退款申请（免登录，凭订单访问令牌）
 */
class Refund extends BaseController
{
    /** POST /h5/refund/apply {order_token, reason_code, reason_text} */
    public function apply(Request $request)
    {
        $payload = OrderAccess::payload((string) $request->post('order_token', ''));
        if (!$payload || ($payload['scope'] ?? '') !== OrderAccess::SCOPE_ORDER) {
            return json_fail(401, '登录状态已失效，请重新查询订单', ['need_query' => true]);
        }
        $orderNo = (string) ($payload['order_no'] ?? '');
        if ($orderNo === '') {
            return json_fail(401, '登录状态已失效，请重新查询订单', ['need_query' => true]);
        }

        // 同 IP + 订单每小时最多 10 次，防刷
        $ip = $request->ip();
        $key = 'refund_apply:' . $orderNo . ':' . $ip . ':' . intdiv(time(), 3600);
        $count = (int) Cache::store('file')->get($key, 0);
        if ($count >= 10) {
            return json_fail(429, '提交过于频繁，请稍后再试');
        }
        Cache::store('file')->set($key, $count + 1, 3600);

        $order = Db::name('orders')->where('order_no', $orderNo)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }

        $res = RefundRequestService::apply(
            $order,
            (string) $request->post('reason_code', ''),
            (string) $request->post('reason_text', ''),
            $ip
        );
        if (!$res['ok']) {
            return json_fail(422, $res['msg']);
        }

        $req = $res['request'] ?? null;
        $view = RefundRequestService::viewForOrder($order, $req, false);
        return json_ok($view);
    }
}
