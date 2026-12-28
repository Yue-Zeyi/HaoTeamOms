<template>
  <div class="store h5-page">
    <!-- ==================== 店铺品牌 ==================== -->
    <header class="hero">
      <span class="hero-glow g1"></span>
      <span class="hero-glow g2"></span>

      <div class="hero-top">
        <div class="brand">
          <van-image v-if="cfg.site_logo" :src="cfg.site_logo" class="brand-logo" fit="contain" />
          <div v-else class="brand-badge">{{ (cfg.site_name || '号').slice(0, 1) }}</div>
          <div class="brand-text">
            <div class="brand-name">{{ cfg.site_name || 'HaoTeam OMS' }}</div>
            <div class="brand-slogan">
              {{ cfg.h5_slogan || '正规号卡 · 宽带 · 设备 · 官方直发 · 全程售后' }}
            </div>
          </div>
        </div>
        <div class="hero-count">
          <b>{{ cfg.product_count ?? 0 }}</b>
          <span>款在售</span>
        </div>
      </div>

      <div class="trust-row">
        <span><van-icon name="passed" />官方正品</span>
        <span><van-icon name="shield-o" />实名合规</span>
        <span><van-icon name="logistics" />快递包邮</span>
        <span><van-icon name="service-o" />一对一售后</span>
      </div>
    </header>

    <!-- ==================== 快捷入口 ==================== -->
    <nav class="quick-nav">
      <button v-for="it in quickNav" :key="it.key" class="quick-item" @click="onQuick(it.key)">
        <span class="quick-icon" :style="{ background: it.bg, color: it.fg }">
          <van-icon :name="it.icon" size="19" />
        </span>
        <span class="quick-label">{{ it.label }}</span>
      </button>
    </nav>

    <!-- ==================== 筛选区 ==================== -->
    <div class="filter-sticky">
      <div class="catalog-bar">
        <div class="search-box">
          <button class="search-go" type="button" aria-label="搜索" @click="applySearch">
            <van-icon name="search" size="15" />
          </button>
          <input
            v-model="keyword"
            class="search-input"
            type="search"
            placeholder="搜索产品 / 资费"
            @keyup.enter="applySearch"
          />
          <button v-if="keyword" class="search-clear" @click="clearSearch">
            <van-icon name="cross" size="11" />
          </button>
        </div>
        <button class="region-btn" @click="openRegion">
          <van-icon name="location-o" size="13" />
          <span>{{ regionLabel }}</span>
          <van-icon name="arrow-down" size="9" />
        </button>
        <button class="filter-btn" :class="{ active: activeFilterCount > 0 }" @click="openFilter">
          <van-icon name="filter-o" size="14" />
          <span>筛选</span>
          <b v-if="activeFilterCount">{{ activeFilterCount }}</b>
        </button>
      </div>

      <div class="filter-line">
        <div class="op-tabs" role="tablist" aria-label="运营商">
          <button
            v-for="op in operatorTabs"
            :key="op.code"
            class="op-tab"
            :class="{ active: operator === op.code }"
            role="tab"
            :aria-selected="operator === op.code"
            @click="switchOperator(op.code)"
          >
            {{ op.name }}
          </button>
        </div>
        <van-popover
          v-model:show="typeMenuOpen"
          class="type-popover"
          placement="bottom-end"
          theme="light"
          :show-arrow="false"
          :actions="typeActions"
          @select="onTypeSelect"
        >
          <template #reference>
            <button type="button" class="type-select" :class="{ active: productType !== '' }" aria-label="产品类型">
              <span>{{ currentTypeLabel }}</span>
              <van-icon name="arrow-down" size="12" />
            </button>
          </template>
          <template #action="{ action }">
            <div class="type-menu-item" :class="{ active: productType === action.value }">
              <van-icon v-if="productType === action.value" name="success" size="14" />
              <span>{{ action.text }}</span>
            </div>
          </template>
        </van-popover>
      </div>

      <div class="catalog-meta">
        <span>共 {{ totalCount }} 款产品</span>
        <span v-if="region" class="meta-region">可发 {{ regionLabel }}</span>
      </div>

      <div v-if="activeFilters.length" class="active-filters">
        <button
          v-for="f in activeFilters"
          :key="f.key"
          class="active-chip"
          @click="removeFilter(f.key)"
        >
          {{ f.label }}
          <van-icon name="cross" size="10" />
        </button>
        <button class="active-clear" @click="resetAll">清空</button>
      </div>
    </div>

    <!-- ==================== 产品列表 ==================== -->
    <div class="list-wrap">
      <van-list
        v-model:loading="loading"
        :finished="finished"
        :finished-text="list.length ? '— 已经到底了 —' : ''"
        :immediate-check="false"
        @load="onLoad"
      >
        <article v-for="p in list" :key="p.id" class="p-card" @click="goDetail(p.id)">
          <div class="p-body">
            <div class="p-media" :class="{ 'has-img': !!p.cover_img }">
              <img v-if="p.cover_img" :src="p.cover_img" :alt="p.title" class="p-media-img" loading="lazy" decoding="async" />
              <template v-else>
                <b class="p-media-flow">{{ isDevice(p) ? '设备' : isBroadband(p) ? bandwidthOf(p) : flowOf(p) }}</b>
                <span class="p-media-label">{{ isDevice(p) ? '实物商品' : isBroadband(p) ? '宽带速率' : '通用流量' }}</span>
              </template>
            </div>

            <div class="p-main">
              <div class="p-top">
                <h3 class="p-title">{{ p.title }}</h3>
                <span class="p-type">{{ typeLabel(p) }}</span>
              </div>
              <p v-if="!isDevice(p)" class="p-sub">{{ p.subtitle || '—' }}</p>
              <div v-if="cardTags(p).length" class="p-tags">
                <span
                  v-for="tag in cardTags(p)"
                  :key="tag"
                  class="h5-tag"
                  :class="tagTone(tag)"
                >{{ tag }}</span>
              </div>
            </div>
          </div>

          <div v-if="hasSpecs(p)" class="p-specs">
            <template v-if="isDevice(p)">
              <div v-if="hasSpecValue(deliveryOf(p))" class="spec">
                <b>{{ deliveryOf(p) }}</b><span>发货方式</span>
              </div>
              <div v-if="hasSpecValue(supportedOf(p))" class="spec">
                <b>{{ supportedOf(p) }}</b><span>支持运营商</span>
              </div>
            </template>
            <template v-else-if="isBroadband(p)">
              <div v-if="monthlySpecOf(p)" class="spec spec--price">
                <b>{{ monthlySpecOf(p) }}</b><span>{{ priceLabelOf(p) }}</span>
              </div>
              <div v-if="hasSpecValue(bandwidthOf(p))" class="spec">
                <b>{{ bandwidthOf(p) }}</b><span>宽带速率</span>
              </div>
              <template v-if="Number(p.is_converged ?? 0) === 1">
                <div class="spec">
                  <b>{{ flowOf(p) }}</b><span>通用流量</span>
                </div>
                <div class="spec">
                  <b>{{ voiceOf(p) }}</b><span>通话</span>
                </div>
              </template>
              <template v-else>
                <div v-if="hasSpecValue(p.contract_period)" class="spec">
                  <b>{{ p.contract_period }}</b><span>合约期</span>
                </div>
                <div v-if="hasSpecValue(deliveryOf(p))" class="spec">
                  <b>{{ deliveryOf(p) }}</b><span>安装方式</span>
                </div>
              </template>
            </template>
            <template v-else>
              <div v-if="monthlySpecOf(p)" class="spec spec--price">
                <b>{{ monthlySpecOf(p) }}</b><span>月租</span>
              </div>
              <div v-if="hasSpecValue(flowOf(p))" class="spec">
                <b>{{ flowOf(p) }}</b><span>通用流量</span>
              </div>
              <div class="spec">
                <b>{{ directionalOf(p) }}</b><span>定向流量</span>
              </div>
              <div class="spec">
                <b>{{ voiceOf(p) }}</b><span>通话</span>
              </div>
            </template>
          </div>

          <div class="p-foot">
            <div class="p-price">
              <template v-if="isFreeProduct(p)">
                <span class="p-price-free">免费</span>
              </template>
              <template v-else>
                <span class="p-price-num">{{ paidPriceText(p) }}</span>
              </template>
              <span v-if="ageOf(p)" class="p-age-inline">{{ ageOf(p) }}</span>
            </div>
            <div class="p-actions">
              <button
                type="button"
                class="p-share"
                aria-label="分享产品"
                title="分享产品"
                @click.stop="openProductShare(p)"
              >
                <van-icon name="share-o" size="15" />
              </button>
              <button class="p-cta" @click.stop="goDetail(p.id)">{{ ctaText(p) }}</button>
            </div>
          </div>
        </article>
      </van-list>

      <div v-if="loading && !list.length" class="list-loading">
        <van-loading size="24" vertical>加载产品…</van-loading>
      </div>

      <div v-if="finished && !list.length" class="empty">
        <van-icon name="search" size="32" />
        <p>没有符合条件的产品</p>
        <button class="empty-btn" @click="resetAll">清空筛选</button>
      </div>
    </div>

    <footer class="site-foot">
      <p v-if="cfg.h5_footer">{{ cfg.h5_footer }}</p>
      <p class="foot-note">本平台仅销售正规号卡、宽带与设备，严禁转售 · 号卡/宽带需本人实名办理</p>
      <a
        v-if="cfg.site_icp"
        class="foot-icp"
        href="https://beian.miit.gov.cn/"
        target="_blank"
        rel="noopener noreferrer"
      >{{ cfg.site_icp }}</a>
    </footer>

    <!-- ==================== 地区选择 ==================== -->
    <van-popup v-model:show="showRegion" position="bottom" round :style="{ height: '66%' }">
      <div class="h5-sheet-head">
        <span>选择收货地区</span>
        <van-icon name="cross" size="16" @click="showRegion = false" />
      </div>
      <div class="region-body">
        <div class="region-col">
          <button class="region-row" :class="{ active: !draftProvince }" @click="pickNationwide()">
            全国
          </button>
          <button
            v-for="pv in regions"
            :key="pv.name"
            class="region-row"
            :class="{ active: draftProvince === pv.name }"
            @click="pickProvince(pv.name)"
          >
            {{ pv.name }}
          </button>
        </div>
        <div class="region-col cities">
          <button
            v-for="ct in draftCities"
            :key="ct.name"
            class="region-row"
            :class="{ active: draftCity === ct.name }"
            @click="pickCity(ct.name)"
          >
            {{ ct.label }}
          </button>
          <div v-if="!draftProvince" class="region-tip">先选择省份</div>
          <div v-else-if="!draftCities.length" class="region-tip">该省份暂无城市数据</div>
        </div>
      </div>
      <div class="region-actions">
        <button type="button" class="region-cancel" @click="showRegion = false">取消</button>
        <button type="button" class="region-confirm" @click="confirmRegion">确定</button>
      </div>
    </van-popup>

    <!-- ==================== 筛选面板 ==================== -->
    <van-popup v-model:show="showFilter" position="bottom" round>
      <div class="filter-sheet">
        <div class="h5-sheet-head">
          <span>筛选与排序</span>
          <van-icon name="cross" size="16" @click="showFilter = false" />
        </div>

        <div class="filter-body">
          <section class="filter-group">
            <h3>运营商</h3>
            <div class="filter-options">
              <button
                v-for="op in operatorTabs"
                :key="op.code"
                class="h5-chip"
                :class="{ 'is-active': draftOperator === op.code }"
                @click="draftOperator = op.code"
              >
                <i v-if="op.code" class="op-dot" :style="{ background: op.color }"></i>
                {{ op.name }}
              </button>
            </div>
          </section>

          <section class="filter-group">
            <h3>月租/年费 / 流量 / 年龄</h3>
            <div class="numeric-filters">
              <div class="numeric-row">
                <span class="numeric-label">月租/年费</span>
                <input
                  v-model="draftMonthlyMin"
                  class="range-input"
                  type="number"
                  inputmode="decimal"
                  min="0"
                  placeholder="最低"
                />
                <span class="range-sep">—</span>
                <input
                  v-model="draftMonthlyMax"
                  class="range-input"
                  type="number"
                  inputmode="decimal"
                  min="0"
                  placeholder="最高"
                />
                <span class="range-unit">元</span>
              </div>
              <div class="numeric-row">
                <span class="numeric-label">流量</span>
                <input
                  v-model="draftDataMin"
                  class="range-input"
                  type="number"
                  inputmode="decimal"
                  min="0"
                  placeholder="最低"
                />
                <span class="range-sep">—</span>
                <input
                  v-model="draftDataMax"
                  class="range-input"
                  type="number"
                  inputmode="decimal"
                  min="0"
                  placeholder="最高"
                />
                <span class="range-unit">G</span>
              </div>
              <div class="numeric-row">
                <span class="numeric-label">年龄</span>
                <input
                  v-model="draftAge"
                  class="range-input is-single"
                  type="number"
                  inputmode="numeric"
                  min="1"
                  max="120"
                  placeholder="输入年龄"
                />
                <span class="range-unit">岁</span>
              </div>
            </div>
          </section>

          <section class="filter-group">
            <h3>照片需求</h3>
            <div class="filter-options">
              <button
                v-for="f in photoNeedOptions"
                :key="f.code"
                class="h5-chip"
                :class="{ 'is-active': draftPhotoNeed === f.code }"
                @click="draftPhotoNeed = f.code"
              >
                {{ f.name }}
              </button>
            </div>
          </section>

          <section class="filter-group">
            <h3>是否选号</h3>
            <div class="filter-options">
              <button
                v-for="f in selectNumberOptions"
                :key="f.code"
                class="h5-chip"
                :class="{ 'is-active': draftSelectNumber === f.code }"
                @click="draftSelectNumber = f.code"
              >
                {{ f.name }}
              </button>
            </div>
          </section>

          <section class="filter-group">
            <h3>是否付费</h3>
            <div class="filter-options">
              <button
                v-for="f in payOptions"
                :key="f.code"
                class="h5-chip"
                :class="{ 'is-active': draftPayType === f.code }"
                @click="draftPayType = f.code"
              >
                {{ f.name }}
              </button>
            </div>
          </section>

          <section class="filter-group">
            <h3>排序方式</h3>
            <div class="filter-options">
              <button
                v-for="s in sortTabs"
                :key="s.code"
                class="h5-chip"
                :class="{ 'is-active': draftSort === s.code }"
                @click="draftSort = s.code"
              >
                {{ s.name }}
              </button>
            </div>
          </section>
        </div>

        <div class="filter-actions">
          <button class="filter-reset" @click="resetFilter">重置</button>
          <button class="filter-apply" @click="applyFilter">查看产品</button>
        </div>
      </div>
    </van-popup>

    <!-- ==================== 办理须知（后台 C 端公告） ==================== -->
    <NoticePopup v-model:show="showNotice" :notice="cfg.h5_notice" />

    <!-- ==================== 客服 ==================== -->
    <van-popup v-model:show="showService" position="bottom" round>
      <div class="h5-sheet-head">
        <span>联系客服</span>
        <van-icon name="cross" size="16" @click="showService = false" />
      </div>
      <div class="service-body">
        <img v-if="cfg.site_service_qr" :src="cfg.site_service_qr" class="service-qr" alt="客服二维码" />
        <div v-else class="service-placeholder">
          <van-icon name="service-o" size="40" />
          <p>客服二维码未配置</p>
        </div>
        <p class="service-contact is-copy" @click="copyServiceContact(cfg.site_contact)">{{ cfg.site_contact || '请通过店铺页面联系客服' }}</p>
        <p v-if="cfg.site_service_qr || cfg.site_contact" class="service-tip">长按二维码识别，或点击联系方式复制</p>
      </div>
    </van-popup>

    <!-- ==================== 分享店铺海报 ==================== -->
    <van-popup
      v-model:show="showShare"
      position="bottom"
      round
      :style="{ maxHeight: '92%' }"
    >
      <div class="share-sheet">
        <div class="h5-sheet-head">
          <span>分享店铺海报</span>
          <van-icon name="cross" size="16" @click="showShare = false" />
        </div>
        <div class="share-poster-body">
          <div v-if="shareCfgLoading" class="share-loading">
            <van-loading size="24" vertical>正在生成海报…</van-loading>
          </div>
          <SharePoster
            v-else-if="shareCfg"
            :bg-url="posterUrl(shareCfg.poster.shop_bg)"
            :qr-box="shareCfg.poster.shop_qr"
            :base-link="storePosterBase"
          />
          <div v-else class="share-loading">
            <p>海报配置加载失败</p>
            <van-button size="small" round @click="ensureShareCfg">重新加载</van-button>
          </div>
        </div>
      </div>
    </van-popup>

    <!-- ==================== 分享产品海报 ==================== -->
    <van-popup
      v-model:show="showProductShare"
      position="bottom"
      round
      :style="{ maxHeight: '92%' }"
    >
      <div class="share-sheet">
        <div class="h5-sheet-head">
          <span>分享产品海报</span>
          <van-icon name="cross" size="16" @click="showProductShare = false" />
        </div>
        <div class="share-poster-body">
          <div v-if="productShareLoading || !shareProduct" class="share-loading">
            <van-loading size="24" vertical>正在生成海报…</van-loading>
          </div>
          <SharePoster
            v-else-if="shareCfg"
            :bg-url="posterUrl(shareCfg.poster.product_bg)"
            :qr-box="shareCfg.poster.product_qr"
            :img-box="shareCfg.poster.product_img"
            :product-img="productPosterImage"
            :base-link="productPosterBase"
          />
        </div>
      </div>
    </van-popup>

    <AiCardChat />
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue';
  import { isBroadbandProduct, isDeviceProduct, productAgeText, productBandwidthText, productFlowText, productDirectionalText, productVoiceText, productMonthlyText, productPriceLabel, productDeliveryText, productSupportedOperatorsText } from '../utils/productView';
  import { useRoute, useRouter } from 'vue-router';
  import { showToast } from 'vant';
  import {
    fetchSiteConfig, getProductList, getShareConfig, getShareProduct,
    ProductCard, ShareConfig, SiteConfig, OPERATOR_LIST,
  } from '../api';
  import NoticePopup from './components/NoticePopup.vue';
  import AiCardChat from '../components/AiCardChat.vue';
  import SharePoster from './components/SharePoster.vue';
  import { promoOf, shopRoute, shopUrl, normalizeOrigin } from '../utils/promo';
  import { copyServiceContact } from '../utils/service';
  import { initWechatShare } from '../utils/wechatShare';
  import { absoluteAsset, setPageSeo } from '../utils/seo';
  import { tagTone } from '../utils/tagTone';

  interface ProductPosterData {
    id: number;
    title: string;
    cover_img: string;
    monthly_fee: string | null;
    product_type: string;
  }

  const router = useRouter();
  const route = useRoute();

  /** 当前店铺与渠道（路径 /s/{shop}/c/{channel}），实时归因，不做缓存 */
  const promo = computed(() => promoOf(route.params));

  /* ---------------- 站点配置 ---------------- */
  const cfg = ref<SiteConfig>({});

  /* ---------------- 筛选状态 ---------------- */
  const productType = ref('');
  const typeCounts = ref<Record<string, number>>({});
  const operator = ref('');
  const sort = ref('default');
  const payType = ref('');
  const photoNeed = ref('');
  const selectNumber = ref('');
  const monthlyMin = ref<string | number>('');
  const monthlyMax = ref<string | number>('');
  const dataMin = ref<string | number>('');
  const dataMax = ref<string | number>('');
  const age = ref<string | number>('');
  const keyword = ref('');
  const region = ref<{ province: string; city: string } | null>(null);

  const operatorTabs = [{ code: '', name: '全部', color: '' }, ...OPERATOR_LIST];
  const typeTabs = [
    { code: '', name: '全部' },
    { code: 'sim', name: '号卡' },
    { code: 'broadband', name: '宽带' },
    { code: 'device', name: '设备' },
  ];
  const typeMenuOpen = ref(false);
  const typeActions = computed(() => typeTabs.map((t) => {
    const count = t.code ? Number(typeCounts.value[t.code] ?? 0) : 0;
    return { text: t.code && count ? `${t.name}（${count}）` : t.name, value: t.code };
  }));
  const currentTypeLabel = computed(
    () => typeTabs.find((t) => t.code === productType.value)?.name ?? '全部',
  );
  const sortTabs = [
    { code: 'default', name: '综合' },
    { code: 'new', name: '最新' },
    { code: 'price', name: '资费' },
    { code: 'data', name: '流量' },
  ];
  const photoNeedOptions = [
    { code: '', name: '全部' },
    { code: 'single', name: '单照' },
    { code: 'three', name: '三照' },
    { code: 'four', name: '四照' },
    { code: 'none', name: '无需照片' },
  ];
  const selectNumberOptions = [
    { code: '', name: '全部' },
    { code: '1', name: '可选号' },
    { code: '0', name: '随机分配' },
  ];
  const payOptions = [
    { code: '', name: '全部' },
    { code: 'free', name: '免费申领' },
    { code: 'paid', name: '需要付费' },
  ];

  const quickNav = [
    { key: 'order', label: '订单查询', icon: 'orders-o', bg: '#e8f1ff', fg: '#2b5cff' },
    { key: 'guide', label: '办理须知', icon: 'description', bg: '#fff2e8', fg: '#ff7d1a' },
    { key: 'service', label: '在线客服', icon: 'chat-o', bg: '#e8fbf1', fg: '#12b76a' },
    { key: 'share', label: '分享店铺', icon: 'share-o', bg: '#f1ecff', fg: '#7b5cff' },
  ];

  /* ---------------- 筛选面板 ---------------- */
  const showFilter = ref(false);
  const draftOperator = ref(operator.value);
  const draftSort = ref(sort.value);
  const draftPayType = ref(payType.value);
  const draftPhotoNeed = ref(photoNeed.value);
  const draftSelectNumber = ref(selectNumber.value);
  const draftMonthlyMin = ref(monthlyMin.value);
  const draftMonthlyMax = ref(monthlyMax.value);
  const draftDataMin = ref(dataMin.value);
  const draftDataMax = ref(dataMax.value);
  const draftAge = ref(age.value);

  type FilterKey =
    | 'operator'
    | 'sort'
    | 'payType'
    | 'photoNeed'
    | 'selectNumber'
    | 'monthly'
    | 'data'
    | 'age';

  const labelOf = (list: Array<{ code: string; name: string }>, code: string) =>
    list.find((x) => x.code === code)?.name ?? '';

  /** input[type=number] 的 v-model 会给出 number，统一转成字符串再处理 */
  const textOf = (v: string | number): string => String(v ?? '').trim();

  const rangeLabel = (
    name: string,
    min: string | number,
    max: string | number,
    unit: string,
  ): string => {
    const a = textOf(min);
    const b = textOf(max);
    if (!a && !b) return '';
    if (a && b) return `${name} ${a}-${b}${unit}`;
    return a ? `${name} ≥${a}${unit}` : `${name} ≤${b}${unit}`;
  };

  const activeFilters = computed(() => {
    const out: Array<{ key: FilterKey; label: string }> = [];
    if (payType.value) out.push({ key: 'payType', label: labelOf(payOptions, payType.value) });
    if (photoNeed.value) out.push({ key: 'photoNeed', label: labelOf(photoNeedOptions, photoNeed.value) });
    if (selectNumber.value) out.push({ key: 'selectNumber', label: labelOf(selectNumberOptions, selectNumber.value) });

    const monthly = rangeLabel('月租/年费', monthlyMin.value, monthlyMax.value, '元');
    if (monthly) out.push({ key: 'monthly', label: monthly });
    const data = rangeLabel('流量', dataMin.value, dataMax.value, 'G');
    if (data) out.push({ key: 'data', label: data });
    const ageText = textOf(age.value);
    if (ageText) out.push({ key: 'age', label: `年龄 ${ageText}岁` });
    if (sort.value !== 'default') out.push({ key: 'sort', label: labelOf(sortTabs, sort.value) });
    return out;
  });
  const activeFilterCount = computed(() => activeFilters.value.length);

  const openFilter = () => {
    draftOperator.value = operator.value;
    draftSort.value = sort.value;
    draftPayType.value = payType.value;
    draftPhotoNeed.value = photoNeed.value;
    draftSelectNumber.value = selectNumber.value;
    draftMonthlyMin.value = monthlyMin.value;
    draftMonthlyMax.value = monthlyMax.value;
    draftDataMin.value = dataMin.value;
    draftDataMax.value = dataMax.value;
    draftAge.value = age.value;
    showFilter.value = true;
  };

  const applyFilter = () => {
    operator.value = draftOperator.value;
    sort.value = draftSort.value;
    payType.value = draftPayType.value;
    photoNeed.value = draftPhotoNeed.value;
    selectNumber.value = draftSelectNumber.value;
    monthlyMin.value = draftMonthlyMin.value;
    monthlyMax.value = draftMonthlyMax.value;
    dataMin.value = draftDataMin.value;
    dataMax.value = draftDataMax.value;
    age.value = draftAge.value;
    showFilter.value = false;
    reload();
  };

  const resetFilter = () => {
    draftOperator.value = '';
    draftSort.value = 'default';
    draftPayType.value = '';
    draftPhotoNeed.value = '';
    draftSelectNumber.value = '';
    draftMonthlyMin.value = '';
    draftMonthlyMax.value = '';
    draftDataMin.value = '';
    draftDataMax.value = '';
    draftAge.value = '';
    operator.value = '';
    sort.value = 'default';
    payType.value = '';
    photoNeed.value = '';
    selectNumber.value = '';
    monthlyMin.value = '';
    monthlyMax.value = '';
    dataMin.value = '';
    dataMax.value = '';
    age.value = '';
    showFilter.value = false;
    reload();
  };

  const removeFilter = (key: FilterKey) => {
    if (key === 'operator') operator.value = '';
    if (key === 'sort') sort.value = 'default';
    if (key === 'payType') payType.value = '';
    if (key === 'photoNeed') photoNeed.value = '';
    if (key === 'selectNumber') selectNumber.value = '';
    if (key === 'monthly') {
      monthlyMin.value = '';
      monthlyMax.value = '';
    }
    if (key === 'data') {
      dataMin.value = '';
      dataMax.value = '';
    }
    if (key === 'age') age.value = '';
    reload();
  };

  /* ---------------- 列表 ---------------- */
  const list = ref<ProductCard[]>([]);
  const page = ref(0);
  const loading = ref(false);
  const finished = ref(false);
  const totalCount = ref(0);
  let reqId = 0;

  const onLoad = async () => {
    if (finished.value) {
      loading.value = false;
      return;
    }
    const token = ++reqId;
    const next = page.value + 1;
    try {
      const res = await getProductList({
        page: next,
        pageSize: 10,
        operator: operator.value || undefined,
        productType: productType.value || undefined,
        sort: sort.value,
        payType: payType.value || undefined,
        photoRequirement: photoNeed.value || undefined,
        selectNumber: selectNumber.value || undefined,
        monthlyMin: textOf(monthlyMin.value) || undefined,
        monthlyMax: textOf(monthlyMax.value) || undefined,
        dataMin: textOf(dataMin.value) || undefined,
        dataMax: textOf(dataMax.value) || undefined,
        age: textOf(age.value) || undefined,
        keyword: keyword.value.trim() || undefined,
        province: region.value?.province || undefined,
        city: region.value?.city || undefined,
      });
      if (token !== reqId) return;
      if (res.data.typeCounts) typeCounts.value = res.data.typeCounts;
      if (next === 1) totalCount.value = Number(res.data.total ?? 0);
      page.value = next;
      list.value = next === 1 ? res.data.list : [...list.value, ...res.data.list];
      finished.value = list.value.length >= totalCount.value || res.data.list.length === 0;
    } catch (e: any) {
      if (token === reqId) {
        finished.value = true;
        if (next === 1) {
          list.value = [];
          totalCount.value = 0;
          showToast(e.message || '加载失败');
        }
      }
    } finally {
      if (token === reqId) loading.value = false;
    }
  };

  const reload = () => {
    page.value = 0;
    list.value = [];
    finished.value = false;
    loading.value = true;
    onLoad();
  };

  const onTypeSelect = (action: { value?: string }) => {
    productType.value = String(action?.value ?? '');
    typeMenuOpen.value = false;
    reload();
  };

  const switchOperator = (code: string) => {
    if (operator.value === code) return;
    operator.value = code;
    reload();
  };

  const applySearch = () => {
    reload();
  };

  const clearSearch = () => {
    keyword.value = '';
    reload();
  };

  const resetAll = () => {
    productType.value = '';
    operator.value = '';
    sort.value = 'default';
    payType.value = '';
    photoNeed.value = '';
    selectNumber.value = '';
    monthlyMin.value = '';
    monthlyMax.value = '';
    dataMin.value = '';
    dataMax.value = '';
    age.value = '';
    keyword.value = '';
    region.value = null;
    persistRegion();
    reload();
  };

  /* ---------------- 地区 ---------------- */
  const showRegion = ref(false);

  type RCity = { code: string; name: string; short?: string; children?: any[] };
  type RProvince = { code: string; name: string; short?: string; children: RCity[] };
  const regions = ref<RProvince[]>([]);

  const draftProvince = ref('');
  const draftCity = ref('');

  const cityLabel = (province: string, city: string): string => {
    if (!city) return province;
    if (city === '市辖区' || city === province) return province;
    if (city === '县') return `${province}（郊县）`;
    return city;
  };

  /** 右侧市级列表：name 提交给后端（国标原始名），label 供用户阅读 */
  const draftCities = computed(() => {
    if (!draftProvince.value) return [];
    const pv = regions.value.find((x) => x.name === draftProvince.value);
    if (!pv) return [];
    return (pv.children ?? []).map((c) => ({
      name: c.name,
      label: cityLabel(pv.name, c.name),
    }));
  });

  const regionLabel = computed(() => {
    if (!region.value) return '全国';
    return region.value.city ? cityLabel(region.value.province, region.value.city) : region.value.province;
  });

  const openRegion = () => {
    draftProvince.value = region.value?.province ?? '';
    draftCity.value = region.value?.city ?? '';
    showRegion.value = true;
  };

  /** 点省份只切换右侧城市列表，不关闭弹窗 */
  const pickNationwide = () => {
    draftProvince.value = '';
    draftCity.value = '';
  };

  const pickProvince = (province: string) => {
    draftProvince.value = province;
    draftCity.value = '';
  };

  const pickCity = (city: string) => {
    draftCity.value = city;
  };

  const confirmRegion = () => {
    applyRegion(draftProvince.value, draftCity.value);
  };

  const applyRegion = (province: string, city: string) => {
    draftProvince.value = province;
    draftCity.value = city;
    region.value = province ? { province, city } : null;
    persistRegion();
    showRegion.value = false;
    reload();
  };

  const persistRegion = () => {
    try {
      localStorage.setItem('h5-region', JSON.stringify(region.value));
    } catch {
      /* 隐私模式忽略 */
    }
  };

  /* ---------------- 展示辅助（统一产品展示模型） ---------------- */
  const isBroadband = (p: ProductCard) => isBroadbandProduct(p);
  const isDevice = (p: ProductCard) => isDeviceProduct(p);
  const typeLabel = (p: ProductCard) => (isDevice(p) ? '设备' : isBroadband(p) ? '宽带' : '号卡');
  const bandwidthOf = (p: ProductCard) => productBandwidthText(p);
  const supportedOf = (p: ProductCard) => productSupportedOperatorsText(p);
  const flowOf = (p: ProductCard) => productFlowText(p);
  const ageOf = (p: ProductCard) => productAgeText(p);
  const directionalOf = (p: ProductCard) => {
    const v = productDirectionalText(p);
    return hasSpecValue(v) ? v : '0G';
  };
  const voiceOf = (p: ProductCard) => {
    const v = productVoiceText(p);
    return hasSpecValue(v) ? v : '—';
  };
  const monthlySpecOf = (p: ProductCard) => {
    const v = productMonthlyText(p);
    return v === '—' ? '' : v;
  };
  const priceLabelOf = (p: ProductCard) => productPriceLabel(p);
  const isFreeProduct = (p: ProductCard) => Number(p.sale_price ?? 0) <= 0;
  const paidPriceText = (p: ProductCard) => {
    const price = Number(p.sale_price ?? 0);
    return `¥${price.toFixed(2).replace(/\.?0+$/, '')}`;
  };
  const deliveryOf = (p: ProductCard) => productDeliveryText(p);

  /** 空值 / 无意义占位值不渲染规格 */
  const hasSpecValue = (v: unknown): boolean => {
    const s = String(v ?? '').trim();
    return s !== '' && s !== '—' && s !== '无' && s !== '0' && s !== '0G';
  };

  /** 只显示有值的规格；空字段不再占一列显示「—」 */
  const hasSpecs = (p: ProductCard): boolean => {
    if (isDevice(p)) {
      return hasSpecValue(deliveryOf(p)) || hasSpecValue(supportedOf(p));
    }
    if (isBroadband(p)) {
      return hasSpecValue(bandwidthOf(p)) || hasSpecValue(p.contract_period) || hasSpecValue(deliveryOf(p));
    }
    // 定向流量固定展示（无值显示 0G），所以普通号卡始终有规格行
    return true;
  };

  /** 卡片展示全部产品卖点；设备同样展示运营配置的卖点 */
  const cardTags = (p: ProductCard): string[] =>
    (p.selling_points ?? []).filter(Boolean);

  /** 付费单「立即购买」，免费单「立即领取」；金额统一在价格区展示 */
  const ctaText = (p: ProductCard): string =>
    isFreeProduct(p) ? '立即领取' : '立即购买';

  /* ---------------- 交互 ---------------- */
  const showService = ref(false);
  const showNotice = ref(false);
  const showShare = ref(false);

  const shareCfg = ref<ShareConfig | null>(null);
  const shareCfgLoading = ref(false);
  const showProductShare = ref(false);
  const productShareLoading = ref(false);
  const shareProduct = ref<ProductPosterData | null>(null);
  const productShareTarget = ref<ProductCard | null>(null);

  /** 分享/海报统一用后台配置的站点域名，避免管理端/内网域名被复制出去 */
  const siteBase = computed(() => normalizeOrigin(cfg.value.site_url));

  /** 海报底图/产品图可能是 /storage 相对路径，统一转成绝对地址 */
  const posterUrl = (url: string): string => {
    if (!url) return '';
    if (/^https?:\/\//i.test(url)) return url;
    return url.startsWith('/') ? `${siteBase.value}${url}` : `${siteBase.value}/${url}`;
  };

  /** C 端海报直接沿用当前店铺路径（含 /c/{channel}），不提供销售渠道选择 */
  const storePosterBase = computed(() =>
    shopUrl('home', promo.value, undefined, cfg.value.site_url),
  );

  const productPosterBase = computed(() => {
    const p = productShareTarget.value;
    if (!p) return '';
    return shopUrl('detail', promo.value, p.id, cfg.value.site_url);
  });

  /** 产品图走后端同源代理：上游外链没有 CORS 时 Canvas 也能绘制 */
  const productPosterImage = computed(() => {
    const p = shareProduct.value;
    if (!p?.cover_img) return '';
    return `${siteBase.value}/h5/share/productImage?id=${p.id}`;
  });

  const ensureShareCfg = async (): Promise<ShareConfig | null> => {
    if (shareCfg.value) return shareCfg.value;
    if (shareCfgLoading.value) return null;
    shareCfgLoading.value = true;
    try {
      shareCfg.value = await getShareConfig(promo.value.user || undefined);
      return shareCfg.value;
    } catch (e: any) {
      showToast(e?.message || '海报配置加载失败');
      return null;
    } finally {
      shareCfgLoading.value = false;
    }
  };

  const openStoreShare = () => {
    showShare.value = true;
    void ensureShareCfg();
  };

  const loadProductPoster = async (p: ProductCard) => {
    productShareLoading.value = true;
    try {
      const config = await ensureShareCfg();
      if (!config) {
        showProductShare.value = false;
        return;
      }
      shareProduct.value = await getShareProduct(p.id);
    } catch (e: any) {
      showToast(e?.message || '产品海报加载失败');
      showProductShare.value = false;
    } finally {
      productShareLoading.value = false;
    }
  };

  const openProductShare = (p: ProductCard) => {
    productShareTarget.value = p;
    shareProduct.value = null;
    showProductShare.value = true;
    void loadProductPoster(p);
  };

  const onQuick = (key: string) => {
    if (key === 'order') router.push({ name: 'query' });
    else if (key === 'guide') showNotice.value = true;
    else if (key === 'service') showService.value = true;
    else openStoreShare();
  };

  const goDetail = (id: number) => router.push(shopRoute('detail', { id }, promo.value));

  onMounted(async () => {
    try {
      const r = await fetch('/storage/regions.json');
      regions.value = r.ok ? (await r.json()) : [];
    } catch {
      regions.value = [];
    }

    try {
      const saved = localStorage.getItem('h5-region');
      if (saved) {
        const r = JSON.parse(saved);
        if (r?.province) region.value = { province: r.province, city: r.city || '' };
      }
      // 兼容旧版缓存的「美化城市名」（如直辖市省名），回写成区划原始名
      const pv = regions.value.find((x) => x.name === region.value?.province);
      if (pv && region.value?.city) {
        const raw = pv.children.find((c) => c.name === region.value?.city || cityLabel(pv.name, c.name) === region.value?.city);
        if (raw) region.value = { province: pv.name, city: raw.name };
      }
    } catch {
      /* 忽略损坏缓存 */
    }

    // 站点配置与商品列表并行：配置接口慢时不再阻塞首屏商品
    const configPromise = fetchSiteConfig(promo.value.user || undefined);
    loading.value = true;
    onLoad();

    try {
      const c = (await configPromise) ?? {};
      cfg.value = c;
      if (c.site_name) {
        // 店铺首页 SEO：渠道链接与店铺链接内容相同，canonical 统一指向不带 /c/ 的店铺链接
        const siteName = String(c.site_name);
        const siteOrigin = normalizeOrigin(c.site_url);
        const shop = promo.value.user;
        const canonical = shop ? `${siteOrigin}/site/s/${shop}` : `${siteOrigin}/site/`;
        const description = String(c.h5_slogan || '').trim()
          || `${siteName} 号卡、宽带、设备在线办理，官方正品，售后无忧。`;
        const logo = absoluteAsset(c.site_logo, c.site_url);
        const graph: Record<string, any>[] = [
          { '@type': 'WebSite', name: siteName, url: canonical },
        ];
        if (logo) {
          graph.push({ '@type': 'Organization', name: siteName, url: canonical, logo });
        }
        setPageSeo({
          title: siteName,
          description,
          image: logo,
          url: canonical,
          type: 'website',
          siteName,
          jsonLd: { '@context': 'https://schema.org', '@graph': graph },
        });
      }

      void initWechatShare({
        title: c.wechat_share?.title || c.site_name || '',
        desc: c.wechat_share?.desc || c.h5_slogan || '',
        link: shopUrl('home', promo.value, undefined, c.site_url),
        imgUrl: c.wechat_share?.image || c.site_logo || '/storage/brand/logo.png',
      }, c.wechat_share?.enabled);
    } catch {
      // 配置失败不影响商品列表
    }
  });
</script>

<style scoped>
/* ==================== 品牌头图 ==================== */
.hero {
  position: relative;
  overflow: hidden;
  padding: 16px 16px 13px;
  color: #fff;
  background: linear-gradient(135deg, #2456c7 0%, #2f74f0 55%, #5b9bff 100%);
  box-shadow: 0 4px 18px rgba(36, 86, 199, 0.16);
}

.hero-glow {
  position: absolute;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.09);
  pointer-events: none;
}

.g1 {
  top: -70px;
  right: -50px;
  width: 170px;
  height: 170px;
}

.g2 {
  right: 42px;
  bottom: -70px;
  width: 100px;
  height: 100px;
  background: rgba(255, 255, 255, 0.05);
}

.hero-top {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.brand {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
}

.brand-logo,
.brand-badge {
  width: 38px;
  height: 38px;
  border-radius: 11px;
}

.brand-logo {
  overflow: hidden;
  background: #fff;
  border: 1px solid rgba(255, 255, 255, 0.28);
  box-shadow: 0 2px 10px rgba(12, 40, 100, 0.16);
}

.brand-badge {
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(255, 255, 255, 0.18);
  color: #fff;
  font-size: 19px;
  font-weight: 700;
}

.brand-text {
  min-width: 0;
}

.brand-name {
  overflow: hidden;
  font-size: 16px;
  font-weight: 700;
  line-height: 22px;
  letter-spacing: 0.2px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.brand-slogan {
  margin-top: 2px;
  overflow: hidden;
  color: rgba(255, 255, 255, 0.76);
  font-size: 10px;
  line-height: 15px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.hero-count {
  flex: 0 0 auto;
  min-width: 52px;
  padding: 5px 9px;
  border: 1px solid rgba(255, 255, 255, 0.22);
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.16);
  text-align: center;
}

.hero-count b {
  display: block;
  color: #fff;
  font-size: 17px;
  line-height: 20px;
  font-variant-numeric: tabular-nums;
}

.hero-count span {
  color: rgba(255, 255, 255, 0.72);
  font-size: 9.5px;
}

.trust-row {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  margin-top: 12px;
  padding-top: 9px;
  border-top: 1px solid rgba(255, 255, 255, 0.16);
}

.trust-row span {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  color: rgba(255, 255, 255, 0.82);
  font-size: 10px;
  white-space: nowrap;
}

.trust-row .van-icon {
  color: rgba(255, 255, 255, 0.92);
}

/* ==================== 快捷入口 ==================== */
.quick-nav {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  padding: 10px 4px 9px;
  background: var(--surface);
}

.quick-item {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 5px;
  padding: 0;
  border: 0;
  background: none;
}

.quick-icon {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  border-radius: 11px;
}

.quick-label {
  color: var(--text);
  font-size: 11.5px;
  line-height: 16px;
}

/* ==================== 筛选区 ==================== */
.filter-sticky {
  position: sticky;
  top: 0;
  z-index: 20;
  background: var(--bg);
}

.catalog-bar {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 9px var(--gutter) 7px;
  background: var(--bg);
}

.search-box {
  display: flex;
  flex: 1;
  align-items: center;
  gap: 6px;
  min-width: 0;
  height: 36px;
  padding: 0 11px;
  border: 1px solid var(--line);
  border-radius: 18px;
  background: var(--surface);
  color: var(--muted);
}

.search-box:focus-within {
  border-color: rgba(232, 84, 42, 0.42);
  box-shadow: 0 0 0 3px rgba(232, 84, 42, 0.06);
}

.search-go {
  display: flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  padding: 0;
  border: 0;
  background: none;
  color: var(--muted);
}

.search-input {
  flex: 1;
  min-width: 0;
  padding: 0;
  border: 0;
  outline: none;
  background: transparent;
  color: var(--ink);
  font-size: 16px;
}

.search-input::placeholder {
  color: var(--faint);
  font-size: 12.5px;
}

.search-clear {
  display: flex;
  flex: 0 0 18px;
  align-items: center;
  justify-content: center;
  width: 18px;
  height: 18px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: #e6e9ee;
  color: #fff;
}

.region-btn,
.filter-btn {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 4px;
  height: 36px;
  padding: 0 10px;
  border: 1px solid var(--line);
  border-radius: 18px;
  background: var(--surface);
  color: var(--text);
  font-size: 12px;
  white-space: nowrap;
}

.filter-btn {
  position: relative;
}

.filter-btn.active {
  border-color: rgba(232, 84, 42, 0.32);
  background: var(--brand-soft);
  color: var(--brand);
  font-weight: 600;
}

.filter-btn b {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 15px;
  height: 15px;
  padding: 0 4px;
  border-radius: 8px;
  background: var(--brand);
  color: #fff;
  font-size: 9px;
  font-weight: 600;
}

.filter-line {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 0 var(--gutter) 8px;
}

.op-tabs {
  display: flex;
  flex: 1;
  gap: 4px;
  min-width: 0;
  overflow-x: auto;
  scrollbar-width: none;
}

.op-tabs::-webkit-scrollbar {
  display: none;
}

.op-tab {
  flex: 0 0 auto;
  height: 34px;
  padding: 0 10px;
  border: 1px solid transparent;
  border-radius: 6px;
  background: #eef1f6;
  color: var(--muted);
  font-size: 12.5px;
  font-weight: 500;
  line-height: 1;
  white-space: nowrap;
}

.op-tab.active {
  border-color: rgba(43, 92, 255, 0.24);
  background: var(--blue-soft);
  color: var(--blue);
  font-weight: 600;
}

/**
 * 产品类型下拉：放在运营商同行右侧
 */
.type-select {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 4px;
  height: 34px;
  padding: 0 10px;
  border: 1px solid var(--line);
  border-radius: 6px;
  background: var(--surface);
  color: var(--text);
  font-size: 12.5px;
  font-weight: 500;
  line-height: 1;
  white-space: nowrap;
}

.type-select .van-icon {
  color: var(--muted);
}

.type-menu-item {
  display: flex;
  align-items: center;
  gap: 6px;
  width: 100%;
  height: 32px;
  padding: 0 10px;
  border-radius: 6px;
  color: var(--text);
  font-size: 12.5px;
  line-height: 1;
}

.type-menu-item.active {
  background: var(--blue-soft);
  color: var(--blue);
  font-weight: 600;
}

:global(.type-popover) {
  border-radius: 8px;
  box-shadow: 0 6px 20px rgba(15, 23, 42, 0.1);
}

:global(.type-popover .van-popover__content) {
  width: 104px;
  padding: 4px;
}

:global(.type-popover .van-popover__action) {
  height: 32px;
  padding: 0;
}

.type-select.active {
  border-color: rgba(43, 92, 255, 0.24);
  background: var(--blue-soft);
  color: var(--blue);
  font-weight: 600;

  .van-icon {
    color: var(--blue);
  }
}

/* 360 / 375 等窄屏：略收内边距，保证 5 个运营商完整可见 */
@media (max-width: 380px) {
  .filter-line {
    gap: 6px;
  }

  .op-tabs {
    gap: 4px;
  }

  .op-tab {
    padding: 0 7px;
    font-size: 12px;
  }

  .type-toggle {
    min-width: 62px;
    padding: 0 8px;
    font-size: 12px;
  }
}

/* 320 等超窄屏：进一步收紧，运营商和类型按钮都不裁切 */
@media (max-width: 350px) {
  .op-tabs {
    gap: 3px;
  }

  .op-tab {
    padding: 0 5px;
    font-size: 11.5px;
  }

  .type-toggle {
    min-width: 58px;
    padding: 0 7px;
    font-size: 11.5px;
  }
}

.catalog-meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 2px var(--gutter) 7px;
  color: var(--muted);
  font-size: 10.5px;
}

.meta-region {
  color: var(--blue);
}

.active-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  padding: 0 var(--gutter) 8px;
}

.active-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  height: 24px;
  padding: 0 9px;
  border: 1px solid rgba(232, 84, 42, 0.2);
  border-radius: 12px;
  background: var(--brand-soft);
  color: var(--brand);
  font-size: 10.5px;
}

