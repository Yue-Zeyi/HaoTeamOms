#!/usr/bin/env node
/**
 * 生成后端省市行政区划对照表
 *
 * 数据源：china-division（与前端 web/admin、web/h5 依赖的同一份包）
 * 输出：app/service/data/regions.php
 *
 * 为什么生成而不是手写：
 *   全国 31 省 ~340 个地级市，手写必然出错；而且前后端必须用同一套编码，
 *   否则「后台勾了成都市、C 端提交成都市」会因为编码不一致判定为不可发。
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

/** 港澳台不参与发卡 */
const SKIP = ['台湾省', '香港特别行政区', '澳门特别行政区'];

/** 省名 → { code, cities: { 市名 → 市编码 } } */
const out = {};
provinces
  .filter((p) => !SKIP.includes(p.name))
  .forEach((p) => {
    out[p.name] = { code: p.code, cities: {} };
  });

cities.forEach((c) => {
  const p = provinces.find((x) => x.code === c.provinceCode);
  if (!p || SKIP.includes(p.name)) return;
  out[p.name].cities[c.name] = c.code;
});

// 生成 PHP 数组字面量（比 json_decode 运行时开销小，且可被 opcache 缓存）
const phpStr = (s) => `'${String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`;

const lines = [];
lines.push('<?php');
lines.push('declare(strict_types=1);');
lines.push('');
lines.push('/**');
lines.push(' * 中国省市行政区划对照表（GB/T 2260）');
lines.push(' *');
lines.push(' * ⚠️ 本文件由 scripts/gen-regions.mjs 从 china-division 自动生成，请勿手工编辑。');
lines.push(' *');
lines.push(' * 数据源与前端同源（web/admin 与 web/h5 依赖同一个 china-division 包），');
lines.push(' * 保证「后台勾选的可发地区」与「C 端提交的收货地址」使用同一套编码。');
lines.push(' *');
lines.push(' * 结构：省名 => [code => 省编码, cities => [市名 => 市编码]]');
lines.push(' * 更新时机：china-division 升级后重跑本脚本（行政区划调整时会有新版）');
lines.push(' */');
lines.push('return [');

Object.entries(out).forEach(([pname, p]) => {
  lines.push(`    ${phpStr(pname)} => [`);
  lines.push(`        'code' => ${phpStr(p.code)},`);
  lines.push('        \'cities\' => [');
  const entries = Object.entries(p.cities);
  entries.forEach(([cname, ccode], i) => {
    const comma = i === entries.length - 1 ? '' : ',';
    lines.push(`            ${phpStr(cname)} => ${phpStr(ccode)}${comma}`);
  });
  lines.push('        ],');
  lines.push('    ],');
});

lines.push('];');
lines.push('');

const target = resolve(root, 'app/service/data/regions.php');
mkdirSync(dirname(target), { recursive: true });
writeFileSync(target, lines.join('\n'), 'utf8');

const cityCount = Object.values(out).reduce((n, p) => n + Object.keys(p.cities).length, 0);
console.log(`已生成 ${target}`);
console.log(`  省级 ${Object.keys(out).length} 个 / 市级 ${cityCount} 个`);
