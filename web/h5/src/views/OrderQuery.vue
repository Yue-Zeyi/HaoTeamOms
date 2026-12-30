<template>
  <div class="query">
    <van-nav-bar title="订单查询" :left-arrow="showBack" :fixed="true" placeholder :border="false" @click-left="goBackOrShop(router)">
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
              <h3 class="o-title">{{ o.product_title || (o.product_type === 'device' ? '设备订单' : o.product_type === 'broadband' ? '宽带办理' : '号卡办理') }}</h3>
              <span class="o-tag" :class="tagClass(o)">{{ payTag(o) }}</span>
            </div>
            <div v-if="productSummary(o)" class="o-spec">{{ productSummary(o) }}</div>
            <div v-if="o.spec_name" class="o-spec-name">
              已选规格：{{ o.spec_name }}<span v-if="o.spec_desc"> · {{ o.spec_desc }}</span>
            </div>
            <div v-if="o.receiver_name || o.receiver_phone_masked" class="o-person">
              办理人：{{ o.receiver_name || '—' }} · {{ o.receiver_phone_masked || '—' }}
            </div>
            <div class="o-order-line">
              <span class="o-no">订单号：{{ o.order_no }}</span>
              <span class="o-time">{{ o.created_at }}</span>
            </div>
          </div>
        </div>

        <div
          v-if="o.express_no"
          class="o-logistics"
          @click.stop="openLogistics(o)"
        >
          <div class="o-logistics-main">
            <span class="o-logistics-icon"><van-icon name="logistics" size="15" /></span>
            <span class="o-logistics-company">{{ o.express_company || '快递' }}</span>
            <span class="o-logistics-no">{{ o.express_no }}</span>
            <span
              v-if="o.logisticsStatusText"
              class="o-logistics-status"
              :class="logisticsStatusClass(o)"
            >{{ o.logisticsStatusText }}</span>
          </div>
          <span class="o-logistics-more">查看物流 <van-icon name="arrow" size="10" /></span>
        </div>

        <div v-if="o.reject_reason" class="o-error">
          <b>异常原因：</b>{{ o.reject_reason }}
        </div>
        <div v-else-if="o.status === 4 || o.status === 5" class="o-error">
          订单未通过或处理异常，请联系店铺客服协助处理
        </div>

        <div v-if="o.refund && o.refund.statusText" class="o-refund" :class="`is-${o.refund.status}`">
          <div class="o-refund-head">
            <span>退款申请</span>
            <b>{{ o.refund.statusText }}</b>
          </div>
          <p v-if="o.refund.rejectReason" class="o-refund-reason">拒绝原因：{{ o.refund.rejectReason }}</p>
          <p v-else-if="o.refund.reasonText" class="o-refund-reason">{{ o.refund.reasonText }}</p>
          <p v-if="o.refund.reviewedAt" class="o-refund-reason">审核时间：{{ o.refund.reviewedAt }}</p>
          <p v-if="o.refund.refundedAt" class="o-refund-reason">退款时间：{{ o.refund.refundedAt }}</p>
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
            <button
              v-if="o.refund && o.refund.canApply"
              type="button"
              class="o-refund-btn"
              @click.stop="openRefund(o)"
            >
              申请退款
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
          <div v-if="progress.order.receiver_name || progress.order.receiver_phone_masked" class="p-person">
            办理人：{{ progress.order.receiver_name || '—' }} · {{ progress.order.receiver_phone_masked || '—' }}
          </div>
          <div v-if="productSummary(progress.order)" class="p-spec">{{ productSummary(progress.order) }}</div>
          <div v-if="progress.order.spec_name" class="p-spec-name">
            已选规格：{{ progress.order.spec_name }}<span v-if="progress.order.spec_desc"> · {{ progress.order.spec_desc }}</span>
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

        <div v-if="progress.order.reject_reason" class="p-alert">
          <b>异常原因：</b>{{ progress.order.reject_reason }}
        </div>
        <div v-else-if="progress.order.status === 4 || progress.order.status === 5" class="p-alert">
          订单未通过或处理异常，请保持电话畅通，或联系店铺客服协助处理。
        </div>

        <div
          v-if="progress.order.refund && progress.order.refund.statusText"
          class="o-refund p-refund"
          :class="`is-${progress.order.refund.status}`"
        >
          <div class="o-refund-head">
            <span>退款申请</span>
            <b>{{ progress.order.refund.statusText }}</b>
          </div>
          <p v-if="progress.order.refund.rejectReason" class="o-refund-reason">
            拒绝原因：{{ progress.order.refund.rejectReason }}
          </p>
          <p v-else-if="progress.order.refund.reasonText" class="o-refund-reason">
            {{ progress.order.refund.reasonText }}
          </p>
          <p v-if="progress.order.refund.appliedAt" class="o-refund-reason">
            申请时间：{{ progress.order.refund.appliedAt }}
          </p>
          <p v-if="progress.order.refund.reviewedAt" class="o-refund-reason">
            审核时间：{{ progress.order.refund.reviewedAt }}
          </p>
          <p v-if="progress.order.refund.refundedAt" class="o-refund-reason">
            退款时间：{{ progress.order.refund.refundedAt }}
          </p>
          <p v-if="progress.order.refund.applyHint && !progress.order.refund.canApply" class="o-refund-reason">
            {{ progress.order.refund.applyHint }}
          </p>
        </div>
        <div
          v-else-if="progress.order.refund && progress.order.refund.applyHint && !progress.order.refund.canApply"
          class="p-refund-hint"
        >
          {{ progress.order.refund.applyHint }}
        </div>

        <div class="p-actions">
          <van-button
            v-if="progress.order.refund && progress.order.refund.canApply"
            round
            block
            type="primary"
            class="p-refund-btn"
            @click="openRefund(progress.order)"
          >
            申请退款
          </van-button>
          <van-button
            v-if="progress.order.express_no"
            plain
            round
            block
            class="p-service-btn p-logistics-btn"
            @click="openLogistics(progress.order)"
          >
            查看物流轨迹<span v-if="progress.order.logisticsStatusText"> · {{ progress.order.logisticsStatusText }}</span>
          </van-button>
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
        <p class="service-contact is-copy" @click="copyServiceContact(siteCfg.site_contact)">{{ siteCfg.site_contact || '请通过店铺页面联系客服' }}</p>
        <p v-if="siteCfg.site_service_qr || siteCfg.site_contact" class="service-tip">长按二维码识别，或点击联系方式复制</p>
      </div>
    </van-popup>

    <!-- 物流轨迹 -->
    <van-popup v-model:show="showLogistics" position="bottom" round :style="{ maxHeight: '84%' }">
      <div class="sheet-head">
        <span>物流轨迹</span>
        <van-icon name="cross" size="16" @click="showLogistics = false" />
      </div>

      <div class="lg-body">
        <div v-if="logisticsLoading" class="lg-loading">
          <van-loading size="22" vertical>正在查询物流…</van-loading>
        </div>

        <template v-else-if="logisticsData">
          <div class="lg-summary">
            <div class="lg-head">
              <div class="lg-logo">
                <img
                  v-if="logisticsData.logo"
                  :src="logisticsData.logo"
                  alt=""
                  @error="onLogisticsLogoError"
                />
                <span v-else>{{ (logisticsData.company || '快').slice(0, 1) }}</span>
              </div>
              <div class="lg-company">{{ logisticsData.company || '快递查询' }}</div>
              <button
                type="button"
                class="lg-copy"
                @click="copyNo(logisticsData.express_no)"
              >复制单号</button>
            </div>
            <div class="lg-no">{{ logisticsData.express_no }}</div>
            <div class="lg-meta">
              <span v-if="logisticsData.statusText" class="lg-status">{{ logisticsData.statusText }}</span>
              <span class="lg-source">
                {{ logisticsData.source === 'subscription' ? '物流订阅推送' : '实时查询' }}
              </span>
              <span v-if="logisticsData.updated_at" class="lg-time">{{ logisticsData.updated_at }}</span>
            </div>
          </div>

          <div v-if="logisticsData.traces && logisticsData.traces.length" class="lg-traces">
            <div
              v-for="(t, i) in logisticsData.traces"
              :key="i"
              class="lg-trace"
              :class="{ 'is-latest': i === 0 }"
            >
              <div class="lg-axis"><span /></div>
              <div class="lg-content">
                <div class="lg-trace-head">
                  <b>{{ traceTime(t) }}</b>
                  <span v-if="i === 0">最新</span>
                </div>
                <p>{{ traceText(t) }}</p>
              </div>
            </div>
          </div>
          <van-empty v-else description="暂无物流轨迹" />
        </template>

        <van-empty v-else :description="logisticsError || '暂无物流信息'" />
      </div>
    </van-popup>

    <!-- 申请退款 -->
    <van-popup v-model:show="showRefund" position="bottom" round :style="{ maxHeight: '88%' }">
      <div class="sheet-head">
        <span>申请退款</span>
        <van-icon name="cross" size="16" @click="showRefund = false" />
      </div>
      <div v-if="refundOrder" class="refund-body">
        <div class="refund-summary">
          <div class="refund-product">{{ refundOrder.product_title || refundOrder.title || '订单退款' }}</div>
          <div class="refund-amount">
            退款金额
            <b>¥{{ Number(refundOrder.refund?.amount ?? refundOrder.pay_amount ?? 0).toFixed(2) }}</b>
          </div>
          <p>审核通过后原路退回；退款成功后订单可能终止，请确认后再提交。</p>
        </div>

        <div class="refund-label">退款原因</div>
        <van-radio-group v-model="refundForm.reasonCode">
          <van-cell-group inset>
            <van-cell
              v-for="r in refundReasons"
              :key="r.code"
              :title="r.label"
              clickable
              @click="refundForm.reasonCode = r.code"
            >
              <template #right-icon>
                <van-radio :name="r.code" />
              </template>
            </van-cell>
          </van-cell-group>
        </van-radio-group>

        <div class="refund-label">补充说明</div>
        <div class="refund-field">
          <van-field
            v-model="refundForm.reasonText"
            type="textarea"
            rows="3"
            maxlength="500"
            show-word-limit
            :placeholder="refundForm.reasonCode === 'other' ? '请填写退款说明（必填）' : '选填，最多 500 字'"
          />
        </div>

        <div class="refund-actions">
          <van-button round block type="primary" :loading="refundSubmitting" @click="submitRefund">
            提交退款申请
          </van-button>
        </div>
      </div>
    </van-popup>

    <StoreBottomNav active="orders" />
  </div>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { showImagePreview, showToast } from 'vant';
  import {
    queryOrders, orderProgress, fetchSiteConfig, SiteConfig, sendQueryCode, verifyQueryCode,
    getOrderAccess, applyRefund, orderLogistics,
  } from '../api';
  import { getCaptchaToken } from '../utils/captcha';
  import { canShowBack, goBackOrShop, savedShopNav } from '../utils/promo';
  import { copyServiceContact } from '../utils/service';
  import { setPageSeo } from '../utils/seo';
  import { writeClipboard } from '../utils/clipboard';
  import { productBandwidthText, productDirectionalText, productFlowText, productMonthlyText, productPricePeriod, productVoiceText } from '../utils/productView';
  import StoreBottomNav from '../components/StoreBottomNav.vue';
  import {
    getQueryToken, saveQueryAuth, readQueryAuth, getOrderToken, saveOrderToken,
  } from '../utils/orderAuth';

  const route = useRoute();
  const router = useRouter();
  const showBack = canShowBack();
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
  const showRefund = ref(false);
  const refundOrder = ref<any>(null);
  const refundSubmitting = ref(false);
  const refundForm = reactive({ reasonCode: '', reasonText: '' });
  const showLogistics = ref(false);
  const logisticsLoading = ref(false);
  const logisticsData = ref<any>(null);
  const logisticsError = ref('');
  const refundReasons = computed(() => {
    const base = [
      { code: 'not_wanted', label: '不想要了' },
      { code: 'info_error', label: '信息填写错误' },
      { code: 'long_wait', label: '长时间未发货' },
      { code: 'audit_failed', label: '运营商审核不通过' },
      { code: 'duplicate', label: '重复下单' },
      { code: 'agreed', label: '客服协商一致' },
      { code: 'other', label: '其他' },
    ];
    return refundOrder.value?.product_type === 'device'
      ? base.filter((r) => r.code !== 'audit_failed')
      : base;
  });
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
    const device = o.product_type === 'device';
    const broadband = o.product_type === 'broadband';
    if (Number(o.pay_status) === 3) return '支付失败，请重新下单或联系客服';
    if (o.status === 1) return '订单已提交，等待处理';
    if (o.status === 2) {
      if (device) return '订单已确认，正在备货';
      return broadband ? '运营商正审核派单，请保持电话畅通' : '运营商审核中，请保持电话畅通';
    }
    if (o.status === 3) {
      if (device) return '订单已完成，可查看物流信息';
      return broadband ? '宽带已开通，感谢您的信任' : '订单已完成，可查看物流与激活状态';
    }
    if (o.status === 4) return '订单未通过，请联系客服';
    if (o.status === 5) return '订单异常，请联系客服处理';
    return '';
  };

  /** 订单卡片/进度里的产品快照摘要（与下单时一致，不随后续改价变化） */
  const productSummary = (o: any): string => {
    if (!o) return '';
    // 有规格订单只显示规格信息，避免与商品级旧参数冲突（规格详情单独一行展示）
    if (o.spec_name) return '';
    const parts: string[] = [];
    const price = Number(o.sale_price ?? 0);
    if (o.product_type === 'device') {
      if (price > 0) parts.push(`¥${price.toFixed(2).replace(/\.?0+$/, '')}`);
      return parts.join(' · ');
    }
    const monthly = productMonthlyText(o);
    if (monthly !== '—') parts.push(`${monthly}/${productPricePeriod(o)}`);
    if (o.product_type === 'broadband') {
      const bw = productBandwidthText(o);
      if (bw !== '—') parts.push(bw);
      if (Number(o.is_converged ?? 0) === 1) {
        const flow = productFlowText(o);
        const dir = productDirectionalText(o);
        const voice = productVoiceText(o);
        if (flow !== '—') parts.push(`${flow}通用`);
        if (dir !== '—') parts.push(`${dir}定向`);
        if (voice !== '—') parts.push(`${voice}通话`);
      }
    } else {
      const flow = productFlowText(o);
      const dir = productDirectionalText(o);
      const voice = productVoiceText(o);
      if (flow !== '—') parts.push(`${flow}通用`);
      if (dir !== '—') parts.push(`${dir}定向`);
      if (voice !== '—') parts.push(`${voice}通话`);
    }
    if (price > 0) parts.push(`需付¥${price.toFixed(2).replace(/\.?0+$/, '')}`);
    return parts.join(' · ');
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
    const rs = o.refund?.status;
    if (rs === 'pending') return '退款审核中';
    if (rs === 'processing') return '退款中';
    if (rs === 'failed') return '退款失败';
    if (rs === 'rejected') return '退款被拒';
    if (Number(o.pay_status) === 2) return '已退款';
    if (Number(o.pay_status) === 3) return '支付失败';
    if (!isUnpaid(o)) return o.statusText || '';
    return canPay(o) ? '待付款' : '支付超时';
  };

  const tagClass = (o: any) => {
    const rs = o.refund?.status;
    if (rs === 'rejected' || rs === 'failed') return 'bad';
    if (rs === 'pending' || rs === 'processing') return 'ing';
    if (Number(o.pay_status) === 2 || Number(o.pay_status) === 3) return 'bad';
    if (isUnpaid(o)) return canPay(o) ? 'pay' : 'bad';
    return statusClass(o.status);
  };

  const payHint = (o: any) => {
    const rs = o.refund?.status;
    if (rs === 'pending') return '退款申请审核中';
    if (rs === 'processing') return '退款处理中，请耐心等待';
    if (rs === 'failed') return '退款处理失败，请联系客服';
    if (rs === 'rejected') return '退款申请未通过';
    if (Number(o.pay_status) === 2) return '该订单已退款';
    if (Number(o.pay_status) === 3) return '支付失败，请重新下单或联系客服';
    const s = remainSeconds(o);
    if (s === null) return statusHint(o);
    if (s <= 0) return '支付已超时，请重新下单';
    return `待支付 ¥${Number(o.pay_amount).toFixed(2)} · 剩余 ${fmtSeconds(s)}`;
  };

  const goPay = async (o: any) => {
    const token = await ensureOrderToken(o);
    if (!token) return;
    router.push({ name: 'pay', params: { orderNo: o.order_no } });
  };

  /**
   * 获取单订单访问令牌（支付/退款共用）
   *
   * 查单验证关闭时，后端允许只凭手机号换 token；不能因为本地没有
   * readQueryAuth 就阻断支付/退款。
   */
  const ensureOrderToken = async (o: any): Promise<string> => {
    const existing = getOrderToken(o.order_no);
    if (existing) return existing;
    if (!/^1[3-9]\d{9}$/.test(phone.value)) {
      showToast('请输入下单手机号');
      return '';
    }
    const auth = readQueryAuth();
    const queryToken = auth && auth.phone === phone.value ? auth.token : getQueryToken(phone.value);
    try {
      const r = await getOrderAccess(o.order_no, phone.value, queryToken || '');
      saveOrderToken(o.order_no, r.data.order_token, r.data.expires_at);
      return r.data.order_token;
    } catch (e: any) {
      if (e?.code === 401 || e?.data?.need_sms) {
        needSms.value = smsEnabled.value;
        showToast('请先验证手机号');
      } else {
        showToast(e.message || '查询权限已失效，请重新验证手机号');
      }
      return '';
    }
  };

  const openRefund = (o: any) => {
    refundOrder.value = o;
    refundForm.reasonCode = '';
    refundForm.reasonText = '';
    showRefund.value = true;
  };

  const submitRefund = async () => {
    if (!refundOrder.value) return;
    if (!refundForm.reasonCode) {
      showToast('请选择退款原因');
      return;
    }
    if (refundForm.reasonCode === 'other' && !refundForm.reasonText.trim()) {
      showToast('请填写退款说明');
      return;
    }
    const order = refundOrder.value;
    refundSubmitting.value = true;
    try {
      const token = await ensureOrderToken(order);
      if (!token) return;
      await applyRefund(token, refundForm.reasonCode, refundForm.reasonText.trim());
      showToast('退款申请已提交，请等待审核');
      showRefund.value = false;
      await query();
      if (showProgress.value && progress.value?.order?.order_no === order.order_no) {
        const r = await orderProgress(order.order_no, phone.value, getQueryToken(phone.value));
        progress.value = r.data;
      }
    } catch (e: any) {
      showToast(e.message || '提交失败，请稍后再试');
    } finally {
      refundSubmitting.value = false;
    }
  };

  const openLogistics = async (o: any) => {
    showLogistics.value = true;
    logisticsLoading.value = true;
    logisticsData.value = null;
    logisticsError.value = '';
    try {
      const token = getOrderToken(o.order_no) || getQueryToken(phone.value);
      const res = await orderLogistics(o.order_no, phone.value, token);
      logisticsData.value = res.data;
    } catch (e: any) {
      logisticsError.value = e.message || '物流查询失败，请稍后再试';
    } finally {
      logisticsLoading.value = false;
    }
  };

  const traceTime = (t: any) => String(t?.time || t?.ftime || t?.datetime || t?.date || '');
  const traceText = (t: any) => String(t?.context || t?.desc || t?.status || t?.remark || '');
  const onLogisticsLogoError = () => {
    if (logisticsData.value) logisticsData.value.logo = '';
  };

  const logisticsStatusClass = (o: any) => {
    const s = String(o?.logisticsStatusText || '');
    if (/问题|退回|拒收|异常|失败|破损|滞留/.test(s)) return 'is-bad';
    if (/签收|取件/.test(s)) return 'is-ok';
    return '';
  };

  const copyNo = async (no: string) => {
    const ok = await writeClipboard(no);
    showToast(ok ? '订单号已复制' : '复制失败，请长按选择');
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
    const device = o.product_type === 'device';
    const broadband = o.product_type === 'broadband';

    if (broadband) {
      const audit = failed
        ? { state: 'bad', desc: '审核未通过，请联系客服' }
        : o.status >= 2
          ? { state: 'done', desc: '运营商已受理，正在审核派单' }
          : { state: 'wait', desc: '等待运营商审核' };
      const install = o.status >= 3
        ? { state: 'done', desc: '运营商已安排安装或已开通' }
        : o.status >= 2
          ? { state: 'wait', desc: '审核通过后安排装维人员联系上门' }
          : { state: 'wait', desc: '审核通过后预约上门安装' };
      const active = Number(o.active_status) === 2
        ? { state: 'done', desc: o.activeText || '已开通' }
        : o.status >= 3
          ? { state: 'done', desc: '宽带已开通' }
          : { state: 'wait', desc: '安装完成后即可开通使用' };
      return [
        { title: '提交申请', state: 'done', desc: o.created_at },
        { title: '审核派单', ...audit },
        { title: '上门安装', ...install },
        { title: '开通使用', ...active },
      ];
    }

    if (device) {
      const confirm = failed
        ? { state: 'bad', desc: '订单未通过，请联系客服' }
        : o.status >= 2
          ? { state: 'done', desc: '订单已确认，正在备货' }
          : { state: 'wait', desc: '等待订单确认' };
      const ship = o.express_no
        ? { state: 'done', desc: `${o.express_company || '快递'} ${o.express_no}` }
        : o.completed_at
          ? { state: 'done', desc: '已发货，等待签收' }
          : { state: 'wait', desc: '确认后安排发货' };
      const used = Number(o.ship_status) >= 3
        ? { state: 'done', desc: '已签收' }
        : o.express_no || o.completed_at
          ? { state: 'wait', desc: '签收后即可使用' }
          : { state: 'wait', desc: '发货后签收使用' };
      return [
        { title: '提交申请', state: 'done', desc: o.created_at },
        { title: '订单确认', ...confirm },
        { title: '发货配送', ...ship },
        { title: '签收使用', ...used },
      ];
    }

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

    const active = o.activation_time || Number(o.active_status) === 2
      ? { state: 'done', desc: o.activation_time || o.activeText || '已激活' }
      : { state: 'wait', desc: '签收后激活使用，如有问题请及时点击下方联系客服咨询' };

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
    setPageSeo({ title: '订单查询', noindex: true });
    clockTimer = window.setInterval(() => {
      now.value = Date.now();
    }, 1000);
    try {
      const cfg = await fetchSiteConfig(savedShopNav().user || undefined);
      if (cfg) {
        siteCfg.value = cfg;
        smsEnabled.value = !!cfg.order_query?.enabled && cfg.order_query?.sms_available !== false;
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
  padding-bottom: calc(84px + env(safe-area-inset-bottom));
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
  margin-top: 3px;
  color: var(--muted);
  font-size: 10.5px;
  line-height: 16px;
  word-break: break-word;
}

.o-person {
  margin-top: 4px;
  color: var(--muted);
  font-size: 11px;
  line-height: 16px;
}

.o-order-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 3px 8px;
  margin-top: 3px;
  color: var(--faint);
  font-size: 10px;
  line-height: 14px;
  font-variant-numeric: tabular-nums;
}

.o-time {
  white-space: nowrap;
}

.o-time::before {
  margin-right: 3px;
  content: '·';
}

.o-no {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  white-space: nowrap;
}

.o-logistics {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-top: 9px;
  padding: 9px 10px;
  border-radius: 8px;
  background: linear-gradient(90deg, rgba(37, 99, 235, 0.06), rgba(37, 99, 235, 0.02));
  cursor: pointer;
}

.o-logistics-main {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 6px;
}

.o-logistics-icon {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  color: var(--brand);
}

.o-logistics-company {
  flex: 0 0 auto;
  color: var(--ink);
  font-size: 11px;
  font-weight: 600;
}

.o-logistics-no {
  min-width: 0;
  overflow: hidden;
  color: var(--text);
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 10px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.o-logistics-status {
  flex: 0 0 auto;
  padding: 1px 6px;
  border-radius: 4px;
  background: rgba(37, 99, 235, 0.09);
  color: var(--brand);
  font-size: 9.5px;
  line-height: 15px;
}

.o-logistics-status.is-ok {
  background: rgba(18, 183, 106, 0.1);
  color: #0f9462;
}

.o-logistics-status.is-bad {
  background: rgba(221, 51, 51, 0.09);
  color: #d33;
}

.o-logistics-more {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  gap: 2px;
  color: var(--brand);
  font-size: 10px;
  font-weight: 600;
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

.o-refund {
  margin-top: 8px;
  padding: 8px 10px;
  border-radius: 6px;
  background: rgba(255, 153, 0, 0.08);
  color: #a86600;
  font-size: 11px;
  line-height: 16px;
}

.o-refund.is-rejected,
.o-refund.is-failed {
  background: rgba(221, 51, 51, 0.06);
  color: #c0392b;
}

.o-refund.is-refunded {
  background: rgba(39, 174, 96, 0.08);
  color: #1f8a4c;
}

.o-refund-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.o-refund-reason {
  margin: 3px 0 0;
  color: inherit;
  font-size: 10.5px;
  line-height: 15px;
  word-break: break-word;
}

.o-refund-btn {
  height: 26px;
  padding: 0 11px;
  border: 1px solid rgba(221, 51, 51, 0.35);
  border-radius: 13px;
  background: rgba(221, 51, 51, 0.04);
  color: #c0392b;
  font-size: 11px;
  font-weight: 600;
  line-height: 1;
}

.p-refund {
  margin-top: 14px;
}

.p-refund-btn {
  height: 42px;
  margin-bottom: 10px;
}

.refund-body {
  max-height: 74vh;
  overflow-y: auto;
  padding-bottom: 24px;
}

.refund-summary {
  margin: 14px 16px 4px;
  padding: 12px 14px;
  border-radius: 10px;
  background: var(--surface-2, #f6f7f9);
}

.refund-product {
  color: var(--ink);
  font-size: 13px;
  font-weight: 600;
  line-height: 19px;
}

.refund-amount {
  margin-top: 6px;
  color: var(--muted);
  font-size: 12px;
}

.refund-amount b {
  margin-left: 4px;
  color: #dd3333;
  font-size: 20px;
  letter-spacing: -0.3px;
}

.refund-summary p {
  margin: 8px 0 0;
  color: var(--muted);
  font-size: 10.5px;
  line-height: 15px;
}

.refund-label {
  margin: 18px 20px 8px;
  color: var(--muted);
  font-size: 12px;
}

.refund-field {
  margin: 8px 16px 0;
  overflow: hidden;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: var(--surface);
  transition: border-color 0.15s;

  &:focus-within {
    border-color: var(--brand);
  }
}

.refund-actions {
  margin: 20px 16px 0;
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

.p-spec {
  margin-top: 3px;
  color: var(--muted);
  font-size: 11px;
  line-height: 17px;
  word-break: break-word;
}

.p-refund-hint {
  margin-top: 10px;
  padding: 9px 10px;
  border-radius: 8px;
  background: #fff7e8;
  color: #b25e09;
  font-size: 11px;
  line-height: 17px;
}

.p-person {
  margin-top: 5px;
  color: var(--muted);
  font-size: 11px;
  line-height: 16px;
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

.p-logistics-btn {
  margin-bottom: 10px;
}

/* ---------- 物流轨迹弹层 ---------- */
.lg-body {
  max-height: 74vh;
  overflow-y: auto;
  padding-bottom: 24px;
}

.lg-loading {
  padding: 54px 0;
  text-align: center;
}

.lg-summary {
  margin: 14px 16px 0;
  padding: 14px;
  border-radius: 10px;
  background: var(--surface-2, #f6f7f9);
}

.lg-head {
  display: flex;
  align-items: center;
  gap: 10px;
}

.lg-logo {
  display: flex;
  width: 38px;
  height: 38px;
  flex: 0 0 38px;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  border-radius: 8px;
  background: var(--surface);
  color: var(--brand);
  font-size: 16px;
  font-weight: 600;
}

.lg-logo img {
  width: 28px;
  height: 28px;
  object-fit: contain;
}

.lg-company {
  flex: 1;
  min-width: 0;
  color: var(--ink);
  font-size: 14px;
  font-weight: 600;
}

.lg-copy {
  flex: 0 0 auto;
  padding: 4px 9px;
  border: 1px solid var(--line);
  border-radius: 12px;
  background: var(--surface);
  color: var(--muted);
  font-size: 10.5px;
}

.lg-no {
  margin-top: 8px;
  color: var(--text);
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 12px;
  line-height: 17px;
  word-break: break-all;
}

.lg-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 8px;
  flex-wrap: wrap;
  color: var(--muted);
  font-size: 10.5px;
}

.lg-status {
  padding: 2px 8px;
  border-radius: 10px;
  background: rgba(37, 99, 235, 0.08);
  color: var(--brand);
  font-weight: 600;
}

.lg-source {
  color: var(--muted);
}

.lg-time {
  margin-left: auto;
}

.lg-traces {
  margin: 18px 16px 0;
}

.lg-trace {
  display: flex;
  gap: 10px;
  padding-bottom: 16px;
}

.lg-trace:last-child {
  padding-bottom: 0;
}

.lg-axis {
  position: relative;
  display: flex;
  flex: 0 0 12px;
  justify-content: center;
}

.lg-axis::before {
  position: absolute;
  top: 10px;
  bottom: -10px;
  width: 1px;
  background: var(--line);
  content: '';
}

.lg-trace:last-child .lg-axis::before {
  display: none;
}

.lg-axis span {
  position: relative;
  z-index: 1;
  width: 9px;
  height: 9px;
  margin-top: 5px;
  border-radius: 50%;
  background: #c8c9cc;
}

.lg-trace.is-latest .lg-axis span {
  background: var(--brand);
  box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.12);
}

.lg-content {
  flex: 1;
  min-width: 0;
}

.lg-trace-head {
  display: flex;
  align-items: center;
  gap: 7px;
  color: var(--muted);
  font-size: 10.5px;
  line-height: 16px;
}

.lg-trace-head b {
  color: var(--text);
  font-size: 11.5px;
  font-weight: 600;
}

.lg-trace-head span {
  padding: 1px 6px;
  border-radius: 8px;
  background: rgba(39, 174, 96, 0.1);
  color: #1f8a4c;
  font-size: 9.5px;
}

.lg-content p {
  margin: 4px 0 0;
  color: var(--text);
  font-size: 12.5px;
  line-height: 18px;
  word-break: break-word;
}

.lg-trace.is-latest .lg-content p {
  color: var(--ink);
  font-weight: 500;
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

.o-spec-name,
.p-spec-name {
  margin-top: 4px;
  color: #e8542a;
  font-size: 11.5px;
  line-height: 17px;
}
</style>
