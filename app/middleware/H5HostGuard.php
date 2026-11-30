<?php
declare(strict_types=1);

namespace app\middleware;

use think\Request;
use think\Response;

/**
 * C 端来源主机防护
 *
 * 目的：上线后禁止通过公网 IP 直接访问店铺（绕过域名/CDN/备案入口）。
 * 只拦 C 端页面与 /h5 接口；管理端 /manage /admin、回调 /callback、安装 /install 不受影响。
 *
 * 放行：域名、回环地址、私有网段（本机与局域网调试）、保留地址。
 * 拦截：公网 IPv4 / IPv6 字面量。
 */
class H5HostGuard
{
    public function handle(Request $request, \Closure $next): Response
    {
        if (strtoupper($request->method()) === 'OPTIONS') {
            return $next($request);
        }

        $path = strtolower(trim($request->pathinfo(), '/'));
        $isH5 = $path === '' || $path === 'site' || str_starts_with($path, 'site/') || str_starts_with($path, 'h5/');
        if (!$isH5) {
            return $next($request);
        }

        $host = $this->host($request);
        if (!$this->isPublicIp($host)) {
            return $next($request);
        }

        if (str_starts_with($path, 'h5/')) {
            return json_fail(403, '请使用正式域名访问');
        }

        return response(
            '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>请使用正式域名访问</title></head>'
            . '<body style="margin:0;padding:48px 24px;font-family:-apple-system,BlinkMacSystemFont,\'PingFang SC\',sans-serif;'
            . 'background:#f5f6f8;color:#1b2436;text-align:center">'
            . '<h1 style="font-size:18px;margin:0 0 12px">请使用正式域名访问</h1>'
            . '<p style="font-size:13px;line-height:21px;color:#7a8392;margin:0">'
            . '当前站点不支持通过 IP 地址直接打开，请点击客服发送的店铺专属链接。</p>'
            . '</body></html>',
            403,
            ['Content-Type' => 'text/html; charset=utf-8']
        );
    }

    private function host(Request $request): string
    {
        // 用浏览器实际请求的 Host，不取 X-Forwarded-Host：CDN/反代可能把后者写成源站 IP
        $host = strtolower(trim((string) $request->server('HTTP_HOST', '')));
        if ($host === '') {
            $host = strtolower(trim((string) $request->host()));
        }
        // IPv6 形如 [::1]:8300 / [2408:...]:443
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');
            return $end === false ? $host : substr($host, 1, $end - 1);
        }
        // IPv4:port / domain:port
        return (string) preg_replace('/:\d+$/', '', $host);
    }

    /** 仅公网 IP 字面量返回 true；域名、私网、回环、保留地址一律放行 */
    private function isPublicIp(string $host): bool
    {
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        // NO_PRIV_RANGE | NO_RES_RANGE 会拒绝私有/保留地址；两者都不命中 = 公网 IP
        return filter_var(
            $host,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}
