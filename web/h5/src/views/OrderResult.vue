<template>
  <div class="result">
    <van-nav-bar title="提交结果" :left-arrow="showBack" :fixed="true" placeholder :border="false" @click-left="$router.push(homeRoute())" />

    <section class="hero" :class="{ 'is-alert': alertState }">
      <div class="hero-icon">
        <van-icon :name="heroIcon" size="34" />
      </div>
      <h1 class="hero-title">{{ heroTitle }}</h1>
      <p class="hero-sub">{{ heroSub }}</p>

      <div class="hero-no">
        <span class="no-label">订单号</span>
        <span class="no-value">{{ orderNo }}</span>
        <button type="button" class="no-copy" @click="copyNo">复制</button>
      </div>
    </section>

    <section v-if="missingAuth" class="next-card auth-card">
      <h2 class="next-title">验证后查看订单详情</h2>
      <p class="auth-text">为了保护订单信息，请使用下单手机号完成验证后查看进度。</p>
      <van-button type="danger" round block @click="$router.push({ name: 'query' })">去验证手机号</van-button>
    </section>

    <section v-else-if="orderLoadError" class="next-card auth-card">
      <h2 class="next-title">订单状态查询失败</h2>
      <p class="auth-text">{{ orderLoadError }}</p>
      <van-button type="danger" round block @click="$router.go(0)">重新加载</van-button>
    </section>

    <section v-if="showNext" class="next-card">
      <h2 class="next-title">接下来</h2>
      <div class="next-list">
        <div v-for="(s, i) in nextSteps" :key="s.title" class="next-item">
          <span class="next-idx">{{ i + 1 }}</span>
          <div>
            <b>{{ s.title }}</b>
            <p>{{ s.desc }}</p>
          </div>
        </div>
      </div>
    </section>

    <section v-if="detail?.order" class="info-card">
      <h2 class="next-title">订单信息</h2>
      <div class="info-row">
        <span>办理产品</span>
        <b>{{ detail.order.product_title }}</b>
      </div>
      <div v-if="detail.order.spec_name" class="info-row">
        <span>套餐规格</span>
        <b>{{ detail.order.spec_name }}</b>
      </div>
      <div class="info-row">
        <span>下单手机号</span>
        <b>{{ detail.order.receiver_phone_masked || maskedPhone }}</b>
      </div>
      <div v-if="paymentAmount > 0" class="info-row">
        <span>{{ paymentLabel }}</span>
        <b>¥{{ paymentAmount.toFixed(2) }}</b>
      </div>
      <div class="info-row">
        <span>当前状态</span>
        <b>{{ detail.order.statusText }}</b>
      </div>
    </section>

    <!-- 客服：二维码 + 联系方式（后台可配） -->
    <section class="service-card">
      <h2 class="next-title">联系客服</h2>
      <div class="service-row">
        <img
          v-if="siteCfg.site_service_qr"
          :src="siteCfg.site_service_qr"
          class="service-qr-img"
          alt="客服二维码"
          @click="previewQr"
        />
        <div v-else class="service-qr-empty">
          <van-icon name="service-o" size="30" />
        </div>
        <div class="service-copy">
          <b>{{ siteCfg.site_service_qr ? '扫码添加店铺客服' : '联系店铺客服' }}</b>
          <p>{{ isDevice ? '订单、物流、售后等问题都可以咨询' : isBroadband ? '订单、安装、售后等问题都可以咨询' : '订单、物流、激活等问题都可以咨询' }}</p>
          <span class="service-contact is-copy" @click="copyServiceContact(siteCfg.site_contact)">{{ siteCfg.site_contact || '请通过店铺页面联系客服' }}</span>
          <p v-if="siteCfg.site_service_qr || siteCfg.site_contact" class="service-tip">长按二维码识别，或点击联系方式复制</p>
        </div>
      </div>
    </section>

    <div class="actions">
      <van-button
        v-if="orderLoadError"
        type="danger"
        round
        block
        class="act-main"
        @click="$router.go(0)"
      >
        重新加载订单
      </van-button>
      <van-button
        v-else-if="unpaid && !payExpired && !payPollTimedOut"
        type="danger"
        round
        block
        class="act-main"
        :loading="payConfirming"
        :disabled="payConfirming"
        @click="goPay"
      >
        {{ payConfirming ? '正在确认支付结果…' : `立即支付 ¥${Number(detail?.order?.pay_amount || 0).toFixed(2)}` }}
      </van-button>
      <van-button v-else-if="payPollTimedOut" type="danger" round block class="act-main" @click="retryPayConfirm">
        重新确认支付结果
      </van-button>
      <van-button v-else-if="payExpired" type="danger" round block class="act-main" @click="$router.push(homeRoute())">
        重新挑选产品
      </van-button>
      <van-button v-else-if="payFailed" type="danger" round block class="act-main" @click="$router.push(homeRoute())">
        重新挑选产品
      </van-button>
      <van-button v-else-if="redirectTarget" type="danger" round block class="act-main" @click="goRedirect">
        继续前往办理
      </van-button>
      <van-button v-else type="danger" round block class="act-main" @click="$router.push({ name: 'query', query: phone ? { phone } : {} })">
        查看办理进度
      </van-button>
      <van-button plain round block class="act-ghost" @click="$router.push(homeRoute())">
        继续挑选产品
      </van-button>
    </div>

    <footer class="foot">
      <p>请保持电话畅通，工作人员会与您联系</p>
      <p v-if="isDevice">设备签收后请按说明书使用，如有问题请联系店铺客服</p>
      <p v-else-if="isBroadband">宽带安装与资费由运营商提供</p>
      <p v-else>号卡激活后的资费与网络由运营商提供</p>
    </footer>
  </div>
