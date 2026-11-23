<?php
declare(strict_types=1);

namespace app\service\risk;

use InvalidArgumentException;

/**
 * 时间窗
 *
 * 把「30 分钟 / 1 天 / 7 天」这类配置换算成查询用的起始时间。
 * 采用滑动窗口：只要订单 created_at >= now - window 就计入。
 *
 * 为什么用滑动窗口而不是自然日/自然小时：
 * 自然日边界会让「23:59 下 3 单，00:01 又能下 3 单」形成漏洞，
 * 滑动窗口没有这个缺口。代价是索引要配合 (维度列, created_at) 才能走范围扫描。
 */
final class Window
{
    /** 支持的单位 → 换算成秒（month/year 用近似值，风控不需要严格日历精度） */
    public const UNITS = [
        'minute' => ['label' => '分钟', 'seconds' => 60],
        'hour'   => ['label' => '小时', 'seconds' => 3600],
        'day'    => ['label' => '天',   'seconds' => 86400],
        'week'   => ['label' => '周',   'seconds' => 604800],
        'month'  => ['label' => '月',   'seconds' => 2592000],
        'year'   => ['label' => '年',   'seconds' => 31536000],
    ];

    /** 单位下拉（前端用） */
    public static function options(): array
    {
        $out = [];
        foreach (self::UNITS as $code => $meta) {
            $out[] = ['value' => $code, 'label' => $meta['label']];
        }
        return $out;
    }

    /**
     * 校验并归一化
     *
     * @param mixed $value 数量（正整数）
     * @param mixed $unit  单位
     * @return array{value:int, unit:string}
     */
    public static function normalize(mixed $value, mixed $unit): array
    {
        $v = (int) $value;
        if ($v < 1) {
            $v = 1;
        }
        if ($v > 3650) {
            $v = 3650;
        }
        $u = is_string($unit) ? strtolower(trim($unit)) : '';
        if (!isset(self::UNITS[$u])) {
            $u = 'day';
        }
        return ['value' => $v, 'unit' => $u];
    }

    /** 时间窗秒数 */
    public static function seconds(array $window): int
    {
        $norm = self::normalize($window['value'] ?? 1, $window['unit'] ?? 'day');
        return $norm['value'] * self::UNITS[$norm['unit']]['seconds'];
    }

    /**
     * 起始时间（Y-m-d H:i:s），用于 `created_at >= $since`
     */
    public static function since(array $window, ?int $now = null): string
    {
        $now ??= time();
        return date('Y-m-d H:i:s', $now - self::seconds($window));
    }

    /** 人类可读，如「30 分钟」「1 天」（日志/前端展示用） */
    public static function text(array $window): string
    {
        $norm = self::normalize($window['value'] ?? 1, $window['unit'] ?? 'day');
        return $norm['value'] . ' ' . self::UNITS[$norm['unit']]['label'];
    }

    /** 严格校验（保存规则时用，非法直接抛错而不是静默纠正） */
    public static function assert(mixed $value, mixed $unit): void
    {
        $v = (int) $value;
        if ($v < 1 || $v > 3650) {
            throw new InvalidArgumentException('时间窗数量需在 1-3650 之间');
        }
        if (!is_string($unit) || !isset(self::UNITS[strtolower(trim($unit))])) {
            throw new InvalidArgumentException('时间窗单位不合法');
        }
    }
}
