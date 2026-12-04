/**
 * 复制文本（HTTP 站点兼容）
 *
 * navigator.clipboard 只在安全上下文（HTTPS / localhost）可用，
 * 项目常用 HTTP 域名，必须保留 execCommand 降级。
 */
export async function writeClipboard(value: unknown): Promise<boolean> {
  const text = String(value ?? '').trim();
  if (text === '') return false;

  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    /* 非安全上下文或用户未授权，继续降级 */
  }

  try {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    ta.style.top = '0';
    document.body.appendChild(ta);
    ta.select();
    ta.setSelectionRange(0, ta.value.length);
    const ok = document.execCommand('copy');
    document.body.removeChild(ta);
    return ok;
  } catch {
    return false;
  }
}
