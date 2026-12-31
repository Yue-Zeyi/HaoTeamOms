<?php
declare(strict_types=1);

namespace app\callback\controller;

use app\BaseController;
use app\service\logistics\ExpressSubscribeService;
use think\facade\Db;
use think\Request;

/**
 * 第三方物流轨迹回调
 *
 * 聚美智数：POST JSON，Header sign = sha256(appSecret + 原始请求体)
 * 成功必须返回 {"success":true}，失败返回 {"success":false,"msg":"..."}，上游会重试最多 3 次。
 */
class Logistics extends BaseController
{
    /** POST /callback/logistics/jumdata */
    public function jumdata(Request $request)
    {
        $raw = (string) $request->getContent();
        $cfg = ExpressSubscribeService::config();
        $sign = strtolower(trim((string) $request->header('sign', '')));
        $expect = $cfg['app_secret'] !== ''
            ? hash('sha256', $cfg['app_secret'] . $raw)
            : '';

        $payload = json_decode($raw, true);

        // 先验签再落日志：未签名的请求可能是扫描器刷库，不能进 channel_logs
        if ($expect === '' || $sign === '' || !hash_equals($expect, $sign)) {
            return json(['success' => false, 'msg' => '签名错误']);
        }
        $this->log($request, is_array($payload) ? $payload : ['raw' => mb_substr($raw, 0, 2000)]);
        if (!is_array($payload)) {
            return json(['success' => false, 'msg' => '请求体不是 JSON']);
        }
        try {
            ExpressSubscribeService::applyCallback($payload);
            return json(['success' => true]);
        } catch (\Throwable $e) {
            \think\facade\Log::error('[logistics_callback] ' . $e->getMessage());
            return json(['success' => false, 'msg' => mb_substr($e->getMessage(), 0, 100)]);
        }
    }

    private function log(Request $request, array $payload): void
    {
        try {
            $logId = (int) Db::name('channel_logs')->insertGetId([
                'channel_id' => null,
                'direction'  => 2,
                'api_path'   => '/callback/logistics/jumdata',
                'request'    => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'source_ip'  => $request->ip(),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            \app\service\ChannelLogDebug::capture($logId, null, '/callback/logistics/jumdata', $payload, null);
        } catch (\Throwable) {
            // 日志失败不影响回调
        }
    }
}
