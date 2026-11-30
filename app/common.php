<?php
// 应用公共文件：统一 JSON 响应信封 {code, msg, data}，code=0 表示成功

use think\Response\Json;

/**
 * 成功响应
 */
function json_ok(mixed $data = null, string $msg = 'ok'): Json
{
    return json(['code' => 0, 'msg' => $msg, 'data' => $data]);
}

/**
 * 失败响应
 *
 * HTTP 状态码与业务 code 分离：
 * - 401/403/404/422/428/429/5xx 使用对应 HTTP 状态，便于监控、代理和调用方识别；
 * - 其它业务错误（如登录失败 1001）统一 400；
 * - Body 仍保留 {code,msg,data}，保持前后端兼容。
 */
function json_fail(int $code, string $msg, mixed $data = null): Json
{
    $httpStatus = in_array($code, [400, 401, 403, 404, 405, 409, 410, 422, 423, 428, 429, 500, 502, 503], true)
        ? $code
        : (($code >= 500 && $code < 600) ? $code : 400);

    // TP 的 Response::send() 只有在 header 非空时才发送状态码，这里显式带上 Content-Type
    return json(['code' => $code, 'msg' => $msg, 'data' => $data], $httpStatus, [
        'Content-Type' => 'application/json; charset=utf-8',
    ]);
}

/**
 * 身份证号打码（日志与展示用）
 */
function mask_idcard(string $idcard): string
{
    $len = mb_strlen($idcard);
    if ($len < 8) {
        return str_repeat('*', $len);
    }
    return mb_substr($idcard, 0, 4) . str_repeat('*', $len - 8) . mb_substr($idcard, -4);
}

/**
 * 手机号打码
 */
function mask_phone(string $phone): string
{
    return strlen($phone) == 11 ? substr($phone, 0, 3) . '****' . substr($phone, -4) : $phone;
}
