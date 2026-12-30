/**
 * 外链跳转工具
 *
 * 仅允许 http/https，拒绝 javascript:、data: 等危险协议；
 * 支持占位符 {order_no} / {order_id} / {spec_id}，值做 URL 编码。
 */
export function buildRedirectUrl(url: string | null | undefined, vars: Record<string, string | number | undefined> = {}): string {
  const raw = String(url ?? '').trim();
  if (!raw) return '';
  const replaced = raw.replace(/\{(order_no|order_id|spec_id)\}/g, (_m, key: string) => {
    const v = vars[key];
    return v === undefined || v === null ? '' : encodeURIComponent(String(v));
  });
  try {
    const parsed = new URL(replaced);
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return '';
    return parsed.toString();
  } catch {
    return '';
  }
}

export function openRedirectUrl(url: string): boolean {
  const safe = buildRedirectUrl(url);
  if (!safe) return false;
  window.location.href = safe;
  return true;
}
