<?php
declare(strict_types=1);

namespace app\callback\controller;

use app\BaseController;
use app\service\pay\PayService;
use app\service\pay\WxpayClient;
use think\facade\Db;
use think\Request;

/**
 * 支付回调接收端
 *
 * 硬规则：先验签 → 幂等标记已支付 → 支付成功后推上游
 * 应答按各通道约定：
 *   易支付  → 字符串 success
 *   支付宝  → 字符串 success
 *   微信 V2 → XML return_code SUCCESS
 *   微信 V3 → HTTP 200 + {"code":"SUCCESS"}
 */
class Pay extends BaseController
{
    /** GET|POST /callback/pay/epayNotify */
    public function epayNotify(Request $request)
    {
        $params = array_merge($request->get(), $request->post());

        try {
            $client = PayService::make('epay');
            $result = $client->notify($params);
        } catch (\Throwable) {
            return response('fail');
        }
        if (!$result['ok']) {
            return response('fail');
        }
        // 验签通过后才落日志，避免未认证请求写库
        $this->log('epay', $params);

        // 易支付一笔回调的实际支付方式由 type 决定（支付宝/微信），优先用回调里解析出的
        $payMethod = (string) ($result['pay_method'] ?? 'alipay');
        $res = PayService::markPaid(
            $result['order_no'], $payMethod, $result['amount'], $result['transaction_id'], $result['raw'], 'epay',
        );
        \app\service\AuditLog::write(null, 'pay.callback', '易支付回调', [
            'order_no' => $result['order_no'], 'amount' => $result['amount'],
            'transaction_id' => $result['transaction_id'], 'ok' => $res['ok'],
        ], ['category' => 'pay', 'target_type' => 'order', 'order_no' => $result['order_no'],
            'admin_name' => 'epay', 'level' => $res['ok'] ? 1 : 2]);
        return response($res['ok'] ? 'success' : 'fail');
    }

    /** POST /callback/pay/alipayNotify */
    public function alipayNotify(Request $request)
    {
        $params = $request->post();

        try {
            $client = PayService::make('alipay');
            $result = $client->notify($params);
        } catch (\Throwable) {
            return response('fail');
        }
        if (!$result['ok']) {
            return response('fail');
        }
        $this->log('alipay', $params);

        $res = PayService::markPaid(
            $result['order_no'], 'alipay', $result['amount'], $result['transaction_id'], $result['raw'], 'alipay',
        );
        \app\service\AuditLog::write(null, 'pay.callback', '支付宝回调', [
            'order_no' => $result['order_no'], 'amount' => $result['amount'],
            'transaction_id' => $result['transaction_id'], 'ok' => $res['ok'],
        ], ['category' => 'pay', 'target_type' => 'order', 'order_no' => $result['order_no'],
            'admin_name' => 'alipay', 'level' => $res['ok'] ? 1 : 2]);
        return response($res['ok'] ? 'success' : 'fail');
    }

    /**
     * POST /callback/pay/wxpayNotify
     *
     * V2：XML 报文，MD5 验签
     * V3：JSON 报文，Header 验签（Wechatpay-*）+ resource AES-256-GCM 解密
     */
    public function wxpayNotify(Request $request)
    {
        $rawBody = (string) $request->getContent();
        $params  = [];

        if (str_contains($rawBody, '"resource"') || str_starts_with(ltrim($rawBody), '{')) {
            // V3 JSON
            $params = json_decode($rawBody, true) ?: [];
            // 验签所需 Header
            $params['_header_signature'] = (string) $request->header('Wechatpay-Signature', '');
            $params['_header_timestamp'] = (string) $request->header('Wechatpay-Timestamp', '');
            $params['_header_nonce']     = (string) $request->header('Wechatpay-Nonce', '');
            $params['_header_serial']    = (string) $request->header('Wechatpay-Serial', '');
            $params['_raw_body']         = $rawBody;
            $isV3 = true;
        } else {
            // V2 XML
            $params = WxpayClient::fromXml($rawBody);
            $isV3 = false;
        }

        try {
            $client = PayService::make('wxpay');
            $result = $client->notify($params);
        } catch (\Throwable) {
            return $isV3
                ? response('{"code":"FAIL","message":"error"}')->contentType('application/json')
                : response('<xml><return_code><![CDATA[FAIL]]></return_code><return_msg><![CDATA[error]]></return_msg></xml>')->contentType('text/xml');
        }

        if (!$result['ok']) {
            return $isV3
                ? response($result['reply'])->contentType('application/json')
                : response($result['reply'])->contentType('text/xml');
        }
        // 验签通过后才落日志
        $this->log('wxpay', $params);

        $res = PayService::markPaid(
            $result['order_no'], 'wxpay', $result['amount'], $result['transaction_id'], $result['raw'], 'wxpay',
        );
        \app\service\AuditLog::write(null, 'pay.callback', '微信支付回调', [
            'order_no' => $result['order_no'], 'amount' => $result['amount'],
            'transaction_id' => $result['transaction_id'], 'ok' => $res['ok'],
        ], ['category' => 'pay', 'target_type' => 'order', 'order_no' => $result['order_no'],
            'admin_name' => 'wxpay', 'level' => $res['ok'] ? 1 : 2]);

        if ($isV3) {
            return response($res['ok'] ? '{"code":"SUCCESS","message":"成功"}' : '{"code":"FAIL","message":"error"}')
                ->contentType('application/json');
        }
        return response($res['ok']
            ? '<xml><return_code><![CDATA[SUCCESS]]></return_code><return_msg><![CDATA[OK]]></return_msg></xml>'
            : '<xml><return_code><![CDATA[FAIL]]></return_code><return_msg><![CDATA[error]]></return_msg></xml>')
            ->contentType('text/xml');
    }

    private function log(string $method, array $params): void
    {
        try {
            $logId = (int) Db::name('channel_logs')->insertGetId([
                'channel_id' => null,
                'direction'  => 2,
                'api_path'   => "callback/pay/{$method}",
                'request'    => json_encode($params, JSON_UNESCAPED_UNICODE),
                'source_ip'  => request()->ip(),
            ]);
            \app\service\ChannelLogDebug::capture($logId, null, "callback/pay/{$method}", $params, null);
        } catch (\Throwable) {
            // 日志失败不影响回调
        }
    }
}
