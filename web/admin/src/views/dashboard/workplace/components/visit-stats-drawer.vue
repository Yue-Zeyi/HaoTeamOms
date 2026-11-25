<template>
  <a-drawer
    :visible="visible"
    :width="1200"
    title="访问统计"
    unmount-on-close
    :footer="false"
    @cancel="close"
  >
    <div class="visit-drawer">
      <!-- 筛选栏 -->
      <div class="visit-bar">
        <div class="bar-left">
          <a-radio-group v-model="quick" type="button" size="small" @change="onQuickChange">
            <a-radio value="today">今天</a-radio>
            <a-radio value="yesterday">昨天</a-radio>
            <a-radio value="7d">近 7 天</a-radio>
            <a-radio value="30d">近 30 天</a-radio>
            <a-radio value="custom">自定义</a-radio>
          </a-radio-group>
          <a-range-picker
            v-model="range"
            value-format="YYYY-MM-DD"
            size="small"
            :disabled-date="disableFuture"
            style="width: 238px"
            @change="onRangeChange"
          />
        </div>
        <div class="bar-right">
          <span v-if="updatedAt" class="updated">更新于 {{ updatedAt }}</span>
          <a-button size="small" type="text" :loading="loading" @click="refresh">
            <template #icon><icon-refresh /></template>
            刷新
          </a-button>
        </div>
      </div>

      <a-alert type="info" class="visit-tip">
        统计的是页面访问次数，不是独立访客人数；同一用户多次打开会重复计数。
      </a-alert>

      <a-spin :loading="loading" style="width: 100%">
        <template v-if="overview">
          <!-- KPI -->
          <div class="visit-kpi">
            <div v-for="k in kpis" :key="k.label" class="kpi-card">
              <span class="kpi-icon" :style="{ background: k.bg, color: k.color }">
                <component :is="k.icon" />
              </span>
              <div class="kpi-body">
                <div class="kpi-label">{{ k.label }}</div>
                <div class="kpi-value">{{ fmt(k.value) }}</div>
                <div class="kpi-sub">{{ k.sub }}</div>
              </div>
            </div>
          </div>

          <div class="visit-grid">
            <!-- 页面转化 -->
            <a-card class="visit-card" :bordered="false">
              <template #title>
                <div class="card-head">
                  <span>页面转化</span>
                  <a-tag size="small" color="arcoblue">按访问次数</a-tag>
                </div>
              </template>

              <div class="flow-list">
                <div v-for="f in funnelRows" :key="f.key" class="flow-row">
                  <div class="flow-top">
                    <span class="flow-label">
                      <i class="flow-dot" :style="{ background: f.color }"></i>
                      {{ f.label }}
                    </span>
                    <span class="flow-count">{{ fmt(f.count) }}</span>
                  </div>
                  <div class="flow-track">
                    <i :style="{ width: f.width + '%', background: f.color }"></i>
                  </div>
                  <div class="flow-meta">
                    <span>{{ f.rateLabel }}</span>
                    <span class="flow-rate" :class="f.cls">{{ f.rateText }}</span>
                  </div>
                </div>
              </div>

              <div class="flow-note">
                <span>
                  下单页直达结果页 <b>{{ fmt(s.order_to_result) }}</b> 次
                  （{{ rateText(s.order_to_result, s.order_pv) }}）
                </span>
                <span>
                  结果页总到达率
                  <b>{{ rateText(s.order_to_result + s.pay_to_result, s.order_pv) }}</b>
                </span>
              </div>
            </a-card>

            <!-- 趋势 -->
            <a-card class="visit-card" :bordered="false">
              <template #title>
                <div class="card-head">
                  <span>访问趋势</span>
                  <a-radio-group v-model="trendMode" type="button" size="mini">
                    <a-radio value="pv">访问量</a-radio>
                    <a-radio value="rate">转化率</a-radio>
                  </a-radio-group>
                </div>
              </template>
              <Chart :options="trendOptions" style="height: 258px" />
            </a-card>
          </div>

          <!-- 维度明细 -->
          <a-card class="visit-card mt16" :bordered="false">
            <template #title>
              <div class="card-head">
                <span>访问明细</span>
                <span class="card-sub">{{ scopeText }}</span>
              </div>
            </template>

            <a-tabs v-if="hasAll" v-model:active-key="activeTab" class="dim-tabs" @change="onTabChange">
              <a-tab-pane key="product" title="产品" />
              <a-tab-pane key="shop_user" title="店铺用户" />
              <a-tab-pane key="channel" title="销售渠道" />
            </a-tabs>

            <div class="table-bar">
              <a-input-search
                v-model="keyword"
                :placeholder="searchPlaceholder"
                allow-clear
                style="width: 280px"
                @search="onSearch"
              />
              <span class="table-hint">
                {{ hasAll ? '按访问量从高到低' : '仅展示自己店铺' }}
              </span>
            </div>

            <a-table
              :data="rows"
              :loading="tableLoading"
              :bordered="false"
              :pagination="pagination"
              row-key="dimension_id"
              :scroll="{ x: 950 }"
              class="dim-table"
              @page-change="onPageChange"
              @page-size-change="onPageSizeChange"
            >
              <template #columns>
                <template v-if="activeTab === 'product'">
                  <a-table-column title="产品" :width="270">
                    <template #cell="{ record }">
                      <div class="dim-main">{{ record.title || `#${record.dimension_id}` }}</div>
                      <div class="dim-sub">
                        #{{ record.dimension_id }}
                        <span v-if="record.product_type"> · {{ productTypeText(record.product_type) }}</span>
                        <span v-if="record.operator"> · {{ operatorText(record.operator) }}</span>
                        <span v-if="record.status !== null && record.status !== 1" class="dim-off">
                          · {{ record.status === 2 ? '已下架' : '草稿' }}
                        </span>
                      </div>
                    </template>
                  </a-table-column>
                  <a-table-column title="产品访问" :width="86" align="right">
                    <template #cell="{ record }"><span class="num strong">{{ fmt(record.product_pv) }}</span></template>
                  </a-table-column>
                  <a-table-column title="下单页" :width="80" align="right">
                    <template #cell="{ record }"><span class="num">{{ fmt(record.order_pv) }}</span></template>
                  </a-table-column>
                  <a-table-column title="支付页" :width="80" align="right">
                    <template #cell="{ record }"><span class="num">{{ fmt(record.pay_pv) }}</span></template>
                  </a-table-column>
                  <a-table-column title="结果页" :width="80" align="right">
                    <template #cell="{ record }"><span class="num">{{ fmt(record.result_pv) }}</span></template>
                  </a-table-column>
                  <a-table-column title="产品→下单率" :width="120" align="center">
                    <template #cell="{ record }">
                      <div class="rate-main" :class="rateCls(record.product_to_order, record.product_pv)">
                        {{ rateText(record.product_to_order, record.product_pv) }}
                      </div>
                      <div class="rate-sub">{{ fmt(record.product_to_order) }} / {{ fmt(record.product_pv) }}</div>
                    </template>
                  </a-table-column>
                  <a-table-column title="结果页到达率" :width="126" align="center">
                    <template #cell="{ record }">
                      <div class="rate-main" :class="rateCls(record.order_to_result + record.pay_to_result, record.order_pv)">
                        {{ rateText(record.order_to_result + record.pay_to_result, record.order_pv) }}
                      </div>
                      <div class="rate-sub">
                        {{ fmt(record.order_to_result + record.pay_to_result) }} / {{ fmt(record.order_pv) }}
                      </div>
                    </template>
                  </a-table-column>
                </template>

                <template v-else>
                  <a-table-column :title="activeTab === 'shop_user' ? '店铺用户' : '销售渠道'" :width="240">
                    <template #cell="{ record }">
                      <div class="dim-main">
                        {{ record.name || record.username || `#${record.dimension_id}` }}
                        <a-tag v-if="record.status === 0" size="small" color="gray">已停用</a-tag>
                      </div>
                      <div class="dim-sub">
                        <template v-if="activeTab === 'shop_user'">
                          {{ record.username || '—' }}
                          <span v-if="record.shop_code"> · {{ record.shop_code }}</span>
                        </template>
                        <template v-else>{{ record.code || '—' }}</template>
                      </div>
                    </template>
                  </a-table-column>
                  <a-table-column title="总访问" :width="82" align="right">
                    <template #cell="{ record }"><span class="num strong">{{ fmt(record.total_pv) }}</span></template>
                  </a-table-column>
                  <a-table-column title="首页" :width="70" align="right">
                    <template #cell="{ record }"><span class="num">{{ fmt(record.home_pv) }}</span></template>
                  </a-table-column>
                  <a-table-column title="产品" :width="70" align="right">
                    <template #cell="{ record }"><span class="num">{{ fmt(record.product_pv) }}</span></template>
                  </a-table-column>
                  <a-table-column title="下单" :width="70" align="right">
                    <template #cell="{ record }"><span class="num">{{ fmt(record.order_pv) }}</span></template>
                  </a-table-column>
                  <a-table-column title="支付" :width="70" align="right">
                    <template #cell="{ record }"><span class="num">{{ fmt(record.pay_pv) }}</span></template>
                  </a-table-column>
                  <a-table-column title="结果" :width="70" align="right">
                    <template #cell="{ record }"><span class="num">{{ fmt(record.result_pv) }}</span></template>
                  </a-table-column>
                  <a-table-column title="结果页到达率" :width="126" align="center">
                    <template #cell="{ record }">
                      <div class="rate-main" :class="rateCls(record.order_to_result + record.pay_to_result, record.order_pv)">
                        {{ rateText(record.order_to_result + record.pay_to_result, record.order_pv) }}
                      </div>
                      <div class="rate-sub">{{ fmt(record.result_pv) }} / {{ fmt(record.order_pv) }}</div>
                    </template>
                  </a-table-column>
                </template>
              </template>

              <template #empty>
                <a-empty description="所选时间范围暂无访问数据" />
              </template>
            </a-table>
          </a-card>
        </template>

        <a-empty v-else-if="!loading" description="加载失败，请稍后重试">
          <a-button type="primary" @click="refresh">重新加载</a-button>
        </a-empty>
      </a-spin>
    </div>
  </a-drawer>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import {
    IconHome, IconFile, IconEdit, IconThunderbolt, IconCheckCircle, IconBarChart, IconRefresh,
  } from '@arco-design/web-vue/es/icon';
  import dayjs from 'dayjs';
  import {
    getVisitOverview, getVisitDimensions, VisitOverview, VisitSummary, VisitDimensionRow,
  } from '@/api/visit';

  const props = defineProps<{ visible: boolean }>();
  const emit = defineEmits<{ (e: 'update:visible', value: boolean): void }>();

  type Quick = 'today' | 'yesterday' | '7d' | '30d' | 'custom';
  type DimType = 'product' | 'shop_user' | 'channel';

  const quick = ref<Quick>('7d');
  const range = ref<any[]>([]);
  const loading = ref(false);
  const tableLoading = ref(false);
  const overview = ref<VisitOverview | null>(null);
  const rows = ref<VisitDimensionRow[]>([]);
  const total = ref(0);
  const page = ref(1);
  const pageSize = ref(10);
  const keyword = ref('');
  const activeTab = ref<DimType>('product');
  const trendMode = ref<'pv' | 'rate'>('pv');
  const updatedAt = ref('');
  let refreshTimer: number | undefined;

  const emptySummary = (): VisitSummary => ({
    home_pv: 0, product_pv: 0, order_pv: 0, pay_pv: 0, result_pv: 0,
    home_to_product: 0, product_to_order: 0, order_to_pay: 0,
    order_to_result: 0, pay_to_result: 0, total_pv: 0,
  });

  const s = computed<VisitSummary>(() => overview.value?.summary ?? emptySummary());
  const hasAll = computed(() => overview.value?.scope === 'all');
  const scopeText = computed(() => (hasAll.value ? '全站数据' : '我的店铺数据'));

  const fmt = (v: number | string | undefined | null) =>
    Number(v ?? 0).toLocaleString('zh-CN');

  const rateNum = (numerator: number, denominator: number): number | null => {
    if (denominator <= 0) return null;
    // 页面访问是 PV 口径，回退/刷新可能让转化次数略大于分母；
    // 作为「率」展示时封顶 100%，原始次数仍按真实值展示。
    return Math.min(100, (numerator / denominator) * 100);
  };

  const rateText = (numerator: number, denominator: number): string => {
    const v = rateNum(numerator, denominator);
    return v === null ? '—' : `${v.toFixed(1)}%`;
  };

  const rateCls = (numerator: number, denominator: number): string => {
    const v = rateNum(numerator, denominator);
    if (v === null) return 'is-empty';
    return v >= 50 ? 'is-good' : v >= 25 ? 'is-mid' : 'is-bad';
  };

  const kpis = computed(() => {
    const x = s.value;
    const prefix = hasAll.value ? '' : '我的店铺 · ';
    return [
      { label: '总访问', value: x.total_pv, sub: `${prefix}5 类页面合计`, icon: IconBarChart, bg: 'rgba(var(--arcoblue-6), .1)', color: 'rgb(var(--arcoblue-6))' },
      { label: '首页', value: x.home_pv, sub: '店铺首页访问', icon: IconHome, bg: 'rgba(var(--cyan-6), .1)', color: 'rgb(var(--cyan-6))' },
      { label: '产品详情', value: x.product_pv, sub: '产品页访问', icon: IconFile, bg: 'rgba(var(--purple-6), .1)', color: 'rgb(var(--purple-6))' },
      { label: '下单页', value: x.order_pv, sub: '进入下单', icon: IconEdit, bg: 'rgba(var(--orange-6), .1)', color: 'rgb(var(--orange-6))' },
      { label: '支付页', value: x.pay_pv, sub: '进入收银台', icon: IconThunderbolt, bg: 'rgba(var(--gold-6), .1)', color: 'rgb(var(--gold-6))' },
      { label: '结果页', value: x.result_pv, sub: '提交结果', icon: IconCheckCircle, bg: 'rgba(var(--green-6), .1)', color: 'rgb(var(--green-6))' },
    ];
  });

  const funnelRows = computed(() => {
    const x = s.value;
    // 以首页为漏斗基准，才能看出逐级流失；首页没有数据时退化为最大值
    const base = x.home_pv > 0
      ? x.home_pv
      : Math.max(x.product_pv, x.order_pv, x.pay_pv, x.result_pv, 1);
    const width = (v: number) => Math.min(100, Math.max(v > 0 ? 2 : 0, Math.round((v / base) * 100)));
    return [
      { key: 'home', label: '首页', count: x.home_pv, width: width(x.home_pv), color: '#249EFF', rateLabel: '起点', rateText: fmt(x.home_pv), cls: 'is-empty' },
      { key: 'product', label: '产品详情', count: x.product_pv, width: width(x.product_pv), color: '#14C9C9', rateLabel: '首页→产品', rateText: rateText(x.home_to_product, x.home_pv), cls: rateCls(x.home_to_product, x.home_pv) },
      { key: 'order', label: '下单页', count: x.order_pv, width: width(x.order_pv), color: '#FF9A2E', rateLabel: '产品→下单', rateText: rateText(x.product_to_order, x.product_pv), cls: rateCls(x.product_to_order, x.product_pv) },
      { key: 'pay', label: '支付页', count: x.pay_pv, width: width(x.pay_pv), color: '#8E5BFF', rateLabel: '下单→支付', rateText: rateText(x.order_to_pay, x.order_pv), cls: rateCls(x.order_to_pay, x.order_pv) },
      { key: 'result', label: '结果页', count: x.result_pv, width: width(x.result_pv), color: '#00B42A', rateLabel: '支付→结果', rateText: rateText(x.pay_to_result, x.pay_pv), cls: rateCls(x.pay_to_result, x.pay_pv) },
    ];
  });

  const trendOptions = computed<any>(() => {
    const points = overview.value?.trend ?? [];
    const labels = points.map((p) => p.date.slice(5));
    const isRate = trendMode.value === 'rate';

    const series = isRate
      ? [
          { name: '首页→产品', color: '#14C9C9', data: points.map((p) => Number(rateNum(p.home_to_product, p.home_pv)?.toFixed(1) ?? 0)) },
          { name: '产品→下单', color: '#FF9A2E', data: points.map((p) => Number(rateNum(p.product_to_order, p.product_pv)?.toFixed(1) ?? 0)) },
          { name: '下单→支付', color: '#8E5BFF', data: points.map((p) => Number(rateNum(p.order_to_pay, p.order_pv)?.toFixed(1) ?? 0)) },
          { name: '支付→结果', color: '#00B42A', data: points.map((p) => Number(rateNum(p.pay_to_result, p.pay_pv)?.toFixed(1) ?? 0)) },
        ]
      : [
          { name: '首页', color: '#249EFF', data: points.map((p) => p.home_pv) },
          { name: '产品详情', color: '#14C9C9', data: points.map((p) => p.product_pv) },
          { name: '下单页', color: '#FF9A2E', data: points.map((p) => p.order_pv) },
          { name: '支付页', color: '#8E5BFF', data: points.map((p) => p.pay_pv) },
          { name: '结果页', color: '#00B42A', data: points.map((p) => p.result_pv) },
        ];

    return {
      tooltip: {
        trigger: 'axis',
        valueFormatter: (v: any) => (isRate ? `${v}%` : `${Number(v).toLocaleString('zh-CN')} 次`),
      },
      legend: {
        top: 2,
        left: 0,
        icon: 'circle',
        itemWidth: 8,
        itemHeight: 8,
        itemGap: 14,
        textStyle: { color: '#4E5969', fontSize: 11 },
      },
      grid: { left: 44, right: 18, top: 42, bottom: 24 },
      xAxis: {
        type: 'category',
        boundaryGap: false,
        data: labels,
        axisLine: { show: false },
        axisTick: { show: false },
        axisLabel: {
          color: '#86909C',
          fontSize: 11,
          // 长区间自动稀疏刻度，避免 366 天标签糊成一片
          interval: labels.length > 60 ? Math.ceil(labels.length / 12) : 0,
        },
      },
      yAxis: {
        type: 'value',
        minInterval: isRate ? 10 : 1,
        max: isRate ? 100 : undefined,
        axisLine: { show: false },
        axisTick: { show: false },
        axisLabel: {
          color: '#86909C',
          fontSize: 11,
          formatter: (v: number) => (isRate ? `${v}%` : String(v)),
        },
        splitLine: { lineStyle: { color: '#F2F3F5' } },
      },
      series: series.map((x) => ({
        name: x.name,
        type: 'line',
        smooth: true,
        showSymbol: points.length <= 15,
        symbolSize: 5,
        data: x.data,
        itemStyle: { color: x.color },
        lineStyle: { width: 2.5, color: x.color },
      })),
    };
  });

  const pagination = computed(() => ({
    current: page.value,
    pageSize: pageSize.value,
    total: total.value,
    showTotal: true,
    showPageSize: true,
    pageSizeOptions: [10, 20, 50],
  }));

  const searchPlaceholder = computed(() => {
    if (activeTab.value === 'product') return '搜索产品名称 / 产品 ID';
    if (activeTab.value === 'shop_user') return '搜索用户名 / 店铺码';
    return '搜索渠道名称 / 渠道码';
  });

  const productTypeText = (v: string) => (v === 'broadband' ? '宽带' : v === 'sim' ? '号卡' : v || '—');
  const operatorText = (v: string) =>
    ({ mobile: '移动', unicom: '联通', telecom: '电信', broadcast: '广电' } as Record<string, string>)[v] ?? v;

  const disableFuture = (current: Date) => dayjs(current).isAfter(dayjs(), 'day');

  const currentRange = (): [string, string] => {
    const start = dayjs(range.value?.[0]).format('YYYY-MM-DD');
    const end = dayjs(range.value?.[1]).format('YYYY-MM-DD');
    return [start, end];
  };

  const setRange = (start: dayjs.Dayjs, end: dayjs.Dayjs) => {
    range.value = [start.format('YYYY-MM-DD'), end.format('YYYY-MM-DD')];
  };

  const onQuickChange = (value: any) => {
    const today = dayjs();
    if (value === 'today') {
      quick.value = 'today';
      setRange(today, today);
    } else if (value === 'yesterday') {
      quick.value = 'yesterday';
      setRange(today.subtract(1, 'day'), today.subtract(1, 'day'));
    } else if (value === '7d') {
      quick.value = '7d';
      setRange(today.subtract(6, 'day'), today);
    } else if (value === '30d') {
      quick.value = '30d';
      setRange(today.subtract(29, 'day'), today);
    } else {
      quick.value = 'custom';
      return;
    }
    page.value = 1;
    void reload();
  };

  const onRangeChange = () => {
    if (!range.value?.[0] || !range.value?.[1]) return;
    quick.value = 'custom';
    page.value = 1;
    void reload();
  };

  const loadDimensions = async (silent = false) => {
    if (!range.value?.[0] || !range.value?.[1]) return;
    if (!silent) tableLoading.value = true;
    try {
      const [start, end] = currentRange();
      const type: DimType = hasAll.value ? activeTab.value : 'shop_user';
      const res = await getVisitDimensions({
        type,
        start,
        end,
        keyword: keyword.value.trim() || undefined,
        sort: type === 'product' ? 'product_pv' : 'visits',
        order: 'desc',
        page: page.value,
        pageSize: pageSize.value,
      });
      rows.value = res.data.list ?? [];
      total.value = Number(res.data.total) || 0;
    } catch (e: any) {
      if (!silent) Message.error(e?.message || '访问明细加载失败');
    } finally {
      if (!silent) tableLoading.value = false;
    }
  };

  const reload = async (silent = false) => {
    if (!range.value?.[0] || !range.value?.[1]) return;
    if (!silent) loading.value = true;
    try {
      const [start, end] = currentRange();
      const res = await getVisitOverview({ start, end });
      overview.value = res.data;
      // 后端会把未来日期/超长区间截断，回写实际统计区间，避免界面与实际不一致
      if (res.data.start !== start || res.data.end !== end) {
        range.value = [res.data.start, res.data.end];
      }
      // 没有全站权限时固定看自己的店铺
      if (res.data.scope === 'own') activeTab.value = 'shop_user';
      await loadDimensions(silent);
      updatedAt.value = dayjs().format('HH:mm:ss');
      scheduleRefresh();
    } catch (e: any) {
      if (!silent) Message.error(e?.message || '访问统计加载失败');
    } finally {
      if (!silent) loading.value = false;
    }
  };

  const refresh = () => {
    page.value = 1;
    void reload();
  };

  const onTabChange = () => {
    page.value = 1;
    keyword.value = '';
    void loadDimensions();
  };

  const onSearch = () => {
    page.value = 1;
    void loadDimensions();
  };

  const onPageChange = (p: number) => {
    page.value = p;
    void loadDimensions();
  };

  const onPageSizeChange = (size: number) => {
    pageSize.value = size;
    page.value = 1;
    void loadDimensions();
  };

  const scheduleRefresh = () => {
    if (refreshTimer) {
      window.clearInterval(refreshTimer);
      refreshTimer = undefined;
    }
    const [, end] = currentRange();
    if (props.visible && end === dayjs().format('YYYY-MM-DD')) {
      refreshTimer = window.setInterval(() => {
        if (document.visibilityState === 'visible') void reload(true);
      }, 30000);
    }
  };

  const close = () => {
    emit('update:visible', false);
  };

  const resetDefaultRange = () => {
    quick.value = '7d';
    setRange(dayjs().subtract(6, 'day'), dayjs());
    activeTab.value = 'product';
    keyword.value = '';
    page.value = 1;
  };

  watch(
    () => props.visible,
    (visible) => {
      if (visible) {
        if (!range.value?.[0] || !range.value?.[1]) resetDefaultRange();
        void reload();
      } else if (refreshTimer) {
        window.clearInterval(refreshTimer);
        refreshTimer = undefined;
      }
    },
    { immediate: true },
  );

  onBeforeUnmount(() => {
    if (refreshTimer) window.clearInterval(refreshTimer);
  });
