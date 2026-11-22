/**
 * Vue JSX 全局类型兜底（菜单组件在 script 中使用 JSX 渲染）
 */
declare global {
  namespace JSX {
    // eslint-disable-next-line @typescript-eslint/no-empty-interface
    interface Element {}
    // eslint-disable-next-line @typescript-eslint/no-empty-interface
    interface ElementClass {}
    interface IntrinsicElements {
      [elem: string]: any;
    }
    interface IntrinsicAttributes {
      [attr: string]: any;
    }
  }
}

export {};
