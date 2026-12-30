<?php
declare(strict_types=1);

namespace app\service\openapi;

use app\service\http\HttpFactory;
use app\service\http\ChannelHttpException;
use app\service\http\UrlGuard;
use app\service\OrderService;
use think\facade\Db;
use think\facade\Log;

/**
 * 开放 API 回调：入队、签名、发送、重试
 *
 * 回调事件：
 *   order.updated           订单状态/履约字段变化
 *   product.status_changed  产品上下架/开放状态变化
 */
final class CallbackService
{
    private const MAX_ATTEMPTS = 8;
    private const BACKOFF = [60, 300, 900, 1800, 3600, 7200, 14400, 28800];
    private static bool $shutdownRegistered = false;

    public static function enqueueOrder(int $orderId, string $eventCode = 'order.updated'): void
    {
        try {
            $order = Db::name('orders')->where('id', $orderId)->find();
            if (!$order || (string) ($order['order_source'] ?? '') !== 'api') {
                return;
            }
            $clientId = (int) ($order['open_api_client_id'] ?? 0);
            if ($clientId <= 0) return;
            $channel = Db::name('open_api_clients')->where('id', $clientId)->find();
            if (!$channel || (int) $channel['api_enabled'] !== 1) {
                return;
            }
            $url = trim((string) ($channel['api_order_callback_url'] ?? ''));
            if ($url === '') return;

            $payload = self::orderPayload($order);
            self::insert($clientId, 'order', $eventCode, $orderId, (string) ($order['api_order_id'] ?? ''), $url, $payload);
        } catch (\Throwable $e) {
            Log::error('[openapi] enqueue order callback failed #' . $orderId . ': ' . $e->getMessage());
        }
    }

    public static function enqueueProduct(int $productId, string $eventCode = 'product.status_changed', bool $forceOff = false): void
    {
        try {
            $product = Db::name('products')->where('id', $productId)->find();
            if (!$product) return;
            $channels = Db::name('open_api_clients')
                ->where('api_enabled', 1)
                ->where('api_product_callback_url', '<>', '')
                ->whereNotNull('api_product_callback_url')
                ->select()->toArray();
            if ($channels === []) return;

            $onSale = (!$forceOff && (int) $product['status'] === 1 && (int) ($product['openapi_enabled'] ?? 0) === 1) ? 1 : 0;
            foreach ($channels as $ch) {
                $payload = [
                    'event_id'     => 'evt_' . bin2hex(random_bytes(8)),
                    'event'        => $eventCode,
                    'product_id'   => (int) $product['id'],
                    'is_on_sale'   => $onSale,
                    'status'       => (int) $product['status'],
                    'take_down_time' => $product['take_down_time'] ?? null,
                    'updated_at'   => (string) ($product['updated_at'] ?? date('Y-m-d H:i:s')),
                ];
                self::insert((int) $ch['id'], 'product', $eventCode, $productId, '', (string) $ch['api_product_callback_url'], $payload);
            }
        } catch (\Throwable $e) {
            Log::error('[openapi] enqueue product callback failed #' . $productId . ': ' . $e->getMessage());
        }
    }

