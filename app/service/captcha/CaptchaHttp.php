<?php
declare(strict_types=1);

namespace app\service\captcha;

use app\service\http\HttpFactory;
use GuzzleHttp\Exception\GuzzleException;

/**
 * HTTP 小工具（验证码适配器专用）
 *
 * 不复用渠道的 HttpClient，因为那边只支持 JSON POST，
 * 而极验/阿里云/腾讯云的校验接口要 form-urlencoded / GET / OpenAPI 签名，
 * 混用会把渠道适配器的职责搞乱。
 *
 * v2：底层换 Guzzle，对外方法签名与返回结构不变，三个适配器零改动。
 */
final class CaptchaHttp
{
    /** POST form-urlencoded，返回 [httpCode, bodyString] */
    public static function postForm(string $url, array $data, int $timeout = 8): array
    {
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout'     => $timeout,
                'form_params' => $data,
            ]);
            return [$resp->getStatusCode(), (string) $resp->getBody()];
        } catch (GuzzleException) {
            // 适配器按「httpCode=0」判定为网络异常并走容灾放行
            return [0, ''];
        }
    }

    /** GET，返回 [httpCode, bodyString] */
    public static function get(string $url, int $timeout = 8): array
    {
        try {
            $resp = HttpFactory::client()->get($url, ['timeout' => $timeout]);
            return [$resp->getStatusCode(), (string) $resp->getBody()];
        } catch (GuzzleException) {
            return [0, ''];
        }
    }

    /** 解析 JSON，失败返回空数组 */
    public static function json(?string $body): array
    {
        if ($body === null || $body === '') return [];
        $data = json_decode($body, true);
        return is_array($data) ? $data : [];
    }
}
