<?php
declare(strict_types=1);

namespace app\service\pay;

use app\service\http\HttpFactory;
use GuzzleHttp\Exception\GuzzleException;

use RuntimeException;

/**
 * 彩虹易支付（v8jisu 版）—— 支持 V1(MD5) 与 V2(RSA)
 *
 * == V1（旧版，MD5） ==
 *   页面跳转：GET/POST {gateway}submit.php
 *   API 下单：POST {gateway}mapi.php
 *   签名：md5(按 key ASCII 升序的 `k=v&...` + 商户密钥)，sign_type=MD5
 *   回调：GET，sign 校验后返回字符串 success
 *
 * == V2（新版，RSA） == 文档 https://pay.v8jisu.cn/doc/
 *   页面跳转支付：POST {base}/api/pay/submit
 *   统一下单：POST {base}/api/pay/create  → 返回 pay_type(jump/qrcode/html/jsapi/app) + pay_info
 *   签名：SHA256WithRSA（商户私钥），待签串 = 非空参数(剔除 sign/sign_type) 按 ASCII 升序拼 `k=v&...`
 *   验签：平台公钥 + SHA256WithRSA
 *   必填：pid / type / out_trade_no / notify_url / name / money / timestamp / sign / sign_type=RSA
 *   回调：/api/pay/notify 同参数，trade_status=TRADE_SUCCESS，返回字符串 success
 */
class EpayClient implements PayInterface
{
    public function __construct(private readonly array $cfg)
    {
    }

    public static function scenes(): array
    {
        return ['jump', 'qrcode', 'jsapi', 'submit'];
    }

    private function isV2(): bool
    {
        return (string) ($this->cfg['version'] ?? 'v2') === 'v2';
    }

    /** 提交端基础地址（V2 用 api_base，V1 用 gateway） */
    private function base(): string
    {
        $v = $this->isV2()
            ? (string) ($this->cfg['api_base'] ?? 'https://pay.v8jisu.cn')
            : (string) ($this->cfg['gateway'] ?? '');
        if (trim($v) === '') {
            throw new RuntimeException('易支付未配置接口地址');
        }
        return rtrim($v, '/');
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
        return $this->isV2()
            ? $this->createV2($order, $scene, $extra)
            : $this->createV1($order, $scene, $extra);
    }

    /** V2：统一走 /api/pay/create，method 决定返回形态 */
    /**
     * V2 统一下单
     *
     * 固定用 method=web 让上游**按设备自动适配**，返回 pay_type：
     *   jump    → 跳转收银台
     *   qrcode  → 二维码
     *   jsapi   → 微信内 JSAPI
     *   html    → HTML 代码
     * 因此后台不需要配置任何「支付能力」。
     */
    private function createV2(array $order, string $scene, array $extra): array
    {
        $params = $this->buildParams($order, $extra, true);
        $params['method'] = 'web';
        // type 决定走支付宝还是微信（由调用方按支付方式注入）
        $params['type'] = (string) ($this->cfg['type'] ?? 'alipay');
        // device：pc / mobile / wechat，帮助上游选择最合适的产品
        if (isset($extra['device'])) {
            $params['device'] = (string) $extra['device'];
        }
        // 微信内 JSAPI 需要 openid（上游若返回 jsapi 会用到）
        if (!empty($extra['openid'])) {
            $params['sub_openid'] = (string) $extra['openid'];
        }
        if (!empty($this->cfg['sub_appid'])) {
            $params['sub_appid'] = (string) $this->cfg['sub_appid'];
        }

        $resp = $this->postJson($this->base() . '/api/pay/create', $params);
        if (!$this->verifyResponse($resp)) {
            throw new RuntimeException('易支付返回验签失败');
        }
        if ((int) ($resp['code'] ?? -1) !== 0) {
            throw new RuntimeException('易支付下单失败：' . ($resp['msg'] ?? '未知错误'));
        }

        $payType = (string) ($resp['pay_type'] ?? 'jump');
        $payInfo = (string) ($resp['pay_info'] ?? '');
        $tradeNo = (string) ($resp['trade_no'] ?? '');

        return match ($payType) {
            'qrcode' => [
                'ok' => true, 'pay_type' => 'qrcode', 'qr_content' => $payInfo,
                'transaction_id' => $tradeNo, 'raw' => $resp,
            ],
            'jsapi' => [
                'ok' => true, 'pay_type' => 'jsapi',
                'jsapi_params' => json_decode($payInfo, true) ?: [],
                'transaction_id' => $tradeNo, 'raw' => $resp,
            ],
            'app', 'wxapp', 'wxplugin' => [
                'ok' => true, 'pay_type' => 'app',
                'app_params' => json_decode($payInfo, true) ?: ['raw' => $payInfo],
                'transaction_id' => $tradeNo, 'raw' => $resp,
            ],
            'html' => [
                'ok' => true, 'pay_type' => 'html', 'pay_url' => '', 'html' => $payInfo,
                'transaction_id' => $tradeNo, 'raw' => $resp,
            ],
            default => [
                'ok' => true, 'pay_type' => 'redirect', 'pay_url' => $payInfo,
                'transaction_id' => $tradeNo, 'raw' => $resp,
            ],
        };
    }

