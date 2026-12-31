<template>
  <a-drawer
    :visible="visible"
    width="min(1080px, 96vw)"
    :footer="false"
    unmount-on-close
    @cancel="closeDrawer"
  >
    <template #title>
      <div class="perf-title">
        <span>账户业绩</span>
        <span v-if="report" class="perf-title-sub">{{ report.account.name }} · {{ report.range.start }} ~ {{ report.range.end }}</span>
      </div>
    </template>

    <a-spin :loading="loading" style="width: 100%">
      <template v-if="report">
        <!-- 账户信息 -->
        <div class="perf-account">
          <div class="perf-avatar">{{ (report.account.name || report.account.username).slice(0, 1) }}</div>
          <div class="perf-account-main">
            <div class="perf-name">
              {{ report.account.name }}
              <span class="perf-username">@{{ report.account.username }}</span>
              <a-tag :color="report.account.status === 1 ? 'green' : 'gray'" size="small">
                {{ report.account.status === 1 ? '启用中' : '已禁用' }}
              </a-tag>
              <a-tag v-if="report.account.is_super" color="orange" size="small">超级管理员</a-tag>
            </div>
            <div class="perf-meta">
              <span>店铺码 <b class="mono">{{ report.account.shop_code || '—' }}</b></span>
              <span>创建 {{ report.account.created_at?.slice(0, 16) || '—' }}</span>
              <span>最近登录 {{ report.account.last_login_at?.slice(0, 16) || '从未登录' }}</span>
            </div>
          </div>
          <div class="perf-rank">
            <div v-if="report.account.status !== 1" class="perf-rank-off">已禁用，不参与排名</div>
            <template v-else>
              <div>订单排名 <b>{{ report.rank.orders_rank ?? '—' }}</b> / {{ report.rank.account_count }}</div>
              <div v-if="canCommission">佣金排名 <b>{{ report.rank.commission_rank ?? '—' }}</b> / {{ report.rank.account_count }}</div>
              <div class="perf-rank-sub">团队均单 {{ report.rank.avg_orders }}<template v-if="canCommission"> · 均佣 {{ money(report.rank.avg_commission) }}</template></div>
            </template>
          </div>
        </div>

        <!-- 时间筛选 -->
        <div class="perf-filter">
          <a-space wrap :size="4">
            <a-button
              v-for="p in presets"
              :key="p.value"
              size="mini"
              :type="preset === p.value ? 'primary' : 'secondary'"
              @click="applyPreset(p.value)"
            >{{ p.label }}</a-button>
          </a-space>
          <a-range-picker
            v-model="range"
            size="small"
            value-format="YYYY-MM-DD"
            :allow-clear="false"
            @change="onRangeChange"
          />
          <a-radio-group v-model="dimension" size="small" type="button" @change="load">
            <a-radio value="day">按天</a-radio>
            <a-radio value="month">按月</a-radio>
          </a-radio-group>
          <a-button size="small" :loading="loading" @click="load">
            <template #icon><icon-refresh /></template>
          </a-button>
        </div>

        <!-- KPI -->
        <div class="perf-kpis">
          <div v-for="k in kpis" :key="k.label" class="perf-kpi">
            <div class="perf-kpi-head">
              <span>{{ k.label }}</span>
              <span v-if="k.growth !== undefined" class="perf-growth" :class="growthClass(k.growth)">
                {{ growthText(k.growth) }}
              </span>
            </div>
            <div class="perf-kpi-value" :class="k.tone">{{ k.value }}</div>
            <div class="perf-kpi-sub">{{ k.sub }}</div>
          </div>
        </div>

        <a-tabs v-model:active-key="tab" type="line" size="large" class="perf-tabs">
          <!-- 概览 -->
          <a-tab-pane key="overview" title="概览">
            <div class="perf-grid">
              <a-card class="perf-card" :bordered="false">
                <div class="perf-card-title">{{ canCommission ? '订单与佣金趋势' : '订单趋势' }}</div>
                <Chart :options="trendOptions" style="height: 300px" />
              </a-card>
              <a-card class="perf-card" :bordered="false">
                <div class="perf-card-title">
                  转化漏斗
                  <span class="perf-card-hint">条形按占下单量；发货/激活率按上一步</span>
                </div>
                <div class="perf-funnel">
                  <div v-for="step in report.funnel" :key="step.key" class="perf-funnel-row">
                    <div class="perf-funnel-head">
                      <span>{{ step.label }}</span>
                      <span><b>{{ step.value }}</b> <em>{{ step.rate }}% 占下单</em></span>
                    </div>
                    <a-progress
                      :percent="Math.min(100, step.rate)"
                      :show-text="false"
                      :color="step.key === 'orders' ? 'rgb(var(--arcoblue-6))' : step.key === 'paid' ? 'rgb(var(--green-6))' : 'rgb(var(--orange-6))'"
                    />
                  </div>
                </div>
                <div class="perf-status">
                  <span class="perf-card-title">订单状态分布</span>
                  <div class="perf-status-list">
                    <a-tag v-for="s in report.status_distribution" :key="s.key" :color="statusColor(s.key)" size="small">
                      {{ s.label }} {{ s.value }}
                    </a-tag>
                  </div>
                </div>
              </a-card>
            </div>

            <a-card class="perf-card perf-lifetime" :bordered="false">
              <div class="perf-card-title">累计数据（不限时间）</div>
              <div class="perf-lifetime-grid">
                <div><span>累计订单</span><b>{{ report.lifetime.orders }}</b></div>
                <div><span>累计已支付</span><b>{{ report.lifetime.paid }}</b></div>
                <div v-if="canFinance"><span>累计收款</span><b class="price">{{ money(report.lifetime.pay_amount) }}</b></div>
                <div v-if="canCommission"><span>累计预计佣金</span><b class="price">{{ money(report.lifetime.commission) }}</b></div>
                <div><span>累计客户数</span><b>{{ report.lifetime.customers }}</b></div>
              </div>
            </a-card>
          </a-tab-pane>

          <!-- 商品 -->
          <a-tab-pane key="products" title="商品贡献">
            <a-table
              v-if="report.products.length"
              :data="report.products"
              :pagination="false"
              :bordered="false"
              size="small"
              row-key="product_id"
            >
              <template #columns>
                <a-table-column title="商品" data-index="title" :width="360" ellipsis tooltip />
                <a-table-column title="订单量" data-index="orders" :width="100" align="right" />
                <a-table-column title="已支付" data-index="paid" :width="100" align="right" />
                <a-table-column v-if="canFinance" title="收款金额" :width="130" align="right">
                  <template #cell="{ record }"><span class="price">{{ money(record.pay_amount) }}</span></template>
                </a-table-column>
                <a-table-column v-if="canCommission" title="预计佣金" :width="130" align="right">
                  <template #cell="{ record }"><span class="price">{{ money(record.commission) }}</span></template>
                </a-table-column>
              </template>
            </a-table>
            <a-empty v-else description="本期暂无商品数据" />
          </a-tab-pane>

          <!-- 渠道 -->
          <a-tab-pane key="channels" title="渠道贡献">
            <a-table
              v-if="report.channels.length"
              :data="report.channels"
              :pagination="false"
              :bordered="false"
              size="small"
              row-key="channel_id"
            >
              <template #columns>
                <a-table-column title="销售渠道" data-index="name" :width="360" ellipsis tooltip />
                <a-table-column title="订单量" data-index="orders" :width="100" align="right" />
                <a-table-column title="已支付" data-index="paid" :width="100" align="right" />
                <a-table-column v-if="canFinance" title="收款金额" :width="130" align="right">
                  <template #cell="{ record }"><span class="price">{{ money(record.pay_amount) }}</span></template>
                </a-table-column>
                <a-table-column v-if="canCommission" title="预计佣金" :width="130" align="right">
                  <template #cell="{ record }"><span class="price">{{ money(record.commission) }}</span></template>
                </a-table-column>
              </template>
            </a-table>
            <a-empty v-else description="本期暂无渠道数据" />
          </a-tab-pane>

          <!-- 跟进 -->
          <a-tab-pane key="follow" title="跟进表现">
            <a-alert class="mb12" type="info">
              跟进业绩按「跟进任务负责人」统计，与推广业绩分开；待处理/逾期为当前状态。
            </a-alert>
            <div class="perf-follow-grid">
              <div class="perf-follow-card"><span>本期新增任务</span><b>{{ report.follow.created }}</b></div>
              <div class="perf-follow-card"><span>本期完成</span><b>{{ report.follow.done }}</b></div>
              <div class="perf-follow-card"><span>当前待处理</span><b>{{ report.follow.pending }}</b></div>
              <div class="perf-follow-card"><span>当前逾期</span><b class="danger">{{ report.follow.overdue }}</b></div>
              <div class="perf-follow-card"><span>本期完成率</span><b>{{ report.follow.completion_rate }}%</b></div>
              <div class="perf-follow-card"><span>逾期率</span><b>{{ report.follow.overdue_rate }}%</b></div>
              <div class="perf-follow-card">
                <span>平均处理时长</span>
                <b>{{ report.follow.avg_minutes === null ? '—' : formatMinutes(report.follow.avg_minutes) }}</b>
              </div>
            </div>
          </a-tab-pane>
        </a-tabs>
      </template>
      <a-empty v-else-if="!loading" description="暂无业绩数据" />
    </a-spin>
  </a-drawer>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import { IconRefresh } from '@arco-design/web-vue/es/icon';
  import { getAdminPerformance, AdminPerformance } from '@/api/admin';
  import { moneyShort } from '@/utils';
  import usePermission from '@/hooks/permission';

  const props = withDefaults(defineProps<{
    visible: boolean;
    adminId: number;
    accountName?: string;
  }>(), { accountName: '' });
  const emit = defineEmits<{ (e: 'update:visible', v: boolean): void }>();
  const perm = usePermission();
  const canCommission = computed(() => perm.has('order.commission_view'));
  const canFinance = computed(() => perm.has('order.finance_view'));

  const loading = ref(false);
  const report = ref<AdminPerformance | null>(null);
  const tab = ref('overview');
  const dimension = ref<'day' | 'month'>('day');
  const preset = ref('month');
  const range = ref<string[]>([monthStart(), today()]);

  const presets = [
    { label: '今天', value: 'today' },
    { label: '近 7 天', value: '7d' },
    { label: '近 30 天', value: '30d' },
    { label: '本月', value: 'month' },
    { label: '上月', value: 'lastMonth' },
  ];

  const money = (v: any) => moneyShort(v);

  function pad(n: number): string {
    return String(n).padStart(2, '0');
  }
  function fmt(d: Date): string {
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  }
  function today(): string {
    return fmt(new Date());
  }
  function monthStart(): string {
    const d = new Date();
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-01`;
  }
  function addDays(base: Date, days: number): Date {
    const d = new Date(base);
    d.setDate(d.getDate() + days);
    return d;
  }

  function applyPreset(value: string): void {
    preset.value = value;
    const now = new Date();
    if (value === 'today') {
      range.value = [today(), today()];
    } else if (value === '7d') {
      range.value = [fmt(addDays(now, -6)), today()];
    } else if (value === '30d') {
      range.value = [fmt(addDays(now, -29)), today()];
    } else if (value === 'lastMonth') {
      const first = new Date(now.getFullYear(), now.getMonth() - 1, 1);
      const last = new Date(now.getFullYear(), now.getMonth(), 0);
      range.value = [fmt(first), fmt(last)];
    } else {
      range.value = [monthStart(), today()];
    }
    void load();
  }

  function onRangeChange(): void {
    preset.value = 'custom';
    void load();
  }

  async function load(): Promise<void> {
    if (!props.visible || !props.adminId) return;
    loading.value = true;
    try {
      const res = await getAdminPerformance(props.adminId, {
        start: range.value[0],
        end: range.value[1],
        dimension: dimension.value,
      });
      report.value = res.data;
      // 后端超过 90 天会自动按月，同步切换控件
      if (res.data?.range?.dimension === 'month') dimension.value = 'month';
    } catch (e: any) {
      report.value = null;
      Message.error(e?.message || '业绩数据加载失败');
    } finally {
      loading.value = false;
    }
  }

  // 父组件会同时修改 adminId 和 visible，合并为一个 watch 避免打开时重复请求
  watch(
    [() => props.visible, () => props.adminId],
    ([v]) => {
      if (!v) return;
      tab.value = 'overview';
      if (!report.value || report.value.account.id !== props.adminId) {
        preset.value = 'month';
        range.value = [monthStart(), today()];
      }
      void load();
    },
  );

  function closeDrawer(): void {
    emit('update:visible', false);
  }

  const kpis = computed(() => {
    const r = report.value;
    if (!r) return [];
    const s = r.summary;
    const list = [
      {
        key: 'orders',
        label: '订单量', value: s.orders, tone: '', growth: r.growth.orders,
        sub: canFinance.value ? `已支付 ${s.paid} · 支付率 ${s.paid_rate}%` : '',
      },
      {
        key: 'pay',
        label: '收款金额', value: money(s.pay_amount), tone: 'price', growth: r.growth.pay_amount,
        sub: `客单价 ${money(s.avg_amount)}`,
      },
      {
        key: 'commission',
        label: '预计佣金', value: money(s.commission), tone: 'price', growth: r.growth.commission,
        sub: '已支付，排除失败/异常',
      },
      {
        key: 'customers',
        label: '客户数', value: s.customers, tone: '', growth: r.growth.customers,
        sub: '按不同手机号统计',
      },
      {
        key: 'active',
        label: '已激活', value: s.active, tone: 'green',
        sub: `激活率 ${s.active_rate}%`,
      },
      {
        key: 'follow',
        label: '跟进待处理', value: r.follow.pending, tone: r.follow.overdue > 0 ? 'danger' : '',
        sub: r.follow.overdue > 0 ? `其中逾期 ${r.follow.overdue}` : '暂无逾期',
      },
    ];
    return list.filter((k) => {
      if (k.key === 'pay' && !canFinance.value) return false;
      if (k.key === 'commission' && !canCommission.value) return false;
      return true;
    });
  });

  function growthText(v: number): string {
    if (!v) return '—';
    return `${v > 0 ? '+' : ''}${v}%`;
  }
  function growthClass(v: number): string {
    if (v > 0) return 'is-up';
    if (v < 0) return 'is-down';
    return '';
  }
  function statusColor(key: string): string {
    return ({
      pending: 'orange', submitted: 'arcoblue', completed: 'green', failed: 'red', critical: 'orangered',
    } as Record<string, string>)[key] ?? 'gray';
  }
  function formatMinutes(minutes: number): string {
    if (minutes < 60) return `${minutes} 分钟`;
    if (minutes < 1440) return `${Math.round(minutes / 60)} 小时`;
    return `${Math.round(minutes / 1440)} 天`;
  }

  const trendOptions = computed(() => {
    const rows = report.value?.trend ?? [];
    return {
      tooltip: { trigger: 'axis' },
      legend: { data: canCommission.value ? ['订单量', '预计佣金'] : ['订单量'], left: 'center', top: 0 },
      grid: { left: 44, right: 58, top: 38, bottom: 28 },
      xAxis: {
        type: 'category',
        data: rows.map((r) => r.period),
        axisLabel: { fontSize: 11 },
      },
      yAxis: [
        { type: 'value', name: '订单', minInterval: 1 },
        { type: 'value', name: '佣金', axisLabel: { formatter: (v: number) => `¥${v}` } },
      ],
      series: [
        {
          name: '订单量',
          type: 'bar',
          barMaxWidth: 20,
          data: rows.map((r) => r.orders),
          itemStyle: { color: 'rgb(22,93,255)', borderRadius: [3, 3, 0, 0] },
        },
        ...(canCommission.value ? [{
          name: '预计佣金',
          type: 'line',
          yAxisIndex: 1,
          smooth: true,
          symbolSize: 5,
          data: rows.map((r) => r.commission),
          itemStyle: { color: 'rgb(245,63,63)' },
          lineStyle: { width: 2 },
        }] : []),
      ],
    };
  });
</script>

<style scoped lang="less">
  .perf-title {
    display: flex;
    align-items: baseline;
    gap: 10px;
  }
  .perf-title-sub {
    color: var(--color-text-3);
    font-size: 12px;
    font-weight: 400;
  }

  .perf-account {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 14px;
    background: var(--color-fill-1);
    border-radius: 8px;
  }
  .perf-avatar {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    color: #fff;
    font-size: 18px;
    font-weight: 600;
    background: linear-gradient(135deg, #2f3d5c, #3d5177);
    border-radius: 8px;
  }
  .perf-account-main {
    flex: 1;
    min-width: 0;
  }
  .perf-name {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    color: var(--color-text-1);
    font-size: 15px;
    font-weight: 600;
  }
  .perf-username {
    color: var(--color-text-3);
    font-size: 12px;
    font-weight: 400;
  }
  .perf-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    margin-top: 5px;
    color: var(--color-text-3);
    font-size: 12px;
  }
  .perf-meta b.mono {
    color: var(--color-text-2);
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-weight: 500;
  }
  .perf-rank {
    flex: 0 0 auto;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 20px;
    text-align: right;
  }
  .perf-rank b {
    color: rgb(var(--arcoblue-6));
    font-size: 14px;
  }
  .perf-rank-sub {
    color: var(--color-text-3);
    font-size: 11px;
  }
  .perf-rank-off {
    color: var(--color-text-3);
  }

  .perf-filter {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin: 14px 0;
  }

  .perf-kpis {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 10px;
  }
  .perf-kpi {
    padding: 12px;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
  }
  .perf-kpi-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
    color: var(--color-text-3);
    font-size: 12px;
  }
  .perf-kpi-value {
    margin-top: 6px;
    color: var(--color-text-1);
    font-size: 22px;
    font-weight: 600;
    line-height: 28px;
    white-space: nowrap;
  }
  .perf-kpi-value.price {
    color: rgb(var(--red-6));
  }
  .perf-kpi-value.green {
    color: rgb(var(--green-6));
  }
  .perf-kpi-value.danger {
    color: rgb(var(--red-6));
  }
  .perf-kpi-sub {
    margin-top: 2px;
    overflow: hidden;
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 16px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }
  .perf-growth {
    font-size: 11px;
  }
  .perf-growth.is-up {
    color: rgb(var(--green-6));
  }
  .perf-growth.is-down {
    color: rgb(var(--red-6));
  }

  .perf-tabs {
    margin-top: 10px;
  }
  .perf-grid {
    display: grid;
    grid-template-columns: minmax(0, 1.6fr) minmax(300px, 1fr);
    gap: 12px;
  }
  .perf-card {
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
  }
  .perf-card-title {
    margin-bottom: 10px;
    color: var(--color-text-2);
    font-size: 13px;
    font-weight: 600;
  }
  .perf-card-hint {
    margin-left: 6px;
    color: var(--color-text-3);
    font-size: 11px;
    font-weight: 400;
  }
  .perf-funnel-row {
    margin-bottom: 14px;
  }
  .perf-funnel-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 5px;
    color: var(--color-text-3);
    font-size: 12px;
  }
  .perf-funnel-head b {
    color: var(--color-text-1);
    font-size: 13px;
  }
  .perf-funnel-head em {
    margin-left: 5px;
    color: var(--color-text-3);
    font-style: normal;
  }
  .perf-status {
    padding-top: 6px;
    border-top: 1px dashed var(--color-border-1);
  }
  .perf-status-list {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }
  .perf-lifetime {
    margin-top: 12px;
  }
  .perf-lifetime-grid {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 10px;
  }
  .perf-lifetime-grid > div {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 8px 10px;
    background: var(--color-fill-1);
    border-radius: 6px;
    color: var(--color-text-3);
    font-size: 12px;
  }
  .perf-lifetime-grid b {
    color: var(--color-text-1);
    font-size: 16px;
  }
  .perf-lifetime-grid b.price {
    color: rgb(var(--red-6));
  }
  .perf-follow-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 10px;
  }
  .perf-follow-card {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 14px;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
    color: var(--color-text-3);
    font-size: 12px;
  }
  .perf-follow-card b {
    color: var(--color-text-1);
    font-size: 22px;
    font-weight: 600;
  }
  .perf-follow-card b.danger {
    color: rgb(var(--red-6));
  }
  .price {
    color: rgb(var(--red-6));
  }
  .mono {
    font-family: 'SF Mono', Menlo, Consolas, monospace;
  }

  @media (max-width: 1200px) {
    .perf-kpis {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }
    .perf-grid {
      grid-template-columns: minmax(0, 1fr);
    }
  }
  @media (max-width: 760px) {
    .perf-kpis,
    .perf-follow-grid,
    .perf-lifetime-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .perf-account {
      align-items: flex-start;
      flex-wrap: wrap;
    }
    .perf-rank {
      width: 100%;
      text-align: left;
    }
  }
</style>
