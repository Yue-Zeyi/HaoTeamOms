import { defineStore } from 'pinia';

interface BrandState {
  siteName: string;
  siteLogo: string;
  siteUrl: string;
  h5Footer: string;
  loaded: boolean;
}

/**
 * 品牌信息（系统名称 / Logo / 页脚）
 *
 * 存 settings 表，后台「系统设置 → 基础信息」可改；
 * 管理端 navbar、footer、登录页统一从这里取，代码里不硬编码品牌名。
 *
 * 注意：用原生 fetch 而非 axios —— 品牌接口免登录，
 * 走 axios 会被响应拦截器当成 401 弹「登录失效」，登录页尤其明显。
 */
export const useBrandStore = defineStore('brand', {
  state: (): BrandState => ({
    siteName: '',
    siteLogo: '',
    siteUrl: '',
    h5Footer: '',
    loaded: false,
  }),

  getters: {
    /** 系统名称（未配置时回退到默认） */
    displayName(state: BrandState): string {
      return state.siteName || '号卡极团Mini';
    },
    displayLogo(state: BrandState): string {
      // 未配置时回退到系统内置默认 logo（public/storage/brand/logo.png）
      return state.siteLogo || '/storage/brand/logo.png';
    },
    footerText(state: BrandState): string {
      return state.h5Footer || state.siteName || '号卡极团Mini';
    },
  },

  actions: {
    async load(force = false) {
      if (this.loaded && !force) return;
      try {
        const resp = await fetch('/admin/setting/brand', {
          headers: { Accept: 'application/json' },
        });
        const json = await resp.json();
        if (json?.code === 0 && json.data) {
          this.siteName = String(json.data.site_name ?? '');
          this.siteLogo = String(json.data.site_logo ?? '');
          this.siteUrl = String(json.data.site_url ?? '');
          this.h5Footer = String(json.data.h5_footer ?? '');
          this.loaded = true;
          return;
        }
      } catch {
        // 静默，用默认值
      }
      this.loaded = true;
    },

    setBrand(siteName: string, siteLogo: string, siteUrl = '', h5Footer = '') {
      this.siteName = siteName;
      this.siteLogo = siteLogo;
      if (siteUrl !== '') this.siteUrl = siteUrl;
      this.h5Footer = h5Footer;
      this.loaded = true;
    },
  },
});

export default useBrandStore;
