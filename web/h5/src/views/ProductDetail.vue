<template>
  <div v-if="p" class="detail">
    <van-nav-bar
      :title="p.title"
      left-arrow
      :fixed="true"
      placeholder
      :border="false"
      class="nav-bar"
      @click-left="$router.back()"
    >
      <template #right>
        <van-icon name="service-o" size="18" class="nav-service" @click="showService = true" />
      </template>
    </van-nav-bar>

    <!-- ============ 主图 + 商品概要 ============ -->
    <section class="pd-hero">
      <div
        class="pd-media"
        :class="{ 'has-cover': !!p.cover_img }"
        :style="{ background: p.cover_img ? '#f3f5f9' : heroBg }"
      >
        <img v-if="p.cover_img" :src="p.cover_img" :alt="p.title" class="pd-cover" />
        <div v-else class="pd-poster">
          <span class="pd-poster-op">{{ operatorName || '号卡' }}</span>
          <b class="pd-poster-value">{{ isBroadband ? bandwidthText : flowText }}</b>
          <span class="pd-poster-label">{{ isBroadband ? '宽带速率' : '通用流量' }}</span>
        </div>
        <div v-if="isBroadband" class="pd-media-badges">
          <span>宽带</span>
        </div>
      </div>

      <div class="pd-summary">
        <h1 class="pd-title">{{ p.title }}</h1>
        <p v-if="p.subtitle" class="pd-sub">{{ p.subtitle }}</p>

        <div v-if="p.selling_points?.length" class="pd-tags">
          <span v-for="pt in p.selling_points" :key="pt" class="h5-tag" :class="tagTone(pt)">
            {{ pt }}
          </span>
        </div>

        <div class="pd-specs">
          <div
            v-for="s in specItems"
            :key="s.label"
            class="pd-spec"
            :class="{ 'pd-spec--price': s.price }"
          >
            <b>{{ s.value }}</b>
            <span>{{ s.label }}</span>
          </div>
        </div>

        <div class="pd-services">
          <button type="button" class="pd-service" @click="toQuery">
            <van-icon name="orders-o" size="16" />
            <span>订单查询</span>
          </button>
          <button type="button" class="pd-service" @click="showProductShare = true">
            <van-icon name="share-o" size="16" />
            <span>分享好友</span>
          </button>
        </div>
      </div>
    </section>

    <!-- ============ 商品详情 / 商品资料 ============ -->
    <section class="pd-card">
      <div v-if="hasDetail" class="pd-segment">
        <button
          type="button"
          :class="{ active: activeDetailTab === 'detail' }"
          @click="activeDetailTab = 'detail'"
        >商品详情</button>
        <button
          type="button"
          :class="{ active: activeDetailTab === 'info' }"
          @click="activeDetailTab = 'info'"
        >商品资料</button>
      </div>
      <div v-else class="pd-head">
        <h2>商品资料</h2>
      </div>

      <div v-if="hasDetail && activeDetailTab === 'detail'" class="pd-rich pd-detail-rich" v-html="p.detail_content" />

      <div v-else>
        <div v-for="row in infoRows" :key="row.label" class="pd-info-row">
          <span class="pd-info-label">{{ row.label }}</span>
          <div v-if="row.html" class="pd-rich pd-info-value" v-html="row.value" />
          <div v-else class="pd-info-value pd-info-value--text">{{ row.value }}</div>
        </div>
      </div>
    </section>

    <!-- ============ 办理流程 ============ -->
    <section class="pd-card">
      <div class="pd-head">
        <h2>办理流程</h2>
        <span>4 步完成</span>
      </div>
      <div class="pd-flow-row">
        <div v-for="(s, i) in flowSteps" :key="s" class="pd-flow-step">
          <span class="pd-flow-num">{{ i + 1 }}</span>
          <b>{{ s }}</b>
        </div>
      </div>
    </section>

    <!-- ============ 底部操作栏：只保留一个办理按钮 ============ -->
    <div class="pd-bottom">
      <van-button type="danger" block round class="pd-cta" @click="toOrder">
        {{ ctaText }}
      </van-button>
    </div>

    <!-- 商品分享海报 -->
    <ProductShareSheet v-model:show="showProductShare" :product-id="p.id" />

    <!-- 客服 -->
    <van-popup v-model:show="showService" position="bottom" round>
      <div class="sheet-head">
        <span>联系客服</span>
        <van-icon name="cross" size="16" @click="showService = false" />
      </div>
      <div class="service-body">
        <img v-if="cfg.site_service_qr" :src="cfg.site_service_qr" class="service-qr" alt="客服二维码" />
        <div v-else class="service-placeholder">
          <van-icon name="service-o" size="40" />
          <p>客服二维码未配置</p>
        </div>
        <p class="service-contact">{{ cfg.site_contact || '请在后台「系统设置 → 基础信息」配置客服方式' }}</p>
      </div>
    </van-popup>
  </div>
  <div v-else-if="loadError" class="page-error">
    <van-icon name="warning-o" size="38" />
    <b>产品不存在或已下架</b>
    <p>{{ loadError }}</p>
    <van-button type="danger" round @click="$router.replace({ name: 'home' })">回首页看看</van-button>
  </div>
  <van-loading v-else class="page-loading" vertical>加载中</van-loading>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { showToast } from 'vant';
  import {
    getProductDetail, fetchSiteConfig, ProductDetail as Detail, SiteConfig,
    OPERATOR_COLOR, OPERATOR_LABEL,
  } from '../api';
  import ProductShareSheet from './components/ProductShareSheet.vue';
  import { promoOf, withPromo } from '../utils/promo';
  import { tagTone } from '../utils/tagTone';
  import { loadRegions, summarizeServiceRegions, type RegionNode } from '../utils/region';

  const route = useRoute();
  const router = useRouter();
  const p = ref<Detail | null>(null);
  const loadError = ref('');
  const cfg = ref<SiteConfig>({});
  const regions = ref<RegionNode[]>([]);

  /** 推广渠道标识（?c=），随转透传到下单页 */
  const promo = computed(() => promoOf(route.query));
  const showService = ref(false);
  const showProductShare = ref(false);
  const activeDetailTab = ref<'detail' | 'info'>('detail');

  /* ---------------------------------------------------------------- 展示字段
   * 这些 computed 是模板直接引用的。少了它们整棵组件树渲染会抛错，
   * 页面表现为纯白（#app 里只剩 <!---->），且没有任何 toast 提示，
   * 排查起来很像「路由没挂载」——所以集中放一起，改模板前先看这里。
   */

  /** 是否宽带产品（决定头图四宫格、规格与流程文案的分支） */
  const isBroadband = computed(() => p.value?.product_type === 'broadband');

  /** 运营商中文名 */
  const operatorName = computed(() =>
    OPERATOR_LABEL[String(p.value?.operator ?? '')] ?? ''
  );

  /** 头图渐变：按运营商品牌色到深蓝 */
  const heroBg = computed(() => {
    const c = OPERATOR_COLOR[String(p.value?.operator ?? '')] ?? '#1d2b4a';
    return `linear-gradient(135deg, ${c} 0%, #1d2b4a 100%)`;
  });

  /** 月租展示：有值就加个「¥」，整数不显示 .00；空则用破折号 */
  const monthlyText = computed(() => {
    const fee = String(p.value?.monthly_fee ?? '').trim();
    if (fee) {
      const n = Number(fee);
      if (!Number.isNaN(n)) return `¥${Number.isInteger(n) ? n : n.toFixed(2)}`;
      return fee;
    }
    // monthly_fee 可能为空，但资费摘要里通常有「39元」；与列表页保持一致
    const m = /(\d+(?:\.\d+)?)\s*元/.exec(`${p.value?.subtitle ?? ''} ${p.value?.title ?? ''}`);
    return m ? `¥${m[1]}` : '—';
  });

  /** 通用流量 / 定向流量 / 通话：后端常为 NULL，用与列表页一致的正则从 subtitle 兜底 */
  const parseFromSubtitle = (re: RegExp): string => {
    const text = `${p.value?.subtitle ?? ''} ${p.value?.title ?? ''}`;
    const m = text.match(re);
    return m ? m[0].replace(/\s+/g, '') : '';
  };

  const flowText = computed(() => {
    const v = String(p.value?.data_general ?? '').trim();
    return v || parseFromSubtitle(/\d+\s*[GT]B?/i) || '—';
  });

  const directionalText = computed(() => {
    const v = String(p.value?.data_directional ?? '').trim();
    if (v) return v;
    const m = `${p.value?.subtitle ?? ''} ${p.value?.title ?? ''}`
      .match(/定向\s*(\d+(?:\.\d+)?\s*[GT]B?)/i);
    return m ? m[1].replace(/\s+/g, '') : '—';
  });

  const voiceText = computed(() => {
    const v = String(p.value?.voice_minutes ?? '').trim();
    if (v) return /^\d+(?:\.\d+)?$/.test(v) ? `${v}分钟` : v;
    return parseFromSubtitle(/\d+\s*分钟/) || '—';
  });

  /** 宽带速率：优先 data_general，否则从标题提取（避免把「300分钟」误判为带宽） */
  const bandwidthText = computed(() => {
    const v = String(p.value?.data_general ?? '').trim();
    if (v) return v;
    const text = `${p.value?.title ?? ''} ${p.value?.subtitle ?? ''}`;
    const m = text.match(/(\d+)\s*M(?![a-zA-Z]*B)/i);
    return m ? `${m[1]}M` : '—';
  });

  /* ---------------------------------------------------------------- 展示派生字段
   * 模板里「概要 / 规格 / 详情与资费 / 底部结算」用到的派生字段。
   * 漏定义会直接 TypeError → 整页白屏且无提示，统一集中在 setup 显式声明。
   */

  const hasSpecValue = (v: unknown): boolean => {
    const s = String(v ?? '').trim();
    return s !== '' && s !== '—' && s !== '无' && s !== '0' && s !== '0G';
  };

  const ageText = computed(() => {
    const a = Number(p.value?.age_min ?? 0);
    const b = Number(p.value?.age_max ?? 0);
    if (a > 0 && b > 0) return `${a}-${b}周岁`;
    if (a > 0) return `${a}周岁起`;
    if (b > 0) return `${b}周岁内`;
    return '';
  });

  /** 概要规格条：月租 + 通用/定向/通话（宽带为速率/安装），空值按 0 兜底 */
  const specItems = computed(() => {
    const pv = p.value;
    if (!pv) return [] as Array<{ value: string; label: string; price?: boolean }>;

    const monthly = monthlyText.value === '—' ? '¥0' : monthlyText.value;
    const items: Array<{ value: string; label: string; price?: boolean }> = [
      { value: monthly, label: '月租', price: true },
    ];

    if (isBroadband.value) {
      items.push({ value: hasSpecValue(bandwidthText.value) ? bandwidthText.value : '0M', label: '宽带速率' });
      items.push({ value: hasSpecValue(pv.delivery_method) ? String(pv.delivery_method) : '—', label: '安装方式' });
    } else {
      // C 端详情固定显示四项，无定向/无语音时用 0 值占位，保持视觉整齐
      items.push({ value: hasSpecValue(flowText.value) ? flowText.value : '0G', label: '通用流量' });
      items.push({ value: hasSpecValue(directionalText.value) ? directionalText.value : '0G', label: '定向流量' });
      items.push({ value: hasSpecValue(voiceText.value) ? voiceText.value : '0分钟', label: '通话时长' });
    }
    return items;
  });

  /** 商品详情图文是否有内容（有才显示「商品详情 / 商品资料」切换） */
  const hasDetail = computed(() => Boolean(String(p.value?.detail_content ?? '').trim()));

  /** service_regions 是结构化可发地区，统一成可读摘要（与下单页共用） */
  const regionSummary = computed(() => summarizeServiceRegions(
    (p.value?.service_regions ?? null) as Record<string, any[]> | null,
    regions.value
  ));

  /**
   * 商品资料：固定 8 行，字段缺失给兜底文案，保证结构一致。
   * 首充要求 / 开卡说明可能是富文本，用 html 标记走 v-html。
   */
  const infoRows = computed(() => {
    const pv = p.value;
    if (!pv) return [] as Array<{ label: string; value: string; html?: boolean }>;

    const text = (v: unknown, fallback = '—'): string => {
      const s = String(v ?? '').trim();
      return s !== '' ? s : fallback;
    };

    // 结构化可发地区优先；没有白名单时才使用上游自由文本
    const summary = regionSummary.value;
    const forbidden = text(pv.forbidden_regions, '');
    const forbiddenText = summary.limited
      ? summary.text
      : (forbidden === ''
        ? '全国可发'
        : (forbidden.startsWith('仅发') ? `${forbidden}（其余地区不发）` : forbidden));

    return [
      { label: '产品名称', value: text(pv.title) },
      { label: '办理年龄', value: ageText.value || '不限' },
      { label: '配送方式', value: text(pv.delivery_method) },
      { label: '合约期限', value: text(pv.contract_period) },
      { label: '号码归属', value: text(pv.location_desc) },
      { label: '首充要求', value: text(pv.first_charge_desc), html: true },
      { label: '开卡说明', value: text(pv.activation_desc), html: true },
      { label: summary.limited ? '可发地区' : '禁发区域', value: forbiddenText },
    ];
  });

  /** 底部唯一 CTA：免费 / 付费金额 */
  const ctaText = computed(() => {
    const price = Number(p.value?.sale_price ?? 0);
    if (!(price > 0)) return '免费办理';
    const num = price.toFixed(2).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1');
    return `¥${num}办理`;
  });

  /** 办理流程：一行四步，放标题（号卡/宽带文案不同） */
  const flowSteps = computed(() =>
    isBroadband.value
      ? ['提交申请', '审核派单', '上门安装', '开通使用']
      : ['提交申请', '运营商审核', '快递寄送', '激活使用']
  );

  const toQuery = () => router.push({ name: 'query', query: withPromo({}, promo.value) });

  const toOrder = () =>
    router.push({
      name: 'order',
      params: { id: (p.value as Detail).id },
      query: withPromo({}, promo.value),
    });

  onMounted(async () => {
    try {
      const [res, regionList] = await Promise.all([
        getProductDetail(route.params.id as string),
        loadRegions(),
      ]);
      regions.value = regionList;
      p.value = res.data;
      if (p.value?.title) document.title = p.value.title;
      // 有详情图文时默认展示详情，切到资料由用户主动点
      activeDetailTab.value = 'detail';
    } catch (e: any) {
      loadError.value = e.message || '产品不存在或已下架';
      return;
    }
    cfg.value = (await fetchSiteConfig(promo.value.user || undefined)) ?? {};
  });
