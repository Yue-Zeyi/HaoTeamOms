<?php
declare(strict_types=1);

namespace app\service\http;

/**
 * 轻量 HTTP 客户端（cURL 封装）
 * 只服务渠道适配器的出站请求：JSON POST + 超时控制 + 耗时统计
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
        $ch = curl_init($url);
        if ($ch === false) {
            throw new ChannelHttpException('curl init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($data, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);

        // CA 证书（.env http.cainfo，未配置时走系统默认）
        $caInfo = (string) \think\facade\Env::get('http.cainfo', '');
        if ($caInfo !== '' && is_file($caInfo)) {
            curl_setopt($ch, CURLOPT_CAINFO, $caInfo);
        }

        $start  = microtime(true);
        $body   = curl_exec($ch);
        $costMs = (int) round((microtime(true) - $start) * 1000);

        if ($body === false) {
            $error  = curl_error($ch);
            $errno  = curl_errno($ch);
            curl_close($ch);
            throw new ChannelHttpException("HTTP请求失败: {$error} (#{$errno})", $costMs);
        }
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['http_code' => $httpCode, 'body' => (string) $body, 'cost_ms' => $costMs];
    }
}
