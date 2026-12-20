import { wechatJssdkConfig } from '../api';

export interface WechatShareData {
  title: string;
  desc: string;
  link: string;
  imgUrl: string;
}

let sdkPromise: Promise<boolean> | null = null;
let lastUrl = '';

const isWechat = (): boolean => /micromessenger/i.test(navigator.userAgent);

const loadSdk = (): Promise<boolean> => {
  if ((window as any).wx) return Promise.resolve(true);
  if (sdkPromise) return sdkPromise;
  sdkPromise = new Promise((resolve) => {
    const script = document.createElement('script');
    script.src = 'https://res.wx.qq.com/open/js/jweixin-1.6.0.js';
    script.async = true;
    script.onload = () => resolve(Boolean((window as any).wx));
    script.onerror = () => resolve(false);
    document.head.appendChild(script);
    // JS-SDK 是增强能力，加载超时直接放弃，不阻塞页面
    window.setTimeout(() => resolve(Boolean((window as any).wx)), 4000);
  });
  return sdkPromise;
};

const absolute = (url: string, base?: string): string => {
  const u = String(url || '').trim();
  if (u === '') return '';
  if (/^https?:\/\//i.test(u)) return u;
  const origin = /^https?:\/\//i.test(String(base || '').trim())
    ? String(base).trim().replace(/\/+$/, '')
    : location.origin;
  return `${origin}${u.startsWith('/') ? '' : '/'}${u}`;
};

/**
 * 初始化微信分享卡片
 *
 * 未配置公众号 / 非微信 / 任何一步失败都静默返回，页面继续使用微信默认卡片。
 */
export async function initWechatShare(data: WechatShareData, enabled?: boolean): Promise<void> {
  const cfg = (window as any).__SITE_CONFIG__ ?? {};
  const allowed = enabled ?? Boolean(cfg.wechat_share?.enabled);
  if (!isWechat() || !allowed) return;

  try {
    if (!(await loadSdk())) return;
    const url = location.href.split('#')[0];
    lastUrl = url;
    const res = await wechatJssdkConfig(url);
    const c = res.data;
    if (!c?.enabled || !c.appId || !c.timestamp || !c.nonceStr || !c.signature) return;

    const wx = (window as any).wx;
    wx.config({
      debug: false,
      appId: c.appId,
      timestamp: c.timestamp,
      nonceStr: c.nonceStr,
      signature: c.signature,
      jsApiList: c.jsApiList ?? ['updateAppMessageShareData', 'updateTimelineShareData'],
    });

    wx.ready(() => {
      const title = String(data.title || cfg.site_name || '').slice(0, 100);
      const desc = String(data.desc || cfg.h5_slogan || '').slice(0, 200);
      const base = String(cfg.site_url || '').trim();
      const link = absolute(data.link, base);
      const imgUrl = absolute(data.imgUrl || cfg.wechat_share?.image || cfg.site_logo || '/storage/brand/logo.png', base);
      const payload = { title, desc, link, imgUrl };
      if (typeof wx.updateAppMessageShareData === 'function') {
        wx.updateAppMessageShareData(payload);
      }
      if (typeof wx.updateTimelineShareData === 'function') {
        wx.updateTimelineShareData({ title, link, imgUrl });
      }
    });

    // 失败交给微信默认卡片，不影响页面
    wx.error(() => undefined);
  } catch {
    /* 静默降级 */
  }
}

/** 当前页面 URL 是否已改变（SPA 切页后用于重新初始化） */
export const wechatShareUrlChanged = (): boolean => location.href.split('#')[0] !== lastUrl;
