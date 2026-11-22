/**
 * 人机验证（前端统一封装）
 *
 * 后端按 settings.login_protect.captcha_provider 下发 provider，
 * 这里负责：按 provider 加载对应 SDK / 求解 PoW / 渲染 GD 图片，
 * 成功后向后端换一个一次性 token（Ticket），供登录或发短信接口消费。
 *
 * 对业务代码的承诺：调用 `solve()` 即可拿到 token，不需要关心是哪家厂商。
 */
import axios from 'axios';

export interface CaptchaConfig {
  enabled: boolean;
  provider: 'none' | 'pow' | 'gd' | 'geetest' | 'aliyun' | 'tencent';
  /** PoW */
  challenge?: string;
  salt?: string;
  difficulty?: number;
  expires_in?: number;
  /** GD */
  captcha_id?: string;
  image_url?: string;
  /** 极验（与 GD 的 captcha_id 区分，避免同名字段歧义） */
  gt_captcha_id?: string;
  /** 阿里云 */
  prefix?: string;
  scene_id?: string;
  /** 腾讯云 */
  captcha_app_id?: string;
  /** 后端是否发生回退（配置的厂商未配置完整） */
  fell_back?: boolean;
  guard_enabled?: boolean;
}

/** 取当前启用的验证方式与初始化参数 */
export async function getCaptchaConfig(): Promise<CaptchaConfig> {
  const r = await axios.get<never, { code: number; msg: string; data: CaptchaConfig }>(
    '/admin/captcha/config',
  );
  return r.data;
}

/** 用 solver 的产物换一次性 token */
export async function exchangeToken(payload: Record<string, any>): Promise<string> {
  const r = await axios.post<never, { code: number; msg: string; data: { token: string } }>(
    '/admin/captcha/verify',
    { payload },
  );
  return r.data.token;
}

/* ------------------------------------------------------------------ PoW */

/**
 * PoW 求解：找 nonce 使 sha256(salt + nonce) 前缀有 difficulty 个 '0'
 *
 * 用 Web Crypto 异步算，每 2000 次让出主线程一次，
 * 避免难度调高时阻塞 UI（页面卡住用户会以为死机）。
 */
async function solvePow(salt: string, difficulty: number): Promise<number> {
  const target = '0'.repeat(Math.max(2, Math.min(6, difficulty)));
  const enc = new TextEncoder();
  let nonce = 0;

  // 无 Web Crypto（极老浏览器/非 https）时退化为同步简单实现
  const subtle = globalThis.crypto?.subtle;
  if (!subtle) {
    const { sha256Hex } = await import('./sha256');
    for (;;) {
      if (sha256Hex(salt + nonce).startsWith(target)) return nonce;
      nonce += 1;
    }
  }

  for (;;) {
    const buf = await subtle.digest('SHA-256', enc.encode(salt + nonce));
    const hex = Array.from(new Uint8Array(buf))
      .map((b) => b.toString(16).padStart(2, '0'))
      .join('');
    if (hex.startsWith(target)) return nonce;
    nonce += 1;

    // 每 2000 次让出一次，保证页面可交互
    if (nonce % 2000 === 0) {
      await new Promise((r) => setTimeout(r, 0));
    }
    // 安全阀：难度配置异常时不无限算
    if (nonce > 20_000_000) throw new Error('验证计算超时，请刷新重试');
  }
}

/* --------------------------------------------------------- 各厂商 SDK */

const scriptCache = new Map<string, Promise<void>>();

function loadScript(src: string): Promise<void> {
  if (scriptCache.has(src)) return scriptCache.get(src)!;
  const p = new Promise<void>((resolve, reject) => {
    const s = document.createElement('script');
    s.src = src;
    s.async = true;
    s.onload = () => resolve();
    s.onerror = () => reject(new Error('验证组件加载失败，请检查网络'));
    document.head.appendChild(s);
  });
  scriptCache.set(src, p);
  return p;
}

