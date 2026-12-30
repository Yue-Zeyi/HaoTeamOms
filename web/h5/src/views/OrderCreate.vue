<template>
  <div v-if="p" class="order-page">
    <van-nav-bar :title="isDevice ? '填写收货信息' : '填写办理信息'" :left-arrow="showBack" :fixed="true" placeholder :border="false" @click-left="goBackOrShop(router)">
      <template #right>
        <van-icon name="service-o" size="18" class="nav-service" @click="showService = true" />
      </template>
    </van-nav-bar>

    <!-- ============ 产品回执 ============ -->
    <section class="recap">
      <button
        type="button"
        class="recap-media"
        :aria-label="p.cover_img ? '查看产品主图' : '产品主图'"
        @click="previewCover"
      >
        <img v-if="p.cover_img" :src="p.cover_img" class="recap-cover" :alt="p.title" />
        <span v-else class="recap-fallback" :style="{ background: operatorBg }">
          <i>{{ isDevice ? '设备' : (OPERATOR_LABEL[p.operator || ''] || '号卡') }}</i>
          <b>{{ isDevice ? '实物商品' : isBroadband ? bandwidthText : flowText }}</b>
        </span>
        <span v-if="p.cover_img" class="recap-zoom">
          <van-icon name="search" size="9" />
        </span>
      </button>

      <div class="recap-main">
        <h1 class="recap-title">{{ p.title }}</h1>
        <p v-if="p.subtitle" class="recap-sub">{{ p.subtitle }}</p>
        <p v-if="selectedSpec" class="recap-spec">
          套餐规格：{{ selectedSpec.spec_name }}<span v-if="selectedSpec.spec_desc"> · {{ selectedSpec.spec_desc }}</span>
        </p>
      </div>
    </section>

    <!-- ============ 智能填写 ============ -->
    <section v-if="siteCfg.address_parse_enabled" class="card smart-card">
      <div class="smart-head">
        <span class="smart-title"><van-icon name="edit" size="15" /> 智能填写</span>
        <span class="smart-desc">{{ isDevice ? '粘贴姓名、电话和地址，自动拆分' : '粘贴姓名、电话、身份证和地址，自动拆分' }}</span>
      </div>
      <div class="smart-body">
        <textarea
          v-model="smartText"
          class="smart-input"
          maxlength="300"
          :placeholder="isDevice
            ? '例如：张三 13800138000 北京市朝阳区建国路88号'
            : '例如：张三 13800138000 湖南省长沙市岳麓区xx小区1栋101'"
        />
        <div class="smart-foot">
          <span class="smart-tip">识别不一定精准，请注意核对！</span>
          <van-button size="small" type="primary" round :loading="parsingAddress" @click="doParseAddress">
            识别并填写
          </van-button>
        </div>
      </div>
    </section>

    <!-- ============ 1. 实名信息 / 收货人信息 ============ -->
    <section class="card">
      <header class="card-head">
        <h2 class="card-title">{{ isDevice ? '收货人信息' : '实名信息' }}</h2>
        <span class="card-hint">{{ isDevice ? '用于发货与物流通知' : '需与身份证一致' }}</span>
      </header>
      <div class="field" :class="{ 'has-error': errors.receiver_name }" data-field="receiver_name">
        <label class="f-label">姓名</label>
        <input
          v-model.trim="form.receiver_name"
          class="f-input"
          :placeholder="isDevice ? '请输入收货人姓名' : '请输入真实姓名'"
          maxlength="20"
          autocomplete="name"
        />
      </div>
      <p v-if="errors.receiver_name" class="f-err">{{ errors.receiver_name }}</p>
      <div
        v-if="!isDevice"
        class="field"
        :class="{ 'has-error': errors.receiver_idcard }"
        data-field="receiver_idcard"
      >
        <label class="f-label">身份证号</label>
        <input
          v-model.trim="form.receiver_idcard"
          class="f-input"
          placeholder="18 位身份证号码"
          maxlength="18"
          autocomplete="off"
          type="text"
        />
      </div>
      <p v-if="!isDevice && errors.receiver_idcard" class="f-err">{{ errors.receiver_idcard }}</p>
      <div class="field" :class="{ 'has-error': errors.receiver_phone }" data-field="receiver_phone">
        <label class="f-label">手机号</label>
        <input
          v-model.trim="form.receiver_phone"
          class="f-input"
          :placeholder="isDevice ? '用于发货与物流通知' : '运营商联系与物流通知使用'"
          type="tel"
          inputmode="numeric"
          autocomplete="tel"
          maxlength="11"
        />
      </div>
      <p v-if="errors.receiver_phone" class="f-err">{{ errors.receiver_phone }}</p>
      <button
        v-if="lastPhone && lastPhone !== form.receiver_phone"
        type="button"
        class="f-last"
        @click="form.receiver_phone = lastPhone"
      >
        上次使用 {{ maskedLastPhone }} · 点击填入
      </button>
      <p class="card-note">
        <van-icon name="shield-o" size="12" />
        {{ isDevice ? '手机号与收货信息仅用于本次设备发货及物流通知' : '信息经加密传输，仅用于运营商实名开卡，不作他用' }}
      </p>

      <div v-if="needSms || needThree" class="verify-block">
        <div class="verify-title">
          <span>安全验证</span>
          <em>运营商要求</em>
        </div>

        <template v-if="needSms">
          <div class="field">
            <label class="f-label">短信验证码</label>
            <input
              v-model.trim="smsCode"
              class="f-input"
              placeholder="请输入 6 位验证码"
              type="digit"
              inputmode="numeric"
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
      </div>
    </section>

    <!-- ============ 2. 收货信息 ============ -->
    <section class="card">
      <header class="card-head">
        <h2 class="card-title">{{ isBroadband ? '安装地址' : '收货信息' }}</h2>
        <span class="card-hint">{{ regionHint }}</span>
      </header>
      <button class="field field-btn" :class="{ 'has-error': errors.region }" data-field="region" @click="showArea = true">
        <label class="f-label">{{ isBroadband ? '安装地区' : '收货地区' }}</label>
        <span class="f-value" :class="{ placeholder: !regionDisplay }">
          {{ regionDisplay || '请选择省 / 市 / 区' }}
        </span>
        <van-icon name="arrow" size="14" color="#c8c9cc" />
      </button>
      <p v-if="errors.region" class="f-err">{{ errors.region }}</p>
      <div class="field" :class="{ 'has-error': errors.receiver_address }" data-field="receiver_address">
        <label class="f-label">详细地址</label>
        <input
          v-model.trim="form.receiver_address"
          class="f-input"
          placeholder="街道 / 小区 / 楼栋门牌号"
          maxlength="100"
          autocomplete="street-address"
        />
      </div>
      <p v-if="errors.receiver_address" class="f-err">{{ errors.receiver_address }}</p>
      <p v-if="regionSummary.limited" class="card-note warn">
        <van-icon name="info-o" size="12" />若省市区列表中找不到您的地址，说明该地区暂不支持发货
      </p>
    </section>

    <!-- ============ 3. 在线选号 ============ -->
    <section v-if="p.need_select_number === 1 && !isBroadband" class="card">
      <header class="card-head">
        <h2 class="card-title">在线选号</h2>
        <span v-if="form.select_number" class="card-hint">已选 {{ form.select_number }}</span>
      </header>

      <div class="num-tools">
        <div class="num-search">
          <van-icon name="search" size="14" color="#969799" />
          <input
            v-model.trim="numberSearch"
            class="num-search-input"
            placeholder="输入喜欢的数字，如 8888"
            type="tel"
            inputmode="numeric"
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
            label="手持身份证照"
            hint="本人手持身份证人像面，露出头部与双肩拍摄，确保面部与证件信息清晰"
            :demo="photoDemo.hand"
          />
        </template>

        <my-uploader
          v-if="p.need_photo4 === 1"
          v-model="photoTokens.photo4"
          :label="p.photo4_title || '补充材料'"
          :hint="p.photo4_prompt || '按示例拍摄，确保内容完整清晰'"
          :demo="p.photo4_demo || photoDemo.custom"
        />
      </div>
    </section>

    <!-- ============ 5. 费用与协议 ============ -->
    <section class="card">
      <header class="card-head">
        <h2 class="card-title">费用确认</h2>
        <span class="card-hint">提交前请核对</span>
      </header>
      <div v-if="selectedSpec" class="fee-row">
        <span>套餐规格</span>
        <b class="small">{{ selectedSpec.spec_name }}<template v-if="selectedSpec.spec_desc"> · {{ selectedSpec.spec_desc }}</template></b>
      </div>
      <div class="fee-row">
        <span>{{ needsPay ? '本次需支付' : '商品金额' }}</span>
        <b :class="{ free: !needsPay, pay: needsPay }">{{ needsPay ? `¥${Number(p.sale_price).toFixed(2)}` : '免费' }}</b>
      </div>
      <template v-if="isDevice">
        <div class="fee-row">
          <span>发货方式</span>
          <b class="small">{{ deliveryText }}</b>
        </div>
      </template>
      <template v-else>
        <div class="fee-row">
          <span>首充要求</span>
          <b class="small">{{ firstChargeText }}</b>
        </div>
      </template>

      <label class="agree">
        <van-checkbox v-model="agreed" icon-size="15" checked-color="#e8542a" />
        <span>
          我已阅读并同意<em @click.prevent="showPrivacy = true">《个人信息使用授权书》</em>，{{ isDevice ? '授权用于本次设备发货与物流联系' : '授权平台在合法合规前提下收集与使用本人信息' }}
        </span>
      </label>
    </section>

    <!-- ============ 底部提交 ============ -->
    <div class="bar">
      <van-button
        type="danger"
        round
        block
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

    <!-- 个人信息使用授权书 -->
    <van-popup v-model:show="showPrivacy" position="bottom" round :style="{ maxHeight: '86%' }">
      <div class="sheet-head">
        <span>个人信息使用授权书</span>
        <van-icon name="cross" size="16" @click="showPrivacy = false" />
      </div>
      <div v-if="isDevice" class="privacy-body">
        <p class="privacy-intro">
          为完成设备发货、物流通知及售后联系，本人同意贵司在合法合规前提下收集并使用本次下单所需的
          收货人姓名、手机号码、收货地址与订单信息。
        </p>
        <div class="rule">
          <b>信息使用范围</b>
          <p>
            上述信息仅用于本次设备订单的发货、物流配送、签收通知与必要的售后联系，不用于运营商开卡、
            实名认证或其他与本次设备销售无关的用途。
          </p>
        </div>
        <p class="privacy-note">
          通过点击下方「我同意」按钮，本人确认已阅读、理解并同意授权贵司按照以上内容使用本次下单信息。
        </p>
      </div>
      <div v-else class="privacy-body">
        <p class="privacy-intro">
          在贵司办理流量卡、套餐及增值业务时，本人已充分了解并同意：贵司可在合法合规的前提下，
          收集并使用本人的客户信息。以下为本人对个人信息使用范围的确认与授权：
        </p>

        <div class="rule">
          <b>一、个人信息收集范围</b>
          <p>
            本人授权同意贵司合法收集并使用本人信息，相关个人信息包括但不限于：本人姓名、身份证件号码、
            手机号码、短信验证码、通信地址、收货信息，以及为完成实名认证、业务受理与风险控制所必需的
            证件照片、人像信息等。
          </p>
        </div>

        <div class="rule">
          <b>二、信息共享及使用目的</b>
          <p>
            为确保服务的连续性、准确性与高效性，本人同意贵司将上述个人信息提供给贵司的合作运营商
            （包括但不限于中国移动、中国联通、中国电信、中国广电及其授权合作商），并用于套餐类业务办理、
            通用流量包类业务办理、定向流量包类业务办理、权益+流量包办理、语音短信等业务的受理、审核、
            开卡、配送、激活及售后处理。贵司及合作方不得将上述信息用于与本次业务无关的用途。
          </p>
        </div>

        <div class="rule">
          <b>三、用户权益保护确认</b>
          <p>
            本人理解并尊重贵司对用户隐私权和知情权的保护。在贵司收集和使用本人个人信息之前，本人已获得
            关于信息使用目的、范围和方式的明确告知，并在此基础上给予同意。贵司应采取加密存储、访问控制
            等安全措施保护本人信息，并在达到法定或约定保存期限后删除或匿名化处理。
          </p>
        </div>

        <div class="rule">
          <b>四、授权撤回与权利保障</b>
          <p>
            本人有权依法查询、复制、更正、补充或删除本人信息，也可撤回本授权。撤回授权不影响撤回前基于
            授权已开展的信息处理活动的效力，但可能导致相关业务无法继续办理。如需行使上述权利，可通过
            店铺客服与我们联系。
          </p>
        </div>

        <p class="privacy-note">
          通过点击下方「我同意」按钮，本人确认已阅读、理解并同意授权贵司按照以上内容合法使用本人的
          个人信息。
        </p>
      </div>
      <div class="privacy-footer">
        <van-button type="danger" round block class="privacy-agree" @click="agreePrivacy">
          我同意
        </van-button>
      </div>
    </van-popup>

    <!-- 联系客服 -->
    <van-popup v-model:show="showService" position="bottom" round>
      <div class="sheet-head">
        <span>联系客服</span>
        <van-icon name="cross" size="16" @click="showService = false" />
      </div>
      <div class="service-body">
        <img v-if="siteCfg.site_service_qr" :src="siteCfg.site_service_qr" class="service-qr" alt="客服二维码" />
        <div v-else class="service-placeholder">
          <van-icon name="service-o" size="40" />
          <p>客服二维码未配置</p>
        </div>
        <p class="service-contact is-copy" @click="copyServiceContact(siteCfg.site_contact)">{{ siteCfg.site_contact || '请通过店铺页面联系客服' }}</p>
        <p v-if="siteCfg.site_service_qr || siteCfg.site_contact" class="service-tip">长按二维码识别，或点击联系方式复制</p>
      </div>
    </van-popup>
  </div>
  <van-loading v-else class="page-loading" vertical>加载中</van-loading>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
  import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router';
  import { showConfirmDialog, showToast, showImagePreview } from 'vant';
  import {
    getProductDetail, getNumbers, submitOrder, sendSmsCode, checkThree, fetchSiteConfig, parseAddress,
    ProductDetail as Detail, ProductSpec, SiteConfig, OPERATOR_LABEL, OPERATOR_COLOR,
  } from '../api';
  import MyUploader from './components/MyUploader.vue';
  import { promoOf, canShowBack, goBackOrShop, shopRoute } from '../utils/promo';
  import { getCaptchaToken } from '../utils/captcha';
  import { saveQueryAuth, saveOrderToken } from '../utils/orderAuth';
  import { buildRedirectUrl } from '../utils/redirect';
  import { copyServiceContact } from '../utils/service';
  import { loadRegions, summarizeServiceRegions, type RegionNode } from '../utils/region';
  import { setPageSeo } from '../utils/seo';
  import { productFirstChargeText, isDeviceProduct, productSupportedOperatorsText, productDeliveryText, productBandwidthText } from '../utils/productView';

  /**
   * 省市区数据：读 public/storage/regions.json
   *
   * 与后台「可发地区」选择器、后端校验**共用同一份数据**（scripts/gen-regions.mjs 生成），
   * 不再各自引 china-division，避免「后台有、C 端没有」的错位。
   * 统一 6 位码：省 110000 / 市 110100 / 区县 110101。
   */
  const regions = ref<RegionNode[]>([]);

  const route = useRoute();
  const router = useRouter();
  const showBack = canShowBack();
  const p = ref<Detail | null>(null);
  const submitting = ref(false);
  const selectedSpec = ref<ProductSpec | null>(null);
  const agreed = ref(false);
  const showPrivacy = ref(false);
  const showService = ref(false);

  const form = ref({
    receiver_name: '',
    receiver_phone: '',
    receiver_idcard: '',
    receiver_province: '',
    receiver_city: '',
    receiver_district: '',
    receiver_address: '',
    select_number: '',
  });
  const smartText = ref('');
  const parsingAddress = ref(false);
  const photoTokens = ref<Record<string, string>>({
    idcard_front: '', idcard_back: '', idcard_hand: '', photo4: '',
  });
  /** 字段级错误：提交时滚动到第一个错误，不再只弹一条 toast */
  const errors = ref<Record<string, string>>({});
  /** 上次下单手机号（只展示按钮，不自动填入，避免帮别人下单时误用） */
  const lastPhone = ref('');
  const maskedLastPhone = computed(() =>
    lastPhone.value ? `${lastPhone.value.slice(0, 3)}****${lastPhone.value.slice(-4)}` : '',
  );
  let submitted = false;

  /**
   * 三照示例图（系统统一配置，由 /h5/config 下发）
   *
   * 产品级不再存三照示例图 —— 拍摄规范是全站一致的，产品只需覆盖「自定义照片」。
   * main.ts 启动时也会拉一次，但那是异步的、且 computed 无法感知 window 赋值，
   * 所以这里自己拉一遍放 ref 里，示例图到达时自动渲染。
   */
  const photoDemo = ref({ front: '', back: '', hand: '', custom: '' });

  /** 店铺配置（客服二维码 / 联系方式），右上角客服入口使用 */
  const siteCfg = ref<SiteConfig>({ ...(window.__SITE_CONFIG__ ?? {}) });

  const loadPhotoDemo = async () => {
    // 下单页自己拉一次配置：智能填写开关可能刚在后台改过，
    // 不能只依赖 main.ts 启动时的全局缓存。
    const fresh = await fetchSiteConfig(submitPromo.value.user || undefined);
    if (fresh) {
      siteCfg.value = fresh;
      if (fresh.photo_demo) photoDemo.value = { ...photoDemo.value, ...fresh.photo_demo };
      return;
    }
    const cfg = window.__SITE_CONFIG__?.photo_demo;
    if (cfg?.front) {
      photoDemo.value = { ...photoDemo.value, ...cfg };
    }
  };

  const monthlyText = computed(() => {
    const a = p.value;
    if (!a) return '¥0';
    const fee = a.monthly_fee;
    if (fee !== null && fee !== undefined && fee !== '') {
      const n = Number(fee);
      return `¥${Number.isInteger(n) ? n : n.toFixed(2)}`;
    }
    const m = /(\d+(?:\.\d+)?)\s*元/.exec(`${a.subtitle || ''} ${a.title || ''}`);
    return m ? `¥${m[1]}` : '¥0';
  });

  /** 通用流量 / 通话：结构化字段缺失时从资费摘要解析（与列表、详情一致） */
  const flowText = computed(() => {
    const a = p.value;
    if (!a) return '0G';
    if (a.data_general) return a.data_general;
    const m = /(\d+(?:\.\d+)?)\s*G/i.exec(`${a.subtitle || ''} ${a.title || ''}`);
    return m ? `${m[1]}G` : '0G';
  });

  /** 定向流量：结构化字段优先，缺失时从资费摘要里抠「定向 30G」 */
  const directionalText = computed(() => {
    const a = p.value;
    if (!a) return '0G';
    if (a.data_directional) return a.data_directional;
    const m = /定向\s*(\d+(?:\.\d+)?\s*[GT]B?)/i.exec(`${a.subtitle || ''} ${a.title || ''}`);
    return m ? m[1].replace(/\s+/g, '') : '0G';
  });
  const bandwidthText = computed(() => {
    const v = productBandwidthText(p.value);
    return v === '—' ? '0M' : v;
  });

  const voiceText = computed(() => {
    const a = p.value;
    if (!a) return '0分钟';
    const raw = String(a.voice_minutes ?? '').trim();
    if (raw) return /^\d+(?:\.\d+)?$/.test(raw) ? `${raw}分钟` : raw;
    const m = /(\d+)\s*分钟/.exec(a.subtitle || '');
    return m ? `${m[1]}分钟` : '—';
  });
  const isBroadband = computed(() => p.value?.product_type === 'broadband');
  const isDevice = computed(() => isDeviceProduct(p.value));
  const supportedOperatorsText = computed(() => productSupportedOperatorsText(p.value));
  const deliveryText = computed(() => productDeliveryText(p.value));
  const salePriceText = computed(() => {
    const price = Number(p.value?.sale_price ?? 0);
    return `¥${price.toFixed(2).replace(/\.?0+$/, '')}`;
  });

  const operatorBg = computed(() => OPERATOR_COLOR[p.value?.operator || ''] ?? '#3d5177');
  const needsPay = computed(() => Number(p.value?.sale_price ?? 0) > 0);
  const firstChargeText = computed(() => productFirstChargeText(p.value, 40));

  /** 主图点击放大（无封面时是运营商色块，不响应） */
  const previewCover = () => {
    const src = p.value?.cover_img;
    if (!src) return;
    showImagePreview({ images: [src], closeable: true });
  };

  /** 授权书内「我同意」：同时勾选协议并关闭弹层 */
  const agreePrivacy = () => {
    agreed.value = true;
    showPrivacy.value = false;
  };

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

  // 姓名/身份证/手机号变化后，旧的短信验证码与三要素票据都失效
  watch(
    () => [form.value.receiver_name, form.value.receiver_idcard, form.value.receiver_phone],
    () => {
      if (!threePassed.value && !smsCode.value) return;
      threePassed.value = false;
      verifyToken.value = '';
      smsCode.value = '';
      if (countdownTimer) {
        clearInterval(countdownTimer);
        countdownTimer = undefined;
      }
      codeCountdown.value = 0;
      showToast('信息已修改，请重新完成核验或获取验证码');
    },
  );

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
    return r as Record<string, string[]>;
  });
  /** 可发省份编码集合（6 位码） */
  const allowedProvinces = computed(() =>
    allowed.value ? new Set(Object.keys(allowed.value)) : null,
  );
  const regionSummary = computed(() => summarizeServiceRegions(allowed.value, regions.value));

  /**
   * van-area 三级联动
   *
   * van-area 要求省份/城市/区县三个扁平字典，且靠 code 前缀做联动
   * （省 2 位 / 市 4 位 / 区 6 位）。我们统一用 6 位码，
   * 传进去时裁成 van-area 期望的长度，回填时再补回 6 位。
   */
  const areaList = computed(() => {
    const province_list: Record<string, string> = {};
    const city_list: Record<string, string> = {};
    const county_list: Record<string, string> = {};

    regions.value.forEach((prov) => {
      if (allowedProvinces.value && !allowedProvinces.value.has(prov.code)) return;
      province_list[prov.code.slice(0, 2)] = prov.name;

      const allowCities = allowed.value?.[prov.code];
      (prov.children ?? []).forEach((city) => {
        // 配了具体市就只放这些市；空数组 = 全省
        if (allowCities && allowCities.length && !allowCities.includes(city.code)) return;

        // 直辖市的市级为「市辖区 / 县」，对用户不友好，展示时换成省名
        const cityLabel =
          city.name === '市辖区' ? prov.name
            : city.name === '县' ? `${prov.name}（郊县）`
              : city.name;
        city_list[city.code.slice(0, 4)] = cityLabel;

        (city.children ?? []).forEach((area) => {
          county_list[area.code] = area.name;
        });
      });
    });

    return { province_list, city_list, county_list };
  });

  const regionDisplay = computed(() => {
    // 始终展示省 / 市 / 区三级；直辖市原始市级名「市辖区 / 县」做可读化展示
    const province = form.value.receiver_province;
    const rawCity = form.value.receiver_city;
    const city = rawCity === '市辖区' || rawCity === province
      ? province
      : rawCity === '县'
        ? `${province}（郊县）`
        : rawCity;
    return [province, city, form.value.receiver_district].filter((v) => v && v !== '').join(' ');
  });
  const regionHint = computed(() => regionSummary.value.hint);

  const onAreaConfirm = ({ selectedOptions }: any) => {
    const [pOpt, cOpt, dOpt] = selectedOptions ?? [];
    // van-area 的 text 是做过可读化展示的（直辖市「市辖区 / 县」被替换），
    // 提交给后端必须回查原始区划名，否则后端按名称反查编码会失败。
    const pPrefix = String(pOpt?.value ?? '');
    const cPrefix = String(cOpt?.value ?? '');
    const dCode = String(dOpt?.value ?? '');
    const pNode = regions.value.find((r) => r.code.slice(0, 2) === pPrefix);
    const cNode = (pNode?.children ?? []).find((c) => c.code.slice(0, 4) === cPrefix);
    const dNode = (cNode?.children ?? []).find((a) => a.code === dCode);
    form.value.receiver_province = pNode?.name ?? pOpt?.text ?? '';
    form.value.receiver_city = cNode?.name ?? cOpt?.text ?? '';
    form.value.receiver_district = dNode?.name ?? dOpt?.text ?? '';
    showArea.value = false;
  };

  /** 粘贴收货信息，自动拆分并回填 */
  const doParseAddress = async () => {
    const text = smartText.value.trim();
    if (!text) {
      showToast('请先粘贴收货信息');
      return;
    }
    const f = form.value;
    const hasInput = [f.receiver_name, f.receiver_phone, f.receiver_idcard, f.receiver_address]
      .some((v) => v !== '');
    if (hasInput) {
      try {
        await showConfirmDialog({
          title: '覆盖已填写内容？',
          message: '智能识别会覆盖姓名、手机号、身份证和地址，请确认。',
          confirmButtonText: '继续识别',
        });
      } catch {
        return;
      }
    }

    parsingAddress.value = true;
    try {
      const res = await parseAddress(text);
      const d = res.data;
      if (d.name) form.value.receiver_name = d.name;
      if (d.phone) form.value.receiver_phone = d.phone;
      if (d.idcard && !isDevice.value) form.value.receiver_idcard = d.idcard;
      if (d.address) form.value.receiver_address = d.address.slice(0, 100);

      if (d.province && d.city && d.district && d.district_code) {
        form.value.receiver_province = d.province;
        form.value.receiver_city = d.city;
        form.value.receiver_district = d.district;
      }

      const e: Record<string, string> = {};
      if (!d.name) e.receiver_name = '未识别到姓名，请补充';
      if (!d.phone) e.receiver_phone = '未识别到手机号，请补充';
      if (!isDevice.value && !d.idcard) {
        e.receiver_idcard = d.idcard_invalid ? '身份证校验位不正确，请核对' : '未识别到身份证号，请补充';
      }
      if (!d.district || d.conflict || (d.candidates?.length ?? 0) > 0) {
        e.region = '请选择收货地区';
      }
      errors.value = e;

      if (d.idcard_invalid) showToast('身份证校验位不正确，未自动填入');
      if (d.conflict || (d.candidates?.length ?? 0) > 0) {
        showToast('识别到多个地区，请手动选择');
        showArea.value = true;
      } else if (e.region) {
        showToast('请补充收货区县');
        showArea.value = true;
      } else if (d.missing?.length) {
        showToast('部分信息未识别，请补充');
      } else {
        showToast('已识别，请核对后提交');
      }
    } catch (e: any) {
      showToast(e?.message || '识别失败，请手动填写');
    } finally {
      parsingAddress.value = false;
    }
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
    const e: Record<string, string> = {};
    if (!f.receiver_name) e.receiver_name = isDevice.value ? '请填写收货人姓名' : '请填写姓名';
    if (!f.receiver_phone) e.receiver_phone = '请填写手机号';
    else if (!/^1[3-9]\d{9}$/.test(f.receiver_phone)) e.receiver_phone = '手机号格式不正确';
    if (!isDevice.value) {
      if (!f.receiver_idcard) e.receiver_idcard = '请填写身份证号';
      else if (!isValidIdcard(f.receiver_idcard)) e.receiver_idcard = '身份证号格式或校验位不正确';
    }
    if (!f.receiver_province || !f.receiver_city || !f.receiver_district) e.region = '请选择收货地区（省/市/区）';
    if (!f.receiver_address) e.receiver_address = '请填写详细地址';

    if (p.value?.need_select_number === 1 && !f.select_number) e.select_number = '请选择一个号码';

    if (p.value?.need_idcard_photos === 1) {
      const t = photoTokens.value;
      if (!t.idcard_front) e.photo = '请上传身份证人像面';
      else if (!t.idcard_back) e.photo = '请上传身份证国徽面';
      else if (!t.idcard_hand) e.photo = '请上传手持身份证照片';
    }
    if (!e.photo && p.value?.need_photo4 === 1 && !photoTokens.value.photo4) {
      e.photo = `请上传${p.value.photo4_title || '证件照片'}`;
    }
    if (needSms.value && !smsCode.value) e.sms_code = '请填写短信验证码';
    if (needThree.value && !threePassed.value) e.three = '请先完成三要素核验';
    if (!agreed.value) e.agreed = '请先阅读并同意《个人信息使用授权书》';

    errors.value = e;
    return Object.values(e)[0] ?? '';
  };

  const focusFirstError = () => {
    const first = Object.keys(errors.value)[0];
    if (!first) return;
    const el = document.querySelector(`[data-field="${first}"]`);
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
  };

  /* ---------------- 本地草稿（不缓存身份证/照片，避免敏感信息留在浏览器） ---------------- */
  const draftKey = () => `hz_order_draft_${String(route.params.id || '')}`;
  const saveDraft = () => {
    try {
      const f = form.value;
      sessionStorage.setItem(draftKey(), JSON.stringify({
        receiver_name: f.receiver_name,
        receiver_phone: f.receiver_phone,
        receiver_province: f.receiver_province,
        receiver_city: f.receiver_city,
        receiver_district: f.receiver_district,
        receiver_address: f.receiver_address,
        select_number: f.select_number,
      }));
    } catch {
      /* 隐私模式忽略 */
    }
  };
  const restoreDraft = () => {
    try {
      const raw = sessionStorage.getItem(draftKey());
      if (!raw) return;
      const d = JSON.parse(raw) as Record<string, string>;
      ['receiver_name', 'receiver_phone', 'receiver_province', 'receiver_city',
        'receiver_district', 'receiver_address', 'select_number'].forEach((k) => {
        if (d[k] && !form.value[k as keyof typeof form.value]) {
          (form.value as Record<string, string>)[k] = d[k];
        }
      });
    } catch {
      /* 忽略损坏草稿 */
    }
  };

  /**
   * 店铺上下文：仅用于拉取该店铺的站点配置。
   * 下单归属不再由前端提交，后端按 HttpOnly 店铺会话写入 promo_user / source。
   */
  const submitPromo = computed(() => promoOf(route.params));

  /** 多规格商品：校验并带出路由中的 spec_id；无效则退回详情页重新选择 */
  const initSelectedSpec = (): boolean => {
    const specs = p.value?.specs ?? [];
    if (!specs.length) {
      selectedSpec.value = null;
      return true;
    }
    const sid = Number(route.query.spec_id || 0);
    const found = specs.find((s) => Number(s.id) === sid && Number(s.status) === 1) ?? null;
    if (!found) {
      showToast('请先选择套餐规格');
      if (submitPromo.value.user) {
        router.replace(shopRoute('detail', { id: p.value?.id }, submitPromo.value));
      } else {
        router.replace(`/product/${p.value?.id ?? route.params.id}`);
      }
      return false;
    }
    selectedSpec.value = found;
    return true;
  };

  const submit = async () => {
    if ((p.value?.specs ?? []).length && !selectedSpec.value) {
      showToast('请选择套餐规格');
      return;
    }
    const err = validate();
    if (err) {
      focusFirstError();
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
      const payload = {
        product_id: (p.value as Detail).id,
        ...(selectedSpec.value ? { spec_id: selectedSpec.value.id } : {}),
        ...form.value,
        receiver_idcard: form.value.receiver_idcard.toUpperCase(),
        photos,
        sms_code: needSms.value ? smsCode.value : undefined,
        verify_token: needThree.value ? verifyToken.value : undefined,
      };
      let res;
      try {
        res = await submitOrder(payload);
      } catch (e: any) {
        // 风控要求人机验证：换取票据后自动重试一次
        if (e?.code === 428 && e?.data?.action === 'captcha') {
          const captchaToken = await getCaptchaToken();
          if (!captchaToken) throw e;
          res = await submitOrder({ ...payload, captcha_token: captchaToken });
        } else {
          throw e;
        }
      }
      submitted = true;
      try {
        sessionStorage.setItem('lastOrderPhone', form.value.receiver_phone);
        sessionStorage.removeItem(draftKey());
      } catch {
        /* 隐私模式/容量异常不影响订单已创建 */
      }
      saveOrderToken(
        res.data.order_no,
        res.data.order_token || '',
        res.data.order_token_expires_at || '',
      );
      if (res.data.query_token) {
        saveQueryAuth(
          form.value.receiver_phone,
          res.data.query_token,
          res.data.query_token_expires_at || '',
        );
      }
      if (res.data.need_pay) {
        router.replace({ name: 'pay', params: { orderNo: res.data.order_no } });
      } else if (Number(res.data.service_mode) === 2) {
        const target = buildRedirectUrl(res.data.redirect_url, {
          order_no: res.data.order_no,
          order_id: res.data.order_id,
          spec_id: selectedSpec.value?.id ?? res.data.spec_id ?? undefined,
        });
        if (target) {
          try {
            sessionStorage.setItem(`hz_redirect_done_${res.data.order_no}`, '1');
          } catch {
            /* 隐私模式忽略 */
          }
          window.location.href = target;
          return;
        }
        router.replace({ name: 'result', params: { orderNo: res.data.order_no } });
      } else {
        router.replace({ name: 'result', params: { orderNo: res.data.order_no } });
      }
    } catch (e: any) {
      if (e?.code === 428 && e?.data?.action === 'sms') {
        showToast('该手机号下单需要短信验证，请联系店铺客服');
      } else {
        showToast(e.message || '提交失败');
      }
    } finally {
      submitting.value = false;
    }
  };

  onMounted(async () => {
    // 示例图 / 区划数据 / 产品详情三者互不依赖，并行拉取
    loadPhotoDemo();
    const regionTask = loadRegions();
    try {
      const res = await getProductDetail(route.params.id as string);
      p.value = res.data;
      regions.value = await regionTask;
      // 下架产品只能看详情，直接下单链接跳回详情页
      if (Number(p.value.status ?? 1) === 2) {
        if (submitPromo.value.user) {
          router.replace(shopRoute('detail', { id: p.value.id }, submitPromo.value));
        } else {
          router.replace(`/product/${p.value.id}`);
        }
        return;
      }
      if (!initSelectedSpec()) return;
      setPageSeo({ title: `办理 ${p.value.title}`, noindex: true });
      // 上次手机号只作为可点击提示，不自动填入（避免帮别人下单时误用）
      lastPhone.value = sessionStorage.getItem('lastOrderPhone') ?? '';
      restoreDraft();
    } catch (e: any) {
      showToast(e.message || '产品不存在');
      // 已删除的产品不回首页，落到详情页的失效提示
      if (submitPromo.value.user) {
        router.replace(shopRoute('detail', { id: route.params.id }, submitPromo.value));
      } else {
        router.replace(`/product/${route.params.id}`);
      }
    }
  });

  watch(form, saveDraft, { deep: true });

  // 用户补全字段后及时清掉对应错误提示
  watch(
    form,
    (f) => {
      if (!Object.keys(errors.value).length) return;
      const e = { ...errors.value };
      const map: Record<string, string> = {
        receiver_name: 'receiver_name',
        receiver_phone: 'receiver_phone',
        receiver_idcard: 'receiver_idcard',
        receiver_address: 'receiver_address',
      };
      Object.entries(map).forEach(([field, key]) => {
        if ((f as any)[field]) delete e[key];
      });
      if (f.receiver_province && f.receiver_city && f.receiver_district) delete e.region;
      errors.value = e;
    },
    { deep: true },
  );

  onBeforeRouteLeave(async () => {
    if (submitted) return true;
    const dirty = !!(
      form.value.receiver_name || form.value.receiver_phone || form.value.receiver_idcard
      || form.value.receiver_address || form.value.select_number
      || Object.values(photoTokens.value).some(Boolean)
    );
    if (!dirty) return true;
    try {
      await showConfirmDialog({
        title: '离开当前页面？',
        message: '已填写的信息会保留在本机草稿中（身份证与照片不会缓存）。',
        confirmButtonText: '离开',
        cancelButtonText: '继续填写',
      });
      return true;
    } catch {
      return false;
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
  margin: 0; font-size: 16px; font-weight: 600; line-height: 22px; color: #1a1a1a;
  overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
}
.recap-spec {
  margin: 4px 0 0;
  color: #e8542a;
  font-size: 11.5px;
  line-height: 17px;
}
.recap-sub {
  margin: 3px 0 0; font-size: 12.5px; color: #969799;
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
/* 办理材料始终一行一个，宽屏也不改成两列 */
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

/* ---------- 底部结算 ---------- */
.bar {
  position: fixed; left: 0; right: 0; bottom: 0; z-index: 30;
  display: flex; align-items: center; gap: 12px;
  padding: 9px 14px calc(9px + env(safe-area-inset-bottom));
  background: rgba(255, 255, 255, 0.97);
  box-shadow: 0 -1px 6px rgba(20, 32, 56, 0.07);
}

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

<style scoped>
/* ==================== 统一视觉覆盖 ==================== */
.order-page {
  min-height: 100vh;
  padding-bottom: calc(108px + env(safe-area-inset-bottom));
  background: var(--bg);
}

/* ---------- 产品回执（左主图 / 右标题 + 数据） ---------- */
.recap {
  display: flex;
  align-items: center;
  gap: 10px;
  margin: 10px var(--gutter) 0;
  padding: 8px 12px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.recap-media {
  position: relative;
  display: block;
  flex: 0 0 56px;
  width: 56px;
  height: 56px;
  padding: 0;
  overflow: hidden;
  border: 0;
  border-radius: 9px;
  background: #f3f5f9;
  cursor: zoom-in;
}

.recap-cover {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.recap-fallback {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  width: 100%;
  height: 100%;
  color: #fff;
}

.recap-fallback i {
  font-style: normal;
  font-size: 9px;
  opacity: 0.85;
}

.recap-fallback b {
  font-size: 13px;
  font-weight: 700;
  letter-spacing: -0.3px;
}

.recap-zoom {
  position: absolute;
  right: 3px;
  bottom: 3px;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 18px;
  height: 18px;
  border-radius: 50%;
  background: rgba(17, 24, 39, 0.55);
  color: #fff;
}

.recap-main {
  flex: 1;
  min-width: 0;
}

.recap-title {
  display: -webkit-box;
  margin: 0;
  overflow: hidden;
  color: var(--ink);
  font-size: 16px;
  font-weight: 600;
  line-height: 22px;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.recap-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 7px;
}

.recap-chip {
  display: inline-flex;
  align-items: baseline;
  gap: 1px;
  padding: 2px 6px;
  border-radius: 4px;
  background: #f4f6f9;
  color: var(--muted);
  font-size: 9.5px;
  line-height: 15px;
  white-space: nowrap;
}

.recap-chip b {
  color: var(--ink);
  font-size: 11px;
  font-weight: 600;
}

.recap-chip.is-price {
  background: var(--brand-soft);
}

.recap-chip.is-price b {
  color: var(--brand);
}

/* 窄屏：主图小一点，给标题和标签留空间 */
@media (max-width: 340px) {
  .recap-media {
    flex: 0 0 52px;
    width: 52px;
    height: 52px;
  }

  /* 四枚标签改成 2×2，避免出现“3+1”的落单行 */
  .recap-meta {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 4px;
  }

  .recap-chip {
    justify-content: center;
  }
}

/* ---------- 导航栏客服 ---------- */
.nav-service {
  display: flex;
  padding: 10px;
  color: var(--ink);
}

/* ---------- 卡片 ---------- */
.card {
  margin: 12px var(--gutter) 0;
  padding: 16px;
  border-radius: var(--radius);
  background: var(--surface);
  box-shadow: var(--shadow);
}

.card-head {
  margin-bottom: 8px;
}

.card-title {
  color: var(--ink);
  font-size: 15px;
  font-weight: 600;
  line-height: 22px;
}

.card-title::before {
  width: 3px;
  height: 15px;
}

.card-hint {
  color: var(--faint);
  font-size: 10.5px;
}

.card-note {
  margin-top: 9px;
  padding: 8px 10px;
  border-radius: 8px;
  color: var(--muted);
  font-size: 10.5px;
  line-height: 16px;
}

/* 盾牌/提示图标与首行文字垂直居中对齐（icon 12px 对 16px 行高，补 2px） */
.card-note > .van-icon {
  flex: 0 0 auto;
  margin-top: 2px;
  line-height: 1;
}

.card-note.ok {
  color: #0b8b57;
}

.card-note.warn {
  color: #a86500;
}

/* ---------- 表单 ---------- */
.field {
  gap: 10px;
  min-height: 46px;
  padding: 11px 0;
  border-bottom: 1px solid var(--line);
}

.f-label {
  flex: 0 0 70px;
  color: var(--text);
  font-size: 12.5px;
}

.f-input {
  color: var(--ink);
  font-size: 16px;
}

.f-input::placeholder {
  color: var(--faint);
  font-size: 12.5px;
}

.field.has-error {
  border-bottom-color: rgba(238, 10, 36, 0.45);
}

.f-err {
  margin: 0 0 8px;
  /* 与输入框左边缘对齐：label 70px + gap 10px */
  padding-left: 80px;
  color: #ee0a24;
  font-size: 11px;
  line-height: 16px;
}

.f-last {
  margin: 6px 0 0 80px;
  padding: 0;
  border: 0;
  background: transparent;
  color: var(--brand);
  font-size: 11px;
}

.f-value {
  color: var(--ink);
  font-size: 16px;
}

.f-value.placeholder {
  color: var(--faint);
  font-size: 12.5px;
}

.f-eye {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  margin-right: -4px;
  color: var(--muted);
}

.f-send {
  height: 30px;
  padding: 0 11px;
  border-radius: 15px;
  background: var(--brand-soft);
  color: var(--brand);
  font-size: 11.5px;
  font-weight: 600;
}

/* ---------- 安全验证 ---------- */
.verify-block {
  margin-top: 14px;
  padding-top: 13px;
  border-top: 1px dashed var(--line);
}

.verify-title {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 2px;
}

.verify-title span {
  color: var(--ink);
  font-size: 12.5px;
  font-weight: 600;
}

.verify-title em {
  color: var(--faint);
  font-size: 10px;
  font-style: normal;
}

.verify-row {
  padding: 10px 0 2px;
}

.verify-info b {
  color: var(--ink);
  font-size: 12.5px;
}

.verify-info span {
  color: var(--muted);
  font-size: 10.5px;
}

/* ---------- 选号 ---------- */
.num-tools {
  margin-bottom: 11px;
}

.num-search {
  height: 36px;
  border-radius: 18px;
}

.num-search-input {
  font-size: 14px;
}

.num-grid {
  gap: 8px;
}

.num-item {
  height: 38px;
  border-color: var(--line);
  border-radius: 9px;
  background: #fafbfc;
  color: var(--ink);
  font-size: 13px;
}

.num-item.active {
  border-color: var(--brand);
  background: var(--brand-soft);
  color: var(--brand);
}

.num-refresh {
  width: 36px;
  height: 36px;
}

.num-empty {
  padding: 24px 0;
  color: var(--faint);
  font-size: 11px;
}

/* ---------- 费用与协议 ---------- */
.fee-row {
  padding: 8px 0;
  color: var(--muted);
  font-size: 12.5px;
}

.fee-row b {
  color: var(--ink);
  font-size: 13.5px;
}

.fee-row b.pay {
  color: #e8542a;
  font-weight: 700;
}

.fee-row b.free {
  color: var(--green);
}

.fee-row b.small {
  max-width: 64%;
  color: var(--text);
  font-size: 11.5px;
  font-weight: 400;
  line-height: 17px;
}

.agree {
  display: flex;
  align-items: flex-start;
  gap: 7px;
  margin-top: 11px;
  padding: 12px 0 0;
  border-top: 1px solid var(--line);
  color: var(--muted);
  font-size: 11.5px;
  line-height: 18px;
}

.agree > .van-checkbox {
  flex: 0 0 auto;
}

.agree > span {
  flex: 1;
  min-width: 0;
}

.agree em {
  display: inline-block;
  margin: -4px 0;
  padding: 4px 2px;
  color: var(--blue);
  font-size: 11px;
  font-style: normal;
  line-height: 16px;
}

/* ---------- 底部提交（整条只有一个全宽按钮） ---------- */
.bar {
  padding: 9px 14px calc(9px + env(safe-area-inset-bottom));
  background: rgba(255, 255, 255, 0.97);
  box-shadow: 0 -4px 18px rgba(21, 33, 56, 0.06);
  backdrop-filter: blur(12px);
}

.bar-btn {
  flex: 1;
  width: 100%;
  height: 46px;
  border: 0;
  font-size: 15px;
  font-weight: 600;
  letter-spacing: 0.3px;
}

/* ---------- 弹层 ---------- */
.sheet-head {
  padding: 16px 18px;
  border-bottom-color: var(--line);
  color: var(--ink);
  font-size: 15px;
}

.rules-body {
  max-height: 66vh;
  padding: 4px 18px calc(24px + env(safe-area-inset-bottom));
}

.rule b {
  color: var(--ink);
  font-size: 12.5px;
}

.rule p {
  color: var(--muted);
  font-size: 11.5px;
  line-height: 18px;
}

/* ---------- 个人信息授权书 ---------- */
.privacy-body {
  max-height: calc(86vh - 56px - 68px);
  overflow-y: auto;
  padding: 4px 18px 14px;
  -webkit-overflow-scrolling: touch;
}

.privacy-intro {
  margin: 10px 0 2px;
  color: var(--muted);
  font-size: 11.5px;
  line-height: 19px;
}

.privacy-note {
  margin: 12px 0 0;
  padding: 10px 12px;
  border-radius: 8px;
  background: #f7f8fa;
  color: var(--text);
  font-size: 11.5px;
  line-height: 19px;
}

.privacy-footer {
  padding: 10px 18px calc(12px + env(safe-area-inset-bottom));
  border-top: 1px solid var(--line);
  background: var(--surface);
}

.privacy-agree {
  height: 44px;
  font-size: 14px;
  font-weight: 600;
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

.page-loading {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 60vh;
}

/* ---------- 智能填写 ---------- */
.smart-card {
  padding: 0;
  overflow: hidden;
}

.smart-head {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  padding: 14px 16px 0;
  background: #fff;
  border: none;
  text-align: left;
}

.smart-title {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  color: var(--ink);
  font-size: 14px;
  font-weight: 600;
  flex: 0 0 auto;
}

.smart-desc {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: #969799;
  font-size: 11px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.smart-body {
  padding: 10px 16px 14px;
}

.smart-input {
  box-sizing: border-box;
  width: 100%;
  height: 92px;
  padding: 10px 12px;
  border: 1px solid #ebedf0;
  border-radius: 8px;
  background: #fafafa;
  color: var(--ink);
  font-family: inherit;
  font-size: 13px;
  line-height: 1.6;
  resize: none;
  scroll-margin-top: 70px;
  scroll-margin-bottom: 120px;
}

.smart-input:focus {
  border-color: #ee0a24;
  background: #fff;
  outline: none;
}

.smart-foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-top: 8px;
}

.smart-tip {
  color: #969799;
  font-size: 11px;
}
</style>
