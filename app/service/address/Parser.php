<?php
declare(strict_types=1);

namespace app\service\address;

use app\service\Region;

/**
 * 收货地址智能解析：
 *   本地规则（身份证/手机号/姓名/省市区/详址）
 *   + 百度 NLP 地址识别兜底（姓名/电话/省市区/详址）
 *   + 本地区划库校验与国标编码。
 */
final class Parser
{
    private const MAX_BYTES = 1000;

    private const NAME_STOP = [
        '收货人', '收件人', '联系人', '姓名', '电话', '手机', '手机号', '地址', '详细地址',
        '先生', '女士', '小姐', '快递', '小区', '街道', '社区', '公司', '学校', '超市',
    ];

    /** @var array|null */
    private static ?array $regionIndex = null;

    /**
     * @return array<string,mixed>
     * @throws \InvalidArgumentException
     */
    public static function parse(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            throw new \InvalidArgumentException('请粘贴收货信息');
        }
        if (strlen($raw) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('地址文本过长（最多 1000 字节，约 300 个汉字）');
        }

        $text = self::normalize($raw);
        $idcard = '';
        $idcardInvalid = false;
        $idcardMatch = self::extractIdcard($text);
        if ($idcardMatch !== null) {
            if (self::validIdcard($idcardMatch)) {
                $idcard = strtoupper($idcardMatch);
            } else {
                $idcardInvalid = true;
            }
            $text = self::removeIdcard($text);
        }

        // 姓名必须在移除手机号之前提取（常见格式是「姓名 手机号 地址」）
        $localName = self::extractName($text);

        $phone = '';
        $phoneMatch = self::extractPhone($text);
        if ($phoneMatch !== null) {
            $phone = $phoneMatch;
            $text = self::removePhone($text, $phoneMatch);
        }

        $workText = $localName !== '' ? self::removeName($text, $localName) : $text;

        $localRegion = self::matchRegion($workText);
        $localDetail = self::cleanDetail($workText, $localRegion, $localName);

        $cfg = Config::get();
        $baidu = null;
        $baiduUsed = false;
        $baiduError = '';
        $needBaidu = Config::ready() && (
            ($cfg['mode'] ?? 'rule_first') === 'baidu_first'
            || $localName === ''
            || $phone === ''
            || $localRegion['province'] === ''
            || $localRegion['city'] === ''
            || $localRegion['district'] === ''
            || $localDetail === ''
        );

        if ($needBaidu) {
            try {
                $baidu = Baidu::parse(self::removeIdcard($raw), $cfg);
                $baiduUsed = true;
            } catch (\Throwable $e) {
                if (empty($cfg['fallback_rules'])) {
                    throw new \RuntimeException('地址识别服务暂时不可用，请手动填写');
                }
                $baiduError = $e->getMessage();
            }
        }

        $merged = self::merge($localRegion, $localDetail, $localName, $phone, $idcard, $baidu);
        $missing = [];
        foreach (['name' => $merged['name'], 'phone' => $merged['phone'], 'idcard' => $idcard] as $field => $value) {
            if ($value === '') {
                $missing[] = $field;
            }
        }
        if ($merged['district'] === '' || $merged['district_code'] === '') {
            $missing[] = 'district';
        }

        $confidence = 'low';
        if ($merged['province'] !== '' && $merged['city'] !== '' && $merged['district'] !== '' && $merged['address'] !== '') {
            $confidence = ($merged['name'] !== '' && $merged['phone'] !== '') ? 'high' : 'medium';
        } elseif ($merged['province'] !== '' || $merged['city'] !== '') {
            $confidence = 'medium';
        }