/** 极验 v4：弹滑块，成功回调给四个字段 */
async function solveGeetest(captchaId: string): Promise<Record<string, any>> {
  await loadScript('https://static.geetest.com/v4/gt4.js');
  const w = window as any;
  return new Promise((resolve, reject) => {
    w.initGeetest4(
      {
        captchaId,
        product: 'bind',
        language: 'zho',
        riskType: 'slide',
      },
      (captcha: any) => {
        captcha.onSuccess(() => {
          const r = captcha.getValidate();
          if (!r) return reject(new Error('验证失败，请重试'));
          return resolve({
            lot_number: r.lot_number,
            captcha_output: r.captcha_output,
            pass_token: r.pass_token,
            gen_time: r.gen_time,
          });
        });
        captcha.onError(() => reject(new Error('验证组件异常，请刷新重试')));
        captcha.showBox();
        captcha.showCaptcha();
      },
    );
  });
}

/** 阿里云验证码 2.0：无痕，回调里拿 CaptchaVerifyParam */
async function solveAliyun(prefix: string, sceneId: string): Promise<Record<string, any>> {
  if (!prefix) throw new Error('阿里云验证码未配置 prefix');
  await loadScript(`https://o.alicdn.com/captcha-frontend/aliyunCaptcha/AliyunCaptcha.js`);
  const w = window as any;
  if (typeof w.initAliyunCaptcha !== 'function') {
    throw new Error('阿里云验证组件未加载');
  }
  return new Promise((resolve, reject) => {
    w.initAliyunCaptcha({
      SceneId: sceneId,
      prefix,
      mode: 'popup',
      element: '#aliyun-captcha-host',
      button: '#aliyun-captcha-btn',
      captchaVerifyCallback: async (captchaVerifyParam: string) => {
        // 回调必须同步返回 { captchaResult, bizResult }
        try {
          resolve({ captcha_verify_param: captchaVerifyParam });
          return { captchaResult: true, bizResult: true };
        } catch {
          return { captchaResult: true, bizResult: false };
        }
      },
      onBizResultCallback: () => undefined,
      getInstance: () => undefined,
      slideStyle: { width: 360, height: 40 },
      language: 'cn',
      timeout: 10000,
      onError: (e: any) => reject(new Error(e?.msg || '阿里云验证失败')),
    });
  });
}

/** 腾讯云：弹滑块，回调给 ticket/randstr */
async function solveTencent(appId: string): Promise<Record<string, any>> {
  await loadScript('https://turing.captcha.qcloud.com/TCaptcha.js');
  const w = window as any;
  return new Promise((resolve, reject) => {
    const captcha = new w.TencentCaptcha(appId, (res: any) => {
      if (res.ret === 0) {
        resolve({ ticket: res.ticket, randstr: res.randstr });
      } else {
        reject(new Error('验证未通过或已取消'));
      }
    });
    captcha.show();
  });
}

/* ------------------------------------------------------------- 统一入口 */

/**
 * 完成一次人机验证，返回可直接给登录/发短信接口的 token
 *
 * @param cfg        后端下发的配置（getCaptchaConfig 的返回）
 * @param gdCode     仅 provider=gd 时必传：用户输入的字符
 */
export async function solveCaptcha(cfg: CaptchaConfig, gdCode?: string): Promise<string> {
  if (!cfg.enabled || cfg.provider === 'none') {
    // 全局关闭：不需要 token，返回空串由后端判断
    return '';
  }

  switch (cfg.provider) {
    case 'pow': {
      const salt = String(cfg.salt ?? '');
      const diff = Number(cfg.difficulty ?? 4);
      if (!salt) throw new Error('验证参数缺失，请刷新重试');
      const nonce = await solvePow(salt, diff);
      return exchangeToken({ challenge: cfg.challenge, nonce });
    }

    case 'gd': {
      if (!gdCode) throw new Error('请输入图形验证码');
      return exchangeToken({ captcha_id: cfg.captcha_id, code: gdCode });
    }

    case 'geetest': {
      // 极验的 captcha_id 复用字段名，命名冲突时由后端区分
      const id = String(cfg.gt_captcha_id ?? '');
      const payload = await solveGeetest(id);
      return exchangeToken(payload);
    }

    case 'aliyun': {
      const payload = await solveAliyun(String(cfg.prefix ?? ''), String(cfg.scene_id ?? ''));
      return exchangeToken(payload);
    }

    case 'tencent': {
      const payload = await solveTencent(String(cfg.captcha_app_id ?? ''));
      return exchangeToken(payload);
    }

    default:
      throw new Error('未知的验证方式');
  }
}

/** 是否需要用户交互（GD 要输入、其它多为无感/弹窗） */
export function needsManualInput(cfg: CaptchaConfig | null): boolean {
  return cfg?.provider === 'gd';
}
