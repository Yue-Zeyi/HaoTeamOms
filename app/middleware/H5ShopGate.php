<?php
declare(strict_types=1);

namespace app\middleware;

use app\service\h5\ShopSession;
use app\service\ShopCode;
use think\Request;
use think\Response;

/**
 * C 端店铺接口门禁
 *
 * 只保护需要店铺上下文的接口；查单、支付、结果、照片上传等独立 token 通道不拦截。
 */
class H5ShopGate
{
    public function handle(Request $request, \Closure $next): Response
    {
        if (strtoupper($request->method(true)) === 'OPTIONS') {
            return $next($request);
        }

        $path = strtolower(trim($request->pathinfo(), '/'));
        // 与 AdminRbac 同理：路由允许 .html 后缀，不能让它绕过店铺门禁
        $path = preg_replace('/\.[a-z0-9]+$/i', '', $path) ?? $path;
        $protected = in_array($path, ['h5/order/submit', 'h5/order/parseaddress'], true)
            || str_starts_with($path, 'h5/product/')
            || str_starts_with($path, 'h5/number/')
            || str_starts_with($path, 'h5/upload/')
            || str_starts_with($path, 'h5/ai/');
        if (!$protected) {
            return $next($request);
        }

        $session = ShopSession::read($request);
        if ($session === null) {
            return json_fail(403, '请通过店铺专属链接进入');
        }

        $owner = ShopCode::resolve((string) $session['shop']);
        if (!$owner['id']) {
            return json_fail(403, '店铺入口已失效，请重新进入');
        }

        $request->shopSession = $session;
        $request->shopOwner = $owner;
        return $next($request);
    }
}
