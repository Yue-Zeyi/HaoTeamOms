<?php
declare(strict_types=1);

namespace app\service;

use app\service\apizes\ApiZesClient;
use RuntimeException;
use think\facade\Db;

/**
 * 系统配置读取（settings 表 + 缓存）
 * 后台可改，改完即生效
 */
class SettingService
{
    /** 进程内缓存 */
    private static array $cache = [];

    /** 读取单个配置（JSON 自动解码） */
    public static function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }
        $raw = Db::name('settings')->where('s_key', $key)->value('s_value');
        if ($raw === null || $raw === '') {
            return self::$cache[$key] = $default;
        }
        $decoded = json_decode((string) $raw, true);
        $value = ($decoded === null && $raw !== 'null') ? $raw : $decoded;
        if ($key === 'site_url' && is_string($value)) {
            $value = self::siteRoot($value);
        }
        return self::$cache[$key] = $value;
    }

    /**
     * 站点根地址：兼容 site_url 被配置成 C 端入口 .../site 的情况。
     * 后台 /manage、回调 /callback、H5 路由 /site 都基于站点根拼接。
     */
    public static function siteRoot(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $root = preg_replace('#/site$#i', '', $url);
        return rtrim($root !== null && $root !== '' ? $root : $url, '/');
    }

    /** 保存配置（JSON 编码） */
    public static function set(string $key, mixed $value): void
    {
        Db::name('settings')->replace(true)->insert([
            's_key'   => $key,
            's_value' => json_encode($value, JSON_UNESCAPED_UNICODE),
        ]);
        self::$cache[$key] = $value;
    }

    /** 清除进程缓存（测试用） */
    public static function flush(): void
    {
        self::$cache = [];
    }

    /**
     * 构建 ApiZes 客户端（未配置 / 未启用时抛异常）
     * @throws RuntimeException
     */
    /**
     * @param string $scene    调用场景：verify（C端验证）/ order_query（订单页）/ setting_test（后台测试）
     * @param int    $orderId  关联订单 ID
     * @param string $operator 操作人
     */
    public static function apiZes(string $scene = '', int $orderId = 0, string $operator = ''): ApiZesClient
    {
        $cfg = self::get('apizes_config', []);
        if (empty($cfg['enabled'])) {
            throw new RuntimeException('ApiZes 接口未启用，请在「系统设置」中配置');
        }
        if (empty($cfg['base_url']) || empty($cfg['uid']) || empty($cfg['secret_key'])) {
            throw new RuntimeException('ApiZes 配置不完整（需 base_url / uid / secret_key）');
        }
        return new ApiZesClient(
            (string) $cfg['base_url'],
            (string) $cfg['uid'],
            (string) $cfg['secret_key'],
            $scene,
            $orderId,
            $operator,
        );
    }

    /** 支付配置 */
    public static function payConfig(): array
    {
        return (array) self::get('pay_config', [
            'alipay' => ['enabled' => false],
            'wxpay'  => ['enabled' => false],
            'epay'   => ['enabled' => false],
        ]);
    }
}
