<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Env;

/**
 * 管理端登录会话策略
 *
 * settings.auth_config 可后台配置：
 *   session_ttl_hours  普通登录有效期（小时）
 *   remember_enabled   是否允许「N 天免登录」
 *   remember_days      免登录天数
 *   remember_default   登录页是否默认勾选免登录
 */
final class AuthPolicy
{
    public const KEY = 'auth_config';

    public static function defaults(): array
    {
        return [
            'session_ttl_hours' => 24,
            'remember_enabled'  => true,
            'remember_days'     => 7,
            'remember_default'  => false,
        ];
    }

    public static function get(): array
    {
        $raw = SettingService::get(self::KEY, []);
        $cfg = array_replace(self::defaults(), is_array($raw) ? $raw : []);

        $cfg['session_ttl_hours'] = self::clampInt($cfg['session_ttl_hours'], 1, 720, 24);
        $cfg['remember_days'] = self::clampInt($cfg['remember_days'], 1, 30, 7);
        $cfg['remember_enabled'] = (bool) $cfg['remember_enabled'];
        $cfg['remember_default'] = (bool) $cfg['remember_default'];
        return $cfg;
    }

    /** 登录页公开策略（不含任何敏感信息） */
    public static function publicConfig(): array
    {
        $cfg = self::get();
        return [
            'session_ttl_hours' => $cfg['session_ttl_hours'],
            'remember_enabled'  => $cfg['remember_enabled'],
            'remember_days'     => $cfg['remember_days'],
            'remember_default'  => $cfg['remember_default'],
        ];
    }

    /**
     * 计算本次登录的 Token TTL
     *
     * @return array{seconds:int, remember:bool}
     */
    public static function ttlFor(bool $remember): array
    {
        $cfg = self::get();
        $remember = $remember && $cfg['remember_enabled'];
        $seconds = $remember
            ? (int) $cfg['remember_days'] * 86400
            : (int) $cfg['session_ttl_hours'] * 3600;

        // 配置异常时回退到 .env，避免把所有人锁在门外或签发超长 Token
        if ($seconds <= 0) {
            $seconds = max(60, (int) Env::get('jwt.ttl', 86400));
        }
        return ['seconds' => $seconds, 'remember' => $remember];
    }

    private static function clampInt(mixed $value, int $min, int $max, int $fallback): int
    {
        $n = (int) $value;
        if ($n < $min || $n > $max) {
            return $fallback;
        }
        return $n;
    }
}
