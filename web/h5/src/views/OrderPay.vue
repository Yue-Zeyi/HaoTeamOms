<template>
  <div>
    <van-nav-bar title="订单支付" :left-arrow="showBack" @click-left="onBack" />
    <div class="pay-page">
      <div v-if="!authError" class="amount-box">
        <div class="amount-label">{{ amountLabel }}</div>
        <div class="amount-value"><span class="yuan">¥</span>{{ amountText }}</div>
        <div class="order-no">订单号 {{ orderNo }}</div>
        <div v-if="!paid && !refunded && !expired && countdownText" class="pay-countdown">
          剩余支付时间 {{ countdownText }}
        </div>
      </div>

      <!-- 没有访问凭证：不暴露订单金额/支付状态 -->
      <div v-if="authError" class="pay-empty">
        <van-icon name="shield-o" size="38" />
        <b>请先验证订单访问权限</b>
        <p>为了保护订单信息，支付前需要验证下单手机号</p>
        <div class="pay-empty-actions">
          <van-button type="danger" round block @click="goQuery">去验证手机号</van-button>
          <van-button plain round block @click="$router.push(homeRoute())">返回首页</van-button>
        </div>
      </div>

      <!-- 已退款 -->
      <div v-else-if="refunded" class="pay-empty">
        <van-icon name="revoke" size="38" />
        <b>订单已退款</b>
        <p>该订单的支付已原路退回，无需再次支付</p>
        <van-button type="danger" round block style="margin-top: 16px" @click="$router.replace({ name: 'result', params: { orderNo } })">
          查看订单
        </van-button>
      </div>

      <!-- 支付失败 -->
      <div v-else-if="payFailed" class="pay-empty">
        <van-icon name="close-circle-o" size="38" />
        <b>支付失败</b>
        <p>本次支付未成功，请重新下单或联系店铺客服</p>
        <div class="pay-empty-actions">
          <van-button type="danger" round block @click="$router.push(homeRoute())">重新挑选</van-button>
          <van-button plain round block @click="$router.push({ name: 'query' })">查询订单</van-button>
        </div>
      </div>

      <!-- 支付超时 -->
      <div v-else-if="expired" class="pay-empty">
        <van-icon name="clock-o" size="38" />
        <b>支付已超时</b>
        <p>订单已超过支付时限，请重新下单或联系店铺客服</p>
        <div class="pay-empty-actions">
          <van-button type="danger" round block @click="$router.push(homeRoute())">重新挑选</van-button>
          <van-button plain round block @click="$router.push({ name: 'query' })">查询订单</van-button>
        </div>
      </div>

      <!-- 已支付 -->
      <div v-else-if="paid" class="paid-box">
        <van-icon name="checked" color="#07c160" size="64" />
        <div class="paid-title">支付成功</div>
        <div class="paid-sub">{{ isDevice ? '支付成功，等待商家发货' : isBroadband ? '支付成功，等待运营商受理安装' : '订单已提交运营商审核' }}</div>
        <div class="pay-actions">
          <van-button type="danger" round block @click="$router.replace({ name: 'result', params: { orderNo } })">
            查看订单
          </van-button>
        </div>
      </div>

      <!-- 订单已终止/不可支付 -->
      <div v-else-if="!canPay" class="pay-empty">
        <van-icon name="close-circle-o" size="38" />
        <b>订单当前不可支付</b>
        <p>订单可能已终止或状态已变更，请联系店铺客服</p>
        <van-button type="danger" round block style="margin-top: 16px" @click="$router.push({ name: 'query' })">
          查询订单
        </van-button>
      </div>

      <!-- 扫码支付 -->
      <div v-else-if="stage === 'qrcode'" class="qr-box">
        <div class="qr-title">请使用{{ qrChannelName }}扫码支付</div>
        <div class="qr-wrap">
          <canvas ref="qrCanvas" width="220" height="220"></canvas>
        </div>
        <div class="qr-hint">支付完成后自动跳转，请勿关闭页面</div>
        <van-button plain round type="danger" style="margin-top: 16px" @click="resetToMethods">
          换个支付方式
        </van-button>
      </div>

      <!-- 选择支付方式：只有支付宝 / 微信两个 -->
      <template v-else>
        <div v-if="methods.length" class="methods">
          <div
            v-for="m in methods"
            :key="m.code"
            class="method-card"
            :class="{ active: method === m.code }"
            @click="method = m.code"
          >
            <van-icon :name="m.icon" :color="m.color" size="30" />
            <div class="method-info">
              <div class="method-name">{{ m.name }}</div>
              <div class="method-sub">{{ m.providerText }}</div>
            </div>
            <van-icon
              :name="method === m.code ? 'checked' : 'circle'"
              :color="method === m.code ? '#e8542a' : '#c8c9cc'"
              size="20"
            />
          </div>
        </div>

        <div class="pay-note">
          <van-icon name="shield-o" size="13" />
          支付完成后{{ isDevice ? '订单将进入发货流程' : isBroadband ? '订单将进入安装流程' : '订单将自动提交运营商审核' }}
        </div>

        <div v-if="methods.length" class="pay-actions">
          <van-button
            type="danger"
            round
            block
            :loading="paying"
            @click="doPay"
          >
            立即支付 {{ amountText }}
          </van-button>
          <van-button plain round block class="later-btn" @click="$router.push(homeRoute())">
            稍后支付
          </van-button>
        </div>

        <div v-else class="pay-empty">
          <van-icon name="card" size="38" />
          <b>暂无可用的支付通道</b>
          <p>请稍后重试，或返回订单联系店铺客服</p>
          <div class="pay-empty-actions">
            <van-button plain round block @click="load">重新加载</van-button>
            <van-button type="danger" round block @click="$router.push(homeRoute())">稍后支付</van-button>
          </div>
        </div>
      </template>
      <iframe
        v-if="htmlPay"
        :srcdoc="htmlPay"
        sandbox="allow-scripts allow-forms allow-top-navigation"
        class="pay-html-frame"
      ></iframe>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { homeRoute, canShowBack, goBackOrShop } from '../utils/promo';
  import { setPageSeo } from '../utils/seo';
  import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { showToast, showLoadingToast, closeToast } from 'vant';
  import QRCode from 'qrcode';
  import { payMethods, payCreate, payStatus, getOrderAccess, orderProgress, PayMethod, wechatOauthStart, wechatOauthStatus } from '../api';
  import { getOrderToken, saveOrderToken, readQueryAuth } from '../utils/orderAuth';
  import { buildRedirectUrl } from '../utils/redirect';

  const route = useRoute();
  const router = useRouter();
  const showBack = canShowBack();
  const orderNo = route.params.orderNo as string;

  type Stage = 'methods' | 'qrcode';
  const stage = ref<Stage>('methods');

  const methods = ref<PayMethod[]>([]);
  const method = ref('');
  const amount = ref(0);
  const productType = ref('sim');
  const isDevice = computed(() => productType.value === 'device');
  const isBroadband = computed(() => productType.value === 'broadband');
  const paid = ref(false);
  const refunded = ref(false);
  const payFailed = ref(false);
  const paying = ref(false);
  const env = ref('mobile');
  const token = ref(getOrderToken(orderNo));
  const tokenReady = ref(!!token.value);
  const authError = ref(false);
  const expired = ref(false);
  const canPay = ref(true);
  const expireAt = ref('');
  const countdownText = ref('');
  const payTimeoutMinutes = ref(15);

  const qrContent = ref('');
  const qrChannel = ref('');
  const htmlPay = ref('');
  const qrCanvas = ref<HTMLCanvasElement | null>(null);

  let pollTimer: number | undefined;
  let countdownTimer: number | undefined;

  const amountText = computed(() => Number(amount.value || 0).toFixed(2));
  const amountLabel = computed(() => {
    if (refunded.value) return '已退款金额';
    if (paid.value) return '已付金额';
    return '应付金额';
  });
  const qrChannelName = computed(() => (qrChannel.value === 'wxpay' ? '微信' : '支付宝'));


  const stopPoll = () => {
    if (pollTimer) {
      clearInterval(pollTimer);
      pollTimer = undefined;
    }
  };

  /** 支付成功后，若订单为「下单后跳转外链」模式，直接跳转目标链接 */
  let redirectChecked = false;
  let redirecting = false;
  const autoRedirectAfterPaid = async () => {
    if (redirecting || redirectChecked || !token.value) return;
    redirectChecked = true;
    try {
      const res = await orderProgress(orderNo, '', token.value);
      const o = res.data?.order;
      if (!o || Number(o.service_mode) !== 2 || !o.redirect_url) return;
      if ([4, 5].includes(Number(o.status)) || [2, 3].includes(Number(o.pay_status))) return;
      if (Number(o.pay_status) !== 1) return;
      const target = buildRedirectUrl(o.redirect_url, {
        order_no: o.order_no,
        order_id: o.id,
        spec_id: o.spec_id ?? undefined,
      });
      if (!target) return;
      redirecting = true;
      try {
        sessionStorage.setItem(`hz_redirect_done_${orderNo}`, '1');
      } catch {
        /* 隐私模式忽略 */
      }
      window.location.href = target;
    } catch {
      /* 拉取失败不打扰支付结果页，用户仍可手动进入订单结果页 */
    }
  };
  watch(paid, (v) => {
    if (v) {
      htmlPay.value = '';
      void autoRedirectAfterPaid();
    }
  });

  const startPoll = () => {
    stopPoll();
    pollTimer = window.setInterval(async () => {
      // 页面切到后台/已支付/已退款/支付失败/已超时/没有支付方式时不轮询
      if (document.hidden || paid.value || refunded.value || payFailed.value || expired.value || !token.value || !methods.value.length) {
        return;
      }
      try {
        const res = await payStatus(orderNo, token.value);
        const payStatus = Number(res.data.pay_status);
        if (payStatus === 1 || res.data.paid) {
          paid.value = true;
          expired.value = false;
          stopPoll();
        } else if (payStatus === 2) {
          refunded.value = true;
          expired.value = false;
          stopPoll();
        } else if (payStatus === 3) {
          payFailed.value = true;
          expired.value = false;
          stopPoll();
        } else if (res.data.pay_expired) {
          expired.value = true;
          stopPoll();
        }
      } catch (e: any) {
        if (e?.code === 401 || e?.data?.need_token) {
          authError.value = true;
          stopPoll();
        }
      }
    }, 2000);
  };

  const detectEnv = (): string => {
    const ua = navigator.userAgent.toLowerCase();
    if (ua.includes('micromessenger')) return 'wechat';
    if (/ipad|tablet|(android(?!.*mobile))/i.test(ua)) return 'pc';
    if (/mobile|iphone|ipod|android|blackberry/i.test(ua)) return 'mobile';
    return 'pc';
  };

  const ensureToken = async (): Promise<boolean> => {
    if (token.value) return true;
    const auth = readQueryAuth();
    let phone = auth?.phone || sessionStorage.getItem('lastOrderPhone') || '';
    try {
      const res = await getOrderAccess(orderNo, phone, auth?.token || '');
      token.value = res.data.order_token;
      tokenReady.value = true;
      saveOrderToken(orderNo, res.data.order_token, res.data.expires_at);
      return true;
    } catch {
      authError.value = true;
      return false;
    }
  };

  const tick = () => {
    // 已支付/已退款/支付失败订单不再按倒计时判定超时
    if (paid.value || refunded.value || payFailed.value) {
      expired.value = false;
      countdownText.value = '';
      return;
    }
    if (!expireAt.value) {
      countdownText.value = '';
      return;
    }
    const end = new Date(expireAt.value.replace(/-/g, '/')).getTime();
    const left = Math.max(0, Math.floor((end - Date.now()) / 1000));
    if (left <= 0) {
      expired.value = true;
      countdownText.value = '';
      stopPoll();
      return;
    }
    const m = Math.floor(left / 60);
    const sec = left % 60;
    countdownText.value = `${String(m).padStart(2, '0')}:${String(sec).padStart(2, '0')}`;
  };

  const load = async () => {
    if (!token.value) {
      authError.value = true;
      return;
    }
    try {
      const res = await payMethods(orderNo, token.value, detectEnv());
      env.value = res.data.env ?? 'mobile';
      if (res.data.order) {
        amount.value = res.data.order.pay_amount;
        productType.value = res.data.order.product_type || 'sim';
        paid.value = res.data.order.pay_status === 1;
        refunded.value = res.data.order.pay_status === 2;
        payFailed.value = res.data.order.pay_status === 3;
        expired.value = !!res.data.order.pay_expired;
        canPay.value = res.data.order.pay_status === 0 && res.data.order.can_pay !== false;
        expireAt.value = res.data.order.pay_expire_at || '';
        payTimeoutMinutes.value = Number(res.data.order.pay_timeout_minutes || 15);
      }
      methods.value = res.data.methods ?? [];
      if (methods.value.length) method.value = methods.value[0].code;
      tick();
      if (!paid.value && !refunded.value && !expired.value && methods.value.length) startPoll();
    } catch (e: any) {
      if (e?.code === 401 || e?.data?.need_token) {
        authError.value = true;
      } else {
        showToast(e.message || '加载失败');
      }
    }
  };

  const resetToMethods = () => {
    stage.value = 'methods';
    qrContent.value = '';
    load();
  };

  const doPay = async () => {
    if (paying.value) return;
    if (!method.value) {
      showToast('请选择支付方式');
      return;
    }
    paying.value = true;
    const selected = methods.value.find((m) => m.code === method.value);
    // 官方微信 JSAPI 必须先在公众号网页授权中拿 openid
    if (env.value === 'wechat' && selected?.provider === 'wxpay' && selected.scene === 'jsapi') {
      try {
        const st = await wechatOauthStatus();
        if (!st.data.authorized) {
          if (!st.data.oauth_ready) {
            paying.value = false;
            showToast('当前微信支付暂不可用，请改用支付宝');
            return;
          }
          const returnPath = route.fullPath.startsWith('/site/')
            ? route.fullPath
            : `/site${route.fullPath}`;
          const r = await wechatOauthStart(returnPath);
          window.location.href = r.data.url;
          return;
        }
      } catch {
        paying.value = false;
        showToast('微信授权检查失败，请稍后重试');
        return;
      }
    }
    showLoadingToast({ message: '正在创建支付…', forbidClick: true });
    try {
      const res = await payCreate(orderNo, method.value, token.value, env.value);
      closeToast();
      const d = res.data;
      try {
        // 支付回跳结果页据此短轮询，避免回调延迟时显示“待支付”
        sessionStorage.setItem(`hz_pay_return_${orderNo}`, '1');
      } catch {
        /* 隐私模式忽略 */
      }

      switch (d.pay_type) {
        case 'redirect': {
          // 跳转第三方收银台；只允许 http(s)，禁止 javascript:/data: 等伪协议
          const payUrl = String(d.pay_url || '');
          if (!/^https?:\/\//i.test(payUrl)) {
            showToast('支付地址异常，请更换支付方式');
            break;
          }
          window.location.href = payUrl;
          startPoll();
          break;
        }

        case 'qrcode':
          qrContent.value = d.qr_content || '';
          qrChannel.value = (method.value.split(':')[0]) || '';
          stage.value = 'qrcode';
          // 等 canvas 渲染后再画二维码
          await nextTick();
          if (qrCanvas.value && qrContent.value) {
            await QRCode.toCanvas(qrCanvas.value, qrContent.value, { width: 220, margin: 1 });
          }
          startPoll();
          break;

        case 'jsapi': {
          // 微信内 JSAPI 调起
          const p = d.jsapi_params || {};
          const jsApiFn = (window as any).WeixinJSBridge;
          if (jsApiFn) {
            jsApiFn.invoke('getBrandWCPayRequest', p, (r: any) => {
              if (r.err_msg === 'get_brand_wcpay_request:ok') {
                paid.value = true;
              } else {
                showToast('支付未完成');
              }
            });
          } else {
            showToast('请在微信内打开以完成支付');
          }
          startPoll();
          break;
        }

        case 'html': {
          // 部分易支付通道返回整页自动提交表单（pay_type=html）
          const html = String(d.html || '');
          if (!html) {
            showToast('支付页面生成失败，请更换支付方式');
            break;
          }
          startPoll();
          // 第三方网关 HTML 放到无同源权限的 sandbox iframe，避免直接执行脚本读取本地 token
          htmlPay.value = html;
          break;
        }

        case 'paid_sync':
          paid.value = true;
          break;

        case 'app':
          showToast('请在 App 内完成支付');
          break;

        default:
          showToast('该支付方式暂不支持，请换一种');
      }
    } catch (e: any) {
      closeToast();
      const msg = String(e?.message || '');
      if (/openid/i.test(msg)) {
        showToast('微信支付未完成，请重试或改用支付宝');
      } else {
        showToast(msg || '支付创建失败');
      }
    } finally {
      paying.value = false;
    }
  };

  const goQuery = () => {
    const auth = readQueryAuth();
    router.push({ name: 'query', query: auth?.phone ? { phone: auth.phone } : {} });
  };

  const onBack = () => goBackOrShop(router);

  onMounted(async () => {
    setPageSeo({ title: '订单支付', noindex: true });
    if (route.query.wx === '1') {
      showToast('微信授权成功，请继续支付');
    } else if (route.query.wx_error) {
      showToast('微信授权失败，请重试或使用支付宝');
    }
    const ok = await ensureToken();
    if (!ok) return;
    await load();
    countdownTimer = window.setInterval(tick, 1000);
  });

  onBeforeUnmount(() => {
    stopPoll();
    if (countdownTimer) window.clearInterval(countdownTimer);
  });
