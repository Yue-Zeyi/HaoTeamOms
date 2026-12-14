import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import { resolve } from 'node:path';
import { readFileSync } from 'node:fs';

// 版本号在构建时从根目录 version.json 注入，避免页面写死后与发布版本脱节
const appVersion = (() => {
  try {
    const meta = JSON.parse(readFileSync(resolve(__dirname, '../../version.json'), 'utf-8'));
    return String(meta.version || '');
  } catch {
    return '';
  }
})();

// 移动端管理端：挂在 /m/，产物输出到后端 public/m
export default defineConfig({
  base: '/m/',
  define: {
    __APP_VERSION__: JSON.stringify(appVersion),
  },
  plugins: [vue()],
  resolve: {
    alias: { '@': resolve(__dirname, 'src') },
  },
  build: {
    outDir: resolve(__dirname, '../../public/m'),
    // 不清空：与项目其它 SPA 一致，避免旧版本内导航 404
    emptyOutDir: false,
  },
  server: {
    port: 5175,
    proxy: {
      '/admin': { target: 'http://127.0.0.1:8300', changeOrigin: true },
    },
  },
});
