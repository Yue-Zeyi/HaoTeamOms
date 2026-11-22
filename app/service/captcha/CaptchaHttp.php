<?php
declare(strict_types=1);

namespace app\service\captcha;

use think\facade\Env;

/**
 * HTTP 小工具（验证码适配器专用）
 *
 * 不复用渠道的 HttpClient，因为那边只支持 JSON POST，
 * 而极验/阿里云/腾讯云的校验接口要 form-urlencoded / GET / OpenAPI 签名，
 * 混用会把渠道适配器的职责搞乱。
 */
final class CaptchaHttp
{
    /** POST form-urlencoded，返回 [httpCode, bodyString] */
    public static function postForm(string $url, array $data, int $timeout = 8): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return [0, ''];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($data),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        self::applyCa($ch);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, $body === false ? '' : (string) $body];
    }

    /** GET，返回 [httpCode, bodyString] */
    public static function get(string $url, int $timeout = 8): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return [0, ''];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        self::applyCa($ch);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, $body === false ? '' : (string) $body];
    }

    /** 项目约定：CA 证书来自 .env http.cainfo，未配置时走系统默认 */
    private static function applyCa($ch): void
    {
        $ca = (string) Env::get('http.cainfo', '');
        if ($ca !== '' && is_file($ca)) {
            curl_setopt($ch, CURLOPT_CAINFO, $ca);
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
