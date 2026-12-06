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

        <div v-if="age || badge" class="pc-side" :class="{ 'is-single': !(age && badge) }">
          <span v-if="age" class="pc-chip pc-age">{{ age }}</span>
          <span v-if="badge" class="pc-chip pc-first">{{ badge }}</span>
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
      radial-gradient(circle at 88% 8%, rgba(255, 255, 255, 0.2), transparent 30%),
      linear-gradient(145deg, var(--pc-bg1), var(--pc-bg2));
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
    padding: 8px 20px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.18);
    color: #fff;
    font-size: 27px;
    font-weight: 600;
    line-height: 36px;
    white-space: nowrap;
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

  .pc-side {
    flex: 0 0 300px;
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 14px;
    padding: 22px;
    border: 1px solid rgba(255, 255, 255, 0.2);
    border-radius: 24px;
    background: rgba(255, 255, 255, 0.13);
    backdrop-filter: blur(8px);
  }

  .pc-side.is-single {
    flex-basis: auto;
    padding: 0;
    border: 0;
    background: transparent;
    backdrop-filter: none;
  }

  .pc-chip {
    display: block;
    padding: 9px 16px;
    border-radius: 12px;
    font-size: 24px;
    font-weight: 700;
    line-height: 32px;
    white-space: nowrap;
  }

  .pc-age {
    background: rgba(255, 255, 255, 0.2);
    color: #fff;
  }

  .pc-first {
    background: var(--pc-gold);
    color: var(--pc-gold-text);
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
    border-radius: 24px;
    background: rgba(255, 255, 255, 0.97);
    box-shadow: 0 10px 30px rgba(0, 0, 0, 0.12);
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
