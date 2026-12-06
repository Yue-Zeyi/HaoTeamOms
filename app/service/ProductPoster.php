<?php
declare(strict_types=1);

namespace app\service;

/**
 * 无封面产品的默认主图（SVG）。
 *
 * 用途：C 端 / 后台分享海报的产品主图区域。
 * 分享海报由 Canvas 合成，产品没有上传封面时原来会 404，导致海报缺失主图；
 * 这里按产品字段生成一张与 C 端主图模板同风格的正方形 SVG，由同源代理输出，
 * Canvas 可以直接绘制，不会产生跨域污染。
 */
class ProductPoster
{
    private const THEMES = [
        'mobile'    => ['#1e7fe0', '#0a4f9e', '#0b63d6'],
        'unicom'    => ['#e93535', '#b40000', '#e60012'],
        'telecom'   => ['#2478d4', '#0b4b9e', '#1266c9'],
        'broadcast' => ['#1aa364', '#067a43', '#0a8f52'],
        'default'   => ['#2f3d5c', '#182235', '#2f5f9e'],
    ];

    private const OPERATORS = [
        'mobile'    => '中国移动',
        'unicom'    => '中国联通',
        'telecom'   => '中国电信',
        'broadcast' => '中国广电',
    ];

    /**
     * @param array<string, mixed> $p products 表一行
     */
    public static function svg(array $p): string
    {
        $type = (string) ($p['product_type'] ?? 'sim');
        $opKey = strtolower(trim((string) ($p['operator'] ?? '')));
        [$bg1, $bg2, $accent] = self::THEMES[$opKey] ?? self::THEMES['default'];
        $operator = self::OPERATORS[$opKey] ?? '号卡';

        $title = trim((string) ($p['title'] ?? '')) ?: '产品名称';
        $titleLines = self::wrapTitle($title, 860);
        $total = self::totalData($p, $type);
        $age = self::ageText($p);
        $badge = self::firstChargeBadge($p);
        $price = self::priceData($p, $type);
        $metrics = self::metrics($p, $type, $total);

        $titleSvg = '';
        foreach ($titleLines as $i => $line) {
            $y = 225 + $i * 69;
            $titleSvg .= '<text x="80" y="' . $y . '" fill="#ffffff" font-size="62" font-weight="900" '
                . 'font-family="' . self::FONT . '">' . self::e($line) . '</text>';
        }

        $totalFont = mb_strlen($total['value']) > 3 ? 228 : 282;
        $opWidth = max(160, 46 + mb_strlen($operator) * 30 + 16);
        $badgeWidth = $badge === '' ? 0 : 46 + mb_strlen($badge) * 30 + 12;
        $badgeSvg = '';
        if ($badge !== '') {
            $bx = 946 - $badgeWidth;
            $badgeSvg = '<rect x="' . $bx . '" y="54" width="' . $badgeWidth . '" height="58" rx="29" fill="#ffd166"/>'
                . '<text x="' . ($bx + $badgeWidth / 2) . '" y="93" text-anchor="middle" fill="#5b3b00" font-size="30" '
                . 'font-weight="800" font-family="' . self::FONT . '">' . self::e($badge) . '</text>';
        }

        $ageSvg = '';
        if ($age !== '') {
            $ageWidth = 40 + 30 * 4 + 12 + (mb_strlen($age) * 36);
            $ageSvg = '<rect x="54" y="590" width="' . $ageWidth . '" height="58" rx="29" '
                . 'fill="rgba(255,255,255,0.16)" stroke="rgba(255,255,255,0.16)"/>'
                . '<text x="74" y="628" fill="rgba(255,255,255,0.78)" font-size="30" font-weight="600" '
                . 'font-family="' . self::FONT . '">办理年龄 <tspan fill="#ffffff" font-size="36" font-weight="900">'
                . self::e($age) . '</tspan></text>';
        }

        $simSvg = '';
        if ($type !== 'device') {
            $simSvg = '<g transform="rotate(-9 810 505)">'
                . '<rect x="680" y="420" width="260" height="170" rx="24" fill="#f5f7fb" stroke="#ffffff" stroke-width="2"/>'
                . '<text x="700" y="452" fill="' . $accent . '" font-size="18" font-weight="800" '
                . 'font-family="' . self::FONT . '">' . self::e($operator) . '</text>'
                . '<circle cx="916" cy="446" r="5" fill="' . $accent . '"/>'
                . '<rect x="702" y="476" width="100" height="76" rx="14" fill="#f3d27a"/>'
                . '<path d="M752 476 V552 M702 514 H802" stroke="rgba(255,255,255,0.6)" stroke-width="3"/>'
                . '<rect x="702" y="572" width="150" height="6" rx="3" fill="rgba(24,46,84,0.12)"/>'
                . '<rect x="702" y="585" width="92" height="6" rx="3" fill="rgba(24,46,84,0.12)"/>'
                . '</g>';
        }

        $labelY = 772;
        $valueY = 878;
        $divider = '<path d="M301 756 V916 M516 756 V916 M731 756 V916" stroke="#e8ebf0" stroke-width="1"/>';
        $cells = '';
        foreach ($metrics as $i => $metric) {
            $cx = [408.5, 623.5, 838.5][$i];
            $metricLength = mb_strlen($metric['value']);
            $valueFont = $metricLength > 7 ? 28 : ($metricLength > 6 ? 32 : 46);
            $cells .= '<text x="' . $cx . '" y="' . $labelY . '" text-anchor="middle" fill="#8b94a3" font-size="28" '
                . 'font-family="' . self::FONT . '">' . self::e($metric['label']) . '</text>'
                . '<text x="' . $cx . '" y="' . $valueY . '" text-anchor="middle" fill="#1c2433" font-size="' . $valueFont . '" '
                . 'font-weight="900" font-family="' . self::FONT . '">' . self::e($metric['value']) . '</text>';
        }

        $monthly = $price['amount'];

        return '<svg xmlns="http://www.w3.org/2000/svg" width="1000" height="1000" viewBox="0 0 1000 1000">'
            . '<defs>'
            . '<linearGradient id="bg" x1="0" y1="0" x2="1000" y2="1000" gradientUnits="userSpaceOnUse">'
            . '<stop offset="0" stop-color="' . $bg1 . '"/><stop offset="1" stop-color="' . $bg2 . '"/>'
            . '</linearGradient>'
            . '<radialGradient id="glow" cx="86%" cy="8%" r="34%">'
            . '<stop offset="0" stop-color="#ffffff" stop-opacity="0.20"/>'
            . '<stop offset="1" stop-color="#ffffff" stop-opacity="0"/>'
            . '</radialGradient>'
            . '</defs>'
            . '<rect width="1000" height="1000" fill="url(#bg)"/>'
            . '<rect width="1000" height="1000" fill="url(#glow)"/>'
            . '<circle cx="860" cy="250" r="280" fill="none" stroke="#ffffff" stroke-opacity="0.15"/>'
            . '<circle cx="915" cy="420" r="165" fill="#ffffff" fill-opacity="0.06" stroke="#ffffff" stroke-opacity="0.12"/>'
            . '<rect x="54" y="54" width="' . $opWidth . '" height="58" rx="29" fill="#ffffff"/>'
            . '<circle cx="84" cy="83" r="5" fill="' . $accent . '"/>'
            . '<text x="100" y="93" fill="' . $accent . '" font-size="30" font-weight="800" '
            . 'font-family="' . self::FONT . '">' . self::e($operator) . '</text>'
            . $badgeSvg
            . '<rect x="54" y="188" width="9" height="56" rx="5" fill="#ffd166"/>'
            . $titleSvg
            . '<text x="54" y="562" fill="#ffffff" font-weight="900" font-family="' . self::FONT . '">'
            . '<tspan font-size="' . $totalFont . '" letter-spacing="-14">' . self::e($total['value']) . '</tspan>'
            . ($total['unit'] !== ''
                ? '<tspan font-size="82" dx="12" dy="-18">' . self::e($total['unit']) . '</tspan>'
                : '')
            . '</text>'
            . $ageSvg
            . $simSvg
            . '<rect x="54" y="736" width="892" height="200" rx="24" fill="#ffffff"/>'
            . $divider
            . '<text x="89" y="' . $labelY . '" fill="#8b94a3" font-size="28" font-family="' . self::FONT . '">'
            . self::e($price['label']) . '</text>'
            . '<text x="89" y="' . $valueY . '" fill="' . $accent . '" font-size="108" font-weight="900" '
            . 'font-family="' . self::FONT . '">' . self::e($monthly)
            . '<tspan fill="#4d5665" font-size="28" font-weight="600" dx="7" dy="-4">'
            . self::e($price['unit']) . '</tspan></text>'
            . $cells
            . '</svg>';
    }

