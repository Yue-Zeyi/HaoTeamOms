<?php
declare(strict_types=1);

namespace app\service\address;

use app\service\http\HttpFactory;
use RuntimeException;
use think\facade\Cache;

/**
 * 百度 NLP 地址识别。
 *
 * POST https://aip.baidubce.com/rpc/2.0/nlp/v1/address?access_token=...
 * body: {"text":"..."}，UTF-8，text <= 1000 字节。
 * 凭证只需要 API Key + Secret Key，不需要 AppID。
 */
final class Baidu
{
    private const TOKEN_URL = 'https://aip.baidubce.com/oauth/2.0/token';
    private const ADDRESS_URL = 'https://aip.baidubce.com/rpc/2.0/nlp/v1/address';

    /**
     * @return array{province:string,city:string,county:string,town:string,detail:string,person:string,phonenum:string,province_code:string,city_code:string,county_code:string}
     */
    public static function parse(string $text, ?array $cfg = null): array
    {
        $cfg = $cfg ?? Config::get();
        if (!Config::ready()) {
            throw new RuntimeException('地址识别未配置');
        }
        $text = trim($text);
        if ($text === '') {
            throw new RuntimeException('地址文本为空');
        }
        if (strlen($text) > 1000) {
            throw new RuntimeException('地址文本超过 1000 字节');
        }
        self::consumeQuota((int) $cfg['daily_limit']);

        $token = self::token($cfg);
        $data = self::request($text, $token, (int) $cfg['timeout']);
        $code = (int) ($data['error_code'] ?? 0);
        if (in_array($code, [110, 111], true)) {
            // access_token 失效，强刷一次
            $token = self::token($cfg, true);
            $data = self::request($text, $token, (int) $cfg['timeout']);
            $code = (int) ($data['error_code'] ?? 0);
        }
        if ($code !== 0) {
            $msg = (string) ($data['error_msg'] ?? '未知错误');
            throw new RuntimeException('百度地址识别失败：' . mb_substr($msg, 0, 100));
        }

        return [
            'province' => trim((string) ($data['province'] ?? '')),
            'city' => trim((string) ($data['city'] ?? '')),
            'county' => trim((string) ($data['county'] ?? '')),
            'town' => trim((string) ($data['town'] ?? '')),
            'detail' => trim((string) ($data['detail'] ?? '')),
            'person' => trim((string) ($data['person'] ?? '')),
            'phonenum' => trim((string) ($data['phonenum'] ?? '')),
            'province_code' => trim((string) ($data['province_code'] ?? '')),
            'city_code' => trim((string) ($data['city_code'] ?? '')),
            'county_code' => trim((string) ($data['county_code'] ?? '')),
        ];
    }

    /** 今日已用次数（后台测试展示） */
    public static function usedToday(): int
    {
        return (int) Cache::store('file')->get(self::quotaKey(), 0);
    }

    private static function request(string $text, string $token, int $timeout): array
    {
        $url = self::ADDRESS_URL . '?access_token=' . urlencode($token);
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout' => max(2, min(15, $timeout)),
                'json' => ['text' => $text],
                'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            ]);
        } catch (\Throwable $e) {
            throw new RuntimeException('百度地址识别请求失败：' . $e->getMessage());
        }
        $body = json_decode((string) $resp->getBody(), true);
        if (!is_array($body)) {
            throw new RuntimeException('百度地址识别返回异常（HTTP ' . $resp->getStatusCode() . '）');
        }
        return $body;
    }

    private static function token(array $cfg, bool $force = false): string
    {
        $cache = Cache::store('file');
        $key = 'baidu:nlp:token:' . md5((string) $cfg['baidu_api_key'] . '|' . (string) $cfg['baidu_secret_key']);
        if (!$force) {
            $cached = $cache->get($key);
            if (is_array($cached) && !empty($cached['token']) && (int) ($cached['expire'] ?? 0) > time() + 60) {
                return (string) $cached['token'];
            }
        }

        try {
            $resp = HttpFactory::client()->post(self::TOKEN_URL, [
                'timeout' => 8,
                'query' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => (string) $cfg['baidu_api_key'],
                    'client_secret' => (string) $cfg['baidu_secret_key'],
                ],
                'headers' => ['Accept' => 'application/json'],
            ]);
        } catch (\Throwable $e) {
            throw new RuntimeException('百度 access_token 获取失败：' . $e->getMessage());
        }
        $body = json_decode((string) $resp->getBody(), true);
        $token = is_array($body) ? (string) ($body['access_token'] ?? '') : '';
        if ($token === '') {
            $msg = is_array($body) ? (string) ($body['error_description'] ?? $body['error'] ?? '') : '';
            throw new RuntimeException('百度 access_token 获取失败' . ($msg !== '' ? '：' . mb_substr($msg, 0, 100) : ''));
        }
        $expire = time() + max(300, (int) ($body['expires_in'] ?? 2592000));
        $cache->set($key, ['token' => $token, 'expire' => $expire], max(300, $expire - time()));
        return $token;
    }

    private static function consumeQuota(int $limit): void
    {
        if ($limit <= 0) {
            return;
        }
        $cache = Cache::store('file');
        $key = self::quotaKey();
        $n = (int) $cache->get($key, 0);
        if ($n >= $limit) {
            throw new RuntimeException('今日地址识别额度已用完，请手动填写地址');
        }
        $cache->set($key, $n + 1, 86400);
    }

    private static function quotaKey(): string
    {
        return 'baidu:nlp:quota:' . date('Ymd');
    }
}
