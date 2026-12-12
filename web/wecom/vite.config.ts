import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
  base: '/wecom/',
  plugins: [vue()],
  server: {
    port: 5175,
    proxy: {
      '/admin': 'http://127.0.0.1:8300',
      '/h5': 'http://127.0.0.1:8300',
      '/storage': 'http://127.0.0.1:8300',
    },
  },
  build: {
    outDir: '../../public/wecom',
    emptyOutDir: false,
  },
});
