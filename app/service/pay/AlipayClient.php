<?php
declare(strict_types=1);

namespace app\service\pay;

use app\service\http\HttpFactory;
use GuzzleHttp\Exception\GuzzleException;

use RuntimeException;

/**
 * 支付宝开放平台（RSA2 / SHA256withRSA）
 *
 * 支持能力（后台可勾选）：
 *   wap    手机网站支付  alipay.trade.wap.pay       product_code=QUICK_WAP_WAY         → 跳转收银台
 *   page   电脑网站支付  alipay.trade.page.pay      product_code=FAST_INSTANT_TRADE_PAY → 跳转收银台
 *   native 当面付（扫码）alipay.trade.precreate     product_code=FACE_TO_FACE_PAYMENT   → 返回 qr_code
 *   jsapi  当面付（条码）alipay.trade.pay           product_code=FACE_TO_FACE_PAYMENT   → 需买家付款码
 *   app    APP 支付      alipay.trade.app.pay       product_code=QUICK_MSECURITY_PAY    → 返回 orderStr 给 SDK
 *
 * 签名：待签串 = 非空参数(剔除 sign) 按 key ASCII 升序拼 `k=v&...`，值不做 URL 编码；SHA256withRSA 后 base64
 * 回调：POST form，需剔除 sign/sign_type 后验签；trade_status ∈ {TRADE_SUCCESS, TRADE_FINISHED}
 * 应答：字符串 success
 */
class AlipayClient implements PayInterface
{
    private const GATEWAY = 'https://openapi.alipay.com/gateway.do';

    public function __construct(private readonly array $cfg)
    {
    }

    /**
     * 本客户端支持的场景
     *
     * 不含 app：系统只有浏览器端，没有原生 App。
     * 也不含 jsapi（当面付·条码）：那是线下收银场景，需要扫码枪扫用户付款码。
     * 实现层保留这两个分支以兼容历史数据，只是不再允许勾选。
     */
    public static function scenes(): array
    {
        return ['wap', 'page', 'native'];
    }

    private function gateway(): string
    {
        $g = (string) ($this->cfg['gateway'] ?? '');
        return $g !== '' ? $g : self::GATEWAY;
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
        $scene = $scene === '' ? 'wap' : $scene;
        $cfg = PayCapabilities::PROVIDER_SCENES['alipay'][$scene] ?? null;
        if ($cfg === null) {
            throw new RuntimeException('支付宝不支持的支付场景：' . $scene);
        }

        $biz = [
            'out_trade_no' => (string) $order['order_no'],
            'total_amount' => number_format((float) $order['amount'], 2, '.', ''),
            'subject'      => mb_substr((string) $order['subject'], 0, 120),
            'product_code' => $cfg['product'],
        ];

        switch ($scene) {
            case 'wap':
                $biz['quit_url'] = $this->siteUrl() . '/site/pay/' . $order['order_no'];
                $biz['timeout_express'] = '30m';
                break;
            case 'page':
                $biz['timeout_express'] = '30m';
                break;
            case 'native':
                // precreate 不接受 product_code
                unset($biz['product_code']);
                $biz['timeout_express'] = '30m';
                break;
            case 'jsapi':
                $authCode = (string) ($extra['auth_code'] ?? '');
                if ($authCode === '') {
                    throw new RuntimeException('当面付（条码）需要买家付款码');
                }
                $biz['scene'] = 'bar_code';
                $biz['auth_code'] = $authCode;
                break;
            case 'app':
                break;
        }

        $common = $this->commonParams($cfg['api']);
        $common['biz_content'] = json_encode($biz, JSON_UNESCAPED_UNICODE);
        if (in_array($scene, ['wap', 'page'], true)) {
            $common['return_url'] = $this->siteUrl() . '/site/result/' . $order['order_no'];
        }
        $common['sign'] = $this->sign($this->signString($common));

        // 当面付：走 JSON 接口
        if ($scene === 'native' || $scene === 'jsapi') {
            $resp = $this->postForm($common);
            $key  = str_replace('.', '_', $cfg['api']) . '_response';
            $node = $resp[$key] ?? [];
            if ((string) ($node['code'] ?? '') !== '10000') {
                $msg = (string) ($node['sub_msg'] ?? $node['msg'] ?? '未知错误');
                throw new RuntimeException('支付宝下单失败：' . $msg);
            }
            if ($scene === 'native') {
                return [
                    'ok' => true, 'pay_type' => 'qrcode',
                    'qr_content' => (string) ($node['qr_code'] ?? ''),
                    'transaction_id' => (string) ($node['trade_no'] ?? ''), 'raw' => $resp,
                ];
            }
            // 条码支付：同步扣款成功
            return [
                'ok' => true, 'pay_type' => 'paid_sync', 'paid' => true,
                'transaction_id' => (string) ($node['trade_no'] ?? ''), 'raw' => $resp,
            ];
        }

        if ($scene === 'app') {
            return [
                'ok' => true, 'pay_type' => 'app',
                'app_params' => ['orderStr' => http_build_query($common)],
                'raw' => $common,
            ];
        }

        return [
            'ok' => true, 'pay_type' => 'redirect',
            'pay_url' => $this->gateway() . '?' . http_build_query($common),
            'raw' => $common,
        ];
    }

