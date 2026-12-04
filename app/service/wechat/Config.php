<?php
declare(strict_types=1);

namespace app\service\wechat;

use app\service\SettingService;

/**
 * 微信配置（生态公众号）
 *
 * 与微信支付配置隔离：
 *   - 支付：pay.wxpay 自己的 AppID/AppSecret，openid 只用于 JSAPI 支付
 *   - 生态：wechat_config，用于 JS-SDK 分享/菜单/模板等
 *
 * 两者 AppID 相同时允许支付侧复用生态 AppSecret，否则必须各自配置。
 */
final class Config
{
    public const SETTING_KEY = 'wechat_config';

    public static function defaults(): array
    {
        return [
            'app_id'        => '',
            'app_secret'    => '',
            'share_enabled' => false,
            'share_title'   => '',
            'share_desc'    => '',
            'share_image'   => '',
        ];
    }

    public static function all(): array
    {
        $defaults = self::defaults();
        $raw = SettingService::get(self::SETTING_KEY, []);
        $raw = is_array($raw) ? array_intersect_key($raw, $defaults) : [];
        return array_replace($defaults, $raw);
    }

    /** 生态公众号身份 */
    public static function mp(): array
    {
        $c = self::all();
        $appid = trim((string) ($c['app_id'] ?? ''));
        $secret = trim((string) ($c['app_secret'] ?? ''));
        $ready = $appid !== '' && $secret !== '';
        return [
            'purpose'       => 'mp',
            'appid'         => $appid,
            'secret'        => $secret,
            'ready'         => $ready,
            'oauth_ready'   => $ready,
            'share_enabled' => (bool) ($c['share_enabled'] ?? false),
        ];
    }

    /**
     * 支付公众号身份
     *
     * 只使用支付配置里的 APPID / AppSecret；
     * AppSecret 为空且与生态公众号 AppID 相同时，允许复用生态 Secret。
     */
    public static function pay(): array
    {
        $pay = SettingService::payConfig();
        $wx = is_array($pay['wxpay'] ?? null) ? $pay['wxpay'] : [];
        $mp = self::mp();

        $appid = trim((string) ($wx['app_id'] ?? ''));
        $secret = trim((string) ($wx['app_secret'] ?? ''));
        if ($secret === '' && $appid !== '' && $appid === $mp['appid']) {
            $secret = $mp['secret'];
        }
        $ready = $appid !== '' && $secret !== '';

        return [
            'purpose'     => 'pay',
            'appid'       => $appid,
            'secret'      => $secret,
            'ready'       => $ready,
            'oauth_ready' => $ready,
        ];
    }

    /** 按用途取身份：pay | mp */
    public static function identity(string $purpose): array
    {
        return $purpose === 'mp' ? self::mp() : self::pay();
    }

    /** JS-SDK 分享是否可用（必须配置生态公众号 + JS-SDK + 分享开关） */
    public static function shareEnabled(): bool
    {
        $mp = self::mp();
        return $mp['ready'] && $mp['share_enabled'];
    }

    /** C 端可读取的分享配置（不含 AppID/Secret） */
    public static function publicShare(): array
    {
        $c = self::all();
        return [
            'enabled' => self::shareEnabled(),
            'title'   => (string) ($c['share_title'] ?? ''),
            'desc'    => (string) ($c['share_desc'] ?? ''),
            'image'   => (string) ($c['share_image'] ?? ''),
        ];
    }
}
