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
    />

    <!-- ============ 头图 ============ -->
    <section class="hero" :style="{ background: heroBg }">
      <div class="hero-mask"></div>
      <div class="hero-body">
        <div class="hero-top">
          <span class="op-chip">{{ operatorName || '号卡' }}</span>
          <span v-if="p.location_desc" class="op-chip ghost">{{ p.location_desc }}归属</span>
          <span v-if="isBroadband" class="op-chip ghost">宽带</span>
          <span v-if="!p.need_idcard_photos" class="op-chip ghost">免三照</span>
        </div>

        <h1 class="hero-title">{{ p.title }}</h1>
        <p class="hero-sub">{{ p.subtitle }}</p>

        <div class="hero-price">
          <span class="hp-num">{{ monthlyText }}</span>
          <span class="hp-unit">/月</span>
          <span v-if="p.contract_period" class="hp-extra">合约 {{ p.contract_period }}</span>
        </div>

        <div class="hero-stats">
          <template v-if="isBroadband">
            <div class="hs-item">
              <b>{{ bandwidthText }}</b>
              <span>宽带速率</span>
            </div>
            <div class="hs-item">
              <b>{{ p.contract_period || '—' }}</b>
              <span>合约期</span>
            </div>
            <div class="hs-item">
              <b>{{ p.delivery_method || '上门安装' }}</b>
              <span>安装方式</span>
            </div>
            <div class="hs-item">
              <b>{{ soldText }}</b>
              <span>已办理</span>
            </div>
          </template>
          <template v-else>
            <div class="hs-item">
              <b>{{ flowText }}</b>
              <span>通用流量</span>
            </div>
            <div class="hs-item">
              <b>{{ directionalText }}</b>
              <span>定向流量</span>
            </div>
            <div class="hs-item">
              <b>{{ voiceText }}</b>
              <span>通话时长</span>
            </div>
            <div class="hs-item">
              <b>{{ soldText }}</b>
              <span>已办理</span>
            </div>
          </template>
        </div>
      </div>
    </section>

    <!-- ============ 卖点 ============ -->
    <section v-if="p.selling_points?.length" class="block">
      <div class="points">
        <span v-for="pt in p.selling_points" :key="pt" class="point">
          <van-icon name="passed" size="12" />{{ pt }}
        </span>
      </div>
    </section>

    <!-- ============ 办理条件 ============ -->
    <section class="block">
      <h2 class="block-title">办理条件</h2>
      <div class="cond-grid">
        <div class="cond">
          <van-icon name="friends-o" />
          <div>
            <span class="cond-label">年龄要求</span>
            <b class="cond-val">{{ ageText }}</b>
          </div>
        </div>
        <div class="cond">
          <van-icon name="location-o" />
          <div>
            <span class="cond-label">可发地区</span>
            <b class="cond-val">{{ regionText }}</b>
          </div>
        </div>
        <div class="cond">
          <van-icon name="logistics" />
          <div>
            <span class="cond-label">配送方式</span>
            <b class="cond-val">{{ p.delivery_method || '快递包邮' }}</b>
          </div>
        </div>
        <div class="cond">
          <van-icon name="idcard" />
          <div>
            <span class="cond-label">办理材料</span>
            <b class="cond-val">{{ materialText }}</b>
          </div>
        </div>
        <div class="cond">
          <van-icon name="shield-o" />
          <div>
            <span class="cond-label">下单验证</span>
            <b class="cond-val">{{ verifyText }}</b>
          </div>
        </div>
        <div v-if="!isBroadband" class="cond">
          <van-icon name="aim" />
          <div>
            <span class="cond-label">选号</span>
            <b class="cond-val">{{ p.need_select_number ? '支持在线选号' : '系统随机分配' }}</b>
          </div>
        </div>
        <div v-else class="cond">
          <van-icon name="setting-o" />
          <div>
            <span class="cond-label">安装方式</span>
            <b class="cond-val">{{ p.delivery_method || '上门安装' }}</b>
          </div>
        </div>
      </div>
    </section>

    <!-- ============ 办理流程 ============ -->
    <section class="block">
      <h2 class="block-title">办理流程</h2>
      <div class="flow">
        <div v-for="(s, i) in flowSteps" :key="s.title" class="flow-step">
          <div class="flow-idx">{{ i + 1 }}</div>
          <div class="flow-body">
            <b>{{ s.title }}</b>
            <span>{{ s.desc }}</span>
          </div>
        </div>
      </div>
    </section>

    <!-- ============ 资费与说明（折叠） ============ -->
    <section v-if="infoBlocks.length" class="block">
      <h2 class="block-title">资费与说明</h2>
      <van-collapse v-model="activeBlocks" :border="false" class="info-collapse">
        <van-collapse-item
          v-for="b in infoBlocks"
          :key="b.key"
          :name="b.key"
          :title="b.title"
        >
          <div class="rich-text" v-html="b.html" />
        </van-collapse-item>
      </van-collapse>
    </section>

    <!-- ============ 详情图文 ============ -->
    <section v-if="p.detail_content" class="block">
      <h2 class="block-title">产品详情</h2>
      <div class="rich-text detail-rich" v-html="p.detail_content" />
    </section>

    <div v-if="p.detail_images?.length" class="block img-block">
      <van-image
        v-for="(img, i) in p.detail_images"
        :key="i"
        :src="img"
        width="100%"
        fit="contain"
        class="detail-img"
      />
    </div>

    <!-- ============ 页脚声明 ============ -->
    <footer class="foot-note">
      <p>下单即代表已阅读并同意《办理须知》，请使用本人真实信息实名办理</p>
    </footer>

    <!-- ============ 底部操作栏 ============ -->
    <div class="bar">
      <button class="bar-icon" @click="showService = true">
        <van-icon name="service-o" size="19" />
        <span>客服</span>
      </button>
      <button class="bar-icon" @click="toQuery">
        <van-icon name="orders-o" size="19" />
        <span>查单</span>
      </button>
      <div class="bar-price">
        <template v-if="needsPay">
          <span class="bp-label">商品金额</span>
          <span class="bp-num">¥{{ Number(p.sale_price).toFixed(2) }}</span>
        </template>
        <template v-else>
          <span class="bp-free">免费申领</span>
          <span class="bp-label">月租 {{ monthlyText }}</span>
        </template>
      </div>
      <van-button type="danger" round class="bar-btn" @click="toOrder">立即办理</van-button>
    </div>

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
  <van-loading v-else class="page-loading" vertical>加载中</van-loading>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref, watch } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { showToast } from 'vant';
  import {
    getProductDetail, fetchSiteConfig, ProductDetail as Detail, SiteConfig,
    OPERATOR_COLOR, OPERATOR_LABEL,
  } from '../api';
  import { promoOf, withPromo } from '../utils/promo';

  const route = useRoute();
  const router = useRouter();
  const p = ref<Detail | null>(null);
  const cfg = ref<SiteConfig>({});
  /** 推广渠道标识（?c=），随跳转透传到下单页 */
  const promo = computed(() => promoOf(route.query));
  const showService = ref(false);

  /* ---------------------------------------------------------------- 展示字段
   * 这些 computed 是模板直接引用的。少了它们整棵组件树渲染会抛错，
   * 页面表现为纯白（#app 里只剩 <!---->），且没有任何 toast 提示，
   * 排查起来很像「路由没挂载」——所以集中放一起，改模板前先看这里。
   */

  /** 是否宽带产品（决定头图四宫格、办理条件、流程文案的分支） */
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

  /** 月租展示：有值就加个「¥」，空则用破折号 */
  const monthlyText = computed(() => {
    const fee = String(p.value?.monthly_fee ?? '').trim();
    if (!fee) return '—';
    return /^\d/.test(fee) ? `¥${fee}` : fee;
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
    return v || parseFromSubtitle(/定向\s*\d+\s*[GT]B?/i) || '—';
  });

  const voiceText = computed(() => {
    const v = String(p.value?.voice_minutes ?? '').trim();
    if (v) return /^\d/.test(v) ? `${v}分钟` : v;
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

  /** 已办理数：上万时缩写，避免头图四宫格被撑开 */
  const soldText = computed(() => {
    const n = Number(p.value?.sold_count ?? 0);
    if (!Number.isFinite(n) || n <= 0) return '0';
    return n >= 10000 ? `${(n / 10000).toFixed(1)}w` : String(n);
  });

  /* ---------------------------------------------------------------- 办理条件区
   * 模板里「办理条件 / 办理流程 / 资费说明 / 底部结算」用到的派生字段。
   * 漏定义会直接 TypeError（.length of undefined）→ 整页白屏且无提示，
   * 所以全部集中在 setup 里显式声明。
   */

  /** 需要哪些办理材料 */
  const materialText = computed(() => {
    const pv = p.value;
    if (!pv) return '—';
    const needId = Number(pv.need_idcard_photos ?? 0) === 1;
    if (isBroadband.value) return needId ? '身份证照片' : '身份证信息';
    return needId ? '身份证正反面' : '仅身份证号';
  });

  /** 下单验证方式 */
  const verifyText = computed(() => {
    const mode = Number(p.value?.verify_mode ?? 0);
    return { 0: '无需验证', 1: '短信验证', 2: '三要素核验', 3: '短信 + 三要素' }[mode] ?? '无需验证';
  });

  /** 办理流程（号卡/宽带文案不同） */
  const flowSteps = computed(() => {
    if (isBroadband.value) {
      return [
        { title: '提交申请', desc: '填写安装地址与实名信息' },
        { title: '审核派单', desc: '运营商审核后安排装机师傅' },
        { title: '上门安装', desc: '师傅联系预约时间并上门' },
        { title: '开通使用', desc: '安装完成即时开通宽带' },
      ];
    }
    return [
      { title: '提交申请', desc: '填写收货与实名信息' },
      { title: '运营商审核', desc: '一般 1-2 个工作日' },
      { title: '快递寄送', desc: '审核通过后顺丰/京东发出' },
      { title: '激活使用', desc: '收到后按说明自助激活' },
    ];
  });

  /** 资费与说明（有值才渲染，空则整块不显示） */
  const infoBlocks = computed(() => {
    const pv = p.value;
    if (!pv) return [];
    const list = [
      { key: 'activation', title: '激活说明', html: String(pv.activation_desc ?? '').trim() },
      { key: 'charge', title: '首充说明', html: String(pv.first_charge_desc ?? '').trim() },
      { key: 'delivery', title: '配送说明', html: String(pv.delivery_desc ?? '').trim() },
    ];
    // v-html 渲染，空内容会让折叠面板出现空条目，必须过滤
    return list.filter((b) => b.html !== '');
  });

  /** 折叠面板展开项：默认展开第一块（通常是激活说明） */
  const activeBlocks = ref<string[]>([]);
  // 数据到手后再决定默认展开项（computed 里不能赋值）
  watch(infoBlocks, (blocks) => {
    if (blocks.length && activeBlocks.value.length === 0) {
      activeBlocks.value = [blocks[0].key];
    }
  }, { immediate: true });

  /** 是否需要在 C 端支付（商品价格 > 0 才走支付页） */
  const needsPay = computed(() => Number(p.value?.sale_price ?? 0) > 0);

  const toQuery = () => router.push({ name: 'query', query: withPromo({}, promo.value) });

  const toOrder = () =>
    router.push({
      name: 'order',
      params: { id: (p.value as Detail).id },
      query: withPromo({}, promo.value),
    });

  onMounted(async () => {
    try {
      const res = await getProductDetail(route.params.id as string);
      p.value = res.data;
      if (p.value?.title) document.title = p.value.title;
    } catch (e: any) {
      showToast(e.message || '产品不存在或已下架');
      router.replace({ name: 'home' });
      return;
    }
    cfg.value = (await fetchSiteConfig(promo.value.user || undefined)) ?? {};
  });
</script>

<style scoped>
.detail { min-height: 100vh; background: #f4f5f7; padding-bottom: 74px; }
.nav-bar { background: transparent; }
:deep(.nav-bar .van-nav-bar__content) { background: #fff; }
:deep(.nav-bar .van-nav-bar__title) {
  max-width: 62%; font-size: 14px; font-weight: 600;
}

/* ---------- 头图 ---------- */
.hero { position: relative; overflow: hidden; color: #fff; }
.hero-mask {
  position: absolute; inset: 0;
  background: radial-gradient(120px 120px at 88% 12%, rgba(255, 255, 255, 0.18), transparent 70%);
}
.hero-body { position: relative; padding: 14px 16px 16px; }
.hero-top { display: flex; gap: 6px; }
.op-chip {
  padding: 1px 7px; border-radius: 3px;
  font-size: 10px; line-height: 16px;
  background: rgba(255, 255, 255, 0.92);
  color: #1d2b4a; font-weight: 600;
}
.op-chip.ghost {
  background: rgba(255, 255, 255, 0.18);
  color: #fff; font-weight: 400;
}
.hero-title {
  margin: 9px 0 0;
  font-size: 18px; font-weight: 700; line-height: 25px;
}
.hero-sub { margin: 4px 0 0; font-size: 12px; color: rgba(255, 255, 255, 0.82); }
.hero-price { display: flex; align-items: baseline; gap: 3px; margin-top: 10px; }
.hp-num { font-size: 27px; font-weight: 700; letter-spacing: -0.6px; }
.hp-unit { font-size: 12px; color: rgba(255, 255, 255, 0.78); }
.hp-extra {
  margin-left: 8px; padding: 1px 6px; border-radius: 3px;
  font-size: 10px; background: rgba(255, 255, 255, 0.16);
}

.hero-stats {
  display: flex;
  margin-top: 12px; padding: 9px 0;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.14);
}
.hs-item {
  flex: 1; display: flex; flex-direction: column; align-items: center;
  border-right: 1px solid rgba(255, 255, 255, 0.18);
}
.hs-item:last-child { border-right: 0; }
.hs-item b { font-size: 14px; font-weight: 700; }
.hs-item span { margin-top: 2px; font-size: 9.5px; color: rgba(255, 255, 255, 0.72); }

/* ---------- 区块 ---------- */
.block {
  margin: 10px 12px 0;
  padding: 13px 14px;
  border-radius: 12px;
  background: #fff;
}
.block-title {
  margin: 0 0 10px;
  font-size: 14px; font-weight: 600; color: #1a1a1a;
  display: flex; align-items: center; gap: 6px;
}
.block-title::before {
  content: '';
  width: 3px; height: 13px; border-radius: 2px;
  background: linear-gradient(180deg, #e8542a, #f0932b);
}

.points { display: flex; flex-wrap: wrap; gap: 6px; }
.point {
  display: inline-flex; align-items: center; gap: 3px;
  padding: 3px 8px; border-radius: 4px;
  font-size: 11px; color: #e8542a;
  background: rgba(232, 84, 42, 0.07);
}

/* ---------- 办理条件 ---------- */
.cond-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 8px; }
.cond { display: flex; align-items: flex-start; gap: 7px; color: #8b94a5; }
.cond > .van-icon { margin-top: 2px; font-size: 14px; }
.cond div { display: flex; flex-direction: column; min-width: 0; }
.cond-label { font-size: 10px; color: #969799; }
.cond-val {
  margin-top: 1px;
  font-size: 12px; font-weight: 500; color: #323233;
  overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}

/* ---------- 办理流程 ---------- */
.flow { position: relative; padding-left: 4px; }
.flow-step { display: flex; gap: 10px; padding-bottom: 12px; position: relative; }
.flow-step:last-child { padding-bottom: 0; }
.flow-step::before {
  content: '';
  position: absolute; left: 9px; top: 20px; bottom: 0;
  width: 1px; background: #eef0f3;
}
.flow-step:last-child::before { display: none; }
.flow-idx {
  flex: 0 0 18px; width: 18px; height: 18px; margin-top: 1px;
  border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  font-size: 10px; font-weight: 600;
  color: #fff; background: #c8cdd6;
}
.flow-step:first-child .flow-idx { background: #e8542a; }
.flow-body { display: flex; flex-direction: column; min-width: 0; }
.flow-body b { font-size: 12.5px; font-weight: 600; color: #1a1a1a; }
.flow-body span { margin-top: 2px; font-size: 11px; line-height: 16px; color: #969799; }

/* ---------- 折叠说明 ---------- */
.info-collapse { background: transparent; }
:deep(.info-collapse .van-collapse-item__title) { font-size: 13px; font-weight: 500; color: #1a1a1a; }
:deep(.info-collapse .van-collapse-item__content) { padding: 2px 0 4px; font-size: 12px; color: #646566; }
.rich-text { font-size: 12.5px; line-height: 1.75; color: #4b4f57; word-break: break-word; }
.rich-text :deep(img) { max-width: 100%; height: auto; border-radius: 6px; }
.rich-text :deep(p) { margin: 0 0 8px; }
.rich-text :deep(p:last-child) { margin-bottom: 0; }
.detail-rich { font-size: 13px; }

.img-block { padding: 0; overflow: hidden; background: transparent; }
.detail-img { display: block; border-radius: 10px; margin-bottom: 8px; }

/* ---------- 页脚 ---------- */
.foot-note { padding: 16px 24px 4px; text-align: center; }
.foot-note p { margin: 0; font-size: 10.5px; color: #b6bac2; line-height: 16px; }

/* ---------- 底部栏 ---------- */
.bar {
  position: fixed; left: 0; right: 0; bottom: 0; z-index: 30;
  display: flex; align-items: center; gap: 10px;
  padding: 8px 12px calc(8px + env(safe-area-inset-bottom));
  background: rgba(255, 255, 255, 0.97);
  box-shadow: 0 -1px 6px rgba(20, 32, 56, 0.07);
}
.bar-icon {
  flex: 0 0 auto;
  display: flex; flex-direction: column; align-items: center; gap: 1px;
  padding: 0 4px;
  border: 0; background: none;
  font-size: 9.5px; color: #646566;
}
.bar-price { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.bp-label { font-size: 10px; color: #969799; }
.bp-num { font-size: 17px; font-weight: 700; color: #e8542a; line-height: 21px; }
.bp-free { font-size: 13px; font-weight: 600; color: #12b76a; line-height: 19px; }
.bar-btn { flex: 0 0 132px; height: 40px; font-size: 14px; font-weight: 600; border: 0; }

/* ---------- 弹层 ---------- */.sheet-head {
  display: flex; align-items: center; justify-content: space-between;
  padding: 14px 16px; border-bottom: 1px solid #f2f3f5;
  font-size: 14px; font-weight: 600; color: #1a1a1a;
}
.service-body { padding: 20px 24px 28px; text-align: center; }
.service-qr { width: 168px; height: 168px; object-fit: contain; border-radius: 8px; }
.service-placeholder {
  display: flex; flex-direction: column; align-items: center; gap: 6px;
  padding: 26px 0; color: #c8c9cc;
}
.service-placeholder p { margin: 0; font-size: 12px; }
.service-contact { margin: 14px 0 0; font-size: 15px; font-weight: 600; color: #1a1a1a; }
.page-loading { padding: 100px 0; }
</style>
