<?php
declare(strict_types=1);

namespace app\service;

/**
 * 省市区区划（GB/T 2260，6 位码）
 *
 * 数据来自 app/service/data/regions.php —— 由 scripts/gen-regions.mjs
 * 从 data/uniArea.json 生成。**全系统唯一数据源**：
 * 后台可发地区、C 端收货地址、后端校验、渠道映射都基于它。
 *
 * 编码层级（前缀包含关系）：
 *   省   110000  （有效 2 位：11）
 *   市   110100  （有效 4 位：1101）
 *   区县 110101
 *
 * 只到「市」用于可发地区判定；区县用于收货地址。
 */
class Region
{
    /** @var array<string, array{0:string,1:int,2:string}>|null 6位码 => [name, level, parent] */
    private static ?array $nodes = null;

    /** @var array<string, string[]>|null 省码 => 市码列表 */
    private static ?array $citiesOf = null;

    private static function boot(): void
    {
        if (self::$nodes !== null) {
            return;
        }
        self::$nodes = require __DIR__ . '/data/regions.php';

        /**
         * ⚠️ PHP 会把纯数字字符串 key 自动转成 int（"110000" → 110000），
         * 所以数据文件的 key 读出来实际是 int。这里统一转成 string，
         * 否则所有方法签名（参数 string、返回 string）都会踩类型错误。
         */
        $normalized = [];
        foreach (self::$nodes as $code => [, $level, $parent]) {
            $normalized[(string) $code] = self::$nodes[$code];
        }
        self::$nodes = $normalized;

        self::$citiesOf = [];
        foreach (self::$nodes as $code => [$name, $level, $parent]) {
            if ($level === 2 && $parent !== '') {
                self::$citiesOf[(string) $parent][] = (string) $code;
            }
        }
    }

    /* ---------------- 基础查询 ---------------- */

    /** 名称（区划全称），未知返回 '' */
    public static function name(string $code): string
    {
        self::boot();
        return self::$nodes[$code][0] ?? '';
    }

    /** 层级：1省 2市 3区县；未知返回 0 */
    public static function level(string $code): int
    {
        self::boot();
        return self::$nodes[$code][1] ?? 0;
    }

    /** 上级编码（省返回 ''） */
    public static function parent(string $code): string
    {
        self::boot();
        return self::$nodes[$code][2] ?? '';
    }

    /** 编码是否存在 */
    public static function exists(string $code): bool
    {
        self::boot();
        return isset(self::$nodes[$code]);
    }

    /* ---------------- 层级推导 ---------------- */

    /**
     * 取省级编码（2 位有效位补 0000）
     * 传省/市/区县码都能得到所属省码
     */
    public static function provinceOf(string $code): string
    {
        $code = self::normalize($code);
        if ($code === '') {
            return '';
        }
        $p = substr($code, 0, 2) . '0000';
        return self::exists($p) ? $p : '';
    }

    /** 取市级编码，传区县码时返回所属市码 */
    public static function cityOf(string $code): string
    {
        $code = self::normalize($code);
        if ($code === '') {
            return '';
        }
        // 直接是市码
        if (self::level($code) === 2) {
            return $code;
        }
        if (self::level($code) === 3) {
            return (string) self::parent($code);
        }
        return '';
    }

    /** 某省下的市列表（6 位码） */
    public static function cities(string $provinceCode): array
    {
        self::boot();
        $p = self::provinceOf($provinceCode);
        return self::$citiesOf[$p] ?? [];
    }

    /** 某市下的区县码列表（level=3） */
    public static function districts(string $cityCode): array
    {
        self::boot();
        $cityCode = self::normalize($cityCode);
        $out = [];
        foreach (self::$nodes as $code => [$name, $level, $parent]) {
            if ($level === 3 && (string) $parent === $cityCode) {
                $out[] = (string) $code;
            }
        }
        return $out;
    }

    /* ---------------- 名称 → 编码 ---------------- */

    /**
     * 按名称查编码（用于兼容性兜底：某些场景只有名称）
     *
     * @param int $level 1省 2市 3区县
     * @param string $parentCode 上级码，用于消歧（同名区县很多）
     */
    public static function codeByName(string $name, int $level, string $parentCode = ''): string
    {
        self::boot();
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        $parent = $parentCode !== '' ? self::normalize($parentCode) : '';
        foreach (self::$nodes as $code => [$n, $lv, $p]) {
            if ($lv !== $level || $n !== $name) {
                continue;
            }
            if ($parent !== '' && $p !== $parent) {
                continue;
            }
            return (string) $code;
        }
        return '';
    }

