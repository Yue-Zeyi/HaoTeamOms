<?php
declare(strict_types=1);

namespace app\service\follow;

/**
 * 跟进流程条件求值
 *
 * 只支持结构化条件，不执行任何代码：
 *   { "field": "order.select_number", "op": "not_empty" }
 *   { "all": [ ... ] } / { "any": [ ... ] } / { "not": { ... } }
 */
final class FollowCondition
{
    /**
     * @param array|null $condition 条件定义
     * @param array      $ctx       上下文：order/product/run/logistics/refund/now
     */
    public static function evaluate(?array $condition, array $ctx): bool
    {
        if ($condition === null || $condition === []) {
            return true;
        }
        if (isset($condition['all']) && is_array($condition['all'])) {
            foreach ($condition['all'] as $sub) {
                if (!is_array($sub) || !self::evaluate($sub, $ctx)) {
                    return false;
                }
            }
            return true;
        }
        if (isset($condition['any']) && is_array($condition['any'])) {
            foreach ($condition['any'] as $sub) {
                if (is_array($sub) && self::evaluate($sub, $ctx)) {
                    return true;
                }
            }
            return false;
        }
        if (isset($condition['not']) && is_array($condition['not'])) {
            return !self::evaluate($condition['not'], $ctx);
        }

        $field = (string) ($condition['field'] ?? '');
        if ($field === '') {
            return true;
        }
        $actual = self::valueOf($field, $ctx);
        $expected = $condition['value'] ?? null;
        $op = (string) ($condition['op'] ?? 'eq');

        return match ($op) {
            'eq'          => self::scalarEq($actual, $expected),
            'ne'          => !self::scalarEq($actual, $expected),
            'in'          => self::in($actual, $expected),
            'not_in'      => !self::in($actual, $expected),
            'gt'          => self::number($actual) > self::number($expected),
            'gte'         => self::number($actual) >= self::number($expected),
            'lt'          => self::number($actual) < self::number($expected),
            'lte'         => self::number($actual) <= self::number($expected),
            'empty'       => self::isEmpty($actual),
            'not_empty'   => !self::isEmpty($actual),
            'contains'    => self::contains($actual, $expected),
            'starts_with' => is_string($actual) && str_starts_with($actual, (string) $expected),
            default       => false,
        };
    }

    /** 从上下文按点路径取值，如 order.select_number */
    public static function valueOf(string $path, array $ctx): mixed
    {
        $path = trim($path);
        if ($path === '') {
            return null;
        }
        $parts = explode('.', $path);
        $value = $ctx;
        foreach ($parts as $part) {
            if (is_array($value) && array_key_exists($part, $value)) {
                $value = $value[$part];
                continue;
            }
            if (is_object($value) && isset($value->{$part})) {
                $value = $value->{$part};
                continue;
            }
            return null;
        }
        return $value;
    }

    private static function scalarEq(mixed $a, mixed $b): bool
    {
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 0.00001;
        }
        return (string) ($a ?? '') === (string) ($b ?? '');
    }

    private static function in(mixed $actual, mixed $expected): bool
    {
        $list = is_array($expected)
            ? $expected
            : array_filter(array_map('trim', explode(',', (string) $expected)), static fn ($v) => $v !== '');
        foreach ($list as $item) {
            if (self::scalarEq($actual, $item)) {
                return true;
            }
        }
        return false;
    }

    private static function number(mixed $v): float
    {
        return is_numeric($v) ? (float) $v : 0.0;
    }

    private static function isEmpty(mixed $v): bool
    {
        return $v === null || $v === '' || $v === [];
    }

    private static function contains(mixed $actual, mixed $expected): bool
    {
        if (is_array($actual)) {
            foreach ($actual as $item) {
                if (self::scalarEq($item, $expected)) {
                    return true;
                }
            }
            return false;
        }
        return is_string($actual) && str_contains($actual, (string) $expected);
    }
}
