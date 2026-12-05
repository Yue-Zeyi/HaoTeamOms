<?php
declare(strict_types=1);

namespace app\service\h5;

use think\facade\Env;
use think\Request;

/**
 * 微信网页授权会话（openid）
 *
 * 支付与微信生态可能使用不同公众号，Cookie 按用途隔离：
 *   hz_wx_auth_pay  支付公众号 openid
 *   hz_wx_auth_mp   微信生态公众号 openid
 *
 * 不创建 C 端账号；openid 不进入 URL / localStorage。
 */
final class WechatSession
{
    public const TTL = 604800; // 7 天

    private static function cookieName(string $purpose): string
    {
        return 'hz_wx_auth_' . ($purpose === 'mp' ? 'mp' : 'pay');
    }

    /** 生成签名会话，返回 [token, expires_at] */
    public static function issue(string $purpose, string $appid, string $openid, string $unionid = ''): array
    {
        $exp = time() + self::TTL;
        $payload = self::b64(json_encode([
            'purpose' => $purpose === 'mp' ? 'mp' : 'pay',
            'appid'   => $appid,
            'openid'  => $openid,
            'unionid' => $unionid,
            'exp'     => $exp,
        ], JSON_UNESCAPED_UNICODE));
        return [$payload . '.' . self::sign($payload), $exp];
    }

    /** 读取并校验当前请求的微信授权会话 */
    public static function read(Request $request, string $purpose = 'pay'): ?array
    {
        $purpose = $purpose === 'mp' ? 'mp' : 'pay';
        $raw = (string) $request->cookie(self::cookieName($purpose), '');
        if ($raw === '' || !str_contains($raw, '.')) {
            return null;
        }
        [$payload, $sig] = explode('.', $raw, 2);
        if (!hash_equals(self::sign($payload), $sig)) {
            return null;
        }
        $json = self::unb64($payload);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || (int) ($data['exp'] ?? 0) < time()) {
            return null;
        }
        $appid = trim((string) ($data['appid'] ?? ''));
        $openid = trim((string) ($data['openid'] ?? ''));
        if ($appid === '' || $openid === '') {
            return null;
        }
        return [
            'purpose' => $purpose,
            'appid'   => $appid,
            'openid'  => $openid,
            'unionid' => trim((string) ($data['unionid'] ?? '')),
            'exp'     => (int) $data['exp'],
        ];
    }

    /** 当前请求是否持有指定公众号的 openid */
    public static function openid(Request $request, string $purpose, string $appid): string
    {
        $session = self::read($request, $purpose);
        if ($session === null || $session['appid'] !== $appid) {
            return '';
        }
        return $session['openid'];
    }

    public static function attachCookie($response, Request $request, string $purpose, string $token, int $exp): void
    {
        $response->cookie(self::cookieName($purpose), $token, [
            'expire'   => max(60, $exp - time()),
            'path'     => '/',
            'httponly' => true,
            'secure'   => $request->isSsl(),
            'samesite' => 'lax',
        ]);
    }

    private static function sign(string $payload): string
    {
        $base = (string) Env::get('jwt.key', '');
        return hash_hmac('sha256', $payload, hash_hmac('sha256', 'wechat-session-v1', $base));
    }

    private static function b64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function unb64(string $value): string|false
    {
        $pad = strlen($value) % 4;
        if ($pad) {
            $value .= str_repeat('=', 4 - $pad);
        }
        return base64_decode(strtr($value, '-_', '+/'), true);
    }
}
