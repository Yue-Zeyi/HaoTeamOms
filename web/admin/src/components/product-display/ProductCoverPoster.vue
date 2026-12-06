<template>
  <div ref="root" class="pc-poster" :style="themeVars">
    <div class="pc-canvas" :style="{ transform: `scale(${scale})` }">
      <div class="pc-bg"></div>
      <span class="pc-orb pc-orb-a"></span>
      <span class="pc-orb pc-orb-b"></span>

      <div class="pc-head">
        <span class="pc-op">{{ operator }}</span>
        <h3 class="pc-title">{{ title }}</h3>
      </div>

      <div class="pc-hero">
        <div class="pc-total" :class="{ 'is-text': total.unit === '' }">
          <div class="pc-total-line">
            <b>{{ total.value }}</b>
            <i v-if="total.unit">{{ total.unit }}</i>
          </div>
          <span>{{ total.label }}</span>
        </div>

        <div class="pc-visual">
          <div class="pc-sim" aria-hidden="true">
            <div class="pc-sim-top"><i></i><span>{{ operator }}</span></div>
            <div class="pc-sim-chip"></div>
            <div class="pc-sim-lines"><i></i><i></i></div>
            <div class="pc-sim-glow"></div>
          </div>
          <div v-if="age || badge" class="pc-chips">
            <span v-if="age" class="pc-chip pc-age">{{ age }}</span>
            <span v-if="badge" class="pc-chip pc-first">{{ badge }}</span>
          </div>
        </div>
      </div>

      <div class="pc-metrics">
        <div v-for="item in metrics" :key="item.label" class="pc-metric">
          <span>{{ item.label }}</span>
          <b>{{ item.value }}</b>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
  import {
    DisplayProduct, operatorName, themeOf, totalData, monthlyText, generalText,
    directionalText, voiceText, ageText, firstChargeBadge, isDevice, isBroadband,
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

  const themeVars = computed(() => ({
    '--pc-bg1': theme.value.bg1,
    '--pc-bg2': theme.value.bg2,
    '--pc-accent': theme.value.accent,
    '--pc-soft': theme.value.accentSoft,
    '--pc-gold': theme.value.gold,
    '--pc-gold-text': theme.value.goldText,
  }));

  const supportedText = computed(() => {
    const names: Record<string, string> = { mobile: '移动', unicom: '联通', telecom: '电信', broadcast: '广电' };
    return (props.product.supported_operators ?? []).map((v) => names[v] ?? v).join('/') || '—';
  });

  const metrics = computed(() => {
    if (isDevice(props.product)) {
      const price = Number(props.product.sale_price ?? 0);
      return [
        { label: '售价', value: price > 0 ? `${price.toFixed(2).replace(/\.00$/, '')}元` : '—' },
        { label: '支持运营商', value: supportedText.value },
        { label: '配送方式', value: String(props.product.delivery_method ?? '').trim() || '—' },
        { label: '商品类型', value: '设备' },
      ];
    }
    if (isBroadband(props.product)) {
      return [
        { label: '月租', value: monthlyText(props.product) },
        { label: '宽带速率', value: generalText(props.product) },
        { label: '合约期', value: String(props.product.contract_period ?? '').trim() || '—' },
        { label: '通话分钟', value: voiceText(props.product) },
      ];
    }
    return [
      { label: '月租', value: monthlyText(props.product) },
      { label: '通用流量', value: generalText(props.product) },
      { label: '定向流量', value: directionalText(props.product) },
      { label: '通话分钟', value: voiceText(props.product) },
    ];
  });

  const measure = () => {
    if (!root.value) return;
    const width = root.value.clientWidth || 1;
    scale.value = width / 1000;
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
      radial-gradient(circle at 86% 8%, rgba(255, 255, 255, 0.22), transparent 30%),
      radial-gradient(circle at 12% 92%, rgba(255, 255, 255, 0.1), transparent 36%),
      linear-gradient(145deg, var(--pc-bg1), var(--pc-bg2));
  }

  .pc-bg::after {
    content: '';
    position: absolute;
    inset: 0;
    background-image: radial-gradient(rgba(255, 255, 255, 0.22) 1px, transparent 1px);
    background-size: 30px 30px;
    opacity: 0.18;
    mask-image: linear-gradient(120deg, #000, transparent 58%);
  }

  .pc-orb {
    position: absolute;
    display: block;
    border-radius: 50%;
    border: 1px solid rgba(255, 255, 255, 0.2);
    background: rgba(255, 255, 255, 0.05);
  }
  .pc-orb-a { width: 520px; height: 520px; right: -150px; top: 70px; }
  .pc-orb-b { width: 300px; height: 300px; right: 30px; top: 300px; opacity: 0.55; }

  .pc-head {
    position: absolute;
    top: 54px;
    left: 54px;
    right: 54px;
    display: flex;
    align-items: flex-start;
    gap: 20px;
  }

  .pc-op {
    flex: 0 0 auto;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 8px 18px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.18);
    color: #fff;
    font-size: 27px;
    font-weight: 600;
    line-height: 36px;
    white-space: nowrap;
  }

  .pc-op::before {
    content: '';
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: currentColor;
    opacity: 0.8;
  }

  .pc-title {
    flex: 1;
    min-width: 0;
    margin: 0;
    color: #fff;
    font-size: 54px;
    font-weight: 800;
    line-height: 1.24;
    letter-spacing: 0.5px;
    overflow: hidden;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    text-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
  }

  .pc-hero {
    position: absolute;
    top: 235px;
    bottom: 260px;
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
    color: rgba(255, 255, 255, 0.9);
    font-size: 35px;
    font-weight: 600;
    letter-spacing: 2px;
  }

  .pc-total.is-text b {
    font-size: 90px;
    letter-spacing: -2px;
  }

  .pc-visual {
    flex: 0 0 300px;
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 16px;
  }

  .pc-sim {
    position: relative;
    width: 228px;
    height: 258px;
    overflow: hidden;
    border: 1px solid rgba(255, 255, 255, 0.9);
    border-radius: 26px;
    background: linear-gradient(145deg, #ffffff, #eef2f8);
    box-shadow: 0 24px 54px rgba(8, 16, 32, 0.24), inset 0 1px 0 #fff;
    transform: rotate(-8deg);
  }

  .pc-sim::before {
    content: '';
    position: absolute;
    inset: -40% -20%;
    background: linear-gradient(115deg, transparent 35%, rgba(255, 255, 255, 0.65) 50%, transparent 65%);
    transform: translateX(-35%);
  }

  .pc-sim::after {
    content: '';
    position: absolute;
    right: -48px;
    top: -56px;
    width: 180px;
    height: 180px;
    border-radius: 50%;
    background: var(--pc-accent);
    opacity: 0.06;
  }

  .pc-sim-top {
    position: absolute;
    top: 20px;
    left: 20px;
    right: 20px;
    display: flex;
    align-items: center;
    gap: 8px;
    color: var(--pc-accent);
    font-size: 17px;
    font-weight: 800;
    letter-spacing: 0.5px;
    white-space: nowrap;
    z-index: 2;
  }

  .pc-sim-top i {
    width: 9px;
    height: 9px;
    border-radius: 50%;
    background: var(--pc-accent);
    box-shadow: 0 0 0 5px rgba(255, 255, 255, 0.55);
  }

  .pc-sim-chip {
    position: absolute;
    top: 66px;
    left: 22px;
    width: 116px;
    height: 92px;
    overflow: hidden;
    border-radius: 16px;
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
    bottom: 28px;
    display: flex;
    flex-direction: column;
    gap: 8px;
    z-index: 2;
  }

  .pc-sim-lines i {
    display: block;
    height: 7px;
    border-radius: 99px;
    background: rgba(24, 46, 84, 0.13);
  }
  .pc-sim-lines i:first-child { width: 72%; }
  .pc-sim-lines i:last-child { width: 46%; }

  .pc-sim-glow {
    position: absolute;
    right: -34px;
    bottom: -42px;
    width: 150px;
    height: 150px;
    border-radius: 50%;
    background: var(--pc-accent);
    opacity: 0.08;
  }

  .pc-chips {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 10px;
  }

  .pc-chip {
    display: block;
    padding: 8px 16px;
    border-radius: 12px;
    font-size: 22px;
    font-weight: 700;
    line-height: 30px;
    white-space: nowrap;
  }

  .pc-age {
    background: rgba(255, 255, 255, 0.2);
    color: #fff;
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.18);
  }

  .pc-first {
    background: var(--pc-gold);
    color: var(--pc-gold-text);
    box-shadow: 0 8px 18px rgba(0, 0, 0, 0.12);
  }

  .pc-metrics {
    position: absolute;
    left: 54px;
    right: 54px;
    bottom: 58px;
    height: 176px;
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    align-items: center;
    overflow: hidden;
    border: 1px solid rgba(255, 255, 255, 0.9);
    border-radius: 24px;
    background: linear-gradient(180deg, #ffffff, #fbfcfe);
    box-shadow: 0 14px 34px rgba(0, 0, 0, 0.14);
    color: #1c2433;
  }

  .pc-metric {
    min-width: 0;
    padding: 0 18px;
    text-align: center;
    border-left: 1px solid #e9edf3;
  }
  .pc-metric:first-child { border-left: 0; }

  .pc-metric span {
    display: block;
    color: #87909f;
    font-size: 21px;
    line-height: 30px;
  }

  .pc-metric b {
    display: block;
    margin-top: 8px;
    overflow: hidden;
    color: var(--pc-accent);
    font-size: 37px;
    font-weight: 800;
    line-height: 48px;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
</style>
