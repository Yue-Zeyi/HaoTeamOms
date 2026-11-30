/**
 * C 端店铺路径参数（开发阶段新规则，不兼容旧 ?u= 链接）
 *
 *   /site/s/{shop}                          店铺首页
 *   /site/s/{shop}/c/{channel}              渠道入口
 *   /site/s/{shop}/product/{id}             商品详情
 *   /site/s/{shop}/order/{id}               下单页
 */

const SHOP_RE = /^[a-z0-9_-]{1,16}$/;
const STORAGE_SHOP = 'hz_shop_nav';
const STORAGE_CHANNEL = 'hz_shop_channel';

export interface PromoParams {
  /** 店铺公开入口码 */
  user: string;
  /** 销售渠道码，可为空 */
  channel: string;
}

export function promoOf(params: Record<string, any> | undefined | null): PromoParams {
  const shop = String((params?.shop ?? '') as string).toLowerCase().trim();
  const channel = String((params?.channel ?? '') as string).toLowerCase().trim();
  return {
    user: SHOP_RE.test(shop) ? shop : '',
    channel: SHOP_RE.test(channel) ? channel : '',
  };
}

/** 从当前路径解析，兼容 /site/s/{shop}、/site/s/{shop}/c/{channel} 及其子页 */
export function promoFromLocation(): PromoParams {
  const m = location.pathname.match(/^\/site\/s\/([^/]+)(?:\/c\/([^/]+))?/);
  return promoOf({ shop: m?.[1] ?? '', channel: m?.[2] ?? '' });
}

/** 记录最近一次店铺上下文，仅用于支付/结果页返回首页，不作为鉴权 */
export function saveShopNav(promo: PromoParams): void {
  try {
    // 必须同步覆盖/清空：否则从带渠道的店铺切到另一个店铺时，
    // 支付/结果页返回会错误地把旧渠道拼到新店铺路径上。
    if (promo.user) localStorage.setItem(STORAGE_SHOP, promo.user);
    else localStorage.removeItem(STORAGE_SHOP);
    if (promo.channel) localStorage.setItem(STORAGE_CHANNEL, promo.channel);
    else localStorage.removeItem(STORAGE_CHANNEL);
  } catch {
    /* 隐私模式忽略 */
  }
}

export function savedShopNav(): PromoParams {
  try {
    return promoOf({
      shop: localStorage.getItem(STORAGE_SHOP) || '',
      channel: localStorage.getItem(STORAGE_CHANNEL) || '',
    });
  } catch {
    return { user: '', channel: '' };
  }
}

/** 生成店铺路由对象：channel 有值时使用 xxxChannel 路由 */
export function shopRoute(
  kind: 'home' | 'detail' | 'order',
  params: Record<string, any>,
  promo: PromoParams,
): { name: string; params: Record<string, any> } {
  const channel = promo.channel;
  const name = `${kind}${channel ? 'Channel' : ''}`;
  const routeParams: Record<string, any> = { ...params, shop: promo.user };
  if (channel) routeParams.channel = channel;
  return { name, params: routeParams };
}

/** 生成对外绝对链接（分享/二维码/海报） */
export function shopPath(
  kind: 'home' | 'detail' | 'order',
  promo: PromoParams,
  id?: number | string,
): string {
  const base = promo.user ? `/site/s/${encodeURIComponent(promo.user)}` : '/site';
  const channel = promo.channel ? `/c/${encodeURIComponent(promo.channel)}` : '';
  if (kind === 'home') return `${base}${channel}`;
  const tail = kind === 'detail' ? `/product/${id}` : `/order/${id}`;
  return `${base}${channel}${tail}`;
}

export function shopUrl(
  kind: 'home' | 'detail' | 'order',
  promo: PromoParams,
  id?: number | string,
): string {
  return `${location.origin}${shopPath(kind, promo, id)}`;
}

/** 支付/结果页等无店铺路径页面返回首页 */
export function homeRoute(): { name: string; params?: Record<string, any> } {
  const promo = savedShopNav();
  if (!promo.user) return { name: 'gate' };
  return shopRoute('home', {}, promo);
}
