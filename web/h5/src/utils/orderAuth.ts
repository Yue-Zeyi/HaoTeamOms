/**
 * C 端订单访问凭证的本地存储
 *
 * - query token：短信验证后签发，默认 30 天；存 localStorage，刷新/重开浏览器仍有效
 * - order token：绑定单笔订单，下单后或查单后换取；存 sessionStorage，关闭标签页即失效
 *
 * token 本身是签名 JWT，前端只负责保存和过期判断，不解析其中的手机号。
 */
export interface QueryAuth {
  phone: string;
  token: string;
  expires_at: string;
}

const AUTH_KEY = 'hz_order_auth_v1';
const ORDER_KEY = 'hz_order_token_v1_';

const canUseStorage = (kind: 'localStorage' | 'sessionStorage'): boolean => {
  try {
    const s = window[kind];
    const k = '__hz_probe__';
    s.setItem(k, '1');
    s.removeItem(k);
    return true;
  } catch {
    return false;
  }
};

const isFuture = (value: string | undefined): boolean => {
  if (!value) return true; // 没有过期时间时交给服务端判断
  const t = new Date(value.replace(/-/g, '/')).getTime();
  return !Number.isFinite(t) || t > Date.now();
};

export function readQueryAuth(): QueryAuth | null {
  if (!canUseStorage('localStorage')) return null;
  try {
    const raw = localStorage.getItem(AUTH_KEY);
    if (!raw) return null;
    const data = JSON.parse(raw) as QueryAuth;
    if (!data?.phone || !data?.token || !isFuture(data.expires_at)) {
      localStorage.removeItem(AUTH_KEY);
      return null;
    }
    return data;
  } catch {
    return null;
  }
}

export function getQueryToken(phone: string): string {
  const auth = readQueryAuth();
  return auth && auth.phone === phone ? auth.token : '';
}

export function saveQueryAuth(phone: string, token: string, expiresAt: string): void {
  if (!canUseStorage('localStorage')) return;
  try {
    localStorage.setItem(AUTH_KEY, JSON.stringify({ phone, token, expires_at: expiresAt }));
  } catch {
    /* 隐私模式忽略 */
  }
}

export function clearQueryAuth(): void {
  if (!canUseStorage('localStorage')) return;
  try {
    localStorage.removeItem(AUTH_KEY);
  } catch {
    /* 忽略 */
  }
}

export function saveOrderToken(orderNo: string, token: string, expiresAt: string): void {
  if (!canUseStorage('sessionStorage')) return;
  try {
    sessionStorage.setItem(
      ORDER_KEY + orderNo,
      JSON.stringify({ token, expires_at: expiresAt }),
    );
  } catch {
    /* 忽略 */
  }
}

export function getOrderToken(orderNo: string): string {
  if (!canUseStorage('sessionStorage')) return '';
  try {
    const raw = sessionStorage.getItem(ORDER_KEY + orderNo);
    if (!raw) return '';
    const data = JSON.parse(raw) as { token?: string; expires_at?: string };
    if (!data?.token || !isFuture(data.expires_at)) {
      sessionStorage.removeItem(ORDER_KEY + orderNo);
      return '';
    }
    return data.token;
  } catch {
    return '';
  }
}

export function clearOrderToken(orderNo: string): void {
  if (!canUseStorage('sessionStorage')) return;
  try {
    sessionStorage.removeItem(ORDER_KEY + orderNo);
  } catch {
    /* 忽略 */
  }
}