</script>

<style scoped lang="less">
  .visit-drawer {
    padding-bottom: 8px;
  }

  .visit-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
  }

  .bar-left {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
  }

  .bar-right {
    display: flex;
    align-items: center;
    gap: 4px;
  }

  .updated {
    color: var(--color-text-3);
    font-size: 12px;
    font-variant-numeric: tabular-nums;
  }

  .visit-tip {
    margin-bottom: 16px;
  }

  .visit-kpi {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 16px;
  }

  .kpi-card {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
    padding: 14px 14px;
    background: #fff;
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
  }

  .kpi-icon {
    display: flex;
    flex: 0 0 36px;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    border-radius: 9px;
    font-size: 18px;
  }

  .kpi-body {
    min-width: 0;
  }

  .kpi-label {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 16px;
    white-space: nowrap;
  }

  .kpi-value {
    overflow: hidden;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 22px;
    line-height: 28px;
    white-space: nowrap;
    text-overflow: ellipsis;
    font-variant-numeric: tabular-nums;
  }

  .kpi-sub {
    overflow: hidden;
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 15px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .visit-grid {
    display: grid;
    grid-template-columns: minmax(0, 0.9fr) minmax(0, 1.1fr);
    gap: 16px;
  }

  .visit-card {
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
  }

  .card-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
  }

  .card-sub {
    color: var(--color-text-3);
    font-weight: normal;
    font-size: 12px;
  }

  .flow-list {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  .flow-row {
    min-width: 0;
  }

  .flow-top {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    margin-bottom: 5px;
  }

  .flow-label {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: var(--color-text-2);
    font-size: 12.5px;
  }

  .flow-dot {
    display: inline-block;
    width: 7px;
    height: 7px;
    border-radius: 50%;
  }

  .flow-count {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 14px;
    font-variant-numeric: tabular-nums;
  }

  .flow-track {
    height: 8px;
    overflow: hidden;
    background: var(--color-fill-2);
    border-radius: 999px;

    i {
      display: block;
      height: 100%;
      border-radius: 999px;
      transition: width 0.3s ease;
    }
  }

  .flow-meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: 4px;
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 15px;
  }

  .flow-rate {
    font-weight: 500;
    font-variant-numeric: tabular-nums;

    &.is-good { color: rgb(var(--green-6)); }
    &.is-mid { color: rgb(var(--orange-6)); }
    &.is-bad { color: rgb(var(--red-6)); }
    &.is-empty { color: var(--color-text-3); }
  }

  .flow-note {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 18px;
    margin-top: 14px;
    padding-top: 12px;
    border-top: 1px dashed var(--color-border-2);
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 17px;

    b {
      color: var(--color-text-1);
      font-weight: 600;
    }
  }

  .dim-tabs {
    margin-top: -4px;
  }

  .table-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin: 2px 0 12px;
  }

  .table-hint {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .dim-table {
    :deep(.arco-table-th) {
      background: var(--color-fill-1);
    }

    :deep(.arco-table-td) {
      padding: 10px 12px;
      vertical-align: middle;
    }
  }

  .dim-main {
    display: flex;
    align-items: center;
    gap: 6px;
    overflow: hidden;
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    line-height: 19px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .dim-sub {
    overflow: hidden;
    margin-top: 1px;
    color: var(--color-text-3);
    font-size: 11.5px;
    line-height: 16px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .dim-off {
    color: rgb(var(--red-6));
  }

  .num {
    color: var(--color-text-2);
    font-size: 13px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;

    &.strong {
      color: var(--color-text-1);
      font-weight: 600;
    }
  }

  .rate-main {
    font-weight: 600;
    font-size: 13px;
    line-height: 18px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;

    &.is-good { color: rgb(var(--green-6)); }
    &.is-mid { color: rgb(var(--orange-6)); }
    &.is-bad { color: rgb(var(--red-6)); }
    &.is-empty { color: var(--color-text-3); }
  }

  .rate-sub {
    color: var(--color-text-3);
    font-size: 10.5px;
    line-height: 15px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  @media (max-width: 1200px) {
    .visit-kpi {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }
  }

  @media (max-width: 900px) {
    .visit-grid {
      grid-template-columns: minmax(0, 1fr);
    }
  }

  @media (max-width: 640px) {
    .visit-kpi {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .table-bar {
      align-items: stretch;
      flex-direction: column;

      :deep(.arco-input-search) {
        width: 100% !important;
      }
    }
  }
</style>
