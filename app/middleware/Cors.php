<?php
namespace app\middleware;

use think\facade\Env;
use think\Request;
use think\Response;

/**
 * 跨域与基础安全响应头
 *
 * 默认只允许同源；如管理端/H5 确实跨域部署，在 .env 配置：
 *   CORS_ALLOW_ORIGINS = https://admin.example.com,https://h5.example.com
 *
 * 不再返回 `Access-Control-Allow-Origin: *` + `Allow-Credentials: true`
 * 这种规范上无效、且会为未来 Cookie 鉴权埋雷的组合。
 */
class Cors
{
    public function handle(Request $request, \Closure $next): Response
    {
        $origin = trim((string) $request->header('origin', ''));
        $allowedOrigin = $this->allowedOrigin($request, $origin);

        // 预检请求直接返回，且必须带上 CORS 头（旧实现返回新 response 会丢头）
        if (strtoupper($request->method()) === 'OPTIONS') {
            $response = response('', 204);
        } else {
            $response = $next($request);
        }

        $response->header($this->securityHeaders($request));

        if ($allowedOrigin !== '') {
            $response->header([
                'Access-Control-Allow-Origin'      => $allowedOrigin,
                'Access-Control-Allow-Methods'     => 'GET, POST, PUT, DELETE, OPTIONS',
                'Access-Control-Allow-Headers'     => 'Content-Type, Authorization, Token, X-Requested-With',
                'Access-Control-Allow-Credentials' => 'true',
                'Access-Control-Max-Age'           => '86400',
                'Vary'                             => 'Origin',
            ]);
        } elseif ($origin !== '') {
            // 非白名单来源：明确不回显 ACAO，浏览器会拦截读取
            $response->header(['Vary' => 'Origin']);
        }

        return $response;
    }

    private function allowedOrigin(Request $request, string $origin): string
    {
        if ($origin === '') {
            return '';
        }

        // 同源请求不需要 CORS；但回显同源 Origin 也无害，保持简单
        $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $requestHost = strtolower((string) $request->host(true));
        $requestHost = preg_replace('/:\d+$/', '', $requestHost) ?? $requestHost;
        if ($originHost !== '' && $originHost === $requestHost) {
            return $origin;
        }

        $raw = (string) Env::get('cors.allow_origins', '');
        if ($raw === '') {
            return '';
        }
        foreach (explode(',', $raw) as $item) {
            $item = rtrim(trim($item), '/');
            if ($item !== '' && strcasecmp($item, rtrim($origin, '/')) === 0) {
                return $origin;
            }
        }
        return '';
    }

    /** 基础的防嗅探/防点击劫持/Referrer 策略；HSTS 只在 HTTPS 下发送 */
    private function securityHeaders(Request $request): array
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options'        => 'SAMEORIGIN',
            'Referrer-Policy'        => 'strict-origin-when-cross-origin',
            'Permissions-Policy'     => 'camera=(), microphone=(), geolocation=()',
        ];
        if ($request->isSsl()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        return $headers;
    }
}
