<template>
  <div ref="root" class="pdt-wrap" :style="{ ...themeVars, height: `${wrapperHeight}px` }">
    <div ref="inner" class="pdt-canvas" :style="{ transform: `scale(${scale})` }">
      <header class="pdt-head">
        <div class="pdt-headline">
          <h1 class="pdt-title">{{ title }}</h1>
          <span class="pdt-op">{{ operator }}</span>
        </div>

        <div class="pdt-kpis">
          <div v-for="item in metrics" :key="item.label" class="pdt-kpi">
            <span>{{ item.label }}</span>
            <b :class="{ 'is-compact': item.value.length > 6, 'is-micro': item.value.length > 7 }">{{ item.value }}</b>
          </div>
        </div>
      </header>

      <main class="pdt-body">
        <section class="pdt-card">
          <h2 class="pdt-card-title">资费介绍</h2>

          <div v-if="tariff.originalPlan" class="pdt-original">
            <span>原套餐</span>
            <b>{{ tariff.originalPlan }}</b>
          </div>

          <div class="pdt-highlight">
            <span class="pdt-highlight-tag">优惠后</span>
            <b>{{ summary }}</b>
          </div>

          <div v-if="firstCharge" class="pdt-charge">
            <p>{{ firstCharge }}</p>
          </div>

          <div v-if="tariff.lines.length" class="pdt-tariff">
            <span class="pdt-subtitle">资费说明</span>
            <ul>
              <li v-for="line in tariff.lines" :key="line">{{ line }}</li>
            </ul>
          </div>

          <div v-if="tariff.summary" class="pdt-summary-block">
            <span class="pdt-subtitle">综上所述</span>
            <p>{{ tariff.summary }}</p>
          </div>
        </section>

        <section v-if="infoRows.length || tariff.extraTips.length" class="pdt-card pdt-notice">
          <h2 class="pdt-card-title">温馨提示</h2>
          <ul class="pdt-notice-list">
            <li v-for="row in infoRows" :key="`row-${row.label}`">
              <b>{{ row.label }}</b>：{{ row.value }}
            </li>
            <li v-for="line in tariff.extraTips" :key="`tip-${line}`">{{ line }}</li>
          </ul>
        </section>

        <div class="pdt-compliance">
          本套餐为正规产品，仅限本人实名使用，严禁转借、转租、买卖或用于电话营销、骚扰诈骗等违法违规用途。
        </div>
      </main>
    </div>
  </div>
</template>

