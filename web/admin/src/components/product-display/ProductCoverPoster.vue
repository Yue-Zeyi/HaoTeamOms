<template>
  <div ref="root" class="pc-poster" :style="themeVars">
    <div class="pc-canvas" :style="{ transform: `scale(${scale})` }">
      <div class="pc-bg"></div>
      <span class="pc-orb pc-orb-a"></span>
      <span class="pc-orb pc-orb-b"></span>

      <div class="pc-head">
        <div class="pc-title-row">
          <i class="pc-accent-bar"></i>
          <h3 class="pc-title">{{ title }}</h3>
        </div>
        <span class="pc-op">{{ operator }}</span>
      </div>

      <div class="pc-hero">
        <div class="pc-total" :class="{ 'is-text': total.unit === '', 'is-long': total.value.length > 3 }">
          <span class="pc-total-label">{{ total.label }}</span>
          <div class="pc-total-line">
            <b>{{ total.value }}</b>
            <i v-if="total.unit">{{ total.unit }}</i>
          </div>
          <div v-if="age" class="pc-age-inline">办理年龄 <b>{{ age }}</b></div>
        </div>

        <div v-if="!isDeviceProduct" class="pc-sim" aria-hidden="true">
          <div class="pc-sim-top">
            <span>{{ operator }}</span>
            <i></i>
          </div>
          <div class="pc-sim-chip"></div>
          <div class="pc-sim-lines"><i></i><i></i></div>
        </div>
      </div>


      <div class="pc-price-banner" :class="{ 'is-plain': !firstCharge }">
        <div class="pc-price-lead">
          <span v-if="firstCharge" class="pc-first-charge">
            {{ firstCharge.prefix }}<b v-if="firstCharge.amount">{{ firstCharge.amount }}</b>{{ firstCharge.suffix }}
          </span>
        </div>
        <div class="pc-price-main">
          <div class="pc-price-amount" :class="{ 'is-wide': monthlyAmount.length > 2, 'is-xwide': monthlyAmount.length > 3 }">
            <i>¥</i>
            <b>{{ monthlyAmount }}</b>
            <em>{{ priceUnit }}</em>
          </div>
        </div>
      </div>

      <span class="pc-banner-tag" aria-hidden="true"><i>★</i>超值优惠</span>
      <svg class="pc-corner-cut" width="130" height="130" viewBox="0 0 130 130" aria-hidden="true">
        <defs>
          <linearGradient id="pcFlap" x1="0" y1="0" x2="130" y2="130" gradientUnits="userSpaceOnUse">
            <stop offset="0" stop-color="#f7f9fc" />
            <stop offset="1" stop-color="#e8ecf3" />
          </linearGradient>
          <linearGradient id="pcFlapShade" x1="0" y1="0" x2="130" y2="130" gradientUnits="userSpaceOnUse">
            <stop offset="0" stop-color="rgba(15, 23, 42, 0.16)" />
            <stop offset="1" stop-color="rgba(15, 23, 42, 0.03)" />
          </linearGradient>
          <clipPath id="pcFlapArea">
            <polygon points="100,0 100,100 0,100" />
          </clipPath>
        </defs>
        <polygon points="0,0 100,0 0,100" fill="#d62222" />
        <polygon points="100,0 100,100 0,100" fill="url(#pcFlap)" />
        <g clip-path="url(#pcFlapArea)">
          <path d="M100,0 L0,100" stroke="url(#pcFlapShade)" stroke-width="18" fill="none" />
        </g>
        <path d="M100,0 L0,100" stroke="#ffffff" stroke-width="5" fill="none" />
      </svg>

      <div class="pc-spec-tags">
        <span v-for="item in priceMetrics" :key="item.label" class="pc-spec-tag">
          <b>{{ item.value }}</b>
          <i v-if="specLabel(item)">{{ specLabel(item) }}</i>
        </span>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
  import {
    DisplayProduct, operatorName, themeOf, totalData, generalText, directionalText,
    voiceText, ageText, regionText, isDevice, isBroadband, isConvergedBroadband,
  } from './format';

  const props = defineProps<{ product: DisplayProduct }>();
  const root = ref<HTMLElement | null>(null);
  const scale = ref(1);
  let observer: ResizeObserver | null = null;

  const theme = computed(() => themeOf(props.product));
  const operator = computed(() => operatorName(props.product));
  const title = computed(() => String(props.product.title ?? '').trim() || '产品名称');
  const total = computed(() => totalData(props.product));
  const age = computed(() => ageText(props.product));
  const firstCharge = computed(() => {
    const desc = String(props.product.first_charge_desc ?? '').replace(/<[^>]+>/g, ' ').trim();
    if (desc === '') return null;
    const match = desc.match(/(?:首充|预存|充值)\s*(\d{2,5})\s*元?/);
    return match
      ? { prefix: '激活首充', amount: `${match[1]}元`, suffix: '享受优惠' }
      : { prefix: '激活首充享受优惠', amount: '', suffix: '' };
  });
  const isBroadbandProduct = computed(() => isBroadband(props.product));
  const isDeviceProduct = computed(() => isDevice(props.product));

  const themeVars = computed(() => ({
    '--pc-bg1': theme.value.bg1,
    '--pc-bg2': theme.value.bg2,
    '--pc-accent': theme.value.accent,
    '--pc-soft': theme.value.accentSoft,
    '--pc-gold': theme.value.gold,
    '--pc-gold-text': theme.value.goldText,
  }));

  const monthlyAmount = computed(() => {
    if (isDeviceProduct.value) {
      const n = Number(props.product.sale_price ?? 0);
      return Number.isFinite(n) && n > 0 ? n.toFixed(2).replace(/\.00$/, '') : '—';
    }
    const n = Number(props.product.monthly_fee);
    return Number.isFinite(n) && n > 0 ? n.toFixed(2).replace(/\.00$/, '') : '—';
  });

  const priceLabel = computed(() => (isDeviceProduct.value ? '售价' : '月租'));
  const priceUnit = computed(() => (isDeviceProduct.value ? '元' : '元/月'));

  const supportedText = computed(() => {
    const names: Record<string, string> = { mobile: '移动', unicom: '联通', telecom: '电信', broadcast: '广电' };
    return (props.product.supported_operators ?? []).map((v) => names[v] ?? v).join('/') || '—';
  });

  const priceMetrics = computed(() => {
    if (isDeviceProduct.value) {
      return [
        { label: '支持运营商', value: supportedText.value },
        { label: '配送方式', value: String(props.product.delivery_method ?? '').trim() || '—' },
        { label: '商品类型', value: '设备' },
      ];
    }
    if (isBroadbandProduct.value) {
      if (isConvergedBroadband(props.product)) {
        return [
          { label: '通用流量', value: generalText(props.product) },
          { label: '定向流量', value: directionalText(props.product) },
          { label: '通话', value: voiceText(props.product) },
        ];
      }
      const extra = String(props.product.broadband_extra ?? '').trim();
      return [
        { label: '合约期', value: String(props.product.contract_period ?? '').trim() || '—' },
        { label: '安装方式', value: String(props.product.delivery_method ?? '').trim() || '—' },
        extra
          ? { label: '附加说明', value: extra }
          : { label: '发货地区', value: regionText(props.product) },
      ];
    }
    return [
      { label: '通用流量', value: generalText(props.product) },
      { label: '定向流量', value: directionalText(props.product) },
      { label: '通话', value: voiceText(props.product) },
    ];
  });

  const metricClass = (value: string) => {
    const chinese = (value.match(/[\u4e00-\u9fa5]/g) || []).length;
    return {
      'is-compact': value.length > 6 || chinese >= 4,
      'is-micro': value.length > 7 || chinese >= 6,
    };
  };

  const specLabel = (item: { label: string; value: string }): string => {
    if (item.label === '安装方式') return '';
    if (item.label === '发货地区') return '发货';
    if (item.label === '合约期') return '合约';
    return item.label;
  };

  const measure = () => {
    if (!root.value) return;
    scale.value = (root.value.clientWidth || 1000) / 1000;
  };

  onMounted(() => {
    measure();
    if (typeof ResizeObserver !== 'undefined' && root.value) {
      observer = new ResizeObserver(measure);
      observer.observe(root.value);
    }
    window.addEventListener('resize', measure);
  });

  onBeforeUnmount(() => {
    observer?.disconnect();
    window.removeEventListener('resize', measure);
  });
