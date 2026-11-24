import { defineStore } from 'pinia';

interface BrandState {
  siteName: string;
  siteLogo: string;
  siteUrl: string;
  h5Footer: string;
  /** ICP 备案号（如「湘ICP备2025106344号-3」），点击跳工信部备案系统 */
  siteIcp: string;
  loaded: boolean;
  /** logo 版本号：换图后 +1，用于给 favicon URL 加参数绕过浏览器缓存 */
  logoVersion: number;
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
    siteIcp: '',
    loaded: false,
    logoVersion: 0,
  }),

  getters: {
    /** 系统名称（未配置时回退到默认） */
    displayName(state: BrandState): string {
      return state.siteName || 'HaoTeam OMS';
    },
    displayLogo(state: BrandState): string {
      // 未配置时回退到系统内置默认 logo（public/storage/brand/logo.png）
      return state.siteLogo || '/storage/brand/logo.png';
    },
    footerText(state: BrandState): string {
      return state.h5Footer || state.siteName || 'HaoTeam OMS';
    },
    /** 备案号（空则不展示） */
    displayIcp(state: BrandState): string {
      return state.siteIcp;
    },
  },

  actions: {
    /**
     * 把品牌信息应用到浏览器（标题 + favicon）
     *
     * 只改 Pinia 是不够的：页面内文案会变，但浏览器标签页标题、
     * 收藏夹图标仍是静态 index.html 里写死的值，运营改完会觉得「没生效」。
     */
    applyToDocument() {
      const name = this.siteName || 'HaoTeam OMS';
      // 标题：路由守卫/页面切换如果自己改过 title，这里以品牌名为准重设一次
      document.title = name;

      // favicon 用站点 logo（浏览器会自动缩放，PNG 也可作为 icon）
      const logo = this.siteLogo || '/storage/brand/logo.png';
      const links = Array.from(
        document.querySelectorAll<HTMLLinkElement>('link[rel~="icon"]'),
      );
      if (links.length === 0) {
        const link = document.createElement('link');
        link.rel = 'icon';
        document.head.appendChild(link);
        links.push(link);
      }
      links.forEach((link) => {
        // 加版本参数，避免浏览器缓存旧图标
        link.href = `${logo}${logo.includes('?') ? '&' : '?'}v=${this.logoVersion}`;
        // 清掉 type，交给浏览器按实际内容识别
        link.removeAttribute('type');
      });
    },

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
          this.siteIcp = String(json.data.site_icp ?? '');
          this.loaded = true;
          this.applyToDocument();
          return;
        }
      } catch {
        // 静默，用默认值
      }
      this.loaded = true;
      this.applyToDocument();
    },

    setBrand(siteName: string, siteLogo: string, siteUrl = '', h5Footer = '') {
      // logo 换了就递增版本，favicon URL 随之变化，浏览器才肯重新拉图
      if (this.siteLogo !== siteLogo) this.logoVersion += 1;
      this.siteName = siteName;
      this.siteLogo = siteLogo;
      if (siteUrl !== '') this.siteUrl = siteUrl;
      this.h5Footer = h5Footer;
      this.loaded = true;
      this.applyToDocument();
    },
  },
});

export default useBrandStore;
