<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\OrderService;
use app\service\risk\RiskBlockedException;
use app\service\RiskService;
use RuntimeException;
use think\facade\Db;
use think\Request;

/**
 * C 端：下单与查单（免登录）
 */
class Order extends BaseController
{
    /** POST /h5/order/submit 提交订单 */
    public function submit(Request $request)
    {
        $data = $request->only([
            'product_id', 'receiver_name', 'receiver_phone', 'receiver_idcard',
            'receiver_province', 'receiver_city', 'receiver_district', 'receiver_address',
            // 行政区划编码（可选：老版本 H5 不传也能下单）
            'receiver_province_code', 'receiver_city_code', 'receiver_district_code',
            'select_number', 'photos', 'source', 'promo_user', 'sms_code', 'verify_token',
            'captcha_token',
        ]);

        try {
            validate([
                'product_id|产品'     => 'require',
                'receiver_name|姓名'  => 'require|max:50',
                'receiver_phone|手机号' => 'require|mobile',
                'receiver_province|省份' => 'require',
                'receiver_city|城市'   => 'require',
                'receiver_address|详细地址' => 'require|max:255',
            ])->check($data);
        } catch (\think\exception\ValidateException $e) {
            return json_fail(422, $e->getError());
        }
        $data['ip'] = $request->ip();

        try {
            // 风控 captcha 动作需要人机验证票据，交给 OrderService 内部按需校验
            $data['captcha_token'] = (string) ($data['captcha_token'] ?? '');
            $order = OrderService::createFromH5($data, (string) $request->header('user-agent', ''));
        } catch (RiskBlockedException $e) {
            // 风控拦截：按动作返回不同状态码，前端据此弹对应验证
            $status = $e->action === 'captcha' || $e->action === 'sms' ? 428 : 422;
            return json_fail($status, $e->getMessage(), [
                'action' => $e->action,   // captcha / sms / reject
                'rule'   => $e->rule,
                'hit_id' => $e->hitId,
            ]);
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }

        // 免费单：已支付等价态，立即推上游；付费单等支付回调推
        $pushMsg = '';
        if (!$order['need_pay']) {
            $push = OrderService::autoPushAfterPaid((int) $order['id']);
            if (!$push['ok'] && $push['msg'] !== '无需推送') {
                $pushMsg = '（上游推送失败，稍后自动重试或联系客服）';
            }
        }

        return json_ok([
            'order_no'   => $order['order_no'],
            'status'     => $order['status'],
            'statusText' => OrderService::STATUS_LABELS[$order['status']],
            'need_pay'   => $order['need_pay'],
            'pay_amount' => $order['pay_amount'],
            'msg'        => ($order['need_pay'] ? '订单已创建，请完成支付' : '下单成功，请耐心等待审核发货') . $pushMsg,
        ]);
    }

    /** GET /h5/order/query?phone= 按手机号查全部订单（只查此手机号） */
    public function query(Request $request)
    {
        $phone = preg_replace('/\D/', '', (string) $request->get('phone', ''));
        if (strlen($phone) !== 11) {
            return json_fail(422, '请输入正确的手机号');
        }

        // 查单自身限频：同 IP 每分钟 10 次（防遍历手机号）
        $ip = $request->ip();
        $cacheKey = 'h5query:' . $ip . ':' . intdiv(time(), 60);
        $count = (int) \think\facade\Cache::store('file')->get($cacheKey, 0);
        if ($count >= 10) {
            return json_fail(429, '查询过于频繁，请稍后再试');
        }
        \think\facade\Cache::store('file')->set($cacheKey, $count + 1, 60);

        $rows = Db::name('orders')
            ->where('receiver_phone', $phone)
            ->order('id', 'desc')
            ->limit(20)
            ->field('id, order_no, product_snapshot, select_number, status, express_company, express_no, '
                . 'number_status, activation_time, reject_reason, pay_status, pay_amount, pay_method, '
                . 'created_at, submitted_at, completed_at')
            ->select()
            ->each(function (&$row) {
                $snapshot = is_string($row['product_snapshot']) ? (json_decode($row['product_snapshot'], true) ?: []) : [];
                $row['product_title'] = (string) ($snapshot['title'] ?? '');
                // 卡片展示用的产品快照字段（历史单不受产品改价/换图影响）
                $row['cover_img']        = (string) ($snapshot['cover_img'] ?? '');
                $row['monthly_fee']      = $snapshot['monthly_fee'] ?? null;
                $row['data_general']     = (string) ($snapshot['data_general'] ?? '');
                $row['data_directional'] = (string) ($snapshot['data_directional'] ?? '');
                $row['voice_minutes']    = (string) ($snapshot['voice_minutes'] ?? '');
                $row['sale_price']       = (float) ($snapshot['sale_price'] ?? 0);
                unset($row['product_snapshot']);
                $row['statusText']  = OrderService::STATUS_LABELS[(int) $row['status']] ?? '';
                $row['numberText']  = $row['number_status'] !== null
                    ? (OrderService::NUMBER_STATUS_LABELS[(int) $row['number_status']] ?? '') : '';
                return $row;
            });

        return json_ok(['list' => $rows, 'total' => count($rows)]);
    }

    /** GET /h5/order/progress?orderNo=&phone= 单笔订单进度（含时间线） */
    public function progress(Request $request)
    {
        $orderNo = trim((string) $request->get('orderNo', ''));
        $phone   = preg_replace('/\D/', '', (string) $request->get('phone', ''));
        if ($orderNo === '' || strlen($phone) !== 11) {
            return json_fail(422, '参数不完整');
        }

        $order = Db::name('orders')
            ->where('order_no', $orderNo)
            ->where('receiver_phone', $phone)
            ->field('order_no, status, select_number, receiver_phone, express_company, express_no, number_status, '
                . 'activation_time, recharge_amount, reject_reason, created_at, submitted_at, completed_at, product_snapshot')
            ->find();
        if (!$order) {
            return json_fail(404, '未找到该订单');
        }

        $snapshot = is_string($order['product_snapshot']) ? (json_decode($order['product_snapshot'], true) ?: []) : [];
        unset($order['product_snapshot']);
        $order['product_title'] = (string) ($snapshot['title'] ?? '');
        $order['statusText']    = OrderService::STATUS_LABELS[(int) $order['status']] ?? '';
        $order['numberText']    = $order['number_status'] !== null
            ? (OrderService::NUMBER_STATUS_LABELS[(int) $order['number_status']] ?? '') : '';

        // 注意：order_events 含推送上游、内部备注等运营信息，绝不能透给 C 端。
        // 客户只需要状态时间线，由订单字段推导。
        return json_ok(['order' => $order]);
    }
}
