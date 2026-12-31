<template>
  <van-pull-refresh v-model="refreshing" @refresh="onRefresh">
    <div class="page">
      <!-- 顶部数据卡 -->
      <div class="hero">
        <div class="hero-top">
          <div>
            <p class="hello">{{ greeting }}，{{ user.name || '你好' }}</p>
            <p class="date">{{ todayText }}</p>
          </div>
          <div class="hero-refresh" @click="load"><van-icon name="replay" size="17" color="#fff" /></div>
        </div>

        <div class="hero-main">
          <div class="hm-item">
            <span class="hm-label">今日订单</span>
            <b class="hm-value">{{ today.orders }}<small>单</small></b>
          </div>
          <div class="hm-split"></div>
          <div class="hm-item">
            <span class="hm-label">今日收款</span>
            <b class="hm-value">¥{{ today.amount }}<small>元</small></b>
          </div>
        </div>

        <div class="hero-foot">
          <span>本月 <b>{{ month.orders }}</b> 单</span>
          <span class="dot">·</span>
          <span>预估佣金 <b>¥{{ month.commission }}</b></span>
          <span v-if="monthGrowth !== null" class="growth" :class="monthGrowth >= 0 ? 'is-up' : 'is-down'">
            {{ monthGrowth >= 0 ? '+' : '' }}{{ monthGrowth }}%
          </span>
        </div>
      </div>

      <!-- 待办三卡 -->
      <div class="todo-grid">
        <div class="todo-card" v-for="t in todos" :key="t.label" @click="go(t.to)">
          <b class="todo-num" :style="{ color: t.count > 0 ? t.color : 'var(--ink-3)' }">{{ t.count }}</b>
          <span class="todo-label">{{ t.label }}</span>
        </div>
      </div>

      <!-- 趋势 -->
      <div class="card">
        <div class="card-title">
          <span>近 7 天订单</span>
          <span class="extra">合计 {{ trendTotal }} 单</span>
        </div>
        <div v-if="!trendTotal" class="trend-empty">近 7 天还没有订单，有新单后这里会显示趋势</div>
        <div class="trend" v-else>
          <div class="trend-avg" v-if="trendAvg > 0" :style="{ bottom: avgBottom }">
            <span>均 {{ trendAvg }}</span>
          </div>
          <div v-for="(d, i) in trend" :key="d.date" class="trend-col">
            <span class="trend-num">{{ d.count || '' }}</span>
            <div class="trend-bar" :class="{ 'is-today': i === trend.length - 1 }" :style="{ height: barHeight(d.count) }"></div>
            <span class="trend-label">{{ d.date }}</span>
          </div>
        </div>
      </div>

      <!-- 最近订单 -->
      <div class="card recent-card">
        <div class="card-title">
          <span>最近订单</span>
          <span class="extra" @click="go('/orders')">全部 ›</span>
        </div>
        <div v-for="o in recent" :key="o.id" class="recent" @click="openOrder(o)">
          <div class="recent-line1">
            <span class="recent-no mono">{{ o.order_no }}</span>
            <span class="tag" :class="statusClass(o.status)">{{ o.statusText || statusText(o.status) }}</span>
          </div>
          <div class="recent-line2">
            <span class="recent-name">{{ o.product_title || '—' }}</span>
            <b v-if="Number(o.pay_amount) > 0" class="price">¥{{ Number(o.pay_amount).toFixed(2) }}</b>
            <b v-else class="muted small">免费</b>
          </div>
        </div>
        <div v-if="!recent.length && !loading" class="empty-tip">暂无订单</div>
      </div>

      <OrderSheet v-model="sheetVisible" :order-id="currentId" @updated="load" />
    </div>
  </van-pull-refresh>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { get } from '@/api/request';
import { useUserStore } from '@/store/user';
import OrderSheet from '@/components/OrderSheet.vue';

const router = useRouter();
const user = useUserStore();

const loading = ref(false);
const refreshing = ref(false);
const today = reactive({ orders: 0, amount: 0 });
const month = reactive({ orders: 0, commission: 0 });
const monthGrowth = ref<number | null>(null);
const trend = ref<Array<{ date: string; count: number }>>([]);
const recent = ref<any[]>([]);
const counts = reactive({ pending: 0, abnormal: 0, follow: 0 });

const sheetVisible = ref(false);
const currentId = ref(0);

