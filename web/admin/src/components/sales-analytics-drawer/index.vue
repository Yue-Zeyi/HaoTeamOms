<template>
  <a-drawer
    :visible="visible"
    width="min(1000px, 96vw)"
    :footer="false"
    unmount-on-close
    @cancel="closeDrawer"
  >
    <template #title>
      <div class="sa-title">
        <span>渠道投放分析</span>
        <span v-if="report" class="sa-title-sub">{{ report.channel.name }} · {{ report.range.start }} ~ {{ report.range.end }}</span>
      </div>
    </template>

    <a-spin :loading="loading" style="width: 100%">
      <template v-if="report">
        <div class="sa-head">
          <div>
            <div class="sa-name">
              {{ report.channel.name }}
              <span class="sa-code">{{ report.channel.code }}</span>
              <a-tag :color="report.channel.status === 1 ? 'green' : 'gray'" size="small">
                {{ report.channel.status === 1 ? '启用中' : '已停用' }}
              </a-tag>
            </div>
            <div class="sa-meta">
              <span>{{ report.channel.platform || '未设置平台' }}</span>
              <span>负责人 {{ report.channel.owner_name || '未指定' }}</span>
            </div>
          </div>
          <div class="sa-actions">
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
            <a-button size="small" :loading="loading" @click="load">
              <template #icon><icon-refresh /></template>
            </a-button>
          </div>
        </div>

        <div class="sa-kpis">
          <div v-for="k in kpis" :key="k.label" class="sa-kpi">
            <span>{{ k.label }}</span>
            <b :class="k.tone">{{ k.value }}</b>
            <em>{{ k.sub }}</em>
          </div>
        </div>

        <div class="sa-grid">
          <a-card class="sa-card" :bordered="false">
            <div class="sa-card-title">访问与成交趋势</div>
            <Chart :options="trendOptions" style="height: 300px" />
          </a-card>
          <a-card class="sa-card" :bordered="false">
            <div class="sa-card-title">订单履约漏斗</div>
            <div class="sa-funnel">
              <div v-for="step in funnel" :key="step.label" class="sa-funnel-row">
                <div class="sa-funnel-head">
                  <span>{{ step.label }}</span>
                  <span><b>{{ step.value }}</b> <em>{{ step.rate }}%</em></span>
                </div>
                <a-progress :percent="Math.min(100, step.rate)" :show-text="false" color="rgb(var(--arcoblue-6))" />
              </div>
            </div>
            <div class="sa-conversion">
              <div><span>浏览率（首页→商品）</span><b>{{ report.conversion.browse_rate }}%</b></div>
              <div><span>商品→下单页</span><b>{{ report.conversion.product_to_order_page }}%</b></div>
              <div><span>下单页→结果页</span><b>{{ report.conversion.order_page_result }}%</b></div>
              <div><span>订单支付率</span><b>{{ report.conversion.order_pay_rate }}%</b></div>
              <div><span>订单发货率</span><b>{{ report.conversion.order_ship_rate }}%</b></div>
              <div><span>发货→激活率</span><b>{{ report.conversion.order_active_rate }}%</b></div>
            </div>
          </a-card>
        </div>

        <a-card class="sa-card sa-products" :bordered="false">
          <div class="sa-card-title">商品贡献 TOP10</div>
          <a-table
            v-if="report.products.length"
            :data="report.products"
            :pagination="false"
            :bordered="false"
            size="small"
            row-key="product_id"
          >
            <template #columns>
              <a-table-column title="商品" data-index="title" :width="380" ellipsis tooltip />
              <a-table-column title="订单量" data-index="orders" :width="100" align="right" />
              <a-table-column title="已支付" data-index="paid" :width="100" align="right" />
              <a-table-column v-if="canFinance" title="收款金额" :width="130" align="right">
                <template #cell="{ record }"><span class="sa-price">{{ money(record.pay_amount) }}</span></template>
              </a-table-column>
              <a-table-column v-if="canCommission" title="预计佣金" :width="130" align="right">
                <template #cell="{ record }"><span class="sa-price">{{ money(record.commission) }}</span></template>
              </a-table-column>
            </template>
          </a-table>
          <a-empty v-else description="本期暂无商品数据" />
        </a-card>
      </template>
      <a-empty v-else-if="!loading" description="暂无投放数据" />
    </a-spin>
  </a-drawer>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import { IconRefresh } from '@arco-design/web-vue/es/icon';
  import { getSalesAnalytics, SalesAnalytics } from '@/api/admin';
  import { moneyShort } from '@/utils';
  import usePermission from '@/hooks/permission';

  const props = withDefaults(defineProps<{
    visible: boolean;
    salesId: number;
    channelName?: string;
  }>(), { channelName: '' });
  const emit = defineEmits<{ (e: 'update:visible', v: boolean): void }>();
  const perm = usePermission();
  const canCommission = computed(() => perm.has('order.commission_view'));
  const canFinance = computed(() => perm.has('order.finance_view'));

  const loading = ref(false);
  const report = ref<SalesAnalytics | null>(null);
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

  function pad(n: number): string { return String(n).padStart(2, '0'); }
  function fmt(d: Date): string { return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`; }
  function today(): string { return fmt(new Date()); }
  function monthStart(): string { const d = new Date(); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-01`; }
  function addDays(base: Date, days: number): Date { const d = new Date(base); d.setDate(d.getDate() + days); return d; }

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
    } else range.value = [monthStart(), today()];
    void load();
  }

  function onRangeChange(): void {
    preset.value = 'custom';
    void load();
  }

  async function load(): Promise<void> {
    if (!props.visible || !props.salesId) return;
    loading.value = true;
    try {
      const res = await getSalesAnalytics(props.salesId, { start: range.value[0], end: range.value[1] });
      report.value = res.data;
    } catch (e: any) {
      report.value = null;
      Message.error(e?.message || '投放数据加载失败');
    } finally {
      loading.value = false;
    }
  }

  watch(
    () => props.visible,
    (v) => {
      if (!v) return;
      if (!report.value || report.value.channel.id !== props.salesId) {
        preset.value = 'month';
        range.value = [monthStart(), today()];
      }
      void load();
    },
  );

  watch(
    () => props.salesId,
    () => { if (props.visible) void load(); },
  );

  function closeDrawer(): void { emit('update:visible', false); }

  const kpis = computed(() => {
    const r = report.value;
    if (!r) return [];
    const v = r.visit;
    const o = r.orders;
    return [
      { label: '总访问', value: v.total_visits, sub: '5 类页面合计' },
      { label: '商品访问', value: v.product_pv, sub: '产品详情页' },
      { label: '下单页访问', value: v.order_pv, sub: `支付页 ${v.pay_pv}` },
      { label: '订单量', value: o.orders, sub: `客户 ${o.customers}` },
      { label: '已支付', value: o.paid, sub: `支付率 ${r.conversion.order_pay_rate}%` },
      { label: '收款金额', value: money(o.pay_amount), sub: `客单价 ${money(o.paid > 0 ? o.pay_amount / o.paid : 0)}`, tone: 'price' },
      { label: '预计佣金', value: money(o.commission), sub: '预计佣金口径', tone: 'price' },
    ].filter((it) => {
      if (it.label === '收款金额' && !canFinance.value) return false;
      if (it.label === '预计佣金' && !canCommission.value) return false;
      return true;
    });
  });

  const funnel = computed(() => {
    const r = report.value;
    if (!r) return [];
    const base = Math.max(1, r.orders.orders);
    const pct = (n: number) => Math.min(100, Math.round(n / base * 1000) / 10);
    return [
      { label: '订单量', value: r.orders.orders, rate: 100 },
      { label: '已支付', value: r.orders.paid, rate: pct(r.orders.paid) },
      { label: '已发货', value: r.orders.shipped, rate: pct(r.orders.shipped) },
      { label: '已激活', value: r.orders.active, rate: pct(r.orders.active) },
    ];
  });

  const trendOptions = computed(() => {
    const rows = report.value?.trend ?? [];
    return {
      tooltip: { trigger: 'axis' },
      legend: { data: canCommission.value ? ['商品访问', '订单量', '预计佣金'] : ['商品访问', '订单量'], left: 'center', top: 0 },
      grid: { left: 44, right: 58, top: 38, bottom: 28 },
      xAxis: { type: 'category', data: rows.map((r) => r.date), axisLabel: { fontSize: 11 } },
      yAxis: [
        { type: 'value', name: '访问/订单', minInterval: 1 },
        { type: 'value', name: '佣金', axisLabel: { formatter: (v: number) => `¥${v}` } },
      ],
      series: [
        { name: '商品访问', type: 'bar', barMaxWidth: 18, data: rows.map((r) => r.product_pv), itemStyle: { color: 'rgb(22,93,255)', borderRadius: [3, 3, 0, 0] } },
        { name: '订单量', type: 'line', smooth: true, symbolSize: 4, data: rows.map((r) => r.orders), itemStyle: { color: 'rgb(0,180,42)' } },
        ...(canCommission.value ? [{ name: '预计佣金', type: 'line', yAxisIndex: 1, smooth: true, symbolSize: 4, data: rows.map((r) => r.commission), itemStyle: { color: 'rgb(245,63,63)' } }] : []),
      ],
    };
  });
