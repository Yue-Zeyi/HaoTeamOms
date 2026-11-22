<?php
declare(strict_types=1);

namespace app\service\captcha;

use think\facade\Cache;

/**
 * 验证通过票据（一次性消费）
 *
 * 为什么要这一层：
 *   PoW / 滑块求解是有成本的，如果登录接口和「发短信」接口各自要求前端求解一次，
 *   用户在一次会话里会被反复要求验证。
 *   所以前端先调 /captcha/verify 拿到 token（5 分钟、一次性），
 *   业务接口只消费 token，不再重复求解。
 */
final class Ticket
{
    private const TTL = 300;

    public static function issue(): string
    {
        $token = bin2hex(random_bytes(20));
        Cache::store('file')->set(self::key($token), 1, self::TTL);
        return $token;
    }

    /** 消费：成功返回 true，且立即失效（防重放） */
    public static function consume(string $token): bool
    {
        if ($token === '' || !preg_match('/^[a-f0-9]{40}$/', $token)) {
            return false;
        }
        $key = self::key($token);
        if (!Cache::store('file')->get($key)) {
            return false;
        }
        Cache::store('file')->delete($key);
        return true;
    }

    private static function key(string $token): string
    {
        return 'captcha_ok:' . $token;
    }
}
