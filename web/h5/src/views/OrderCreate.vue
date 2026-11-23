<template>
  <div v-if="p" class="order-page">
    <van-nav-bar title="填写办理信息" left-arrow :fixed="true" placeholder :border="false" @click-left="$router.back()" />

    <!-- ============ 产品回执 ============ -->
    <section class="recap">
      <div class="recap-media" :style="{ background: operatorBg }">
        <span class="recap-op">{{ OPERATOR_LABEL[p.operator || ''] || '号卡' }}</span>
        <span class="recap-flow">{{ flowText }}</span>
      </div>
      <div class="recap-main">
        <h1 class="recap-title">{{ p.title }}</h1>
        <p class="recap-sub">{{ p.subtitle }}</p>
        <div class="recap-meta">
          <span v-if="isBroadband">{{ bandwidthText }}宽带</span>
          <span v-else-if="flowText !== '—'">{{ flowText }}通用</span>
          <span v-if="voiceText">{{ voiceText }}通话</span>
          <span v-if="p.contract_period">合约{{ p.contract_period }}</span>
        </div>
      </div>
      <div class="recap-price">
        <b>{{ monthlyText }}</b>
        <span>/月</span>
      </div>
    </section>

    <!-- ============ 1. 实名信息 ============ -->
    <section class="card">
      <header class="card-head">
        <h2 class="card-title">实名信息</h2>
        <span class="card-hint">需与身份证一致</span>
      </header>
      <div class="field">
        <label class="f-label">姓名</label>
        <input v-model.trim="form.receiver_name" class="f-input" placeholder="请输入真实姓名" maxlength="20" />
      </div>
      <div class="field">
        <label class="f-label">身份证号</label>
        <input
          v-model.trim="form.receiver_idcard"
          class="f-input"
          placeholder="18 位身份证号码"
          maxlength="18"
          :type="showIdcard ? 'text' : 'password'"
        />
        <button class="f-eye" @click="showIdcard = !showIdcard">
          <van-icon :name="showIdcard ? 'eye-o' : 'closed-eye'" size="17" />
        </button>
      </div>
      <div class="field">
        <label class="f-label">手机号</label>
        <input
          v-model.trim="form.receiver_phone"
          class="f-input"
          placeholder="运营商联系与物流通知使用"
          type="tel"
          maxlength="11"
        />
      </div>
      <p class="card-note">
        <van-icon name="shield-o" size="12" />
        信息经加密传输，仅用于运营商实名开卡，不作他用
      </p>
    </section>

    <!-- ============ 2. 收货信息 ============ -->
    <section class="card">
      <header class="card-head">
        <h2 class="card-title">{{ isBroadband ? '安装地址' : '收货信息' }}</h2>
        <span class="card-hint">{{ regionHint }}</span>
      </header>
      <button class="field field-btn" @click="showArea = true">
        <label class="f-label">{{ isBroadband ? '安装地区' : '收货地区' }}</label>
        <span class="f-value" :class="{ placeholder: !regionDisplay }">
          {{ regionDisplay || '请选择省 / 市 / 区' }}
        </span>
        <van-icon name="arrow" size="14" color="#c8c9cc" />
      </button>
      <div class="field">
        <label class="f-label">详细地址</label>
        <input
          v-model.trim="form.receiver_address"
          class="f-input"
          placeholder="街道 / 小区 / 楼栋门牌号"
          maxlength="100"
        />
      </div>
      <p v-if="!allowed" class="card-note ok">
        <van-icon name="passed" size="12" />该产品全国可发
      </p>
      <p v-else class="card-note warn">
        <van-icon name="info-o" size="12" />仅可配送至 {{ allowedProvincesText }}，其他地区无法下单
      </p>
    </section>

    <!-- ============ 3. 在线选号 ============ -->
    <section v-if="p.need_select_number === 1 && !isBroadband" class="card">
      <header class="card-head">
        <h2 class="card-title">在线选号</h2>
        <span class="card-hint">{{ form.select_number ? `已选 ${form.select_number}` : '归属地随收货地' }}</span>
      </header>

      <div class="num-tools">
        <div class="num-search">
          <van-icon name="search" size="14" color="#969799" />
          <input
            v-model.trim="numberSearch"
            class="num-search-input"
            placeholder="输入喜欢的数字，如 8888"
            @keyup.enter="loadNumbers"
          />
        </div>
        <button class="num-refresh" :disabled="numberLoading" @click="loadNumbers">
          <van-icon name="replay" size="16" :class="{ spin: numberLoading }" />
        </button>
      </div>

      <div v-if="numbers.length" class="num-grid">
        <button
          v-for="n in numbers"
          :key="n"
          class="num-item"
          :class="{ active: form.select_number === n, fancy: isFancy(n) }"
          @click="form.select_number = n"
        >
          {{ n }}
        </button>
      </div>
      <div v-else class="num-empty">
        <template v-if="numberLoading">号码加载中…</template>
        <template v-else-if="!form.receiver_city">请先选择收货地区后加载号码</template>
        <template v-else>暂无号码，点右上角刷新试试</template>
      </div>
    </section>

    <!-- ============ 4. 办理材料 ============ -->
    <section v-if="p.need_idcard_photos === 1 || p.need_photo4 === 1" class="card">
      <header class="card-head">
        <h2 class="card-title">办理材料</h2>
        <span class="card-hint">按示例拍摄，四角完整清晰</span>
      </header>

      <!--
        行式布局：左示例图 / 右说明 + 上传按钮
        三照示例图来自系统统一配置（window.__SITE_CONFIG__.photo_demo），
        自定义照片优先用产品级 photo4_demo，为空才回落系统默认
      -->
      <div class="mat-list">
        <template v-if="p.need_idcard_photos === 1">
          <my-uploader
            v-model="photoTokens.idcard_front"
            label="身份证人像面"
            hint="四角齐全、字迹清晰，不要反光或翻拍"
            :demo="photoDemo.front"
          />
          <my-uploader
            v-model="photoTokens.idcard_back"
            label="身份证国徽面"
            hint="四角齐全、字迹清晰，不要反光或翻拍"
            :demo="photoDemo.back"
          />
          <my-uploader
            v-model="photoTokens.idcard_hand"
            label="自拍半身照"
            hint="无需手持身份证，现场拍摄半身照，露出头部与双肩，不可用证件照或艺术照"
            :demo="photoDemo.hand"
          />
        </template>

        <my-uploader
          v-if="p.need_photo4 === 1"
          v-model="photoTokens.photo4"
          :label="p.photo4_title || '补充材料'"
          :hint="p.photo4_prompt || '按示例拍摄，确保内容完整清晰'"
          :demo="p.photo4_demo || photoDemo.custom"
          :btn-text="`上传${p.photo4_title || '补充材料'}`"
        />
      </div>
    </section>

    <!-- ============ 5. 安全验证 ============ -->
    <section v-if="needSms || needThree" class="card">
      <header class="card-head">
        <h2 class="card-title">安全验证</h2>
        <span class="card-hint">运营商要求</span>
      </header>

      <template v-if="needSms">
        <div class="field">
          <label class="f-label">短信验证码</label>
          <input
            v-model.trim="smsCode"
            class="f-input"
            placeholder="请输入 6 位验证码"
            type="digit"
            maxlength="8"
          />
          <button class="f-send" :disabled="codeCountdown > 0 || sendingSms" @click="doSendSms">
            {{ codeCountdown > 0 ? `${codeCountdown}s` : '获取验证码' }}
          </button>
        </div>
        <p class="card-note">
          <van-icon name="info-o" size="12" />验证码发送至 {{ form.receiver_phone || '（待填写手机号）' }}
        </p>
      </template>

      <template v-if="needThree">
        <div class="verify-row">
          <div class="verify-info">
            <b>三要素核验</b>
            <span>校验姓名、身份证号与手机号是否一致</span>
          </div>
          <van-tag v-if="threePassed" type="success" round size="medium">已通过</van-tag>
          <van-button v-else size="small" type="danger" round :loading="checkingThree" @click="doCheckThree">
            立即核验
          </van-button>
        </div>
      </template>
    </section>

    <!-- ============ 6. 费用 ============ -->
    <section class="card">
      <header class="card-head">
        <h2 class="card-title">费用明细</h2>
      </header>
      <div class="fee-row">
        <span>月租</span>
        <b>{{ monthlyText }}</b>
      </div>
      <div class="fee-row">
        <span>{{ needsPay ? '商品金额（一次性）' : '商品金额' }}</span>
        <b :class="{ free: !needsPay }">{{ needsPay ? `¥${Number(p.sale_price).toFixed(2)}` : '免费' }}</b>
      </div>
      <div class="fee-row">
        <span>首充要求</span>
        <b class="small">{{ firstChargeText }}</b>
      </div>
      <div class="fee-row">
        <span>合约期</span>
        <b class="small">{{ p.contract_period || '无' }}</b>
      </div>
    </section>

    <!-- ============ 协议 ============ -->
    <label class="agree">
      <van-checkbox v-model="agreed" icon-size="15" checked-color="#e8542a" />
      <span>
        我已阅读并同意<em @click.prevent="showRules = true">《办理须知》</em>，承诺本人实名办理、不转售转借
      </span>
    </label>

    <footer class="page-foot">
      <p>提交后运营商将在 1 个工作日内审核，请保持电话畅通</p>
    </footer>

    <!-- ============ 底部结算条 ============ -->
    <div class="bar">
      <div class="bar-price">
        <template v-if="needsPay">
          <span class="bp-label">需支付</span>
          <span class="bp-num">¥{{ Number(p.sale_price).toFixed(2) }}</span>
        </template>
        <template v-else>
          <span class="bp-num free">免费申领</span>
          <span class="bp-label">月租 {{ monthlyText }}</span>
        </template>
      </div>
      <van-button
        type="danger"
        round
        class="bar-btn"
        :loading="submitting"
        @click="submit"
      >
        {{ needsPay ? '支付并提交' : '提交申请' }}
      </van-button>
    </div>

    <!-- 地区选择 -->
    <van-popup v-model:show="showArea" position="bottom" round>
      <van-area
        title="选择收货地区"
        :area-list="areaList"
        :columns-num="3"
        @confirm="onAreaConfirm"
        @cancel="showArea = false"
      />
    </van-popup>

    <!-- 办理须知 -->
    <van-popup v-model:show="showRules" position="bottom" round :style="{ maxHeight: '76%' }">
      <div class="sheet-head">
        <span>办理须知</span>
        <van-icon name="cross" size="16" @click="showRules = false" />
      </div>
      <div class="rules-body">
        <div class="rule">
          <b>1. 实名要求</b>
          <p>下单人、收件人、开卡人必须为同一人，需使用本人有效二代身份证。信息不一致将导致开卡失败。</p>
        </div>
        <div class="rule">
          <b>2. 一证五号</b>
          <p>同一身份证在同一运营商名下最多办理 5 张号卡，超限无法开卡。请确认名下号码未超限。</p>
        </div>
        <div class="rule">
          <b>3. 首充与在网</b>
          <p>{{ p.first_charge_desc ? stripHtml(p.first_charge_desc) : '部分产品要求在激活后按规定档位首充，并在合约期内保持正常在网状态。' }}</p>
        </div>
        <div class="rule">
          <b>4. 禁发与拦截</b>
          <p>新疆、西藏、云南等部分边境地区及涉诈高发地区可能无法发货；同一地址、同一手机号短期内重复下单会被风控拦截。</p>
        </div>
        <div class="rule">
          <b>5. 售后说明</b>
          <p>号卡激活后的资费、网络、销户等由运营商负责，本平台协助处理下单与物流问题。</p>
        </div>
        <div v-if="p.forbidden_text" class="rule">
          <b>6. 该产品特别说明</b>
          <p>{{ p.forbidden_text }}</p>
        </div>
      </div>
    </van-popup>
  </div>
  <van-loading v-else class="page-loading" vertical>加载中</van-loading>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { showToast } from 'vant';
  // 直接引 dist JSON：china-division 主入口为 Node CJS（__dirname），不能在浏览器端使用
  import provincesJson from 'china-division/dist/provinces.json';
  import citiesJson from 'china-division/dist/cities.json';
  import areasJson from 'china-division/dist/areas.json';
  import {
    getProductDetail, getNumbers, submitOrder, sendSmsCode, checkThree, fetchSiteConfig,
    ProductDetail as Detail, OPERATOR_LABEL, OPERATOR_COLOR,
  } from '../api';
  import MyUploader from './components/MyUploader.vue';
  import { promoOf, promoFromLocation } from '../utils/promo';
  import { getCaptchaToken } from '../utils/captcha';

  const provList = provincesJson as Array<{ code: string; name: string }>;
  const cityList = citiesJson as Array<{ code: string; name: string; provinceCode: string }>;
  const areaListRaw = areasJson as Array<{ code: string; name: string; cityCode: string; provinceCode: string }>;

  const route = useRoute();
  const router = useRouter();
  const p = ref<Detail | null>(null);
  const submitting = ref(false);
  const agreed = ref(false);
  const showIdcard = ref(false);
  const showRules = ref(false);

  const form = ref({
    receiver_name: '',
    receiver_phone: '',
    receiver_idcard: '',
    receiver_province: '',
    receiver_city: '',
    receiver_district: '',
    // 行政区划编码（GB/T 2260；名称会变、编码不会，用于统计与对账）
    receiver_province_code: '',
    receiver_city_code: '',
    receiver_district_code: '',
    receiver_address: '',
    select_number: '',
  });
  const photoTokens = ref<Record<string, string>>({
    idcard_front: '', idcard_back: '', idcard_hand: '', photo4: '',
  });

  /**
   * 三照示例图（系统统一配置，由 /h5/config 下发）
   *
   * 产品级不再存三照示例图 —— 拍摄规范是全站一致的，产品只需覆盖「自定义照片」。
   * main.ts 启动时也会拉一次，但那是异步的、且 computed 无法感知 window 赋值，
   * 所以这里自己拉一遍放 ref 里，示例图到达时自动渲染。
   */
  const photoDemo = ref({ front: '', back: '', hand: '', custom: '' });

  const loadPhotoDemo = async () => {
    const cfg = window.__SITE_CONFIG__?.photo_demo;
    if (cfg?.front) {
      photoDemo.value = { ...photoDemo.value, ...cfg };
      return;
    }
    const fresh = await fetchSiteConfig(promoFromLocation().user || undefined);
    if (fresh?.photo_demo) photoDemo.value = { ...photoDemo.value, ...fresh.photo_demo };
  };

  const monthlyText = computed(() => {
    const a = p.value;
    if (!a) return '—';
    const fee = a.monthly_fee;
    if (fee !== null && fee !== undefined && fee !== '') {
      const n = Number(fee);
      return `¥${Number.isInteger(n) ? n : n.toFixed(2)}`;
    }
    const m = /(\d+(?:\.\d+)?)\s*元/.exec(`${a.subtitle || ''} ${a.title || ''}`);
    return m ? `¥${m[1]}` : '—';
  });
  /** 通用流量 / 通话：结构化字段缺失时从资费摘要解析（与列表、详情一致） */
  const flowText = computed(() => {
    const a = p.value;
    if (!a) return '—';
    if (a.data_general) return a.data_general;
    const m = /(\d+(?:\.\d+)?)\s*G/i.exec(`${a.subtitle || ''} ${a.title || ''}`);
    return m ? `${m[1]}G` : '—';
  });
  const bandwidthText = computed(() => {
    const a = p.value;
    if (!a) return '—';
    const m = /(\d+)\s*M(?![a-zA-Z]*B)/i.exec(`${a.title || ''} ${a.subtitle || ''}`);
    return m ? `${m[1]}M` : '—';
  });

  const voiceText = computed(() => {
    const a = p.value;
    if (!a) return '';
    if (a.voice_minutes) return a.voice_minutes;
    const m = /(\d+)\s*分钟/.exec(a.subtitle || '');
    return m ? m[1] : '';
  });
  const isBroadband = computed(() => p.value?.product_type === 'broadband');

  const operatorBg = computed(() => OPERATOR_COLOR[p.value?.operator || ''] ?? '#3d5177');
  const needsPay = computed(() => Number(p.value?.sale_price ?? 0) > 0);
  const firstChargeText = computed(() => {
    const d = p.value?.first_charge_desc;
    if (!d) return '无强制要求';
    const text = stripHtml(d);
    return text.length > 40 ? `${text.slice(0, 40)}…` : text;
  });

  function stripHtml(s: string) {
    return s.replace(/<[^>]+>/g, '').replace(/\s+/g, ' ').trim();
  }

  /* ---------------- 验证 ---------------- */
  const needSms = computed(() => [1, 3].includes(Number(p.value?.verify_mode ?? 0)));
  const needThree = computed(() => [2, 3].includes(Number(p.value?.verify_mode ?? 0)));

  const smsCode = ref('');
  const sendingSms = ref(false);
  const codeCountdown = ref(0);
  let countdownTimer: number | undefined;

  const threePassed = ref(false);
  const checkingThree = ref(false);
  const verifyToken = ref('');

  const doSendSms = async () => {
    if (!p.value) return;
    if (!/^1[3-9]\d{9}$/.test(form.value.receiver_phone)) {
      showToast('请先填写正确的手机号');
      return;
    }
    sendingSms.value = true;
    try {
      // 无感质询：PoW 在本地算哈希，用户不会察觉；
      // 后端配了其它厂商时会回退到 pow，因此这里永远是零等待
      const captchaToken = await getCaptchaToken();
      const res = await sendSmsCode(p.value.id, form.value.receiver_phone, captchaToken);
      showToast(res.data.msg || '验证码已发送');
      codeCountdown.value = 60;
      countdownTimer = window.setInterval(() => {
        codeCountdown.value -= 1;
        if (codeCountdown.value <= 0 && countdownTimer) {
          clearInterval(countdownTimer);
          countdownTimer = undefined;
        }
      }, 1000);
    } catch (e: any) {
      showToast(e.message || '发送失败');
    } finally {
      sendingSms.value = false;
    }
  };

  const doCheckThree = async () => {
    if (!p.value) return;
    const f = form.value;
    if (!f.receiver_name || !f.receiver_idcard || !f.receiver_phone) {
      showToast('请先填写姓名、身份证与手机号');
      return;
    }
    checkingThree.value = true;
    try {
      const res = await checkThree(p.value.id, f.receiver_name, f.receiver_idcard, f.receiver_phone);
      if (res.data.passed) {
        threePassed.value = true;
        verifyToken.value = res.data.token;
        showToast('核验通过');
      } else {
        showToast(res.data.msg || '核验未通过');
      }
    } catch (e: any) {
      showToast(e.message || '核验失败');
    } finally {
      checkingThree.value = false;
    }
  };

  /* ---------------- 地区 ---------------- */
  const showArea = ref(false);
  const allowed = computed(() => {
    const r = p.value?.service_regions;
    if (!r || !Object.keys(r).length) return null;
    return r;
  });
  const allowedProvinces = computed(() => (allowed.value ? new Set(Object.keys(allowed.value)) : null));
  const allowedProvincesText = computed(() => Object.keys(allowed.value ?? {}).slice(0, 4).join('、'));

  /**
   * van-area 联动靠 code 前缀匹配（省 2 位 / 市 4 位 / 区 6 位），
   * 必须使用 china-division 的真实行政区划码，否则各省会共用同一前缀导致三级联动错乱。
   */
  const areaList = computed(() => {
    const province_list: Record<string, string> = {};
    const city_list: Record<string, string> = {};
    const county_list: Record<string, string> = {};

    provList.forEach((prov) => {
      const pname = prov.name;
      if (allowedProvinces.value && !allowedProvinces.value.has(pname)) return;
      province_list[prov.code] = pname;

      const allowCities = allowed.value?.[pname] as string[] | undefined;
      cityList
        .filter((c) => c.provinceCode === prov.code)
        .forEach((city) => {
          if (allowCities && allowCities.length && !allowCities.includes(city.name)) return;
          // 直辖市的市级为「市辖区 / 县」，直白的行政区划名对用户不友好，展示时换成省名
          const cityLabel = city.name === '市辖区'
            ? pname
            : city.name === '县'
              ? `${pname}（郊县）`
              : city.name;
          city_list[city.code] = cityLabel;

          areaListRaw
            .filter((a) => a.cityCode === city.code)
            .forEach((area) => {
              county_list[area.code] = area.name;
            });
        });
    });

    return { province_list, city_list, county_list };
  });

  const regionDisplay = computed(() =>
    [form.value.receiver_province, form.value.receiver_city, form.value.receiver_district]
      .filter((v) => v && v !== '市辖区')
      .join(' '),
  );
  const regionHint = computed(() => (allowed.value ? '仅部分省市可发' : '全国可发'));

  const onAreaConfirm = ({ selectedOptions }: any) => {
    const [pOpt, cOpt, dOpt] = selectedOptions ?? [];
    form.value.receiver_province = pOpt?.text ?? '';
    // 直辖市展示名做过美化（市辖区 → 省名），提交要用后端认得的原始名
    const rawCity = cOpt?.text ?? '';
    form.value.receiver_city = rawCity === form.value.receiver_province ? '市辖区' : rawCity;
    form.value.receiver_district = dOpt?.text ?? '';
    /**
     * 同时记录行政区划编码（GB/T 2260）
     *
     * 名称会因区划调整/更名而变（如「襄樊市」→「襄阳市」），编码不会。
     * 入库后可按编码精确统计与对账，也便于和上游、物流系统对齐。
     * van-area 的 value 就是 china-division 的 code（省2位/市4位/区6位）。
     */
    form.value.receiver_province_code = String(pOpt?.value ?? '');
    form.value.receiver_city_code = String(cOpt?.value ?? '');
    form.value.receiver_district_code = String(dOpt?.value ?? '');
    showArea.value = false;
  };

  /* ---------------- 选号 ---------------- */
  const numbers = ref<string[]>([]);
  const numberLoading = ref(false);
  const numberSearch = ref('');

  const isFancy = (n: string) => /(\d)\1{2,}|\d{4}$/.test(n.slice(-8));

  const loadNumbers = async () => {
    if (!p.value || p.value.need_select_number !== 1) return;
    if (!form.value.receiver_province || !form.value.receiver_city) {
      numbers.value = [];
      return;
    }
    numberLoading.value = true;
    try {
      const res = await getNumbers(
        p.value.id,
        form.value.receiver_province,
        form.value.receiver_city,
        1,
        numberSearch.value,
      );
      numbers.value = res.data.list ?? [];
      if (!numbers.value.includes(form.value.select_number)) form.value.select_number = '';
    } catch (e: any) {
      showToast(e.message || '号码获取失败');
      numbers.value = [];
    } finally {
      numberLoading.value = false;
    }
  };

  // 收货地区变化后重新拉号码（归属地随收货地）
  watch(
    () => [form.value.receiver_province, form.value.receiver_city],
    () => {
      if (p.value?.need_select_number === 1 && form.value.receiver_city) loadNumbers();
    },
  );

  /* ---------------- 校验与提交 ---------------- */
  const isValidIdcard = (id: string) => {
    if (!/^\d{17}[\dXx]$/.test(id)) return false;
    const w = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];
    const c = ['1', '0', 'X', '9', '8', '7', '6', '5', '4', '3', '2'];
    let sum = 0;
    for (let i = 0; i < 17; i++) sum += Number(id[i]) * w[i];
    return c[sum % 11] === id[17].toUpperCase();
  };

  const validate = (): string => {
    const f = form.value;
    if (!f.receiver_name) return '请填写姓名';
    if (!f.receiver_phone) return '请填写手机号';
    if (!/^1[3-9]\d{9}$/.test(f.receiver_phone)) return '手机号格式不正确';
    if (!f.receiver_idcard) return '请填写身份证号';
    if (!isValidIdcard(f.receiver_idcard)) return '身份证号格式或校验位不正确';
    if (!f.receiver_province || !f.receiver_city) return '请选择收货地区';
    if (!f.receiver_address) return '请填写详细地址';

    if (p.value?.need_select_number === 1 && !f.select_number) return '请选择一个号码';

    if (p.value?.need_idcard_photos === 1) {
      const t = photoTokens.value;
      if (!t.idcard_front) return '请上传身份证人像面';
      if (!t.idcard_back) return '请上传身份证国徽面';
      if (!t.idcard_hand) return '请上传手持身份证照片';
    }
    if (p.value?.need_photo4 === 1 && !photoTokens.value.photo4) {
      return `请上传${p.value.photo4_title || '证件照片'}`;
    }
    if (needSms.value && !smsCode.value) return '请填写短信验证码';
    if (needThree.value && !threePassed.value) return '请先完成三要素核验';
    if (!agreed.value) return '请先阅读并同意《办理须知》';
    return '';
  };

  /**
   * 推广渠道标识：**实时归因**，以本次下单链接为准
   * 优先读路由 query 的 ?c=（由首页/详情页逐级透传），兼容旧 ?s= 链接
   */
  const submitPromo = computed(() => {
    const fromRoute = promoOf(route.query);
    if (fromRoute.user || fromRoute.channel) return fromRoute;
    return promoFromLocation();
  });

  const submit = async () => {
    const err = validate();
    if (err) {
      showToast(err);
      return;
    }
    submitting.value = true;
    try {
      const photos: Record<string, string> = {};
      if (p.value?.need_idcard_photos === 1) {
        ['idcard_front', 'idcard_back', 'idcard_hand'].forEach((k) => {
          if (photoTokens.value[k]) photos[k] = photoTokens.value[k];
        });
      }
      if (p.value?.need_photo4 === 1 && photoTokens.value.photo4) {
        photos.photo4 = photoTokens.value.photo4;
      }
      const res = await submitOrder({
        product_id: (p.value as Detail).id,
        ...form.value,
        receiver_idcard: form.value.receiver_idcard.toUpperCase(),
        photos,
        source: submitPromo.value.channel || undefined,
        promo_user: submitPromo.value.user || undefined,
        sms_code: needSms.value ? smsCode.value : undefined,
        verify_token: needThree.value ? verifyToken.value : undefined,
      });
      sessionStorage.setItem('lastOrderPhone', form.value.receiver_phone);
      if (res.data.need_pay) {
        router.replace({ name: 'pay', params: { orderNo: res.data.order_no } });
      } else {
        router.replace({ name: 'result', params: { orderNo: res.data.order_no } });
      }
    } catch (e: any) {
      showToast(e.message || '提交失败');
    } finally {
      submitting.value = false;
    }
  };

  onMounted(async () => {
    // 示例图与产品详情互不依赖，并行拉取（示例图失败不影响下单）
    loadPhotoDemo();
    try {
      const res = await getProductDetail(route.params.id as string);
      p.value = res.data;
      document.title = `办理 ${p.value.title}`;
      // 上次填写过的手机号便于复填
      const last = sessionStorage.getItem('lastOrderPhone');
      if (last) form.value.receiver_phone = last;
    } catch (e: any) {
      showToast(e.message || '产品不存在或已下架');
      router.replace({ name: 'home' });
    }
  });

  onBeforeUnmount(() => {
    if (countdownTimer) clearInterval(countdownTimer);
  });