</script>

<style scoped>
.detail {
  min-height: 100vh;
  padding-bottom: calc(86px + env(safe-area-inset-bottom));
  background: var(--bg);
}

/* ---------- 导航栏 ---------- */
.nav-bar {
  background: var(--surface);
}

:deep(.nav-bar .van-nav-bar__content) {
  background: var(--surface);
}

:deep(.nav-bar .van-nav-bar__title) {
  max-width: 64%;
  color: var(--ink);
  font-size: 15px;
  font-weight: 600;
}

.nav-service {
  display: flex;
  padding: 10px;
  color: var(--ink);
}

/* ---------- 主图 ---------- */
.pd-hero {
  background: var(--bg);
}

.pd-media {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  height: 210px;
  margin: 10px 14px 0;
  overflow: hidden;
  border-radius: 14px;
}

.pd-media.has-cover {
  display: block;
  height: auto;
  min-height: 160px;
  background: #f3f5f9;
}

.pd-cover {
  display: block;
  width: 100%;
  height: auto;
}

.pd-poster {
  display: flex;
  flex-direction: column;
  align-items: center;
  color: #fff;
}

.pd-poster-op {
  padding: 2px 9px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.16);
  font-size: 10.5px;
  line-height: 17px;
}

.pd-poster-value {
  margin-top: 10px;
  font-size: 48px;
  font-weight: 700;
  line-height: 54px;
  letter-spacing: -1.5px;
}

