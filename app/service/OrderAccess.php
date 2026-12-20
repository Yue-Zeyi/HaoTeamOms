<?php
declare(strict_types=1);

namespace app\service;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;
use think\facade\Env;

/**
 * C 端订单访问凭证
 *
 * 背景：订单号是「日期 + 当日序号」，短且可枚举；支付/进度接口如果只认
 * order_no，任何人都能猜到别人的订单金额与状态。这里统一签发短时令牌：
 *
 *   - query_token：手机号短信验证后签发，默认 30 天（后台可配）
 *     前端存 localStorage，同一手机号再次查单不再需要验证码
 *   - order_token：绑定单个订单，默认 2 小时
 *     下单返回 / 查单后换取，用于支付接口，避免直接暴露 order_no
 *
 * 令牌使用 HS256 签名，密钥复用 .env 的 JWT.KEY；数据库中不落任何 token。
 */
class OrderAccess
{
    public const SCOPE_QUERY = 'order_query';
    public const SCOPE_ORDER = 'order_access';

    /** 订单令牌有效期（秒） */
    public const ORDER_TOKEN_TTL = 7200;

    /** 查单配置默认值：ApiZes 可用时默认开启，避免新装站点无法查单 */
    public static function queryConfig(): array
    {
        $raw = SettingService::get('order_query_config', null);
        $cfg = is_array($raw) ? $raw : [];
        $smsAvailable = self::smsAvailable();
        $enabled = array_key_exists('enabled', $cfg) ? (bool) $cfg['enabled'] : $smsAvailable;
        // 短信通道不可用时不能强制验证（否则客户既收不到码也查不了单），
        // 自动降级为手机号直接查单，前端按 sms_available=false 隐藏验证码输入。
        if (!$smsAvailable) {
            $enabled = false;
        }
        $days = (int) ($cfg['token_days'] ?? 30);
        if ($days < 1 || $days > 365) {
            $days = 30;
        }
        return [
            'enabled'     => $enabled,
            'token_days'  => $days,
            'sms_available' => $smsAvailable,
        ];
    }

    /** ApiZes 短信通道是否可用 */
    public static function smsAvailable(): bool
    {
        $cfg = (array) SettingService::get('apizes_config', []);
        return !empty($cfg['enabled'])
            && trim((string) ($cfg['base_url'] ?? '')) !== ''
            && trim((string) ($cfg['uid'] ?? '')) !== ''
            && trim((string) ($cfg['secret_key'] ?? '')) !== '';
    }

    /** 支付窗口（分钟），后台未配置时回退 15 分钟 */
    public static function payTimeoutMinutes(): int
    {
        $cfg = SettingService::payConfig();
        $n = (int) ($cfg['order_timeout_minutes'] ?? 15);
        return $n >= 1 && $n <= 1440 ? $n : 15;
    }

    /** 订单支付截止时间戳 */
    public static function payDeadline(array $order): int
    {
        $created = strtotime((string) ($order['created_at'] ?? ''));
        if (!$created) {
            $created = time();
        }
        return $created + self::payTimeoutMinutes() * 60;
    }

    /** 是否已超过支付窗口（只用于「发起支付」，已发生的回调仍应入账） */
    public static function isPayExpired(array $order): bool
    {
        if ((int) ($order['pay_status'] ?? 0) !== 0) {
            return false;
        }
        if ((float) ($order['pay_amount'] ?? 0) <= 0) {
            return false;
        }
        return time() > self::payDeadline($order);
    }

    // ------------------------------------------------------------------
    // 签发
    // ------------------------------------------------------------------

    /**
     * 签发手机号查单凭证
     * @return array{token:string, expires_at:string, expires_in:int}
     */
    public static function issueQueryToken(string $phone): array
    {
        $phone = self::normalizePhone($phone);
        if ($phone === '') {
            throw new \RuntimeException('手机号格式不正确');
        }
        $cfg = self::queryConfig();
        $ttl = $cfg['token_days'] * 86400;
        $token = self::encode([
            'scope' => self::SCOPE_QUERY,
            'phone' => self::phoneHash($phone),
        ], $ttl);
        return [
            'token'      => $token,
            'expires_at' => date('Y-m-d H:i:s', time() + $ttl),
            'expires_in' => $ttl,
        ];
    }

    /**
     * 签发单订单访问凭证
     * @return array{token:string, expires_at:string, expires_in:int}
     */
    public static function issueOrderToken(string $orderNo, string $phone): array
    {
        $orderNo = trim($orderNo);
        if ($orderNo === '') {
            throw new \RuntimeException('订单号不能为空');
        }
        $token = self::encode([
            'scope'    => self::SCOPE_ORDER,
            'order_no' => $orderNo,
            'phone'    => self::phoneHash(self::normalizePhone($phone)),
        ], self::ORDER_TOKEN_TTL);
        return [
            'token'      => $token,
            'expires_at' => date('Y-m-d H:i:s', time() + self::ORDER_TOKEN_TTL),
            'expires_in' => self::ORDER_TOKEN_TTL,
        ];
    }

    // ------------------------------------------------------------------
    // 校验
    // ------------------------------------------------------------------

    /** 校验手机号查单凭证；phone 必传，防止拿别人 token 换手机号 */
    public static function verifyQueryToken(string $token, string $phone): bool
    {
        $payload = self::decode($token);
        if ($payload === null || ($payload['scope'] ?? '') !== self::SCOPE_QUERY) {
            return false;
        }
        $phone = self::normalizePhone($phone);
        if ($phone === '') {
            return false;
        }
        return hash_equals((string) ($payload['phone'] ?? ''), self::phoneHash($phone));
    }

    /** 校验单订单访问凭证 */
    public static function verifyOrderToken(string $token, string $orderNo): bool
    {
        $payload = self::decode($token);
        if ($payload === null || ($payload['scope'] ?? '') !== self::SCOPE_ORDER) {
            return false;
        }
        return hash_equals((string) ($payload['order_no'] ?? ''), trim($orderNo));
    }

    /** 解析令牌（仅用于需要读取过期时间的场景） */
    public static function payload(string $token): ?array
    {
        return self::decode($token);
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    private static function encode(array $payload, int $ttl): string
    {
        $now = time();
        $payload += [
            'iss' => 'haoteam-oms',
            'iat' => $now,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(8)),
        ];
        return JWT::encode($payload, self::key(), 'HS256');
    }

    private static function decode(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        try {
            $decoded = JWT::decode($token, new Key(self::key(), 'HS256'));
            return (array) $decoded;
        } catch (Throwable) {
            return null;
        }
    }

    private static function key(): string
    {
        $key = (string) Env::get('jwt.key', '');
        if ($key === '') {
            throw new \RuntimeException('JWT 密钥未配置，无法签发订单凭证');
        }
        return hash_hmac('sha256', 'order-access-v1', $key);
    }

    private static function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/\D/', '', $phone) ?? '';
        return preg_match('/^1[3-9]\d{9}$/', $phone) ? $phone : '';
    }

    private static function phoneHash(string $phone): string
    {
        return hash_hmac('sha256', $phone, self::key());
    }
}
