<?php
declare(strict_types=1);

namespace app\service\pay;

use app\service\http\HttpFactory;
use GuzzleHttp\Exception\GuzzleException;

use RuntimeException;

/**
 * 微信支付（支持 V2 与 V3）
 *
 * == V2（MD5/HMAC-SHA256 + XML）==
 *   native  POST https://api.mch.weixin.qq.com/pay/unifiedorder  trade_type=NATIVE  → code_url
 *   h5      trade_type=MWEB                                      → mweb_url
 *   jsapi   trade_type=JSAPI（需 openid）                        → prepay_id + 前端签名
 *   app     trade_type=APP                                       → prepay_id + 前端签名
 *   签名：剔除 sign 与空值，key 升序拼 `k=v&...` + `&key=API密钥`，MD5 大写
 *   回调：XML，返回 <xml><return_code>SUCCESS</return_code></xml>
 *
 * == V3（SHA256-RSA2048 + JSON）==
 *   native  POST /v3/pay/transactions/native  → code_url
 *   h5      POST /v3/pay/transactions/h5      → h5_url
 *   jsapi   POST /v3/pay/transactions/jsapi   → prepay_id
 *   app     POST /v3/pay/transactions/app     → prepay_id
 *   签名：`method\nurl\ntimestamp\nnonce\nbody\n` → SHA256-RSA2048（商户私钥）→ Authorization 头
 *   回调：JSON + Wechatpay-Signature 验签（平台证书/公钥）+ resource 用 APIv3 密钥 AES-256-GCM 解密
 *   应答：HTTP 200 + {"code":"SUCCESS"}
 */
class WxpayClient implements PayInterface
{
    private const HOST_V2 = 'https://api.mch.weixin.qq.com';
    private const HOST_V3 = 'https://api.mch.weixin.qq.com';

    public function __construct(private readonly array $cfg)
    {
    }

    /**
     * 本客户端支持的场景
     *
     * 不含 app：系统只有浏览器端（PC / 手机 / 微信内），没有原生 App。
     * 实现层仍保留 app 分支，以兼容历史数据，只是不再允许勾选。
     */
    public static function scenes(): array
    {
        return ['native', 'h5', 'jsapi'];
    }

    private function isV3(): bool
    {
        return (string) ($this->cfg['version'] ?? 'v3') === 'v3';
    }

    private function siteUrl(): string
    {
        return rtrim((string) \app\service\SettingService::get('site_url', ''), '/');
    }

    // ------------------------------------------------------------------
    // 创建支付
    // ------------------------------------------------------------------

    public function create(array $order, string $scene = '', array $extra = []): array
    {
        $scene = $scene === '' ? 'native' : $scene;
        if (!in_array($scene, self::scenes(), true)) {
            throw new RuntimeException('微信支付不支持的支付场景：' . $scene);
        }
        return $this->isV3()
            ? $this->createV3($order, $scene, $extra)
            : $this->createV2($order, $scene, $extra);
    }

    // ==================== V2 ====================

