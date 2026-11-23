<?php
declare(strict_types=1);

namespace app\service\risk;

use InvalidArgumentException;

/**
 * 监测维度
 *
 * 每个维度负责两件事：
 *   1. valueOf()  从「本次下单请求」里取出该维度的值
 *   2. column()   该维度在 orders 表里对应的查询条件
 *
 * 组合维度（如「同手机号 + 同产品」）由 dimension + dimension2 两列同时约束，
 * 目前只允许第二维度为 product —— 其它组合业务上说不通
 * （同手机号 + 同IP 这种，等价于更严的 IP 规则）。
 */
final class Dimension
{
    /** 维度定义：code → 展示名 + 说明 */
    public const DIMENSIONS = [
        'phone'   => ['label' => '手机号',   'hint' => '同一收货手机号'],
        'idcard'  => ['label' => '身份证',   'hint' => '同一身份证号'],
        'ip'      => ['label' => 'IP 地址',  'hint' => '同一来源 IP'],
        'name'    => ['label' => '收货人',   'hint' => '同一收货人姓名'],
        'address' => ['label' => '收货地区', 'hint' => '同一省+市+区县'],
        'product' => ['label' => '产品',     'hint' => '同一产品'],
    ];

    /** 可作为第二维度（组合）的项 */
    public const SECONDARY = ['product'];

    /** 维度下拉（前端用） */
    public static function options(): array
    {
        $out = [];
        foreach (self::DIMENSIONS as $code => $meta) {
            $out[] = ['value' => $code, 'label' => $meta['label'], 'hint' => $meta['hint']];
        }
        return $out;
    }

    /** 第二维度下拉 */
    public static function secondaryOptions(): array
    {
        $out = [];
        foreach (self::SECONDARY as $code) {
            $out[] = ['value' => $code, 'label' => self::DIMENSIONS[$code]['label']];
        }
        return $out;
    }

    public static function isValid(string $code): bool
    {
        return isset(self::DIMENSIONS[$code]);
    }

    public static function isValidSecondary(string $code): bool
    {
        return $code === '' || in_array($code, self::SECONDARY, true);
    }

    /**
     * 从下单上下文取维度值
     *
     * @param array $ctx 下单上下文，键与 orders 列同名：
     *    receiver_phone / receiver_idcard_hash / create_ip /
     *    receiver_name / receiver_province+city+district / product_id
     * @return string '' 表示该维度不适用（跳过此规则）
     */
    public static function valueOf(string $dimension, array $ctx): string
    {
        return match ($dimension) {
            'phone'   => trim((string) ($ctx['receiver_phone'] ?? '')),
            'idcard'  => trim((string) ($ctx['receiver_idcard_hash'] ?? '')),
            'ip'      => trim((string) ($ctx['create_ip'] ?? '')),
            'name'    => trim((string) ($ctx['receiver_name'] ?? '')),
            // 地区维度拼成 "省|市|区" 作为整体值：只要有一个为空就不计
            'address' => self::regionKey($ctx),
            'product' => (string) (int) ($ctx['product_id'] ?? 0),
            default   => '',
        };
    }

    /**
     * 给 Query 施加该维度的 where 条件
     *
     * 注意：调用方必须每次传入新的 Db::name('orders') 实例，
     * TP8 的 Query 有状态，复用会累积条件（AGENTS.md 踩坑记录 11）。
     */
    public static function apply(\think\db\BaseQuery $q, string $dimension, string $value): void
    {
        switch ($dimension) {
            case 'phone':
                $q->where('receiver_phone', $value);
                break;
            case 'idcard':
                $q->where('receiver_idcard_hash', $value);
                break;
            case 'ip':
                $q->where('create_ip', $value);
                break;
            case 'name':
                $q->where('receiver_name', $value);
                break;
            case 'address':
                [$province, $city, $district] = explode('|', $value) + ['', '', ''];
                $q->where('receiver_province', $province)
                  ->where('receiver_city', $city)
                  ->where('receiver_district', $district);
                break;
            case 'product':
                $q->where('product_id', (int) $value);
                break;
            default:
                throw new InvalidArgumentException('未知的风控维度：' . $dimension);
        }
    }

    /** 地区维度值：省|市|区，任一项为空则返回 '' */
    private static function regionKey(array $ctx): string
    {
        $p = trim((string) ($ctx['receiver_province'] ?? ''));
        $c = trim((string) ($ctx['receiver_city'] ?? ''));
        $d = trim((string) ($ctx['receiver_district'] ?? ''));
        if ($p === '' && $c === '' && $d === '') {
            return '';
        }
        return "{$p}|{$c}|{$d}";
    }

    /**
     * 脱敏（写入 risk_hits / 日志 / 前端展示）
     *
     * 身份证这里其实是 HMAC 哈希，不需要额外脱敏，统一取前 8 位便于比对。
     */
    public static function mask(string $dimension, string $value): string
    {
        $len = mb_strlen($value);
        return match ($dimension) {
            'phone' => $len >= 7
                ? mb_substr($value, 0, 3) . '****' . mb_substr($value, -4)
                : $value,
            'name' => $len >= 2
                ? mb_substr($value, 0, 1) . str_repeat('*', max(1, $len - 1))
                : $value,
            'idcard' => $len >= 8 ? mb_substr($value, 0, 8) . '…' : $value,
            'ip' => self::maskIp($value),
            'address' => $value,          // 地区不敏感，保留原文便于排查
            'product' => $value,          // 产品 id
            default => $value,
        };
    }

    private static function maskIp(string $ip): string
    {
        if ($ip === '') {
            return '';
        }
        if (str_contains($ip, ':')) {
            // IPv6：只留前两组
            $parts = explode(':', $ip);
            return implode(':', array_slice($parts, 0, 2)) . ':…';
        }
        $parts = explode('.', $ip);
        return count($parts) === 4 ? "{$parts[0]}.{$parts[1]}.*.*" : $ip;
    }

    /** 维度组合的展示文案，如「手机号 + 产品」 */
    public static function comboLabel(string $dimension, string $dimension2 = ''): string
    {
        $a = self::DIMENSIONS[$dimension]['label'] ?? $dimension;
        if ($dimension2 === '') {
            return $a;
        }
        $b = self::DIMENSIONS[$dimension2]['label'] ?? $dimension2;
        return "{$a} + {$b}";
    }
}