    private const FONT = 'PingFang SC, Microsoft YaHei, Noto Sans SC, sans-serif';

    /**
     * @param array<string, mixed> $p
     */
    private static function firstChargeBadge(array $p): string
    {
        $desc = self::plainText($p['first_charge_desc'] ?? '');
        if ($desc === '') {
            return '';
        }
        if (preg_match('/(?:首充|预存|充值)\s*(\d{2,5})\s*元?/u', $desc, $m)) {
            return '首充' . $m[1] . '享优惠';
        }
        return '首充享优惠';
    }

    /**
     * @param array<string, mixed> $p
     */
    private static function ageText(array $p): string
    {
        $min = (int) ($p['age_min'] ?? 0);
        $max = (int) ($p['age_max'] ?? 0);
        if ($min > 0 && $max > 0) {
            return $min . '-' . $max . '周岁';
        }
        if ($min > 0) {
            return $min . '周岁起';
        }
        if ($max > 0) {
            return $max . '周岁以下';
        }
        return '';
    }

    /**
     * @param array<string, mixed> $p
     * @return array{value: string, unit: string, rate: string}
     */
    private static function totalData(array $p, string $type): array
    {
        if ($type === 'broadband') {
            $rate = self::broadbandRate($p);
            if (preg_match('/([\d.]+)\s*([A-Za-z]+)?/u', $rate, $m)) {
                return [
                    'value' => $m[1],
                    'unit'  => strtoupper($m[2] ?? '') ?: 'M',
                    'rate'  => $rate,
                ];
            }
            return ['value' => '—', 'unit' => '', 'rate' => '—'];
        }

        $general = self::parseData($p['data_general'] ?? '');
        $directional = self::parseData($p['data_directional'] ?? '');
        $num = $general['num'] ?? 0;
        $unit = $general['unit'] ?? 'G';
        if ($directional && $directional['num'] > 0 && $directional['unit'] === $unit) {
            $num += $directional['num'];
        }
        if ($num <= 0) {
            $fallback = trim((string) ($p['data_general'] ?? '')) ?: trim((string) ($p['data_directional'] ?? ''));
            return ['value' => $fallback !== '' ? self::numText($fallback) : '—', 'unit' => '', 'rate' => ''];
        }
        return ['value' => self::numText((string) $num), 'unit' => $unit, 'rate' => ''];
    }

