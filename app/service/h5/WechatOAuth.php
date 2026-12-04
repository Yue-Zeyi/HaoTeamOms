<?php
declare(strict_types=1);

namespace app\service\h5;

use app\service\http\HttpClient;
use app\service\SettingService;
use app\service\wechat\Config as WechatConfig;
use RuntimeException;
use think\facade\Cache;
use think\facade\Log;
use think\Request;

/**
 * 公众号网页授权（静默 snsapi_base）
 *
 * purpose=pay 使用支付公众号身份，purpose=mp 使用微信生态身份。
 * 只负责拿 openid，不做 C 端账号、不保存头像昵称。
 */
final class WechatOAuth
{
    private const STATE_PREFIX = 'wxoauth:state:';
    private const STATE_TTL = 600;

    /** @return array{appid:string, secret:string, ready:bool, purpose:string} */
    public static function config(string $purpose = 'pay'): array
    {
        $purpose = $purpose === 'mp' ? 'mp' : 'pay';
        return WechatConfig::identity($purpose);
    }

    /** 发起授权：生成 state 并返回微信授权地址 */
    public static function startUrl(Request $request, string $returnPath, string $purpose = 'pay'): string
    {
        $purpose = $purpose === 'mp' ? 'mp' : 'pay';
        $cfg = self::config($purpose);
        if (!($cfg['oauth_ready'] ?? $cfg['ready'])) {
            throw new RuntimeException($purpose === 'pay' ? '支付公众号网页授权未配置' : '微信配置未完成网页授权');
        }

        $returnPath = self::safeReturn($returnPath);
        $state = bin2hex(random_bytes(16));
        Cache::store('file')->set(self::STATE_PREFIX . $state, [
            'purpose' => $purpose,
            'return'  => $returnPath,
        ], self::STATE_TTL);

        $base = rtrim((string) SettingService::get('site_url', ''), '/');
        if ($base === '') {
            $base = $request->domain();
        }
        $redirect = $base . '/h5/wechat/oauthCallback';

        return 'https://open.weixin.qq.com/connect/oauth2/authorize?' . http_build_query([
            'appid'         => $cfg['appid'],
            'redirect_uri'  => $redirect,
            'response_type' => 'code',
            'scope'         => 'snsapi_base',
            'state'         => $state,
        ], '', '&', PHP_QUERY_RFC3986) . '#wechat_redirect';
    }

    /**
     * 消费 state，返回用途与安全的站内回跳路径
     *
     * @return array{purpose:string, return:string}|null
     */
    public static function consumeState(string $state): ?array
    {
        $state = trim($state);
        if ($state === '' || !preg_match('/^[a-f0-9]{32}$/', $state)) {
            return null;
        }
        $key = self::STATE_PREFIX . $state;
        $data = Cache::store('file')->get($key);
        Cache::store('file')->delete($key);
        if (!is_array($data) || empty($data['return'])) {
            return null;
        }
        return [
            'purpose' => ($data['purpose'] ?? '') === 'mp' ? 'mp' : 'pay',
            'return'  => self::safeReturn((string) $data['return']),
        ];
    }

    /**
     * code 换 openid
     *
     * @return array{openid:string, unionid:string, raw:array}
     */
    public static function exchange(string $code, string $purpose = 'pay'): array
    {
        $purpose = $purpose === 'mp' ? 'mp' : 'pay';
        $cfg = self::config($purpose);
        if (!($cfg['oauth_ready'] ?? $cfg['ready'])) {
            throw new RuntimeException($purpose === 'pay' ? '支付公众号网页授权未配置' : '微信配置未完成网页授权');
        }
        $code = trim($code);
        if ($code === '') {
            throw new RuntimeException('微信授权 code 为空');
        }

        $url = 'https://api.weixin.qq.com/sns/oauth2/access_token?' . http_build_query([
            'appid'      => $cfg['appid'],
            'secret'     => $cfg['secret'],
            'code'       => $code,
            'grant_type' => 'authorization_code',
        ], '', '&', PHP_QUERY_RFC3986);

        $res = HttpClient::get($url, 10);
        $data = json_decode((string) ($res['body'] ?? ''), true);
        if (!is_array($data)) {
            throw new RuntimeException('微信授权返回格式异常');
        }
        if (!empty($data['errcode'])) {
            Log::warning('[wechat oauth] exchange failed', [
                'purpose' => $purpose,
                'errcode' => (int) $data['errcode'],
                'errmsg'  => (string) ($data['errmsg'] ?? ''),
            ]);
            throw new RuntimeException('微信授权失败，请重试');
        }
        $openid = trim((string) ($data['openid'] ?? ''));
        if ($openid === '') {
            throw new RuntimeException('微信授权未返回 openid');
        }
        return [
            'openid'  => $openid,
            'unionid' => trim((string) ($data['unionid'] ?? '')),
            'raw'     => $data,
        ];
    }

    /** 追加查询参数（用于 wx=1 / wx_error=... 回跳） */
    public static function withQuery(string $path, array $query): string
    {
        $parts = parse_url($path);
        $base = (string) ($parts['path'] ?? '/site/');
        $existing = [];
        if (!empty($parts['query'])) {
            parse_str((string) $parts['query'], $existing);
        }
        $merged = array_merge($existing, $query);
        return $base . ($merged !== [] ? '?' . http_build_query($merged) : '');
    }

    /** 只允许站内 /site/ 路径，防止开放重定向 */
    public static function safeReturn(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '/site/';
        }
        $parts = parse_url($path);
        if (!is_array($parts) || isset($parts['host']) || isset($parts['scheme'])) {
            return '/site/';
        }
        $p = (string) ($parts['path'] ?? '');
        if (!str_starts_with($p, '/site/') || str_contains($p, "\n") || str_contains($p, "\r")) {
            return '/site/';
        }
        $query = !empty($parts['query']) ? '?' . (string) $parts['query'] : '';
        return $p . $query;
    }
}
