<?php
declare(strict_types=1);

namespace app\service\pay;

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

    public static function scenes(): array
    {
        return ['native', 'h5', 'jsapi', 'app'];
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
        return strtoupper(md5(implode('&', $pairs) . '&key=' . (string) ($this->cfg['api_key'] ?? '')));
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
        $ch = curl_init(self::HOST_V3 . $path);
        if ($ch === false) {
            throw new RuntimeException('curl init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: ' . $this->authorizationV3('POST', $path, $json),
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 6,
        ]);
        $caInfo = (string) \think\facade\Env::get('http.cainfo', '');
        if ($caInfo !== '' && is_file($caInfo)) {
            curl_setopt($ch, CURLOPT_CAINFO, $caInfo);
        }
        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('微信请求失败：' . $err);
        }
        curl_close($ch);
        $decoded = json_decode((string) $resp, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('微信响应非 JSON：' . mb_substr((string) $resp, 0, 200));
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
            'ok'        => in_array($status, ['SUCCESS', 'PROCESSING'], true),
            'refund_id' => (string) ($resp['refund_id'] ?? ''),
            'status'    => $status === 'SUCCESS' ? 'refunded' : 'processing',
            'msg'       => $status === 'SUCCESS' ? '退款成功' : ($status === 'PROCESSING' ? '退款处理中' : '退款异常：' . $status),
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

        $ch = curl_init(self::HOST_V2 . '/secapi/pay/refund');
        if ($ch === false) {
            return ['ok' => false, 'msg' => 'curl init failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $this->toXml($params),
            CURLOPT_HTTPHEADER     => ['Content-Type: text/xml; charset=utf-8'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSLCERT        => $certPath,
            CURLOPT_SSLKEY         => $keyPath,
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            curl_close($ch);
            return ['ok' => false, 'msg' => '退款请求失败：' . $err];
        }
        curl_close($ch);

        $resp = $this->fromXml((string) $body);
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
        // V3 回调是 JSON（controller 已解析），V2 是 XML
        if (isset($params['resource'])) {
            return $this->notifyV3($params);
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

        // 验签：平台公钥（微信支付公钥模式）
        $platformPub = (string) ($this->cfg['platform_public_key'] ?? '');
        if ($platformPub !== '') {
            $sig    = (string) ($params['_header_signature'] ?? '');
            $ts     = (string) ($params['_header_timestamp'] ?? '');
            $nonce  = (string) ($params['_header_nonce'] ?? '');
            $body   = (string) ($params['_raw_body'] ?? '');
            if ($sig === '' || $ts === '') {
                return $fail;
            }
            $message = $ts . "\n" . $nonce . "\n" . $body . "\n";
            $key = openssl_pkey_get_public($this->formatKey($platformPub, true));
            if ($key === false || openssl_verify($message, base64_decode($sig), $key, OPENSSL_ALGO_SHA256) !== 1) {
                return $fail;
            }
        }

        // 解密 resource
        $resource = (array) ($params['resource'] ?? []);
        $plain = $this->decryptResource($resource);
        if ($plain === null) {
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
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('curl init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $xml,
            CURLOPT_HTTPHEADER     => ['Content-Type: text/xml; charset=utf-8'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 6,
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('微信请求失败：' . $err);
        }
        curl_close($ch);
        return $this->fromXml((string) $body);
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
