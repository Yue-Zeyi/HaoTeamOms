<?php
declare(strict_types=1);

namespace app\service\customer;

use think\facade\Env;
use think\Request;

/**
 * C 端客户会话（专属链接进入后建立）
 *
 * 只存 customer_id / admin_id / shop，不存任何敏感资料。
 * 下单时服务端从 Cookie 读取客户身份，前端无法通过 body 伪造。
 */
final class CustomerSession
{
    public const COOKIE = 'hz_customer';
    public const TTL = 604800; // 7 天

    /** @return array{0:string,1:int} */
    public static function issue(int $customerId, int $adminId, string $shopCode): array
    {
        $exp = time() + self::TTL;
        $payload = self::b64(json_encode([
            'cid'   => $customerId,
            'aid'   => $adminId,
            'shop'  => strtolower($shopCode),
            'exp'   => $exp,
        ], JSON_UNESCAPED_UNICODE));
        return [$payload . '.' . self::sign($payload), $exp];
    }

    /** @return array{customer_id:int,admin_id:int,shop:string}|null */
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
        $cid = (int) ($data['cid'] ?? 0);
        $aid = (int) ($data['aid'] ?? 0);
        if ($cid <= 0) {
            return null;
        }
        return [
            'customer_id' => $cid,
            'admin_id'    => $aid,
            'shop'        => strtolower(trim((string) ($data['shop'] ?? ''))),
        ];
    }

    public static function attachCookie($response, Request $request, string $token, int $exp): void
    {
        $response->cookie(self::COOKIE, $token, [
            'expire'   => max(60, $exp - time()),
            'path'     => '/',
            'httponly' => true,
            'secure'   => $request->isSsl(),
            'samesite' => 'lax',
        ]);
    }

    /** 进入其他店铺时清掉旧客户身份，避免跨店归因 */
    public static function clearCookie($response, Request $request): void
    {
        $response->cookie(self::COOKIE, '', [
            'expire'   => -1,
            'path'     => '/',
            'httponly' => true,
            'secure'   => $request->isSsl(),
            'samesite' => 'lax',
        ]);
    }

    private static function sign(string $payload): string
    {
        $base = (string) Env::get('jwt.key', '');
        return hash_hmac('sha256', $payload, hash_hmac('sha256', 'customer-session-v1', $base));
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
