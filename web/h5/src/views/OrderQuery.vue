<template>
  <div class="query">
    <van-nav-bar title="订单查询" left-arrow :fixed="true" placeholder :border="false" @click-left="$router.back()">
      <template #right>
        <van-icon name="service-o" size="18" class="nav-service" @click="showService = true" />
      </template>
    </van-nav-bar>

    <header class="q-head">
      <h1>查询我的订单</h1>
      <p>{{ smsEnabled ? '输入下单手机号并完成短信验证，查看办理进度与物流信息' : '输入下单时填写的手机号，查看办理进度与物流信息' }}</p>
    </header>
    <section class="q-card">
      <div class="q-input-wrap">
        <van-icon name="phone-o" size="16" color="#969799" />
        <input
          v-model.trim="phone"
          class="q-input"
          type="tel"
          inputmode="numeric"
          autocomplete="tel"
          maxlength="11"
          placeholder="请输入下单手机号"
          @keyup.enter="query"
        />
        <button v-if="phone" class="q-clear" type="button" aria-label="清空" @click="phone = ''">
          <van-icon name="cross" size="12" />
        </button>
      </div>
      <div v-if="smsEnabled && needSms" class="q-code-wrap">
        <div class="q-code">
          <van-icon name="shield-o" size="16" color="#969799" />
          <input
            v-model.trim="code"
            class="q-code-input"
            type="digit"
            inputmode="numeric"
            maxlength="8"
            placeholder="请输入短信验证码"
            @keyup.enter="query"
          />
          <button
            type="button"
            class="q-code-send"
            :disabled="codeCountdown > 0 || sendingCode"
            @click="sendCode"
          >
            {{ codeCountdown > 0 ? `${codeCountdown}s` : (sendingCode ? '发送中' : '获取验证码') }}
          </button>
        </div>
        <p class="q-code-hint">
          <van-icon name="info-o" size="11" />
          验证通过后，{{ tokenDays }} 天内再次查单无需验证码
        </p>
      </div>
      <van-button type="danger" round block :loading="loading" class="q-btn" @click="query">
        {{ queryBtnText }}
      </van-button>
    </section>

    <!-- 快捷服务（未查询时展示，替代原来的三步说明） -->
    <section v-if="!searched" class="quick-card">
      <h2 class="quick-title">快捷服务</h2>

      <a class="quick-item" :href="yhcxUrl" target="_blank" rel="noopener noreferrer">
        <span class="quick-icon">
          <van-icon name="idcard" size="18" />
        </span>
        <div class="quick-copy">
          <b>查询名下电话卡数量</b>
          <p>工信部「一证通查」，了解本人名下号码</p>
        </div>
        <van-icon name="arrow" size="12" class="quick-arrow" />
      </a>

      <div class="quick-provider">
        <div class="quick-sub">
          <b>运营商官方渠道</b>
          <span>登录后可查询办理订单</span>
        </div>
        <div class="provider-grid">
          <a
            v-for="p in providers"
            :key="p.name"
            class="provider"
            :href="p.url"
            target="_blank"
            rel="noopener noreferrer"
          >
            <b>{{ p.name }}</b>
            <span>前往官网 <van-icon name="arrow" size="10" /></span>
          </a>
        </div>
      </div>
    </section>

    <!-- 查询结果 -->
    <div v-if="searched" class="q-result">
      <div class="q-count">
        共 <b>{{ total }}</b> 条办理记录
        <span v-if="total > list.length" class="q-count-more">（展示最近 {{ list.length }} 条）</span>
      </div>

      <article v-for="o in list" :key="o.order_no" class="o-card" @click="openProgress(o)">
        <div class="o-head">
          <div class="o-cover">
            <img v-if="o.cover_img" :src="o.cover_img" :alt="o.product_title" />
            <van-icon v-else name="sim-card" size="24" />
          </div>
          <div class="o-main">
            <div class="o-title-row">
              <h3 class="o-title">{{ o.product_title || '号卡办理' }}</h3>
              <span class="o-tag" :class="tagClass(o)">{{ payTag(o) }}</span>
            </div>
            <p class="o-spec">{{ specText(o) }}</p>
            <div class="o-no">
              <span>{{ o.order_no }}</span>
              <button type="button" class="o-copy" @click.stop="copyNo(o.order_no)">复制</button>
            </div>
          </div>
        </div>

        <div class="o-meta">
          <span>下单时间 {{ o.created_at }}</span>
          <span v-if="o.express_no" class="o-express">{{ o.express_company || '快递' }} {{ o.express_no }}</span>
        </div>

        <div v-if="o.status === 4 || o.status === 5" class="o-error">
          订单未通过或处理异常，请联系店铺客服协助处理
        </div>

        <div class="o-foot">
          <span class="o-hint">{{ payHint(o) }}</span>
          <div class="o-ops">
            <button
              v-if="canPay(o)"
              type="button"
              class="o-pay"
              @click.stop="goPay(o)"
            >
              立即支付
            </button>
            <span class="o-detail">查看进度 <van-icon name="arrow" size="11" /></span>
          </div>
        </div>
      </article>

      <div v-if="!list.length" class="q-empty">
        <van-icon name="orders-o" size="36" />
        <p>未找到该手机号的订单</p>
        <span>请确认手机号与下单时填写的一致</span>
      </div>
    </div>

    <footer class="q-foot">
      <button type="button" class="q-service" @click="showService = true">
        <van-icon name="service-o" size="14" />
        查询不到订单？联系客服
      </button>
    </footer>

    <!-- 办理进度 -->
    <van-popup v-model:show="showProgress" position="bottom" round :style="{ maxHeight: '82%' }">
      <div class="sheet-head">
        <span>办理进度</span>
        <van-icon name="cross" size="16" @click="showProgress = false" />
      </div>

      <div v-if="progress" class="p-body">
        <div class="p-summary">
          <div class="p-name">{{ progress.order.product_title }}</div>
          <div class="p-no">
            <span>{{ progress.order.order_no }}</span>
            <button type="button" class="p-copy" @click="copyNo(progress.order.order_no)">复制</button>
          </div>
          <span class="p-status" :class="statusClass(progress.order.status)">
            {{ progress.order.statusText }}
          </span>
        </div>

        <div class="p-steps">
          <div v-for="s in progressSteps" :key="s.title" class="p-step" :class="s.state">
            <span class="dot" />
            <div>
              <b>{{ s.title }}</b>
              <span>{{ s.desc }}</span>
            </div>
          </div>
        </div>

        <div v-if="progress.order.status === 4 || progress.order.status === 5" class="p-alert">
          订单未通过或处理异常，请保持电话畅通，或联系店铺客服协助处理。
        </div>

        <div class="p-actions">
          <van-button plain round block class="p-service-btn" @click="openServiceFromProgress">
            联系客服
          </van-button>
        </div>
      </div>
    </van-popup>

    <!-- 联系客服 -->
    <van-popup v-model:show="showService" position="bottom" round>
      <div class="sheet-head">
        <span>联系客服</span>
        <van-icon name="cross" size="16" @click="showService = false" />
      </div>
      <div class="service-body">
        <img
          v-if="siteCfg.site_service_qr"
          :src="siteCfg.site_service_qr"
          class="service-qr"
          alt="客服二维码"
          @click="previewQr"
        />
        <div v-else class="service-placeholder">
          <van-icon name="service-o" size="40" />
          <p>客服二维码未配置</p>
        </div>
        <p class="service-contact">{{ siteCfg.site_contact || '请通过店铺页面联系客服' }}</p>
      </div>
    </van-popup>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { showImagePreview, showToast } from 'vant';
  import { queryOrders, orderProgress, fetchSiteConfig, SiteConfig, sendQueryCode, verifyQueryCode, getOrderAccess } from '../api';
  import { getCaptchaToken } from '../utils/captcha';
  import {
    getQueryToken, saveQueryAuth, readQueryAuth, getOrderToken, saveOrderToken,
  } from '../utils/orderAuth';

  const route = useRoute();
  const router = useRouter();
  const phone = ref('');
  const code = ref('');
  const list = ref<any[]>([]);
  const total = ref(0);
  const loading = ref(false);
  const needSms = ref(false);
  const smsEnabled = ref(false);
  const tokenDays = ref(30);
  const sendingCode = ref(false);
  const codeCountdown = ref(0);
  let codeTimer: number | undefined;
  const searched = ref(false);
  const showProgress = ref(false);
  const showService = ref(false);
  const progress = ref<any>(null);
  const siteCfg = ref<SiteConfig>({ ...(window.__SITE_CONFIG__ ?? {}) });

  /** 全国移动电话卡「一证通查」（中国信通院） */
  const yhcxUrl = 'https://getsimnum.caict.ac.cn/m/#/';

  /** 运营商官方查单地址（登录后查询订单 / 办理撤销） */
  const providers = [
    { name: '中国电信', url: 'https://pms.189.cn/cljy-ui/xshkzzfw/xshkzzfw_index?shopid=szs-ah&cmpid=szs-ah' },
    { name: '中国联通', url: 'https://m.10010.com/myorder/' },
    { name: '中国移动', url: 'https://dev.coc.10086.cn/coc/web/coc2020/cardqueryorder/' },
    { name: '中国广电', url: 'https://www.10099.com.cn/login.html' },
  ];

  const statusClass = (s: number) => {
    if (s === 2) return 'ing';
    if (s === 3) return 'ok';
    if (s === 4 || s === 5) return 'bad';
    return 'wait';
  };

  const statusHint = (o: any) => {
    if (o.status === 1) return '订单已提交，等待处理';
    if (o.status === 2) return '运营商审核中，请保持电话畅通';
    if (o.status === 3) return '订单已完成，可查看物流与激活状态';
    if (o.status === 4) return '订单未通过，请联系客服';
    if (o.status === 5) return '订单异常，请联系客服处理';
    return '';
  };

  /* -------- 待支付：以后端下发的支付截止时间为准 -------- */
  const now = ref(Date.now());
  let clockTimer: number | undefined;

  const isUnpaid = (o: any) => Number(o.pay_status) === 0
    && Number(o.pay_amount) > 0
    && Number(o.status) !== 4;

  const remainSeconds = (o: any): number | null => {
    if (!isUnpaid(o)) return null;
    const end = new Date(String(o.pay_expire_at ?? '').replace(/-/g, '/')).getTime();
    if (!Number.isFinite(end)) return null;
    return Math.max(0, Math.floor((end - now.value) / 1000));
  };

  const canPay = (o: any) => {
    const s = remainSeconds(o);
    return s !== null && s > 0 && Number(o.status) !== 4;
  };

  const fmtSeconds = (s: number) => {
    const m = Math.floor(s / 60);
    const sec = s % 60;
    return `${String(m).padStart(2, '0')}:${String(sec).padStart(2, '0')}`;
  };

  const payTag = (o: any) => {
    if (Number(o.pay_status) === 2) return '已退款';
    if (!isUnpaid(o)) return o.statusText || '';
    return canPay(o) ? '待付款' : '支付超时';
  };

  const tagClass = (o: any) => {
    if (Number(o.pay_status) === 2) return 'bad';
    if (isUnpaid(o)) return canPay(o) ? 'pay' : 'bad';
    return statusClass(o.status);
  };

  const payHint = (o: any) => {
    if (Number(o.pay_status) === 2) return '该订单已退款';
    const s = remainSeconds(o);
    if (s === null) return statusHint(o);
    if (s <= 0) return '支付已超时，请重新下单';
    return `待支付 ¥${Number(o.pay_amount).toFixed(2)} · 剩余 ${fmtSeconds(s)}`;
  };

  const goPay = async (o: any) => {
    let token = getOrderToken(o.order_no);
    if (!token) {
      const auth = readQueryAuth();
      if (!auth || auth.phone !== phone.value) {
        needSms.value = smsEnabled.value;
        showToast('请先验证手机号后再支付');
        return;
      }
      try {
        const r = await getOrderAccess(o.order_no, phone.value, auth.token);
        saveOrderToken(o.order_no, r.data.order_token, r.data.expires_at);
        token = r.data.order_token;
      } catch (e: any) {
        showToast(e.message || '获取支付权限失败');
        return;
      }
    }
    router.push({ name: 'pay', params: { orderNo: o.order_no } });
  };

  const feeText = (o: any) => {
    const fee = Number(o.monthly_fee ?? 0);
    if (!(fee > 0)) return '免费';
    return `¥${Number.isInteger(fee) ? fee : fee.toFixed(2)}/月`;
  };

  /** 卡片上的规格摘要：月租 · 通用 · 定向 · 通话 · 选号 */
  const specText = (o: any) => {
    const items = [feeText(o)];
    if (o.data_general) items.push(`${o.data_general}通用`);
    if (o.data_directional && parseFloat(o.data_directional) > 0) items.push(`${o.data_directional}定向`);
    if (o.voice_minutes) items.push(`${o.voice_minutes}通话`);
    if (o.select_number) items.push(`选号 ${o.select_number}`);
    return items.join(' · ');
  };

  const copyNo = async (no: string) => {
    try {
      await navigator.clipboard.writeText(no);
      showToast('订单号已复制');
    } catch {
      showToast('复制失败，请长按选择');
    }
  };

  const previewQr = () => {
    if (!siteCfg.value.site_service_qr) return;
    showImagePreview({ images: [siteCfg.value.site_service_qr], closeable: true });
  };

  const queryBtnText = computed(() => (smsEnabled.value && needSms.value ? '验证并查询' : '查询订单'));

  const sendCode = async () => {
    if (!/^1[3-9]\d{9}$/.test(phone.value)) {
      showToast('请输入正确的手机号');
      return;
    }
    sendingCode.value = true;
    try {
      const captchaToken = await getCaptchaToken();
      const res = await sendQueryCode(phone.value, captchaToken);
      showToast(res.data.msg || '验证码已发送');
      codeCountdown.value = 60;
      if (codeTimer) window.clearInterval(codeTimer);
      codeTimer = window.setInterval(() => {
        codeCountdown.value -= 1;
        if (codeCountdown.value <= 0 && codeTimer) {
          window.clearInterval(codeTimer);
          codeTimer = undefined;
        }
      }, 1000);
    } catch (e: any) {
      showToast(e.message || '验证码发送失败');
    } finally {
      sendingCode.value = false;
    }
  };

  const query = async () => {
    if (!/^1[3-9]\d{9}$/.test(phone.value)) {
      showToast('请输入正确的手机号');
      return;
    }
    let token = getQueryToken(phone.value);
    if (smsEnabled.value && !token && !needSms.value) {
      needSms.value = true;
    }
    if (smsEnabled.value && needSms.value) {
      if (!code.value) {
        showToast('请输入短信验证码');
        return;
      }
      loading.value = true;
      try {
        const v = await verifyQueryCode(phone.value, code.value);
        saveQueryAuth(v.data.phone, v.data.token, v.data.expires_at);
        token = v.data.token;
        code.value = '';
        needSms.value = false;
      } catch (e: any) {
        showToast(e.message || '验证失败');
        loading.value = false;
        return;
      }
    }
    loading.value = true;
    try {
      const res = await queryOrders(phone.value, token);
      list.value = res.data.list ?? [];
      total.value = Number(res.data.total ?? list.value.length);
      searched.value = true;
      needSms.value = false;
    } catch (e: any) {
      if (e?.code === 401 || e?.data?.need_sms) {
        needSms.value = smsEnabled.value;
        showToast('请先获取短信验证码');
      } else {
        showToast(e.message || '查询失败');
      }
    } finally {
      loading.value = false;
    }
  };

  const openProgress = async (o: any) => {
    try {
      const res = await orderProgress(o.order_no, phone.value, getQueryToken(phone.value));
      progress.value = res.data;
      showProgress.value = true;
    } catch (e: any) {
      if (e?.code === 401 || e?.data?.need_sms) {
        needSms.value = smsEnabled.value;
        showToast('验证已过期，请重新获取验证码');
      } else {
        showToast(e.message || '查询失败');
      }
    }
  };

  /** 客户视角的四步进度（不展示任何推送/上游内部信息） */
  const progressSteps = computed(() => {
    const o = progress.value?.order;
    if (!o) return [];
    const failed = o.status === 4 || o.status === 5;

    const audit = failed
      ? { state: 'bad', desc: '审核未通过，请联系客服' }
      : o.status >= 2
        ? { state: 'done', desc: '运营商已受理，正在审核' }
        : { state: 'wait', desc: '等待提交运营商' };

    const ship = o.express_no
      ? { state: 'done', desc: `${o.express_company || '快递'} ${o.express_no}` }
      : o.completed_at
        ? { state: 'done', desc: '已发货，等待签收' }
        : { state: 'wait', desc: '审核通过后安排发货' };

    const active = o.activation_time || Number(o.number_status) >= 2
      ? { state: 'done', desc: o.activation_time || o.numberText || '已激活' }
      : { state: 'wait', desc: '签收后按随卡说明激活' };

    return [
      { title: '提交申请', state: 'done', desc: o.created_at },
      { title: '运营商审核', ...audit },
      { title: '发货配送', ...ship },
      { title: '激活使用', ...active },
    ];
  });

  const openServiceFromProgress = () => {
    showProgress.value = false;
    showService.value = true;
  };

  onMounted(async () => {
    document.title = '订单查询';
    clockTimer = window.setInterval(() => {
      now.value = Date.now();
    }, 1000);
    try {
      const cfg = await fetchSiteConfig();
      if (cfg) {
        siteCfg.value = cfg;
        smsEnabled.value = !!cfg.order_query?.enabled;
        tokenDays.value = Number(cfg.order_query?.token_days ?? 30);
      }
    } catch {
      /* 静默：客服信息拿不到不影响查单 */
    }
    const initial = route.query.phone
      ? String(route.query.phone)
      : (sessionStorage.getItem('lastOrderPhone') ?? '');
    if (initial) {
      phone.value = initial;
      if (smsEnabled.value && !getQueryToken(initial)) {
        needSms.value = true;
      } else {
        query();
      }
    }
  });

  onBeforeUnmount(() => {
    if (clockTimer) window.clearInterval(clockTimer);
    if (codeTimer) window.clearInterval(codeTimer);
  });
