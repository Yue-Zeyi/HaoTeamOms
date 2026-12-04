<?php
declare(strict_types=1);

namespace app\service\wechat;

use app\service\http\HttpClient;
use app\service\SettingService;
use RuntimeException;
use think\facade\Cache;
use think\facade\Log;

/**
 * 微信 JS-SDK（仅分享卡片）
 *
 * 使用微信生态公众号身份，和支付公众号隔离。
 * 未配置 / 获取失败时由调用方静默降级，不阻塞页面。
 */
final class Jssdk
{
    public const JS_API_LIST = [
        'updateAppMessageShareData',
        'updateTimelineShareData',
    ];

    public static function shareEnabled(): bool
    {
        return Config::shareEnabled();
    }

    /**
     * 生成 wx.config 所需签名
     *
     * @return array{enabled:bool, appId:string, timestamp:int, nonceStr:string, signature:string, jsApiList:array}
     */
    public static function config(string $url, string $requestHost = ''): array
    {
        if (!self::shareEnabled()) {
            return ['enabled' => false];
        }

        $url = self::safeUrl($url, $requestHost);
        $mp = Config::mp();
        $appid = $mp['appid'];
        $secret = $mp['secret'];

        $ticket = self::ticket($appid, $secret);
        $nonce = bin2hex(random_bytes(8));
        $timestamp = time();
        $signature = sha1("jsapi_ticket={$ticket}&noncestr={$nonce}&timestamp={$timestamp}&url={$url}");

        return [
            'enabled'   => true,
            'appId'     => $appid,
            'timestamp' => $timestamp,
            'nonceStr'  => $nonce,
            'signature' => $signature,
            'jsApiList' => self::JS_API_LIST,
        ];
    }

    private static function ticket(string $appid, string $secret): string
    {
        $key = 'wechat:jsapi_ticket:' . $appid;
        $cached = Cache::store('file')->get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $token = self::accessToken($appid, $secret);
        $url = 'https://api.weixin.qq.com/cgi-bin/ticket/getticket?' . http_build_query([
            'access_token' => $token,
            'type'         => 'jsapi',
        ]);
        $res = HttpClient::get($url, 10);
        $data = json_decode((string) ($res['body'] ?? ''), true);
        if (!is_array($data) || (int) ($data['errcode'] ?? -1) !== 0) {
            Log::warning('[wechat jssdk] ticket failed', [
                'errcode' => (int) ($data['errcode'] ?? -1),
                'errmsg'  => (string) ($data['errmsg'] ?? ''),
            ]);
            // access_token 失效时清掉缓存，下一次重新获取
            Cache::store('file')->delete('wechat:access_token:' . $appid);
            throw new RuntimeException('微信 JS-SDK ticket 获取失败');
        }
        $ticket = (string) ($data['ticket'] ?? '');
        if ($ticket === '') {
            throw new RuntimeException('微信 JS-SDK ticket 为空');
        }
        Cache::store('file')->set($key, $ticket, 7000);
        return $ticket;
    }

    private static function accessToken(string $appid, string $secret): string
    {
        $key = 'wechat:access_token:' . $appid;
        $cached = Cache::store('file')->get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $url = 'https://api.weixin.qq.com/cgi-bin/token?' . http_build_query([
            'grant_type' => 'client_credential',
            'appid'      => $appid,
            'secret'     => $secret,
        ]);
        $res = HttpClient::get($url, 10);
        $data = json_decode((string) ($res['body'] ?? ''), true);
        if (!is_array($data) || empty($data['access_token'])) {
            Log::warning('[wechat jssdk] access_token failed', [
                'errcode' => (int) ($data['errcode'] ?? -1),
                'errmsg'  => (string) ($data['errmsg'] ?? ''),
            ]);
            throw new RuntimeException('微信 access_token 获取失败');
        }
        $token = (string) $data['access_token'];
        Cache::store('file')->set($key, $token, 7000);
        return $token;
    }

    /** 只允许本站 /site/ 页面签名，避免签名接口被滥用 */
    private static function safeUrl(string $url, string $requestHost = ''): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])) {
            throw new RuntimeException('分享页面地址不合法');
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('分享页面地址不合法');
        }
        $host = strtolower((string) $parts['host']);
        $siteHost = strtolower((string) parse_url((string) SettingService::get('site_url', ''), PHP_URL_HOST));
        $requestHost = strtolower(trim($requestHost));
        if ($siteHost !== '' && $host !== $siteHost && ($requestHost === '' || $host !== $requestHost)) {
            throw new RuntimeException('分享页面域名不匹配');
        }
        $path = (string) ($parts['path'] ?? '/');
        if (!str_starts_with($path, '/site/')) {
            throw new RuntimeException('分享页面路径不合法');
        }
        $query = !empty($parts['query']) ? '?' . (string) $parts['query'] : '';
        return $scheme . '://' . $host . $path . $query;
    }
}
