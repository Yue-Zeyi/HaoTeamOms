/// <reference types="vite/client" />

/** 构建时注入的系统版本号（来源：根目录 version.json） */
declare const __APP_VERSION__: string;

declare module '*.vue' {
  import type { DefineComponent } from 'vue';
  const component: DefineComponent<{}, {}, any>;
  export default component;
}
