<template>
  <div class="service-page">
    <van-nav-bar
      title="服务"
      :left-arrow="showBack"
      :fixed="true"
      placeholder
      :border="false"
      @click-left="goBackOrShop(router)"
    />

    <section class="svc-hero">
      <span class="svc-hero-glow g1"></span>
      <span class="svc-hero-glow g2"></span>
      <div class="svc-hero-mark">
        <van-icon name="service-o" size="24" />
      </div>
      <div class="svc-hero-copy">
        <h1>联系客服</h1>
        <p>办理遇到问题，可先看常见问题，或直接联系店铺客服</p>
      </div>
    </section>

    <!-- 在线客服 -->
    <section class="svc-card">
      <div class="svc-card-head">
        <h2>在线客服</h2>
        <span>扫码或复制联系方式</span>
      </div>
      <div class="svc-contact">
        <div class="svc-qr-wrap">
          <img
            v-if="cfg.site_service_qr"
            :src="cfg.site_service_qr"
            class="svc-qr"
            alt="客服二维码"
            @click="previewQr"
          />
          <div v-else class="svc-qr-empty">
            <van-icon name="service-o" size="36" />
            <span>暂未配置客服二维码</span>
          </div>
        </div>
        <div class="svc-contact-main">
          <span class="svc-contact-label">客服联系方式</span>
          <button
            v-if="cfg.site_contact"
            type="button"
            class="svc-contact-value"
            @click="copyServiceContact(cfg.site_contact)"
          >{{ cfg.site_contact }}</button>
          <span v-else class="svc-contact-empty">请通过店铺页面联系客服</span>
          <p class="svc-contact-tip">
            {{ cfg.site_service_qr ? '长按二维码识别，或点击联系方式复制' : '点击上方按钮复制联系方式' }}
          </p>
          <van-button
            v-if="cfg.site_contact"
            size="small"
            round
            type="primary"
            class="svc-copy-btn"
            @click="copyServiceContact(cfg.site_contact)"
          >
            <template #icon><van-icon name="copy-o" /></template>
            复制联系方式
          </van-button>
        </div>
      </div>

      <p class="svc-contact-note">
        <van-icon name="info-o" size="12" />
        <span>联系客服请提供下单信息或者截图，方便快速处理。</span>
      </p>

      <div class="svc-quick-actions">
        <button type="button" class="svc-quick-item" @click="openShare">
          <span class="qa-icon is-green"><van-icon name="share-o" size="18" /></span>
          <span class="qa-copy">
            <b>分享店铺</b>
            <em>生成店铺海报</em>
          </span>
          <van-icon name="arrow" size="11" />
        </button>
        <button type="button" class="svc-quick-item" @click="showNotice = true">
          <span class="qa-icon is-orange"><van-icon name="description" size="18" /></span>
          <span class="qa-copy">
            <b>办理须知</b>
            <em>下单前注意事项</em>
          </span>
          <van-icon name="arrow" size="11" />
        </button>
      </div>
    </section>

    <!-- 常见问题 -->
    <section class="svc-card">
      <div class="svc-card-head">
        <h2>常见问题</h2>
        <span>点击查看解答</span>
      </div>
      <van-collapse v-model="openFaq" accordion :border="false" class="faq-collapse">
        <van-collapse-item
          v-for="(item, idx) in faqs"
          :key="idx"
          :name="String(idx)"
          :title="item.q"
        >
          <p class="faq-answer">{{ item.a }}</p>
        </van-collapse-item>
      </van-collapse>
    </section>

    <div class="svc-footer-tip">
      <van-icon name="info-o" size="13" />
      还有其他问题？返回顶部查看客服二维码或复制联系方式
    </div>

    <StoreBottomNav active="service" />

    <!-- 分享店铺海报 -->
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

    <NoticePopup v-model:show="showNotice" :notice="cfg.h5_notice" />
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue';
  import { useRouter } from 'vue-router';
  import { showImagePreview, showToast } from 'vant';
  import { fetchSiteConfig, getShareConfig, ShareConfig, SiteConfig } from '../api';
  import { copyServiceContact } from '../utils/service';
  import { canShowBack, goBackOrShop, normalizeOrigin, savedShopNav, shopUrl } from '../utils/promo';
  import { setPageSeo } from '../utils/seo';
  import SharePoster from './components/SharePoster.vue';
  import NoticePopup from './components/NoticePopup.vue';
  import StoreBottomNav from '../components/StoreBottomNav.vue';

  const router = useRouter();
  const showBack = canShowBack();
  const cfg = ref<SiteConfig>({ ...(window.__SITE_CONFIG__ ?? {}) });
  const openFaq = ref('');
  const showNotice = ref(false);
  const showShare = ref(false);
  const shareCfg = ref<ShareConfig | null>(null);
  const shareCfgLoading = ref(false);

  const faqs = [
    {
      q: '订单提交后多久能查到进度？',
      a: '提交成功后可在「订单查询」输入下单手机号查看进度。运营商审核和发货需要时间，请以订单详情页的最新状态为准。',
    },
    {
      q: '为什么订单审核失败？',
      a: '常见原因包括年龄不符合、收货地区不在办理范围、同一身份证重复办理、信息填写错误等。请先查看订单详情里的异常原因，核对后可重新下单或联系客服。',
    },
    {
      q: '支付成功后多久发货？',
      a: '支付成功后订单会提交运营商审核，审核通过后按商品说明发货或安排安装；具体进度以订单查询页面和物流信息为准。',
    },
    {
      q: '怎么查询物流和激活状态？',
      a: '在「订单查询」中打开对应订单，可查看物流轨迹、发货状态、激活状态和充值状态。',
    },
    {
      q: '号卡怎么激活和首充？',
      a: '不同套餐的激活和首充规则不同，请以商品详情、办理须知和订单页面提示为准。部分号卡需按规定完成首充后才能正常使用。',
    },
    {
      q: '宽带多久上门安装？',
      a: '宽带订单提交后由运营商审核派单，安装人员会电话联系预约时间，请保持手机畅通；具体时间以运营商安排为准。',
    },
    {
      q: '订单可以修改或取消吗？',
      a: '订单提交后部分信息可能无法直接修改，请尽快联系客服协助处理；符合条件时可在订单详情申请退款，退款结果以审核为准。',
    },
    {
      q: '照片传错了 / 提示补传照片怎么办？',
      a: '如订单提示待补传照片或证件不合格，请按页面要求重新上传清晰完整的照片；也可联系客服获取专属补传链接，不要将身份证照片发给陌生渠道。',
    },
    {
      q: '为什么页面提示无法办理或下单失败？',
      a: '请先检查手机号、身份证号、收货地址是否正确，以及收货地是否在商品可办理区域内；如仍有问题，请把错误提示截图发给客服。',
    },
  ];

  const siteBase = computed(() => normalizeOrigin(cfg.value.site_url));
  const storePosterBase = computed(() => {
    const promo = savedShopNav();
    return shopUrl('home', promo, undefined, cfg.value.site_url);
  });

  const posterUrl = (url: string): string => {
    if (!url) return '';
    if (/^https?:\/\//i.test(url)) return url;
    return url.startsWith('/') ? `${siteBase.value}${url}` : `${siteBase.value}/${url}`;
  };

  const previewQr = () => {
    if (!cfg.value.site_service_qr) return;
    showImagePreview({ images: [cfg.value.site_service_qr], closeable: true });
  };

  const ensureShareCfg = async (): Promise<ShareConfig | null> => {
    if (shareCfg.value) return shareCfg.value;
    if (shareCfgLoading.value) return null;
    shareCfgLoading.value = true;
    try {
      shareCfg.value = await getShareConfig(savedShopNav().user || undefined);
      return shareCfg.value;
    } catch (e: any) {
      showToast(e?.message || '海报配置加载失败');
      return null;
    } finally {
      shareCfgLoading.value = false;
    }
  };

  const openShare = () => {
    showShare.value = true;
    void ensureShareCfg();
  };

  onMounted(async () => {
    setPageSeo({ title: '服务', noindex: true });
    try {
      const res = await fetchSiteConfig(savedShopNav().user || undefined);
      if (res) cfg.value = { ...cfg.value, ...res };
    } catch {
      /* 配置加载失败不影响基础展示 */
    }
  });
</script>

<style scoped>
  .service-page {
    min-height: 100vh;
    padding-bottom: calc(84px + env(safe-area-inset-bottom));
    background: var(--bg);
  }

  /* ---------- 顶部 ---------- */
  .svc-hero {
    position: relative;
    display: flex;
    align-items: center;
    gap: 12px;
    margin: 12px 14px 0;
    padding: 16px;
    overflow: hidden;
    border-radius: 16px;
    color: #fff;
    background: linear-gradient(135deg, #2456c7 0%, #2f74f0 58%, #5b9bff 100%);
    box-shadow: 0 8px 20px rgba(36, 86, 199, 0.18);
  }

  .svc-hero-glow {
    position: absolute;
    border-radius: 50%;
    background: rgba(255, 255, 255, 0.1);
    pointer-events: none;
  }

  .g1 {
    top: -60px;
    right: -35px;
    width: 150px;
    height: 150px;
  }

  .g2 {
    right: 70px;
    bottom: -65px;
    width: 100px;
    height: 100px;
    background: rgba(255, 214, 120, 0.15);
  }

  .svc-hero-mark {
    position: relative;
    z-index: 1;
    display: flex;
    flex: 0 0 44px;
    align-items: center;
    justify-content: center;
    width: 44px;
    height: 44px;
    border: 1px solid rgba(255, 255, 255, 0.25);
    border-radius: 13px;
    background: rgba(255, 255, 255, 0.18);
    color: #fff;
  }

  .svc-hero-copy {
    position: relative;
    z-index: 1;
    min-width: 0;
  }

  .svc-hero-copy h1 {
    margin: 0;
    color: #fff;
    font-size: 18px;
    font-weight: 700;
    line-height: 24px;
  }

  .svc-hero-copy p {
    margin: 3px 0 0;
    color: rgba(255, 255, 255, 0.8);
    font-size: 11px;
    line-height: 16px;
  }

  /* ---------- 卡片 ---------- */
  .svc-card {
    margin: 12px 14px 0;
    padding: 14px 16px;
    border-radius: 14px;
    background: var(--surface);
    box-shadow: var(--shadow);
  }

  .svc-card-head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 12px;
  }

  .svc-card-head h2 {
    display: flex;
    align-items: center;
    gap: 7px;
    margin: 0;
    color: var(--ink);
    font-size: 15px;
    font-weight: 600;
    line-height: 21px;
  }

  .svc-card-head h2::before {
    content: '';
    width: 3px;
    height: 14px;
    border-radius: 2px;
    background: linear-gradient(180deg, var(--brand), #f6a15f);
  }

  .svc-card-head span {
    color: var(--faint);
    font-size: 10px;
    white-space: nowrap;
  }

  /* ---------- 在线客服 ---------- */
  .svc-contact {
    display: flex;
    align-items: center;
    gap: 14px;
  }

  .svc-qr-wrap {
    flex: 0 0 116px;
    width: 116px;
    height: 116px;
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: 12px;
    background: #f8fafc;
  }

  .svc-qr {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
  }

  .svc-qr-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 6px;
    height: 100%;
    padding: 8px;
    color: var(--faint);
    font-size: 10px;
    text-align: center;
  }

  .svc-contact-main {
    flex: 1;
    min-width: 0;
  }

  .svc-contact-label {
    display: block;
    color: var(--muted);
    font-size: 10.5px;
    line-height: 16px;
  }

  .svc-contact-value,
  .svc-contact-empty {
    display: block;
    max-width: 100%;
    margin: 3px 0 0;
    padding: 0;
    border: 0;
    background: none;
    color: var(--ink);
    font-size: 14px;
    font-weight: 600;
    line-height: 21px;
    text-align: left;
    word-break: break-all;
  }

  .svc-contact-value {
    color: var(--brand);
  }

  .svc-contact-tip {
    margin: 5px 0 8px;
    color: var(--muted);
    font-size: 10.5px;
    line-height: 15px;
  }

  .svc-copy-btn {
    height: 30px;
    padding: 0 12px;
    font-size: 11.5px;
  }

  .svc-quick-actions {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 9px;
    margin-top: 13px;
    padding-top: 12px;
    border-top: 1px solid var(--line);
  }

  .svc-quick-item {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    padding: 9px 10px;
    border: 1px solid var(--line);
    border-radius: 10px;
    background: #fafbfc;
    color: var(--text);
    text-align: left;
  }

  .qa-icon {
    display: flex;
    flex: 0 0 32px;
    align-items: center;
    justify-content: center;
    width: 32px;
    height: 32px;
    border-radius: 9px;
  }

  .qa-icon.is-green { background: #e8fbf1; color: #12a765; }
  .qa-icon.is-orange { background: #fff2e8; color: #f08020; }

  .qa-copy {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 1px;
    min-width: 0;
  }

  .qa-copy b {
    color: var(--ink);
    font-size: 12px;
    font-weight: 600;
    line-height: 17px;
  }

  .qa-copy em {
    color: var(--muted);
    font-size: 9.5px;
    font-style: normal;
    line-height: 14px;
    white-space: nowrap;
  }

  .svc-quick-item > .van-icon {
    flex: 0 0 auto;
    color: var(--faint);
  }

  .svc-contact-note {
    display: flex;
    align-items: flex-start;
    gap: 5px;
    margin: 12px 0 0;
    color: var(--muted);
    font-size: 10.5px;
    line-height: 16px;
  }

  .svc-contact-note .van-icon {
    flex: 0 0 auto;
    margin-top: 1px;
    color: var(--blue);
  }

  /* ---------- 常见问题 ---------- */
  .faq-collapse {
    background: transparent;
  }

  .faq-collapse :deep(.van-collapse-item) {
    position: relative;
    border-bottom: 1px solid #edf0f4;
  }

  .faq-collapse :deep(.van-collapse-item:last-child) {
    border-bottom: 0;
  }

  /* 去掉 Vant 展开时标题底部自带的生硬横线，统一用条目底部细分隔线 */
  .faq-collapse :deep(.van-collapse-item__title) {
    padding: 13px 0;
    color: var(--ink);
    font-size: 12.5px;
    font-weight: 500;
    line-height: 19px;
  }

  .faq-collapse :deep(.van-collapse-item__title::after) {
    display: none !important;
  }

  .faq-collapse :deep(.van-collapse-item__title--expanded) {
    padding-bottom: 8px;
  }

  .faq-collapse :deep(.van-collapse-item__title--expanded .van-cell__right-icon) {
    color: var(--brand);
  }

  .faq-collapse :deep(.van-collapse-item__content) {
    padding: 0 0 13px;
    background: transparent;
    color: var(--muted);
    font-size: 11.5px;
    line-height: 18px;
  }

  .faq-answer {
    margin: 0;
    padding: 9px 11px;
    border-radius: 8px;
    background: #f7f8fa;
    color: #667085;
    line-height: 19px;
  }

  .svc-footer-tip {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    padding: 16px 18px 0;
    color: var(--faint);
    font-size: 10.5px;
    line-height: 16px;
    text-align: center;
  }

  /* ---------- 分享店铺 ---------- */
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