.pd-poster-label {
  margin-top: 2px;
  color: rgba(255, 255, 255, 0.72);
  font-size: 11px;
}

.pd-media-badges {
  position: absolute;
  top: 12px;
  left: 14px;
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
}

.pd-media-badges span {
  padding: 2px 7px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.9);
  color: var(--navy);
  font-size: 9.5px;
  font-weight: 500;
  line-height: 15px;
}

/* ---------- 概要卡片 ---------- */
.pd-summary {
  position: relative;
  margin: 8px 14px 0;
  padding: 16px;
  border-radius: 16px;
  background: var(--surface);
  box-shadow: var(--shadow);
}

.pd-title {
  margin: 0;
  color: var(--ink);
  font-size: 18px;
  font-weight: 700;
  line-height: 25px;
}

.pd-sub {
  margin: 4px 0 0;
  color: var(--muted);
  font-size: 11.5px;
  line-height: 17px;
}

.pd-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 9px;
}

.pd-specs {
  display: flex;
  margin-top: 12px;
  padding: 9px 0;
  border-radius: 9px;
  background: #f7f8fa;
}

.pd-spec {
  display: flex;
  flex: 1;
  flex-direction: column;
  align-items: center;
  min-width: 0;
  border-right: 1px solid #eceff4;
}