    private function createV2(array $order, string $scene, array $extra): array
    {
        $tradeType = match ($scene) {
            'native' => 'NATIVE',
            'h5'     => 'MWEB',
            'jsapi'  => 'JSAPI',
            'app'    => 'APP',
        };

        $params = [
            'appid'            => (string) ($this->cfg['app_id'] ?? ''),
            'mch_id'           => (string) ($this->cfg['mch_id'] ?? ''),
            'nonce_str'        => bin2hex(random_bytes(16)),
            'body'             => mb_substr((string) $order['subject'], 0, 120),
            'out_trade_no'     => (string) $order['order_no'],
            'total_fee'        => (int) round((float) $order['amount'] * 100),
            'spbill_create_ip' => (string) ($order['ip'] ?: '127.0.0.1'),
            'notify_url'       => $this->siteUrl() . '/callback/pay/wxpayNotify',
            'trade_type'       => $tradeType,
        ];
        if ($scene === 'h5') {
            $params['scene_info'] = json_encode([
                'h5_info' => ['type' => 'Wap', 'wap_url' => $this->siteUrl(), 'wap_name' => '号卡办理'],
            ], JSON_UNESCAPED_UNICODE);
        }
        if ($scene === 'jsapi') {
            $openid = (string) ($extra['openid'] ?? '');
            if ($openid === '') {
                throw new RuntimeException('微信 JSAPI 支付需要用户 openid');
            }
            $params['openid'] = $openid;
        }
        $params['sign'] = $this->signV2($params);

        $resp = $this->postXml(self::HOST_V2 . '/pay/unifiedorder', $this->toXml($params));
        if (($resp['return_code'] ?? '') !== 'SUCCESS') {
            throw new RuntimeException('微信下单失败：' . ($resp['return_msg'] ?? '未知'));
        }
        if (($resp['result_code'] ?? '') !== 'SUCCESS') {
            throw new RuntimeException('微信下单失败：' . ($resp['err_code_des'] ?? $resp['err_code'] ?? '未知'));
        }

        if ($scene === 'native') {
            return ['ok' => true, 'pay_type' => 'qrcode', 'qr_content' => (string) ($resp['code_url'] ?? ''), 'raw' => $resp];
        }
        if ($scene === 'h5') {
            $url = (string) ($resp['mweb_url'] ?? '');
            if ($url === '') {
                throw new RuntimeException('微信未返回 H5 支付地址');
            }
            // 回跳参数
            $url .= (str_contains($url, '?') ? '&' : '?')
                . 'redirect_url=' . urlencode($this->siteUrl() . '/site/result/' . $order['order_no']);
            return ['ok' => true, 'pay_type' => 'redirect', 'pay_url' => $url, 'raw' => $resp];
        }
        // jsapi / app：返回前端调起参数
        $prepayId = (string) ($resp['prepay_id'] ?? '');
        if ($prepayId === '') {
            throw new RuntimeException('微信未返回 prepay_id');
        }
        return [
            'ok' => true, 'pay_type' => 'jsapi', 'raw' => $resp,
            'jsapi_params' => $this->buildJsapiParamsV2($prepayId, $scene),
        ];
    }

    /** V2 前端调起参数（含二次签名） */
    private function buildJsapiParamsV2(string $prepayId, string $scene): array
    {
        $params = [
            'appId'     => (string) ($this->cfg['app_id'] ?? ''),
            'timeStamp' => (string) time(),
            'nonceStr'  => bin2hex(random_bytes(16)),
            'package'   => 'prepay_id=' . $prepayId,
            'signType'  => 'MD5',
        ];
        $params['paySign'] = $this->signV2($params);
        if ($scene === 'app') {
            // APP 调起字段名不同
            return [
                'appid'     => $params['appId'],
                'partnerid' => (string) ($this->cfg['mch_id'] ?? ''),
                'prepayid'  => $prepayId,
                'package'   => 'Sign=WXPay',
                'noncestr'  => $params['nonceStr'],
                'timestamp' => $params['timeStamp'],
                'sign'      => $this->signV2([
                    'appid'     => $params['appId'],
                    'partnerid' => (string) ($this->cfg['mch_id'] ?? ''),
                    'prepayid'  => $prepayId,
                    'package'   => 'Sign=WXPay',
                    'noncestr'  => $params['nonceStr'],
                    'timestamp' => $params['timeStamp'],
                ]),
            ];
        }
        return $params;
    }

    /** V2 签名：剔除 sign 与空值，key 升序，末尾 &key=API密钥，MD5 大写 */
    private function signV2(array $params): string
    {
        unset($params['sign']);
        ksort($params, SORT_STRING | SORT_FLAG_CASE);
        $pairs = [];
        foreach ($params as $k => $v) {
            if ($v === '' || $v === null || is_array($v)) {
                continue;
            }
            $pairs[] = $k . '=' . $v;
        }
        $key = trim((string) ($this->cfg['api_key'] ?? ''));
        if ($key === '') {
            throw new RuntimeException('微信支付 V2 API 密钥未配置，无法签名');
        }
        return strtoupper(md5(implode('&', $pairs) . '&key=' . $key));
    }