const trendTotal = computed(() => trend.value.reduce((s, d) => s + d.count, 0));
const trendMax = computed(() => Math.max(1, ...trend.value.map((d) => d.count)));
const trendAvg = computed(() => {
  const n = trend.value.length;
  return n ? Math.round((trendTotal.value / n) * 10) / 10 : 0;
});
const avgBottom = computed(() => {
  const pct = Math.min(96, Math.max(6, (trendAvg.value / trendMax.value) * 100));
  return `calc(${pct}% * 0.72 + 12px)`;
});

const greeting = computed(() => {
  const h = new Date().getHours();
  if (h < 6) return '夜深了';
  if (h < 12) return '上午好';
  if (h < 14) return '中午好';
  if (h < 18) return '下午好';
  return '晚上好';
});
const todayText = computed(() => {
  const d = new Date();
  const week = ['日', '一', '二', '三', '四', '五', '六'][d.getDay()];
  return `${d.getMonth() + 1} 月 ${d.getDate()} 日 · 星期${week}`;
});

const todos = computed(() => {
  const list: Array<{ label: string; count: number; color: string; to: any }> = [];
  if (user.has('order.view')) {
    list.push(
      { label: '待处理', count: counts.pending, color: '#165DFF', to: { path: '/orders', query: { status: 1 } } },
      { label: '异常', count: counts.abnormal, color: '#F53F3F', to: { path: '/orders', query: { status: 5 } } },
    );
  }
  if (user.has('follow.view')) {
    list.push({ label: '待跟进', count: counts.follow, color: '#FF7D00', to: '/follow' });
  }
  return list;
});

function barHeight(n: number) {
  return `${Math.max(3, Math.round((n / trendMax.value) * 100))}%`;
}
function statusText(s: number) {
  return { 1: '待处理', 2: '已提交', 3: '已完成', 4: '订单失败', 5: '异常' }[s] || '—';
}
function statusClass(s: number) {
  if (s === 1) return 'tag-orange';
  if (s === 2) return 'tag-blue';
  if (s === 3) return 'tag-green';
  if (s === 4) return 'tag-red';
  return 'tag-gray';
}

function go(to: any) {
  router.push(to);
}
function openOrder(o: any) {
  currentId.value = o.id;
  sheetVisible.value = true;
}

async function load() {
  if (loading.value) return;
  loading.value = true;
  try {
    const canDash = user.has('dashboard.view');
    const canOrder = user.has('order.view');
    const canFollow = user.has('follow.view');
    const [ov, badges, fs, daily, list] = await Promise.all([
      canDash ? get('/admin/stats/overview').catch(() => null as any) : Promise.resolve(null),
      canOrder ? get('/admin/order/list', { page: 1, pageSize: 1 }).catch(() => null as any) : Promise.resolve(null),
      canFollow ? get('/admin/follow/stats').catch(() => null as any) : Promise.resolve(null),
      canDash ? get('/admin/stats/daily', { days: 7 }).catch(() => null as any) : Promise.resolve(null),
      canOrder ? get('/admin/order/list', { page: 1, pageSize: 3 }).catch(() => null as any) : Promise.resolve(null),
    ]);

    const b = badges?.badges || {};
    counts.pending = Number(b['1'] ?? b[1] ?? 0);
    counts.abnormal = Number(b['5'] ?? b[5] ?? 0);
    counts.follow = Number((fs?.current ?? 0) + (fs?.overdue ?? 0));

    trend.value = Array.isArray(daily) ? daily : [];
    recent.value = Array.isArray(list?.list) ? list.list : [];

    const m = ov?.periods?.month || {};
    const g = ov?.compare?.month?.orders;
    today.orders = Number(ov?.today ?? 0);
    today.amount = Number(ov?.todayPay ?? 0).toFixed(0);
    month.orders = Number(m.orders ?? 0);
    month.commission = Number(m.commission ?? 0).toFixed(0);
    monthGrowth.value = g?.rate != null ? Number(g.rate) : null;
  } finally {
    loading.value = false;
    refreshing.value = false;
  }
}

function onRefresh() {
  load();
}

onMounted(load);
</script>

