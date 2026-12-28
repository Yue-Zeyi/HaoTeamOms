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
        <!-- 原套餐 + 优惠后合并为一个模块，放在资费介绍上方；未填原套餐时只显示优惠后 -->
        <div v-if="tariff.originalPlan || summary" class="pdt-plan-compare">
          <p v-if="tariff.originalPlan" class="pdt-plan-line"><b>原套餐</b>：{{ originalPlanText }}</p>
          <p v-if="summary" class="pdt-plan-line"><b>优惠后</b>：{{ summary }}</p>
        </div>

        <section class="pdt-card">
          <h2 class="pdt-card-title">资费介绍</h2>

          <div v-if="firstCharge" class="pdt-callout">
            <span class="pdt-callout-label">首充</span>
            <p>{{ firstCharge }}</p>
          </div>

          <div v-if="tariff.lines.length" class="pdt-tariff">
            <ul>
              <li v-for="line in tariff.lines" :key="line">{{ line }}</li>
            </ul>
          </div>

          <div v-if="tariff.summary" class="pdt-summary-block">
            <span class="pdt-subtitle">综上所述</span>
            <p>{{ tariff.summary }}</p>
          </div>
        </section>

        <section class="pdt-card pdt-notice">
          <h2 class="pdt-card-title">温馨提示</h2>
          <div v-if="!isBroadbandProduct" class="pdt-callout pdt-callout--notice">
            <p>激活有效期7天，逾期未激活号码自动回收；激活后请立即插入手机并拨打一次电话，否则需二次实名认证。</p>
          </div>
          <ul v-if="infoRows.length || tariff.extraTips.length" class="pdt-notice-list">
            <li v-for="row in infoRows" :key="`row-${row.label}`">
              <b>{{ row.label }}</b>：{{ row.value }}
            </li>
            <li v-for="line in tariff.extraTips" :key="`tip-${line}`">{{ line }}</li>
          </ul>
        </section>

        <div class="pdt-compliance">
          <span class="pdt-compliance-icon" aria-hidden="true">!</span>
          <p>
            <b>公安部提醒您：</b>请勿将实名登记在您本人名下的电话卡转卖、租借给他人使用；电话卡一旦丢失，请及时挂失、注销。如被不法分子利用实施违法犯罪，您将依法承担相应法律责任。
          </p>
        </div>
      </main>
    </div>
  </div>
</template>

