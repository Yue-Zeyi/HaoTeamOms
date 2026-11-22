// 构建后处理：C 端 index.html 拷到 public 根（根路径 / 托管）
import { copyFileSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../../../');
const src = resolve(root, 'public/site/index.html');
const dst = resolve(root, 'public/index.html');
copyFileSync(src, dst);
// 根路径访问时资源带 /site/ 前缀（vite base 已处理），无需改写
let html = readFileSync(dst, 'utf8');
if (!html.includes('/site/')) {
  html = html.replace(/(src|href)="(assets\/)/g, '$1="/site/$2');
  writeFileSync(dst, html);
}
console.log('postbuild: public/index.html updated');
