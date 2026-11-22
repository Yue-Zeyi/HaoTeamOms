<?php
namespace app\middleware;

use think\Request;
use think\Response;

/**
 * 跨域中间件：管理端 SPA、C 端 H5、上游回调均依赖
 */
class Cors
{
    public function handle(Request $request, \Closure $next): Response
    {
        $response = $next($request);
        $response->header([
            'Access-Control-Allow-Origin'      => '*',
            'Access-Control-Allow-Methods'     => 'GET, POST, PUT, DELETE, OPTIONS',
            'Access-Control-Allow-Headers'     => 'Content-Type, Authorization, Token, X-Requested-With',
            'Access-Control-Allow-Credentials' => 'true',
            'Access-Control-Max-Age'           => '86400',
        ]);

        // 预检请求直接短路返回
        if (strtoupper($request->method()) === 'OPTIONS') {
            return response('', 204);
        }

        return $response;
    }
}
