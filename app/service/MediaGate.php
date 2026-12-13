<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Env;

/**
 * 材料照片访问网关
 *
 * 客户身份证 / 手持照属于敏感影像，不能让「知道 URL 就能看」。
 * 本网关把 `/storage/photos/...` 转成带签名与有效期的 `/media/photo?...`，
 * 由 Media 控制器校验签名后再输出文件；nginx 层同时禁止直读这两个目录。
 *
 * 设计要点：
 *   - 密钥从 JWT.KEY 派生（独立用途），不新增配置项
 *   - URL 使用查询参数承载 path/exp/sig，避免文件名里的扩展名干扰路由
 *   - 只签名本地 `/storage/` 相对路径；云端完整 URL 原样返回
 *     （云端对象的安全由存储侧私有读控制，见部署说明）
 */
final class MediaGate
{
    /** 受保护的本地目录（相对 public） */
    private const GUARDED_PREFIXES = ['/storage/photos/', '/storage/photos_tmp/'];

    /** 上游取图的有效期：上游可能延迟拉取，给足 30 天 */
    public const TTL_UPSTREAM = 2592000;

    /** 管理端展示 / C 端预览的有效期 */
    public const TTL_VIEW = 7200;

    /** 派生签名密钥 */
    private static function key(): string
    {
        $base = (string) Env::get('jwt.key', '');
        return hash_hmac('sha256', 'media-gate-v1', $base !== '' ? $base : 'fallback');
    }

    /** 是否为需要保护的本地路径 */
    public static function guarded(string $stored): bool
    {
        if ($stored === '' || preg_match('#^https?://#i', $stored)) return false;
        $path = '/' . ltrim($stored, '/');
        foreach (self::GUARDED_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) return true;
        }
        return false;
    }

    /**
     * 把存储路径转成可访问 URL
     *
     * @param string $stored 数据库里存的 /storage/... 或完整 https URL
     * @param int    $ttl    有效期（秒），默认管理端展示用 2 小时
     */
    public static function url(string $stored, int $ttl = self::TTL_VIEW): string
    {
        if ($stored === '') return '';
        // 清理标记（[cleaned]）等非 URL 值原样返回，别拼成域名
        if (!preg_match('#^(/storage/|https?://)#i', $stored)) return $stored;
        if (!self::guarded($stored)) {
            // 非受保护路径（产品图等）或云端 URL：维持原有行为
            return ImageStore::url($stored);
        }
        $path = '/' . ltrim($stored, '/');
        $exp  = time() + max(60, $ttl);
        $sig  = hash_hmac('sha256', $path . '|' . $exp, self::key());
        // 参数名避开 s：nginx rewrite 会用 s=$1 传 pathinfo，同名会被覆盖
        return '/media/photo?p=' . self::b64url($path) . '&e=' . $exp . '&sig=' . $sig;
    }

    /**
     * 批量把订单 photos 里的 file 转成可访问 URL（详情 / 列表 / 预览共用）
     *
     * @param array<string, array<string,mixed>> $photos
     */
    public static function mapPhotos(array $photos, int $ttl = self::TTL_VIEW): array
    {
        foreach ($photos as $key => $p) {
            if (is_array($p) && isset($p['file'])) {
                $photos[$key]['file'] = self::url((string) $p['file'], $ttl);
            }
        }
        return $photos;
    }

    /** 校验签名；通过返回规范化后的相对路径，失败返回 null */
    public static function verify(string $encodedPath, int $exp, string $sig): ?string
    {
        if ($encodedPath === '' || $sig === '') return null;
        if ($exp < time()) return null;

        $path = self::b64urlDecode($encodedPath);
        if ($path === '' || str_contains($path, '..')) return null;
        $path = '/' . ltrim($path, '/');
        if (!self::guarded($path)) return null;

        $expected = hash_hmac('sha256', $path . '|' . $exp, self::key());
        return hash_equals($expected, $sig) ? $path : null;
    }

    private static function b64url(string $v): string
    {
        return rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $v): string
    {
        $s = strtr($v, '-_', '+/');
        $pad = strlen($s) % 4;
        if ($pad) $s .= str_repeat('=', 4 - $pad);
        $out = base64_decode($s, true);
        return is_string($out) ? $out : '';
    }
}