.pd-spec:last-child {
  border-right: 0;
}

.pd-spec b {
  max-width: 100%;
  overflow: hidden;
  color: var(--ink);
  font-size: 13px;
  font-weight: 600;
  line-height: 17px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.pd-spec span {
  margin-top: 1px;
  color: var(--muted);
  font-size: 9px;
  line-height: 13px;
}

.pd-spec--price b {
  color: var(--brand);
}

/* ---------- 客服 / 查单（概要内一行） ---------- */
.pd-services {
  display: flex;
  gap: 8px;
  margin-top: 12px;
  padding-top: 11px;
  border-top: 1px solid var(--line);
}

.pd-service {
  display: inline-flex;
  flex: 1;
  align-items: center;
  justify-content: center;
  gap: 5px;
  height: 32px;
  padding: 0;
  border: 0;
  border-radius: 8px;
  background: #f7f8fa;
  color: var(--text);
  font-size: 11.5px;
  line-height: 1;
}

.pd-service:active {
  background: #eef0f4;
}

/* ---------- 内容卡片 ---------- */
.pd-card {
  margin: 12px 14px 0;
  padding: 16px;
  border-radius: 14px;
  background: var(--surface);
  box-shadow: var(--shadow);
}

.pd-head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 12px;
}

.pd-head h2 {
  margin: 0;
  color: var(--ink);
  font-size: 15px;
  font-weight: 600;
  line-height: 21px;
}