    /** V1：submit.php 跳转（拼签名后给前端 302） */
    private function createV1(array $order, string $scene, array $extra): array
    {
        $params = $this->buildParams($order, $extra, false);
        $params['sign'] = $this->signMd5($params);
        $params['sign_type'] = 'MD5';
        $url = $this->base() . '/submit.php?' . http_build_query($params);
        return ['ok' => true, 'pay_type' => 'redirect', 'pay_url' => $url, 'raw' => $params];
    }

    /** 组装公共参数 */
    private function buildParams(array $order, array $extra, bool $v2): array
    {
        $params = [
            'pid'          => (string) ($this->cfg['pid'] ?? ''),
            'out_trade_no' => (string) $order['order_no'],
            'notify_url'   => $this->siteUrl() . '/callback/pay/epayNotify',
            'return_url'   => $this->siteUrl() . '/site/result/' . $order['order_no'],
            'name'         => mb_substr((string) $order['subject'], 0, 120),
            'money'        => number_format((float) $order['amount'], 2, '.', ''),
        ];
        if (isset($order['ip']) && $order['ip'] !== '') {
            $params['clientip'] = (string) $order['ip'];
        }
        if (!empty($extra['param'])) {
            $params['param'] = (string) $extra['param'];
        }
        if ($v2) {
            $params['timestamp'] = (string) time();
        }
        return $params;
    }


    // ------------------------------------------------------------------
    // 查单
    // ------------------------------------------------------------------

    /**
     * 易支付没有统一查单接口（不同上游实现不一致），不猜测调用路径。
     * 后台按钮会明确提示到支付平台后台核对。
     */
    public function query(array $order): array
    {
        return [
            'supported' => false,
            'paid' => false,
            'status' => 'unknown',
            'amount' => 0,
            'transaction_id' => '',
            'msg' => '易支付暂不支持后台自动查单，请到支付平台后台核对',
            'raw' => [],
        ];
    }

    // ------------------------------------------------------------------
    // 退款
    // ------------------------------------------------------------------

    /**
     * 申请退款
     *   V2：POST {api_base}/api/pay/refund
     *   V1：POST {gateway}api.php?act=refund
     *
     * @return array{ok:bool, refund_id?:string, status?:string, msg?:string, raw?:array}
     */
    public function refund(array $refund): array
    {
        return $this->isV2() ? $this->refundV2($refund) : $this->refundV1($refund);
    }