        return [
            'name' => $merged['name'],
            'phone' => $merged['phone'],
            'idcard' => $idcard,
            'idcard_invalid' => $idcardInvalid,
            'province' => $merged['province'],
            'city' => $merged['city'],
            'district' => $merged['district'],
            'address' => $merged['address'],
            'province_code' => $merged['province_code'],
            'city_code' => $merged['city_code'],
            'district_code' => $merged['district_code'],
            'confidence' => $confidence,
            'source' => $baiduUsed ? ($localRegion['city'] !== '' ? 'rule+baidu' : 'baidu') : 'rule',
            'baidu_used' => $baiduUsed,
            'baidu_error' => $baiduError,
            'missing' => $missing,
            'conflict' => $merged['conflict'],
            'candidates' => $merged['candidates'],
        ];
    }

    private static function normalize(string $text): string
    {
        if (function_exists('mb_convert_kana')) {
            $text = mb_convert_kana($text, 'as', 'UTF-8');
        }
        $text = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $text) ?? $text;
        $text = preg_replace('/[\r\n\t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s{2,}/u', ' ', $text) ?? $text;
        return trim($text);
    }

    private static function extractIdcard(string $text): ?string
    {
        $compact = preg_replace('/[\s\-]+/u', '', $text) ?? $text;
        if (preg_match('/\d{17}[\dXx]/', $compact, $m)) {
            return $m[0];
        }
        return null;
    }

    private static function validIdcard(string $id): bool
    {
        $id = strtoupper(trim($id));
        if (!preg_match('/^\d{17}[\dX]$/', $id)) {
            return false;
        }
        $birth = substr($id, 6, 8);
        $date = substr($birth, 0, 4) . '-' . substr($birth, 4, 2) . '-' . substr($birth, 6, 2);
        $dt = date_create($date);
        if (!$dt || $dt->format('Y-m-d') !== $date) {
            return false;
        }
        $w = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];
        $c = ['1', '0', 'X', '9', '8', '7', '6', '5', '4', '3', '2'];
        $sum = 0;
        for ($i = 0; $i < 17; $i++) {
            $sum += (int) $id[$i] * $w[$i];
        }
        return $c[$sum % 11] === $id[17];
    }

    private static function removeIdcard(string $text): string
    {
        return preg_replace('/\d{6}\s?\d{8}\s?\d{3}[\dXx]/u', ' ', $text) ?? $text;
    }

    private static function extractPhone(string $text): ?string
    {
        if (!preg_match('/(?:\+?86[\s-]?)?(1[3-9]\d(?:[\s-]?\d{4}){2})/u', $text, $m)) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $m[1]) ?? '';
        return strlen($digits) === 11 ? $digits : null;
    }

    private static function removePhone(string $text, string $phone): string
    {
        $pattern = '/(?:\+?86[\s-]?)?' . implode('[\s-]?', str_split($phone)) . '/u';
        return preg_replace($pattern, ' ', $text) ?? $text;
    }

    private static function extractName(string $text): string
    {
        $patterns = [
            '/(?:收货人|收件人|联系人|姓名)\s*[:：]?\s*([\x{4e00}-\x{9fa5}·]{2,10})/u',
            '/(?:^|[\s,，])([\x{4e00}-\x{9fa5}·]{2,4})\s*(?:,|，|\s)*(?:(?:电话|手机号?|联系方式)\s*[:：]?\s*)?(?:\+?86[\s-]?)?1[3-9]/u',
            '/(?:\+?86[\s-]?)?1[3-9]\d(?:[\s-]?\d{4}){2}\s*(?:,|，|\s)+([\x{4e00}-\x{9fa5}·]{2,4})(?:[\s,，]|$)/u',
            '/(?:^|[\s,，])([\x{4e00}-\x{9fa5}·]{2,4})\s+(?=\S*(?:省|市|区|县|旗))/u',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m)) {
                $name = trim($m[1]);
                if (self::looksLikeName($name)) {
                    return $name;
                }
            }
        }
        return '';
    }

    private static function looksLikeName(string $name): bool
    {
        $len = mb_strlen($name);
        if ($len < 2 || $len > 4) {
            return false;
        }
        foreach (self::NAME_STOP as $word) {
            if (str_contains($name, $word)) {
                return false;
            }
        }
        if (preg_match('/(省|市|区|县|旗|镇|乡|街|路|号|栋|室|楼)/u', $name)) {
            return false;
        }
        return (bool) preg_match('/^[\x{4e00}-\x{9fa5}·]+$/u', $name);
    }

    private static function removeName(string $text, string $name): string
    {
        return preg_replace('/' . preg_quote($name, '/') . '/u', ' ', $text) ?? $text;
    }

    /**
     * @return array{province:string,city:string,district:string,province_code:string,city_code:string,district_code:string,matched:array<int,string>}
     */
    private static function matchRegion(string $text): array
    {
        $index = self::index();
        $province = null;
        $city = null;
        $district = null;
        $matched = [];

        $province = self::bestMatch($index['provinces'], $text);
        if ($province !== null) {
            $matched[] = $province['match'];
            $cities = array_values(array_filter($index['cities'], fn ($row) => $row['province'] === $province['code']));
            $city = self::bestMatch($cities, $text);
            if ($city !== null) {
                $matched[] = $city['match'];
                $districts = array_values(array_filter($index['districts'], fn ($row) => $row['city'] === $city['code']));
                $district = self::bestMatch($districts, $text);
            } else {
                $districts = array_values(array_filter($index['districts'], fn ($row) => $row['province'] === $province['code']));
                $district = self::bestMatch($districts, $text);
                if ($district !== null) {
                    $city = self::entryByCode($index['cities'], $district['city']);
                }
            }
        } else {
            // 没有省份时：先认完整城市名，再认区县，最后才用城市简称。
            // 否则「朝阳区」会被「朝阳市」的简称抢走。
            $citiesFull = self::allMatches($index['cities'], $text, true);
            if ($citiesFull !== []) {
                $city = $citiesFull[0];
                $province = self::entryByCode($index['provinces'], $city['province']);
                $matched[] = $city['match'];
                $districts = array_values(array_filter($index['districts'], fn ($row) => $row['city'] === $city['code']));
                $district = self::bestMatch($districts, $text);
            } else {
                $districts = self::allMatches($index['districts'], $text);
                if ($districts !== []) {
                    $matchText = (string) $districts[0]['match'];
                    $same = array_values(array_filter($districts, fn ($row) => $row['match'] === $matchText));
                    $cityCodes = array_values(array_unique(array_map(fn ($row) => $row['city'], $same)));
                    if (count($cityCodes) > 1) {
                        $candidates = [];
                        foreach ($same as $row) {
                            $candidates[] = self::candidateOfRegion(
                                (string) $row['province'], (string) $row['city'], (string) $row['code']
                            );
                        }
                        return [
                            'province' => '', 'city' => '', 'district' => '',
                            'province_code' => '', 'city_code' => '', 'district_code' => '',
                            'matched' => [$matchText], 'candidates' => $candidates,
                        ];
                    }
                    $district = $districts[0];
                    $city = self::entryByCode($index['cities'], $district['city']);
                    $province = self::entryByCode($index['provinces'], $district['province']);
                    $matched[] = $district['match'];
                } else {
                    $cities = self::allMatches($index['cities'], $text);
                    if ($cities !== []) {
                        $city = $cities[0];
                        $province = self::entryByCode($index['provinces'], $city['province']);
                        $matched[] = $city['match'];
                        $districts = array_values(array_filter($index['districts'], fn ($row) => $row['city'] === $city['code']));
                        $district = self::bestMatch($districts, $text);
                    }
                }
            }
        }

        if ($district !== null) {
            $matched[] = $district['match'];
        }

        if ($province === null && $city === null && $district === null) {
            return [
                'province' => '', 'city' => '', 'district' => '',
                'province_code' => '', 'city_code' => '', 'district_code' => '',
                'matched' => [], 'candidates' => [],
            ];
        }

        $pcode = $province['code'] ?? '';
        $ccode = $city['code'] ?? '';
        $dcode = $district['code'] ?? '';
        // 名称以区划库为准
        return [
            'province' => $pcode !== '' ? Region::name($pcode) : '',
            'city' => $ccode !== '' ? Region::name($ccode) : '',
            'district' => $dcode !== '' ? Region::name($dcode) : '',
            'province_code' => $pcode,
            'city_code' => $ccode,
            'district_code' => $dcode,
            'matched' => array_values(array_unique(array_filter($matched))),
            'candidates' => [],
        ];
    }

    private static function index(): array
    {
        if (self::$regionIndex !== null) {
            return self::$regionIndex;
        }
        $provinces = [];
        $cities = [];
        $districts = [];
        foreach (Region::provinces() as $pcode => $pname) {
            $provinces[] = [
                'code' => (string) $pcode, 'name' => $pname, 'short' => Region::shortName($pname),
                'parent' => '',
            ];
            foreach (Region::cities((string) $pcode) as $ccode) {
                $cname = Region::name((string) $ccode);
                $cities[] = [
                    'code' => (string) $ccode, 'name' => $cname, 'short' => Region::shortName($cname),
                    'parent' => (string) $pcode, 'province' => (string) $pcode,
                ];
                foreach (Region::districts((string) $ccode) as $dcode) {
                    $dname = Region::name((string) $dcode);
                    $dshort = Region::shortName($dname);
                    // 「长沙县」的简称「长沙」与「长沙市」冲突，不能作为短名匹配
                    if ($dshort === Region::shortName($cname) || $dshort === Region::shortName($pname)) {
                        $dshort = '';
                    }
                    $districts[] = [
                        'code' => (string) $dcode, 'name' => $dname, 'short' => $dshort,
                        'parent' => (string) $ccode, 'city' => (string) $ccode, 'province' => (string) $pcode,
                    ];
                }
            }
        }
        return self::$regionIndex = compact('provinces', 'cities', 'districts');
    }

    private static function bestMatch(array $entries, string $text): ?array
    {
        $best = null;
        $bestLen = 0;
        foreach ($entries as $row) {
            if (in_array($row['name'] ?? '', ['市辖区', '县', '省直辖县级行政区划'], true)) {
                continue;
            }
            foreach ([$row['name'], $row['short']] as $needle) {
                $needle = trim((string) $needle);
                if ($needle === '' || mb_strlen($needle) < 2) {
                    continue;
                }
                $pos = mb_stripos($text, $needle, 0, 'UTF-8');
                if ($pos === false) {
                    continue;
                }
                $len = mb_strlen($needle);
                if ($len > $bestLen) {
                    $bestLen = $len;
                    $best = $row + ['match' => $needle];
                }
            }
        }
        return $best;
    }

    private static function allMatches(array $entries, string $text, bool $fullOnly = false): array
    {
        $out = [];
        $seen = [];
        foreach ($entries as $row) {
            if (in_array($row['name'] ?? '', ['市辖区', '县', '省直辖县级行政区划'], true)) {
                continue;
            }
            foreach ($fullOnly ? [$row['name']] : [$row['name'], $row['short']] as $needle) {
                $needle = trim((string) $needle);
                if ($needle === '' || mb_strlen($needle) < 2) {
                    continue;
                }
                if (mb_stripos($text, $needle, 0, 'UTF-8') === false) {
                    continue;
                }
                if (!isset($seen[$row['code']])) {
                    $seen[$row['code']] = true;
                    $out[] = $row + ['match' => $needle];
                }
            }
        }
        usort($out, static fn ($a, $b) => mb_strlen($b['match']) <=> mb_strlen($a['match']));
        return $out;
    }

    private static function candidateOfRegion(string $provinceCode, string $cityCode, string $districtCode): array
    {
        return [
            'province' => Region::name($provinceCode),
            'city' => Region::name($cityCode),
            'district' => Region::name($districtCode),
            'province_code' => $provinceCode,
            'city_code' => $cityCode,
            'district_code' => $districtCode,
        ];
    }

    private static function entryByCode(array $entries, string $code): ?array
    {
        foreach ($entries as $row) {
            if ($row['code'] === $code) {
                return $row;
            }
        }
        return null;
    }

    private static function cleanDetail(string $text, array $region, string $name): string
    {
        $detail = $text;
        if ($name !== '') {
            $detail = self::removeName($detail, $name);
        }
        foreach ($region['matched'] as $word) {
            if ($word !== '') {
                $detail = preg_replace('/' . preg_quote($word, '/') . '/u', ' ', $detail, 1) ?? $detail;
            }
        }
        $detail = preg_replace('/(收货人|收件人|联系人|姓名|电话|手机号?|地址)\s*[:：]?/u', ' ', $detail) ?? $detail;
        $detail = preg_replace('/[\s,，。；;：:、\-]+/u', ' ', $detail) ?? $detail;
        return trim($detail);
    }

    private static function merge(array $localRegion, string $localDetail, string $localName, string $phone, string $idcard, ?array $baidu): array
    {
        $result = [
            'name' => $localName,
            'phone' => $phone,
            'province' => $localRegion['province'],
            'city' => $localRegion['city'],
            'district' => $localRegion['district'],
            'province_code' => $localRegion['province_code'],
            'city_code' => $localRegion['city_code'],
            'district_code' => $localRegion['district_code'],
            'address' => $localDetail,
            'conflict' => false,
            'candidates' => $localRegion['candidates'] ?? [],
        ];

        if ($baidu !== null) {
            $bName = trim((string) ($baidu['person'] ?? ''));
            if ($result['name'] === '' && self::looksLikeName($bName)) {
                $result['name'] = $bName;
            }
            $bPhone = preg_replace('/\D/', '', (string) ($baidu['phonenum'] ?? '')) ?? '';
            if ($result['phone'] === '' && strlen($bPhone) === 11 && str_starts_with($bPhone, '1')) {
                $result['phone'] = $bPhone;
            }

            $bp = trim((string) ($baidu['province'] ?? ''));
            $bc = trim((string) ($baidu['city'] ?? ''));
            $bd = trim((string) ($baidu['county'] ?? ''));
            if ($bp !== '' && $bc !== '' && $bd !== '') {
                [$pcode, $ccode, $dcode] = Region::codeByPath($bp, $bc, $bd);
                if ($pcode !== '' && $ccode !== '' && $dcode !== '') {
                    $bRegion = [
                        'province' => Region::name($pcode),
                        'city' => Region::name($ccode),
                        'district' => Region::name($dcode),
                        'province_code' => $pcode,
                        'city_code' => $ccode,
                        'district_code' => $dcode,
                    ];
                    $localComplete = $result['province_code'] !== '' && $result['city_code'] !== '' && $result['district_code'] !== '';
                    $baiduConflict = $localComplete && (
                        $result['province_code'] !== $pcode
                        || $result['city_code'] !== $ccode
                        || $result['district_code'] !== $dcode
                    );
                    if (!$localComplete || $baiduConflict) {
                        $result = array_merge($result, $bRegion);
                    }
                    if (!$baiduConflict) {
                        // 百度已给出完整地区，本地的歧义候选不再需要
                        $result['candidates'] = [];
                    }
                    if ($baiduConflict) {
                        $result['conflict'] = true;
                        $result['candidates'] = [
                            [
                                'province' => $localRegion['province'], 'city' => $localRegion['city'],
                                'district' => $localRegion['district'], 'province_code' => $localRegion['province_code'],
                                'city_code' => $localRegion['city_code'], 'district_code' => $localRegion['district_code'],
                            ],
                            [
                                'province' => $bRegion['province'], 'city' => $bRegion['city'],
                                'district' => $bRegion['district'], 'province_code' => $bRegion['province_code'],
                                'city_code' => $bRegion['city_code'], 'district_code' => $bRegion['district_code'],
                            ],
                        ];
                    }
                }
            }

            $bDetail = trim((string) ($baidu['town'] ?? '') . (string) ($baidu['detail'] ?? ''));
            if ($bDetail !== '') {
                $bDetail = preg_replace('/\s{2,}/u', ' ', $bDetail) ?? $bDetail;
                if ($result['address'] === '' || mb_strlen($bDetail) >= mb_strlen($result['address'])) {
                    $result['address'] = $bDetail;
                }
            }
        }

        // 名称/地址清理：避免百度 detail 里重复出现姓名/手机号
        if ($result['name'] !== '') {
            $result['address'] = str_replace($result['name'], ' ', $result['address']);
        }
        if ($result['phone'] !== '') {
            $result['address'] = str_replace($result['phone'], ' ', $result['address']);
        }
        $result['address'] = trim(preg_replace('/\s{2,}/u', ' ', $result['address']) ?? $result['address']);

        return $result;
    }
}
