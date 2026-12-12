<?php
declare(strict_types=1);

namespace app\service;

use Firebase\JWT\JWT;
use think\facade\Env;

/**
 * 管理端 JWT 签发
 *
 * 账号密码登录与企业微信 OAuth 登录共用同一套 payload，
 * 避免两处签发逻辑不一致（token_version / exp 是鉴权中间件依赖的字段）。
 */
final class AdminToken
{
    /**
     * @param array $admin 至少含 id/username/name/is_super/token_version
     * @return array{token:string,id:int,name:string,username:string,is_super:bool,permissions:array,remember:bool,expires_in:int,expires_at:string,login_via:string}
     */
    public static function issue(array $admin, bool $remember = false, string $via = 'password'): array
    {
        $ttlInfo = AuthPolicy::ttlFor($remember);
        $ttl = (int) $ttlInfo['seconds'];
        $now = time();

        $token = JWT::encode([
            'sub'      => (int) $admin['id'],
            'username' => (string) $admin['username'],
            'tv'       => (int) ($admin['token_version'] ?? 0),
            'rm'       => $ttlInfo['remember'] ? 1 : 0,
            'iat'      => $now,
            'exp'      => $now + $ttl,
        ], (string) Env::get('jwt.key', ''), 'HS256');

        return [
            'token'       => $token,
            'id'          => (int) $admin['id'],
            'name'        => (string) ($admin['name'] ?? $admin['username']),
            'username'    => (string) $admin['username'],
            'is_super'    => (int) ($admin['is_super'] ?? 0) === 1,
            'permissions' => Rbac::of((int) $admin['id']),
            'remember'    => (bool) $ttlInfo['remember'],
            'expires_in'  => $ttl,
            'expires_at'  => date('Y-m-d H:i:s', $now + $ttl),
            'login_via'   => $via,
        ];
    }
}