</script>

<style scoped>
  .pc-poster {
    position: relative;
    width: 100%;
    aspect-ratio: 1 / 1;
    overflow: hidden;
    border-radius: 16px;
    background: var(--pc-bg1);
    color: #fff;
    font-family: "PingFang SC", "Microsoft YaHei", "Noto Sans SC", sans-serif;
  }

  .pc-canvas {
    position: absolute;
    top: 0;
    left: 0;
    width: 1000px;
    height: 1000px;
    transform-origin: 0 0;
  }

  .pc-bg {
    position: absolute;
    inset: 0;
    background:
      radial-gradient(circle at 86% 8%, rgba(255, 255, 255, 0.2), transparent 30%),
      radial-gradient(circle at 12% 92%, rgba(255, 255, 255, 0.08), transparent 36%),
      linear-gradient(145deg, var(--pc-bg1), var(--pc-bg2));
  }

  .pc-bg::after {
    content: '';
    position: absolute;
    inset: 0;
    background-image: radial-gradient(rgba(255, 255, 255, 0.2) 1px, transparent 1px);
    background-size: 30px 30px;
    opacity: 0.14;
    mask-image: linear-gradient(120deg, #000, transparent 58%);
  }

  .pc-orb {
    position: absolute;
    display: block;
    border-radius: 50%;
    border: 1px solid rgba(255, 255, 255, 0.18);
    background: rgba(255, 255, 255, 0.04);
  }
  .pc-orb-a { width: 560px; height: 560px; right: -170px; top: 30px; }
  .pc-orb-b { width: 330px; height: 330px; right: 20px; top: 260px; opacity: 0.6; }

  .pc-head {
    position: absolute;
    top: 54px;
    right: 54px;
    left: 54px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 24px;
  }

  .pc-op {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 9px 20px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.96);
    color: var(--pc-accent);
    font-size: 30px;
    font-weight: 800;
    line-height: 38px;
    white-space: nowrap;
    box-shadow: 0 6px 18px rgba(0, 0, 0, 0.08);
  }

  .pc-op::before {
    content: '';
    width: 9px;
    height: 9px;
    border-radius: 50%;
    background: currentColor;
  }

  .pc-top-badge {
    padding: 10px 22px;
    border-radius: 999px;
    background: var(--pc-gold);
    color: var(--pc-gold-text);
    font-size: 30px;
    font-weight: 800;
    line-height: 38px;
    white-space: nowrap;
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.12);
  }

  .pc-title-row {
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: 16px;
  }

  .pc-accent-bar {
    flex: 0 0 auto;
    width: 9px;
    height: 62px;
    margin-top: 0;
    border-radius: 6px;
    background: var(--pc-gold);
  }

  .pc-title {
    flex: 1;
    min-width: 0;
    margin: 0;
    overflow: hidden;
    color: #fff;
    font-size: 64px;
    font-weight: 900;
    line-height: 82px;
    letter-spacing: 0.5px;
    text-overflow: ellipsis;
    white-space: nowrap;
    text-shadow: 0 2px 12px rgba(0, 0, 0, 0.1);
  }

  .pc-hero {
    position: absolute;
    top: 150px;
    bottom: 400px;
    left: 54px;
    right: 54px;
    display: flex;
    align-items: center;
    gap: 28px;
  }

  .pc-total {
    min-width: 0;
    flex: 1;
  }

  .pc-total-label {
    display: block;
    margin-bottom: 8px;
    color: rgba(255, 255, 255, 0.72);
    font-size: 26px;
    font-weight: 600;
    line-height: 34px;
    letter-spacing: 1px;
  }

  .pc-total-line {
    display: flex;
    align-items: flex-end;
    line-height: 0.9;
    white-space: nowrap;
  }

  .pc-total b {
    font-size: 260px;
    font-weight: 900;
    line-height: 0.84;
    letter-spacing: -14px;
    text-shadow: 0 12px 34px rgba(8, 16, 32, 0.16);
  }

  .pc-total i {
    margin: 0 0 18px 12px;
    font-size: 76px;
    font-weight: 900;
    font-style: normal;
    line-height: 1;
  }


  .pc-total.is-text .pc-total-line > b {
    font-size: 86px;
    letter-spacing: -2px;
  }

  .pc-total.is-long .pc-total-line > b {
    font-size: 210px;
    letter-spacing: -10px;
  }

  .pc-sim {
    position: relative;
    flex: 0 0 280px;
    width: 280px;
    height: 178px;
    overflow: hidden;
    border: 1px solid rgba(255, 255, 255, 0.9);
    border-radius: 24px;
    background: linear-gradient(145deg, #ffffff, #edf1f7);
    box-shadow: 0 26px 50px rgba(8, 16, 32, 0.22), inset 0 1px 0 #fff;
    transform: rotate(-9deg);
  }

  .pc-sim::after {
    content: '';
    position: absolute;
    right: -40px;
    top: -50px;
    width: 170px;
    height: 170px;
    border-radius: 50%;
    background: var(--pc-accent);
    opacity: 0.06;
  }

  .pc-sim-top {
    position: absolute;
    top: 18px;
    left: 22px;
    right: 22px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    color: var(--pc-accent);
    font-size: 18px;
    font-weight: 800;
    letter-spacing: 0.5px;
    white-space: nowrap;
  }

  .pc-sim-top i {
    width: 9px;
    height: 9px;
    border-radius: 50%;
    background: var(--pc-accent);
  }

  .pc-sim-chip {
    position: absolute;
    top: 56px;
    left: 24px;
    width: 100px;
    height: 76px;
    overflow: hidden;
    border-radius: 14px;
    background:
      linear-gradient(90deg, transparent 48.5%, rgba(255, 255, 255, 0.5) 49%, rgba(255, 255, 255, 0.5) 51%, transparent 51.5%),
      linear-gradient(0deg, transparent 48.5%, rgba(255, 255, 255, 0.5) 49%, rgba(255, 255, 255, 0.5) 51%, transparent 51.5%),
      linear-gradient(145deg, #f9dc8a, #d99a2b);
    background-size: 50% 100%, 100% 50%, 100% 100%;
    box-shadow: inset 0 0 0 3px rgba(255, 255, 255, 0.28), 0 8px 18px rgba(110, 70, 0, 0.18);
  }

  .pc-sim-lines {
    position: absolute;
    left: 24px;
    right: 24px;
    bottom: 22px;
    display: flex;
    flex-direction: column;
    gap: 7px;
  }

  .pc-sim-lines i {
    display: block;
    height: 6px;
    border-radius: 99px;
    background: rgba(24, 46, 84, 0.12);
  }
  .pc-sim-lines i:first-child { width: 68%; }
  .pc-sim-lines i:last-child { width: 42%; }

  .pc-age-inline {
    display: inline-block;
    width: max-content;
    max-width: 100%;
    margin-top: 36px;
    padding: 10px 20px;
    white-space: nowrap;
    border: 1px solid rgba(255, 255, 255, 0.16);
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.16);
    color: rgba(255, 255, 255, 0.78);
    font-size: 30px;
    font-weight: 600;
    line-height: 38px;
  }

  .pc-age-inline b {
    color: #fff;
    font-size: 34px;
    font-weight: 900;
    letter-spacing: normal;
    white-space: nowrap;
  }

  .pc-hero::before {
    content: '';
    position: absolute;
    top: -30px;
    left: -80px;
    width: 500px;
    height: 380px;
    border-radius: 50%;
    background: radial-gradient(circle, rgba(255, 255, 255, 0.12), transparent 68%);
    pointer-events: none;
  }

  .pc-total {
    position: relative;
    z-index: 1;
  }

  .pc-price-banner {
    position: absolute;
    right: 54px;
    bottom: 216px;
    left: 54px;
    box-sizing: border-box;
    height: 180px;
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    padding: 0 42px 24px;
    overflow: hidden;
    border: 1px solid rgba(255, 255, 255, 0.72);
    border-radius: 24px;
    background: linear-gradient(135deg, #ffffff 0%, var(--pc-soft) 100%);
    box-shadow: 0 18px 38px rgba(8, 16, 32, 0.16);
  }

  .pc-price-banner.is-plain {
    justify-content: flex-end;
  }

  .pc-price-banner::after {
    content: '';
    position: absolute;
    top: -90px;
    right: -40px;
    width: 260px;
    height: 260px;
    border-radius: 50%;
    border: 1px solid rgba(28, 36, 51, 0.06);
    background: rgba(255, 255, 255, 0.16);
  }

  .pc-price-lead {
    position: relative;
    z-index: 1;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 10px;
  }

  .pc-first-charge {
    position: relative;
    padding-left: 24px;
    color: #4a5364;
    font-size: 38px;
    font-weight: 700;
    line-height: 50px;
    white-space: nowrap;
  }

  .pc-first-charge::before {
    content: '';
    position: absolute;
    top: 5px;
    bottom: 5px;
    left: 0;
    width: 6px;
    border-radius: 3px;
    background: var(--pc-accent);
  }

  .pc-first-charge b {
    color: var(--pc-accent);
    font-size: 52px;
    font-weight: 900;
    line-height: 50px;
  }

  .pc-price-main {
    position: relative;
    z-index: 1;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 4px;
  }

  .pc-price-amount {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: baseline;
    gap: 7px;
    color: var(--pc-accent);
    white-space: nowrap;
  }

  .pc-price-amount i {
    flex: 0 0 auto;
    color: #5b6472;
    font-size: 56px;
    font-style: normal;
    font-weight: 800;
    line-height: 1;
  }

  .pc-price-amount b {
    flex: 0 0 auto;
    color: var(--pc-accent);
    font-size: 156px;
    font-weight: 900;
    line-height: 0.9;
    letter-spacing: -6px;
    font-variant-numeric: tabular-nums;
    text-shadow: 0 10px 26px rgba(0, 0, 0, 0.16);
  }

  .pc-price-amount em {
    flex: 0 0 auto;
    color: #5b6472;
    font-size: 42px;
    font-style: normal;
    font-weight: 800;
    line-height: 1;
  }

  .pc-price-amount.is-wide b {
    font-size: 132px;
  }

  .pc-price-amount.is-xwide b {
    font-size: 112px;
  }

  .pc-corner-cut {
    position: absolute;
    top: 604px;
    left: 54px;
    z-index: 3;
    display: block;
    pointer-events: none;
  }

  .pc-banner-tag {
    position: absolute;
    top: 574px;
    right: 44px;
    z-index: 3;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 9px 24px;
    border-radius: 12px;
    background: var(--pc-gold);
    color: var(--pc-gold-text);
    font-size: 28px;
    font-weight: 800;
    line-height: 36px;
    white-space: nowrap;
    box-shadow: 0 12px 24px rgba(8, 16, 32, 0.2);
    transform: rotate(-6deg);
  }

  .pc-banner-tag i {
    font-size: 25px;
    font-style: normal;
    line-height: 1;
  }

  .pc-spec-tags {
    position: absolute;
    right: 54px;
    bottom: 64px;
    left: 54px;
    display: flex;
    gap: 16px;
  }

  .pc-spec-tag {
    flex: 1;
    min-width: 0;
    height: 104px;
    box-sizing: border-box;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 0 16px;
    overflow: hidden;
    border: 2px solid rgba(255, 255, 255, 0.55);
    border-radius: 20px;
    background: rgba(255, 255, 255, 0.12);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.18);
    white-space: nowrap;
  }

  .pc-spec-tag b {
    overflow: hidden;
    color: #ffffff;
    font-size: 40px;
    font-weight: 900;
    line-height: 52px;
    text-overflow: ellipsis;
  }

  .pc-spec-tag i {
    flex: 0 0 auto;
    color: rgba(255, 255, 255, 0.88);
    font-size: 34px;
    font-style: normal;
    font-weight: 700;
    line-height: 44px;
  }

</style>
