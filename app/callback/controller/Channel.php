<?php
declare(strict_types=1);

namespace app\callback\controller;

use app\BaseController;
use app\service\OrderService;
use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use think\facade\Db;
use think\Request;

/**
 * 上游回调接收端
 * 硬规则（AGENTS.md 四）：先幂等落库再处理，按渠道约定应答（卡业联盟返回字符串 OK）。
 * 处理失败返回非 OK，触发上游 5 秒×3 次重试；非法请求直接 OK（防重试风暴）。
 */
class Channel extends BaseController
{
    /**
     * POST /callback/channel/:token/order 订单回调
     *
     * :token 是渠道账户的 callback_token（每账户唯一），不是适配器 code。
     * 同一上游适配器可挂多个账户，各自独立的回调地址与 api_key。
     */
    public function order(Request $request, string $token)
    {
        $params = $this->collectParams($request);

        $channel = ChannelManager::makeByToken($token);
        if (!$channel) {
            // token 无效：不落库，避免匿名请求刷爆 channel_logs
            return $this->replyOk($channel); // 按成功应答避免重试风暴
        }
        // 已知账户才记录回调原文，便于排查上游问题
        $this->log($token, 'order', $request, $params);
        $caps = $channel::capabilities();
        if (empty($caps[ChannelInterface::CAP_CALLBACK_ORDER])) {
            return $this->replyOk($channel); // 适配器不支持订单回调
        }
        // 部分上游（号易）配置回调时会先 GET 一条 {msg:check}
        if (($params['msg'] ?? '') === 'check') {
            $ping = (string) ($caps['callback_ping_ack'] ?? '');
            if ($ping !== '') {
                return $this->text($ping);
            }
        }
        $normalized = $channel->parseOrderCallback($params);
        if ($normalized === null) {
            return $this->replyOk($channel); // 非法（验签失败/缺字段）：记日志后不再重试
        }
        // 标记来源账户，供业务层做账户隔离校验
        $normalized['_channel_id'] = $channel->channelId();
        try {
            OrderService::applyUpstreamState($normalized, 'callback');
        } catch (\Throwable $e) {
            // 处理异常：按失败应答让上游重试
            return $this->replyFail($channel);
        }
        return $this->replyOk($channel);
    }

    /**
     * 成功应答：由适配器 capabilities()['callback_ack'] 声明
     *
     * OK / HTTP200 / success（号易，小写）/ SUCCESS（敢探号，大写）/ JSON（172）/ JSON_SUCCESS（天号城）/ JSON_EMPTY（号码之家）/ UNKNOWN（暂按 OK）
     */
    private function replyOk(?ChannelInterface $channel): \think\Response
    {
        $ack = $channel !== null ? (string) ($channel::capabilities()['callback_ack'] ?? 'OK') : 'OK';
        return match ($ack) {
            'HTTP200' => $this->text('')
                ->code(200),
            'success' => $this->text('success'),      // 号易：小写
            'SUCCESS' => $this->text('SUCCESS'),      // 敢探号：大写
            'JSON'    => json(['code' => 0, 'message' => '上传成功']),
            'JSON_SUCCESS' => json(['success' => true]), // 天号城
            'JSON_EMPTY' => response('{}', 200, ['Content-Type' => 'application/json; charset=utf-8']), // 号码之家：HTTP 200 {}
            default   => $this->text('OK'),
        };
    }

    private function replyFail(?ChannelInterface $channel): \think\Response
    {
        $ack = $channel !== null ? (string) ($channel::capabilities()['callback_ack'] ?? 'OK') : 'OK';
        return match ($ack) {
            'HTTP200' => $this->text('')
                ->code(500),
            'success' => $this->text('fail'),
            'SUCCESS' => $this->text('FAIL'),
            'JSON'    => json(['code' => 1, 'message' => '处理失败']),
            'JSON_SUCCESS' => json(['success' => false]),
            'JSON_EMPTY' => response('{}', 500, ['Content-Type' => 'application/json; charset=utf-8']),
            default   => $this->text('ERR'),
        };
    }