    /**
     * @param array<string, mixed> $p
     * @return array{label: string, value: string}
     */
    private static function metrics(array $p, string $type, array $total): array
    {
        if ($type === 'broadband') {
            if ((int) ($p['is_converged'] ?? 0) === 1) {
                return [
                    ['label' => '通用流量', 'value' => self::text($p['data_general'] ?? '') ?: '0G'],
                    ['label' => '定向流量', 'value' => self::text($p['data_directional'] ?? '') ?: '0G'],
                    ['label' => '通话', 'value' => self::text($p['voice_minutes'] ?? '') ?: '—'],
                ];
            }
            $extra = self::text($p['broadband_extra'] ?? '');
            return [
                ['label' => '合约期', 'value' => self::text($p['contract_period'] ?? '') ?: '—'],
                ['label' => '安装方式', 'value' => self::text($p['delivery_method'] ?? '') ?: '—'],
                $extra !== ''
                    ? ['label' => '附加说明', 'value' => $extra]
                    : ['label' => '发货地区', 'value' => self::regionText($p)],
            ];
        }
        return [
            ['label' => '通用流量', 'value' => self::text($p['data_general'] ?? '') ?: '0G'],
            ['label' => '定向流量', 'value' => self::text($p['data_directional'] ?? '') ?: '0G'],
            ['label' => '通话', 'value' => self::text($p['voice_minutes'] ?? '') ?: '—'],
        ];
    }

