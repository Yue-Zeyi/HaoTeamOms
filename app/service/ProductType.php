<?php
declare(strict_types=1);

namespace app\service;

/**
 * 产品类型与设备运营商口径
 *
 * 号卡/宽带使用 products.operator 单值；
 * 设备使用 products.supported_operators 多选数组。
 */
class ProductType
{
    public const SIM = 'sim';
    public const BROADBAND = 'broadband';
    public const DEVICE = 'device';

    public const OPERATORS = [
        'mobile' => '移动',
        'unicom' => '联通',
        'telecom' => '电信',
        'broadcast' => '广电',
    ];

    public static function isDevice(?string $type): bool
    {
        return $type === self::DEVICE;
    }

    public static function label(?string $type): string
    {
        return match ($type) {
            self::BROADBAND => '宽带',
            self::DEVICE => '设备',
            default => '号卡',
        };
    }

    /** 规整设备支持运营商：只保留合法值并去重 */
    public static function normalizeOperators(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $v) {
            $v = trim((string) $v);
            if (isset(self::OPERATORS[$v]) && !in_array($v, $out, true)) {
                $out[] = $v;
            }
        }
        return $out;
    }

    /** 设备支持运营商显示文案：移动 / 联通 / 电信 */
    public static function operatorsText(mixed $value): string
    {
        $names = array_map(
            static fn (string $v): string => self::OPERATORS[$v],
            self::normalizeOperators($value)
        );
        return implode(' / ', $names);
    }
}
