<?php
declare(strict_types=1);

namespace app\service\h5;

use think\facade\Env;
use think\Request;

/**
 * C 端店铺入口会话
 *
 * URL 路径里的 shop_code 只是入口标识；接口鉴权与下单归因使用签名 Cookie，
 * 防止直接调用接口或伪造 promo_user。
 */
final class ShopSession
{
    public const COOKIE = 'hz_shop';
    public const TTL = 604800; // 7 天

    /** 生成签名会话，返回 [token, expires_at] */
    public static function issue(string $shopCode, string $channel = ''): array
    {
        $exp = time() + self::TTL;
        $payload = self::b64(json_encode([
            'shop' => strtolower($shopCode),
            'channel' => strtolower($channel),
            'exp' => $exp,
        ], JSON_UNESCAPED_UNICODE));
        $token = $payload . '.' . self::sign($payload);
        return [$token, $exp];
    }

    /** 读取并校验当前请求的店铺会话 */
    public static function read(Request $request): ?array
    {
        $raw = (string) $request->cookie(self::COOKIE, '');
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
        $shop = strtolower(trim((string) ($data['shop'] ?? '')));
        if ($shop === '') {
            return null;
        }
        return [
            'shop' => $shop,
            'channel' => strtolower(trim((string) ($data['channel'] ?? ''))),
            'exp' => (int) $data['exp'],
        ];
    }

    /** 设置 HttpOnly 会话 Cookie */
    public static function attachCookie($response, Request $request, string $token, int $exp): void
    {
        $response->cookie(self::COOKIE, $token, [
            'expire' => max(60, $exp - time()),
            'path' => '/',
            'httponly' => true,
            'secure' => $request->isSsl(),
            'samesite' => 'lax',
        ]);
    }

    private static function sign(string $payload): string
    {
        $base = (string) Env::get('jwt.key', '');
        // 按用途派生密钥，避免与后台 JWT/订单 token 共用同一把 key
        return hash_hmac('sha256', $payload, hash_hmac('sha256', 'shop-session-v1', $base));
    }

    private static function b64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function unb64(string $value): string|false
    {
        $pad = strlen($value) % 4;
        if ($pad) $value .= str_repeat('=', 4 - $pad);
        return base64_decode(strtr($value, '-_', '+/'), true);
    }
}
