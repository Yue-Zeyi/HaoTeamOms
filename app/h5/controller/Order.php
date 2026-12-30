<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\OrderAccess;
use app\service\OrderService;
use app\service\VerifyService;
use app\service\captcha\Manager as CaptchaManager;
use app\service\captcha\Ticket;
use app\service\risk\RiskBlockedException;
use app\service\RiskService;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;
use think\Request;

/**
 * C 端：下单与查单（免登录）
 */
class Order extends BaseController
{
    /**
     * POST /h5/order/parseAddress
     * 粘贴收货信息，解析姓名/手机号/身份证/省市区/详细地址。
     */
    public function parseAddress(Request $request)
    {
        if (empty(\app\service\address\Config::get()['enabled'])) {
            return json_fail(403, '地址智能识别未启用');
        }
        $text = trim((string) $request->post('text', ''));
        if ($text === '') {
            return json_fail(422, '请粘贴收货信息');
        }
        if (strlen($text) > 1000) {
            return json_fail(422, '地址文本过长（最多 1000 字节，约 300 个汉字）');
        }

        $cache = Cache::store('file');
        $ipKey = 'addr:parse:ip:' . md5((string) $request->ip());
        $ipCount = (int) $cache->get($ipKey, 0);
        if ($ipCount >= 10) {
            return json_fail(429, '识别过于频繁，请稍后再试');
        }
        $shop = (string) ($request->shopSession['shop'] ?? '');
        $shopKey = 'addr:parse:shop:' . md5($shop . '|' . $request->ip());
        $shopCount = (int) $cache->get($shopKey, 0);
        if ($shopCount >= 30) {
            return json_fail(429, '识别过于频繁，请稍后再试');
        }
        $cache->set($ipKey, $ipCount + 1, 60);
        $cache->set($shopKey, $shopCount + 1, 3600);

        try {
            $data = \app\service\address\Parser::parse($text);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        } catch (\Throwable $e) {
            // 不把内部异常原文暴露给 C 端
            return json_fail(500, '地址识别失败，请手动填写');
        }
        return json_ok($data);
    }

    /** POST /h5/order/submit 提交订单 */
    public function submit(Request $request)
    {
        // 授权到期/吊销后停止新下单；浏览、查单、支付不受影响
        if (\app\service\License::blocked()) {
            return json_fail(403, \app\service\License::message());
        }

        $data = $request->only([
            'product_id', 'spec_id', 'receiver_name', 'receiver_phone', 'receiver_idcard',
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
                'receiver_district|区县' => 'require',
                'receiver_address|详细地址' => 'require|max:255',
            ])->check($data);
        } catch (\think\exception\ValidateException $e) {
            return json_fail(422, $e->getError());
        }
        $data['ip'] = $request->ip();
        // 店铺会话是唯一归因来源，覆盖前端可伪造的 promo_user/source
        if (!empty($request->shopSession)) {
            $data['promo_user'] = (string) ($request->shopSession['shop'] ?? '');
            $data['source'] = (string) ($request->shopSession['channel'] ?? '');
        }
        // 客户身份只信签名 Cookie，不接受 body 传 customer_id；且必须属于当前店铺
        $customerSession = \app\service\customer\CustomerSession::read($request);
        $currentShop = (string) ($request->shopSession['shop'] ?? '');
        if ($customerSession !== null
            && ($currentShop === '' || (string) ($customerSession['shop'] ?? '') !== $currentShop)) {
            $customerSession = null;
        }
        if ($customerSession) {
            $data['wecom_customer_id'] = (int) $customerSession['customer_id'];
            $data['wecom_customer_admin_id'] = (int) $customerSession['admin_id'];
        }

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

        // 下单即签发「订单访问令牌」，支付页/结果页凭它访问，不再裸传订单号
        $orderToken = OrderAccess::issueOrderToken((string) $order['order_no'], (string) $data['receiver_phone']);
        // 查单凭证：开启查单验证时一并返回，前端存入 localStorage，后续查单免验证码
        $queryToken = null;
        if (OrderAccess::queryConfig()['enabled']) {
            $queryToken = OrderAccess::issueQueryToken((string) $data['receiver_phone']);
        }