.pd-head h2::before {
  content: '';
  display: inline-block;
  width: 3px;
  height: 14px;
  margin-right: 7px;
  border-radius: 2px;
  background: linear-gradient(180deg, var(--brand), #f6a15f);
  vertical-align: -1px;
}

.pd-head > span {
  color: var(--faint);
  font-size: 10.5px;
  white-space: nowrap;
}

/* ---------- 详情 / 资料 分段切换 ---------- */
.pd-segment {
  display: flex;
  gap: 4px;
  margin-bottom: 12px;
  padding: 3px;
  border-radius: 9px;
  background: #f2f3f5;
}

.pd-segment button {
  flex: 1;
  height: 30px;
  padding: 0;
  border: 0;
  border-radius: 7px;
  background: transparent;
  color: var(--muted);
  font-size: 12px;
  line-height: 1;
  transition: background 0.15s ease, color 0.15s ease;
}

.pd-segment button.active {
  background: var(--surface);
  color: var(--ink);
  font-weight: 600;
  box-shadow: 0 1px 4px rgba(21, 33, 56, 0.08);
}

/* ---------- 商品资料行 ---------- */
.pd-info-row {
  display: grid;
  grid-template-columns: 64px minmax(0, 1fr);
  gap: 10px;
  align-items: start;
  padding: 9px 0;
}

.pd-info-row + .pd-info-row {
  border-top: 1px solid var(--line);
}

.pd-info-label {
  color: var(--muted);
  font-size: 10.5px;
  line-height: 19px;
  white-space: nowrap;
}

.pd-info-value {
  color: var(--text);
  font-size: 11.5px;
  line-height: 19px;
}

.pd-info-value--text {
  word-break: break-word;
}

/* ---------- 富文本 ---------- */
.pd-rich {
  color: var(--text);
  font-size: 12px;
  line-height: 1.85;
  word-break: break-word;
}

.pd-rich :deep(img) {
  display: block;
  max-width: 100%;
  height: auto;
  margin: 8px 0;
  border-radius: 8px;
}

.pd-rich :deep(p) {
  margin: 0 0 8px;
}

.pd-rich :deep(p:last-child) {
  margin-bottom: 0;
}

.pd-detail-rich {
  font-size: 12.5px;
}

/* ---------- 办理流程（一行四步） ---------- */
.pd-flow-row {
  display: flex;
  align-items: flex-start;
}

.pd-flow-step {
  position: relative;
  display: flex;
  flex: 1;
  flex-direction: column;
  align-items: center;
  min-width: 0;
  text-align: center;
}

.pd-flow-step:not(:last-child)::after {
  content: '';
  position: absolute;
  top: 10px;
  left: calc(50% + 14px);
  right: calc(-50% + 14px);
  height: 1px;
  background: var(--line);
}

.pd-flow-num {
  position: relative;
  z-index: 1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  margin-bottom: 5px;
  border-radius: 6px;
  background: #d9dee7;
  color: #fff;
  font-size: 10px;
  font-weight: 700;
}

.pd-flow-step:first-child .pd-flow-num {
  background: var(--brand);
}

.pd-flow-step b {
  overflow: hidden;
  max-width: 100%;
  color: var(--ink);
  font-size: 10.5px;
  font-weight: 600;
  line-height: 15px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

/* ---------- 底部唯一 CTA ---------- */
.pd-bottom {
  position: fixed;
  right: 0;
  bottom: 0;
  left: 0;
  z-index: 30;
  padding: 9px 14px calc(9px + env(safe-area-inset-bottom));
  background: rgba(255, 255, 255, 0.97);
  box-shadow: 0 -4px 18px rgba(21, 33, 56, 0.06);
  backdrop-filter: blur(12px);
}

.pd-cta {
  height: 46px;
  border: 0;
  font-size: 15px;
  font-weight: 600;
  letter-spacing: 0.5px;
}

/* ---------- 弹层 ---------- */
.sheet-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16px 18px;
  border-bottom: 1px solid var(--line);
  color: var(--ink);
  font-size: 15px;
  font-weight: 600;
}

.service-body {
  padding: 20px 24px calc(28px + env(safe-area-inset-bottom));
  text-align: center;
}

.service-qr {
  width: 168px;
  height: 168px;
  object-fit: contain;
  border-radius: 8px;
}

.service-placeholder {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  padding: 26px 0;
  color: #c8c9cc;
}

.service-placeholder p {
  margin: 0;
  font-size: 12px;
}

.service-contact {
  margin: 14px 0 0;
  color: var(--ink);
  font-size: 15px;
  font-weight: 600;
}

.page-error {
  display: flex;
  min-height: 100vh;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 8px;
  padding: 30px;
  color: var(--muted);
  text-align: center;
}
.page-error b { color: var(--ink); font-size: 16px; }
.page-error p { margin: 0 0 10px; font-size: 12px; }
.page-error .van-button { width: 180px; height: 40px; font-size: 13px; }

.page-loading {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 60vh;
}
</style>