</script>

<style scoped>
.pay-page { min-height: 100vh; background: #f4f5f7; padding-bottom: 24px; }

/* 金额区 */
.amount-box {
  padding: 26px 16px 22px;
  text-align: center;
  background: linear-gradient(135deg, #1d2b4a, #35507f);
  color: #fff;
}
.amount-label { font-size: 11.5px; color: rgba(255, 255, 255, 0.7); }
.amount-value {
  margin-top: 6px;
  font-size: 34px; font-weight: 700; letter-spacing: -0.8px;
  color: #fff;
}
.yuan { font-size: 18px; margin-right: 2px; opacity: 0.85; }
.order-no { margin-top: 8px; font-size: 11px; color: rgba(255, 255, 255, 0.6); }

.pay-actions { padding: 20px 16px 0; }
.empty-tip { padding: 24px 16px; text-align: center; font-size: 12.5px; color: #969799; }

/* 已支付 */
.paid-box {
  display: flex; flex-direction: column; align-items: center;
  margin: 12px; padding: 34px 20px 26px;
  border-radius: 12px; background: #fff;
}
.paid-title { margin-top: 14px; font-size: 17px; font-weight: 600; color: #1a1a1a; }
.paid-sub { margin-top: 6px; font-size: 12px; color: #969799; }

/* 二维码 */
.qr-box {
  display: flex; flex-direction: column; align-items: center;
  margin: 12px; padding: 26px 16px 24px;
  border-radius: 12px; background: #fff;
}
.qr-title { font-size: 14px; font-weight: 600; color: #1a1a1a; margin-bottom: 16px; }
.qr-wrap { padding: 12px; background: #fff; border-radius: 8px; border: 1px solid #f2f3f5; }
.qr-hint { margin-top: 14px; font-size: 11.5px; color: #969799; }

/* 支付方式 */
.methods { padding: 12px 12px 0; }
.method-card {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 15px 16px;
  margin-bottom: 10px;
  background: #fff;
  border: 1.5px solid transparent;
  border-radius: 12px;
  transition: border-color .15s, background .15s;
}
.method-card.active {
  border-color: #e8542a;
  background: rgba(232, 84, 42, 0.04);
}
.method-info { flex: 1; min-width: 0; }
.method-name { font-size: 14.5px; font-weight: 600; color: #1a1a1a; }
.method-sub { margin-top: 2px; font-size: 11px; color: #969799; }
</style>

<style scoped>
/* ==================== 统一视觉覆盖 ==================== */
.pay-page {
  min-height: calc(100vh - 46px);
  padding-bottom: calc(28px + env(safe-area-inset-bottom));
  background: var(--bg);
}

.amount-box {
  margin: 12px var(--gutter) 0;
  padding: 22px 18px;
  border: 1px solid var(--line);
  border-radius: var(--radius);
  background: linear-gradient(160deg, #fff8f2 0%, #ffffff 62%);
  box-shadow: var(--shadow);
}

.amount-label {
  color: var(--muted);
  font-size: 11.5px;
}

.amount-value {
  margin-top: 5px;
  color: var(--brand);
  font-size: 34px;
  font-weight: 700;
  letter-spacing: -0.8px;
}

.yuan {
  margin-right: 2px;
  color: var(--brand);
  font-size: 18px;
  opacity: 0.75;
}

.order-no {
  display: inline-block;
  margin-top: 9px;
  padding: 3px 10px;
  border-radius: 12px;
  background: #f5f6f8;
  color: var(--muted);
  font-size: 10.5px;
  font-variant-numeric: tabular-nums;
}

/* ---------- 支付方式 ---------- */
.methods {
  padding: 14px var(--gutter) 0;
}

.method-card {
  gap: 12px;
  margin-bottom: 9px;
  padding: 14px;
  border: 1px solid var(--line);
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.method-card.active {
  border-color: rgba(232, 84, 42, 0.42);
  background: #fffaf7;
  box-shadow: 0 4px 16px rgba(232, 84, 42, 0.08);
}

.method-name {
  color: var(--ink);
  font-size: 14.5px;
}

.method-sub {
  color: var(--muted);
  font-size: 10.5px;
}

.pay-note {
  display: flex;
  align-items: center;
  gap: 5px;
  margin: 12px var(--gutter) 0;
  padding: 9px 11px;
  border-radius: 9px;
  background: rgba(43, 92, 255, 0.05);
  color: var(--muted);
  font-size: 10.5px;
  line-height: 16px;
}

.pay-actions {
  padding: 16px var(--gutter) 0;
}

.pay-actions .van-button {
  height: 44px;
  border: 0;
  font-size: 14px;
  font-weight: 600;
}

.later-btn {
  margin-top: 10px;
  height: 42px !important;
  border: 1px solid var(--line) !important;
  color: var(--muted) !important;
  font-weight: 500 !important;
}

.pay-countdown {
  display: inline-block;
  margin-top: 8px;
  padding: 3px 10px;
  border-radius: 12px;
  background: rgba(232, 84, 42, 0.08);
  color: var(--brand);
  font-size: 11.5px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}

/* ---------- 无支付通道 ---------- */
.pay-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  margin: 12px var(--gutter) 0;
  padding: 30px 20px 22px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
  color: var(--faint);
  text-align: center;
}

.pay-empty b {
  margin-top: 11px;
  color: var(--ink);
  font-size: 14px;
  font-weight: 600;
}

.pay-empty p {
  margin: 5px 0 0;
  color: var(--muted);
  font-size: 11.5px;
  line-height: 17px;
}

.pay-empty-actions {
  display: flex;
  gap: 10px;
  width: 100%;
  margin-top: 18px;
}

.pay-empty-actions .van-button {
  height: 40px;
  font-size: 13px;
}

/* ---------- 已支付 ---------- */
.paid-box {
  margin: 12px var(--gutter) 0;
  padding: 32px 20px 24px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.paid-title {
  margin-top: 13px;
  color: var(--ink);
  font-size: 18px;
  font-weight: 700;
}

.paid-sub {
  margin-top: 5px;
  color: var(--muted);
  font-size: 12px;
}

.paid-box .pay-actions {
  width: 100%;
}

/* ---------- 二维码 ---------- */
.qr-box {
  margin: 12px var(--gutter) 0;
  padding: 24px 16px 22px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.qr-title {
  color: var(--ink);
  font-size: 14px;
  font-weight: 600;
}

.qr-wrap {
  padding: 10px;
  border: 1px solid var(--line);
  border-radius: 10px;
}

.qr-hint {
  color: var(--muted);
  font-size: 11px;
}

.pay-html-frame {
  position: fixed;
  inset: 0;
  z-index: 9999;
  width: 100%;
  height: 100%;
  border: 0;
  background: #fff;
}
</style>
