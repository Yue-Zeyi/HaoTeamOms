<?php
declare(strict_types=1);

namespace app\service;

/**
 * 行政区划编码/名称互查（GB/T 2260）
 *
 * 数据来自 app/service/data/regions.php —— 由 scripts/gen-regions.mjs
 * 从 china-division 生成，与前端用的是同一份数据源。
 *
 * 用途：
 *   1. products.service_regions 存的是**城市编码**（见 RegionTreeSelect），
 *      校验下单地址时要先把用户提交的「四川省 / 成都市」换成 51 / 5101 再比对
 *   2. 展示时把编码翻回名称（后台列表、导出）
 *
 * 只到「市」一级：可发地区的最小粒度就是市，同一市内不区分区县。
 */
class Region
{
    /** 省名 => [code, cities] 与 市编码 => [省名, 市名] 的反向索引 */
    private static ?array $data = null;
    private static ?array $byProvinceCode = null;
    private static ?array $cityIndex = null;

    private static function boot(): void
    {
        if (self::$data !== null) {
            return;
        }
        self::$data = require __DIR__ . '/data/regions.php';

        self::$byProvinceCode = [];
        self::$cityIndex = [];
        foreach (self::$data as $pname => $p) {
            self::$byProvinceCode[$p['code']] = $pname;
            foreach ($p['cities'] as $cname => $ccode) {
                self::$cityIndex[$ccode] = ['province' => $pname, 'city' => $cname];
            }
        }
    }

    /** 省名 → 省编码（2 位），未知返回 '' */
    public static function provinceCode(string $province): string
    {
        self::boot();
        return (string) (self::$data[$province]['code'] ?? '');
    }

    /** 省编码 → 省名 */
    public static function provinceName(string $code): string
    {
        self::boot();
        return (string) (self::$byProvinceCode[$code] ?? '');
    }

    /**
     * 市名 → 市编码（4 位）
     *
     * @param string $province 省名：用于在「市辖区 / 县 / 省直辖县级行政区划」
     *                         这类同名项上消歧（北京与天津都有「市辖区」）
     */
    public static function cityCode(string $province, string $city): string
    {
        self::boot();
        return (string) (self::$data[$province]['cities'][$city] ?? '');
    }

    /** 市编码 → [省名, 市名]，未知返回 ['', ''] */
    public static function cityInfo(string $code): array
    {
        self::boot();
        $hit = self::$cityIndex[$code] ?? null;
        return $hit === null ? ['', ''] : [$hit['province'], $hit['city']];
    }

    /** 市编码 → 市名 */
    public static function cityName(string $code): string
    {
        return self::cityInfo($code)[1];
    }

    /** 全部省名（按区划编码升序） */
    public static function provinces(): array
    {
        self::boot();
        $names = array_keys(self::$data);
        usort($names, fn($a, $b) => strcmp(self::$data[$a]['code'], self::$data[$b]['code']));
        return $names;
    }
}