<script setup lang="ts">
  import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
  import {
    DisplayProduct, operatorName, themeOf, monthlyText, priceLabel as priceLabelOf, generalText, directionalText,
    voiceText, tariffSummary, firstChargeBadge, plainText, detailInfoRows,
    broadbandRateText, broadbandInstallCostText, isConvergedBroadband,
    tariffContent as buildTariffContent,
  } from './format';
  import { loadRegions, regionsSync } from '@/utils/region';

  const props = defineProps<{ product: DisplayProduct }>();
  const root = ref<HTMLElement | null>(null);
  const inner = ref<HTMLElement | null>(null);
  const scale = ref(1);
  const innerHeight = ref(1000);
  /** 地区数据加载完成后自增，驱动「发货 / 禁发地区」重新计算 */
  const regionTick = ref(0);
  let rootObserver: ResizeObserver | null = null;
  let innerObserver: ResizeObserver | null = null;

  const theme = computed(() => themeOf(props.product));
  const operator = computed(() => operatorName(props.product));
  const title = computed(() => String(props.product.title ?? '').trim() || '产品名称');
  const priceTitle = computed(() => priceLabelOf(props.product));
  const summary = computed(() => tariffSummary(props.product));
  const firstCharge = computed(() => plainText(props.product.first_charge_desc));
  const tariff = computed(() => buildTariffContent(props.product));
  const isBroadbandProduct = computed(() => String(props.product.product_type ?? '') === 'broadband');
  const originalPlanText = computed(() => {
    const text = tariff.value.originalPlan.trim();
    return text.replace(/^原套餐\s*[:：,，]?\s*/u, '') || text;
  });
  const infoRows = computed(() => {
    void regionTick.value;
    return detailInfoRows(props.product);
  });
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
          { label: priceTitle.value, value: monthlyText(props.product) },
          { label: '宽带速率', value: rate },
          { label: '通用流量', value: generalText(props.product) },
          { label: '通话', value: voiceText(props.product) },
        ];
      }
      const installCost = broadbandInstallCostText(props.product);
      return [
        { label: priceTitle.value, value: monthlyText(props.product) },
        { label: '宽带速率', value: rate },
        { label: '合约期', value: String(props.product.contract_period ?? '').trim() || '—' },
        installCost !== ''
          ? { label: '安装费', value: installCost }
          : { label: '安装方式', value: String(props.product.delivery_method ?? '').trim() || '—' },
      ];
    }
    return [
      { label: priceTitle.value, value: monthlyText(props.product) },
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
    if (!regionsSync().length) {
      loadRegions().then(() => { regionTick.value += 1; }).catch(() => {});
    }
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
    box-sizing: border-box;
    width: 750px;
    padding-top: 8px;
    transform-origin: 0 0;
    background: #f3f5f8;
  }

  .pdt-head {
    position: relative;
    margin: 0 12px;
    padding: 24px 20px 20px;
    overflow: hidden;
    border: 1px solid #e9edf3;
    border-radius: 18px;
    background: linear-gradient(135deg, #ffffff 0%, #ffffff 54%, var(--pdt-soft) 100%);
  }

  .pdt-head::before {
    content: '';
    position: absolute;
    top: -128px;
    right: -72px;
    width: 292px;
    height: 292px;
    border-radius: 50%;
    background: var(--pdt-soft);
    opacity: 0.8;
    pointer-events: none;
  }

  .pdt-head::after {
    content: '';
    position: absolute;
    top: -54px;
    right: 42px;
    width: 172px;
    height: 172px;
    border: 1px solid var(--pdt-accent);
    border-radius: 50%;
    opacity: 0.12;
    pointer-events: none;
  }

  .pdt-headline {
    position: relative;
    z-index: 2;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    min-width: 0;
  }

  .pdt-op {
    display: inline-flex;
    flex: 0 0 auto;
    align-items: center;
    gap: 7px;
    padding: 6px 14px;
    border: 1px solid #e9edf2;
    border-radius: 999px;
    background: #fff;
    color: var(--pdt-accent);
    font-size: 18px;
    font-weight: 600;
    line-height: 26px;
    white-space: nowrap;
  }

  .pdt-op::before {
    content: '';
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--pdt-accent);
  }

  .pdt-title {
    flex: 1;
    min-width: 0;
    margin: 0;
    overflow: hidden;
    color: #1d2635;
    font-size: 36px;
    font-weight: 800;
    line-height: 48px;
    letter-spacing: 0.2px;
    text-align: left;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .pdt-kpis {
    position: relative;
    z-index: 2;
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    margin-top: 24px;
    padding-top: 22px;
    border-top: 1px solid #e8ecf1;
  }

  .pdt-kpi {
    min-width: 0;
    padding: 0 8px;
    text-align: center;
    border-left: 1px solid #e9edf2;
  }
  .pdt-kpi:first-child { border-left: 0; }

  .pdt-kpi span {
    display: block;
    color: #5f6b7a;
    font-size: 19px;
    font-weight: 500;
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
    padding: 10px 12px 16px;
  }

  .pdt-card {
    margin-bottom: 16px;
    padding: 24px;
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

  .pdt-plan-compare {
    margin-bottom: 16px;
    padding: 18px 20px;
    border: 1px solid #e6e9ee;
    border-radius: 16px;
    background: #fff;
    box-shadow: 0 4px 14px rgba(20, 32, 56, 0.04);
  }

  .pdt-plan-line {
    margin: 0;
    color: #273142;
    font-size: 21px;
    font-weight: 600;
    line-height: 32px;
    word-break: break-word;
  }

  .pdt-plan-line + .pdt-plan-line {
    margin-top: 10px;
  }

  .pdt-plan-line b {
    color: var(--pdt-accent);
    font-weight: 800;
  }

  .pdt-callout {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    margin-top: 18px;
    padding: 14px 16px;
    overflow: hidden;
    border: 1px solid #eceff3;
    border-radius: 12px;
    background: #fafbfc;
  }

  .pdt-callout-label {
    flex: 0 0 auto;
    margin-top: 2px;
    padding: 2px 8px;
    border-radius: 6px;
    background: var(--pdt-accent);
    color: #fff;
    font-size: 17px;
    font-weight: 800;
    line-height: 24px;
  }

  .pdt-subtitle {
    display: block;
    color: #e53935;
    font-size: 21px;
    font-weight: 800;
    line-height: 30px;
  }

  .pdt-callout p {
    flex: 1;
    min-width: 0;
    margin: 0;
    color: #273142;
    font-size: 22px;
    font-weight: 700;
    line-height: 33px;
    word-break: break-word;
  }

  .pdt-notice .pdt-callout {
    margin-top: 0;
    margin-bottom: 14px;
  }

  .pdt-tariff {
    margin-top: 20px;
  }

  .pdt-summary-block {
    margin-top: 20px;
    padding: 18px 20px;
    border-radius: 14px;
    background: var(--pdt-soft);
  }

  .pdt-summary-block .pdt-subtitle {
    color: var(--pdt-accent);
  }

  .pdt-summary-block p {
    margin: 6px 0 0;
    color: #273142;
    font-size: 22px;
    font-weight: 500;
    line-height: 34px;
    word-break: break-word;
    white-space: pre-wrap;
  }

  .pdt-tariff ul {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .pdt-tariff li {
    position: relative;
    padding-left: 18px;
    color: #273142;
    font-size: 22px;
    font-weight: 500;
    line-height: 36px;
  }

  .pdt-tariff li + li {
    margin-top: 8px;
  }

  .pdt-tariff li::before {
    content: '';
    position: absolute;
    top: 14px;
    left: 2px;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--pdt-accent);
  }

  .pdt-notice {
    border: 1px solid #e3e7ee;
    background: #fff;
    box-shadow: 0 4px 16px rgba(20, 32, 56, 0.04);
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
    color: #273142;
    font-size: 22px;
    font-weight: 500;
    line-height: 36px;
    word-break: break-word;
  }

  .pdt-notice-list li + li {
    margin-top: 9px;
  }

  .pdt-notice-list li::before {
    content: '';
    position: absolute;
    top: 14px;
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
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 16px 18px;
    border: 1px solid #eeddd5;
    border-radius: 14px;
    background: #fffaf8;
    color: #533f36;
    font-size: 19px;
    font-weight: 500;
    line-height: 30px;
  }

  .pdt-compliance-icon {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    width: 30px;
    height: 30px;
    margin-top: 0;
    border-radius: 50%;
    background: #fbe9e7;
    color: #b42318;
    font-size: 18px;
    font-weight: 900;
    line-height: 30px;
  }

  .pdt-compliance p {
    flex: 1;
    min-width: 0;
    margin: 0;
  }

  .pdt-compliance b {
    color: #8a3b2a;
    font-weight: 800;
  }
</style>
