// 管理端构建后处理：生成 no-cache 的 index.php 壳
// 原因：PHP 内置服务器对目录请求（/manage/）优先服务 index.php；
// 直接静态服务 index.html 无缓存头 → 浏览器缓存旧版 → 重建后 chunk 404 → 白屏。
import { writeFileSync, copyFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../../../');
const outDir = resolve(root, 'public/manage');

// 拷贝 index.html（vite 已输出，这里确保存在）
copyFileSync(resolve(outDir, 'index.html'), resolve(outDir, 'index.html'));

// no-cache 壳：readfile 输出真正的 index.html，强制浏览器每次校验
const shell = `<?php
// 构建自动生成：SPA 壳文件（no-cache），勿手改
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
readfile(__DIR__ . '/index.html');
`;

writeFileSync(resolve(outDir, 'index.php'), shell);

// 清理 3 天前的旧 chunk（留存期内旧页面正常加载，避免部署期白屏）
import { readdirSync, statSync, unlinkSync } from 'node:fs';
import { join } from 'node:path';
const assetsDir = resolve(outDir, 'assets');
const cutoff = Date.now() - 3 * 86400_000;
let removed = 0;
try {
  for (const f of readdirSync(assetsDir)) {
    const fp = join(assetsDir, f);
    if (statSync(fp).mtimeMs < cutoff) { unlinkSync(fp); removed++; }
  }
} catch {}
console.log(`admin postbuild: index.php shell ok, stale chunks removed=${removed}`);