    /**
     * @param array<string, mixed> $p
     * @return array{label: string, amount: string, unit: string}
     */
    private static function priceData(array $p, string $type): array
    {
        if ($type === 'device') {
            $amount = self::fee($p['sale_price'] ?? 0);
            return ['label' => '售价', 'amount' => $amount, 'unit' => '元'];
        }
        return ['label' => '月租', 'amount' => self::fee($p['monthly_fee'] ?? 0), 'unit' => '元/月'];
    }

    /**
     * @param array<string, mixed> $p
     */
    private static function broadbandRate(array $p): string
    {
        $direct = self::text($p['broadband_rate'] ?? '');
        if ($direct !== '') {
            return $direct;
        }
        // 历史宽带把速率放在 data_general；融合宽带的 data_general 是手机流量
        if ((int) ($p['is_converged'] ?? 0) !== 1) {
            $legacy = self::text($p['data_general'] ?? '');
            if ($legacy !== '') {
                return $legacy;
            }
        }
        $text = self::text($p['title'] ?? '') . ' ' . self::text($p['subtitle'] ?? '');
        if (preg_match('/(\d+(?:\.\d+)?)\s*M(?![a-zA-Z]*B)/i', $text, $m)) {
            return $m[1] . 'M';
        }
        if (str_contains($text, '千兆')) {
            return '1000M';
        }
        if (str_contains($text, '百兆')) {
            return '100M';
        }
        return '—';
    }

    /**
     * @return array{num: float, unit: string}|null
     */
    private static function parseData(mixed $value): ?array
    {
        $text = strtoupper(preg_replace('/\s+/u', '', self::text($value)) ?? '');
        if (!preg_match('/([\d.]+)\s*(TB|GB|G|MB|M)/u', $text, $m)) {
            return null;
        }
        $unit = match ($m[2]) {
            'GB' => 'G',
            'MB' => 'M',
            default => $m[2],
        };
        return ['num' => (float) $m[1], 'unit' => $unit];
    }

    private static function numText(string $value): string
    {
        $n = (float) $value;
        if ($n <= 0) {
            return '—';
        }
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    private static function fee(mixed $value): string
    {
        $n = (float) $value;
        if ($n <= 0) {
            return '—';
        }
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    /**
     * @return list<string>
     */
    private static function wrapTitle(string $title, int $maxWidth): array
    {
        $chars = preg_split('//u', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lines = [];
        $line = '';
        $width = 0;
        $truncated = false;
        foreach ($chars as $i => $char) {
            $charWidth = preg_match('/[\x{4e00}-\x{9fa5}]/u', $char) ? 62 : 34;
            if ($width + $charWidth > $maxWidth && $line !== '') {
                $lines[] = $line;
                $line = '';
                $width = 0;
                if (count($lines) === 2) {
                    $truncated = $i < count($chars);
                    break;
                }
            }
            $line .= $char;
            $width += $charWidth;
        }
        if ($line !== '' && count($lines) < 2) {
            $lines[] = $line;
        }
        if ($truncated && $lines !== []) {
            $lines[count($lines) - 1] .= '…';
        }
        return $lines !== [] ? $lines : [$title];
    }

    /**
     * @param array<string, mixed> $p
     */
    private static function regionText(array $p): string
    {
        $desc = self::text($p['location_desc'] ?? '');
        if ($desc !== '') {
            return $desc;
        }
        $regions = $p['service_regions'] ?? null;
        if (is_string($regions)) {
            $regions = json_decode($regions, true);
        }
        if (is_array($regions) && $regions !== []) {
            return '部分省份限发';
        }
        return '全国';
    }

    private static function text(mixed $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
    }

    private static function plainText(mixed $value): string
    {
        $text = preg_replace('/<br\s*\/?>/iu', "\n", (string) $value) ?? '';
        $text = preg_replace('/<\/(p|div|li|tr)>/iu', "\n", $text) ?? '';
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
