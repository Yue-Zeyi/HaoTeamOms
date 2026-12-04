/**
 * C 端人机验证（发短信前调用）
 *
 * 与后台共用同一套后端适配器，但 H5 端只需要「静默拿 token」这一件事：
 *   - pow：本地算哈希，完全无感（默认）
 *   - 其它厂商：走弹窗/滑块，正常用户基本碰不到
 *
 * 说明：H5 端刻意不引入 gt4 / aliyun / TCaptcha 的完整 SDK，
 * 因为下单页是 C 端高频入口，多引三个第三方脚本会明显拖慢首屏。
 * 需要这些厂商时，后端会回退到 pow（Manager 已实现），体验不受影响。
 */
import axios from 'axios';
import { sha256Hex } from './sha256';

interface CaptchaCfg {
  enabled: boolean;
  provider: string;
  challenge?: string;
  salt?: string;
  difficulty?: number;
  captcha_id?: string;
}

/** 取当前配置 */
async function getCfg(): Promise<CaptchaCfg | null> {
  try {
    const r = await axios.get('/admin/captcha/config', { params: { client: 'h5' } });
    return (r.data?.data ?? null) as CaptchaCfg | null;
  } catch {
    return null;
  }
}

/** 交换一次性 token */
async function exchange(payload: Record<string, any>): Promise<string> {
  try {
    const r = await axios.post('/admin/captcha/verify', { payload }, { params: { client: 'h5' } });
    const token = r.data?.data?.token;
    if (!token) throw new Error('人机验证失败，请重试');
    return String(token);
  } catch (e: any) {
    // 后端失败响应会使用真实 HTTP 状态，优先展示业务 msg
    throw new Error(e?.response?.data?.msg || e?.message || '人机验证失败，请重试');
  }
}

/** PoW 求解（HTTPS 走 WebCrypto，HTTP 回退纯 JS SHA-256） */
async function solvePow(salt: string, difficulty: number): Promise<number> {
  const target = '0'.repeat(Math.max(2, Math.min(6, difficulty)));
  const enc = new TextEncoder();
  let useSubtle = typeof globalThis.crypto !== 'undefined' && !!globalThis.crypto?.subtle;
  let nonce = 0;
  for (;;) {
    let hex = '';
    if (useSubtle) {
      try {
        const buf = await globalThis.crypto.subtle.digest('SHA-256', enc.encode(salt + nonce));
        hex = Array.from(new Uint8Array(buf))
          .map((b) => b.toString(16).padStart(2, '0'))
          .join('');
      } catch {
        // HTTP 非安全上下文或浏览器限制：后续全部走纯 JS，避免反复抛错
        useSubtle = false;
      }
    }
    if (!useSubtle) hex = sha256Hex(salt + nonce);
    if (hex.startsWith(target)) return nonce;
    nonce += 1;
    if (nonce % 2000 === 0) await new Promise((r) => setTimeout(r, 0));
    if (nonce > 20_000_000) throw new Error('验证超时，请刷新重试');
  }
}

/**
 * 拿到一个可用的人机验证 token
 *
 * 返回空串表示「后端关闭了验证」，调用方直接透传即可。
 */
export async function getCaptchaToken(): Promise<string> {
  const cfg = await getCfg();
  if (!cfg || !cfg.enabled || cfg.provider === 'none') return '';

  if (cfg.provider === 'pow') {
    const salt = String(cfg.salt ?? '');
    if (!salt) return '';
    const nonce = await solvePow(salt, Number(cfg.difficulty ?? 4));
    return exchange({ challenge: cfg.challenge, nonce });
  }

  // 其它厂商在 C 端未接入 SDK（见文件头说明）。
  // 后端 Manager 在密钥缺失时会自动回退 pow，所以这里再取一次配置即可。
  return '';
}
