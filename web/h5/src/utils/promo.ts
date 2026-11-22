/**
 * 推广参数透传（两个独立维度）
 *
 *   ?u=s1        推广用户（店铺标识码，admins.shop_code）
 *   ?c=xhs001    销售渠道（sales_channels.code）
 *
 * 两者可任意组合，互不依赖：
 *   ?u=s1&c=xhs001  用户 A 用小红书渠道推广
 *   ?u=s1           用户 A 分享默认店铺链接（无渠道）
 *   ?c=xhs001       公共投放链接（无归属人）
 *
 * 业务规则：**实时归因**，不缓存、不设有效期，哪个链接下单就归哪个。
 * 因此要求参数在每次路由跳转时都带上：
 *   首页 → 详情 → 下单 → 提交
 *
 * 所有跳转统一走 withPromo()，避免以后新增页面忘记携带。
 */

const PARAM_USER = 'u';
const PARAM_CHANNEL = 'c';

/** 校验格式，防止任意字符串透传 */
const isValid = (v: string, len: number) => new RegExp(`^[a-z0-9_-]{1,${len}}$`).test(v);

export interface PromoParams {
  /** 推广用户店铺标识码 */
  user: string;
  /** 销售渠道标识 */
  channel: string;
}

/** 从 query 或当前 URL 解析推广参数 */
export function promoOf(query: Record<string, any> | undefined | null): PromoParams {
  const u = String((query?.[PARAM_USER] ?? '') as string).toLowerCase().trim();
  const c = String((query?.[PARAM_CHANNEL] ?? '') as string).toLowerCase().trim();
  return {
    user: isValid(u, 16) ? u : '',
    channel: isValid(c, 32) ? c : '',
  };
}

/** 从当前 URL 解析（组件里没有 route 时的兜底） */
export function promoFromLocation(): PromoParams {
  return promoOf(Object.fromEntries(new URLSearchParams(location.search).entries()));
}

/**
 * 生成带推广参数的 query
 * @param query   现有 query
 * @param promo   推广参数；不传则从当前 URL 自动取
 */
export function withPromo(
  query: Record<string, any> = {},
  promo?: PromoParams | null,
): Record<string, any> {
  const p = promo ?? promoFromLocation();
  const out = { ...query };
  if (p.user) out[PARAM_USER] = p.user;
  if (p.channel) out[PARAM_CHANNEL] = p.channel;
  return out;
}

/** 生成完整推广链接（分享/复制用） */
export function linkWithPromo(path: string, promo: PromoParams): string {
  const parts: string[] = [];
  if (promo.user) parts.push(`${PARAM_USER}=${encodeURIComponent(promo.user)}`);
  if (promo.channel) parts.push(`${PARAM_CHANNEL}=${encodeURIComponent(promo.channel)}`);
  if (!parts.length) return path;
  const sep = path.includes('?') ? '&' : '?';
  return `${path}${sep}${parts.join('&')}`;
}