.active-clear {
  padding: 0 4px;
  border: 0;
  background: none;
  color: var(--muted);
  font-size: 10.5px;
}

/* ==================== 产品卡片 ==================== */
.list-wrap {
  padding: 0 var(--gutter);
}

.p-card {
  margin-bottom: 10px;
  padding: 12px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.p-body {
  display: flex;
  gap: 11px;
  align-items: stretch;
}

.p-media {
  position: relative;
  display: flex;
  flex: 0 0 96px;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  width: 96px;
  height: 96px;
  overflow: hidden;
  border-radius: var(--radius-sm);
  background: linear-gradient(160deg, #eef2f9, #e2e8f2);
}

.p-media.has-img {
  background: #f2f3f5;
}

.p-media-img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.p-media-flow {
  margin-top: 0;
  color: var(--navy);
  font-size: 19px;
  font-weight: 700;
  line-height: 22px;
  letter-spacing: -0.4px;
}

.p-media-label {
  margin-top: 1px;
  color: #8b94a5;
  font-size: 9px;
}

.p-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  min-height: 96px;
}

.p-top {
  display: flex;
  align-items: flex-start;
  gap: 6px;
}

.p-title {
  display: -webkit-box;
  flex: 1;
  margin: 0;
  overflow: hidden;
  color: var(--ink);
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.p-type {
  flex: 0 0 auto;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(123, 92, 255, 0.1);
  color: #6a4cf0;
  font-size: 9.5px;
  line-height: 15px;
}

.p-sub {
  margin: 2px 0 0;
  overflow: hidden;
  color: var(--muted);
  font-size: 11px;
  line-height: 16px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.p-specs {
  display: flex;
  margin-top: 10px;
  padding: 8px 0;
  border-radius: 9px;
  background: #f7f8fa;
}

.spec {
  display: flex;
  flex: 1;
  flex-direction: column;
  align-items: center;
  min-width: 0;
  border-right: 1px solid #eceff4;
}

.spec:last-child {
  border-right: 0;
}

.spec b {
  max-width: 100%;
  overflow: hidden;
  color: var(--ink);
  font-size: 12px;
  font-weight: 600;
  line-height: 16px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.spec--price b {
  color: var(--brand);
}

.spec span {
  margin-top: 1px;
  color: var(--muted);
  font-size: 9px;
  line-height: 13px;
}

.p-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 6px;
}

.p-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 8px;
  margin-top: 5px;
  color: var(--muted);
  font-size: 9.5px;
  line-height: 14px;
}

.p-foot {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 8px;
  margin-top: 8px;
}

.p-price {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 2px;
  min-width: 0;
}

.p-price-free {
  color: var(--brand);
  font-size: 14px;
  font-weight: 600;
  line-height: 22px;
}

.p-price-num {
  color: var(--brand);
  font-size: 18px;
  font-weight: 700;
  line-height: 22px;
  letter-spacing: -0.3px;
}

.p-price-unit {
  color: var(--muted);
  font-size: 9.5px;
}

.p-age-inline {
  margin-left: 6px;
  padding-left: 7px;
  border-left: 1px solid var(--line);
  color: var(--muted);
  font-size: 9.5px;
  line-height: 14px;
  white-space: nowrap;
}

.p-actions {
  display: flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 6px;
}

.p-share {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  padding: 0;
  border: 1px solid var(--line);
  border-radius: 50%;
  background: #f7f9ff;
  color: var(--blue);
}

.p-cta {
  flex: 0 0 auto;
  height: 30px;
  padding: 0 13px;
  border: 0;
  border-radius: 15px;
  background: linear-gradient(135deg, var(--brand), #f07a3c);
  color: #fff;
  font-size: 12px;
  font-weight: 600;
}

.list-loading {
  padding: 56px 0 40px;
  color: var(--muted);
  text-align: center;
}

.empty {
  padding: 52px 0 40px;
  color: var(--muted);
  text-align: center;
}

.empty p {
  margin: 10px 0 16px;
  font-size: 13px;
}

.empty-btn {
  height: 34px;
  padding: 0 20px;
  border: 1px solid var(--line);
  border-radius: 17px;
  background: var(--surface);
  color: var(--text);
  font-size: 12px;
}

/* ==================== 页脚 ==================== */
.site-foot {
  padding: 18px 24px calc(12px + env(safe-area-inset-bottom));
  text-align: center;
}

.site-foot p {
  margin: 0;
  color: var(--faint);
  font-size: 10.5px;
  line-height: 17px;
}

.foot-note {
  margin-top: 4px !important;
  color: #c4c9d2 !important;
  font-size: 9.5px !important;
}

.foot-icp {
  display: inline-block;
  margin-top: 6px;
  color: #c4c9d2;
  font-size: 9.5px;
  text-decoration: none;
}

/* ==================== 弹层 ==================== */
.region-body {
  display: flex;
  height: calc(100% - 105px);
}

.region-actions {
  display: flex;
  gap: 10px;
  padding: 6px 16px calc(10px + env(safe-area-inset-bottom));
  border-top: 1px solid var(--line);
}

.region-cancel,
.region-confirm {
  flex: 1;
  height: 40px;
  border: 0;
  border-radius: 20px;
  font-size: 14px;
  font-weight: 500;
}

.region-cancel {
  color: var(--text);
  background: #f2f3f5;
}

.region-confirm {
  color: #fff;
  background: var(--brand);
}

.region-col {
  flex: 1;
  overflow-y: auto;
  padding: 6px 0;
}

.region-col.cities {
  background: #fafbfc;
}

.region-row {
  display: block;
  width: 100%;
  padding: 12px 16px;
  border: 0;
  background: none;
  color: var(--text);
  font-size: 13px;
  text-align: left;
}

.region-row.active {
  background: var(--brand-soft);
  color: var(--brand);
  font-weight: 600;
}

.region-tip {
  padding: 24px 16px;
  color: var(--faint);
  font-size: 12px;
  text-align: center;
}

.filter-sheet {
  display: flex;
  flex-direction: column;
  max-height: 86vh;
}

.filter-body {
  flex: 1;
  overflow-y: auto;
  padding: 0 16px 8px;
}

.filter-group {
  padding: 10px 0;
  border-bottom: 1px solid var(--line);
}

.filter-group:last-child {
  border-bottom: 0;
}

.filter-group h3 {
  margin: 0 0 7px;
  color: var(--ink);
  font-size: 12px;
  font-weight: 600;
}

.filter-options {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.filter-sheet .h5-chip {
  height: 30px;
  padding: 0 11px;
  font-size: 12px;
}

.numeric-filters {
  display: flex;
  flex-direction: column;
  gap: 7px;
}

.numeric-row {
  display: flex;
  align-items: center;
  gap: 6px;
}

.numeric-label {
  flex: 0 0 30px;
  color: var(--text);
  font-size: 12px;
}

.range-input {
  width: 86px;
  height: 34px;
  padding: 0 9px;
  border: 1px solid var(--line);
  border-radius: 8px;
  outline: none;
  background: #f7f8fa;
  color: var(--ink);
  font-size: 16px;
  -moz-appearance: textfield;
}

.range-input::-webkit-outer-spin-button,
.range-input::-webkit-inner-spin-button {
  margin: 0;
  -webkit-appearance: none;
}

.range-input:focus {
  border-color: rgba(232, 84, 42, 0.4);
  background: #fff;
  box-shadow: 0 0 0 3px rgba(232, 84, 42, 0.06);
}

.range-input.is-single {
  width: 110px;
}

.range-input::placeholder {
  color: var(--faint);
  font-size: 12px;
}

.range-sep {
  color: var(--faint);
  font-size: 12px;
}

.range-unit {
  color: var(--muted);
  font-size: 11px;
}

.op-dot {
  display: inline-block;
  width: 6px;
  height: 6px;
  border-radius: 50%;
}

.filter-actions {
  display: flex;
  gap: 10px;
  padding: 8px 16px calc(10px + env(safe-area-inset-bottom));
  border-top: 1px solid var(--line);
}

.filter-reset,
.filter-apply {
  height: 42px;
  border-radius: 21px;
  font-size: 13.5px;
  font-weight: 600;
}

.filter-reset {
  flex: 0 0 96px;
  border: 1px solid var(--line);
  background: var(--surface);
  color: var(--text);
}

.filter-apply {
  flex: 1;
  border: 0;
  background: linear-gradient(135deg, var(--brand), #f07a3c);
  color: #fff;
}

.service-body {
  padding: 20px 24px calc(28px + env(safe-area-inset-bottom));
  text-align: center;
}

.service-qr {
  width: 168px;
  height: 168px;
  border-radius: 8px;
  object-fit: contain;
}

.service-placeholder {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  padding: 26px 0;
  color: var(--faint);
}

.service-placeholder p {
  margin: 0;
  font-size: 12px;
}

.service-contact {
  margin: 14px 0 4px;
  color: var(--ink);
  font-size: 15px;
  font-weight: 600;
}

.service-tip {
  margin: 0;
  color: var(--muted);
  font-size: 11px;
}

.share-sheet {
  display: flex;
  flex-direction: column;
  max-height: 92vh;
}

.share-poster-body {
  flex: 0 1 auto;
  max-height: calc(92vh - 53px);
  overflow-y: auto;
  padding: 14px 16px calc(14px + env(safe-area-inset-bottom));
  -webkit-overflow-scrolling: touch;
}

.share-loading {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  min-height: 320px;
  color: var(--muted);
  font-size: 12px;
  text-align: center;
}

.share-loading p {
  margin: 0 0 12px;
}
</style>