<script setup lang="ts">
  import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
  import {
    DisplayProduct, operatorName, themeOf, monthlyText, generalText, directionalText,
    voiceText, tariffSummary, firstChargeBadge, plainText, detailInfoRows,
    broadbandRateText, isConvergedBroadband,
    tariffContent as buildTariffContent,
  } from './format';

  const props = defineProps<{ product: DisplayProduct }>();
  const root = ref<HTMLElement | null>(null);
  const inner = ref<HTMLElement | null>(null);
  const scale = ref(1);
  const innerHeight = ref(1000);
  let rootObserver: ResizeObserver | null = null;
  let innerObserver: ResizeObserver | null = null;

  const theme = computed(() => themeOf(props.product));
  const operator = computed(() => operatorName(props.product));
  const title = computed(() => String(props.product.title ?? '').trim() || '产品名称');
  const summary = computed(() => tariffSummary(props.product));
  const firstCharge = computed(() => plainText(props.product.first_charge_desc));
  const tariff = computed(() => buildTariffContent(props.product));
  const infoRows = computed(() => detailInfoRows(props.product));
  const wrapperHeight = computed(() => Math.ceil(innerHeight.value * scale.value));

  const themeVars = computed(() => ({
    '--pdt-bg1': theme.value.bg1,
    '--pdt-bg2': theme.value.bg2,
    '--pdt-accent': theme.value.accent,
    '--pdt-soft': theme.value.accentSoft,
  }));

  const metrics = computed(() => {
    if (String(props.product.product_type ?? '') === 'broadband') {
      const rate = broadbandRateText(props.product);
      if (isConvergedBroadband(props.product)) {
        return [
          { label: '月租', value: monthlyText(props.product) },
          { label: '宽带速率', value: rate },
          { label: '通用流量', value: generalText(props.product) },
          { label: '通话', value: voiceText(props.product) },
        ];
      }
      return [
        { label: '月租', value: monthlyText(props.product) },
        { label: '宽带速率', value: rate },
        { label: '合约期', value: String(props.product.contract_period ?? '').trim() || '—' },
        { label: '安装方式', value: String(props.product.delivery_method ?? '').trim() || '—' },
      ];
    }
    return [
      { label: '月租', value: monthlyText(props.product) },
      { label: '通用流量', value: generalText(props.product) },
      { label: '定向流量', value: directionalText(props.product) },
      { label: '通话', value: voiceText(props.product) },
    ];
  });

  const measure = () => {
    if (!root.value) return;
    // 用 border-box 宽度计算缩放，避免预览容器出现滚动条时宽度变化导致反复重排。
    const width = root.value.getBoundingClientRect().width || 750;
    const next = width / 750;
    if (Math.abs(next - scale.value) > 0.0001) scale.value = next;
  };

  const measureHeight = () => {
    if (!inner.value) return;
    const next = inner.value.scrollHeight;
    if (next > 0 && Math.abs(next - innerHeight.value) > 1) innerHeight.value = next;
  };

  onMounted(() => {
    measure();
    measureHeight();
    if (typeof ResizeObserver !== 'undefined') {
      if (root.value) {
        rootObserver = new ResizeObserver(measure);
        rootObserver.observe(root.value);
      }
      if (inner.value) {
        innerObserver = new ResizeObserver(measureHeight);
        innerObserver.observe(inner.value);
      }
    }
    window.addEventListener('resize', measure);
  });

  watch(
    () => props.product,
    async () => {
      await nextTick();
      measure();
      measureHeight();
    },
    { deep: true },
  );

  onBeforeUnmount(() => {
    rootObserver?.disconnect();
    innerObserver?.disconnect();
    window.removeEventListener('resize', measure);
  });
</script>

