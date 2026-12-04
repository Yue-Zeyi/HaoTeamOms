<?php
declare(strict_types=1);

namespace app\service\captcha;

use app\service\SettingService;

/**
 * 人机验证调度中心
 *
 * 职责：
 *   1. 读 settings.login_protect.captcha_provider 选适配器
 *   2. 选中的适配器未配置完整（缺密钥）时，自动回退到 PoW
 *   3. 对业务层只暴露 clientConfig() / verify() 两个方法
 *
 * 回退链：provider(配置的) → pow → gd（GD 都没装则彻底关闭，放行但记警告）
 */
final class Manager
{
    /** 注册表：新增厂商只需在这里加一行 + 写适配器 */
    private const PROVIDERS = [
        'geetest' => Geetest::class,
        'aliyun'  => Aliyun::class,
        'tencent' => Tencent::class,
        'pow'     => Pow::class,
        'gd'      => Gd::class,
    ];

    private CaptchaInterface $adapter;

    /** 是否发生了回退（便于接口层提示「配置未生效」） */
    private bool $fellBack = false;

    /**
     * @param bool $forcePow H5 端没有接入第三方 SDK，强制使用 PoW，
     *                       避免后台配置滑块/图形码后 C 端短信永久 428
     */
    public function __construct(bool $forcePow = false)
    {
        $cfg      = self::config();
        $provider = (string) ($cfg['captcha_provider'] ?? 'pow');
        $subs     = (array) ($cfg['providers'] ?? []);

        if ($forcePow) {
            $this->adapter = new Pow((array) ($subs['pow'] ?? []));
            return;
        }

        $instance = $this->make($provider, (array) ($subs[$provider] ?? []));

        // 配置的适配器不可用 → 回退 PoW（永远可用），再不行退 GD
        if ($instance === null || !$instance->ready()) {
            $this->fellBack = true;
            $instance = $this->make('pow', (array) ($subs['pow'] ?? []));
            if ($instance === null || !$instance->ready()) {
                $instance = $this->make('gd', (array) ($subs['gd'] ?? []));
            }
        }

        // 名字兜底：一切都不可用时用 PoW（ready() 恒 true）
        $this->adapter = $instance ?? new Pow((array) ($subs['pow'] ?? []));
    }

    /** 读取登录保护配置（含默认值） */
    public static function config(): array
    {
        $cfg = SettingService::get('login_protect', []);
        if (!is_array($cfg) || $cfg === []) {
            $cfg = [];
        }
        return array_replace_recursive(self::defaults(), $cfg);
    }

    /** 默认配置：开箱即用（PoW 无感，零配置零成本） */
    public static function defaults(): array
    {
        return [
            'enabled'          => true,
            'captcha_provider' => 'pow',
            'max_fail'         => 5,
            'lock_minutes'     => 15,
            'captcha_after'    => 3,
            'ip_max_fail'      => 20,
            'providers'        => [
                'geetest' => ['captcha_id' => '', 'captcha_key' => ''],
                'aliyun'  => [
                    'access_key_id' => '', 'access_key_secret' => '', 'scene_id' => '',
                    'prefix' => '', 'endpoint' => 'captcha.cn-shanghai.aliyuncs.com',
                ],
                'tencent' => [
                    'captcha_app_id' => '', 'app_secret_key' => '',
                    'secret_id' => '', 'secret_key' => '',
                ],
                'pow'     => ['difficulty' => 4],
                'gd'      => ['length' => 4, 'ttl' => 60],
            ],
        ];
    }

    /** 后台下拉选项（从注册表生成，前端不写死） */
    public static function options(): array
    {
        $out = [['value' => 'none', 'label' => '关闭人机验证']];
        foreach (self::PROVIDERS as $code => $class) {
            $out[] = ['value' => $code, 'label' => $class::label()];
        }
        return $out;
    }

    /** 各适配器的字段声明（后台动态渲染表单） */
    public static function schemas(): array
    {
        $out = [];
        foreach (self::PROVIDERS as $code => $class) {
            $out[$code] = $class::schema();
        }
        return $out;
    }

    public function adapter(): CaptchaInterface
    {
        return $this->adapter;
    }

    public function providerCode(): string
    {
        return $this->adapter::code();
    }

    public function fellBack(): bool
    {
        return $this->fellBack;
    }

    public function clientConfig(): array
    {
        $cfg = $this->adapter->clientConfig();
        $cfg['fell_back'] = $this->fellBack;
        return $cfg;
    }

    public function verify(array $payload, string $ip): bool
    {
        return $this->adapter->verify($payload, $ip);
    }

    private function make(string $code, array $cfg): ?CaptchaInterface
    {
        $class = self::PROVIDERS[$code] ?? null;
        if ($class === null) return null;
        return new $class($cfg);
    }
}