    // ==================== V3 ====================

    private function createV3(array $order, string $scene, array $extra): array
    {
        $path = match ($scene) {
            'native' => '/v3/pay/transactions/native',
            'h5'     => '/v3/pay/transactions/h5',
            'jsapi'  => '/v3/pay/transactions/jsapi',
            'app'    => '/v3/pay/transactions/app',
        };

        $body = [
            'appid'        => (string) ($this->cfg['app_id'] ?? ''),
            'mchid'        => (string) ($this->cfg['mch_id'] ?? ''),
            'description'  => mb_substr((string) $order['subject'], 0, 120),
            'out_trade_no' => (string) $order['order_no'],
            'notify_url'   => $this->siteUrl() . '/callback/pay/wxpayNotify',
            'amount'       => ['total' => (int) round((float) $order['amount'] * 100), 'currency' => 'CNY'],
        ];
        if ($scene === 'h5') {
            $body['scene_info'] = [
                'payer_client_ip' => (string) ($order['ip'] ?: '127.0.0.1'),
                'h5_info'         => ['type' => 'Wap'],
            ];
        }
        if ($scene === 'jsapi') {
            $openid = (string) ($extra['openid'] ?? '');
            if ($openid === '') {
                throw new RuntimeException('微信 JSAPI 支付需要用户 openid');
            }
            $body['payer'] = ['openid' => $openid];
        }

        $resp = $this->postJsonV3($path, $body);
        if (isset($resp['code']) && $resp['code'] !== '' && !isset($resp['prepay_id']) && !isset($resp['code_url']) && !isset($resp['h5_url'])) {
            throw new RuntimeException('微信下单失败：' . ($resp['message'] ?? $resp['code'] ?? '未知'));
        }

        if ($scene === 'native') {
            return ['ok' => true, 'pay_type' => 'qrcode', 'qr_content' => (string) ($resp['code_url'] ?? ''), 'raw' => $resp];
        }
        if ($scene === 'h5') {
            return ['ok' => true, 'pay_type' => 'redirect', 'pay_url' => (string) ($resp['h5_url'] ?? ''), 'raw' => $resp];
        }
        $prepayId = (string) ($resp['prepay_id'] ?? '');
        if ($prepayId === '') {
            throw new RuntimeException('微信未返回 prepay_id');
        }
        return [
            'ok' => true, 'pay_type' => 'jsapi', 'raw' => $resp,
            'jsapi_params' => $this->buildJsapiParamsV3($prepayId, $scene),
        ];
    }

    /** V3 前端调起参数（RSA 二次签名） */
    private function buildJsapiParamsV3(string $prepayId, string $scene): array
    {
        $appId     = (string) ($this->cfg['app_id'] ?? '');
        $timeStamp = (string) time();
        $nonceStr  = bin2hex(random_bytes(16));

        if ($scene === 'app') {
            $pkg = 'Sign=WXPay';
            $signStr = $appId . "\n" . $timeStamp . "\n" . $nonceStr . "\n" . $prepayId . "\n";
            return [
                'appid'     => $appId,
                'partnerid' => (string) ($this->cfg['mch_id'] ?? ''),
                'prepayid'  => $prepayId,
                'package'   => $pkg,
                'noncestr'  => $nonceStr,
                'timestamp' => $timeStamp,
                'sign'      => $this->rsaSignV3($signStr),
            ];
        }

        $pkg = 'prepay_id=' . $prepayId;
        $signStr = $appId . "\n" . $timeStamp . "\n" . $nonceStr . "\n" . $pkg . "\n";
        return [
            'appId'     => $appId,
            'timeStamp' => $timeStamp,
            'nonceStr'  => $nonceStr,
            'package'   => $pkg,
            'signType'  => 'RSA',
            'paySign'   => $this->rsaSignV3($signStr),
        ];
    }

