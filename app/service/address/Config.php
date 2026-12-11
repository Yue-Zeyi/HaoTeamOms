<?php
declare(strict_types=1);

namespace app\service\address;

use app\service\SettingService;

/**
 * 地址智能识别配置（系统设置 → 接口服务 → 地址智能识别）。
 */
final class Config
{
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'mode' => 'rule_first',
            'baidu_api_key' => '',
            'baidu_secret_key' => '',
            'timeout' => 5,
            'daily_limit' => 0,
            'fallback_rules' => true,
        ];
    }

    public static function get(): array
    {
        $cfg = (array) SettingService::get('address_parse_config', []);
        return array_merge(self::defaults(), $cfg);
    }

    public static function ready(): bool
    {
        $c = self::get();
        return !empty($c['enabled'])
            && trim((string) $c['baidu_api_key']) !== ''
            && trim((string) $c['baidu_secret_key']) !== '';
    }
}