    /**
     * 省市区三级名称 → 三级编码
     *
     * 逐级缩小父级范围，避免同名冲突（如多个省都有「新城区」）。
     *
     * ⚠️ 直辖市要特殊处理：C 端选完「北京 → 北京市 → 朝阳区」时，
     *    第二级用户视角是「北京市」，而国标库里该级名字是「市辖区」。
     *    这种情况下把第二级直接解析为该省下唯一的市码。
     *
     * @return array{0:string,1:string,2:string} [省码, 市码, 区县码]
     */
    public static function codeByPath(string $province, string $city, string $district = ''): array
    {
        $pcode = self::codeByName($province, 1);
        if ($pcode === '') {
            // 省名可能是简称（北京 vs 北京市）
            $pcode = self::codeByShortName($province, 1);
        }
        if ($pcode === '') {
            return ['', '', ''];
        }

        $ccode = $city !== '' ? self::codeByName($city, 2, $pcode) : '';

        if ($ccode === '') {
            // 直辖市/特殊省：该省下只有一个市级项（市辖区/县/省直辖县级行政区划），
            // 用户输入的「北京市」对不上任何市名，直接取那唯一的一个
            $siblings = self::cities($pcode);
            if (count($siblings) === 1) {
                // ⚠️ 必须转 string：PHP 数组里纯数字字符串 key 会变成 int
                $ccode = (string) $siblings[0];
            } elseif ($district !== '') {
                // 多市省份：可能用户把区县名填到了市级位置，尝试反查
                $guess = self::codeByName($district, 3, $pcode);
                if ($guess !== '') {
                    $ccode = (string) self::parent($guess);
                }
            }
        }

        if ($ccode === '' || $district === '') {
            return [$pcode, $ccode, ''];
        }

        $dcode = self::codeByName($district, 3, $ccode);
        return [$pcode, $ccode, $dcode];
    }

    /**
     * 简称匹配（「北京」→ 110000，「内蒙古」→ 150000）
     * 只用于省/市两级：简称在区县里没意义且更易重名
     */
    public static function codeByShortName(string $short, int $level): string
    {
        self::boot();
        $short = trim($short);
        if ($short === '') {
            return '';
        }
        foreach (self::$nodes as $code => [$n, $lv]) {
            if ($lv !== $level) {
                continue;
            }
            if (self::shortName($n) === $short) {
                return (string) $code;
            }
        }
        return '';
    }

    /** 名称去行政区划后缀，得到简称（北京市→北京，内蒙古自治区→内蒙古） */
    public static function shortName(string $name): string
    {
        $s = preg_replace(
            '/(省|市|特别行政区|壮族自治区|回族自治区|维吾尔自治区|自治区|自治州|地区|盟)+$/u',
            '',
            $name
        );
        // 自治县/自治旗等区县后缀
        $s = preg_replace('/(自治县|自治旗|自治州|县|区|旗|市)+$/u', '', (string) $s);
        return $s === '' ? $name : (string) $s;
    }

    /* ---------------- 规整 ---------------- */

    /**
     * 编码规整：只保留数字，并补齐到 6 位
     *
     * 兼容三种输入：
     *   6 位完整  110100 → 110100
     *   4 位市码  1101   → 110100
     *   2 位省码  11     → 110000
     */
    public static function normalize(string $code): string
    {
        $code = preg_replace('/\D/', '', $code);
        if ($code === '') {
            return '';
        }
        if (strlen($code) >= 6) {
            return substr($code, 0, 6);
        }
        // 2 或 4 位：补 0 到 6 位（省 11 → 110000，市 1101 → 110100）
        return str_pad($code, 6, '0');
    }

    /* ---------------- 展示 ---------------- */

    /** 编码 → [省名, 市名, 区县名]，缺项为空串 */
    public static function pathNames(string $provinceCode, string $cityCode = '', string $districtCode = ''): array
    {
        return [
            self::name(self::normalize($provinceCode)),
            self::name(self::normalize($cityCode)),
            self::name(self::normalize($districtCode)),
        ];
    }

    /** 全部省（编码升序） */
    public static function provinces(): array
    {
        self::boot();
        $out = [];
        foreach (self::$nodes as $code => [$name, $level]) {
            if ($level === 1) {
                $out[(string) $code] = $name;
            }
        }
        ksort($out);
        return $out;
    }
}