    /** V3 请求签名 Authorization 头 */
    private function authorizationV3(string $method, string $urlPath, string $body): string
    {
        $mchId     = (string) ($this->cfg['mch_id'] ?? '');
        $serialNo  = (string) ($this->cfg['serial_no'] ?? '');
        $timestamp = (string) time();
        $nonce     = bin2hex(random_bytes(16));

        $message = $method . "\n" . $urlPath . "\n" . $timestamp . "\n" . $nonce . "\n" . $body . "\n";
        $signature = $this->rsaSignV3($message);

        return 'WECHATPAY2-SHA256-RSA2048 '
            . 'mchid="' . $mchId . '",'
            . 'nonce_str="' . $nonce . '",'
            . 'timestamp="' . $timestamp . '",'
            . 'serial_no="' . $serialNo . '",'
            . 'signature="' . $signature . '"';
    }

    private function rsaSignV3(string $message): string
    {
        $keyStr = (string) ($this->cfg['private_key'] ?? '');
        if ($keyStr === '') {
            throw new RuntimeException('微信支付未配置商户私钥');
        }
        $key = openssl_pkey_get_private($this->formatKey($keyStr, false));
        if ($key === false) {
            throw new RuntimeException('微信商户私钥格式错误');
        }
        openssl_sign($message, $sig, $key, OPENSSL_ALGO_SHA256);
        return base64_encode($sig);
    }