<style scoped>
  .pdt-wrap {
    position: relative;
    width: 100%;
    overflow: hidden;
    border-radius: 16px;
    background: #f3f5f8;
    color: #1d2635;
    font-family: "PingFang SC", "Microsoft YaHei", "Noto Sans SC", sans-serif;
  }

  .pdt-canvas {
    position: absolute;
    top: 0;
    left: 0;
    width: 750px;
    transform-origin: 0 0;
    background: #f3f5f8;
  }

  .pdt-head {
    padding: 30px 24px 0;
    background:
      radial-gradient(circle at 86% 8%, rgba(255, 255, 255, 0.2), transparent 34%),
      linear-gradient(145deg, var(--pdt-bg1), var(--pdt-bg2));
  }

  .pdt-headline {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    min-width: 0;
  }

  .pdt-op {
    flex: 0 0 auto;
    padding: 6px 13px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.18);
    color: #fff;
    font-size: 20px;
    font-weight: 600;
    line-height: 27px;
    white-space: nowrap;
  }

  .pdt-title {
    flex: 1;
    min-width: 0;
    margin: 0;
    overflow: hidden;
    color: #fff;
    font-size: 40px;
    font-weight: 800;
    line-height: 50px;
    text-align: left;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .pdt-kpis {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    margin-top: 26px;
    overflow: hidden;
    border-radius: 18px 18px 0 0;
    background: #fff;
  }

  .pdt-kpi {
    min-width: 0;
    padding: 20px 8px 18px;
    text-align: center;
    border-left: 1px solid #edf0f4;
  }
  .pdt-kpi:first-child { border-left: 0; }

  .pdt-kpi span {
    display: block;
    color: #8b94a3;
    font-size: 19px;
    line-height: 26px;
  }

  .pdt-kpi b.is-compact {
    font-size: 22px;
    letter-spacing: -0.5px;
  }

  .pdt-kpi b.is-micro {
    font-size: 19px;
  }

  .pdt-kpi b {
    display: block;
    margin-top: 5px;
    overflow: hidden;
    color: var(--pdt-accent);
    font-size: 29px;
    font-weight: 800;
    line-height: 38px;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .pdt-body {
    padding: 16px 24px 24px;
  }

  .pdt-card {
    margin-bottom: 16px;
    padding: 22px;
    border-radius: 18px;
    background: #fff;
    box-shadow: 0 4px 14px rgba(20, 32, 56, 0.04);
  }

  .pdt-card-title {
    display: flex;
    align-items: center;
    gap: 10px;
    margin: 0 0 18px;
    color: #1d2635;
    font-size: 28px;
    font-weight: 800;
    line-height: 38px;
  }

  .pdt-card-title::before {
    content: '';
    width: 7px;
    height: 28px;
    border-radius: 4px;
    background: var(--pdt-accent);
  }

  .pdt-original {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 12px;
    padding: 2px 2px 12px;
    border-bottom: 1px dashed #e6e9ee;
  }

  .pdt-original span {
    flex: 0 0 auto;
    color: #8b94a3;
    font-size: 20px;
    line-height: 30px;
  }

  .pdt-original b {
    flex: 1;
    min-width: 0;
    color: #3c4656;
    font-size: 21px;
    font-weight: 700;
    line-height: 30px;
    word-break: break-word;
  }

  .pdt-highlight {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 16px;
    border-radius: 12px;
    background: var(--pdt-soft);
    color: #1d2635;
  }

  .pdt-highlight-tag {
    flex: 0 0 auto;
    padding: 3px 10px;
    border-radius: 7px;
    background: var(--pdt-accent);
    color: #fff;
    font-size: 18px;
    font-weight: 700;
    line-height: 27px;
  }

  .pdt-highlight b {
    flex: 1;
    min-width: 0;
    font-size: 22px;
    font-weight: 700;
    line-height: 33px;
    word-break: break-word;
  }

  .pdt-charge {
    margin-top: 12px;
    padding: 16px 18px;
    overflow: hidden;
    border-left: 6px solid var(--pdt-accent);
    border-radius: 10px;
    background: #f7f8fa;
  }

  .pdt-subtitle {
    display: block;
    color: #e53935;
    font-size: 21px;
    font-weight: 800;
    line-height: 30px;
  }

  .pdt-charge p {
    margin: 0;
    overflow: hidden;
    color: #263041;
    font-size: 22px;
    font-weight: 700;
    line-height: 34px;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .pdt-tariff {
    margin-top: 16px;
  }

  .pdt-tariff .pdt-subtitle {
    color: #3c4656;
  }

  .pdt-summary-block {
    margin-top: 16px;
    padding: 16px 18px;
    border-radius: 12px;
    background: var(--pdt-soft);
  }

  .pdt-summary-block .pdt-subtitle {
    color: var(--pdt-accent);
  }

  .pdt-summary-block p {
    margin: 6px 0 0;
    color: #3c4656;
    font-size: 21px;
    line-height: 32px;
    word-break: break-word;
    white-space: pre-wrap;
  }

  .pdt-tariff ul {
    margin: 8px 0 0;
    padding: 0;
    list-style: none;
  }

  .pdt-tariff li {
    position: relative;
    padding-left: 18px;
    color: #5b6472;
    font-size: 21px;
    line-height: 32px;
  }

  .pdt-tariff li + li {
    margin-top: 5px;
  }

  .pdt-tariff li::before {
    content: '';
    position: absolute;
    top: 13px;
    left: 2px;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--pdt-accent);
  }

  .pdt-notice {
    border: 2px solid var(--pdt-accent);
    background: #fff;
  }

  .pdt-notice .pdt-card-title {
    color: var(--pdt-accent);
  }

  .pdt-notice-list {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .pdt-notice-list li {
    position: relative;
    padding-left: 18px;
    color: #5b6472;
    font-size: 21px;
    line-height: 32px;
    word-break: break-word;
  }

  .pdt-notice-list li + li {
    margin-top: 7px;
  }

  .pdt-notice-list li::before {
    content: '';
    position: absolute;
    top: 13px;
    left: 2px;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--pdt-accent);
  }

  .pdt-notice-list b {
    color: #263041;
    font-weight: 800;
  }

  .pdt-compliance {
    padding: 18px;
    border: 1px dashed #cdd3dc;
    border-radius: 14px;
    background: #f8f9fb;
    color: #8a93a2;
    font-size: 19px;
    line-height: 30px;
  }
</style>