    private function commonParams(string $method): array
    {
        return [
            'app_id'     => (string) ($this->cfg['app_id'] ?? ''),
            'method'     => $method,
            'format'     => 'JSON',
            'charset'    => 'utf-8',
            'sign_type'  => 'RSA2',
            'timestamp'  => date('Y-m-d H:i:s'),
            'version'    => '1.0',
            'notify_url' => $this->siteUrl() . '/callback/pay/alipayNotify',
        ];
    }

    // ------------------------------------------------------------------
    // 回调
    // ------------------------------------------------------------------

    public function notify(array $params): array
    {
        $fail = ['ok' => false, 'order_no' => '', 'amount' => 0, 'transaction_id' => '', 'raw' => $params, 'reply' => 'fail'];

        $sign = (string) ($params['sign'] ?? '');
        if ($sign === '' || !$this->verify($this->signString($params, true), $sign)) {
            return $fail;
        }
        if ((string) ($params['app_id'] ?? '') !== (string) ($this->cfg['app_id'] ?? '')) {
            return $fail;
        }
        $status = (string) ($params['trade_status'] ?? '');
        if (!in_array($status, ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)) {
            return $fail;
        }
        return [
            'ok'             => true,
            'order_no'       => (string) ($params['out_trade_no'] ?? ''),
            'amount'         => (float) ($params['total_amount'] ?? $params['receipt_amount'] ?? 0),
            'transaction_id' => (string) ($params['trade_no'] ?? ''),
            'raw'            => $params,
            'reply'          => 'success',
        ];
    }


    // ------------------------------------------------------------------
    // 退款
    // ------------------------------------------------------------------