</script>

<style scoped>
.order-page { min-height: 100vh; background: #f4f5f7; padding-bottom: 84px; }

/* ---------- 产品回执 ---------- */
.recap {
  display: flex; align-items: center; gap: 10px;
  margin: 10px 12px 0; padding: 11px 12px;
  border-radius: 12px; background: #fff;
}
.recap-media {
  flex: 0 0 50px; width: 50px; height: 62px;
  border-radius: 8px;
  display: flex; flex-direction: column; align-items: center; justify-content: center;
  color: #fff;
}
.recap-op { font-size: 9px; opacity: 0.85; }
.recap-flow { font-size: 13px; font-weight: 700; letter-spacing: -0.3px; }
.recap-main { flex: 1; min-width: 0; }
.recap-title {
  margin: 0; font-size: 13px; font-weight: 600; line-height: 18px; color: #1a1a1a;
  overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.recap-sub {
  margin: 2px 0 0; font-size: 11px; color: #969799;
  overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.recap-meta { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px; }
.recap-meta span { font-size: 10px; color: #8b94a5; }
.recap-price { flex: 0 0 auto; text-align: right; }
.recap-price b { font-size: 16px; font-weight: 700; color: #e8542a; }
.recap-price span { font-size: 9.5px; color: #969799; }

/* ---------- 卡片 ---------- */
.card {
  margin: 10px 12px 0; padding: 13px 14px;
  border-radius: 12px; background: #fff;
}
.card-head {
  display: flex; align-items: baseline; justify-content: space-between;
  margin-bottom: 10px;
}
.card-title {
  margin: 0; font-size: 14px; font-weight: 600; color: #1a1a1a;
  display: flex; align-items: center; gap: 6px;
}
.card-title::before {
  content: ''; width: 3px; height: 13px; border-radius: 2px;
  background: linear-gradient(180deg, #e8542a, #f0932b);
}
.card-hint { font-size: 10.5px; color: #b0b4bd; }
.card-note {
  display: flex; align-items: flex-start; gap: 4px;
  margin: 10px 0 0; padding: 7px 9px;
  border-radius: 6px; background: #f7f8fa;
  font-size: 10.5px; line-height: 15px; color: #8b94a5;
}
.card-note.ok { background: rgba(18, 183, 106, 0.07); color: #0f9462; }
.card-note.warn { background: rgba(255, 145, 0, 0.08); color: #a86500; }

/* ---------- 表单行 ---------- */
.field {
  display: flex; align-items: center; gap: 10px;
  padding: 11px 0;
  border-bottom: 1px solid #f4f5f7;
}
.field:last-of-type { border-bottom: 0; }
.f-label { flex: 0 0 68px; font-size: 12.5px; color: #646566; }
.f-input {
  flex: 1; min-width: 0;
  border: 0; outline: none; background: transparent;
  font-size: 13.5px; color: #1a1a1a;
  font-family: inherit;
}
.f-input::placeholder { color: #c0c4cc; font-size: 12.5px; }
.f-value { flex: 1; font-size: 13.5px; color: #1a1a1a; text-align: left; }
.f-value.placeholder { color: #c0c4cc; font-size: 12.5px; }
.field-btn { width: 100%; border: 0; background: none; text-align: left; font: inherit; }
.f-eye, .f-send {
  flex: 0 0 auto;
  border: 0; background: none; padding: 0 2px;
  color: #969799;
}
.f-send {
  height: 26px; padding: 0 10px;
  border-radius: 13px;
  background: rgba(232, 84, 42, 0.08);
  font-size: 11.5px; color: #e8542a; font-weight: 500;
}
.f-send:disabled { color: #b0b4bd; background: #f2f3f5; }

/* ---------- 选号 ---------- */
.num-tools { display: flex; align-items: center; gap: 8px; margin-bottom: 10px; }
.num-search {
  flex: 1; display: flex; align-items: center; gap: 6px;
  height: 32px; padding: 0 10px;
  border-radius: 16px; background: #f7f8fa;
}
.num-search-input {
  flex: 1; min-width: 0;
  border: 0; outline: none; background: transparent;
  font-size: 12px; color: #1a1a1a; font-family: inherit;
}
.num-search-input::placeholder { color: #c0c4cc; }
.num-refresh {
  flex: 0 0 32px; width: 32px; height: 32px;
  border: 0; border-radius: 50%;
  background: #f7f8fa; color: #646566;
  display: flex; align-items: center; justify-content: center;
}
.num-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 7px; }
.num-item {
  height: 36px; border-radius: 7px;
  border: 1px solid #eef0f3; background: #fafbfc;
  font-size: 12.5px; font-weight: 500; color: #323233;
  font-variant-numeric: tabular-nums;
  letter-spacing: 0.2px;
}
.num-item.fancy { color: #e8542a; }
.num-item.active {
  border-color: #e8542a;
  background: rgba(232, 84, 42, 0.07);
  color: #e8542a; font-weight: 700;
}
.num-empty { padding: 22px 0; text-align: center; font-size: 11.5px; color: #b0b4bd; }
.spin { animation: spin 0.9s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }

/* ---------- 上传 ---------- */
.mat-list { display: flex; flex-direction: column; }

/* ---------- 验证 ---------- */
.verify-row { display: flex; align-items: center; gap: 10px; padding: 4px 0 2px; }
.verify-info { flex: 1; display: flex; flex-direction: column; }
.verify-info b { font-size: 12.5px; font-weight: 600; color: #1a1a1a; }
.verify-info span { margin-top: 2px; font-size: 10.5px; color: #969799; }

/* ---------- 费用 ---------- */
.fee-row {
  display: flex; align-items: baseline; justify-content: space-between;
  padding: 7px 0;
  font-size: 12.5px; color: #646566;
}
.fee-row b { font-size: 13px; font-weight: 600; color: #1a1a1a; }
.fee-row b.free { color: #12b76a; }
.fee-row b.small { font-size: 11.5px; font-weight: 400; color: #646566; max-width: 62%; text-align: right; }

/* ---------- 协议 ---------- */
.agree {
  display: flex; align-items: flex-start; gap: 7px;
  padding: 14px 20px 4px;
  font-size: 11px; line-height: 16px; color: #8b94a5;
}
.agree em { font-style: normal; color: #2b5cff; }
.page-foot { padding: 10px 24px 0; text-align: center; }
.page-foot p { margin: 0; font-size: 10px; color: #b6bac2; }

/* ---------- 底部结算 ---------- */
.bar {
  position: fixed; left: 0; right: 0; bottom: 0; z-index: 30;
  display: flex; align-items: center; gap: 12px;
  padding: 9px 14px calc(9px + env(safe-area-inset-bottom));
  background: rgba(255, 255, 255, 0.97);
  box-shadow: 0 -1px 6px rgba(20, 32, 56, 0.07);
}
.bar-price { flex: 1; display: flex; flex-direction: column; }
.bp-label { font-size: 10px; color: #969799; }
.bp-num { font-size: 18px; font-weight: 700; color: #e8542a; line-height: 22px; }
.bp-num.free { color: #12b76a; font-size: 15px; }
.bar-btn { flex: 0 0 138px; height: 40px; font-size: 14px; font-weight: 600; border: 0; }

/* ---------- 弹层 ---------- */
.sheet-head {
  display: flex; align-items: center; justify-content: space-between;
  padding: 14px 16px; border-bottom: 1px solid #f2f3f5;
  font-size: 14px; font-weight: 600; color: #1a1a1a;
}
.rules-body { max-height: 62vh; overflow-y: auto; padding: 4px 16px 24px; }
.rule { padding: 11px 0; border-bottom: 1px solid #f7f8fa; }
.rule:last-child { border-bottom: 0; }
.rule b { font-size: 12.5px; font-weight: 600; color: #1a1a1a; }
.rule p { margin: 4px 0 0; font-size: 11.5px; line-height: 18px; color: #7b828f; }
.page-loading { padding: 100px 0; }
</style>