</template>

<script lang="ts" setup>
  import { homeRoute, canShowBack, savedShopNav } from '../utils/promo';
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { showImagePreview, showToast } from 'vant';
  import { orderProgress, fetchSiteConfig, SiteConfig, getOrderAccess } from '../api';
  import { getOrderToken, getQueryToken, readQueryAuth, saveOrderToken } from '../utils/orderAuth';
  import { copyServiceContact } from '../utils/service';
  import { setPageSeo } from '../utils/seo';
  import { writeClipboard } from '../utils/clipboard';
  import { buildRedirectUrl } from '../utils/redirect';

  const route = useRoute();
  const router = useRouter();
  const showBack = canShowBack();
  const orderNo = route.params.orderNo as string;
  const detail = ref<any>(null);
  const phone = ref('');
  const missingAuth = ref(false);
  const orderLoadError = ref('');
  const payConfirming = ref(false);
  const payPollTimedOut = ref(false);
  const siteCfg = ref<SiteConfig>({ ...(window.__SITE_CONFIG__ ?? {}) });

  const unpaid = computed(() => {
    const o = detail.value?.order;
    return !!o && Number(o.pay_status) === 0 && Number(o.pay_amount) > 0 && Number(o.status) !== 4;
  });

  const isDevice = computed(() => detail.value?.order?.product_type === 'device');
  const isBroadband = computed(() => detail.value?.order?.product_type === 'broadband');
  const payFailed = computed(() => Number(detail.value?.order?.pay_status) === 3);

  /** 下单后跳转外链：支付成功（或免费单）才可跳转，失败/退款订单不跳 */
  const redirectTarget = computed(() => {
    const o = detail.value?.order;
    if (!o || missingAuth.value) return '';
    if (Number(o.service_mode) !== 2 || !o.redirect_url) return '';
    if ([4, 5].includes(Number(o.status)) || [2, 3].includes(Number(o.pay_status))) return '';
    if (Number(o.pay_status) !== 1) return '';
    return buildRedirectUrl(o.redirect_url, {
      order_no: o.order_no,
      order_id: o.id,
      spec_id: o.spec_id ?? undefined,
    });
  });

  const redirectDoneKey = () => `hz_redirect_done_${orderNo}`;
  const autoRedirectOnce = () => {
    const target = redirectTarget.value;
    if (!target) return;
    try {
      if (sessionStorage.getItem(redirectDoneKey()) === '1') return;
      sessionStorage.setItem(redirectDoneKey(), '1');
    } catch {
      /* 隐私模式忽略 */
    }
    window.location.href = target;
  };
  const goRedirect = () => {
    const target = redirectTarget.value;
    if (!target) {
      showToast('跳转链接无效，请联系店铺客服');
      return;
    }
    try {
      sessionStorage.setItem(redirectDoneKey(), '1');
    } catch {
      /* 隐私模式忽略 */
    }
    window.location.href = target;
  };

  const alertState = computed(() => {
    const o = detail.value?.order;
    if (!o) return false;
    return Number(o.status) === 4 || Number(o.status) === 5
      || Number(o.pay_status) === 2 || payFailed.value;
  });

  const paymentAmount = computed(() => {
    const o = detail.value?.order;
    if (!o) return 0;
    return Number(o.pay_status) === 1 || Number(o.pay_status) === 2 ? Number(o.pay_amount || 0) : 0;
  });

  const paymentLabel = computed(() => (Number(detail.value?.order?.pay_status) === 2 ? '已退款金额' : '已付金额'));

  const payExpired = computed(() => {
    const o = detail.value?.order;
    if (!unpaid.value || !o?.pay_expire_at) return false;
    const end = new Date(String(o.pay_expire_at).replace(/-/g, '/')).getTime();
    return Number.isFinite(end) && end <= Date.now();
  });

  /**
   * 支付回跳后异步回调可能还没落库：短轮询确认支付结果，
   * 避免用户看到“待支付”后重复发起支付。
   */
  let payPollTimer: number | undefined;
  let payPollTries = 0;
  const payReturnKey = () => `hz_pay_return_${orderNo}`;
  const stopPayPoll = () => {
    if (payPollTimer) {
      window.clearInterval(payPollTimer);
      payPollTimer = undefined;
    }
    payConfirming.value = false;
    payPollTimedOut.value = false;
    try {
      sessionStorage.removeItem(payReturnKey());
    } catch {
      /* 隐私模式忽略 */
    }
  };
  const startPayPoll = () => {
    if (payPollTimer || !unpaid.value || payExpired.value) return;
    payPollTries = 0;
    payPollTimedOut.value = false;
    payConfirming.value = true;
    payPollTimer = window.setInterval(async () => {
      payPollTries += 1;
      if (payPollTries > 20 || payExpired.value) {
        const timedOut = payPollTries > 20 && !payExpired.value;
        stopPayPoll();
        // 轮询超时不重新放开「立即支付」，避免支付回调延迟时重复扣款
        if (timedOut) payPollTimedOut.value = true;
        return;
      }
      try {
        const orderToken = getOrderToken(orderNo);
        const res = await orderProgress(orderNo, phone.value, orderToken || getQueryToken(phone.value));
        detail.value = res.data;
        if (Number(res.data?.order?.pay_status) !== 0 || Number(res.data?.order?.status) === 4) {
          stopPayPoll();
          autoRedirectOnce();
        }
      } catch (e: any) {
        if (e?.code === 401) stopPayPoll();
      }
    }, 2000);
  };

  const retryPayConfirm = () => {
    if (!unpaid.value || payExpired.value) return;
    payPollTimedOut.value = false;
    startPayPoll();
  };

  const heroIcon = computed(() => {
    if (missingAuth.value || orderLoadError.value) return 'clock-o';
    const o = detail.value?.order;
    if (!o) return 'passed';
    if (Number(o.status) === 4) return 'close';
    if (Number(o.status) === 5) return 'warning-o';
    if (Number(o.pay_status) === 2) return 'revoke';
    if (payFailed.value) return 'close';
    if (payExpired.value || unpaid.value) return 'clock-o';
    return 'passed';
  });

  const heroTitle = computed(() => {
    if (missingAuth.value) return '订单已创建';
    if (orderLoadError.value) return '订单状态查询失败';
    const o = detail.value?.order;
    if (!o) return '订单已创建';
    if (Number(o.status) === 4) return '订单未通过';
    if (Number(o.pay_status) === 2) return '订单已退款';
    if (payFailed.value) return '支付失败';
    if (payExpired.value) return '支付已超时';
    if (unpaid.value) return payConfirming.value ? '支付确认中' : '订单待支付';
    if (Number(o.status) === 5) return '订单异常';
    if (Number(o.status) === 3) return '订单已完成';
    return '申请提交成功';
  });

  const showNext = computed(() => {
    if (missingAuth.value || orderLoadError.value || unpaid.value || payFailed.value) return false;
    const o = detail.value?.order;
    return !o || ![4, 5].includes(Number(o.status)) && Number(o.pay_status) !== 2;
  });

  const heroSub = computed(() => {
    const o = detail.value?.order;
    if (missingAuth.value) return '请验证下单手机号后查看完整订单信息';
    if (orderLoadError.value) return orderLoadError.value;
    if (!o) return '订单已创建，请妥善保存订单号';
    if (Number(o.status) === 4) return '订单未通过审核，请联系店铺客服协助处理';
    if (Number(o.pay_status) === 2) return '支付款项已退回，如有疑问请联系店铺客服';
    if (payFailed.value) return '本次支付未成功，请重新下单或联系店铺客服';
    if (payExpired.value) return '订单已超过支付时限，请重新下单或联系店铺客服';
    if (unpaid.value) return (payConfirming.value || payPollTimedOut.value) ? '正在确认支付结果，请稍候…如已完成支付请稍后刷新或联系客服' : '订单尚未支付，请尽快完成支付';
    if (Number(o.status) === 5) return '订单处理出现异常，请联系店铺客服协助处理';
    if (Number(o.status) === 3) return '订单已完成，感谢您的信任';
    if (isDevice.value) {
      return Number(o.status) === 2 ? '订单已确认，正在备货' : '订单已提交，我们将尽快为您安排发货';
    }
    return '订单将尽快审核，审核通过后为您快马加鞭发出';
  });

  const maskedPhone = computed(() => (phone.value ? `${phone.value.slice(0, 3)}****${phone.value.slice(-4)}` : '—'));

  const nextSteps = computed(() => {
    if (isDevice.value) {
      return [
        { title: '订单确认', desc: '客服核对收货信息后安排备货' },
        { title: '仓库发货', desc: '发货后可在订单查询中查看物流单号' },
        { title: '签收使用', desc: '签收后请按说明书使用，如有问题请联系店铺客服' },
      ];
    }
    if (isBroadband.value) {
      return [
        { title: '运营商审核', desc: '核验办理信息与安装地址，请保持电话畅通' },
        { title: '派单预约', desc: '审核通过后运营商安排装维人员联系上门' },
        { title: '上门安装', desc: '安装完成后即可开通使用，如有问题请联系店铺客服' },
      ];
    }
    return [
      { title: '运营商审核', desc: '核验实名信息与办理资格，请保持电话畅通' },
      { title: '发货配送', desc: '审核通过后安排发货，可在订单查询中查看物流单号' },
      { title: '激活使用', desc: '签收后激活使用，如有问题请及时点击下方联系客服咨询' },
    ];
  });

  const copyNo = async () => {
    const ok = await writeClipboard(orderNo);
    showToast(ok ? '订单号已复制' : '复制失败，请手动记录');
  };

  const previewQr = () => {
    if (!siteCfg.value.site_service_qr) return;
    showImagePreview({ images: [siteCfg.value.site_service_qr], closeable: true });
  };

  const goPay = async () => {
    let token = getOrderToken(orderNo);
    if (!token) {
      const auth = readQueryAuth();
      const p = auth?.phone || phone.value;
      if (!p) {
        missingAuth.value = true;
        showToast('请先验证下单手机号');
        return;
      }
      try {
        const r = await getOrderAccess(orderNo, p, auth?.token || '');
        saveOrderToken(orderNo, r.data.order_token, r.data.expires_at);
        token = r.data.order_token;
      } catch {
        missingAuth.value = true;
        showToast('请先验证下单手机号');
        return;
      }
    }
    if (token) {
      // 支付页从 sessionStorage 读取订单令牌
    }
    router.push({ name: 'pay', params: { orderNo } });
  };

  onMounted(async () => {
    setPageSeo({ title: '提交结果', noindex: true });
    phone.value = sessionStorage.getItem('lastOrderPhone') || readQueryAuth()?.phone || '';
    try {
      const orderToken = getOrderToken(orderNo);
      if (orderToken) {
        detail.value = (await orderProgress(orderNo, '', orderToken)).data;
      } else if (phone.value) {
        // 查单验证关闭时允许只凭手机号；开启但无凭证时后端返回 401，再引导去验证
        detail.value = (await orderProgress(orderNo, phone.value, getQueryToken(phone.value))).data;
      } else {
        missingAuth.value = true;
      }
    } catch (e: any) {
      if (e?.code === 401 || e?.data?.need_sms) {
        missingAuth.value = true;
      } else {
        // 网络/服务异常不能按「提交成功」渲染，避免误导用户
        orderLoadError.value = e?.message || '网络异常，请稍后重试';
      }
    }
    let fromPay = false;
    try {
      fromPay = sessionStorage.getItem(payReturnKey()) === '1';
    } catch {
      /* 隐私模式忽略 */
    }
    if (unpaid.value && fromPay) startPayPoll();
    if (!unpaid.value) autoRedirectOnce();
    try {
      const cfg = await fetchSiteConfig(savedShopNav().user || undefined);
      if (cfg) siteCfg.value = cfg;
    } catch {
      /* 静默：客服信息拿不到不影响结果页 */
    }
  });

  onBeforeUnmount(stopPayPoll);
