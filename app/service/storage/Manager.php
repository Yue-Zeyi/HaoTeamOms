<?php
declare(strict_types=1);

namespace app\service\storage;

use app\service\SettingService;

/**
 * 存储调度中心
 *
 * 职责：
 *   1. 读 settings.storage_config.driver 选适配器
 *   2. 配置不完整（缺密钥/域名）时自动回退到 Local，业务不中断
 *   3. 对上层只暴露 driver() / put() / resolveUrl()
 *
 * 切换驱动的安全前提：
 *   **绝不删除 public/storage 目录**。本地老文件的 URL（/storage/xxx）永久有效，
 *   云端新文件是完整 https URL，两者共存、互不影响，也不需要任何迁移或映射表。
 */
final class Manager
{
    /** 注册表：新增厂商只加一行 + 写适配器 */
    private const PROVIDERS = [
        'local'   => Local::class,
        'aliyun'  => AliyunOss::class,
        'tencent' => TencentCos::class,
        'qiniu'   => QiniuKodo::class,
    ];

    private static ?StorageInterface $resolved = null;

    /** 当前驱动标识（实际生效的那个，可能是回退后的 local） */
    public static function driverCode(): string
    {
        return self::driver()::code();
    }

    /** 取得驱动实例（进程内缓存） */
    public static function driver(): StorageInterface
    {
        if (self::$resolved !== null) {
            return self::$resolved;
        }

        $cfg = self::config();
        $code = (string) ($cfg['driver'] ?? 'local');
        $subs = (array) ($cfg['providers'] ?? []);

        $class = self::PROVIDERS[$code] ?? Local::class;
        /** @var StorageInterface $inst */
        $inst = new $class((array) ($subs[$code] ?? []));

        if (!$inst->ready()) {
            // 配置不全 → 回退本地，并记警告便于运维发现
            \think\facade\Log::warning("[storage] 驱动 {$code} 配置不完整，已回退 local");
            $inst = new Local();
        }

        return self::$resolved = $inst;
    }

    /** 测试/切换配置后调用，清掉进程缓存 */
    public static function flush(): void
    {
        self::$resolved = null;
    }

    /**
     * 上传并返回可访问 URL
     * 本地驱动返回 /storage/{key}，云端返回完整 https URL
     */
    public static function put(string $key, string $binary, string $mime): string
    {
        return self::driver()->put($key, $binary, $mime);
    }

    /**
     * 按 key 读回文件内容（不存在返回 null）
     *
     * 场景：临时照片可能落在云端（上传时的驱动），下单转正时要跨驱动读回来。
     */
    public static function get(string $key): ?string
    {
        return self::driver()->get($key);
    }

    /**
     * 把「数据库里存的地址」转成可直接使用的 URL
     *
     * 三种情况：
     *   1. 空值 → ''
     *   2. 已是绝对 URL（云端文件 / 上游原始图）→ 原样返回
     *   3. 相对路径（/storage/xxx 本地存量）→ 拼站点域名
     */
    public static function resolveUrl(?string $stored): string
    {
        $stored = trim((string) $stored);
        if ($stored === '') return '';
        if (preg_match('#^https?://#i', $stored)) return $stored;
        // 协议相对 //cdn/x 也视为绝对
        if (str_starts_with($stored, '//')) return 'https:' . $stored;

        $base = rtrim((string) SettingService::get('site_url', ''), '/');
        if ($base === '') {
            // 兜底：没有配置站点域名时退回相对路径，前端同源仍可加载
            return $stored;
        }
        return $base . '/' . ltrim($stored, '/');
    }

