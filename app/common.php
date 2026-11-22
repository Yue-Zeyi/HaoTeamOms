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
 */
function json_fail(int $code, string $msg, mixed $data = null): Json
{
    return json(['code' => $code, 'msg' => $msg, 'data' => $data]);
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
