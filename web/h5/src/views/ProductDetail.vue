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
  import { computed, onMounted, ref } from 'vue';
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