    private function postJsonV3(string $path, array $body): array
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE);
        try {
            $r = HttpFactory::client()->post(self::HOST_V3 . $path, [
                'timeout' => 20,
                'body'    => $json,
                'headers' => [
                    'Content-Type'  => 'application/json',
                    'Accept'        => 'application/json',
                    'Authorization' => $this->authorizationV3('POST', $path, $json),
                ],
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('微信请求失败：' . $e->getMessage());
        }
        $resp = (string) $r->getBody();
        $decoded = json_decode($resp, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('微信响应非 JSON：' . mb_substr($resp, 0, 200));
        }
        return $decoded;
    }

    // ------------------------------------------------------------------
    // 查单
    // ------------------------------------------------------------------

    /** 主动查单：V3 GET / V2 orderquery */
    public function query(array $order): array
    {
        return $this->isV3() ? $this->queryV3($order) : $this->queryV2($order);
    }

    private function queryV3(array $order): array
    {
        $orderNo = (string) ($order['order_no'] ?? '');
        if ($orderNo === '') {
            return $this->queryFail('缺少订单号');
        }
        $path = '/v3/pay/transactions/out-trade-no/' . rawurlencode($orderNo)
            . '?mchid=' . rawurlencode((string) ($this->cfg['mch_id'] ?? ''));

        try {
            $resp = $this->getJsonV3($path);
        } catch (RuntimeException $e) {
            return $this->queryFail($e->getMessage());
        }

        $state = (string) ($resp['trade_state'] ?? '');
        if ($state === '') {
            if ((string) ($resp['code'] ?? '') === 'ORDER_NOT_EXIST') {
                return [
                    'supported' => true, 'paid' => false, 'status' => 'unpaid',
                    'amount' => 0, 'transaction_id' => '',
                    'msg' => '支付平台未找到该订单', 'raw' => $resp,
                ];
            }
            return $this->queryFail((string) ($resp['message'] ?? $resp['code'] ?? '查单失败'), $resp);
        }

        $paid = $state === 'SUCCESS';
        $status = match ($state) {
            'SUCCESS' => 'paid',
            'REFUND' => 'refunded',
            'NOTPAY', 'USERPAYING' => 'unpaid',
            'CLOSED', 'REVOKED' => 'closed',
            'PAYERROR' => 'failed',
            default => 'unknown',
        };
        $amount = is_array($resp['amount'] ?? null) ? (int) ($resp['amount']['total'] ?? 0) : 0;
        return [
            'supported' => true,
            'paid' => $paid,
            'status' => $status,
            'amount' => (float) ($amount / 100),
            'transaction_id' => (string) ($resp['transaction_id'] ?? ''),
            'msg' => $paid ? '支付平台已支付' : '支付平台状态：' . $state,
            'raw' => $resp,
        ];
    }

    private function queryV2(array $order): array
    {
        $orderNo = (string) ($order['order_no'] ?? '');
        if ($orderNo === '') {
            return $this->queryFail('缺少订单号');
        }
        $params = [
            'appid' => (string) ($this->cfg['app_id'] ?? ''),
            'mch_id' => (string) ($this->cfg['mch_id'] ?? ''),
            'out_trade_no' => $orderNo,
            'nonce_str' => bin2hex(random_bytes(16)),
        ];
        $params['sign'] = $this->signV2($params);

        try {
            $resp = $this->postXml(self::HOST_V2 . '/pay/orderquery', $this->toXml($params));
        } catch (RuntimeException $e) {
            return $this->queryFail($e->getMessage());
        }
        if ((string) ($resp['return_code'] ?? '') !== 'SUCCESS') {
            return $this->queryFail((string) ($resp['return_msg'] ?? '微信查单失败'), $resp);
        }
        if ((string) ($resp['result_code'] ?? '') !== 'SUCCESS') {
            if ((string) ($resp['err_code'] ?? '') === 'ORDERNOTEXIST') {
                return [
                    'supported' => true, 'paid' => false, 'status' => 'unpaid',
                    'amount' => 0, 'transaction_id' => '',
                    'msg' => '支付平台未找到该订单', 'raw' => $resp,
                ];
            }
            return $this->queryFail((string) ($resp['err_code_des'] ?? $resp['err_code'] ?? '查单失败'), $resp);
        }

        $state = (string) ($resp['trade_state'] ?? '');
        $paid = $state === 'SUCCESS';
        $status = match ($state) {
            'SUCCESS' => 'paid',
            'REFUND' => 'refunded',
            'NOTPAY', 'USERPAYING' => 'unpaid',
            'CLOSED', 'REVOKED' => 'closed',
            'PAYERROR' => 'failed',
            default => 'unknown',
        };
        return [
            'supported' => true,
            'paid' => $paid,
            'status' => $status,
            'amount' => (float) (((int) ($resp['total_fee'] ?? 0)) / 100),
            'transaction_id' => (string) ($resp['transaction_id'] ?? ''),
            'msg' => $paid ? '支付平台已支付' : '支付平台状态：' . ($state ?: '未知'),
            'raw' => $resp,
        ];
    }

    private function queryFail(string $msg, array $raw = []): array
    {
        return [
            'supported' => true,
            'paid' => false,
            'status' => 'unknown',
            'amount' => 0,
            'transaction_id' => '',
            'msg' => $msg,
            'raw' => $raw,
        ];
    }

    private function getJsonV3(string $path): array
    {
        try {
            $r = HttpFactory::client()->get(self::HOST_V3 . $path, [
                'timeout' => 20,
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => $this->authorizationV3('GET', $path, ''),
                ],
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('微信请求失败：' . $e->getMessage());
        }
        $raw = (string) $r->getBody();
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('微信响应非 JSON：' . mb_substr($raw, 0, 200));
        }
        return $decoded;
    }

    // ------------------------------------------------------------------
    // 退款
    // ------------------------------------------------------------------

    /**
     * 申请退款
     *   V3：POST /v3/refund/domestic/refunds（JSON，需私钥签名）
     *   V2：POST /secapi/pay/refund（需双向证书，未配置证书时返回明确提示）
     */
    public function refund(array $refund): array
    {
        return $this->isV3() ? $this->refundV3($refund) : $this->refundV2($refund);
    }

    private function refundV3(array $refund): array
    {
        $path = '/v3/refund/domestic/refunds';
        $totalFen = (int) round((float) ($refund['total'] ?? $refund['amount']) * 100);
        $refundFen = (int) round((float) $refund['amount'] * 100);

        $body = [
            'out_trade_no' => (string) $refund['order_no'],
            'out_refund_no' => (string) ($refund['refund_no'] ?? ('R' . time())),
            'amount'       => ['refund' => $refundFen, 'total' => $totalFen, 'currency' => 'CNY'],
        ];
        if (!empty($refund['reason'])) {
            $body['reason'] = mb_substr((string) $refund['reason'], 0, 80);
        }

        try {
            $resp = $this->postJsonV3($path, $body);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
        if (isset($resp['code']) && !isset($resp['refund_id'])) {
            return ['ok' => false, 'msg' => (string) ($resp['message'] ?? $resp['code'] ?? '退款失败'), 'raw' => $resp];
        }
        $status = (string) ($resp['status'] ?? '');
        return [
            // SUCCESS=退款成功 PROCESSING=处理中 CLOSED=已关闭 ABNORMAL=异常
            // PROCESSING 不能视为退款成功，否则本地已退款但资金可能退回失败
            'ok'        => $status === 'SUCCESS',
            'refund_id' => (string) ($resp['refund_id'] ?? ''),
            'status'    => $status === 'SUCCESS' ? 'refunded' : ($status === 'PROCESSING' ? 'processing' : 'failed'),
            'msg'       => $status === 'SUCCESS' ? '退款成功' : ($status === 'PROCESSING' ? '退款处理中，请稍后查询退款结果' : '退款异常：' . $status),
            'raw'       => $resp,
        ];
    }

    /** V2 退款需要双向证书（apiclient_cert.pem），未配置时明确报错 */
    private function refundV2(array $refund): array
    {
        $certPath = (string) ($this->cfg['cert_path'] ?? '');
        $keyPath  = (string) ($this->cfg['key_path'] ?? '');
        if ($certPath === '' || $keyPath === '' || !is_file($certPath) || !is_file($keyPath)) {
            return ['ok' => false, 'msg' => '微信 V2 退款需要配置 apiclient_cert.pem / apiclient_key.pem 证书'];
        }

        $params = [
            'appid'         => (string) ($this->cfg['app_id'] ?? ''),
            'mch_id'        => (string) ($this->cfg['mch_id'] ?? ''),
            'nonce_str'     => bin2hex(random_bytes(16)),
            'out_trade_no'  => (string) $refund['order_no'],
            'out_refund_no' => (string) ($refund['refund_no'] ?? ('R' . time())),
            'total_fee'     => (int) round((float) ($refund['total'] ?? $refund['amount']) * 100),
            'refund_fee'    => (int) round((float) $refund['amount'] * 100),
        ];
        if (!empty($refund['reason'])) {
            $params['refund_desc'] = mb_substr((string) $refund['reason'], 0, 80);
        }
        $params['sign'] = $this->signV2($params);

        /**
         * 双向证书：Guzzle 用 cert + ssl_key 两个选项传客户端证书。
         *
         * 注意：证书必须是 PEM 格式，且 cert 里要包含完整证书链；
         * 微信商户平台下载的 apiclient_cert.pem + apiclient_key.pem 直接可用。
         */
        try {
            $r = HttpFactory::client()->post(self::HOST_V2 . '/secapi/pay/refund', [
                'timeout' => 25,
                'body'    => $this->toXml($params),
                'headers' => ['Content-Type' => 'text/xml; charset=utf-8'],
                'cert'    => $certPath,
                'ssl_key' => $keyPath,
            ]);
        } catch (GuzzleException $e) {
            return ['ok' => false, 'msg' => '退款请求失败：' . $e->getMessage()];
        }
        $body = (string) $r->getBody();

        $resp = $this->fromXml($body);
        if (($resp['return_code'] ?? '') !== 'SUCCESS' || ($resp['result_code'] ?? '') !== 'SUCCESS') {
            return ['ok' => false, 'msg' => (string) ($resp['err_code_des'] ?? $resp['return_msg'] ?? '退款失败'), 'raw' => $resp];
        }
        return [
            'ok'        => true,
            'refund_id' => (string) ($resp['refund_id'] ?? ''),
            'status'    => 'refunded',
            'msg'       => '退款成功',
            'raw'       => $resp,
        ];
    }

    // ------------------------------------------------------------------
    // 回调
    // ------------------------------------------------------------------

    public function notify(array $params): array
    {
        // 回调版本必须与当前配置一致，禁止 V3 配置接受 V2 XML（否则空 api_key 可伪造）
        if ($this->isV3()) {
            if (!isset($params['resource'])) {
                return [
                    'ok' => false, 'order_no' => '', 'amount' => 0, 'transaction_id' => '', 'raw' => $params,
                    'reply' => '{"code":"FAIL","message":"回调版本不匹配"}',
                ];
            }
            return $this->notifyV3($params);
        }
        if (isset($params['resource'])) {
            return [
                'ok' => false, 'order_no' => '', 'amount' => 0, 'transaction_id' => '', 'raw' => $params,
                'reply' => '<xml><return_code><![CDATA[FAIL]]></return_code><return_msg><![CDATA[回调版本不匹配]]></return_msg></xml>',
            ];
        }
        return $this->notifyV2($params);
    }

    private function notifyV2(array $params): array
    {
        $fail = [
            'ok' => false, 'order_no' => '', 'amount' => 0, 'transaction_id' => '', 'raw' => $params,
            'reply' => '<xml><return_code><![CDATA[FAIL]]></return_code><return_msg><![CDATA[签名失败]]></return_msg></xml>',
        ];
        $sign = (string) ($params['sign'] ?? '');
        if ($sign === '' || !hash_equals($this->signV2($params), $sign)) {
            return $fail;
        }
        if (($params['return_code'] ?? '') !== 'SUCCESS' || ($params['result_code'] ?? '') !== 'SUCCESS') {
            return $fail;
        }
        // 防跨商户伪造：appid / mch_id / 交易号必须匹配
        if ((string) ($params['appid'] ?? '') !== (string) ($this->cfg['app_id'] ?? '')
            || (string) ($params['mch_id'] ?? '') !== (string) ($this->cfg['mch_id'] ?? '')
            || trim((string) ($params['transaction_id'] ?? '')) === '') {
            return $fail;
        }
        return [
            'ok'             => true,
            'order_no'       => (string) ($params['out_trade_no'] ?? ''),
            'amount'         => ((int) ($params['total_fee'] ?? 0)) / 100,
            'transaction_id' => (string) ($params['transaction_id'] ?? ''),
            'raw'            => $params,
            'reply'          => '<xml><return_code><![CDATA[SUCCESS]]></return_code><return_msg><![CDATA[OK]]></return_msg></xml>',
        ];
    }

    /**
     * V3 回调：验签用平台证书/公钥，resource 用 APIv3 密钥 AES-256-GCM 解密
     * 注意：验签所需的 Wechatpay-Signature 等 Header 由控制器合并进 $params（键名 wx_header_*）
     */
    private function notifyV3(array $params): array
    {
        $fail = [
            'ok' => false, 'order_no' => '', 'amount' => 0, 'transaction_id' => '', 'raw' => $params,
            'reply' => '{"code":"FAIL","message":"验签失败"}',
        ];
        $ok = '{"code":"SUCCESS","message":"成功"}';
        if ((string) ($params['event_type'] ?? '') !== 'TRANSACTION.SUCCESS') {
            return $fail;
        }

        // 验签：平台公钥（微信支付公钥模式）
        $platformPub = (string) ($this->cfg['platform_public_key'] ?? '');
        if ($platformPub === '') {
            // 未配置平台公钥时不能只靠 APIv3 密钥解密，否则无法证明回调来源
            return $fail;
        }
        $sig    = (string) ($params['_header_signature'] ?? '');
        $ts     = (string) ($params['_header_timestamp'] ?? '');
        $nonce  = (string) ($params['_header_nonce'] ?? '');
        $body   = (string) ($params['_raw_body'] ?? '');
        if ($sig === '' || $ts === '') {
            return $fail;
        }
        // 回调时间戳新鲜度校验，避免旧报文被无限重放
        if (!ctype_digit($ts) || abs(time() - (int) $ts) > 300) {
            return $fail;
        }
        $message = $ts . "\n" . $nonce . "\n" . $body . "\n";
        $key = openssl_pkey_get_public($this->formatKey($platformPub, true));
        if ($key === false || openssl_verify($message, base64_decode($sig), $key, OPENSSL_ALGO_SHA256) !== 1) {
            return $fail;
        }

        // 解密 resource
        $resource = (array) ($params['resource'] ?? []);
        $plain = $this->decryptResource($resource);
        if ($plain === null) {
            return $fail;
        }
        // 商户号/AppID 必须与当前配置一致，防止用其他商户的回调重放
        $mchId = trim((string) ($this->cfg['mch_id'] ?? ''));
        if ($mchId !== '' && (string) ($plain['mchid'] ?? '') !== $mchId) {
            return $fail;
        }
        $appId = trim((string) ($this->cfg['app_id'] ?? ''));
        if ($appId !== '' && (string) ($plain['appid'] ?? '') !== $appId) {
            return $fail;
        }
        if ((string) ($plain['trade_state'] ?? '') !== 'SUCCESS') {
            return $fail;
        }
        if ((string) ($plain['amount']['currency'] ?? 'CNY') !== 'CNY') {
            return $fail;
        }

        return [
            'ok'             => true,
            'order_no'       => (string) ($plain['out_trade_no'] ?? ''),
            'amount'         => ((int) ($plain['amount']['total'] ?? 0)) / 100,
            'transaction_id' => (string) ($plain['transaction_id'] ?? ''),
            'raw'            => $plain,
            'reply'          => $ok,
        ];
    }

    /** AES-256-GCM 解密 resource */
    private function decryptResource(array $resource): ?array
    {
        $key       = (string) ($this->cfg['api_v3_key'] ?? '');
        $cipher    = (string) ($resource['ciphertext'] ?? '');
        $nonce     = (string) ($resource['nonce'] ?? '');
        $ad        = (string) ($resource['associated_data'] ?? '');
        if ($key === '' || $cipher === '' || $nonce === '') {
            return null;
        }
        $plain = openssl_decrypt(
            base64_decode($cipher),
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            '', // tag 由 openssl 从密文尾部取（PHP 需显式传 tag 时用下面方式）
            $ad
        );
        // PHP 的 aes-256-gcm 需要 tag；上面写法在部分版本不生效，改用 openssl_decrypt 的 tag 参数形式
        if ($plain === false) {
            $raw = base64_decode($cipher);
            $tag = substr($raw, -16);
            $data = substr($raw, 0, -16);
            $plain = openssl_decrypt($data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $ad);
        }
        if (!is_string($plain) || $plain === '') {
            return null;
        }
        $decoded = json_decode($plain, true);
        return is_array($decoded) ? $decoded : null;
    }

    // ------------------------------------------------------------------
    // 工具
    // ------------------------------------------------------------------

    private function toXml(array $params): string
    {
        $xml = '<xml>';
        foreach ($params as $k => $v) {
            $xml .= "<{$k}><![CDATA[{$v}]]></{$k}>";
        }
        return $xml . '</xml>';
    }

    private function postXml(string $url, string $xml): array
    {
        try {
            $r = HttpFactory::client()->post($url, [
                'timeout' => 20,
                'body'    => $xml,
                'headers' => ['Content-Type' => 'text/xml; charset=utf-8'],
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('微信请求失败：' . $e->getMessage());
        }
        return $this->fromXml((string) $r->getBody());
    }

    /** XML → 数组（禁用外部实体，防 XXE） */
    public static function fromXml(string $xml): array
    {
        if (trim($xml) === '') {
            return [];
        }
        $prev = libxml_use_internal_errors(true);
        $obj  = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if ($obj === false) {
            return [];
        }
        $out = [];
        foreach ((array) $obj as $k => $v) {
            $out[$k] = is_scalar($v) ? (string) $v : $v;
        }
        return $out;
    }

    private function formatKey(string $key, bool $pub): string
    {
        if (str_contains($key, '-----BEGIN')) {
            return $key;
        }
        $body = chunk_split(preg_replace('/\s+/', '', $key), 64, "\n");
        return $pub
            ? "-----BEGIN PUBLIC KEY-----\n{$body}-----END PUBLIC KEY-----\n"
            : "-----BEGIN RSA PRIVATE KEY-----\n{$body}-----END RSA PRIVATE KEY-----\n";
    }
}
