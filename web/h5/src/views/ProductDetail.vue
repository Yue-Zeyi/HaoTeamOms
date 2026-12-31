<template>
  <div v-if="p" class="detail">
    <van-nav-bar
      :title="p.title"
      :left-arrow="showBack"
      :fixed="true"
      placeholder
      :border="false"
      class="nav-bar"
      @click-left="goBackOrShop(router)"
    >
      <template #right>
        <van-icon name="service-o" size="18" class="nav-service" @click="showService = true" />
      </template>
    </van-nav-bar>

    <!-- ============ 主图 + 商品概要 ============ -->
    <section class="pd-hero">
      <div
        class="pd-media"
        :class="{ 'has-cover': !!heroImage }"
        :style="{ background: heroImage ? '#f3f5f9' : heroBg }"
      >
        <img v-if="heroImage" :src="heroImage" :alt="p.title" class="pd-cover" decoding="async" fetchpriority="high" />
        <div v-else class="pd-cover-empty">
          <van-icon name="photo-o" size="38" />
          <span>主图整理中</span>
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

        <div v-if="!hasSpecs" class="pd-specs">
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

    <!-- ============ 套餐规格选择 ============ -->
    <section v-if="hasSpecs" class="pd-card pd-spec-card">
      <div class="pd-head">
        <h2>选择套餐</h2>
        <span>请选择一个规格后下单</span>
      </div>
      <div class="pd-spec-options">
        <button
          v-for="spec in p.specs"
          :key="spec.id"
          type="button"
          class="pd-spec-option"
          :class="{
            'is-active': selectedSpecId === spec.id,
            'is-disabled': Number(spec.status) !== 1,
          }"
          :disabled="Number(spec.status) !== 1"
          @click="selectSpec(spec)"
        >
          <span class="pso-main">
            <b>{{ spec.spec_name }}</b>
            <em v-if="spec.spec_desc">{{ spec.spec_desc }}</em>
          </span>
          <van-icon v-if="selectedSpecId === spec.id" name="checked" size="18" class="pso-check" />
        </button>
      </div>
      <p v-if="!activeSpecs.length" class="pd-spec-empty">该产品的套餐规格暂不可办理</p>
    </section>

    <!-- ============ 设备详情（仅保留商品详情正文） ============ -->
    <section v-if="isDevice && hasDetail" class="pd-card">
      <div class="pd-head">
        <h2>商品详情</h2>
      </div>
      <div class="pd-rich pd-detail-rich" v-html="detailHtml" />
    </section>

    <!-- 设备未配置详情图文时的兜底说明，避免详情页主体过空 -->
    <section v-if="isDevice && !hasDetail" class="pd-card">
      <div class="pd-head">
        <h2>商品说明</h2>
      </div>
      <p v-if="p.subtitle" class="pd-device-desc">{{ p.subtitle }}</p>
      <p class="pd-device-desc">
        发货方式：{{ view.deliveryText }}；支持运营商：{{ supportedOperatorsText || '—' }}。如需更多参数或售后说明，请联系店铺客服。
      </p>
    </section>

    <!-- ============ 商品详情 / 商品资料（无详情图文时直接展示商品资料） ============ -->
    <section v-if="!isDevice" class="pd-card pd-detail-card">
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

      <div v-if="hasDetail && activeDetailTab === 'detail'" class="pd-rich pd-detail-rich" v-html="detailHtml" />

      <div v-else>
        <div v-for="row in infoRows" :key="row.label" class="pd-info-row">
          <span class="pd-info-label">{{ row.label }}</span>
          <div v-if="row.html" class="pd-rich pd-info-value" v-html="row.value" />
          <div v-else class="pd-info-value pd-info-value--text">{{ row.value }}</div>
        </div>
      </div>
    </section>

    <!-- ============ 底部操作栏：全宽按钮，金额直接写在按钮上 ============ -->
    <div class="pd-bottom">
      <van-button
        v-if="isOffline || (hasSpecs && !selectedSpec)"
        block
        round
        disabled
        class="pd-cta is-offline"
      >
        {{ isOffline ? '该产品已停售' : '套餐规格暂不可办理' }}
      </van-button>
      <van-button v-else type="danger" block round class="pd-cta" @click="toOrder">
        {{ ctaText }}
      </van-button>
    </div>

    <!-- 进入详情页弹窗提示（产品级富文本，留空不显示） -->
    <van-popup
      v-model:show="showPopupNotice"
      position="center"
      round
      class="product-popup"
      :style="{ width: '86%', maxWidth: '520px', maxHeight: '72%' }"
    >
      <div class="product-popup-head">
        <b>温馨提示</b>
        <van-icon name="cross" size="16" @click="showPopupNotice = false" />
      </div>
      <div class="pd-rich product-popup-content" v-html="popupHtml" />
    </van-popup>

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
        <p class="service-contact is-copy" @click="copyServiceContact(cfg.site_contact)">{{ cfg.site_contact || '请在后台「系统设置 → 基础信息」配置客服方式' }}</p>
        <p v-if="cfg.site_service_qr || cfg.site_contact" class="service-tip">长按二维码识别，或点击联系方式复制</p>
      </div>
    </van-popup>

    <AiCardChat :current-product-id="p.id" :current-product-title="p.title" mode="detail" />
  </div>
  <div v-else-if="loadError" class="page-error">
    <van-icon name="warning-o" size="38" />
    <b>加载失败</b>
    <p>{{ loadError }}</p>
    <van-button size="small" round type="danger" @click="$router.go(0)">重新加载</van-button>
  </div>
  <van-loading v-else class="page-loading" vertical>加载中</van-loading>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { showToast } from 'vant';
  import {
    getProductDetail, fetchSiteConfig, ProductDetail as Detail, ProductSpec, SiteConfig,
    OPERATOR_COLOR, OPERATOR_LABEL,
  } from '../api';
  import ProductShareSheet from './components/ProductShareSheet.vue';
  import AiCardChat from '../components/AiCardChat.vue';
  import { promoOf, shopRoute, canShowBack, goBackOrShop, shopUrl, normalizeOrigin } from '../utils/promo';
  import { tagTone } from '../utils/tagTone';
  import { loadRegions, detailRegionDisplay, type RegionNode } from '../utils/region';
  import { buildProductView } from '../utils/productView';
  import { copyServiceContact } from '../utils/service';
  import { initWechatShare } from '../utils/wechatShare';
  import { buildRedirectUrl, openRedirectUrl } from '../utils/redirect';
  import { absoluteAsset, preloadImage, setPageSeo } from '../utils/seo';

  const route = useRoute();
  const router = useRouter();
  const showBack = canShowBack();
  const p = ref<Detail | null>(null);
  const loadError = ref('');
  const cfg = ref<SiteConfig>({});
  const regions = ref<RegionNode[]>([]);
  const view = computed(() => buildProductView(p.value, regions.value));

  /** 店铺与渠道上下文，随路由透传到下单页 */
  const promo = computed(() => promoOf(route.params));
  const showService = ref(false);
  const showProductShare = ref(false);
  const showPopupNotice = ref(false);
  const activeDetailTab = ref<'detail' | 'info'>('detail');
  const selectedSpecId = ref<number | null>(null);
  const specList = computed<ProductSpec[]>(() => p.value?.specs ?? []);
  const hasSpecs = computed(() => specList.value.length > 0);
  const activeSpecs = computed(() => specList.value.filter((s) => Number(s.status) === 1));
  const selectedSpec = computed(
    () => activeSpecs.value.find((s) => s.id === selectedSpecId.value) ?? null,
  );
  const selectSpec = (spec: ProductSpec) => {
    if (Number(spec.status) !== 1) return;
    selectedSpecId.value = spec.id;
  };
  const initSpecSelection = () => {
    const specs = activeSpecs.value;
    if (!specs.length) {
      selectedSpecId.value = null;
      return;
    }
    if (!specs.some((s) => s.id === selectedSpecId.value)) {
      selectedSpecId.value = specs[0]?.id ?? null;
    }
  };

  const popupHtml = computed(() => String(p.value?.popup_content ?? '').trim());
  const hasPopupContent = computed(() => {
    const html = popupHtml.value;
    if (!html) return false;
    const text = html.replace(/<[^>]*>/g, '').replace(/&nbsp;/gi, '').replace(/\s/g, '');
    return text !== '' || /<img\b/i.test(html);
  });

  /* ---------------------------------------------------------------- 展示字段
   * 这些 computed 是模板直接引用的。少了它们整棵组件树渲染会抛错，
   * 页面表现为纯白（#app 里只剩 <!---->），且没有任何 toast 提示，
   * 排查起来很像「路由没挂载」——所以集中放一起，改模板前先看这里。
   */

  /** 是否宽带产品（决定头图四宫格、规格与流程文案的分支） */
  const isBroadband = computed(() => view.value.isBroadband);
  const isDevice = computed(() => view.value.isDevice);
  const supportedOperatorsText = computed(() => view.value.supportedOperatorsText);
  /** 号码之家详情图里的页面底色（beijingtu / 中文「背景」），不是详情内容 */
  const isBackgroundImage = (url: string): boolean => {
    const raw = String(url ?? '').trim();
    if (!raw) return false;
    let decoded = raw;
    try {
      decoded = decodeURIComponent(raw);
    } catch {
      /* 保留原串，按原样判断 */
    }
    const path = decoded.split(/[?#]/)[0] ?? decoded;
    return /beijingtu/i.test(path) || path.includes('背景');
  };
  /** 商品详情首图之后的正文，宽带页用来把首图提到顶部做 hero */
  const rawDetailHtml = computed(() => String(p.value?.detail_content ?? '').trim());
  const leadingDetailImage = computed(() => {
    const match = rawDetailHtml.value.match(
      /^\s*(?:<p\b[^>]*>\s*<img\b[^>]*\bsrc\s*=\s*["']([^"']+)["'][^>]*>\s*<\/p\s*>|<img\b[^>]*\bsrc\s*=\s*["']([^"']+)["'][^>]*>)/i,
    );
    return String(match?.[1] || match?.[2] || '').trim();
  });
  /** 宽带且详情首图可用：用详情首图替代低分辨率封面做产品详情头图 */
  const detailHero = computed(() => {
    if (!isBroadband.value) return '';
    const src = leadingDetailImage.value;
    if (!src || isBackgroundImage(src)) return '';
    return src;
  });
  /** 详情页主图：宽带优选用详情首图，其余沿用商品主图 */
  const heroImage = computed(() => detailHero.value || p.value?.cover_img || '');

  /** 运营商中文名 */
  const operatorName = computed(() =>
    OPERATOR_LABEL[String(p.value?.operator ?? '')] ?? ''
  );

  /** 头图渐变：按运营商品牌色到深蓝 */
  const heroBg = computed(() => {
    if (isDevice.value) return 'linear-gradient(135deg, #324867 0%, #1d2b4a 100%)';
    const c = OPERATOR_COLOR[String(p.value?.operator ?? '')] ?? '#1d2b4a';
    return `linear-gradient(135deg, ${c} 0%, #1d2b4a 100%)`;
  });

  /** 字段文案全部来自 utils/productView，列表 / 详情 / 下单页共用 */
  const monthlyText = computed(() => view.value.monthlyText);
  const flowText = computed(() => view.value.flowText);
  const directionalText = computed(() => view.value.directionalText);
  const voiceText = computed(() => view.value.voiceText);
  const bandwidthText = computed(() => view.value.bandwidthText);

  /* ---------------------------------------------------------------- 展示派生字段
   * 模板里「概要 / 规格 / 详情与资费 / 底部结算」用到的派生字段。
   * 漏定义会直接 TypeError → 整页白屏且无提示，统一集中在 setup 显式声明。
   */

  const hasSpecValue = (v: unknown): boolean => {
    const s = String(v ?? '').trim();
    return s !== '' && s !== '—' && s !== '无' && s !== '0' && s !== '0G';
  };

  const ageText = computed(() => view.value.ageText);

  /** 概要规格条：月租 + 通用/定向/通话（宽带为速率/安装），空值按 0 兜底 */
  const specItems = computed(() => {
    const pv = p.value;
    if (!pv) return [] as Array<{ value: string; label: string; price?: boolean }>;

    if (isDevice.value) {
      return [
        { value: view.value.deliveryText, label: '发货方式' },
        { value: supportedOperatorsText.value || '—', label: '支持运营商' },
      ];
    }

    const monthly = monthlyText.value === '—' ? '¥0' : monthlyText.value;
    const items: Array<{ value: string; label: string; price?: boolean }> = [
      { value: monthly, label: view.value.priceLabel, price: true },
    ];

    if (isBroadband.value) {
      items.push({ value: hasSpecValue(bandwidthText.value) ? bandwidthText.value : '0M', label: '宽带速率' });
      if (Number(pv.is_converged ?? 0) === 1) {
        items.push({ value: hasSpecValue(flowText.value) ? flowText.value : '0G', label: '通用流量' });
        items.push({ value: hasSpecValue(directionalText.value) ? directionalText.value : '0G', label: '定向流量' });
        items.push({ value: hasSpecValue(voiceText.value) ? voiceText.value : '—', label: '通话' });
      } else {
        items.push({ value: view.value.deliveryText, label: '安装方式' });
      }
    } else {
      // C 端详情固定显示四项，无定向/无语音时用 0 值占位，保持视觉整齐
      items.push({ value: hasSpecValue(flowText.value) ? flowText.value : '0G', label: '通用流量' });
      items.push({ value: hasSpecValue(directionalText.value) ? directionalText.value : '0G', label: '定向流量' });
      items.push({ value: hasSpecValue(voiceText.value) ? voiceText.value : '—', label: '通话' });
    }
    return items;
  });

  /** 详情正文：移除已提到顶部的宽带首图，并兜底过滤号码之家背景图（beijingtu） */
  const detailHtml = computed(() => {
    let html = rawDetailHtml.value;
    if (!html) return '';
    if (detailHero.value) {
      html = html.replace(
        /^\s*(?:<p\b[^>]*>\s*<img\b[^>]*\bsrc\s*=\s*["'][^"']+["'][^>]*>\s*<\/p\s*>|<img\b[^>]*\bsrc\s*=\s*["'][^"']+["'][^>]*>)/i,
        '',
      );
    }
    return html.replace(
      /<p\b[^>]*>\s*<img\b[^>]*\bsrc\s*=\s*["']([^"']+)["'][^>]*>\s*<\/p\s*>|<img\b[^>]*\bsrc\s*=\s*["']([^"']+)["'][^>]*>/gi,
      (match, srcInParagraph: string, srcOnly: string) =>
        isBackgroundImage(srcInParagraph || srcOnly || '') ? '' : match,
    );
  });

  /** 商品详情图文是否有内容（有才显示「商品详情 / 商品资料」切换） */
  const hasDetail = computed(() => Boolean(detailHtml.value.trim()));

  /**
   * 商品资料：只展示已填写字段；空值 / 占位「—」不渲染。
   * 首充要求 / 激活说明可能是富文本，用 html 标记走 v-html。
   */
  const infoRows = computed(() => {
    const pv = p.value;
    if (!pv) return [] as Array<{ label: string; value: string; html?: boolean }>;

    const text = (v: unknown, fallback = '—'): string => {
      const s = String(v ?? '').trim();
      return s !== '' ? s : fallback;
    };

    /** 富文本先剥标签再判断是否为空，避免空白 <p></p> 占一行；纯图片内容也要保留 */
    const filterFilled = <T extends { value: string }>(rows: T[]): T[] =>
      rows.filter((row) => {
        const raw = String(row.value ?? '');
        const plain = raw
          .replace(/<[^>]*>/g, ' ')
          .replace(/&nbsp;|&#160;/gi, ' ')
          .trim();
        const hasMedia = /<(img|video|table|iframe)\b/i.test(raw);
        return hasMedia || (plain !== '' && plain !== '—');
      });

    // 配送范围：与后台详情图同一套规则（仅发某省 / 仅发 A、B / 禁发地区）
    const regionRow = detailRegionDisplay(pv.service_regions, regions.value);

    if (isDevice.value) {
      const rows = [
        { label: '产品名称', value: text(pv.title) },
        { label: '发货方式', value: view.value.deliveryText },
        { label: '支持运营商', value: supportedOperatorsText.value },
        regionRow,
      ];
      return filterFilled(rows);
    }

    const broadband = isBroadband.value;
    const extra = String(pv.broadband_extra ?? '').trim();
    const rows = [
      { label: '产品名称', value: text(pv.title) },
      { label: '办理年龄', value: broadband ? '' : view.value.ageText },
      { label: broadband ? '安装方式' : '配送方式', value: view.value.deliveryText },
      ...(broadband ? [
        { label: '上行速率', value: view.value.upRateText },
        { label: '安装费', value: view.value.installCostText },
      ] : []),
      { label: '归属地', value: view.value.locationText },
      { label: '合约期限', value: text(pv.contract_period, '') },
      ...(broadband && extra ? [{ label: '宽带说明', value: extra }] : []),
      { label: '首充要求', value: view.value.firstChargeHtml || '', html: true },
      { label: '激活说明', value: text(pv.activation_desc, ''), html: true },
      { label: broadband ? '安装说明' : '配送说明', value: String(pv.delivery_desc ?? '').trim(), html: true },
      regionRow,
    ];
    return filterFilled(rows as Array<{ label: string; value: string; html?: boolean }>);
  });

  /** 下架产品：仍可查看详情，但不展示底部下单按钮 */
  const isOffline = computed(() => Number(p.value?.status ?? 1) === 2);

  /** 支付金额与底部 CTA：付费显示需支付金额，免费显示「立即领取」 */
  const salePriceAmount = computed(() => Number(p.value?.sale_price ?? 0));
  const isFreeProduct = computed(() => salePriceAmount.value <= 0);
  const salePriceText = computed(() => {
    const price = salePriceAmount.value;
    const num = price.toFixed(2).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1');
    return `¥${num}`;
  });
  const redirectUrl = computed(() => {
    const specUrl = selectedSpec.value?.redirect_url;
    if (specUrl && String(specUrl).trim() !== '') return String(specUrl).trim();
    return String(p.value?.redirect_url ?? '').trim();
  });
  const isDirectRedirect = computed(() => Number(p.value?.service_mode) === 1);
  const ctaText = computed(() => {
    if (isDirectRedirect.value) return '立即办理';
    return isFreeProduct.value ? '立即领取' : `${salePriceText.value} 立即购买`;
  });

  const toQuery = () => router.push({ name: 'query' });
  const toOrder = () => {
    if (isOffline.value) {
      showToast('该产品已下架，暂时无法下单');
      return;
    }
    if (hasSpecs.value && !selectedSpec.value) {
      showToast('请选择套餐规格');
      return;
    }
    if (isDirectRedirect.value) {
      if (!openRedirectUrl(buildRedirectUrl(redirectUrl.value))) {
        showToast('跳转链接无效，请联系店铺客服');
      }
      return;
    }
    const target = shopRoute('order', { id: (p.value as Detail).id }, promo.value);
    const query = selectedSpec.value ? { spec_id: String(selectedSpec.value.id) } : {};
    router.push({ ...target, query });
  };

  /** 页面 SEO：标题 + 描述 + og + canonical + Product 结构化数据 */
  const applySeo = () => {
    const product = p.value;
    if (!product?.title) return;
    const title = [product.title, product.subtitle && product.subtitle !== product.title ? product.subtitle : '']
      .filter(Boolean)
      .join(' - ');
    // 描述只用资费副标题：卖点里可能有「仅限私域」等内部渠道限制，不适合出现在搜索结果
    const description = String(product.subtitle || '').trim() || title;
    const shop = promo.value.user;
    const siteOrigin = normalizeOrigin(cfg.value?.site_url);
    // 渠道链接与店铺链接内容相同，canonical 统一指向不带 /c/ 的店铺链接
    const canonical = shop
      ? `${siteOrigin}/site/s/${shop}/product/${product.id}`
      : `${siteOrigin}${location.pathname}`;
    const image = absoluteAsset(detailHero.value || product.cover_img, cfg.value?.site_url);
    const siteName = String(cfg.value?.site_name || '');
    const salePrice = Number(product.sale_price ?? 0);
    const price = salePrice > 0 ? salePrice : Number(product.monthly_fee ?? 0) || 0;

    const productLd: Record<string, any> = {
      '@type': 'Product',
      name: product.title,
      description,
      sku: String(product.id),
      url: canonical,
      offers: {
        '@type': 'Offer',
        price: price.toFixed(2),
        priceCurrency: 'CNY',
        availability: 'https://schema.org/InStock',
        url: canonical,
      },
    };
    if (image) productLd.image = [image];

    const graph: Record<string, any>[] = [productLd];
    if (shop) {
      graph.push({
        '@type': 'BreadcrumbList',
        itemListElement: [
          {
            '@type': 'ListItem',
            position: 1,
            name: siteName || '店铺首页',
            item: `${siteOrigin}/site/s/${shop}`,
          },
          { '@type': 'ListItem', position: 2, name: product.title, item: canonical },
        ],
      });
    }

    const noIndex = isOffline.value || Number(p.value?.hide_in_shop) === 1;
    setPageSeo({
      title,
      description,
      image,
      url: canonical,
      type: 'product',
      siteName,
      noindex: noIndex,
      jsonLd: noIndex ? null : { '@context': 'https://schema.org', '@graph': graph },
    });
    preloadImage(image);
  };

  onMounted(async () => {
    // 站点配置与商品/区划互不依赖，并行请求
    const configPromise = fetchSiteConfig(promo.value.user || undefined);
    try {
      const [res, regionList] = await Promise.all([
        getProductDetail(route.params.id as string),
        loadRegions(),
      ]);
      regions.value = regionList;
      p.value = res.data;
      initSpecSelection();
      applySeo();
      // 有详情图文时默认展示详情，切到资料由用户主动点
      activeDetailTab.value = 'detail';
      showPopupNotice.value = hasPopupContent.value;
    } catch (e: any) {
      loadError.value = e.message || '产品不存在';
      // 删除/无效商品：软 404 页面，禁止收录
      setPageSeo({ title: '加载失败', noindex: true });
      return;
    }
    cfg.value = (await configPromise) ?? {};
    applySeo();
    const product = p.value;
    if (product) {
      void initWechatShare({
        title: product.title || cfg.value.wechat_share?.title || '',
        desc: product.subtitle
          || (product.selling_points ?? []).slice(0, 2).join(' · ')
          || cfg.value.wechat_share?.desc
          || '',
        link: shopUrl('detail', promo.value, product.id, cfg.value.site_url),
        imgUrl: detailHero.value || product.cover_img
          || cfg.value.wechat_share?.image
          || cfg.value.site_logo
          || '/storage/brand/logo.png',
      }, cfg.value.wechat_share?.enabled);
    }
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

.pd-cover-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
  color: rgba(255, 255, 255, 0.75);
  font-size: 12px;
}

.pd-detail-empty {
  padding-top: 0;
}

.pd-empty-hint {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
  padding: 34px 0;
  color: var(--muted);
  font-size: 12px;
  text-align: center;
}

.pd-empty-hint p {
  margin: 0;
}

.pd-cover {
  display: block;
  width: 100%;
  height: auto;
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

/* ---------- 套餐规格 ---------- */
.pd-spec-card {
  padding-bottom: 14px;
}

.pd-spec-options {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.pd-spec-option {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  width: 100%;
  min-height: 54px;
  padding: 10px 12px;
  border: 1.5px solid var(--line);
  border-radius: 10px;
  background: #fff;
  color: var(--ink);
  text-align: left;
}

.pd-spec-option.is-active {
  border-color: var(--brand);
  background: #fff8f5;
}

.pd-spec-option.is-disabled {
  opacity: 0.45;
}

.pso-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 3px;
  min-width: 0;
}

.pso-main b {
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
}

.pso-main em {
  color: var(--muted);
  font-size: 11.5px;
  font-style: normal;
  line-height: 17px;
}

.pso-check {
  flex: 0 0 auto;
  color: var(--brand);
}

.pd-spec-empty {
  margin: 10px 0 0;
  color: var(--muted);
  font-size: 12px;
}

/* ---------- 内容卡片 ---------- */
.pd-card {
  margin: 12px 14px 0;
  padding: 16px;
  border-radius: 14px;
  background: var(--surface);
  box-shadow: var(--shadow);
}

/* 详情 / 资料卡片：两个 Tab 共用同一套紧凑内边距 */
.pd-detail-card {
  padding: 10px;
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
  margin-bottom: 8px;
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
  white-space: pre-line;
}

.pd-device-desc {
  margin: 0;
  color: var(--text);
  font-size: 12px;
  line-height: 1.85;
  word-break: break-word;
}

.pd-device-desc + .pd-device-desc {
  margin-top: 8px;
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
  margin: 0;
}

/* 图片单独成段时不额外留白，避免多图之间出现空白 */
.pd-rich :deep(p:has(> img:only-child)) {
  margin: 0;
  line-height: 0;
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

/* ---------- 底部唯一 CTA ---------- */
.pd-bottom {
  position: fixed;
  right: 0;
  bottom: 0;
  left: 0;
  z-index: 30;
  display: flex;
  align-items: center;
  padding: 9px 14px calc(9px + env(safe-area-inset-bottom));
  background: rgba(255, 255, 255, 0.97);
  box-shadow: 0 -4px 18px rgba(21, 33, 56, 0.06);
  backdrop-filter: blur(12px);
}

.pd-cta {
  flex: 1;
  width: 100%;
  height: 46px;
  border: 0;
  font-size: 15px;
  font-weight: 600;
  letter-spacing: 0.5px;
}

/* 下架商品：置灰按钮，不允许点击 */
.pd-cta.is-offline,
.pd-cta.is-offline[disabled] {
  color: #fff;
  background: #c8c9cc;
  opacity: 1;
}

/* ---------- 弹层 ---------- */
.product-popup {
  overflow: hidden;
}

.product-popup-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16px 18px;
  border-bottom: 1px solid var(--line);
  color: var(--ink);
  font-size: 15px;
  font-weight: 600;
}

.product-popup-content {
  max-height: calc(72vh - 53px);
  padding: 16px 18px calc(18px + env(safe-area-inset-bottom));
  overflow-y: auto;
  -webkit-overflow-scrolling: touch;
}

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
