import { showSuccessToast, showToast } from 'vant';

/** 这些值复制出去没有意义，直接忽略（占位符 / 已清理标记） */
const NOISE = new Set(['', '—', '-', 'null', 'undefined', '[cleaned]']);

/**
 * 统一复制入口（列表、详情、产品页共用）
 *
 * 站点常用 HTTP 域名，Clipboard API 在非安全上下文不可用，
 * 必须保留 execCommand 降级，否则 http 下点了没反应。
 */
export async function copyText(value?: string | number | null, tip = '已复制'): Promise<boolean> {
  const text = String(value ?? '').trim();
  if (NOISE.has(text)) return false;
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(text);
    } else {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:1px;opacity:0;';
      ta.setAttribute('readonly', 'readonly');
      document.body.appendChild(ta);
      ta.select();
      ta.setSelectionRange(0, text.length);
      document.execCommand('copy');
      ta.remove();
    }
    showSuccessToast(tip);
    return true;
  } catch {
    showToast('复制失败，请长按选择');
    return false;
  }
}
