import { showToast } from 'vant';
import { writeClipboard } from './clipboard';

/** 复制客服联系方式，空值给明确提示 */
export async function copyServiceContact(value: unknown): Promise<void> {
  const text = String(value ?? '').trim();
  if (text === '') {
    showToast('暂未配置客服联系方式');
    return;
  }
  const ok = await writeClipboard(text);
  showToast(ok ? '客服联系方式已复制' : '复制失败，请长按手动复制');
}
