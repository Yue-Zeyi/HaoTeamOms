<template>
  <a-drawer
    :visible="visible"
    width="min(1120px, 96vw)"
    :footer="false"
    unmount-on-close
    @cancel="closeDrawer"
  >
    <template #title>
      <div class="oa-title">
        <span>开放 API 数据分析</span>
        <span v-if="report" class="oa-title-sub">{{ report.client.name }} · {{ report.range.start }} ~ {{ report.range.end }}</span>
      </div>
    </template>

    <a-spin :loading="loading" style="width: 100%">
      <template v-if="report">
        <div class="oa-head">
          <div class="oa-logo">API</div>
          <div class="oa-head-main">
            <div class="oa-name">
              {{ report.client.name }}
              <span class="oa-key">{{ report.client.api_key }}</span>
              <a-tag :color="report.client.api_enabled === 1 ? 'green' : 'gray'" size="small">
                {{ report.client.api_enabled === 1 ? '已启用' : '未启用' }}
              </a-tag>
              <a-tag v-if="report.client.sales_channel_code" color="arcoblue" size="small">
                渠道 {{ report.client.sales_channel_code }}
              </a-tag>
            </div>
            <div class="oa-meta">
              <span>调用限频 <b>{{ report.client.rate_limit }} 次/分钟</b></span>
              <span>照片处理 <b>{{ report.client.photo_mode === 'direct' ? '直存 URL' : '下载转存' }}</b></span>
              <span>订单回调 <b>{{ report.client.order_callback_url ? '已配置' : '未配置' }}</b></span>
              <span>商品回调 <b>{{ report.client.product_callback_url ? '已配置' : '未配置' }}</b></span>
              <span>最近调用 <b>{{ report.client.api_last_used_at || '从未调用' }}</b></span>
            </div>
            <div class="oa-scopes">
              <a-tag v-for="s in report.client.scopes" :key="s" size="small">{{ scopeLabel(s) }}</a-tag>
            </div>
          </div>
          <div class="oa-balance">
            <span>当前余额</span>
            <b class="price">¥{{ money(report.client.api_balance) }}</b>
            <em>累计充值 ¥{{ money(report.lifetime.recharge_total) }} · 累计消费 ¥{{ money(report.lifetime.deduct_total) }}</em>
          </div>
        </div>

        <div class="oa-filter">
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

        <div class="oa-kpis">
          <div v-for="k in kpis" :key="k.label" class="oa-kpi">
            <div class="oa-kpi-head">
              <span>{{ k.label }}</span>
              <span v-if="k.growth !== undefined" class="oa-growth" :class="growthClass(k.growth)">
                {{ growthText(k.growth) }}
              </span>
            </div>
            <div class="oa-kpi-value" :class="k.tone">{{ k.value }}</div>
            <div class="oa-kpi-sub">{{ k.sub }}</div>
          </div>
        </div>

        <a-tabs v-model:active-key="tab" type="line" size="large" class="oa-tabs">
          <a-tab-pane key="overview" title="概览">
            <div class="oa-grid">
              <a-card class="oa-card" :bordered="false">
                <div class="oa-card-title">订单与金额趋势</div>
                <Chart :options="orderTrendOptions" style="height: 300px" />
              </a-card>
              <a-card class="oa-card" :bordered="false">
                <div class="oa-card-title">接口调用趋势</div>
                <Chart :options="callTrendOptions" style="height: 300px" />
              </a-card>
            </div>

            <div class="oa-grid oa-grid-bottom">
              <a-card class="oa-card" :bordered="false">
                <div class="oa-card-title">
                  订单履约漏斗
                  <span class="oa-card-hint">占比按下单量；激活率按已发货</span>
                </div>
                <div class="oa-funnel">
                  <div v-for="step in report.funnel" :key="step.key" class="oa-funnel-row">
                    <div class="oa-funnel-head">
                      <span>{{ step.label }}</span>
                      <span>
                        <b>{{ step.value }}</b>
                        <em>{{ step.key === 'active' ? report.summary.active_rate : step.rate }}%</em>
                      </span>
                    </div>
                    <a-progress
                      :percent="Math.min(100, Number(step.key === 'active' ? report.summary.active_rate : step.rate))"
                      :show-text="false"
                      :color="step.key === 'orders' ? 'rgb(var(--arcoblue-6))' : step.key === 'paid' ? 'rgb(var(--green-6))' : 'rgb(var(--orange-6))'"
                    />
                  </div>
                </div>
                <div class="oa-status">
                  <span class="oa-card-title">订单状态分布</span>
                  <div class="oa-status-list">
                    <a-tag v-for="s in report.status_distribution" :key="s.key" :color="statusColor(s.key)" size="small">
                      {{ s.label }} {{ s.value }}
                    </a-tag>
                  </div>
                </div>
              </a-card>

              <a-card class="oa-card" :bordered="false">
                <div class="oa-card-title">累计数据（不限时间）</div>
                <div class="oa-lifetime-grid">
                  <div><span>累计下单</span><b>{{ report.lifetime.orders }}</b></div>
                  <div v-if="canFinance"><span>累计订单金额</span><b class="price">¥{{ money(report.lifetime.pay_amount) }}</b></div>
                  <div v-if="canCommission"><span>累计预计佣金</span><b class="price">¥{{ money(report.lifetime.commission) }}</b></div>
                  <div><span>累计客户数</span><b>{{ report.lifetime.customers }}</b></div>
                  <div><span>累计调用</span><b>{{ report.lifetime.calls }}</b></div>
                  <div><span>调用失败</span><b :class="{ danger: report.lifetime.call_failed > 0 }">{{ report.lifetime.call_failed }}</b></div>
                  <div><span>余额充值</span><b>¥{{ money(report.lifetime.recharge_total) }}</b></div>
                  <div><span>余额退款</span><b>¥{{ money(report.lifetime.refund_total) }}</b></div>
                  <div><span>回调待发 / 失败</span><b :class="{ danger: report.callbacks.failed > 0 }">{{ report.callbacks.pending }} / {{ report.callbacks.failed }}</b></div>
                </div>
                <div class="oa-note">
                  订单金额为已支付订单合计（含后续退款订单）；预计佣金仅统计非失败/异常的有效订单。
                  {{ report.summary.refunded > 0 ? `本期退款 ${report.summary.refunded} 单，金额 ¥${money(report.summary.refund_amount)}。` : '' }}
                </div>
              </a-card>
            </div>
          </a-tab-pane>

          <a-tab-pane key="products" title="商品贡献">
            <a-card class="oa-card" :bordered="false">
              <a-table
                v-if="report.products.length"
                :data="report.products"
                :pagination="false"
                :bordered="false"
                size="small"
                row-key="product_id"
              >
                <template #columns>
                  <a-table-column title="产品" :width="360" ellipsis tooltip>
                    <template #cell="{ record }">
                      <span class="cell-main">{{ record.title }}</span>
                      <span class="cell-sub"> #{{ record.product_id }}</span>
                    </template>
                  </a-table-column>
                  <a-table-column title="订单量" data-index="orders" :width="90" align="right" />
                  <a-table-column title="已支付" data-index="paid" :width="90" align="right" />
                  <a-table-column v-if="canFinance" title="订单金额" :width="130" align="right">
                    <template #cell="{ record }"><span class="price">¥{{ money(record.pay_amount) }}</span></template>
                  </a-table-column>
                  <a-table-column v-if="canCommission" title="预计佣金" :width="130" align="right">
                    <template #cell="{ record }"><span class="price">¥{{ money(record.commission) }}</span></template>
                  </a-table-column>
                </template>
              </a-table>
              <a-empty v-else description="本期暂无商品数据" />
            </a-card>
          </a-tab-pane>

          <a-tab-pane key="orders" title="最近订单">
            <a-card class="oa-card" :bordered="false">
              <a-table
                v-if="report.recent_orders.length"
                :data="report.recent_orders"
                :pagination="false"
                :bordered="false"
                size="small"
                row-key="order_no"
                :scroll="{ x: 860 }"
              >
                <template #columns>
                  <a-table-column title="订单号 / API 单号" :width="190">
                    <template #cell="{ record }">
                      <div class="cell-mono">{{ record.order_no }}</div>
                      <div class="cell-sub">{{ record.api_order_id }}</div>
                    </template>
                  </a-table-column>
                  <a-table-column title="产品" data-index="product_title" :width="220" ellipsis tooltip />
                  <a-table-column title="主状态" :width="90" align="center">
                    <template #cell="{ record }">
                      <a-tag :color="orderStatusColor(record.status)" size="small">{{ record.status_text }}</a-tag>
                    </template>
                  </a-table-column>
                  <a-table-column v-if="canFinance" title="订单金额" :width="110" align="right">
                    <template #cell="{ record }"><span class="price">¥{{ money(record.pay_amount) }}</span></template>
                  </a-table-column>
                  <a-table-column v-if="canCommission" title="预计佣金" :width="110" align="right">
                    <template #cell="{ record }"><span class="price">¥{{ money(record.commission) }}</span></template>
                  </a-table-column>
                  <a-table-column title="下单时间" :width="150">
                    <template #cell="{ record }"><span class="cell-mono">{{ record.created_at }}</span></template>
                  </a-table-column>
                </template>
              </a-table>
              <a-empty v-else description="本期暂无订单" />
            </a-card>
          </a-tab-pane>

          <a-tab-pane key="endpoints" title="接口质量">
            <div class="oa-api-summary">
              <div class="oa-api-stat">
                <span>接口调用</span><b>{{ report.summary.calls }}</b>
                <em>成功 {{ report.summary.call_success }} · 失败 {{ report.summary.call_failed }}</em>
              </div>
              <div class="oa-api-stat">
                <span>调用成功率</span><b :class="{ danger: report.summary.call_success_rate < 95 && report.summary.calls > 0 }">{{ report.summary.call_success_rate }}%</b>
                <em>按入站已鉴权请求统计</em>
              </div>
              <div class="oa-api-stat">
                <span>平均耗时</span><b>{{ report.summary.avg_cost_ms }} ms</b>
                <em>本应用接口处理耗时</em>
              </div>
              <div class="oa-api-stat">
                <span>回调队列</span><b :class="{ danger: report.callbacks.failed > 0 }">{{ report.callbacks.pending + report.callbacks.failed }}</b>
                <em>待发 {{ report.callbacks.pending }} · 失败 {{ report.callbacks.failed }} · 成功 {{ report.callbacks.success }}</em>
              </div>
            </div>
            <a-card class="oa-card" :bordered="false">
              <div class="oa-card-title">接口调用明细</div>
              <a-table
                v-if="report.endpoints.length"
                :data="report.endpoints"
                :pagination="false"
                :bordered="false"
                size="small"
                row-key="endpoint"
              >
                <template #columns>
                  <a-table-column title="接口路径" :width="300">
                    <template #cell="{ record }"><span class="cell-mono">{{ record.endpoint }}</span></template>
                  </a-table-column>
                  <a-table-column title="调用次数" data-index="calls" :width="100" align="right" />
                  <a-table-column title="成功" data-index="success" :width="90" align="right" />
                  <a-table-column title="失败" :width="90" align="right">
                    <template #cell="{ record }"><span :class="{ danger: record.failed > 0 }">{{ record.failed }}</span></template>
                  </a-table-column>
                  <a-table-column title="成功率" :width="100" align="right">
                    <template #cell="{ record }">{{ record.success_rate }}%</template>
                  </a-table-column>
                  <a-table-column title="平均耗时" :width="110" align="right">
                    <template #cell="{ record }">{{ record.avg_ms }} ms</template>
                  </a-table-column>
                </template>
              </a-table>
              <a-empty v-else description="本期暂无接口调用" />
            </a-card>
          </a-tab-pane>
        </a-tabs>
      </template>
      <a-empty v-else-if="!loading" description="暂无分析数据" />
    </a-spin>
  </a-drawer>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import { IconRefresh } from '@arco-design/web-vue/es/icon';
  import { getOpenApiAnalytics } from '@/api/openapi';
  import { moneyShort } from '@/utils';
  import usePermission from '@/hooks/permission';

  const props = withDefaults(defineProps<{
    visible: boolean;
    clientId: number;
    clientName?: string;
  }>(), { clientName: '' });
  const emit = defineEmits<{ (e: 'update:visible', v: boolean): void }>();
  const perm = usePermission();
  const canCommission = computed(() => perm.has('order.commission_view'));
  const canFinance = computed(() => perm.has('order.finance_view'));

  const loading = ref(false);
  const report = ref<any>(null);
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

  const scopeNames: Record<string, string> = {
    product: '产品查询',
    number: '选号',
    order: '提交订单',
    query: '订单查询',
    photo: '补传照片',
    balance: '余额/基础信息',
  };
  const scopeLabel = (s: string) => scopeNames[s] || s;
  const money = (v: any) => moneyShort(v);

  function pad(n: number): string { return String(n).padStart(2, '0'); }
  function fmt(d: Date): string { return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`; }
  function today(): string { return fmt(new Date()); }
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
    if (value === 'today') range.value = [today(), today()];
    else if (value === '7d') range.value = [fmt(addDays(now, -6)), today()];
    else if (value === '30d') range.value = [fmt(addDays(now, -29)), today()];
    else if (value === 'lastMonth') {
      range.value = [
        fmt(new Date(now.getFullYear(), now.getMonth() - 1, 1)),
        fmt(new Date(now.getFullYear(), now.getMonth(), 0)),
      ];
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
    if (!props.visible || !props.clientId) return;
    loading.value = true;
    try {
      const res = await getOpenApiAnalytics(props.clientId, {
        start: range.value[0],
        end: range.value[1],
        dimension: dimension.value,
      });
      report.value = res.data;
      if (res.data?.range?.dimension === 'month') dimension.value = 'month';
    } catch (e: any) {
      report.value = null;
      Message.error(e?.message || '开放 API 分析数据加载失败');
    } finally {
      loading.value = false;
    }
  }

  watch(
    () => props.visible,
    (v) => {
      if (!v) return;
      tab.value = 'overview';
      if (!report.value || report.value.client?.id !== props.clientId) {
        preset.value = 'month';
        range.value = [monthStart(), today()];
        dimension.value = 'day';
        report.value = null;
      }
      void load();
    },
  );

  watch(
    () => props.clientId,
    () => { if (props.visible) void load(); },
  );

  function closeDrawer(): void {
    emit('update:visible', false);
  }

  const kpis = computed(() => {
    const r = report.value;
    if (!r) return [];
    const s = r.summary;
    const completeRate = s.orders > 0 ? Math.round((s.completed / s.orders) * 1000) / 10 : 0;
    return [
      {
        label: '下单量', value: s.orders, tone: '', growth: r.growth.orders,
        sub: `已支付 ${s.paid} · 支付率 ${s.paid_rate}%`,
      },
      {
        label: '订单金额', value: `¥${money(s.pay_amount)}`, tone: 'price', growth: r.growth.pay_amount,
        sub: `客单价 ¥${money(s.avg_amount)}`,
      },
      {
        label: '预计佣金', value: `¥${money(s.commission)}`, tone: 'price', growth: r.growth.commission,
        sub: '已支付，排除失败/异常',
      },
      {
        label: '客户数', value: s.customers, tone: '', growth: r.growth.customers,
        sub: '按收件手机号去重',
      },
      {
        label: '接口调用', value: s.calls, tone: '', growth: r.growth.calls,
        sub: `成功率 ${s.call_success_rate}% · 平均 ${s.avg_cost_ms}ms`,
      },
      {
        label: '已完成', value: s.completed, tone: 'green',
        sub: `完成率 ${completeRate}% · 失败 ${s.failed} / 异常 ${s.critical}`,
      },
    ].filter((it) => {
      if (it.label === '订单金额' && !canFinance.value) return false;
      if (it.label === '预计佣金' && !canCommission.value) return false;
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
  function orderStatusColor(s: number): string {
    return ({ 1: 'orange', 2: 'arcoblue', 3: 'green', 4: 'red', 5: 'orangered' } as Record<number, string>)[s] ?? 'gray';
  }

  const orderTrendOptions = computed(() => {
    const rows = report.value?.trend ?? [];
    return {
      tooltip: { trigger: 'axis' },
      legend: { data: ['订单量', ...(canFinance.value ? ['订单金额'] : []), ...(canCommission.value ? ['预计佣金'] : [])], left: 'center', top: 0 },
      grid: { left: 44, right: 60, top: 38, bottom: 28 },
      xAxis: { type: 'category', data: rows.map((r: any) => r.period), axisLabel: { fontSize: 11 } },
      yAxis: [
        { type: 'value', name: '订单', minInterval: 1 },
        { type: 'value', name: '金额', axisLabel: { formatter: (v: number) => `¥${v}` } },
      ],
      series: [
        {
          name: '订单量', type: 'bar', barMaxWidth: 20,
          data: rows.map((r: any) => r.orders),
          itemStyle: { color: 'rgb(22,93,255)', borderRadius: [3, 3, 0, 0] },
        },
        ...(canFinance.value ? [{
          name: '订单金额', type: 'line', yAxisIndex: 1, smooth: true, symbolSize: 5,
          data: rows.map((r: any) => r.pay_amount),
          itemStyle: { color: 'rgb(0,180,42)' }, lineStyle: { width: 2 },
        }] : []),
        ...(canCommission.value ? [{
          name: '预计佣金', type: 'line', yAxisIndex: 1, smooth: true, symbolSize: 5,
          data: rows.map((r: any) => r.commission),
          itemStyle: { color: 'rgb(245,63,63)' }, lineStyle: { width: 2 },
        }] : []),
      ],
    };
  });

  const callTrendOptions = computed(() => {
    const rows = report.value?.trend ?? [];
    return {
      tooltip: { trigger: 'axis' },
      legend: { data: ['接口调用', '调用失败'], left: 'center', top: 0 },
      grid: { left: 44, right: 24, top: 38, bottom: 28 },
      xAxis: { type: 'category', data: rows.map((r: any) => r.period), axisLabel: { fontSize: 11 } },
      yAxis: { type: 'value', name: '次数', minInterval: 1 },
      series: [
        {
          name: '接口调用', type: 'bar', barMaxWidth: 20,
          data: rows.map((r: any) => r.calls),
          itemStyle: { color: 'rgb(22,93,255)', borderRadius: [3, 3, 0, 0] },
        },
        {
          name: '调用失败', type: 'line', smooth: true, symbolSize: 5,
          data: rows.map((r: any) => r.call_failed),
          itemStyle: { color: 'rgb(245,63,63)' }, lineStyle: { width: 2 },
        },
      ],
    };
  });
</script>

<style scoped lang="less">
  .oa-title {
    display: flex;
    align-items: baseline;
    gap: 10px;
  }
  .oa-title-sub {
    color: var(--color-text-3);
    font-size: 12px;
    font-weight: 400;
  }

  .oa-head {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 14px;
    background: var(--color-fill-1);
    border-radius: 8px;
  }
  .oa-logo {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    width: 44px;
    height: 44px;
    color: #fff;
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 13px;
    font-weight: 700;
    letter-spacing: 1px;
    background: linear-gradient(135deg, #165dff, #4080ff);
    border-radius: 10px;
  }
  .oa-head-main {
    flex: 1;
    min-width: 0;
  }
  .oa-name {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    color: var(--color-text-1);
    font-size: 15px;
    font-weight: 600;
  }
  .oa-key {
    color: var(--color-text-3);
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 12px;
    font-weight: 400;
  }
  .oa-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 14px;
    margin-top: 6px;
    color: var(--color-text-3);
    font-size: 12px;
  }
  .oa-meta b {
    color: var(--color-text-2);
    font-weight: 500;
  }
  .oa-scopes {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    margin-top: 8px;
  }
  .oa-balance {
    flex: 0 0 auto;
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 2px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    text-align: right;
  }
  .oa-balance b {
    font-size: 22px;
    line-height: 28px;
  }
  .oa-balance em {
    color: var(--color-text-3);
    font-size: 11px;
    font-style: normal;
  }

  .oa-filter {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin: 14px 0;
  }

  .oa-kpis {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 10px;
  }
  .oa-kpi {
    padding: 12px;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
  }
  .oa-kpi-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
    color: var(--color-text-3);
    font-size: 12px;
  }
  .oa-kpi-value {
    margin-top: 6px;
    color: var(--color-text-1);
    font-size: 22px;
    font-weight: 600;
    line-height: 28px;
    white-space: nowrap;
  }
  .oa-kpi-value.price {
    color: rgb(var(--red-6));
  }
  .oa-kpi-value.green {
    color: rgb(var(--green-6));
  }
  .oa-kpi-sub {
    margin-top: 2px;
    overflow: hidden;
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 16px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }
  .oa-growth {
    font-size: 11px;
  }
  .oa-growth.is-up {
    color: rgb(var(--green-6));
  }
  .oa-growth.is-down {
    color: rgb(var(--red-6));
  }

  .oa-tabs {
    margin-top: 10px;
  }
  .oa-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
  }
  .oa-grid-bottom {
    margin-top: 12px;
  }
  .oa-card {
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
  }
  .oa-card-title {
    margin-bottom: 10px;
    color: var(--color-text-2);
    font-size: 13px;
    font-weight: 600;
  }
  .oa-card-hint {
    margin-left: 6px;
    color: var(--color-text-3);
    font-size: 11px;
    font-weight: 400;
  }
  .oa-funnel-row {
    margin-bottom: 12px;
  }
  .oa-funnel-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 5px;
    color: var(--color-text-3);
    font-size: 12px;
  }
  .oa-funnel-head b {
    color: var(--color-text-1);
    font-size: 13px;
  }
  .oa-funnel-head em {
    margin-left: 5px;
    color: var(--color-text-3);
    font-style: normal;
  }
  .oa-status {
    padding-top: 8px;
    border-top: 1px dashed var(--color-border-1);
  }
  .oa-status-list {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }
  .oa-lifetime-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 8px;
  }
  .oa-lifetime-grid > div {
    display: flex;
    flex-direction: column;
    gap: 3px;
    padding: 8px 10px;
    background: var(--color-fill-1);
    border-radius: 6px;
    color: var(--color-text-3);
    font-size: 11.5px;
  }
  .oa-lifetime-grid b {
    color: var(--color-text-1);
    font-size: 15px;
    font-weight: 600;
  }
  .oa-lifetime-grid b.price {
    color: rgb(var(--red-6));
  }
  .oa-lifetime-grid b.danger,
  .danger {
    color: rgb(var(--red-6)) !important;
  }
  .oa-note {
    margin-top: 10px;
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 18px;
  }

  .oa-api-summary {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 10px;
    margin-bottom: 12px;
  }
  .oa-api-stat {
    display: flex;
    flex-direction: column;
    gap: 3px;
    padding: 12px 14px;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
    color: var(--color-text-3);
    font-size: 12px;
  }
  .oa-api-stat b {
    color: var(--color-text-1);
    font-size: 22px;
    font-weight: 600;
    line-height: 28px;
  }
  .oa-api-stat b.danger {
    color: rgb(var(--red-6));
  }
  .oa-api-stat em {
    color: var(--color-text-3);
    font-size: 11px;
    font-style: normal;
  }

  .price {
    color: rgb(var(--red-6));
  }
  .cell-mono {
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 12px;
  }
  .cell-main {
    color: var(--color-text-1);
    font-size: 13px;
  }
  .cell-sub {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 17px;
  }

  @media (max-width: 1100px) {
    .oa-kpis {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }
  }
  @media (max-width: 860px) {
    .oa-head {
      flex-wrap: wrap;
    }
    .oa-balance {
      align-items: flex-start;
      width: 100%;
      padding-left: 56px;
      text-align: left;
    }
    .oa-grid {
      grid-template-columns: minmax(0, 1fr);
    }
    .oa-api-summary {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }
  @media (max-width: 560px) {
    .oa-kpis {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .oa-lifetime-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }
</style>
