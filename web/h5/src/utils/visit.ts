import type { Router, RouteLocationNormalized } from 'vue-router';
import { promoOf } from './promo';

/**
 * C 端页面访问埋点
 *
 * 只统计 5 类页面：首页 / 产品详情 / 下单页 / 支付页 / 结果页。
 * 不记录 IP、UA、访客 ID，也不落明细；前端按路由切换收集事件，
 * 批量上报到 /h5/visit/report，由后端写入 visit_daily_stats 日聚合表。
 *
 * 归因（方式 1）：
 *   支付页 / 结果页的 URL 没有店铺路径 / 渠道码 / 产品 ID，
 *   因此把最近一次的产品 ID、店铺码、渠道码写入 sessionStorage，
 *   让支付页和结果页仍能归到正确产品 / 店铺 / 渠道。
 */

type PageType = 'home' | 'product' | 'order' | 'pay' | 'result';

interface VisitContext {
  pid: number;
  u: string;
  c: string;
}

interface VisitEvent {
  p: PageType;
  f: PageType | '';
  pid: number;
  u: string;
  c: string;
  t: number;
}

const CTX_KEY = 'hz_visit_ctx';
const LAST_KEY = 'hz_visit_last';
const REPORT_URL = '/h5/visit/report';
const BATCH_SIZE = 30;
const FLUSH_DELAY = 5000;

const queue: VisitEvent[] = [];
let flushTimer: ReturnType<typeof setTimeout> | undefined;
let flushing = false;

const PAGE_BY_NAME: Record<string, PageType> = {
  home: 'home',
  homeChannel: 'home',
  detail: 'product',
  detailChannel: 'product',
  order: 'order',
  orderChannel: 'order',
  pay: 'pay',
  result: 'result',
};

function readCtx(): VisitContext {
  try {
    const raw = sessionStorage.getItem(CTX_KEY);
    if (!raw) return { pid: 0, u: '', c: '' };
    const obj = JSON.parse(raw) as Partial<VisitContext>;
    return {
      pid: Number(obj?.pid) > 0 ? Number(obj.pid) : 0,
      u: typeof obj?.u === 'string' ? obj.u : '',
      c: typeof obj?.c === 'string' ? obj.c : '',
    };
  } catch {
    return { pid: 0, u: '', c: '' };
  }
}

function writeCtx(ctx: VisitContext): void {
  try {
    sessionStorage.setItem(CTX_KEY, JSON.stringify(ctx));
  } catch {
    /* 隐私模式 / 存储满：忽略，页面照常浏览 */
  }
}

function readLastPage(): PageType | '' {
  try {
    const v = sessionStorage.getItem(LAST_KEY) as PageType | null;
    return v && (Object.values(PAGE_BY_NAME) as string[]).includes(v) ? v : '';
  } catch {
    return '';
  }
}

function writeLastPage(page: PageType): void {
  try {
    sessionStorage.setItem(LAST_KEY, page);
  } catch {
    /* 忽略 */
  }
}

function pageOf(to: RouteLocationNormalized): PageType | '' {
  return PAGE_BY_NAME[String(to.name ?? '')] ?? '';
}

function toPositiveInt(v: unknown): number {
  const n = Number(Array.isArray(v) ? v[0] : v);
  return Number.isFinite(n) && n > 0 ? Math.floor(n) : 0;
}

/**
 * 每次路由变化都更新上下文（包括不计数的 /query /photo），
 * 这样从产品详情绕到其它页再进入支付/结果时，上下文不会丢。
 */
function updateContext(to: RouteLocationNormalized): void {
  const prev = readCtx();
  const promo = promoOf(to.params as Record<string, any>);
  const name = String(to.name ?? '');
  const isShopRoute = ['home', 'homeChannel', 'detail', 'detailChannel', 'order', 'orderChannel'].includes(name);

  // 产品详情和下单页的 :id 就是产品 ID；支付/结果页沿用最近一次产品
  const routeProductId =
    ['detail', 'detailChannel', 'order', 'orderChannel'].includes(name) ? toPositiveInt(to.params.id) : 0;

  // 店铺路由以路径为准：换了店铺（尤其是不带渠道的店铺）必须清掉旧渠道，
  // 不能 `promo.channel || prev.c` 把上一个店铺的渠道带过来。
  if (isShopRoute) {
    writeCtx({
      pid: routeProductId > 0 ? routeProductId : (name === 'home' || name === 'homeChannel' ? 0 : prev.pid),
      u: promo.user,
      c: promo.channel,
    });
    return;
  }

  // 支付/结果/查单/照片页没有店铺路径，沿用最近一次店铺上下文
  writeCtx({
    pid: routeProductId > 0 ? routeProductId : prev.pid,
    u: prev.u,
    c: prev.c,
  });
}

function trackPage(to: RouteLocationNormalized): void {
  const page = pageOf(to);
  if (!page) return;

  const ctx = readCtx();
  const last = readLastPage();
  const from: PageType | '' = last && last !== page ? last : '';

  writeLastPage(page);
  queue.push({
    p: page,
    f: from,
    pid: ctx.pid,
    u: ctx.u,
    c: ctx.c,
    t: Date.now(),
  });

  if (queue.length >= BATCH_SIZE) {
    flush(false);
  } else {
    schedule();
  }
}

function schedule(): void {
  if (flushTimer || !queue.length) return;
  flushTimer = setTimeout(() => {
    flushTimer = undefined;
    flush(false);
  }, FLUSH_DELAY);
}

function sendBatch(events: VisitEvent[], useBeacon: boolean): void {
  if (!events.length) return;
  const body = JSON.stringify({ events });

  if (useBeacon && typeof navigator.sendBeacon === 'function') {
    try {
      const blob = new Blob([body], { type: 'application/json' });
      if (navigator.sendBeacon(REPORT_URL, blob)) return;
    } catch {
      /* 回退 fetch */
    }
  }

  try {
    void fetch(REPORT_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body,
      keepalive: true,
      credentials: 'same-origin',
    }).catch(() => {
      /* 统计不是关键路径，失败静默丢弃 */
    });
  } catch {
    /* 忽略 */
  }
}

/**
 * 发送队列。useBeacon=true 用于 pagehide / 切后台，
 * 此时页面可能马上被冻结，fetch keepalive 不一定可靠。
 */
function flush(useBeacon: boolean): void {
  if (flushing) return;
  flushing = true;
  if (flushTimer) {
    clearTimeout(flushTimer);
    flushTimer = undefined;
  }
  try {
    while (queue.length) {
      sendBatch(queue.splice(0, BATCH_SIZE), useBeacon);
    }
  } finally {
    flushing = false;
  }
}

/** 在 main.ts 里 router 创建后、app.use(router) 之前调用 */
export function installVisitTracker(router: Router): void {
  let tracked = 0;

  router.afterEach((to) => {
    tracked++;
    updateContext(to);
    trackPage(to);
  });

  // 兜底：极少数情况下初始导航早于 afterEach 注册
  void router.isReady().then(() => {
    if (tracked === 0) {
      const current = router.currentRoute.value;
      updateContext(current);
      trackPage(current);
    }
  });

  window.addEventListener('pagehide', () => flush(true));
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') flush(true);
  });
}