</script>

<style scoped lang="less">
  .sa-title { display: flex; align-items: baseline; gap: 10px; }
  .sa-title-sub { color: var(--color-text-3); font-size: 12px; font-weight: 400; }
  .sa-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 14px; background: var(--color-fill-1); border-radius: 8px; }
  .sa-name { display: flex; align-items: center; gap: 8px; color: var(--color-text-1); font-size: 15px; font-weight: 600; }
  .sa-code { padding: 0 6px; color: var(--color-text-3); font-family: 'SF Mono', Menlo, Consolas, monospace; font-size: 11px; font-weight: 400; background: var(--color-fill-2); border-radius: 3px; }
  .sa-meta { display: flex; gap: 14px; margin-top: 5px; color: var(--color-text-3); font-size: 12px; }
  .sa-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
  .sa-kpis { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 8px; margin: 14px 0; }
  .sa-kpi { display: flex; flex-direction: column; gap: 3px; padding: 10px; background: var(--color-bg-2); border: 1px solid var(--color-border-1); border-radius: 8px; }
  .sa-kpi span { color: var(--color-text-3); font-size: 11px; }
  .sa-kpi b { color: var(--color-text-1); font-size: 19px; line-height: 25px; white-space: nowrap; }
  .sa-kpi b.price { color: rgb(var(--red-6)); }
  .sa-kpi em { overflow: hidden; color: var(--color-text-3); font-size: 11px; font-style: normal; white-space: nowrap; text-overflow: ellipsis; }
  .sa-grid { display: grid; grid-template-columns: minmax(0, 1.55fr) minmax(300px, 1fr); gap: 12px; }
  .sa-card { background: var(--color-bg-2); border: 1px solid var(--color-border-1); border-radius: 8px; }
  .sa-card-title { margin-bottom: 10px; color: var(--color-text-2); font-size: 13px; font-weight: 600; }
  .sa-funnel-row { margin-bottom: 13px; }
  .sa-funnel-head { display: flex; justify-content: space-between; margin-bottom: 4px; color: var(--color-text-3); font-size: 12px; }
  .sa-funnel-head b { color: var(--color-text-1); }
  .sa-funnel-head em { margin-left: 5px; font-style: normal; }
  .sa-conversion { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; padding-top: 8px; border-top: 1px dashed var(--color-border-1); }
  .sa-conversion > div { display: flex; justify-content: space-between; padding: 4px 0; color: var(--color-text-3); font-size: 12px; }
  .sa-conversion b { color: var(--color-text-1); }
  .sa-products { margin-top: 12px; }
  .sa-price { color: rgb(var(--red-6)); }
  @media (max-width: 1200px) {
    .sa-kpis { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    .sa-grid { grid-template-columns: minmax(0, 1fr); }
  }
  @media (max-width: 760px) {
    .sa-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  }
</style>
