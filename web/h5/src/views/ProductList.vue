<template>
  <div class="store">
    <!-- ============ 品牌头图 ============ -->
    <header class="hero">
      <div class="hero-deco d1"></div>
      <div class="hero-deco d2"></div>
      <div class="hero-top">
        <div class="brand">
          <van-image v-if="cfg.site_logo" :src="cfg.site_logo" class="brand-logo" fit="contain" />
          <div v-else class="brand-badge">{{ (cfg.site_name || '号').slice(0, 1) }}</div>
          <div class="brand-text">
            <div class="brand-name">{{ cfg.site_name || 'HaoTeamMini' }}</div>
            <div class="brand-slogan">
              <template v-if="cfg.shop_owner_name">{{ cfg.shop_owner_name }} 的店铺 · </template>
              {{ cfg.h5_slogan || '正规运营商号卡 · 官方直发 · 全程售后' }}
            </div>
          </div>
        </div>
        <div class="hero-count">
          <b>{{ cfg.product_count ?? 0 }}</b>
          <span>款在售</span>
        </div>
      </div>

      <div class="trust-row">
        <span class="trust-item"><van-icon name="passed" />官方正品</span>
        <span class="trust-item"><van-icon name="shield-o" />实名合规</span>
        <span class="trust-item"><van-icon name="logistics" />快递包邮</span>
        <span class="trust-item"><van-icon name="service-o" />一对一售后</span>
      </div>
    </header>

    <!-- ============ 服务入口 ============ -->
    <nav class="quick-nav">
      <button v-for="it in quickNav" :key="it.key" class="quick-item" @click="onQuick(it.key)">
        <span class="quick-icon" :style="{ background: it.bg }">
          <van-icon :name="it.icon" :color="it.fg" size="20" />
        </span>
        <span class="quick-label">{{ it.label }}</span>
      </button>
    </nav>

    <van-notice-bar
      v-if="cfg.h5_notice"
      class="notice"
      :text="cfg.h5_notice"
      left-icon="volume-o"
      color="#9a5b00"
      background="#fff8e6"
      :scrollable="false"
    />

    <!-- ============ 地区 + 运营商 + 排序（吸顶） ============ -->
    <div class="filter-sticky">
      <div class="region-line">
        <button class="region-pill" @click="openRegion">
          <van-icon name="location-o" size="13" />
          <span>{{ regionLabel }}</span>
          <van-icon name="arrow-down" size="10" />
        </button>
        <span class="region-hint">{{ region ? '仅显示可发往该地区的产品' : '筛选可发地区' }}</span>
        <button v-if="region" class="region-clear" @click="clearRegion">全国</button>
      </div>

      <!-- 产品类型：号卡 / 宽带（一级切换） -->
      <div class="type-tabs">
        <button
          v-for="t in typeTabs"
          :key="t.code"
          class="type-tab"
          :class="{ active: productType === t.code }"
          @click="switchType(t.code)"
        >
          <van-icon :name="t.icon" size="13" />
          {{ t.name }}
          <span v-if="typeCounts[t.code]" class="type-count">{{ typeCounts[t.code] }}</span>
        </button>
      </div>

      <div class="op-tabs">
        <button
          v-for="t in operatorTabs"
          :key="t.code"
          class="op-tab"
          :class="{ active: operator === t.code }"
          @click="switchOperator(t.code)"
        >
          <span v-if="t.code" class="op-dot" :style="{ background: t.color }" />
          {{ t.name }}
        </button>
      </div>

      <div class="sort-line">
        <button
          v-for="s in sortTabs"
          :key="s.code"
          class="sort-tab"
          :class="{ active: sort === s.code }"
          @click="switchSort(s.code)"
        >
          {{ s.name }}
        </button>
        <div class="sort-search" @click="showSearch = true">
          <van-icon name="search" size="14" />
        </div>
      </div>

      <div class="feature-line">
        <button
          v-for="f in featureChips"
          :key="f.code"
          class="feature-chip"
          :class="{ active: feature === f.code }"
          @click="switchFeature(f.code)"
        >
          {{ f.name }}
        </button>
      </div>
    </div>

    <!-- ============ 商品列表 ============ -->
    <div class="list-wrap">
      <van-list
        v-model:loading="loading"
        :finished="finished"
        :finished-text="list.length ? '— 已经到底了 —' : ''"
        :immediate-check="false"
        @load="onLoad"
      >
        <article
          v-for="p in list"
          :key="p.id"
          class="p-card"
          @click="goDetail(p.id)"
        >
          <!-- 图像 / 数据块 -->
          <div class="p-media" :class="{ 'has-img': !!p.cover_img }">
            <img v-if="p.cover_img" :src="p.cover_img" :alt="p.title" class="p-media-img" />
            <template v-else>
              <div class="p-media-top" :style="{ background: colorOf(p.operator) }">
                {{ operatorName(p.operator) || '号卡' }}
              </div>
              <div class="p-media-flow">{{ isBroadband(p) ? bandwidthOf(p) : flowOf(p) }}</div>
              <div class="p-media-flow-label">{{ isBroadband(p) ? '宽带速率' : '通用流量' }}</div>
              <div class="p-media-price">{{ monthlyOf(p) }}</div>
            </template>
            <span v-if="!p.need_idcard_photos" class="p-media-badge">免三照</span>
          </div>

          <!-- 主体 -->
          <div class="p-main">
            <h3 class="p-title">{{ p.title }}</h3>
            <p class="p-sub">{{ p.subtitle || '—' }}</p>

            <div class="p-tags">
              <span v-if="isBroadband(p)" class="tag tag-purple">宽带</span>
              <span v-if="p.location_desc" class="tag tag-blue">{{ p.location_desc }}归属</span>
              <span v-if="p.need_select_number" class="tag">可选号</span>
              <span v-if="!p.need_idcard_photos" class="tag">无需照片</span>
              <span v-if="p.verify_mode === 0" class="tag">免核验</span>
              <span v-for="pt in (p.selling_points || []).slice(0, 2)" :key="pt" class="tag tag-orange">
                {{ pt }}
              </span>
            </div>

            <div v-if="isBroadband(p)" class="p-specs">
              <div class="spec">
                <b>{{ bandwidthOf(p) }}</b>
                <span>宽带速率</span>
              </div>
              <div class="spec">
                <b>{{ p.contract_period || '—' }}</b>
                <span>合约期</span>
              </div>
              <div class="spec">
                <b>{{ p.delivery_method || '上门安装' }}</b>
                <span>安装方式</span>
              </div>
            </div>
            <div v-else class="p-specs">
              <div class="spec">
                <b>{{ flowOf(p) }}</b>
                <span>通用流量</span>
              </div>
              <div class="spec">
                <b>{{ directionalOf(p) }}</b>
                <span>定向流量</span>
              </div>
              <div class="spec">
                <b>{{ voiceOf(p) }}</b>
                <span>通话时长</span>
              </div>
            </div>

            <div class="p-meta">
              <span v-if="ageOf(p)" class="meta-item"><van-icon name="friends-o" />{{ ageOf(p) }}</span>
              <span v-if="p.contract_period" class="meta-item"><van-icon name="clock-o" />{{ p.contract_period }}</span>
              <span v-if="p.delivery_method" class="meta-item"><van-icon name="logistics" />{{ p.delivery_method }}</span>
            </div>

            <div class="p-foot">
              <div class="p-price">
                <span class="p-price-num">{{ monthlyOf(p) }}</span>
                <span class="p-price-unit">/月</span>
                <span v-if="p.sale_price > 0" class="p-sale">售价 ¥{{ p.sale_price.toFixed(2) }}</span>
                <span v-else class="p-sale free">免费申领</span>
              </div>
              <button class="p-cta" @click.stop="goDetail(p.id)">立即办理</button>
            </div>
          </div>
        </article>
      </van-list>

      <div v-if="finished && !list.length" class="empty">
        <van-icon name="search" size="34" />
        <p>没有符合条件的产品</p>
        <button class="empty-btn" @click="resetAll">清空筛选</button>
      </div>
    </div>

    <footer class="site-foot">
      <p v-if="cfg.h5_footer">{{ cfg.h5_footer }}</p>
      <p class="foot-note">本平台仅办理正规运营商号卡，严禁转售 · 请本人实名办理</p>
      <!-- ICP 备案号：点击跳工信部备案系统（未配置则不显示） -->
      <a
        v-if="cfg.site_icp"
        class="foot-icp"
        href="https://beian.miit.gov.cn/"
        target="_blank"
        rel="noopener noreferrer"
      >{{ cfg.site_icp }}</a>
    </footer>

    <!-- ============ 地区选择 ============ -->
    <van-popup v-model:show="showRegion" position="bottom" round :style="{ height: '66%' }">
      <div class="sheet-head">
        <span>选择收货地区</span>
        <van-icon name="cross" size="16" @click="showRegion = false" />
      </div>
      <div class="region-body">
        <div class="region-col">
          <button class="region-row" :class="{ active: !draftProvince }" @click="pickProvince('', '')">
            全国
          </button>
          <button
            v-for="pv in regions"
            :key="pv.name"
            class="region-row"
            :class="{ active: draftProvince === pv.name }"
            @click="pickProvince(pv.name, '')"
          >
            {{ pv.name }}
          </button>
        </div>
        <div class="region-col cities">
          <button
            v-if="draftProvince"
            class="region-row"
            :class="{ active: !draftCity }"
            @click="pickProvince(draftProvince, '')"
          >
            全省
          </button>
          <button
            v-for="ct in draftCities"
            :key="ct"
            class="region-row"
            :class="{ active: draftCity === ct }"
            @click="pickProvince(draftProvince, ct)"
          >
            {{ ct }}
          </button>
          <div v-if="!draftProvince" class="region-tip">先选择省份</div>
        </div>
      </div>
    </van-popup>

    <!-- ============ 搜索 ============ -->
    <van-popup v-model:show="showSearch" position="top" :style="{ padding: '12px 16px' }">
      <van-search
        v-model="keyword"
        placeholder="搜索产品名称 / 资费"
        show-action
        autofocus
        @search="applySearch"
        @cancel="showSearch = false"
      >
        <template #action>
          <span class="search-btn" @click="applySearch">搜索</span>
        </template>
      </van-search>
    </van-popup>

    <!-- ============ 客服 ============ -->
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
        <p class="service-tip">长按二维码识别，或复制联系方式添加</p>
      </div>
    </van-popup>

    <!-- ============ 分享店铺（客户转发用，不带推广参数）============ -->
    <van-popup v-model:show="showShare" position="bottom" round>
      <div class="sheet-head">
        <span>分享店铺</span>
        <van-icon name="cross" size="16" @click="showShare = false" />
      </div>
      <div class="share-body">
        <p class="share-tip">把店铺发给好友，一起挑好卡</p>
        <div class="share-link">{{ shareUrl }}</div>
        <van-button type="danger" block round @click="copyLink">复制链接</van-button>
      </div>
    </van-popup>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { showToast } from 'vant';
  import { fetchSiteConfig, getProductList, ProductCard, SiteConfig, OPERATOR_LIST } from '../api';
  import { promoOf, withPromo, linkWithPromo } from '../utils/promo';

  const router = useRouter();
  const route = useRoute();

  /** 当前推广渠道标识（?c=xxx），实时归因，不做缓存 */
  const promo = computed(() => promoOf(route.query));

  /* ---------------- 站点配置 ---------------- */
  const cfg = ref<SiteConfig>({});

  /* ---------------- 筛选状态 ---------------- */
  /** 产品类型：sim 号卡 / broadband 宽带（空=全部） */
  const productType = ref('');
  const typeCounts = ref<Record<string, number>>({});
  const typeTabs = [
    { code: '', name: '全部', icon: 'apps-o' },
    { code: 'sim', name: '号卡', icon: 'phone-o' },
    { code: 'broadband', name: '宽带', icon: 'wap-home-o' },
  ];
  const operator = ref('');
  const sort = ref('default');
  const feature = ref('');
  const keyword = ref('');
  const region = ref<{ province: string; city: string } | null>(null);

  const operatorTabs = [{ code: '', name: '全部', color: '' }, ...OPERATOR_LIST];
  const sortTabs = [
    { code: 'default', name: '综合' },
    { code: 'new', name: '最新' },
    { code: 'price', name: '月租' },
    { code: 'data', name: '流量' },
  ];
  const featureChips = [
    { code: '', name: '全部' },
    { code: 'free', name: '免费申领' },
    { code: 'no_photo', name: '免三照' },
    { code: 'select_number', name: '可选号' },
    { code: 'no_verify', name: '免核验' },
  ];

  const quickNav = [
    { key: 'order', label: '订单查询', icon: 'orders-o', bg: '#e8f1ff', fg: '#2b5cff' },
    { key: 'guide', label: '办理须知', icon: 'description', bg: '#fff2e8', fg: '#ff7d1a' },
    { key: 'service', label: '在线客服', icon: 'chat-o', bg: '#e8fbf1', fg: '#12b76a' },
    { key: 'share', label: '分享店铺', icon: 'share-o', bg: '#f1ecff', fg: '#7b5cff' },
  ];

  /* ---------------- 列表 ---------------- */
  const list = ref<ProductCard[]>([]);
  const page = ref(0);
  const loading = ref(false);
  const finished = ref(false);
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
        feature: feature.value || undefined,
        keyword: keyword.value.trim() || undefined,
        province: region.value?.province || undefined,
        city: region.value?.city || undefined,
      });
      if (token !== reqId) return; // 已被新的筛选条件取代
      if (res.data.typeCounts) typeCounts.value = res.data.typeCounts;
      page.value = next;
      list.value = next === 1 ? res.data.list : [...list.value, ...res.data.list];
      finished.value = list.value.length >= (res.data.total ?? 0) || res.data.list.length === 0;
    } catch (e: any) {
      if (token === reqId) {
        finished.value = true;
        if (next === 1) showToast(e.message || '加载失败');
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

  const switchType = (code: string) => {
    if (productType.value === code) return;
    productType.value = code;
    operator.value = '';   // 切类型时重置运营商（宽带的运营商维度意义不同）
    reload();
  };

  const switchOperator = (code: string) => {
    if (operator.value === code) return;
    operator.value = code;
    reload();
  };
  const switchSort = (code: string) => {
    if (sort.value === code) return;
    sort.value = code;
    reload();
  };
  const switchFeature = (code: string) => {
    if (feature.value === code) return;
    feature.value = code;
    reload();
  };
  const applySearch = () => {
    showSearch.value = false;
    reload();
  };
  const resetAll = () => {
    productType.value = '';
    operator.value = '';
    sort.value = 'default';
    feature.value = '';
    keyword.value = '';
    region.value = null;
    persistRegion();
    reload();
  };

  /* ---------------- 地区 ---------------- */
  const showRegion = ref(false);

  /**
   * 省市区数据：与后台、下单页共用 public/storage/regions.json
   * （scripts/gen-regions.mjs 生成，统一 6 位码）
   */
  type RCity = { code: string; name: string; short?: string; children?: any[] };
  type RProvince = { code: string; name: string; short?: string; children: RCity[] };
  const regions = ref<RProvince[]>([]);

  const draftProvince = ref('');
  const draftCity = ref('');

  const draftCities = computed(() => {
    if (!draftProvince.value) return [];
    const pv = regions.value.find((p) => p.name === draftProvince.value);
    if (!pv) return [];
    // 直辖市的市级是「市辖区」，对用户没意义，展示成省名
    return (pv.children ?? []).map((c) => (c.name === '市辖区' ? pv.name : c.name));
  });

  const regionLabel = computed(() => {
    if (!region.value) return '全国';
    return region.value.city || region.value.province;
  });

  const openRegion = () => {
    draftProvince.value = region.value?.province ?? '';
    draftCity.value = region.value?.city ?? '';
    showRegion.value = true;
  };

  const pickProvince = (province: string, city: string) => {
    draftProvince.value = province;
    draftCity.value = city;
    region.value = province ? { province, city } : null;
    persistRegion();
    showRegion.value = false;
    reload();
  };

  const clearRegion = () => {
    region.value = null;
    persistRegion();
    reload();
  };

  const persistRegion = () => {
    try {
      localStorage.setItem('h5-region', JSON.stringify(region.value));
    } catch {
      /* 隐私模式忽略 */
    }
  };

  /* ---------------- 展示辅助 ---------------- */
  const operatorName = (op: string | null) => OPERATOR_LIST.find((o) => o.code === op)?.name ?? '';
  const colorOf = (op: string | null) => OPERATOR_LIST.find((o) => o.code === op)?.color ?? '#3d5177';

  /** 通用流量：优先结构化字段，缺失时取资费摘要中的流量串（真实文案，不编造） */
  const isBroadband = (p: ProductCard) => p.product_type === 'broadband';

  /** 宽带速率：从标题/资费摘要里取「1000M」「500M」等 */
  const bandwidthOf = (p: ProductCard) => {
    const m = /(\d+)\s*M(?![a-zA-Z]*B)/i.exec(`${p.title || ''} ${p.subtitle || ''}`);
    return m ? `${m[1]}M` : '—';
  };

  const flowOf = (p: ProductCard) => {
    if (p.data_general) return p.data_general;
    const m = /(\d+(?:\.\d+)?)\s*G/i.exec(p.subtitle || p.title || '');
    return m ? `${m[1]}G` : '—';
  };
  const directionalOf = (p: ProductCard) => p.data_directional || '—';
  const voiceOf = (p: ProductCard) => {
    if (p.voice_minutes) return p.voice_minutes;
    const m = /(\d+)\s*分钟/.exec(p.subtitle || '');
    return m ? m[1] : '—';
  };
  const monthlyOf = (p: ProductCard) => {
    if (p.monthly_fee !== null && p.monthly_fee !== undefined && p.monthly_fee !== '') {
      const n = Number(p.monthly_fee);
      return `¥${Number.isInteger(n) ? n : n.toFixed(2)}`;
    }
    const m = /(\d+(?:\.\d+)?)\s*元/.exec(p.subtitle || p.title || '');
    return m ? `¥${m[1]}` : '¥—';
  };
  const ageOf = (p: ProductCard) => {
    if (p.age_min && p.age_max) return `${p.age_min}-${p.age_max}周岁`;
    if (p.age_min) return `${p.age_min}周岁起`;
    if (p.age_max) return `${p.age_max}周岁内`;
    return '';
  };

  /* ---------------- 交互 ---------------- */
  const showSearch = ref(false);
  const showService = ref(false);
  const showShare = ref(false);

  const shareUrl = computed(() => {
    const base = `${location.origin}/site/`;
    return linkWithPromo(base, promo.value);
  });

  const onQuick = (key: string) => {
    if (key === 'order') router.push({ name: 'query', query: withPromo({}, promo.value) });
    else if (key === 'guide') router.push({ name: 'guide', query: withPromo({}, promo.value) });
    else if (key === 'service') showService.value = true;
    else showShare.value = true;
  };

  const goDetail = (id: number) =>
    router.push({ name: 'detail', params: { id }, query: withPromo({}, promo.value) });

  const copyLink = async () => {
    try {
      await navigator.clipboard.writeText(shareUrl.value);
      showToast('链接已复制');
      showShare.value = false;
    } catch {
      showToast('复制失败，请手动选择链接');
    }
  };

  onMounted(async () => {
    // 区划数据：与后台、下单页同一份 regions.json
    fetch('/storage/regions.json')
      .then((r) => (r.ok ? r.json() : []))
      .then((d) => { regions.value = d; })
      .catch(() => { regions.value = []; });

    try {
      const saved = localStorage.getItem('h5-region');
      if (saved) {
        const r = JSON.parse(saved);
        if (r?.province) region.value = { province: r.province, city: r.city || '' };
      }
    } catch {
      /* 忽略损坏缓存 */
    }

    const c = (await fetchSiteConfig(promo.value.user || undefined)) ?? {};
    cfg.value = c;
    if (c.site_name) document.title = String(c.site_name);

    loading.value = true;
    onLoad();
  });
</script>

<style scoped>
/* ---------- 全局容器 ---------- */
.store {
  min-height: 100vh;
  background: #f4f5f7;
  padding-bottom: 24px;
}

/* ---------- 品牌头图 ---------- */
.hero {
  position: relative;
  overflow: hidden;
  padding: 18px 16px 14px;
  background: linear-gradient(135deg, #1d2b4a 0%, #2f4a78 58%, #3d5f95 100%);
  color: #fff;
}
.hero-deco {
  position: absolute;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.07);
}
.hero-deco.d1 { width: 180px; height: 180px; right: -60px; top: -80px; }
.hero-deco.d2 { width: 110px; height: 110px; right: 40px; bottom: -70px; background: rgba(255, 255, 255, 0.05); }

.hero-top {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}
.brand { display: flex; align-items: center; gap: 10px; min-width: 0; }
.brand-logo { width: 42px; height: 42px; border-radius: 10px; background: rgba(255, 255, 255, 0.12); }
.brand-badge {
  width: 42px; height: 42px; border-radius: 10px;
  display: flex; align-items: center; justify-content: center;
  font-size: 21px; font-weight: 700;
  background: rgba(255, 255, 255, 0.16);
}
.brand-name { font-size: 17px; font-weight: 700; letter-spacing: 0.3px; }
.brand-slogan { margin-top: 3px; font-size: 11px; color: rgba(255, 255, 255, 0.72); }

.hero-count {
  flex: 0 0 auto; text-align: center;
  padding: 4px 10px; border-radius: 8px;
  background: rgba(255, 255, 255, 0.12);
}
.hero-count b { display: block; font-size: 17px; line-height: 20px; }
.hero-count span { font-size: 10px; color: rgba(255, 255, 255, 0.72); }

.trust-row {
  position: relative;
  display: flex; flex-wrap: wrap; gap: 12px;
  margin-top: 14px;
}
.trust-item {
  display: inline-flex; align-items: center; gap: 3px;
  font-size: 11px; color: rgba(255, 255, 255, 0.82);
}

/* ---------- 服务入口 ---------- */
.quick-nav {
  display: grid; grid-template-columns: repeat(4, 1fr);
  background: #fff;
  padding: 12px 4px 10px;
}
.quick-item {
  display: flex; flex-direction: column; align-items: center; gap: 6px;
  background: none; border: 0; padding: 0; font: inherit;
}
.quick-icon {
  width: 40px; height: 40px; border-radius: 12px;
  display: flex; align-items: center; justify-content: center;
}
.quick-label { font-size: 12px; color: #323233; }

.notice { margin: 8px 12px 0; border-radius: 8px; font-size: 12px; }

/* ---------- 筛选吸顶 ---------- */
.filter-sticky {
  position: sticky; top: 0; z-index: 20;
  margin-top: 8px;
  background: #f4f5f7;
  padding-bottom: 2px;
}
.region-line {
  display: flex; align-items: center; gap: 8px;
  padding: 0 12px 8px;
}
.region-pill {
  display: inline-flex; align-items: center; gap: 4px;
  height: 28px; padding: 0 10px;
  border: 0; border-radius: 14px;
  background: #fff;
  font-size: 12px; color: #1d2b4a; font-weight: 500;
}
.region-hint { flex: 1; font-size: 11px; color: #969799; text-align: right; }
.region-clear {
  border: 0; background: none; padding: 0 2px;
  font-size: 11px; color: #2b5cff;
}

/* 产品类型一级切换（号卡 / 宽带） */
.type-tabs {
  display: flex;
  gap: 8px;
  padding: 0 12px 8px;
}
.type-tab {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  height: 34px;
  padding: 0 14px;
  color: #646566;
  font-size: 13px;
  background: #fff;
  border: 1px solid transparent;
  border-radius: 9px;
}
.type-tab.active {
  color: #fff;
  font-weight: 600;
  background: linear-gradient(135deg, #1d2b4a, #35507f);
}
.type-count {
  padding: 0 4px;
  font-size: 10px;
  line-height: 14px;
  border-radius: 7px;
  background: rgba(0, 0, 0, 0.06);
}
.type-tab.active .type-count { background: rgba(255, 255, 255, 0.2); }

.op-tabs {
  display: flex; gap: 4px;
  padding: 0 12px 6px;
  overflow-x: auto;
  scrollbar-width: none;
}
.op-tabs::-webkit-scrollbar { display: none; }
.op-tab {
  flex: 0 0 auto;
  display: inline-flex; align-items: center; gap: 4px;
  height: 32px; padding: 0 12px;
  border: 0; border-radius: 8px;
  background: transparent;
  font-size: 13px; color: #646566;
  transition: all 0.15s;
}
.op-tab.active {
  background: #fff;
  color: #1d2b4a;
  font-weight: 600;
  box-shadow: 0 1px 4px rgba(29, 43, 74, 0.08);
}
.op-dot { width: 6px; height: 6px; border-radius: 50%; }

.sort-line {
  display: flex; align-items: center; gap: 14px;
  padding: 4px 12px 1px;
}
.sort-tab {
  border: 0; background: none; padding: 4px 0;
  font-size: 12px; color: #969799;
}
.sort-tab.active { color: #1d2b4a; font-weight: 600; }
.sort-search {
  margin-left: auto;
  width: 26px; height: 26px; border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  background: #fff; color: #646566;
}

.feature-line {
  display: flex; gap: 6px; overflow-x: auto;
  padding: 8px 12px 6px;
  scrollbar-width: none;
}
.feature-line::-webkit-scrollbar { display: none; }
.feature-chip {
  flex: 0 0 auto;
  height: 26px; padding: 0 11px;
  border: 1px solid transparent; border-radius: 13px;
  background: #fff;
  font-size: 11.5px; color: #646566;
}
.feature-chip.active {
  color: #2b5cff;
  border-color: rgba(43, 92, 255, 0.42);
  background: rgba(43, 92, 255, 0.07);
  font-weight: 500;
}

/* ---------- 商品卡 ---------- */
.list-wrap { padding: 0 12px; }

.p-card {
  display: flex; gap: 10px;
  margin-bottom: 10px;
  padding: 12px 12px 10px;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 1px 3px rgba(20, 32, 56, 0.05);
}

.p-media {
  position: relative;
  flex: 0 0 92px;
  width: 92px; height: 128px;
  border-radius: 10px;
  overflow: hidden;
  background: linear-gradient(160deg, #eef2f9, #e3e9f4);
  display: flex; flex-direction: column;
  align-items: center; justify-content: center;
}
.p-media.has-img { background: #f2f3f5; }
.p-media-img { width: 100%; height: 100%; object-fit: cover; display: block; }
.p-media-top {
  position: absolute; top: 0; left: 0; right: 0;
  height: 20px; line-height: 20px;
  font-size: 10px; letter-spacing: 1px;
  color: #fff; text-align: center;
}
.p-media-flow {
  margin-top: 10px;
  font-size: 21px; font-weight: 700; color: #1d2b4a;
  letter-spacing: -0.4px;
}
.p-media-flow-label { font-size: 9px; color: #8b94a5; }
.p-media-price {
  margin-top: 6px;
  font-size: 13px; font-weight: 600; color: #e8542a;
}
.p-media-badge {
  position: absolute; bottom: 0; left: 0; right: 0;
  height: 17px; line-height: 17px;
  font-size: 9.5px; text-align: center;
  color: #fff; background: rgba(18, 183, 106, 0.9);
}

.p-main { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.p-title {
  margin: 0;
  font-size: 13.5px; font-weight: 600; line-height: 19px;
  color: #1a1a1a;
  display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;
  overflow: hidden;
}
.p-sub {
  margin: 3px 0 0;
  font-size: 11px; color: #969799; line-height: 15px;
  overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.p-tags { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 5px; }
.tag {
  padding: 1px 5px; border-radius: 3px;
  font-size: 9.5px; line-height: 14px;
  color: #646566; background: #f2f3f5;
}
.tag-blue { color: #2b5cff; background: rgba(43, 92, 255, 0.09); }
.tag-orange { color: #e8542a; background: rgba(232, 84, 42, 0.09); }
.tag-purple { color: #7b5cff; background: rgba(123, 92, 255, 0.1); }

.p-specs {
  display: flex;
  margin-top: 7px;
  padding: 6px 0;
  border-top: 1px solid #f2f3f5;
  border-bottom: 1px solid #f2f3f5;
}
.spec {
  flex: 1;
  display: flex; flex-direction: column; align-items: center;
  border-right: 1px solid #f2f3f5;
}
.spec:last-child { border-right: 0; }
.spec b { font-size: 12.5px; font-weight: 600; color: #1a1a1a; }
.spec span { margin-top: 1px; font-size: 9.5px; color: #969799; }

.p-meta {
  display: flex; flex-wrap: wrap; gap: 8px;
  margin-top: 6px;
  font-size: 10px; color: #8b94a5;
}
.meta-item { display: inline-flex; align-items: center; gap: 2px; }

.p-foot {
  display: flex; align-items: flex-end; justify-content: space-between;
  margin-top: auto; padding-top: 7px;
}
.p-price { display: flex; align-items: baseline; gap: 2px; flex-wrap: wrap; }
.p-price-num { font-size: 18px; font-weight: 700; color: #e8542a; letter-spacing: -0.3px; }
.p-price-unit { font-size: 10px; color: #969799; }
.p-sale {
  margin-left: 5px; padding: 1px 5px;
  font-size: 9.5px; color: #646566;
  background: #f7f8fa; border-radius: 3px;
}
.p-sale.free { color: #12b76a; background: rgba(18, 183, 106, 0.1); }
.p-cta {
  flex: 0 0 auto;
  height: 28px; padding: 0 13px;
  border: 0; border-radius: 14px;
  background: linear-gradient(135deg, #e8542a, #f07a3c);
  font-size: 12px; font-weight: 500; color: #fff;
}

.empty {
  padding: 56px 0 40px; text-align: center; color: #969799;
}
.empty p { margin: 10px 0 16px; font-size: 13px; }
.empty-btn {
  height: 32px; padding: 0 20px;
  border: 1px solid #dcdee0; border-radius: 16px;
  background: #fff; font-size: 12px; color: #646566;
}

/* ---------- 页脚 ---------- */
.site-foot { padding: 18px 24px 8px; text-align: center; }
.site-foot p { margin: 0; font-size: 11px; color: #b6bac2; line-height: 17px; }
.foot-note { margin-top: 4px !important; font-size: 10px; color: #c8c9cc; }
.foot-icp {
  display: inline-block; margin-top: 6px;
  font-size: 10px; color: #c8c9cc; text-decoration: none;
}

/* ---------- 弹层 ---------- */
.sheet-head {
  display: flex; align-items: center; justify-content: space-between;
  padding: 14px 16px; border-bottom: 1px solid #f2f3f5;
  font-size: 14px; font-weight: 600; color: #1a1a1a;
}
.region-body { display: flex; height: calc(100% - 49px); }
.region-col { flex: 1; overflow-y: auto; padding: 6px 0; }
.region-col.cities { background: #fafbfc; }
.region-row {
  display: block; width: 100%;
  padding: 11px 16px;
  border: 0; background: none;
  text-align: left; font-size: 13px; color: #323233;
}
.region-row.active { color: #2b5cff; font-weight: 600; background: rgba(43, 92, 255, 0.06); }
.region-tip { padding: 24px 16px; font-size: 12px; color: #b6bac2; text-align: center; }

.search-btn { font-size: 13px; color: #2b5cff; }

.service-body { padding: 20px 24px 28px; text-align: center; }
.service-qr { width: 168px; height: 168px; object-fit: contain; border-radius: 8px; }
.service-placeholder {
  display: flex; flex-direction: column; align-items: center; gap: 6px;
  padding: 26px 0; color: #c8c9cc;
}
.service-placeholder p { margin: 0; font-size: 12px; }
.service-contact { margin: 14px 0 4px; font-size: 15px; font-weight: 600; color: #1a1a1a; }
.service-tip { margin: 0; font-size: 11px; color: #969799; }

.share-body { padding: 18px 20px 26px; }

.share-tip { margin: 0 0 10px; font-size: 12px; color: #969799; }
.share-link {
  padding: 10px 12px; margin-bottom: 14px;
  border-radius: 8px; background: #f7f8fa;
  font-size: 11.5px; color: #646566;
  word-break: break-all;
}
</style>