    /**
     * 纯文本应答（回调上游只认字符串）
     *
     * 必须显式声明 text/plain：TP 的 trace 调试中间件会给非 HTML、非 JSON 响应追加
     * 调试面板 HTML，导致本地 APP_DEBUG=true 时上游收到「SUCCESS<style>...」判定失败。
     */
    private function text(string $body, int $status = 200): \think\Response
    {
        return response($body, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * POST /callback/channel/:token/product 商品上下架回调
     */
    public function product(Request $request, string $token)
    {
        $params = $this->collectParams($request);

        $channel = ChannelManager::makeByToken($token);
        if (!$channel) {
            return $this->replyOk(null);
        }
        $this->log($token, 'product', $request, $params);
        if (empty($channel::capabilities()[ChannelInterface::CAP_CALLBACK_PRODUCT])) {
            return $this->replyOk($channel); // 适配器不支持商品上下架回调
        }
        $normalized = $channel->parseProductCallback($params);
        if ($normalized === null) {
            return $this->replyOk($channel);
        }
        try {
            // 只更新本账户下的产品，避免多账户同编码互相覆盖
            $product = Db::name('products')
                ->where('channel_id', $channel->channelId())
                ->where('channel_product_code', $normalized['channel_product_code'])
                ->find();

            if ($product) {
                $newStatus = (int) $normalized['upstream_status'];

                /**
                 * 上游下架 → 直接同步下架我方产品
                 *
                 * 系统不单独保存「上游在售标记」（products.upstream_status 已移除）：
                 * 上游下架后提单必然失败，产品若仍停留在「上架」会让 C 端继续接单、
                 * 推送时成批失败。本地 status 就是唯一事实来源。
                 *
                 * 反向不自动上架：上游恢复在售时由运营手动上架，
                 * 避免「运营主动下架的产品被回调悄悄重新上架」。
                 */
                if ($newStatus === 2) {
                    Db::name('products')->where('id', (int) $product['id'])->update([
                        'status'     => 2,
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            // 处理异常不能影响回调应答（上游会重试，重复更新无害）
            \think\facade\Log::error('[product_callback] 产品状态回调处理失败: ' . $e->getMessage());
            return $this->replyFail($channel);
        }
        return $this->replyOk($channel);
    }

    /**
     * 收集回调参数：body（form / JSON）+ 指定 Header
     *
     * 卡业用 body 里的 apiKey 验签；广梦云用 Header 的 appID/traceID/timestamp/sign 验签，
     * 所以把签名相关 Header 合并进参数数组（键名保持上游原样）。
     */
    private function collectParams(Request $request): array
    {
        // 只合并 GET/POST 参数，不能使用 $request->param()：
        // 后者会把路由参数 token（回调地址里的账户令牌）混进载荷，
        // 导致按全量参数验签的适配器（如号易）签名永远对不上。
        $params = array_merge($request->get(), $request->post());

        $rawBody = (string) $request->getContent();
        $body = trim($rawBody);
        if ($body !== '') {
            if (str_starts_with($body, '{') || str_starts_with($body, '[')) {
                $json = json_decode($body, true);
                if (is_array($json)) {
                    $params = array_merge($params, $json);
                }
            } elseif (str_contains($body, '=')) {
                // form-urlencoded 且 TP 未解析时（如 Content-Type 不规范）
                $form = [];
                parse_str($body, $form);
                $params = array_merge($params, $form);
            }
        }
        // 原始请求体：同系统开放 API 的回调验签按原始 body 计算，不能重新 json_encode。
        // 仅带 X-OpenApi-Signature 的回调才附加，避免影响其它渠道按全部参数验签的适配器（如号易）。
        if ($rawBody !== '' && ($request->header('X-OpenApi-Signature') ?? '') !== '') {
            $params['_raw_body'] = $rawBody;
        }

        // 签名相关 Header（大小写不敏感）
        foreach (['appID', 'apiVersion', 'traceID', 'timestamp', 'sign'] as $key) {
            $val = $request->header($key);
            if ($val !== null && $val !== '' && !isset($params[$key])) {
                $params[$key] = $val;
            }
        }
        // 同系统开放 API 回调签名头（X-OpenApi-Signature = HMAC(ts + "\n" + rawBody)）
        foreach ([
            'X-OpenApi-Signature' => '_openapi_signature',
            'X-OpenApi-Timestamp' => '_openapi_timestamp',
            'X-OpenApi-Nonce'     => '_openapi_nonce',
            'X-OpenApi-Event'     => '_openapi_event',
            'X-OpenApi-Delivery'  => '_openapi_delivery',
        ] as $header => $key) {
            $val = $request->header($header);
            if ($val !== null && $val !== '' && !isset($params[$key])) {
                $params[$key] = $val;
            }
        }

        return $params;
    }

    private function log(string $token, string $scene, Request $request, array $params): void
    {
        try {
            $channelId = (int) Db::name('channels')->where('callback_token', $token)->value('id');
            // 不把 callback_token 明文写进日志：它是可直接伪造回调的凭证
            $apiPath = $channelId > 0
                ? "callback/channel#{$channelId}/{$scene}"
                : "callback/invalid/{$scene}";
            $logParams = $params;
            unset($logParams['_raw_body']); // 原始 body 不重复落日志（避免绕过字段脱敏）
            $requestJson = json_encode(\app\service\channel\AbstractChannel::maskSensitive($logParams), JSON_UNESCAPED_UNICODE);
            if (is_string($requestJson) && strlen($requestJson) > 16384) {
                $requestJson = substr($requestJson, 0, 16384) . '...[truncated]';
            }
            $logId = (int) Db::name('channel_logs')->insertGetId([
                'channel_id' => $channelId > 0 ? $channelId : null,
                'direction'  => 2,
                'api_path'   => $apiPath,
                'request'    => $requestJson,
                'source_ip'  => $request->ip(),
            ]);
            \app\service\ChannelLogDebug::capture(
                $logId,
                $channelId > 0 ? $channelId : null,
                $apiPath,
                $params,
                null
            );
        } catch (\Throwable) {
            // 日志失败不阻塞回调应答
        }
    }
}