<style scoped>
/* 顶部数据卡：与登录页同一套亮蓝渐变 */
.hero {
  position: relative;
  overflow: hidden;
  padding: 16px var(--card-pad) 14px;
  margin-bottom: var(--gap);
  background: linear-gradient(135deg, #3a66f5 0%, #5b8cff 58%, #7fa9ff 100%);
  border-radius: var(--radius);
  color: #fff;
  box-shadow: 0 10px 24px rgba(24, 64, 160, 0.18);
}
/* 右上角柔光，避免大面积纯色显得平 */
.hero::after {
  content: '';
  position: absolute;
  top: -64px;
  right: -52px;
  width: 190px;
  height: 190px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(255, 255, 255, 0.24), rgba(255, 255, 255, 0) 70%);
  pointer-events: none;
}
.hero > * { position: relative; z-index: 1; }
.hero-top { display: flex; align-items: flex-start; justify-content: space-between; }
.hero .hello { margin: 0; font-size: 16px; font-weight: 600; }
.hero .date { margin: 2px 0 0; font-size: 12px; color: rgba(255, 255, 255, 0.78); }
.hero-refresh { padding: 4px; opacity: 0.85; }

.hero-main { display: flex; align-items: flex-end; gap: 16px; margin-top: 16px; }
.hm-item { flex: 1; }
.hm-label { display: block; font-size: 12px; color: rgba(255, 255, 255, 0.8); }
.hm-value {
  display: block;
  margin-top: 2px;
  font-size: 28px;
  line-height: 1.15;
  font-weight: 600;
  letter-spacing: -0.5px;
  font-variant-numeric: tabular-nums;
}
.hm-value small { margin-left: 3px; font-size: 12px; font-weight: 400; opacity: 0.75; }
.hm-split { width: 1px; height: 34px; background: rgba(255, 255, 255, 0.24); }

.hero-foot {
  display: flex;
  align-items: center;
  gap: 5px;
  margin-top: 12px;
  padding-top: 10px;
  border-top: 1px solid rgba(255, 255, 255, 0.2);
  font-size: 12px;
  color: rgba(255, 255, 255, 0.85);
}
.hero-foot b { font-weight: 600; color: #fff; }
.hero-foot .dot { opacity: 0.6; }
.hero-foot .growth {
  margin-left: auto;
  padding: 0 7px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
  line-height: 18px;
  background: rgba(255, 255, 255, 0.92);
}
.hero-foot .growth.is-up { color: #00b42a; }
.hero-foot .growth.is-down { color: #f53f3f; }

/* 待办三卡 */
.todo-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-bottom: var(--gap); }
.todo-card {
  padding: 12px 8px;
  background: #fff;
  border-radius: var(--radius);
  text-align: center;
}
.todo-num { display: block; font-size: 22px; line-height: 1.2; font-weight: 600; font-variant-numeric: tabular-nums; }
.todo-label { display: block; margin-top: 2px; font-size: 12px; color: var(--ink-3); }

.trend-empty {
  padding: 26px 0;
  font-size: 12px;
  color: var(--ink-3);
  text-align: center;
}

/* 趋势 */
.trend { position: relative; display: flex; align-items: flex-end; gap: 6px; height: 96px; padding-top: 2px; }
.trend-avg {
  position: absolute;
  left: 0;
  right: 0;
  z-index: 1;
  border-top: 1px dashed rgba(22, 93, 255, 0.35);
  pointer-events: none;
}
.trend-avg span {
  position: absolute;
  right: 0;
  top: -14px;
  font-size: 10px;
  color: var(--brand);
  background: #fff;
  padding-left: 4px;
}
.trend-col { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; height: 100%; }
.trend-num { font-size: 10px; line-height: 13px; color: var(--ink-3); }
.trend-bar {
  width: 58%;
  min-height: 3px;
  margin: 1px 0 3px;
  background: rgba(22, 93, 255, 0.22);
  border-radius: 3px 3px 0 0;
}
.trend-bar.is-today { background: var(--brand); }
.trend-label { font-size: 10px; color: var(--ink-3); white-space: nowrap; }

/* 最近订单 */
.recent-card { padding-bottom: 8px; }
.recent { padding: 9px 0; border-bottom: 1px solid var(--line-light); }
.recent:last-child { border-bottom: 0; }
.recent-line1 { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.recent-no { font-size: 14px; font-weight: 600; }
.recent-line2 { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-top: 2px; font-size: 13px; color: var(--ink-2); }
.recent-name { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
</style>
