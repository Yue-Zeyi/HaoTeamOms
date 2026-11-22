<?php
declare(strict_types=1);

namespace app\service\pay;

use RuntimeException;

/**
 * 支付能力解析
 *
 * == 配置心智模型（只有两处，且互不重复）==
 *
 *   1) 支付方式 → 网关（三选一）
 *        alipay（支付宝）→ alipay 官方 / epay 易支付 / off 关闭
 *        wxpay（微信）    → wxpay 官方 / epay 易支付 / off 关闭
 *
 *   2) 每个通道的「启用能力」勾选（只在通道配置区，仅官方通道需要）
 *        alipay 官方 → wap / page / native / jsapi / app 勾选
 *        wxpay 官方  → native / h5 / jsapi / app 勾选
 *        易支付      → **无需勾选**，上游按设备自动适配
 *
 * == 运行时判定 ==
 *
 *   官方通道：取「勾选的场景 ∩ 环境优先级」第一个
 *     pc     → page（电脑网站）→ native（当面付扫码）→ wap
 *     mobile → wap（手机网站）→ h5 → native
 *     wechat → h5 → wap → native
 *     app    → app → wap
 *   → 所以电脑下单优先电脑网站支付，手机优先手机网站；没勾选就回退到剩下的
 *
 *   易支付：一律 method=web + device（pc/mobile/wechat），由上游返回 pay_type
 *           （jump/qrcode/jsapi/html），前端按 pay_type 渲染，无需任何配置
 */
class PayCapabilities
{
    /** C 端对外支付方式（只有这两个） */
    public const CHANNELS = [
        'alipay' => ['name' => '支付宝', 'icon' => 'alipay', 'color' => '#1677ff'],
        'wxpay'  => ['name' => '微信支付', 'icon' => 'wechat-pay', 'color' => '#07c160'],
    ];

    /** 通道（服务商）标签 */
    public const PROVIDER_LABELS = [
        'alipay' => '支付宝官方',
        'wxpay'  => '微信支付官方',
        'epay'   => '易支付',
    ];

    /** 场景语义（跨通道通用） */
    public const SCENES = [
        'wap'    => ['label' => '手机网站支付', 'env' => 'mobile', 'hint' => '手机浏览器跳转收银台'],
        'page'   => ['label' => '电脑网站支付', 'env' => 'pc',     'hint' => 'PC 浏览器跳转收银台'],
        'native' => ['label' => '当面付（扫码）', 'env' => 'pc',   'hint' => '展示二维码，手机扫码'],
        'h5'     => ['label' => 'H5 支付',      'env' => 'mobile', 'hint' => '手机浏览器唤起支付'],
        'jsapi'  => ['label' => 'JSAPI 支付',   'env' => 'wechat', 'hint' => '微信内网页支付（需 openid）'],
        'app'    => ['label' => 'APP 支付',     'env' => 'app',    'hint' => '原生 App 内支付'],
    ];

    /** 官方通道支持的能力（通道配置区据此渲染勾选框） */
    public const PROVIDER_SCENES = [
        'alipay' => [
            'wap'    => ['label' => '手机网站支付', 'api' => 'alipay.trade.wap.pay',    'product' => 'QUICK_WAP_WAY'],
            'page'   => ['label' => '电脑网站支付', 'api' => 'alipay.trade.page.pay',   'product' => 'FAST_INSTANT_TRADE_PAY'],
            'native' => ['label' => '当面付（扫码）', 'api' => 'alipay.trade.precreate', 'product' => 'FACE_TO_FACE_PAYMENT'],
            'jsapi'  => ['label' => '当面付（条码）', 'api' => 'alipay.trade.pay',       'product' => 'FACE_TO_FACE_PAYMENT'],
            'app'    => ['label' => 'APP 支付',     'api' => 'alipay.trade.app.pay',     'product' => 'QUICK_MSECURITY_PAY'],
        ],
        'wxpay' => [
            'native' => ['label' => 'Native 扫码'],
            'h5'     => ['label' => 'H5 支付'],
            'jsapi'  => ['label' => 'JSAPI 支付'],
            'app'    => ['label' => 'APP 支付'],
        ],
    ];

    /** 环境 → 场景优先级（官方通道选能力时用） */
    private const ENV_PRIORITY = [
        'wechat' => ['jsapi', 'h5', 'wap', 'native', 'page', 'app'],
        'mobile' => ['wap', 'h5', 'native', 'page', 'jsapi', 'app'],
        'pc'     => ['page', 'native', 'wap', 'h5', 'jsapi', 'app'],
        'app'    => ['app', 'wap', 'h5', 'native', 'page', 'jsapi'],
    ];

    // ------------------------------------------------------------------
    // 网关判定
    // ------------------------------------------------------------------

