<?php
declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\Request;
use think\Response;

/**
 * 在线更新维护锁
 *
 * runtime/update.lock 存在期间，C 端下单/支付接口返回 503；
 * 管理端与上游回调继续放行（回调丢失比短暂维护更难恢复）。
 */
class UpdateGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $lock = root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'update.lock';
        if (!is_file($lock)) {
            return $next($request);
        }

        $path = strtolower(trim($request->pathinfo(), '/'));
        // 只拦 C 端业务接口，管理端升级入口/状态必须可用；回调保持放行
        if (str_starts_with($path, 'h5/')) {
            return json(['code' => 503, 'msg' => '系统升级维护中，请稍后再试', 'data' => null], 503);
        }

        return $next($request);
    }
}
