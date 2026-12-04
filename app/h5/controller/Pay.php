<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\h5\WechatSession;
use app\service\wechat\Config as WechatConfig;
use app\service\OrderAccess;
use app\service\pay\PayService;
use RuntimeException;
use think\facade\Db;
use think\Request;

/**
 * C 端：支付发起与状态查询
 *
 * 对外只有两种支付方式：alipay（支付宝）/ wxpay（微信）。
 * 具体走哪个通道、哪个场景由后台「支付配置」绑定决定。
 */
class Pay extends BaseController
{
    /**
     * GET /h5/pay/methods?orderNo=&env=
     *
     * @return {env, methods:[{code,name,icon,color,provider,scene,providerText}], order}
     */
    public function methods(Request $request)
    {
        $orderNo = trim((string) $request->get('orderNo', ''));
        $env = (string) $request->get('env', '');
        if ($env === '' || !in_array($env, ['wechat', 'mobile', 'pc', 'app'], true)) {
            $env = $this->detectEnv((string) $request->header('user-agent', ''));
        }
        if (!OrderAccess::verifyOrderToken((string) $request->get('token', ''), $orderNo)) {
            return json_fail(401, '请先验证订单访问权限', ['need_token' => true]);
        }

        $order = Db::name('orders')->where('order_no', $orderNo)
            ->field('order_no, status, pay_status, pay_amount, pay_method, pay_time, created_at, product_snapshot')->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        $snapshot = is_string($order['product_snapshot'] ?? null)
            ? (json_decode((string) $order['product_snapshot'], true) ?: [])
            : [];
        $expired = OrderAccess::isPayExpired($order);
        $canPay = (int) $order['pay_status'] === 0
            && !$expired
            && !in_array((int) $order['status'], [4], true);

        return json_ok([
            'env'     => $env,
            'methods' => $canPay ? PayService::availableMethods($env) : [],
            'order'   => [
                'order_no'   => $order['order_no'],
                'status'     => (int) $order['status'],
                'product_type' => (string) ($snapshot['product_type'] ?? 'sim'),
                'pay_status' => (int) $order['pay_status'],
                'pay_amount' => (float) $order['pay_amount'],
                'pay_method' => PayService::methodLabel((string) $order['pay_method']),
                'pay_time'   => $order['pay_time'],
                'can_pay'    => $canPay,
                'pay_expired' => $expired,
                'pay_expire_at' => date('Y-m-d H:i:s', OrderAccess::payDeadline($order)),
                'pay_timeout_minutes' => OrderAccess::payTimeoutMinutes(),
            ],
        ]);
    }

    /**
     * POST /h5/pay/create  {orderNo, method:"alipay", auth_code?, env?}
     *
     * @return {ok, pay_type, pay_url?, qr_content?, jsapi_params?, app_params?}
     */
    public function create(Request $request)
    {
        $orderNo = trim((string) $request->post('orderNo', ''));
        $method  = trim((string) $request->post('method', ''));
        if (!OrderAccess::verifyOrderToken((string) $request->post('token', ''), $orderNo)) {
            return json_fail(401, '请先验证订单访问权限', ['need_token' => true]);
        }

        $order = Db::name('orders')->where('order_no', $orderNo)
            ->field('id, order_no, status, pay_status, pay_amount, created_at')->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        if ((int) $order['pay_status'] !== 0) {
            $payStatus = (int) $order['pay_status'];
            return json_fail(422, $payStatus === 1 ? '订单已支付' : ($payStatus === 3 ? '支付失败，请重新下单' : '订单已退款，不能再次支付'));
        }
        if (in_array((int) $order['status'], [4], true)) {
            return json_fail(422, '订单已终止，不能支付');
        }
        if (OrderAccess::isPayExpired($order)) {
            return json_fail(422, '支付已超时，请重新下单');
        }

        // 只接受两个对外支付方式；兼容旧的 channel:scene 写法取其 channel 部分
        if (str_contains($method, ':')) {
            $method = explode(':', $method)[0];
        }
        if (!in_array($method, ['alipay', 'wxpay'], true)) {
            return json_fail(422, '不支持的支付方式');
        }

        $env = (string) $request->post('env', '');
        if ($env === '' || !in_array($env, ['wechat', 'mobile', 'pc', 'app'], true)) {
            $env = $this->detectEnv((string) $request->header('user-agent', ''));
        }

        $extra = ['env' => $env];
        if ($request->post('auth_code')) {
            $extra['auth_code'] = (string) $request->post('auth_code');
        }
        // openid 只信任网页授权写入的 HttpOnly 会话，不接受前端传入
        $wxCfg = WechatConfig::pay();
        $openid = WechatSession::openid($request, 'pay', $wxCfg['appid']);
        if ($openid !== '') {
            $extra['openid'] = $openid;
        }

        try {
            $res = PayService::create((int) $order['id'], $method, $request->ip(), $extra);
            return json_ok($res);
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    /** GET /h5/pay/status?orderNo= 前端轮询支付结果 */
    public function status(Request $request)
    {
        $orderNo = trim((string) $request->get('orderNo', ''));
        if (!OrderAccess::verifyOrderToken((string) $request->get('token', ''), $orderNo)) {
            return json_fail(401, '请先验证订单访问权限', ['need_token' => true]);
        }
        $order = Db::name('orders')->where('order_no', $orderNo)
            ->field('order_no, pay_status, pay_amount, pay_method, pay_time, status, created_at')->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        return json_ok([
            'order_no'   => $order['order_no'],
            'pay_status' => (int) $order['pay_status'],
            'pay_text'   => PayService::STATUS_LABELS[(int) $order['pay_status']] ?? '',
            'pay_amount' => (float) $order['pay_amount'],
            'pay_method' => PayService::methodLabel((string) $order['pay_method']),
            'pay_time'   => $order['pay_time'],
            'status'     => (int) $order['status'],
            'paid'       => (int) $order['pay_status'] === 1,
            'pay_expired' => OrderAccess::isPayExpired($order),
        ]);
    }

    /** 运行环境判断 */
    private function detectEnv(string $ua): string
    {
        $ua = strtolower($ua);
        if (str_contains($ua, 'micromessenger')) {
            return 'wechat';
        }
        if (preg_match('/ipad|tablet|playbook|silk|(android(?!.*mobile))/i', $ua)) {
            return 'pc';
        }
        if (preg_match('/mobile|iphone|ipod|android|blackberry|opera mini|iemobile/i', $ua)) {
            return 'mobile';
        }
        return 'pc';
    }
}