    /**
     * 按数据库里存的 URL 删除文件（仅显式清理场景使用，如彻底删除订单）
     *
     * - /storage/ 开头 → 本地文件
     * - http(s) 开头 → 按当前云驱动的 prefix 反推 key 后删除
     *
     * 注意：不会做引用检查，调用方必须先确认没有其他业务在用这个 URL。
     */
    public static function deleteByUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }
        if (str_starts_with($url, '/storage/')) {
            (new Local())->delete(substr($url, strlen('/storage/')));
            return true;
        }
        if (!preg_match('#^https?://#i', $url) || !self::canDeleteUrl($url)) {
            return false;
        }
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return false;
        }
        $key = rawurldecode(ltrim($path, '/'));
        if ($key === '') {
            return false;
        }
        $code = self::driverCode();
        if ($code === 'local') {
            return false;
        }
        $prefix = trim((string) (self::config()['providers'][$code]['prefix'] ?? ''), '/');
        if ($prefix !== '' && str_starts_with($key, $prefix . '/')) {
            $key = substr($key, strlen($prefix) + 1);
        }
        if ($key === '') {
            return false;
        }
        self::driver()->delete($key);
        return true;
    }

    /**
     * 判断 URL 是否属于当前云驱动配置的域名。
     *
     * 防止拿一个外部 URL 反推出同路径 key，误删当前 bucket 里的对象。
     */
    public static function canDeleteUrl(string $url): bool
    {
        $url = trim($url);
        if (str_starts_with($url, '/storage/')) {
            return true;
        }
        if (!preg_match('#^https?://#i', $url)) {
            return false;
        }
        $code = self::driverCode();
        if ($code === 'local') {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        $cfg = (array) ((self::config()['providers'][$code] ?? []));
        $hostOf = static function (mixed $value): string {
            $value = trim((string) $value);
            if ($value === '') {
                return '';
            }
            $probe = str_contains($value, '://') ? $value : 'https://' . $value;
            $host = parse_url($probe, PHP_URL_HOST);
            return strtolower((string) ($host ?: $value));
        };
        $allowed = [
            $hostOf($cfg['cdn_domain'] ?? ''),
            $hostOf($cfg['domain'] ?? ''),
        ];
        if ($code === 'aliyun') {
            $bucket = trim((string) ($cfg['bucket'] ?? ''));
            $endpoint = trim((string) ($cfg['endpoint'] ?? ''));
            if ($bucket !== '' && $endpoint !== '') {
                $allowed[] = strtolower($bucket . '.' . $endpoint);
            }
        } elseif ($code === 'tencent') {
            $bucket = trim((string) ($cfg['bucket'] ?? ''));
            $region = trim((string) ($cfg['region'] ?? ''));
            if ($bucket !== '' && $region !== '') {
                $allowed[] = strtolower($bucket . '.cos.' . $region . '.myqcloud.com');
            }
        }
        return in_array($host, array_values(array_filter($allowed)), true);
    }

    /** 读取配置（含默认值） */
    public static function config(): array
    {
        $cfg = SettingService::get('storage_config', []);
        if (!is_array($cfg) || $cfg === []) $cfg = [];
        return array_replace_recursive(self::defaults(), $cfg);
    }

    public static function defaults(): array
    {
        return [
            'driver'    => 'local',
            'providers' => [
                'aliyun'  => [
                    'access_key_id' => '', 'access_key_secret' => '', 'bucket' => '',
                    'region' => 'cn-hangzhou', 'endpoint' => 'oss-cn-hangzhou.aliyuncs.com',
                    'cdn_domain' => '', 'prefix' => 'haoteamoms/',
                ],
                'tencent' => [
                    'secret_id' => '', 'secret_key' => '', 'bucket' => '',
                    'region' => 'ap-guangzhou', 'cdn_domain' => '', 'prefix' => 'haoteamoms/',
                ],
                'qiniu'   => [
                    'access_key' => '', 'secret_key' => '', 'bucket' => '',
                    'domain' => '', 'prefix' => 'haoteamoms/',
                ],
            ],
        ];
    }

    /** 后台下拉选项 */
    public static function options(): array
    {
        $out = [];
        foreach (self::PROVIDERS as $code => $class) {
            $out[] = ['value' => $code, 'label' => $class::label()];
        }
        return $out;
    }

    /** 各驱动的字段声明（后台动态渲染） */
    public static function schemas(): array
    {
        $out = [];
        foreach (self::PROVIDERS as $code => $class) {
            $out[$code] = $class::schema();
        }
        return $out;
    }
}
