<?php
declare(strict_types=1);

namespace app\middleware;

use app\service\openapi\OpenApiHelper;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use think\Request;
use think\Response;

/**
 * 开放 API 鉴权中间件（仅拦截 /openapi/v1/*）
 *
 * 请求头：
 *   X-App-Key / X-Timestamp / X-Nonce / X-Signature
 * 签名串：
 *   METHOD + "\n" + REQUEST_PATH + "\n" + TIMESTAMP + "\n" + NONCE + "\n" + sha256(rawBody)
 */
class OpenApiAuth
{
    public function handle(Request $request, \Closure $next): Response
    {
        $rawPath = (string) (parse_url((string) $request->server('REQUEST_URI', ''), PHP_URL_PATH) ?: '');
        if ($rawPath === '') {
            $rawPath = '/' . trim($request->pathinfo(), '/');
        }
        $path = '/' . ltrim($rawPath, '/');
        if (!str_starts_with($path, '/openapi/v1/')) {
            return $next($request);
        }
        if (strtoupper($request->method()) === 'OPTIONS') {
            return $next($request);
        }

        $start = microtime(true);
        $appKey = trim((string) $request->header('x-app-key', ''));
        $timestamp = trim((string) $request->header('x-timestamp', ''));
        $nonce = trim((string) $request->header('x-nonce', ''));
        $signature = strtolower(trim((string) $request->header('x-signature', '')));

        if ($appKey === '' || $timestamp === '' || $nonce === '' || $signature === '') {
            return json_fail(401, '缺少 API 鉴权参数');
        }
        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
            return json_fail(401, '请求时间戳无效或已过期');
        }
        if (strlen($nonce) < 8 || strlen($nonce) > 64) {
            return json_fail(401, 'nonce 格式无效');
        }

        $channel = Db::name('open_api_clients')->where('api_key', $appKey)->find();
        if (!$channel) {
            return json_fail(401, 'AppKey 无效');
        }
        if ((int) $channel['api_enabled'] !== 1) {
            return json_fail(403, '该开放 API 应用已停用');
        }

        $whitelist = trim((string) ($channel['api_allowed_ips'] ?? ''));
        if ($whitelist !== '') {
            $ip = (string) $request->ip();
            if (!OpenApiHelper::clientIpMatches($ip, $whitelist)) {
                return json_fail(403, '当前 IP 不在白名单内');
            }
        }

        $secret = OpenApiHelper::secretOf($channel);
        if ($secret === '') {
            return json_fail(403, '该 API 客户端尚未生成密钥');
        }

        $rawBody = (string) $request->getContent();
        $canonical = strtoupper($request->method()) . "\n"
            . $path . "\n"
            . $timestamp . "\n"
            . $nonce . "\n"
            . hash('sha256', $rawBody);
        $expect = hash_hmac('sha256', $canonical, $secret);
        if (!hash_equals($expect, $signature)) {
            return json_fail(401, '签名校验失败');
        }

        $nonceKey = 'openapi_nonce:' . md5($appKey . ':' . $nonce);
        $cache = Cache::store('file');
        if ($cache->get($nonceKey)) {
            return json_fail(401, '重复的请求 nonce');
        }
        $cache->set($nonceKey, 1, 600);

        $limit = max(1, (int) ($channel['api_rate_limit'] ?: 120));
        $rateKey = 'openapi_rate:' . (int) $channel['id'] . ':' . date('YmdHi');
        $used = (int) $cache->get($rateKey, 0);
        if ($used >= $limit) {
            return json_fail(429, '请求过于频繁，请稍后再试');
        }
        $cache->set($rateKey, $used + 1, 120);

        $request->openApiClient = $channel;
        $request->openApiChannel = $channel;

        try {
            $response = $next($request);
        } finally {
            try {
                $last = (string) ($channel['api_last_used_at'] ?? '');
                if ($last === '' || strtotime($last) < time() - 60) {
                    Db::name('open_api_clients')->where('id', (int) $channel['id'])->update([
                        'api_last_used_at' => date('Y-m-d H:i:s'),
                    ]);
                }
            } catch (\Throwable) {
            }
        }

        try {
            $body = method_exists($response, 'getContent') ? $response->getContent() : '';
            $json = is_string($body) ? json_decode($body, true) : null;
            $ok = $response->getCode() < 400 && (!is_array($json) || (int) ($json['code'] ?? 0) === 0);
            $err = '';
            if (!$ok) {
                $err = is_array($json) ? (string) ($json['msg'] ?? '') : mb_substr((string) $body, 0, 200);
            }
            OpenApiHelper::writeLog([
                'client_id'     => (int) $channel['id'],
                'direction'     => 1,
                'endpoint'      => $path,
                'method'        => strtoupper($request->method()),
                'request_id'    => (string) $request->header('x-request-id', ''),
                'request_body'  => OpenApiHelper::maskStringJson($rawBody),
                'response_body' => is_string($body) ? mb_substr($body, 0, 4000) : '',
                'http_code'     => $response->getCode(),
                'cost_ms'       => (int) round((microtime(true) - $start) * 1000),
                'ip'            => (string) $request->ip(),
                'status'        => $ok ? 1 : 0,
                'error_msg'     => $err !== '' ? mb_substr($err, 0, 255) : null,
            ]);
        } catch (\Throwable $e) {
            Log::error('[openapi] log request failed: ' . $e->getMessage());
        }

        return $response;
    }
}
