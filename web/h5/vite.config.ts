import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
  // C 端挂在站点根路径 /；产物输出 public/site，index.html 由 postbuild 拷到 public/
  base: '/site/',
  plugins: [vue()],
  server: {
    port: 5174,
    proxy: {
      '/h5': 'http://127.0.0.1:8300',
      '/storage': 'http://127.0.0.1:8300',
    },
  },
  build: {
    outDir: '../../public/site',
    emptyOutDir: false, // 保留旧 chunk，部署期旧页面不白屏
  },
});