    private static function insert(int $channelId, string $type, string $eventCode, int $bizId, string $apiOrderId, string $url, array $payload): void
    {
        Db::name('open_api_callbacks')->insert([
            'client_id'     => $channelId,
            'event_type'    => $type,
            'event_code'    => $eventCode,
            'biz_id'        => $bizId,
            'api_order_id'  => $apiOrderId !== '' ? $apiOrderId : null,
            'url'           => mb_substr($url, 0, 255),
            'payload'       => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'status'        => 0,
            'attempts'      => 0,
            'next_retry_at' => date('Y-m-d H:i:s'),
            'created_at'    => date('Y-m-d H:i:s'),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
        self::scheduleAsync();
    }

    /** 请求结束后立即尝试发送一次；定时任务兜底 */
    public static function scheduleAsync(): void
    {
        if (self::$shutdownRegistered) return;
        self::$shutdownRegistered = true;
        register_shutdown_function(static function (): void {
            if (function_exists('fastcgi_finish_request')) {
                try { fastcgi_finish_request(); } catch (\Throwable) {}
            }
            ignore_user_abort(true);
            try {
                self::dispatchPending(20);
            } catch (\Throwable $e) {
                Log::error('[openapi] async dispatch failed: ' . $e->getMessage());
            }
        });
    }

    public static function dispatchPending(int $limit = 50): int
    {
        $limit = max(1, $limit);
        $now = date('Y-m-d H:i:s');
        $rows = Db::name('open_api_callbacks')
            ->where('status', 0)
            ->where(function ($q) use ($now) {
                $q->whereNull('next_retry_at')->whereOr('next_retry_at', '<=', $now);
            })
            ->order('id', 'asc')
            ->limit($limit)
            ->select()->toArray();
        $sent = 0;
        foreach ($rows as $row) {
            $oldAttempts = (int) $row['attempts'];
            $claimed = Db::name('open_api_callbacks')
                ->where('id', (int) $row['id'])
                ->where('status', 0)
                ->where('attempts', $oldAttempts)
                ->update(['attempts' => $oldAttempts + 1, 'updated_at' => date('Y-m-d H:i:s')]);
            if ($claimed !== 1) {
                continue;
            }
            self::sendOne($row, $oldAttempts + 1);
            $sent++;
        }
        return $sent;
    }

    private static function sendOne(array $row, int $attempt): void
    {
        $id = (int) $row['id'];
        $start = microtime(true);
        $channel = Db::name('open_api_clients')->where('id', (int) $row['client_id'])->find();
        if (!$channel || (int) $channel['api_enabled'] !== 1) {
            Db::name('open_api_callbacks')->where('id', $id)->update([
                'status' => 2, 'last_error' => '开放 API 应用未启用或已停用', 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            return;
        }
        $url = trim((string) $row['url']);
        try {
            UrlGuard::assert($url);
        } catch (\InvalidArgumentException $e) {
            self::markFailed($row, $attempt, '回调地址不合法：' . $e->getMessage(), null, '');
            return;
        }
        $secret = OpenApiHelper::secretOf($channel);
        $ts = (string) time();
        $nonce = bin2hex(random_bytes(8));
        $body = (string) $row['payload'];
        $sign = hash_hmac('sha256', $ts . "\n" . $body, $secret);
        $headers = [
            'Content-Type'     => 'application/json; charset=utf-8',
            'Accept'           => 'application/json, text/plain, */*',
            'X-OpenApi-Event'  => (string) $row['event_code'],
            'X-OpenApi-Timestamp' => $ts,
            'X-OpenApi-Nonce'  => $nonce,
            'X-OpenApi-Signature' => $sign,
            'X-OpenApi-Delivery' => $id . ':' . $attempt,
        ];
        $httpCode = 0;
        $respBody = '';
        $err = '';
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout' => 10,
                'headers' => $headers,
                'body'    => $body,
            ]);
            $httpCode = $resp->getStatusCode();
            $respBody = (string) $resp->getBody();
        } catch (ChannelHttpException $e) {
            $err = $e->getMessage();
        } catch (\Throwable $e) {
            $err = $e->getMessage();
        }

        $ok = false;
        if ($err === '' && $httpCode >= 200 && $httpCode < 300) {
            $trim = trim($respBody);
            if (strcasecmp($trim, 'OK') === 0) {
                $ok = true;
            } else {
                $json = json_decode($trim, true);
                if (is_array($json) && (int) ($json['code'] ?? -1) === 0) {
                    $ok = true;
                }
            }
        }
        $cost = (int) round((microtime(true) - $start) * 1000);

        if ($ok) {
            Db::name('open_api_callbacks')->where('id', $id)->update([
                'status'        => 1,
                'last_http_code' => $httpCode,
                'last_error'    => null,
                'response_body' => mb_substr($respBody, 0, 2000),
                'delivered_at'  => date('Y-m-d H:i:s'),
                'next_retry_at' => null,
                'updated_at'    => date('Y-m-d H:i:s'),
            ]);
            OpenApiHelper::writeLog([
                'client_id'     => (int) $row['client_id'],
                'direction'     => 2,
                'endpoint'      => 'callback:' . $row['event_code'],
                'method'        => 'POST',
                'request_id'    => $id . ':' . $attempt,
                'request_body'  => mb_substr($body, 0, 4000),
                'response_body' => mb_substr($respBody, 0, 2000),
                'http_code'     => $httpCode,
                'cost_ms'       => $cost,
                'ip'            => null,
                'status'        => 1,
                'error_msg'     => null,
            ]);
            return;
        }

        $error = $err !== '' ? $err : ('回调失败：HTTP ' . $httpCode . ' 响应不符合约定');
        self::markFailed($row, $attempt, $error, $httpCode, $respBody);
        OpenApiHelper::writeLog([
            'client_id'     => (int) $row['client_id'],
            'direction'     => 2,
            'endpoint'      => 'callback:' . $row['event_code'],
            'method'        => 'POST',
            'request_id'    => $id . ':' . $attempt,
            'request_body'  => mb_substr($body, 0, 4000),
            'response_body' => mb_substr($respBody, 0, 2000),
            'http_code'     => $httpCode,
            'cost_ms'       => $cost,
            'ip'            => null,
            'status'        => 0,
            'error_msg'     => mb_substr($error, 0, 255),
        ]);
    }

    private static function markFailed(array $row, int $attempt, string $error, ?int $httpCode, string $respBody): void
    {
        $id = (int) $row['id'];
        $maxed = $attempt >= self::MAX_ATTEMPTS;
        $delay = self::BACKOFF[min($attempt - 1, count(self::BACKOFF) - 1)] ?? 3600;
        Db::name('open_api_callbacks')->where('id', $id)->update([
            'status'        => $maxed ? 2 : 0,
            'last_http_code' => $httpCode,
            'last_error'    => mb_substr($error, 0, 255),
            'response_body' => mb_substr($respBody, 0, 2000),
            'next_retry_at' => $maxed ? null : date('Y-m-d H:i:s', time() + $delay),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    public static function resend(int $id): bool
    {
        $row = Db::name('open_api_callbacks')->where('id', $id)->find();
        if (!$row) return false;
        Db::name('open_api_callbacks')->where('id', $id)->update([
            'status'        => 0,
            'attempts'      => 0,
            'next_retry_at' => date('Y-m-d H:i:s'),
            'last_error'    => null,
            'last_http_code' => null,
            'response_body' => null,
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
        self::scheduleAsync();
        return true;
    }

    public static function orderPayload(array $order): array
    {
        $status = (int) ($order['status'] ?? 0);
        // 对外只暴露两个独立履约状态：是否激活、是否充值。
        // 内部历史 number_status 作为兼容兜底：2 已激活 / 3 激活且充值。
        $numStatus = (int) ($order['number_status'] ?? 0);
        $activeStatus = $order['active_status'] !== null ? (int) $order['active_status'] : 0;
        if ($activeStatus !== 2 && $numStatus >= 2) {
            $activeStatus = 2;
        }
        $activeStatus = $activeStatus === 2 ? 2 : 1;
        $chargeStatus = $order['charge_status'] !== null ? (int) $order['charge_status'] : 0;
        if ($chargeStatus !== 2 && $numStatus === 3) {
            $chargeStatus = 2;
        }
        $chargeStatus = $chargeStatus === 2 ? 2 : 1;
        $financialRaw = (int) ($order['financial_status'] ?? 0);
        $financialStatus = in_array($financialRaw, [1, 2, 3, 4], true) ? $financialRaw : 1;
        $shipRaw = (int) ($order['ship_status'] ?? 0);
        $shipStatus = in_array($shipRaw, [1, 2, 3], true) ? $shipRaw : 1;
        $specId = isset($order['spec_id']) && $order['spec_id'] !== null && $order['spec_id'] !== ''
            ? (int) $order['spec_id'] : null;
        return [
            'event_id'       => 'evt_' . bin2hex(random_bytes(8)),
            'event'          => 'order.updated',
            'api_order_id'   => (string) ($order['api_order_id'] ?? ''),
            'order_no'       => (string) ($order['order_no'] ?? ''),
            'spec_id'        => $specId,
            'spec_name'      => (string) ($order['spec_name'] ?? ''),
            'status'         => $status,
            'status_text'    => OrderService::STATUS_LABELS[$status] ?? '',
            'upstream_status_text' => (string) ($order['upstream_status_text'] ?? ''),
            'push_status'    => (int) ($order['push_status'] ?? 0),
            'financial_status' => $financialStatus,
            'financial_status_text' => OrderService::FINANCIAL_STATUS_LABELS[$financialStatus] ?? '',
            'ship_status'    => $shipStatus,
            'active_status'  => $activeStatus,
            'charge_status'  => $chargeStatus,
            'express_company' => (string) ($order['express_company'] ?? ''),
            'express_no'     => (string) ($order['express_no'] ?? ''),
            'select_number'  => (string) ($order['select_number'] ?? ''),
            'iccid'          => (string) ($order['iccid'] ?? ''),
            'activation_time' => (string) ($order['activation_time'] ?? ''),
            'recharge_amount' => $order['recharge_amount'] !== null
                ? number_format((float) $order['recharge_amount'], 2, '.', '') : '',
            'reject_reason'  => (string) ($order['reject_reason'] ?? ''),
            'updated_at'     => (string) ($order['updated_at'] ?? ''),
        ];
    }

    public static function formatOrderForQuery(array $order): array
    {
        $payload = self::orderPayload($order);
        unset($payload['event_id'], $payload['event']);
        $payload['pay_status'] = (int) ($order['pay_status'] ?? 0);
        $payload['pay_amount'] = number_format((float) ($order['pay_amount'] ?? 0), 2, '.', '');
        $payload['created_at'] = (string) ($order['created_at'] ?? '');
        return $payload;
    }
}