</script>

<style scoped>
.result { min-height: 100vh; background: #f4f5f7; padding-bottom: 28px; }

.hero {
  padding: 26px 20px 22px;
  background: linear-gradient(135deg, #0f9462, #12b76a 70%, #22c47c);
  color: #fff;
  text-align: center;
}
.hero-icon {
  width: 60px; height: 60px; margin: 0 auto;
  border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  background: rgba(255, 255, 255, 0.2);
}
.hero-title { margin: 12px 0 0; font-size: 19px; font-weight: 700; }
.hero-sub { margin: 6px 0 0; font-size: 11.5px; color: rgba(255, 255, 255, 0.82); }
.hero-no {
  display: inline-flex; align-items: center; gap: 6px;
  margin-top: 14px; padding: 7px 14px;
  border-radius: 18px;
  background: rgba(255, 255, 255, 0.16);
  font-size: 11.5px;
}
.no-label { color: rgba(255, 255, 255, 0.72); }
.no-value { font-weight: 600; letter-spacing: 0.5px; font-variant-numeric: tabular-nums; }

.auth-card { text-align: center; }
.auth-text {
  margin: 0 0 14px;
  color: var(--muted);
  font-size: 11.5px;
  line-height: 17px;
}
.next-card, .info-card {
  margin: 10px 12px 0;
  padding: 14px;
  border-radius: 12px;
  background: #fff;
}
.next-title {
  margin: 0 0 12px;
  font-size: 14px; font-weight: 600; color: #1a1a1a;
  display: flex; align-items: center; gap: 6px;
}
.next-title::before {
  content: ''; width: 3px; height: 13px; border-radius: 2px;
  background: linear-gradient(180deg, #e8542a, #f0932b);
}
.next-list { display: flex; flex-direction: column; gap: 12px; }
.next-item { display: flex; gap: 9px; }
.next-idx {
  flex: 0 0 18px; width: 18px; height: 18px; margin-top: 1px;
  border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  font-size: 10px; font-weight: 600;
  color: #fff; background: #c8cdd6;
}
.next-item:first-child .next-idx { background: #12b76a; }
.next-item b { font-size: 12.5px; font-weight: 600; color: #1a1a1a; }
.next-item p { margin: 2px 0 0; font-size: 11px; line-height: 16px; color: #969799; }

.info-row {
  display: flex; justify-content: space-between; gap: 14px;
  padding: 6px 0;
  font-size: 12px; color: #969799;
}
.info-row b { font-weight: 500; color: #323233; text-align: right; }

.actions { display: flex; flex-direction: column; gap: 10px; padding: 18px 16px 0; }
.act-ghost { height: 42px; font-size: 13.5px; color: #646566; border-color: #dcdee0; }
.act-main { height: 42px; font-size: 14px; font-weight: 600; border: 0; }

.foot { padding: 18px 24px 0; text-align: center; }
.foot p { margin: 0; font-size: 10px; line-height: 16px; color: #b6bac2; }
</style>

<style scoped>
/* ==================== 统一视觉覆盖 ==================== */
.result {
  min-height: 100vh;
  padding-bottom: calc(28px + env(safe-area-inset-bottom));
  background: var(--bg);
}

.hero {
  padding: 26px 20px 24px;
  background: linear-gradient(135deg, #0c8f58 0%, #12b76a 70%, #25c47c 100%);
}

.hero-icon {
  width: 58px;
  height: 58px;
}

.hero-title {
  margin: 11px 0 0;
  font-size: 20px;
  font-weight: 700;
}

.hero-sub {
  margin: 5px 0 0;
  font-size: 11.5px;
}

.hero.is-alert {
  background: linear-gradient(135deg, #b54708 0%, #dc6803 70%, #f79009 100%);
}

.hero-no {
  margin-top: 13px;
  padding: 7px 14px;
  border-radius: 18px;
  font-size: 11px;
}

.no-copy {
  margin-left: 2px;
  padding: 2px 8px;
  border: 0;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.24);
  color: #fff;
  font-size: 10.5px;
  font-weight: 500;
  line-height: 15px;
}

.no-copy:active {
  background: rgba(255, 255, 255, 0.36);
}

.next-card,
.info-card {
  margin: 12px var(--gutter) 0;
  padding: 16px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.next-title {
  margin-bottom: 13px;
  color: var(--ink);
  font-size: 15px;
}

.next-title::before {
  width: 3px;
  height: 15px;
}

.next-list {
  gap: 13px;
}

.next-idx {
  flex: 0 0 20px;
  width: 20px;
  height: 20px;
  margin-top: 0;
  border-radius: 6px;
  font-size: 10px;
}

.next-item b {
  color: var(--ink);
  font-size: 12.5px;
}

.next-item p {
  margin-top: 2px;
  color: var(--muted);
  font-size: 10.5px;
  line-height: 16px;
}

.info-row {
  padding: 7px 0;
  color: var(--muted);
  font-size: 12px;
}

.info-row b {
  color: var(--ink);
  font-size: 12px;
  font-weight: 500;
}

/* ---------- 客服 ---------- */
.service-card {
  margin: 12px var(--gutter) 0;
  padding: 16px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.service-row {
  display: flex;
  align-items: center;
  gap: 12px;
}

.service-qr-img,
.service-qr-empty {
  flex: 0 0 92px;
  width: 92px;
  height: 92px;
  overflow: hidden;
  border-radius: 10px;
  background: #f7f8fa;
}

.service-qr-img {
  display: block;
  object-fit: contain;
  border: 1px solid var(--line);
  cursor: zoom-in;
}

.service-qr-empty {
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--faint);
}

.service-copy {
  flex: 1;
  min-width: 0;
}

.service-copy b {
  color: var(--ink);
  font-size: 12.5px;
  font-weight: 600;
  line-height: 18px;
}

.service-copy p {
  margin: 3px 0 0;
  color: var(--muted);
  font-size: 10.5px;
  line-height: 15px;
}

.service-contact {
  display: inline-block;
  max-width: 100%;
  margin-top: 7px;
  padding: 3px 8px;
  overflow-wrap: anywhere;
  border-radius: 5px;
  background: var(--brand-soft);
  color: var(--brand);
  font-size: 11px;
  font-weight: 500;
  line-height: 16px;
}

.service-copy .service-tip {
  margin-top: 5px;
  color: var(--faint);
  font-size: 9.5px;
  line-height: 14px;
}

.actions {
  gap: 9px;
  padding: 18px 16px 0;
}

.act-main,
.act-ghost {
  height: 44px;
  border-radius: 22px;
  font-size: 14px;
}

.act-main {
  border: 0;
  font-weight: 600;
}

.act-ghost {
  height: 42px;
  border-color: var(--line);
  color: var(--muted);
  font-size: 13px;
}

.foot {
  padding: 16px 24px 0;
}

.foot p {
  color: var(--faint);
  font-size: 9.5px;
  line-height: 16px;
}
</style>