</script>

<style scoped>
.query {
  min-height: 100vh;
  padding-bottom: calc(24px + env(safe-area-inset-bottom));
  background: var(--bg);
}

/* ---------- 导航客服 ---------- */
.nav-service {
  display: flex;
  padding: 10px;
  color: var(--ink);
}

/* ---------- 头部与查询卡 ---------- */
.q-head {
  padding: 20px 18px 6px;
  background: var(--bg);
}

.q-head h1 {
  display: flex;
  align-items: center;
  gap: 7px;
  margin: 0;
  color: var(--ink);
  font-size: 20px;
  font-weight: 700;
  line-height: 28px;
}

.q-head h1::before {
  content: '';
  width: 3px;
  height: 17px;
  border-radius: 2px;
  background: linear-gradient(180deg, var(--brand), #f6a15f);
}

.q-head p {
  margin: 5px 0 0;
  color: var(--muted);
  font-size: 11.5px;
  line-height: 17px;
}

.q-card {
  margin: 12px var(--gutter) 0;
  padding: 16px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.q-input-wrap {
  display: flex;
  align-items: center;
  gap: 8px;
  height: 46px;
  padding: 0 13px;
  border-radius: 10px;
  background: #f7f8fa;
}

.q-input {
  flex: 1;
  min-width: 0;
  border: 0;
  outline: none;
  background: transparent;
  color: var(--ink);
  font-family: inherit;
  font-size: 16px;
  letter-spacing: 1px;
}

.q-input::placeholder {
  color: var(--faint);
  font-size: 12.5px;
  letter-spacing: 0;
}

.q-clear {
  display: flex;
  flex: 0 0 20px;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  border: 0;
  border-radius: 50%;
  background: #dcdee0;
  color: #fff;
}

.q-btn {
  height: 44px;
  margin-top: 12px;
  border: 0;
  font-size: 14px;
  font-weight: 600;
}

.q-code-wrap { margin-top: 10px; }
.q-code {
  display: flex;
  align-items: center;
  gap: 8px;
  height: 44px;
  padding: 0 13px;
  border-radius: 10px;
  background: #f7f8fa;
}
.q-code-input {
  flex: 1;
  min-width: 0;
  border: 0;
  outline: none;
  background: transparent;
  color: var(--ink);
  font-family: inherit;
  font-size: 16px;
  letter-spacing: 2px;
}
.q-code-input::placeholder {
  color: var(--faint);
  font-size: 12.5px;
  letter-spacing: 0;
}
.q-code-send {
  flex: 0 0 auto;
  border: 0;
  background: transparent;
  color: var(--brand);
  font-size: 12.5px;
  font-weight: 600;
}
.q-code-send:disabled { color: var(--faint); }
.q-code-hint {
  display: flex;
  align-items: center;
  gap: 4px;
  margin: 6px 2px 0;
  color: var(--faint);
  font-size: 10.5px;
}

/* ---------- 快捷服务 ---------- */
.quick-card {
  margin: 12px var(--gutter) 0;
  padding: 16px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.quick-title {
  display: flex;
  align-items: center;
  gap: 7px;
  margin: 0 0 12px;
  color: var(--ink);
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
}

.quick-title::before {
  content: '';
  width: 3px;
  height: 14px;
  border-radius: 2px;
  background: linear-gradient(180deg, var(--brand), #f6a15f);
}

.quick-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 11px 12px;
  border: 1px solid var(--line);
  border-radius: 10px;
  background: #fafbfc;
  text-decoration: none;
}

.quick-icon {
  display: flex;
  flex: 0 0 36px;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  border-radius: 9px;
  background: var(--brand-soft);
  color: var(--brand);
}

.quick-copy {
  flex: 1;
  min-width: 0;
}

.quick-copy b {
  display: block;
  color: var(--ink);
  font-size: 12.5px;
  font-weight: 600;
  line-height: 18px;
}

.quick-copy p {
  margin: 2px 0 0;
  color: var(--muted);
  font-size: 10.5px;
  line-height: 15px;
}

.quick-arrow {
  flex: 0 0 auto;
  color: var(--faint);
}

.quick-provider {
  margin-top: 14px;
}

.quick-sub {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: 4px 10px;
}

.quick-sub b {
  color: var(--ink);
  font-size: 12.5px;
  font-weight: 600;
}

.quick-sub span {
  color: var(--muted);
  font-size: 10px;
}

.provider-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
  margin-top: 9px;
}

.provider {
  display: flex;
  flex-direction: column;
  gap: 5px;
  padding: 10px;
  border: 1px solid var(--line);
  border-radius: 9px;
  background: #fff;
  text-decoration: none;
}

.provider b {
  color: var(--ink);
  font-size: 12px;
  font-weight: 600;
}

.provider span {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  color: var(--brand);
  font-size: 10.5px;
  line-height: 15px;
}

/* ---------- 结果列表 ---------- */
.q-result {
  padding: 16px var(--gutter) 0;
}

.q-count {
  padding: 0 2px 9px;
  color: var(--muted);
  font-size: 11px;
}

.q-count b {
  color: var(--ink);
  font-weight: 600;
}
.q-count-more {
  color: var(--faint);
  font-size: 10.5px;
}

.o-card {
  margin-bottom: 10px;
  padding: 14px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.o-head {
  display: flex;
  gap: 11px;
}

.o-cover {
  display: flex;
  flex: 0 0 64px;
  align-items: center;
  justify-content: center;
  width: 64px;
  height: 64px;
  overflow: hidden;
  border-radius: 9px;
  background: #f3f5f9;
  color: var(--faint);
}

.o-cover img {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.o-main {
  flex: 1;
  min-width: 0;
}

.o-title-row {
  display: flex;
  align-items: flex-start;
  gap: 8px;
}

.o-title {
  display: -webkit-box;
  flex: 1;
  min-width: 0;
  margin: 0;
  overflow: hidden;
  color: var(--ink);
  font-size: 13px;
  font-weight: 600;
  line-height: 18px;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.o-tag {
  flex: 0 0 auto;
  padding: 1px 7px;
  border-radius: 4px;
  font-size: 10px;
  font-weight: 500;
  line-height: 16px;
}

.o-tag.wait { color: #a86500; background: #fff5e6; }
.o-tag.ing { color: #2456c7; background: #edf4ff; }
.o-tag.ok { color: #0f9462; background: rgba(18, 183, 106, 0.1); }
.o-tag.bad { color: #d33; background: rgba(221, 51, 51, 0.09); }
.o-tag.pay { color: #c0392b; background: #fff1eb; }

.o-spec {
  margin: 3px 0 0;
  overflow: hidden;
  color: var(--muted);
  font-size: 10.5px;
  line-height: 15px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.o-no {
  display: flex;
  align-items: center;
  gap: 3px;
  margin-top: 4px;
  color: var(--faint);
  font-size: 10px;
  line-height: 14px;
  font-variant-numeric: tabular-nums;
}

.o-copy {
  padding: 0 2px;
  border: 0;
  background: none;
  color: var(--muted);
  font-size: 10px;
  line-height: 14px;
}

.o-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 5px 12px;
  margin-top: 10px;
  padding-top: 9px;
  border-top: 1px solid var(--line);
  color: var(--muted);
  font-size: 10.5px;
  line-height: 15px;
}

.o-express {
  color: var(--text);
}

.o-error {
  margin-top: 8px;
  padding: 7px 9px;
  border-radius: 6px;
  background: rgba(221, 51, 51, 0.06);
  color: #c0392b;
  font-size: 10.5px;
  line-height: 15px;
}

.o-foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-top: 10px;
}

.o-hint {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--muted);
  font-size: 10.5px;
  line-height: 15px;
  white-space: nowrap;
  text-overflow: ellipsis;
}

.o-detail {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 2px;
  color: var(--brand);
  font-size: 11px;
  font-weight: 500;
}

.o-ops {
  display: flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 10px;
}

.o-pay {
  height: 26px;
  padding: 0 11px;
  border: 0;
  border-radius: 13px;
  background: var(--brand);
  color: #fff;
  font-size: 11px;
  font-weight: 600;
  line-height: 1;
}

.q-empty {
  padding: 44px 0 32px;
  text-align: center;
  color: var(--faint);
}

.q-empty p {
  margin: 10px 0 4px;
  color: var(--ink);
  font-size: 13px;
}

.q-empty span {
  color: var(--muted);
  font-size: 10.5px;
}

.q-foot {
  padding: 10px 24px 0;
  text-align: center;
}

.q-service {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 6px 12px;
  border: 0;
  background: none;
  color: var(--muted);
  font-size: 10.5px;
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

.p-body {
  max-height: 70vh;
  overflow-y: auto;
  padding: 16px 18px calc(20px + env(safe-area-inset-bottom));
}

.p-summary {
  position: relative;
  padding: 13px 14px;
  border-radius: 11px;
  background: #f7f8fa;
}

.p-name {
  padding-right: 64px;
  color: var(--ink);
  font-size: 13px;
  font-weight: 600;
  line-height: 18px;
}

.p-no {
  display: flex;
  align-items: center;
  gap: 5px;
  margin-top: 3px;
  color: var(--muted);
  font-size: 10.5px;
}

.p-copy {
  padding: 0 2px;
  border: 0;
  background: none;
  color: var(--muted);
  font-size: 10px;
  line-height: 14px;
}

.p-status {
  position: absolute;
  top: 13px;
  right: 14px;
  padding: 2px 8px;
  border-radius: 4px;
  font-size: 10px;
  font-weight: 500;
}

.p-status.wait { color: #a86500; background: #fff5e6; }
.p-status.ing { color: #2456c7; background: #edf4ff; }
.p-status.ok { color: #0f9462; background: rgba(18, 183, 106, 0.12); }
.p-status.bad { color: #d33; background: rgba(221, 51, 51, 0.1); }

.p-steps {
  margin-top: 17px;
}

.p-step {
  position: relative;
  display: flex;
  gap: 10px;
  padding-bottom: 16px;
}

.p-step:last-child {
  padding-bottom: 0;
}

.p-step::before {
  content: '';
  position: absolute;
  top: 12px;
  bottom: 0;
  left: 4px;
  width: 1px;
  background: var(--line);
}

.p-step:last-child::before {
  display: none;
}

.p-step .dot {
  flex: 0 0 9px;
  width: 9px;
  height: 9px;
  margin-top: 4px;
  border: 2px solid #dcdee0;
  border-radius: 50%;
  background: #fff;
}

.p-step.done .dot {
  border-color: #12b76a;
  background: #12b76a;
}

.p-step.bad .dot {
  border-color: #d33;
  background: #d33;
}

.p-step b {
  display: block;
  color: var(--muted);
  font-size: 12px;
  font-weight: 500;
  line-height: 17px;
}

.p-step.done b {
  color: var(--ink);
  font-weight: 600;
}

.p-step.bad b {
  color: #d33;
  font-weight: 600;
}

.p-step span {
  color: var(--muted);
  font-size: 10.5px;
  line-height: 16px;
}

.p-alert {
  margin-top: 16px;
  padding: 10px 12px;
  border-radius: 8px;
  background: rgba(221, 51, 51, 0.06);
  color: #c0392b;
  font-size: 11px;
  line-height: 17px;
}

.p-actions {
  margin-top: 18px;
}

.p-service-btn {
  height: 42px;
  border-color: var(--line);
  color: var(--text);
  font-size: 13px;
}

/* ---------- 客服弹层 ---------- */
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
</style>
