<?php
declare(strict_types=1);

namespace app\service\wecom;

use app\service\SettingService;

/**
 * 企业微信配置
 *
 * 与「微信生态公众号」「微信支付」完全隔离：企业微信是自建应用，
 * 使用 corp_id / agent_id / app_secret，不共用公众号 AppID。
 */
final class Config
{
    public const SETTING_KEY = 'wecom_config';

    public static function defaults(): array
    {
        return [
            'enabled'               => false,
            'corp_id'               => '',
            'agent_id'              => '',
            'app_secret'            => '',
            'callback_token'        => '',
            'encoding_aes_key'      => '',
            'trusted_domain'        => '',
            'oauth_enabled'         => true,
            'app_message_enabled'   => true,
            'contact_enabled'       => false,
            'force_service_qr'      => false,
            'sidebar_enabled'       => true,
            'auto_link_enabled'     => true,
            'attribution_mode'      => 'combined',
            'tag_sync_enabled'      => false,
            'message_retention_days' => 180,
        ];
    }

    public static function all(): array
    {
        $defaults = self::defaults();
        $raw = SettingService::get(self::SETTING_KEY, []);
        $raw = is_array($raw) ? array_intersect_key($raw, $defaults) : [];
        $cfg = array_replace($defaults, $raw);

        // 归一化，避免前端传字符串 "0"/"false" 被当成真
        foreach ([
            'enabled', 'oauth_enabled', 'app_message_enabled',
            'contact_enabled', 'force_service_qr', 'sidebar_enabled', 'auto_link_enabled', 'tag_sync_enabled',
        ] as $k) {
            $cfg[$k] = filter_var($cfg[$k], FILTER_VALIDATE_BOOLEAN);
        }
        $cfg['agent_id'] = trim((string) $cfg['agent_id']);
        $cfg['message_retention_days'] = max(7, min(730, (int) $cfg['message_retention_days']));
        $cfg['attribution_mode'] = in_array($cfg['attribution_mode'], ['combined', 'split'], true)
            ? $cfg['attribution_mode'] : 'combined';

        return $cfg;
    }

    /** 应用凭证是否完整（不含 enabled，便于「测试连接」判断） */
    public static function credentialsReady(): bool
    {
        $c = self::all();
        return $c['corp_id'] !== '' && $c['agent_id'] !== '' && $c['app_secret'] !== '';
    }

    /** 整体是否可用 */
    public static function ready(): bool
    {
        $c = self::all();
        return $c['enabled'] && self::credentialsReady();
    }

    /**
     * 客户联系能力是否可用
     *
     * 新版企微统一使用自建应用 Secret 调客户联系接口，
     * 只需在「客户联系 → 权限配置 → 可调用接口的应用」中选中该应用。
     */
    public static function contactsReady(): bool
    {
        $c = self::all();
        return self::ready() && $c['contact_enabled'];
    }

    /** 回调是否具备验签条件 */
    public static function callbackReady(): bool
    {
        $c = self::all();
        return $c['corp_id'] !== ''
            && $c['callback_token'] !== ''
            && $c['encoding_aes_key'] !== '';
    }

    /**
     * 对外展示的站点根地址（回调 / 管理端 OAuth / 后台链接）
     *
     * site_url 可能被配置成 C 端入口（如 https://example.com/site），
     * 但 /admin、/callback、/manage 都挂在站点根，必须先去掉末尾 /site；
     * 否则会拼出 /site/manage/...、/site/callback/... 这类错误地址。
     */
    public static function siteBase(): string
    {
        $c = self::all();
        $domain = trim((string) $c['trusted_domain']);
        if ($domain !== '') {
            if (!preg_match('#^https?://#i', $domain)) {
                $domain = 'https://' . $domain;
            }
            return self::rootOf($domain);
        }
        $site = (string) SettingService::get('site_url', '');
        return $site !== '' ? self::rootOf($site) : '';
    }

    private static function rootOf(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $stripped = preg_replace('#/site$#i', '', $url);
        return rtrim($stripped !== null && $stripped !== '' ? $stripped : $url, '/');
    }

    /** 订单通知回调地址 */
    public static function callbackUrl(): string
    {
        return self::siteBase() . '/callback/wecom';
    }

    /** 前端可读状态（不含密钥） */
    public static function publicStatus(): array
    {
        $c = self::all();
        return [
            'enabled'          => $c['enabled'],
            'ready'            => self::ready(),
            'oauth_enabled'    => $c['oauth_enabled'],
            'app_message'      => self::ready() && $c['app_message_enabled'],
            'contacts'         => self::contactsReady(),
            'callback_url'     => self::callbackUrl(),
            'corp_id'          => $c['corp_id'],
            'agent_id'         => $c['agent_id'],
        ];
    }
}
