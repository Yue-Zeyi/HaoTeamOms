<?php
namespace app;

use think\exception\Handle;
use think\exception\HttpException;
use think\exception\HttpResponseException;
use think\exception\ValidateException;
use think\Response;
use Throwable;

/**
 * 应用异常处理类：统一输出 JSON 信封 {code, msg, data}
 */
class ExceptionHandle extends Handle
{
    protected $ignoreReport = [
        HttpException::class,
        HttpResponseException::class,
        ValidateException::class,
    ];

    public function report(Throwable $exception): void
    {
        parent::report($exception);
    }

    public function render($request, Throwable $e): Response
    {
        // 中间件/控制器主动短路（如 401 未登录）：直接返回携带的响应
        if ($e instanceof HttpResponseException) {
            return $e->getResponse();
        }

        // 业务与验证异常
        if ($e instanceof ValidateException) {
            return json(['code' => 422, 'msg' => $e->getError(), 'data' => null], 422, [
                'Content-Type' => 'application/json; charset=utf-8',
            ]);
        }

        // HTTP 异常（404/405 等）
        if ($e instanceof HttpException) {
            return json([
                'code' => $e->getStatusCode(),
                'msg'  => $e->getStatusCode() == 404 ? '接口不存在' : $e->getMessage(),
                'data' => null,
            ], $e->getStatusCode(), [
                'Content-Type' => 'application/json; charset=utf-8',
            ]);
        }

        // 其他异常：调试模式透出信息，生产隐藏
        $msg = app()->isDebug() ? $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() : '系统繁忙，请稍后重试';
        return json(['code' => 500, 'msg' => $msg, 'data' => null], 500, [
            'Content-Type' => 'application/json; charset=utf-8',
        ]);
    }
}
