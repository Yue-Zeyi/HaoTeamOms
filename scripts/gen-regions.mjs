#!/usr/bin/env node
/**
 * 生成全系统统一的省市区区划数据（**国标 GB/T 2260**）
 *
 * 数据源：china-division（web/admin 与 web/h5 依赖的同一个包）
 *   provinces.json  省  { code: "11",   name: "北京市" }
 *   cities.json     市  { code: "1101", name: "市辖区", provinceCode: "11" }
 *   areas.json      区县 { code: "110101", name: "东城区", cityCode: "1101" }
 *
 * ⚠️ 全系统唯一数据源：后台可发地区、C 端收货地址、后端校验全部读它。
 *    **不要**把上游（广梦云 uniArea / ess_code）掺进来 —— 上游编码属于渠道层，
 *    由各适配器自己维护映射（见 app/service/channel/*）。
 *
 * 统一为 6 位码（补齐零）：
 *   省 "11"     → "110000"
 *   市 "1101"   → "110100"
 *   区县 "110101" → "110101"
 *
 * 产物：
 *   app/service/data/regions.php   后端查表（PHP 数组，opcache 可缓存）
 *   public/storage/regions.json    前端 admin + h5 共用（树结构）
 *
 * 用法：node scripts/gen-regions.mjs
 */
import { createRequire } from 'node:module';
import { writeFileSync, mkdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');

const provinces = require(resolve(root, 'web/admin/node_modules/china-division/dist/provinces.json'));
const cities = require(resolve(root, 'web/admin/node_modules/china-division/dist/cities.json'));
const areas = require(resolve(root, 'web/admin/node_modules/china-division/dist/areas.json'));

/** 港澳台不参与发卡 */
const SKIP = new Set(['台湾省', '香港特别行政区', '澳门特别行政区']);

/** 补零到 6 位 */
const pad6 = (code) => String(code).padEnd(6, '0');

/* ------------------------------------------------------------------ *
 * 1) 扁平表：6 位码 → [name, level, parent]
 * ------------------------------------------------------------------ */

const nodes = {};
const stat = { province: 0, city: 0, district: 0 };

const validProvinces = provinces.filter((p) => !SKIP.has(p.name));
validProvinces.forEach((p) => {
  const code = pad6(p.code);
  nodes[code] = [p.name, 1, ''];
  stat.province++;
});

cities.forEach((c) => {
  const pcode = pad6(c.provinceCode);
  if (!nodes[pcode]) return; // 港澳台
  const code = pad6(c.code);
  nodes[code] = [c.name, 2, pcode];
  stat.city++;
});

areas.forEach((a) => {
  const ccode = pad6(a.cityCode);
  if (!nodes[ccode]) return;
  const code = pad6(a.code);
  nodes[code] = [a.name, 3, ccode];
  stat.district++;
});

console.log(`归一化：省 ${stat.province} / 市 ${stat.city} / 区县 ${stat.district} / 合计 ${Object.keys(nodes).length}`);

/* ------------------------------------------------------------------ *
 * 2) 后端 PHP 表
 * ------------------------------------------------------------------ */

const phpStr = (s) => `'${String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`;
const codes = Object.keys(nodes).sort();

const php = [
  '<?php',
  'declare(strict_types=1);',
  '',
  '/**',
  ' * 省市区区划表（国标 GB/T 2260，统一 6 位码）',
  ' *',
  ' * ⚠️ 本文件由 scripts/gen-regions.mjs 从 china-division 自动生成，请勿手工编辑。',
  ' * ⚠️ 这是**系统基础地址库**，不含任何上游私有编码。',
  ` * 条目：${codes.length}（省 ${stat.province} / 市 ${stat.city} / 区县 ${stat.district}）`,
  ' *',
  ' * 结构：6位码 => [名称, 层级(1省2市3区县), 上级6位码]',
  ' */',
  'return [',
];
codes.forEach((code) => {
  const [name, level, parent] = nodes[code];
  php.push(`    ${phpStr(code)} => [${phpStr(name)}, ${level}, ${phpStr(parent)}],`);
});
php.push('];', '');

const phpTarget = resolve(root, 'app/service/data/regions.php');
mkdirSync(dirname(phpTarget), { recursive: true });
writeFileSync(phpTarget, php.join('\n'), 'utf8');
console.log(`✅ ${phpTarget}`);

/* ------------------------------------------------------------------ *
 * 3) 前端 JSON（树结构）
 * ------------------------------------------------------------------ */

/** 简称：北京市→北京，内蒙古自治区→内蒙古 */
const shortName = (name) =>
  name.replace(/(省|市|特别行政区|壮族自治区|回族自治区|维吾尔自治区|自治区)+$/u, '') || name;

const citiesByProvince = {};
cities.forEach((c) => {
  const pcode = pad6(c.provinceCode);
  if (!nodes[pcode]) return;
  (citiesByProvince[pcode] = citiesByProvince[pcode] ?? []).push({
    code: pad6(c.code),
    name: c.name,
    short: shortName(c.name),
    children: [],
  });
});

// 区县挂到市下
const cityIndex = {};
Object.values(citiesByProvince).forEach((list) => {
  list.forEach((c) => {
    cityIndex[c.code] = c;
  });
});
areas.forEach((a) => {
  const ccode = pad6(a.cityCode);
  const target = cityIndex[ccode];
  if (!target) return;
  target.children.push({ code: pad6(a.code), name: a.name });
});

const tree = validProvinces
  .map((p) => {
    const code = pad6(p.code);
    return {
      code,
      name: p.name,
      short: shortName(p.name),
      children: citiesByProvince[code] ?? [],
    };
  })
  .filter((p) => p.children.length > 0);

const json = JSON.stringify(tree);
const jsonTarget = resolve(root, 'public/storage/regions.json');
mkdirSync(dirname(jsonTarget), { recursive: true });
writeFileSync(jsonTarget, json, 'utf8');
console.log(`✅ ${jsonTarget}${(json.length / 1024).toFixed(0)} KB）`);

/* ------------------------------------------------------------------ *
 * 4) 自检：抽几个已知点验证
 * ------------------------------------------------------------------ */

const checks = [
  ['110000', '北京市', 1],
  ['110100', '市辖区', 2],
  ['110101', '东城区', 3],
  ['510000', '四川省', 1],
  ['510100', '成都市', 2],
  ['510107', '武侯区', 3],
  ['440300', '深圳市', 2],
];
console.log('\n自检：');
let ok = true;
checks.forEach(([code, name, level]) => {
  const n = nodes[code];
  const pass = n && n[0] === name && n[1] === level;
  if (!pass) ok = false;
  console.log(`  ${pass ? '✓' : '✗'} ${code} → ${n ? `${n[0]} (L${n[1]})` : 'MISSING'}  期望 ${name} (L${level})`);
});
if (!ok) {
  console.error('\n自检失败');
  process.exit(1);
}
console.log('\n全部通过');
