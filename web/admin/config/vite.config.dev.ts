import { mergeConfig } from 'vite';
import eslint from 'vite-plugin-eslint';
import baseConfig from './vite.config.base';

export default mergeConfig(
  {
    mode: 'development',
    server: {
      open: false,
      port: 5173,
      fs: {
        strict: true,
      },
      // 后端 API 代理（TP8 开发服务 8300）
      proxy: {
        '/admin': 'http://127.0.0.1:8300',
        '/h5': 'http://127.0.0.1:8300',
        '/callback': 'http://127.0.0.1:8300',
        '/storage': 'http://127.0.0.1:8300',
      },
    },
    plugins: [
      eslint({
        cache: false,
        include: ['src/**/*.ts', 'src/**/*.tsx', 'src/**/*.vue'],
        exclude: ['node_modules'],
      }),
    ],
  },
  baseConfig
);