        return json_ok([
            'order_no'   => $order['order_no'],
            'order_id'   => (int) ($order['id'] ?? 0),
            'spec_id'    => $order['spec_id'] ?? null,
            'status'     => $order['status'],
            'statusText' => OrderService::STATUS_LABELS[$order['status']],
            'need_pay'   => $order['need_pay'],
            'pay_amount' => $order['pay_amount'],
            'service_mode' => (int) ($order['service_mode'] ?? 0),
            'redirect_url' => $order['redirect_url'] ?? null,
            'order_token' => $orderToken['token'],
            'order_token_expires_at' => $orderToken['expires_at'],
            'query_token' => $queryToken['token'] ?? '',
            'query_token_expires_at' => $queryToken['expires_at'] ?? '',
            'msg'        => ($order['need_pay'] ? '订单已创建，请完成支付' : '下单成功，请耐心等待审核发货') . $pushMsg,
        ]);
    }

    /** POST /h5/order/sendQueryCode  {phone, captcha_token} 发送查单验证码 */
    public function sendQueryCode(Request $request)
    {
        if (!OrderAccess::queryConfig()['enabled']) {
            return json_fail(422, '当前站点未启用查单短信验证');
        }
        $phone = preg_replace('/\D/', '', (string) $request->post('phone', ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
            return json_fail(422, '请输入正确的手机号');
        }
        if (!OrderAccess::smsAvailable()) {
            return json_fail(503, '短信通道暂不可用，请联系店铺客服');
        }

        // 人机验证前置：与下单短信共用同一套票据机制
        $protect = CaptchaManager::config();
        if (($protect['enabled'] ?? true) && ($protect['captcha_provider'] ?? 'pow') !== 'none') {
            $token = (string) $request->post('captcha_token', '');
            if (!Ticket::consume($token)) {
                return json_fail(428, '请先完成人机验证', ['need_captcha' => true]);
            }
        }

        // 同 IP 每分钟 5 次
        $ip = $request->ip();
        $key = 'query_sms:' . $ip . ':' . intdiv(time(), 60);
        $cnt = (int) Cache::store('file')->get($key, 0);
        if ($cnt >= 5) {
            return json_fail(429, '操作过于频繁，请稍后再试');
        }
        Cache::store('file')->set($key, $cnt + 1, 60);

        try {
            return json_ok(VerifyService::sendSms($phone, $ip));
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    /** POST /h5/order/verifyQueryCode  {phone, code} → 查单凭证 */
    public function verifyQueryCode(Request $request)
    {
        if (!OrderAccess::queryConfig()['enabled']) {
            return json_fail(422, '当前站点未启用查单短信验证');
        }
        $phone = preg_replace('/\D/', '', (string) $request->post('phone', ''));
        $code  = trim((string) $request->post('code', ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
            return json_fail(422, '请输入正确的手机号');
        }
        if ($code === '') {
            return json_fail(422, '请输入验证码');
        }

        // 防爆破：同手机号 10 分钟最多 8 次尝试
        $tryKey = 'query_code_try:' . $phone . ':' . intdiv(time(), 600);
        $tries = (int) Cache::store('file')->get($tryKey, 0);
        if ($tries >= 8) {
            return json_fail(429, '验证码错误次数过多，请稍后再试');
        }
        Cache::store('file')->set($tryKey, $tries + 1, 600);

        if (!VerifyService::checkSms($phone, $code)) {
            return json_fail(422, '验证码错误或已过期');
        }
        VerifyService::consumeSmsCode($phone, $code);
        Cache::store('file')->delete($tryKey);

        $token = OrderAccess::issueQueryToken($phone);
        return json_ok([
            'phone'      => $phone,
            'token'      => $token['token'],
            'expires_at' => $token['expires_at'],
            'expires_in' => $token['expires_in'],
        ]);
    }

    /** POST /h5/order/access  {order_no, phone, query_token} → 单订单访问凭证 */
    public function access(Request $request)
    {
        $orderNo = trim((string) $request->post('order_no', ''));
        $phone   = preg_replace('/\D/', '', (string) $request->post('phone', ''));
        $token   = trim((string) $request->post('query_token', ''));
        if ($orderNo === '' || !preg_match('/^1[3-9]\d{9}$/', $phone)) {
            return json_fail(422, '参数不完整');
        }
        if (OrderAccess::queryConfig()['enabled'] && !OrderAccess::verifyQueryToken($token, $phone)) {
            return json_fail(401, '请先验证手机号', ['need_sms' => true]);
        }
        $order = Db::name('orders')
            ->where('order_no', $orderNo)
            ->where('receiver_phone', $phone)
            ->field('order_no, receiver_phone')
            ->find();
        if (!$order) {
            return json_fail(404, '未找到该订单');
        }
        $issued = OrderAccess::issueOrderToken((string) $order['order_no'], $phone);
        return json_ok([
            'order_token' => $issued['token'],
            'expires_at'  => $issued['expires_at'],
            'expires_in'  => $issued['expires_in'],
        ]);
    }

    /** GET /h5/order/query?phone=&token= 按手机号查全部订单（只查此手机号） */
    public function query(Request $request)
    {
        $phone = preg_replace('/\D/', '', (string) $request->get('phone', ''));
        if (strlen($phone) !== 11) {
            return json_fail(422, '请输入正确的手机号');
        }

        $queryCfg = OrderAccess::queryConfig();
        if ($queryCfg['enabled'] && !OrderAccess::verifyQueryToken((string) $request->get('token', ''), $phone)) {
            return json_fail(401, '请先验证手机号', ['need_sms' => true]);
        }

        // 查单自身限频：同 IP 每分钟 10 次（防遍历手机号）
        $ip = $request->ip();
        $cacheKey = 'h5query:' . $ip . ':' . intdiv(time(), 60);
        $count = (int) Cache::store('file')->get($cacheKey, 0);
        if ($count >= 10) {
            return json_fail(429, '查询过于频繁，请稍后再试');
        }
        Cache::store('file')->set($cacheKey, $count + 1, 60);

        $totalAll = (int) Db::name('orders')->where('receiver_phone', $phone)->count();

        $rows = Db::name('orders')
            ->where('receiver_phone', $phone)
            ->order('id', 'desc')
            ->limit(20)
            ->field('id, order_no, product_snapshot, select_number, status, ship_status, express_company, express_no, '
                . 'receiver_name, receiver_phone, '
                . 'active_status, charge_status, activation_time, reject_reason, pay_status, pay_amount, pay_method, '
                . 'created_at, submitted_at, completed_at')
            ->select();

        $orderIds = $rows->column('id');
        $refundMap = \app\service\refund\RefundRequestService::mapByOrderIds($orderIds);
        $priorRefundMap = \app\service\refund\RefundRequestService::orderIdsWithPriorRefund($orderIds);
        $logisticsMap = \app\service\logistics\ExpressSubscribeService::mapByExpressNos(
            array_map(static fn ($v) => (string) $v, $rows->column('express_no'))
        );

        $rows->each(function (&$row) use ($refundMap, $priorRefundMap, $logisticsMap) {
                $snapshot = is_string($row['product_snapshot']) ? (json_decode($row['product_snapshot'], true) ?: []) : [];
                $row['product_title'] = (string) ($snapshot['title'] ?? '');
                $row['product_type']  = (string) ($snapshot['product_type'] ?? 'sim');
                $row['spec_id']       = (int) ($snapshot['spec_id'] ?? 0) ?: null;
                $row['spec_name']     = (string) ($snapshot['spec_name'] ?? '');
                $row['spec_desc']     = (string) ($snapshot['spec_desc'] ?? '');
                $row['service_mode']  = (int) ($snapshot['service_mode'] ?? 0);
                $row['redirect_url']  = (string) ($snapshot['redirect_url'] ?? '');
                // 卡片展示用的产品快照字段（历史单不受产品改价/换图影响）
                $row['cover_img']        = (string) ($snapshot['cover_img'] ?? '');
                $row['monthly_fee']      = $snapshot['monthly_fee'] ?? null;
                $row['data_general']     = (string) ($snapshot['data_general'] ?? '');
                $row['data_directional'] = (string) ($snapshot['data_directional'] ?? '');
                $row['voice_minutes']    = (string) ($snapshot['voice_minutes'] ?? '');
                $row['is_converged']     = (int) ($snapshot['is_converged'] ?? 0);
                $row['broadband_rate']   = (string) ($snapshot['broadband_rate'] ?? '');
                $row['broadband_up_rate'] = (string) ($snapshot['broadband_up_rate'] ?? '');
                $row['broadband_extra']  = (string) ($snapshot['broadband_extra'] ?? '');
                $row['broadband_install_cost'] = ($snapshot['broadband_install_cost'] ?? null) !== null
                    ? (float) $snapshot['broadband_install_cost'] : null;
                $row['broadband_payment_model'] = (int) ($snapshot['broadband_payment_model'] ?? 0) === 1 ? 1 : 0;
                $row['sale_price']       = (float) ($snapshot['sale_price'] ?? 0);
                unset($row['product_snapshot']);
                $row['statusText']  = OrderService::STATUS_LABELS[(int) $row['status']] ?? '';
                $row['activeText']  = [1 => '未激活', 2 => '已激活'][(int) ($row['active_status'] ?? 0)] ?? '';
                $row['chargeText']  = [1 => '未充值', 2 => '已充值'][(int) ($row['charge_status'] ?? 0)] ?? '';
                $row['receiver_phone_masked'] = mask_phone((string) ($row['receiver_phone'] ?? ''));
                unset($row['receiver_phone']);
                $row['pay_expire_at'] = date('Y-m-d H:i:s', OrderAccess::payDeadline($row));
                $row['refund'] = \app\service\refund\RefundRequestService::viewForOrder(
                    $row,
                    $refundMap[(int) $row['id']] ?? null,
                    isset($priorRefundMap[(int) $row['id']])
                );
                $sub = $logisticsMap[(string) ($row['express_no'] ?? '')] ?? null;
                $row['logisticsStatusText'] = '';
                $row['logisticsStatusColor'] = '';
                if ($sub && (!empty($sub['logistics_status']) || !empty($sub['sub_status']))) {
                    $row['logisticsStatusText'] = (string) ($sub['statusText'] ?? '');
                    $row['logisticsStatusColor'] = (string) ($sub['statusColor'] ?? '');
                }
                return $row;
            });

        return json_ok([
            'list' => $rows,
            'total' => $totalAll,
            'shown' => count($rows),
            'query_enabled' => $queryCfg['enabled'],
        ]);
    }

    /** GET /h5/order/progress?orderNo=&phone=&token= 单笔订单进度（含时间线） */
    public function progress(Request $request)
    {
        $orderNo = trim((string) $request->get('orderNo', ''));
        $phone   = preg_replace('/\D/', '', (string) $request->get('phone', ''));
        $token   = (string) $request->get('token', '');
        if ($orderNo === '') {
            return json_fail(422, '参数不完整');
        }

        // 订单令牌可直接看这一单（结果页/支付页用）；否则用手机号 + 查单凭证
        $orderTokenOk = OrderAccess::verifyOrderToken($token, $orderNo);
        if (!$orderTokenOk) {
            if (strlen($phone) !== 11) {
                return json_fail(401, '请先验证手机号', ['need_sms' => true]);
            }
            if (OrderAccess::queryConfig()['enabled'] && !OrderAccess::verifyQueryToken($token, $phone)) {
                return json_fail(401, '请先验证手机号', ['need_sms' => true]);
            }
        }

        $query = Db::name('orders')->where('order_no', $orderNo);
        if (!$orderTokenOk) {
            $query->where('receiver_phone', $phone);
        }
        $order = $query
            ->field('id, order_no, status, ship_status, select_number, device_no, receiver_name, receiver_phone, express_company, express_no, active_status, charge_status, '
                . 'activation_time, recharge_amount, reject_reason, created_at, submitted_at, completed_at, product_snapshot, '
                . 'pay_status, pay_amount, pay_method, pay_time')
            ->find();
        if (!$order) {
            return json_fail(404, '未找到该订单');
        }
        $order['pay_expire_at'] = date('Y-m-d H:i:s', OrderAccess::payDeadline($order));

        $snapshot = is_string($order['product_snapshot']) ? (json_decode($order['product_snapshot'], true) ?: []) : [];
        unset($order['product_snapshot']);
        $order['product_title'] = (string) ($snapshot['title'] ?? '');
        $order['product_type']  = (string) ($snapshot['product_type'] ?? 'sim');
        $order['spec_id']       = (int) ($snapshot['spec_id'] ?? 0) ?: null;
        $order['spec_name']     = (string) ($snapshot['spec_name'] ?? '');
        $order['spec_desc']     = (string) ($snapshot['spec_desc'] ?? '');
        $order['service_mode']  = (int) ($snapshot['service_mode'] ?? 0);
        $order['redirect_url']  = (string) ($snapshot['redirect_url'] ?? '');
        $order['cover_img']     = (string) ($snapshot['cover_img'] ?? '');
        $order['monthly_fee']   = $snapshot['monthly_fee'] ?? null;
        $order['data_general']  = (string) ($snapshot['data_general'] ?? '');
        $order['data_directional'] = (string) ($snapshot['data_directional'] ?? '');
        $order['voice_minutes'] = (string) ($snapshot['voice_minutes'] ?? '');
        $order['is_converged']  = (int) ($snapshot['is_converged'] ?? 0);
        $order['broadband_rate'] = (string) ($snapshot['broadband_rate'] ?? '');
        $order['broadband_up_rate'] = (string) ($snapshot['broadband_up_rate'] ?? '');
        $order['broadband_extra'] = (string) ($snapshot['broadband_extra'] ?? '');
        $order['broadband_install_cost'] = ($snapshot['broadband_install_cost'] ?? null) !== null
            ? (float) $snapshot['broadband_install_cost'] : null;
        $order['broadband_payment_model'] = (int) ($snapshot['broadband_payment_model'] ?? 0) === 1 ? 1 : 0;
        $order['sale_price']    = (float) ($snapshot['sale_price'] ?? 0);
        $order['statusText']    = OrderService::STATUS_LABELS[(int) $order['status']] ?? '';
        $order['activeText']    = [1 => '未激活', 2 => '已激活'][(int) ($order['active_status'] ?? 0)] ?? '';
        $order['chargeText']    = [1 => '未充值', 2 => '已充值'][(int) ($order['charge_status'] ?? 0)] ?? '';
        $order['receiver_phone_masked'] = mask_phone((string) ($order['receiver_phone'] ?? ''));
        unset($order['receiver_phone']);
        $order['refund'] = \app\service\refund\RefundRequestService::viewForOrder(
            $order,
            \app\service\refund\RefundRequestService::latestByOrder((int) $order['id']),
            \app\service\refund\RefundRequestService::hasPriorRefund((int) $order['id'])
        );
        $order['logisticsStatusText'] = '';
        $order['logisticsStatusColor'] = '';
        if (!empty($order['express_no'])) {
            $map = \app\service\logistics\ExpressSubscribeService::mapByExpressNos([(string) $order['express_no']]);
            $sub = $map[(string) $order['express_no']] ?? null;
            if ($sub && (!empty($sub['logistics_status']) || !empty($sub['sub_status']))) {
                $order['logisticsStatusText'] = (string) ($sub['statusText'] ?? '');
                $order['logisticsStatusColor'] = (string) ($sub['statusColor'] ?? '');
            }
        }

        // 注意：order_events 含推送上游、内部备注等运营信息，绝不能透给 C 端。
        // 客户只需要状态时间线，由订单字段推导。
        return json_ok(['order' => $order]);
    }

    /** GET /h5/order/logistics?orderNo=&phone=&token= 物流轨迹（订阅缓存优先，无缓存回退 ApiZes） */
    public function logistics(Request $request)
    {
        $orderNo = trim((string) $request->get('orderNo', ''));
        $phone   = preg_replace('/\D/', '', (string) $request->get('phone', ''));
        $token   = (string) $request->get('token', '');
        if ($orderNo === '') {
            return json_fail(422, '参数不完整');
        }

        $orderTokenOk = OrderAccess::verifyOrderToken($token, $orderNo);
        if (!$orderTokenOk) {
            if (strlen($phone) !== 11) {
                return json_fail(401, '请先验证手机号', ['need_sms' => true]);
            }
            if (OrderAccess::queryConfig()['enabled'] && !OrderAccess::verifyQueryToken($token, $phone)) {
                return json_fail(401, '请先验证手机号', ['need_sms' => true]);
            }
        }

        $query = Db::name('orders')->where('order_no', $orderNo);
        if (!$orderTokenOk) {
            $query->where('receiver_phone', $phone);
        }
        $order = $query->field('id, order_no, express_no, express_company, receiver_phone, status')->find();
        if (!$order) {
            return json_fail(404, '未找到该订单');
        }
        $no = trim((string) ($order['express_no'] ?? ''));
        if ($no === '') {
            return json_fail(422, '该订单还没有物流单号');
        }

        // 防刷：同一订单 + IP 每小时最多 20 次，避免无缓存时反复消耗 ApiZes
        $key = 'h5logistics:' . $no . ':' . $request->ip() . ':' . intdiv(time(), 3600);
        $count = (int) Cache::store('file')->get($key, 0);
        if ($count >= 20) {
            return json_fail(429, '查询过于频繁，请稍后再试');
        }
        Cache::store('file')->set($key, $count + 1, 3600);

        // 1) 物流订阅已有推送轨迹 → 直接读最后一次推送，不再调用接口
        $sub = \app\service\logistics\ExpressSubscribeService::findByExpressNo($no);
        if ($sub) {
            $sub = \app\service\logistics\ExpressSubscribeService::decorate($sub);
            if (!empty($sub['details'])) {
                return json_ok([
                    'express_no'  => $no,
                    'company'     => (string) ($sub['express_company'] ?: $order['express_company']),
                    'logo'        => (string) ($sub['logo'] ?? ''),
                    'traces'      => $sub['details'],
                    'source'      => 'subscription',
                    'updated_at'  => (string) ($sub['updatedAt'] ?? ''),
                    'statusText'  => (string) ($sub['statusText'] ?? ''),
                    'statusColor' => (string) ($sub['statusColor'] ?? ''),
                ]);
            }
        }

        // 2) 没有订阅轨迹 → 回退 ApiZes 实时查询
        try {
            $client = \app\service\SettingService::apiZes('order_query', (int) $order['id'], 'h5');
            $res = $client->express($no, 'auto', (string) ($order['receiver_phone'] ?? ''));
            $raw = $res['raw'];
            $detect = is_array($raw['detect_result'] ?? null) ? $raw['detect_result'] : [];
            $data = is_array($detect['data'] ?? null)
                ? $detect['data']
                : (is_array($raw['data'] ?? null) ? $raw['data'] : []);
            $traces = $data['list'] ?? $data['traces']
                ?? $detect['logisticsList'] ?? $raw['logisticsList'] ?? [];
            if (!is_array($traces)) {
                $traces = [];
            }
            $result = [
                'express_no' => (string) ($detect['number'] ?? $no),
                'company'    => (string) ($detect['expressName'] ?? $data['company'] ?? $order['express_company']),
                'logo'       => (string) ($detect['logo'] ?? ''),
                'traces'     => array_values($traces),
                'source'     => 'apizes',
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            \app\service\logistics\ExpressSubscribeService::cacheManualQuery($order, $result);
            return json_ok($result);
        } catch (\Throwable $e) {
            \think\facade\Log::error('[h5] logistics query failed: ' . $e->getMessage());
            return json_fail(422, '物流查询失败，请稍后重试');
        }
    }
}