    /**
     * 某支付方式绑定的网关
     * @return string '' （未配置/关闭） | 'alipay' | 'wxpay' | 'epay'
     */
    public static function gatewayOf(array $payConfig, string $payMethod): string
    {
        $g = (string) ($payConfig['gateways'][$payMethod] ?? '');
        if ($g === 'off' || $g === '') {
            return '';
        }
        // 网关必须能为该支付方式服务（官方通道只能服务自己；易支付两者都行）
        if ($g === 'epay') {
            return 'epay';
        }
        return $g === $payMethod ? $g : '';
    }

    /** 通道是否启用（由网关选择反推，不再独立开关） */
    public static function providerUsed(array $payConfig, string $provider): bool
    {
        foreach (array_keys(self::CHANNELS) as $pm) {
            if (self::gatewayOf($payConfig, $pm) === $provider) {
                return true;
            }
        }
        return false;
    }

    /** 官方通道已勾选的能力 */
    public static function enabledScenes(array $channelCfg): array
    {
        $methods = $channelCfg['methods'] ?? [];
        if (!is_array($methods)) {
            return [];
        }
        return array_keys(array_filter($methods));
    }

    /** 环境优先级 */
    public static function priorityOf(string $env): array
    {
        return self::ENV_PRIORITY[$env] ?? self::ENV_PRIORITY['mobile'];
    }

    /**
     * 解析某支付方式本次要用的实现
     *
     * @return array{provider:string, scene:string}
     *   provider = alipay | wxpay | epay
     *   scene    = 官方通道的具体能力；易支付固定为 'auto'
     * @throws RuntimeException 该支付方式不可用
     */
    public static function resolve(array $payConfig, string $payMethod, string $env = 'mobile'): array
    {
        $gateway = self::gatewayOf($payConfig, $payMethod);
        if ($gateway === '') {
            throw new RuntimeException(
                (self::CHANNELS[$payMethod]['name'] ?? $payMethod) . ' 未启用或未选择支付通道'
            );
        }

        // 易支付：交给上游按设备自动适配，无需勾选
        if ($gateway === 'epay') {
            return ['provider' => 'epay', 'scene' => 'auto'];
        }

        // 官方通道：按「已勾选 ∩ 环境优先级」取第一个
        $channelCfg = (array) ($payConfig[$gateway] ?? []);
        $enabled = self::enabledScenes($channelCfg);
        if ($enabled === []) {
            throw new RuntimeException(
                self::PROVIDER_LABELS[$gateway] . ' 未勾选任何支付能力，请在「通道配置」中勾选'
            );
        }

        $priority = self::priorityOf($env);
        $scored = [];
        foreach ($enabled as $i => $scene) {
            if (!isset(self::PROVIDER_SCENES[$gateway][$scene])) {
                continue;
            }
            $rank = array_search($scene, $priority, true);
            $scored[] = ['scene' => $scene, 'rank' => $rank === false ? 99 : (int) $rank, 'order' => $i];
        }
        if ($scored === []) {
            throw new RuntimeException(
                self::PROVIDER_LABELS[$gateway] . ' 勾选的能力不适用于当前设备，请补充勾选其他能力'
            );
        }
        usort($scored, fn($a, $b) => [$a['rank'], $a['order']] <=> [$b['rank'], $b['order']]);

        return ['provider' => $gateway, 'scene' => $scored[0]['scene']];
    }

    // ------------------------------------------------------------------
    // C 端展示
    // ------------------------------------------------------------------

    /**
     * C 端可选支付方式（最多两个）
     *
     * @return array<int, array{code:string, name:string, icon:string, color:string, provider:string, providerText:string}>
     */
    public static function availableMethods(array $payConfig, string $env = 'mobile'): array
    {
        $out = [];
        foreach (self::CHANNELS as $payMethod => $meta) {
            try {
                $r = self::resolve($payConfig, $payMethod, $env);
            } catch (RuntimeException) {
                continue;
            }
            if ($r['provider'] === 'epay') {
                $desc = '易支付 · 自动适配';
            } else {
                $sceneLabel = self::PROVIDER_SCENES[$r['provider']][$r['scene']]['label'] ?? $r['scene'];
                $desc = self::PROVIDER_LABELS[$r['provider']] . ' · ' . $sceneLabel;
            }
            $out[] = [
                'code'         => $payMethod,
                'name'         => $meta['name'],
                'icon'         => $meta['icon'],
                'color'        => $meta['color'],
                'provider'     => $r['provider'],
                'scene'        => $r['scene'],
                'providerText' => $desc,
            ];
        }
        return $out;
    }

    /** 后台回显用：各支付方式的网关 + 可用能力清单 */
    public static function inspect(array $payConfig): array
    {
        $out = [];
        foreach (array_keys(self::CHANNELS) as $pm) {
            $gateway = self::gatewayOf($payConfig, $pm);
            $out[$pm] = [
                'gateway' => $gateway,
                'scenes'  => $gateway !== '' && $gateway !== 'epay'
                    ? self::enabledScenes((array) ($payConfig[$gateway] ?? []))
                    : [],
            ];
        }
        return $out;
    }
}
