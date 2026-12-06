<template>
  <div ref="root" class="pc-poster" :style="themeVars">
    <div class="pc-canvas" :style="{ transform: `scale(${scale})` }">
      <div class="pc-bg"></div>
      <span class="pc-orb pc-orb-a"></span>
      <span class="pc-orb pc-orb-b"></span>

      <div class="pc-head">
        <span class="pc-op">{{ operator }}</span>
        <span v-if="badge" class="pc-top-badge">{{ badge }}</span>
      </div>

      <div class="pc-title-row">
        <i class="pc-accent-bar"></i>
        <h3 class="pc-title">{{ title }}</h3>
      </div>

      <div class="pc-hero">
        <div class="pc-total" :class="{ 'is-text': total.unit === '' }">
          <div class="pc-total-line">
            <b>{{ total.value }}</b>
            <i v-if="total.unit">{{ total.unit }}</i>
          </div>
          <span>{{ totalLabel }}</span>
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

      <div class="pc-price-card">
        <div class="pc-monthly">
          <span>{{ priceLabel }}</span>
          <div>
            <b>{{ monthlyAmount }}</b>
            <i>{{ priceUnit }}</i>
          </div>
        </div>

        <div class="pc-side-info">
          <div class="pc-voice">{{ sideTitle }} <b>{{ sideValue }}</b></div>
          <div v-if="firstChargeText" class="pc-deposit">{{ firstChargeText }}</div>
        </div>
      </div>

      <div v-if="chips.length" class="pc-chips">
        <span v-for="chip in chips" :key="chip" class="pc-chip">{{ chip }}</span>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
  import {
    DisplayProduct, operatorName, themeOf, totalData, generalText, directionalText,
    voiceText, ageText, firstChargeBadge, plainText, isDevice, isBroadband,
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
  const badge = computed(() => firstChargeBadge(props.product));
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

  const totalLabel = computed(() => {
    if (isDeviceProduct.value) return '正规渠道发货';
    if (isBroadbandProduct.value) return '宽带速率';
    return directionalText(props.product) === '0G' ? '全国通用流量' : '总流量';
  });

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

  const sideTitle = computed(() => (isDeviceProduct.value ? '支持运营商' : '全国通话'));
  const sideValue = computed(() => (isDeviceProduct.value ? supportedText.value : voiceText(props.product)));
  const firstChargeText = computed(() => plainText(props.product.first_charge_desc).slice(0, 64));

  const chips = computed(() => {
    if (isDeviceProduct.value) {
      return [
        `配送方式 ${String(props.product.delivery_method ?? '').trim() || '—'}`,
        '正规设备',
      ];
    }
    if (isBroadbandProduct.value) {
      return [
        `宽带速率 ${generalText(props.product)}`,
        props.product.contract_period ? `合约期 ${props.product.contract_period}` : '',
        age.value ? `办理年龄 ${age.value}` : '',
      ].filter(Boolean);
    }
    return [
      `通用流量 ${generalText(props.product)}`,
      `定向流量 ${directionalText(props.product)}`,
      age.value ? `办理年龄 ${age.value}` : '',
    ].filter(Boolean);
  });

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
    left: 54px;
    right: 54px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
  }

  .pc-op {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 9px 20px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.96);
    color: var(--pc-accent);
    font-size: 27px;
    font-weight: 800;
    line-height: 36px;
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
    font-size: 27px;
    font-weight: 800;
    line-height: 36px;
    white-space: nowrap;
    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.12);
  }

  .pc-title-row {
    position: absolute;
    top: 150px;
    left: 54px;
    right: 54px;
    display: flex;
    align-items: flex-start;
    gap: 16px;
  }

  .pc-accent-bar {
    flex: 0 0 auto;
    width: 9px;
    height: 54px;
    margin-top: 8px;
    border-radius: 6px;
    background: var(--pc-gold);
  }

  .pc-title {
    flex: 1;
    min-width: 0;
    margin: 0;
    color: #fff;
    font-size: 58px;
    font-weight: 800;
    line-height: 1.22;
    letter-spacing: 0.5px;
    overflow: hidden;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    text-shadow: 0 2px 12px rgba(0, 0, 0, 0.1);
  }

  .pc-hero {
    position: absolute;
    top: 320px;
    bottom: 390px;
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

  .pc-total-line {
    display: flex;
    align-items: flex-end;
    line-height: 0.9;
    white-space: nowrap;
  }

  .pc-total b {
    font-size: 218px;
    font-weight: 900;
    line-height: 0.9;
    letter-spacing: -8px;
  }

  .pc-total i {
    margin: 0 0 18px 12px;
    font-size: 66px;
    font-weight: 800;
    font-style: normal;
    line-height: 1;
  }

  .pc-total > span {
    display: block;
    margin-top: 20px;
    color: rgba(255, 255, 255, 0.92);
    font-size: 35px;
    font-weight: 600;
    letter-spacing: 1px;
  }

  .pc-total.is-text b {
    font-size: 86px;
    letter-spacing: -2px;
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

  .pc-price-card {
    position: absolute;
    left: 54px;
    right: 54px;
    bottom: 170px;
    height: 200px;
    display: flex;
    align-items: center;
    padding: 26px 34px;
    border-radius: 24px;
    background: linear-gradient(180deg, #ffffff, #fbfcfe);
    box-shadow: 0 16px 36px rgba(0, 0, 0, 0.12);
    color: #1c2433;
  }

  .pc-monthly {
    flex: 0 0 42%;
    min-width: 0;
  }

  .pc-monthly > span {
    display: block;
    margin-bottom: 2px;
    color: #777f8d;
    font-size: 28px;
    line-height: 34px;
  }

  .pc-monthly div {
    display: flex;
    align-items: flex-end;
    gap: 8px;
  }

  .pc-monthly b {
    color: var(--pc-accent);
    font-size: 88px;
    font-weight: 900;
    line-height: 0.9;
    letter-spacing: -3px;
  }

  .pc-monthly i {
    margin-bottom: 4px;
    color: #4d5665;
    font-size: 26px;
    font-style: normal;
    font-weight: 600;
  }

  .pc-side-info {
    flex: 1;
    min-width: 0;
    padding-left: 28px;
    border-left: 1px solid #e8ebf0;
  }

  .pc-voice {
    color: #2b3442;
    font-size: 27px;
    line-height: 36px;
  }

  .pc-voice b {
    color: #1c2433;
    font-size: 32px;
    font-weight: 800;
  }

  .pc-deposit {
    margin-top: 8px;
    overflow: hidden;
    color: #687180;
    font-size: 21px;
    line-height: 30px;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
  }

  .pc-chips {
    position: absolute;
    left: 54px;
    right: 54px;
    bottom: 60px;
    display: flex;
    gap: 14px;
  }

  .pc-chip {
    flex: 1;
    min-width: 0;
    padding: 11px 14px;
    overflow: hidden;
    border-radius: 13px;
    background: rgba(255, 255, 255, 0.82);
    color: var(--pc-accent);
    font-size: 23px;
    font-weight: 700;
    line-height: 30px;
    text-align: center;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
</style>