    private function refundV2(array $refund): array
    {
        $params = [
            'pid'          => (string) ($this->cfg['pid'] ?? ''),
            'out_trade_no' => (string) $refund['order_no'],
            'money'        => number_format((float) $refund['amount'], 2, '.', ''),
            'timestamp'    => (string) time(),
        ];
        if (!empty($refund['transaction_id'])) {
            $params['trade_no'] = (string) $refund['transaction_id'];
        }
        if (!empty($refund['reason'])) {
            $params['reason'] = (string) $refund['reason'];
        }

        try {
            $resp = $this->postJson($this->base() . '/api/pay/refund', $params);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
        if (!$this->verifyResponse($resp)) {
            return ['ok' => false, 'msg' => '退款返回验签失败', 'raw' => $resp];
        }
        if ((int) ($resp['code'] ?? -1) !== 0) {
            return ['ok' => false, 'msg' => (string) ($resp['msg'] ?? '退款失败'), 'raw' => $resp];
        }
        return [
            'ok'        => true,
            'refund_id' => (string) ($resp['refund_no'] ?? $resp['trade_no'] ?? ''),
            'status'    => 'refunded',
            'msg'       => '退款成功',
            'raw'       => $resp,
        ];
    }

    private function refundV1(array $refund): array
    {
        $params = [
            'pid'          => (string) ($this->cfg['pid'] ?? ''),
            'key'          => (string) ($this->cfg['key'] ?? ''),
            'out_trade_no' => (string) $refund['order_no'],
            'money'        => number_format((float) $refund['amount'], 2, '.', ''),
        ];
        $url = $this->base() . '/api.php?act=refund&' . http_build_query($params);
        try {
            $r = HttpFactory::client()->get($url, ['timeout' => 20]);
        } catch (GuzzleException $e) {
            return ['ok' => false, 'msg' => '退款请求失败：' . $e->getMessage()];
        }
        $body = (string) $r->getBody();
        $resp = json_decode($body, true);
        if (!is_array($resp)) {
            return ['ok' => false, 'msg' => '退款响应非 JSON：' . mb_substr($body, 0, 120)];
        }
        if ((int) ($resp['code'] ?? -1) !== 1) {
            return ['ok' => false, 'msg' => (string) ($resp['msg'] ?? '退款失败'), 'raw' => $resp];
        }
        return ['ok' => true, 'refund_id' => '', 'status' => 'refunded', 'msg' => '退款成功', 'raw' => $resp];
    }

    // ------------------------------------------------------------------
    // 回调
    // ------------------------------------------------------------------

    public function notify(array $params): array
    {
        $fail = ['ok' => false, 'order_no' => '', 'amount' => 0, 'transaction_id' => '', 'raw' => $params, 'reply' => 'fail'];

        $sign = (string) ($params['sign'] ?? '');
        if ($sign === '') {
            return $fail;
        }
        $signType = strtoupper((string) ($params['sign_type'] ?? ($this->isV2() ? 'RSA' : 'MD5')));

        // 配置不完整时 fail-closed：不能因为没填密钥就跳过校验
        $cfgPid = trim((string) ($this->cfg['pid'] ?? ''));
        if ($cfgPid === '') {
            return $fail;
        }
        if ($signType === 'RSA' && trim((string) ($this->cfg['platform_public_key'] ?? '')) === '') {
            return $fail;
        }
        if ($signType !== 'RSA' && trim((string) ($this->cfg['key'] ?? '')) === '') {
            return $fail;
        }

        $verified = $signType === 'RSA'
            ? $this->verifyRsa($params, $sign)
            : hash_equals($this->signMd5($params), $sign);
        if (!$verified) {
            return $fail;
        }
        if ((string) ($params['trade_status'] ?? '') !== 'TRADE_SUCCESS') {
            return $fail;
        }
        // 商户号必须匹配（且不能为空）
        $pid = (string) ($params['pid'] ?? '');
        if ($pid !== $cfgPid) {
            return $fail;
        }

        // type 决定这笔实际是支付宝还是微信
        $type = strtolower((string) ($params['type'] ?? ''));
        $payMethod = str_contains($type, 'wx') ? 'wxpay' : 'alipay';

        return [
            'ok'             => true,
            'order_no'       => (string) ($params['out_trade_no'] ?? ''),
            'amount'         => (float) ($params['money'] ?? 0),
            // 平台订单号（易支付内部）
            'transaction_id' => (string) ($params['trade_no'] ?? ''),
            'pay_method'     => $payMethod,
            'raw'            => $params,
            'reply'          => 'success',
        ];
    }

    // ------------------------------------------------------------------
    // 签名
    // ------------------------------------------------------------------

    /** V1 MD5：剔除 sign/sign_type 与空值，ASCII 升序拼 k=v&... 末尾接密钥 */
    private function signMd5(array $params): string
    {
        unset($params['sign'], $params['sign_type']);
        // V1 同样要求按 key ASCII 升序
        ksort($params, SORT_STRING | SORT_FLAG_CASE);
        $pairs = [];
        foreach ($params as $k => $v) {
            if ($v === '' || $v === null || is_array($v)) {
                continue;
            }
            $pairs[] = $k . '=' . $v;
        }
        return md5(implode('&', $pairs) . (string) ($this->cfg['key'] ?? ''));
    }

    /** V2 待签名字符串（剔除 sign/sign_type 与空值，ASCII 升序） */
    private function signString(array $params): string
    {
        unset($params['sign'], $params['sign_type']);
        ksort($params, SORT_STRING | SORT_FLAG_CASE);
        $pairs = [];
        foreach ($params as $k => $v) {
            if ($v === '' || $v === null || is_array($v)) {
                continue;
            }
            $pairs[] = $k . '=' . $v;
        }
        return implode('&', $pairs);
    }

    /** V2 请求签名：商户私钥 SHA256WithRSA */
    private function signRsa(string $data): string
    {
        $keyStr = (string) ($this->cfg['private_key'] ?? '');
        if ($keyStr === '') {
            throw new RuntimeException('易支付 V2 未配置商户私钥');
        }
        $key = openssl_pkey_get_private($this->formatKey($keyStr, false));
        if ($key === false) {
            throw new RuntimeException('商户私钥格式错误');
        }
        openssl_sign($data, $sig, $key, OPENSSL_ALGO_SHA256);
        return base64_encode($sig);
    }

    /** V2 响应/回调验签：平台公钥 */
    private function verifyRsa(array $params, string $sign): bool
    {
        $keyStr = (string) ($this->cfg['platform_public_key'] ?? '');
        if ($keyStr === '') {
            return false;
        }
        $key = openssl_pkey_get_public($this->formatKey($keyStr, true));
        if ($key === false) {
            return false;
        }
        return openssl_verify($this->signString($params), base64_decode($sign), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /** 响应验签；配置了平台公钥后必须带签名 */
    private function verifyResponse(array $resp): bool
    {
        $sign = (string) ($resp['sign'] ?? '');
        if ($sign === '') {
            return trim((string) ($this->cfg['platform_public_key'] ?? '')) === '';
        }
        return $this->verifyRsa($resp, $sign);
    }

    /** 补全 PEM 头尾（后台通常只贴 Base64 主体） */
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

    // ------------------------------------------------------------------
    // 请求
    // ------------------------------------------------------------------

    /** V2 用 JSON 提交 */
    private function postJson(string $url, array $params): array
    {
        $params['sign'] = $this->signRsa($this->signString($params));
        $params['sign_type'] = 'RSA';

        try {
            $r = HttpFactory::client()->post($url, [
                'timeout' => 20,
                'json'    => $params,
                'headers' => ['Accept' => 'application/json'],
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('易支付请求失败：' . $e->getMessage());
        }
        $body = (string) $r->getBody();

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('易支付响应非 JSON：' . mb_substr($body, 0, 200));
        }
        return $decoded;
    }
}