    /**
     * 申请退款：alipay.trade.refund
     * 返回 fund_change=Y 表示退款成功
     */
    public function refund(array $refund): array
    {
        $biz = [
            'out_trade_no'   => (string) $refund['order_no'],
            'refund_amount'  => number_format((float) $refund['amount'], 2, '.', ''),
            'out_request_no' => (string) ($refund['refund_no'] ?? ('R' . time())),
        ];
        if (!empty($refund['reason'])) {
            $biz['refund_reason'] = mb_substr((string) $refund['reason'], 0, 200);
        }

        $common = $this->commonParams('alipay.trade.refund');
        $common['biz_content'] = json_encode($biz, JSON_UNESCAPED_UNICODE);
        $common['sign'] = $this->sign($this->signString($common));

        try {
            $resp = $this->postForm($common);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
        $node = $resp['alipay_trade_refund_response'] ?? [];
        if ((string) ($node['code'] ?? '') !== '10000') {
            return ['ok' => false, 'msg' => (string) ($node['sub_msg'] ?? $node['msg'] ?? '退款失败'), 'raw' => $resp];
        }
        $fundChange = (string) ($node['fund_change'] ?? '');
        return [
            'ok'        => $fundChange === 'Y',
            'refund_id' => (string) ($node['trade_no'] ?? ''),
            'status'    => $fundChange === 'Y' ? 'refunded' : 'processing',
            'msg'       => $fundChange === 'Y' ? '退款成功' : '退款处理中',
            'raw'       => $resp,
        ];
    }

    // ------------------------------------------------------------------
    // 查单
    // ------------------------------------------------------------------

    /**
     * 主动查单：alipay.trade.query
     *
     * 注意：查单只返回平台状态，不在这里改订单；由 PayService 统一校验金额并落库。
     */
    public function query(array $order): array
    {
        $orderNo = (string) ($order['order_no'] ?? '');
        if ($orderNo === '') {
            return $this->queryFail('缺少订单号');
        }

        $common = $this->commonParams('alipay.trade.query');
        $common['biz_content'] = json_encode(['out_trade_no' => $orderNo], JSON_UNESCAPED_UNICODE);
        $common['sign'] = $this->sign($this->signString($common));

        try {
            $resp = $this->postForm($common);
        } catch (RuntimeException $e) {
            return $this->queryFail($e->getMessage());
        }

        $node = $resp['alipay_trade_query_response'] ?? [];
        $code = (string) ($node['code'] ?? '');
        $subCode = (string) ($node['sub_code'] ?? '');
        $tradeStatus = (string) ($node['trade_status'] ?? '');

        // 订单在支付宝不存在：属于正常「未支付/未创建」结果
        if ($code !== '10000' && $subCode === 'ACQ.TRADE_NOT_EXIST') {
            return [
                'supported' => true,
                'paid' => false,
                'status' => 'unpaid',
                'amount' => 0,
                'transaction_id' => '',
                'msg' => '支付平台未找到该订单',
                'raw' => $resp,
            ];
        }
        if ($code !== '10000') {
            return $this->queryFail((string) ($node['sub_msg'] ?? $node['msg'] ?? '查单失败'), $resp);
        }

        $paid = in_array($tradeStatus, ['TRADE_SUCCESS', 'TRADE_FINISHED'], true);
        $status = match ($tradeStatus) {
            'TRADE_SUCCESS', 'TRADE_FINISHED' => 'paid',
            'TRADE_CLOSED' => 'closed',
            'WAIT_BUYER_PAY' => 'unpaid',
            default => 'unknown',
        };
        return [
            'supported' => true,
            'paid' => $paid,
            'status' => $status,
            'amount' => (float) ($node['total_amount'] ?? $node['receipt_amount'] ?? 0),
            'transaction_id' => (string) ($node['trade_no'] ?? ''),
            'msg' => $paid ? '支付平台已支付' : '支付平台状态：' . ($tradeStatus ?: '未知'),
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

    // ------------------------------------------------------------------
    // 签名 / 请求
    // ------------------------------------------------------------------

    private function signString(array $params, bool $forVerify = false): string
    {
        unset($params['sign']);
        if ($forVerify) {
            unset($params['sign_type']);
        }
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

    private function sign(string $data): string
    {
        $keyStr = (string) ($this->cfg['private_key'] ?? '');
        if ($keyStr === '') {
            throw new RuntimeException('支付宝未配置应用私钥');
        }
        $key = openssl_pkey_get_private($this->formatKey($keyStr, false));
        if ($key === false) {
            throw new RuntimeException('支付宝应用私钥格式错误');
        }
        openssl_sign($data, $sig, $key, OPENSSL_ALGO_SHA256);
        return base64_encode($sig);
    }

    private function verify(string $data, string $sign): bool
    {
        $keyStr = (string) ($this->cfg['public_key'] ?? '');
        if ($keyStr === '') {
            return false;
        }
        $key = openssl_pkey_get_public($this->formatKey($keyStr, true));
        if ($key === false) {
            return false;
        }
        return openssl_verify($data, base64_decode($sign), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    private function postForm(array $params): array
    {
        try {
            $r = HttpFactory::client()->post($this->gateway(), [
                'timeout'     => 20,
                'form_params' => $params,
                // 支付宝要求精确的 charset，form_params 默认是 application/x-www-form-urlencoded
                'headers'     => ['Content-Type' => 'application/x-www-form-urlencoded;charset=utf-8'],
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('支付宝请求失败：' . $e->getMessage());
        }
        $body = (string) $r->getBody();

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('支付宝响应非 JSON：' . mb_substr($body, 0, 200));
        }
        return $decoded;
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
