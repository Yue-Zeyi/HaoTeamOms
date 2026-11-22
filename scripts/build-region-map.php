<?php
/**
 * 生成行政区名称 → 6 位国标码 映射（广梦云等需要省市区编码的上游用）
 *
 * 数据源：web/admin/node_modules/china-division/dist/*.json
 * 输出：app/service/channel/guangmeng/region-map.php
 *
 * 用法（项目根目录）：
 *   /Applications/EServer/bin/php scripts/build-region-map.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$distDir = $root . '/web/admin/node_modules/china-division/dist';

$provFile  = $distDir . '/provinces.json';
$cityFile  = $distDir . '/cities.json';
$areaFile  = $distDir . '/areas.json';

foreach ([$provFile, $cityFile, $areaFile] as $f) {
    if (!is_file($f)) {
        fwrite(STDERR, "缺少数据文件: {$f}\n先执行 cd web/admin && npm install\n");
        exit(1);
    }
}

$provinces = json_decode((string) file_get_contents($provFile), true) ?: [];
$cities    = json_decode((string) file_get_contents($cityFile), true) ?: [];
$areas     = json_decode((string) file_get_contents($areaFile), true) ?: [];

$map = [];

/**
 * 补齐到 6 位国标码：省 44 → 440000，市 4401 → 440100，区县已是 6 位
 * 广梦云文档要求 province=440000 / city=440100 / county=440113
 */
$pad6 = static function (string $code): string {
    $len = strlen($code);
    if ($len >= 6) return $code;
    return str_pad($code, 6, '0');
};

/** 去掉行政区后缀，便于宽松匹配 */
$strip = static function (string $name): string {
    return preg_replace('/(省|市|自治区|自治州|地区|盟|特别行政区)+$/u', '', $name) ?: $name;
};

foreach ($provinces as $p) {
    $name = (string) ($p['name'] ?? '');
    $code = (string) ($p['code'] ?? '');
    if ($name === '' || $code === '') continue;
    $code = $pad6($code);
    $map[$name] = $code;
    $map[$strip($name)] = $code;
}

foreach ($cities as $c) {
    $name = (string) ($c['name'] ?? '');
    $code = (string) ($c['code'] ?? '');
    if ($name === '' || $code === '') continue;
    $code = $pad6($code);
    $map[$name] = $code;
    $map[$strip($name)] = $code;
}

foreach ($areas as $a) {
    $name = (string) ($a['name'] ?? '');
    $code = (string) ($a['code'] ?? '');
    if ($name === '' || $code === '') continue;
    $code = $pad6($code);
    // 区县重名多（如「城区」），只在未占用时写，避免省市被覆盖
    if (!isset($map[$name])) {
        $map[$name] = $code;
    }
    $s = $strip($name);
    if ($s !== $name && !isset($map[$s])) {
        $map[$s] = $code;
    }
}

// 特殊：直辖市市辖区
$map['市辖区'] = $map['市辖区'] ?? '';

$out = $root . '/app/service/channel/guangmeng/region-map.php';
$php = "<?php\n/**\n * 行政区名称 → 6 位国标码（自动生成，勿手改）\n * 生成脚本：scripts/build-region-map.php\n * 条目数：" . count($map) . "\n */\nreturn " . var_export($map, true) . ";\n";

file_put_contents($out, $php);
echo '生成完成: ' . $out . ' (' . count($map) . " 项)\n";
