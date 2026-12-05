<?php
declare(strict_types=1);

namespace app\service\http;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;

/**
 * 轻量 HTTP 客户端（Guzzle 封装）
 *
 * 服务渠道适配器的出站请求：JSON POST + 超时控制 + 耗时统计。
 *
 * v2：底层从手写 cURL 换成 Guzzle，但**方法签名与返回结构完全不变**，
 *     所有调用方（5 个渠道适配器）无需任何改动。
 *     换成 Guzzle 的收益：连接复用、统一 CA/超时、后续可挂日志中间件。
 */
class HttpClient
{
    /**
     * POST JSON
     *
     * @return array{http_code: int, body: string, cost_ms: int}
     * @throws ChannelHttpException 网络层失败（连接超时/DNS 等）
     */
    public static function postJson(string $url, array $data, int $timeout = 15): array
    {
        self::guardUrl($url);
        $start = microtime(true);
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout' => $timeout,
                'json'    => $data,
                'headers' => ['Accept' => 'application/json'],
                // json 选项会自动设置 Content-Type: application/json
            ]);
        } catch (ConnectException $e) {
            $cost = (int) round((microtime(true) - $start) * 1000);
            throw new ChannelHttpException('HTTP请求失败: ' . $e->getMessage(), $cost);
        } catch (GuzzleException $e) {
            $cost = (int) round((microtime(true) - $start) * 1000);
            throw new ChannelHttpException('HTTP请求失败: ' . $e->getMessage(), $cost);
        }

        $costMs = (int) round((microtime(true) - $start) * 1000);

        return [
            'http_code' => $resp->getStatusCode(),
            'body'      => (string) $resp->getBody(),
            'cost_ms'   => $costMs,
        ];
    }

    /**
     * POST multipart（文件上传）
     *
     * 供「上游要求传文件」的适配器使用（如极团 pushorder）。
     * $multipart 为 Guzzle 原生 multipart 数组。
     *
     * @param array<int, array<string, mixed>> $multipart
     * @return array{http_code: int, body: string, cost_ms: int}
     * @throws ChannelHttpException
     */
    public static function postMultipart(string $url, array $multipart, int $timeout = 30): array
    {
        self::guardUrl($url);
        $start = microtime(true);
        try {
            $resp = HttpFactory::client()->post($url, [
                // 上传文件可能较大，超时放宽（默认 30s）
                'timeout'   => $timeout,
                'multipart' => $multipart,
            ]);
        } catch (GuzzleException $e) {
            $cost = (int) round((microtime(true) - $start) * 1000);
            throw new ChannelHttpException('HTTP上传失败: ' . $e->getMessage(), $cost);
        }

        return [
            'http_code' => $resp->getStatusCode(),
            'body'      => (string) $resp->getBody(),
            'cost_ms'   => (int) round((microtime(true) - $start) * 1000),
        ];
    }

    /**
     * POST form-urlencoded
     *
     * 部分上游要求表单编码（如极团 getlist/gethao/query）。
     */
    public static function postForm(string $url, array $data, int $timeout = 15): array
    {
        self::guardUrl($url);
        $start = microtime(true);
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout' => $timeout,
                'form_params' => $data,
            ]);
        } catch (GuzzleException $e) {
            $cost = (int) round((microtime(true) - $start) * 1000);
            throw new ChannelHttpException('HTTP请求失败: ' . $e->getMessage(), $cost);
        }

        return [
            'http_code' => $resp->getStatusCode(),
            'body'      => (string) $resp->getBody(),
            'cost_ms'   => (int) round((microtime(true) - $start) * 1000),
        ];
    }

    /**
     * GET 下载（图片等二进制）
     *
     * @return array{http_code: int, body: string, content_type: string, cost_ms: int}
     * @throws ChannelHttpException
     */
    public static function get(string $url, int $timeout = 15): array
    {
        self::guardUrl($url);
        $start = microtime(true);
        try {
            $resp = HttpFactory::client()->get($url, ['timeout' => $timeout]);
        } catch (GuzzleException $e) {
            $cost = (int) round((microtime(true) - $start) * 1000);
            throw new ChannelHttpException('HTTP下载失败: ' . $e->getMessage(), $cost);
        }

        return [
            'http_code'    => $resp->getStatusCode(),
            'body'         => (string) $resp->getBody(),
            'content_type' => $resp->getHeaderLine('Content-Type'),
            'cost_ms'      => (int) round((microtime(true) - $start) * 1000),
        ];
    }

    /** 统一 SSRF 防护：内网/回环地址直接拒绝 */
    private static function guardUrl(string $url): void
    {
        try {
            UrlGuard::assert($url);
        } catch (\InvalidArgumentException $e) {
            throw new ChannelHttpException($e->getMessage());
        }
    }
}
