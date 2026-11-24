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
        $this->log($token, 'order', $request, $params);

        $channel = ChannelManager::makeByToken($token);
        if (!$channel) {
            return $this->replyOk($channel); // token 无效/渠道停用：按成功应答避免重试风暴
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
     * 各上游成功应答约定：
     *   卡业联盟 → 字符串 OK
     *   广梦云   → HTTP 200（空响应体亦可）
     */
    private function replyOk(?ChannelInterface $channel): \think\Response
    {
        if ($channel !== null && $this->expectsHttp200($channel)) {
            return response('', 200);
        }
        return response('OK');
    }

    private function replyFail(?ChannelInterface $channel): \think\Response
    {
        if ($channel !== null && $this->expectsHttp200($channel)) {
            return response('', 500);
        }
        return response('ERR');
    }

    /** 是否以 HTTP 状态码表达成功（广梦云） */
    private function expectsHttp200(ChannelInterface $channel): bool
    {
        return $channel instanceof \app\service\channel\guangmeng\GuangmengChannel;
    }

    /**
     * POST /callback/channel/:token/product 商品上下架回调
     */
    public function product(Request $request, string $token)
    {
        $params = $this->collectParams($request);
        $this->log($token, 'product', $request, $params);

        $channel = ChannelManager::makeByToken($token);
        if (!$channel) {
            return response('OK');
        }
        $normalized = $channel->parseProductCallback($params);
        if ($normalized === null) {
            return response('OK');
        }
        try {
            // 只更新本账户下的产品，避免多账户同编码互相覆盖
            $product = Db::name('products')
                ->where('channel_id', $channel->channelId())
                ->where('channel_product_code', $normalized['channel_product_code'])
                ->find();

            if ($product) {
                $oldStatus = (int) ($product['upstream_status'] ?? 0);
                $newStatus = (int) $normalized['upstream_status'];

                $update = [
                    'upstream_status' => $newStatus,
                    'updated_at'      => date('Y-m-d H:i:s'),
                ];

                /**
                 * 上游下架必须同步下架我方产品（不能只记一个「上游下架」标记）
                 *
                 * 理由：上游下架后提单必然失败，产品停在「上架」状态会让 C 端
                 * 继续接单然后成批推送失败。本地状态与上游保持一致才不会产生废单。
                 *
                 * 反向不自动上架：上游恢复在售时由运营手动上架，
                 * 避免「运营主动下架的产品被回调悄悄重新上架」。
                 */
                if ($newStatus === 2) {
                    $update['status'] = 2;
                }

                Db::name('products')->where('id', (int) $product['id'])->update($update);

                // 只在「在售 → 下架」时通知：上架是恢复，不需要打扰
                if ($oldStatus === 1 && $newStatus === 2) {
                    $product['upstream_status'] = $newStatus;
                    \app\service\notify\NotifyService::productEvent($product, 'product.offline');
                }
            }
        } catch (\Throwable $e) {
            // 通知失败不能影响回调应答（上游会重试，重复更新无害）
            \think\facade\Log::error('[notify] 产品状态回调处理失败: ' . $e->getMessage());
            return response('ERR');
        }
        return response('OK');
    }

    /**
     * 收集回调参数：body（form / JSON）+ 指定 Header
     *
     * 卡业用 body 里的 apiKey 验签；广梦云用 Header 的 appID/traceID/timestamp/sign 验签，
     * 所以把签名相关 Header 合并进参数数组（键名保持上游原样）。
     */
    private function collectParams(Request $request): array
    {
        $params = $request->param();

        $body = (string) $request->getContent();
        $body = trim($body);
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

        // 签名相关 Header（大小写不敏感）
        foreach (['appID', 'apiVersion', 'traceID', 'timestamp', 'sign'] as $key) {
            $val = $request->header($key);
            if ($val !== null && $val !== '' && !isset($params[$key])) {
                $params[$key] = $val;
            }
        }

        return $params;
    }

    private function log(string $token, string $scene, Request $request, array $params): void
    {
        try {
            $channelId = Db::name('channels')->where('callback_token', $token)->value('id');
            Db::name('channel_logs')->insert([
                'channel_id' => $channelId ?: null,
                'direction'  => 2,
                'api_path'   => "callback/{$token}/{$scene}",
                'request'    => json_encode($params, JSON_UNESCAPED_UNICODE),
                'source_ip'  => $request->ip(),
            ]);
        } catch (\Throwable) {
            // 日志失败不阻塞回调应答
        }
    }
}
