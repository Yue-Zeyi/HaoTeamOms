<template>
  <!--
    产品详情弹窗（只读）
    ──────────────────────────────────────────
    产品管理页「详情」与订单管理页「产品名称」点击共用此组件。

    三个 Tab：基础（含资费/规格） / 办理与对接 / 内容。
    ⚠️ 弹窗头部已用标签展示「标题 / 状态 / 类型 / 运营商 / 结算模式」，
    正文不再重复列这几个字段——重复只会让弹窗显得啰嗦。
  -->
  <a-modal
    v-model:visible="visible"
    :width="820"
    :footer="false"
    :mask-closable="true"
    modal-class="product-detail-modal"
    unmount-on-close
  >
    <template #title>
      <div class="pd-title">
        <span class="pd-title-text">{{ data?.title || '产品详情' }}</span>
        <a-tag v-if="data" :color="statusColor(data.status)" size="small">{{ statusText(data) }}</a-tag>
        <a-tag v-if="data" size="small" :color="isDevice(data) ? 'orange' : isBroadband(data) ? 'purple' : 'arcoblue'">
          {{ typeText(data) }}
        </a-tag>
      </div>
    </template>

    <a-spin :loading="loading" style="width: 100%">
      <a-tabs v-if="data" v-model:active-key="tab" type="line" class="pd-tabs">
        <template #extra>
          <a-space :size="8" class="pd-quick-actions">
            <a-button size="small" :loading="linkLoading" @click="copyLink">
              <template #icon><icon-copy /></template>
              复制链接
            </a-button>
            <a-button size="small" type="primary" :loading="linkLoading" @click="openLink">
              <template #icon><icon-launch /></template>
              立即打开
            </a-button>
          </a-space>
        </template>
        <!-- ============ Tab1 基础（含资费与规格） ============ -->
        <a-tab-pane key="base" title="基础">
          <div class="pd-pane">
            <!-- 头部：封面 + 标签 + 时间 + 金额（标题在弹窗标题栏） -->
            <div class="pd-head">
              <div
                class="pd-cover"
                :class="{ 'is-clickable': !!data.cover_img }"
                @click="openPreview(data.cover_img)"
              >
                <img v-if="data.cover_img" :src="data.cover_img" alt="" />
                <div v-else class="pd-cover-empty"><icon-image /></div>
                <div v-if="data.cover_img" class="pd-cover-zoom"><icon-zoom-in /> 放大</div>
              </div>

              <div class="pd-head-main">
                <div class="pd-head-tags">
                  <a-tag v-if="isDevice(data)" size="small" color="orange">
                    支持 {{ supportedOperatorsText(data) || '—' }}
                  </a-tag>
                  <a-tag v-else-if="data.operatorText || data.operator" size="small" :color="opColor(data.operator || '')">
                    {{ data.operatorText || opName(data.operator) }}
                  </a-tag>
                  <a-tag v-if="!isDevice(data) && perm.has('product.commission_view') && rebateName(data)" size="small" color="orange">{{ rebateName(data) }}</a-tag>
                </div>
                <div class="pd-sub">{{ data.subtitle || '—' }}</div>
                <div class="pd-head-meta">
                  <span class="pd-meta-item">产品 ID <b>#{{ data.id }}</b></span>
                  <span class="pd-meta-item">排序 <b>{{ data.sort ?? 0 }}</b></span>
                  <span class="pd-meta-item">销量 <b>{{ data.sold_count ?? 0 }}</b></span>
                </div>
                <div class="pd-head-meta">
                  <span class="pd-meta-item">创建 <b>{{ data.created_at || '—' }}</b></span>
                  <span class="pd-meta-item is-accent">最后修改 <b>{{ data.updated_at || '—' }}</b></span>
                </div>
              </div>

              <div class="pd-money">
                <div v-if="perm.has('product.commission_view')" class="pd-money-block">
                  <span class="pd-money-label">佣金</span>
                  <span class="pd-money-commission">¥{{ moneyText(data.upstream_commission ?? 0) }}</span>
                </div>
                <div class="pd-money-block">
                  <span class="pd-money-label">售价</span>
                  <span v-if="Number(data.sale_price) > 0" class="pd-money-price">¥{{ moneyText(data.sale_price) }}</span>
                  <span v-else class="pd-money-free">免费下单</span>
                </div>
              </div>
            </div>

            <!-- 设备：不展示号卡资费与规格，只保留销售/发货信息 -->
            <template v-if="isDevice(data)">
              <div class="pd-block-title">设备销售信息</div>
              <div class="pd-grid">
                <div class="pd-cell"><span class="pd-cell-label">售价</span><span class="pd-cell-value">{{ Number(data.sale_price) > 0 ? `¥${moneyText(data.sale_price)}` : '免费' }}</span></div>
                <div class="pd-cell"><span class="pd-cell-label">发货方式</span><span class="pd-cell-value">{{ data.delivery_method || '—' }}</span></div>
                <div class="pd-cell"><span class="pd-cell-label">适用年龄</span><span class="pd-cell-value">{{ ageText(data) }}</span></div>
                <div class="pd-cell is-wide"><span class="pd-cell-label">支持运营商</span><span class="pd-cell-value">{{ supportedOperatorsText(data) || '—' }}</span></div>
                <div class="pd-cell is-wide"><span class="pd-cell-label">配送范围</span><span class="pd-cell-value is-wrap">{{ regionText(data) }}</span></div>
              </div>
            </template>

            <template v-else>
            <!-- 资费与规格：四个核心指标固定一行 -->
            <div class="pd-block-title">资费与规格</div>
            <div class="pd-grid is-4">
              <div class="pd-cell"><span class="pd-cell-label">{{ priceLabel(data) }}</span><span class="pd-cell-value">{{ monthlyFeeText(data) }}</span></div>
              <div class="pd-cell">
                <span class="pd-cell-label">{{ isBroadband(data) ? '宽带速率' : '通用流量' }}</span>
                <span class="pd-cell-value">{{ generalText(data) }}</span>
              </div>
              <div class="pd-cell">
                <span class="pd-cell-label">{{ isBroadband(data) ? '附加说明' : '定向流量' }}</span>
                <span class="pd-cell-value">{{ directionalText(data) }}</span>
              </div>
              <div class="pd-cell"><span class="pd-cell-label">通话</span><span class="pd-cell-value">{{ voiceText(data) }}</span></div>
            </div>

            <div class="pd-grid">
              <div class="pd-cell"><span class="pd-cell-label">合约期</span><span class="pd-cell-value">{{ data.contract_period || '—' }}</span></div>
              <div class="pd-cell"><span class="pd-cell-label">年龄限制</span><span class="pd-cell-value">{{ ageText(data) }}</span></div>
              <div class="pd-cell"><span class="pd-cell-label">{{ isBroadband(data) ? '安装方式' : '配送方式' }}</span><span class="pd-cell-value">{{ data.delivery_method || '—' }}</span></div>
              <template v-if="isBroadband(data)">
                <div class="pd-cell"><span class="pd-cell-label">上行速率</span><span class="pd-cell-value">{{ data.broadband_up_rate || '—' }}</span></div>
                <div class="pd-cell"><span class="pd-cell-label">安装费</span><span class="pd-cell-value">{{ installCostText(data) }}</span></div>
              </template>
              <div v-if="perm.has('product.commission_view')" class="pd-cell is-wide"><span class="pd-cell-label">结算规则说明</span><span class="pd-cell-value is-wrap">{{ data.settlement_note || '—' }}</span></div>
            </div>

            <template v-if="(data.specs || []).length">
              <div class="pd-block-title mt">套餐规格（{{ data.specs.length }}）</div>
              <div class="pd-tags">
                <a-tag
                  v-for="spec in data.specs"
                  :key="spec.id"
                  size="small"
                  :color="Number(spec.status) === 1 ? 'arcoblue' : 'gray'"
                >
                  {{ spec.spec_name }}<template v-if="spec.spec_desc"> · {{ spec.spec_desc }}</template>
                  <template v-if="spec.redirect_url"> · 独立跳转链接</template>
                </a-tag>
              </div>
            </template>
            </template>

            <!-- 开放 API：仅已开放产品展示 -->
            <template v-if="Number(data.openapi_enabled) === 1">
              <div class="pd-block-title mt">开放 API</div>
              <div class="pd-grid">
                <div class="pd-cell"><span class="pd-cell-label">开放状态</span><span class="pd-cell-value">已开放</span></div>
                <template v-if="perm.has('product.api_pricing_view')">
                <div class="pd-cell">
                  <span class="pd-cell-label">API 价格</span>
                  <span class="pd-cell-value">{{ data.openapi_price !== null && data.openapi_price !== undefined ? `¥${moneyText(data.openapi_price)}` : '回退商品价格' }}</span>
                </div>
                <div class="pd-cell">
                  <span class="pd-cell-label">API 佣金</span>
                  <span class="pd-cell-value">{{ data.openapi_commission !== null && data.openapi_commission !== undefined ? `¥${moneyText(data.openapi_commission)}` : '回退佣金' }}</span>
                </div>
                </template>
              </div>
            </template>

            <!-- 基本信息：只列头部没有的运营字段 -->
            <div class="pd-block-title mt">基本信息</div>
            <div class="pd-grid is-2">
              <div class="pd-cell"><span class="pd-cell-label">店铺展示</span><span class="pd-cell-value">{{ Number(data.hide_in_shop) === 1 ? '仅分享链接可见（店铺隐藏）' : '店铺正常展示' }}</span></div>
              <div class="pd-cell"><span class="pd-cell-label">办理方式</span><span class="pd-cell-value">{{ serviceModeText(data.service_mode) }}</span></div>
              <div v-if="Number(data.service_mode) !== 0" class="pd-cell"><span class="pd-cell-label">跳转链接</span><span class="pd-cell-value is-wrap pd-mono">{{ data.redirect_url || '—' }}</span></div>
              <div class="pd-cell"><span class="pd-cell-label">定时下架</span><span class="pd-cell-value">{{ data.take_down_time || '未设置' }}</span></div>
              <div v-if="!isDevice(data)" class="pd-cell"><span class="pd-cell-label">归属地说明</span><span class="pd-cell-value">{{ data.location_desc || '—' }}</span></div>
              <div class="pd-cell is-wide">
                <span class="pd-cell-label">封面图地址</span>
                <span class="pd-cell-value is-wrap pd-mono">{{ data.cover_img || '未上传' }}</span>
              </div>
            </div>

            <div class="pd-block">
              <div class="pd-block-title">产品卖点</div>
              <div v-if="(data.selling_points || []).length" class="pd-tags">
                <a-tag v-for="pt in data.selling_points" :key="pt" size="small" color="arcoblue">{{ pt }}</a-tag>
              </div>
              <div v-else class="pd-empty-line">未设置卖点</div>
            </div>

            <!-- 首充 / 激活说明放在基础信息，内容 Tab 只保留详情图文 -->
            <div v-if="!isDevice(data) && (data.first_charge_desc || data.activation_desc || data.delivery_desc)" class="pd-block">
              <div class="pd-block-title">说明文案</div>
              <div class="pd-richtext">
                <template v-if="data.first_charge_desc">
                  <div class="pd-rt-label">首充说明</div>
                  <div class="pd-rt-body" v-html="data.first_charge_desc" />
                </template>
                <template v-if="data.activation_desc">
                  <div class="pd-rt-label">激活说明</div>
                  <div class="pd-rt-body" v-html="data.activation_desc" />
                </template>
                <template v-if="data.delivery_desc">
                  <div class="pd-rt-label">发货/安装说明</div>
                  <div class="pd-rt-body" v-html="data.delivery_desc" />
                </template>
              </div>
            </div>
          </div>
        </a-tab-pane>

        <!-- ============ Tab2 办理与对接 ============ -->
        <a-tab-pane v-if="!isDevice(data)" key="require" title="办理与对接">
          <div class="pd-pane">
            <div class="pd-block-title">办理要求</div>
            <div class="pd-grid">
              <div class="pd-cell"><span class="pd-cell-label">下单验证方式</span><span class="pd-cell-value">{{ verifyModeText(data.verify_mode) }}</span></div>
              <div class="pd-cell"><span class="pd-cell-label">需要选号</span><span class="pd-cell-value">{{ Number(data.need_select_number) === 1 ? '是' : '否' }}</span></div>
              <div class="pd-cell"><span class="pd-cell-label">照片要求</span><span class="pd-cell-value">{{ photoText(data) }}</span></div>
              <!-- 自定义照片的标题与提示合并成一格，避免出现两个「—」占位 -->
              <div class="pd-cell is-wide">
                <span class="pd-cell-label">自定义照片说明（标题 / 提示）</span>
                <span class="pd-cell-value is-wrap">{{ photo4Text(data) }}</span>
              </div>
              <div class="pd-cell is-wide">
                <span class="pd-cell-label">配送范围</span>
                <span class="pd-cell-value is-wrap">{{ regionText(data) }}</span>
              </div>
            </div>

            <!-- 自定义照片示例图（产品级；三照示例图是系统级，不在此展示） -->
            <div v-if="data.photo4_demo" class="pd-block">
              <div class="pd-block-title">自定义照片示例图</div>
              <img class="pd-thumb" :src="data.photo4_demo" alt="" @click="openPreview(data.photo4_demo)" />
            </div>

            <template v-if="perm.has('product.upstream_info_view')">
            <div class="pd-block-title mt">对接信息</div>
            <div class="pd-grid">
              <div class="pd-cell"><span class="pd-cell-label">来源</span><span class="pd-cell-value">{{ data.sourceText || (Number(data.source_type) === 2 ? '上游导入' : '本地创建') }}</span></div>
              <div class="pd-cell"><span class="pd-cell-label">对接渠道</span><span class="pd-cell-value">{{ data.channelName || '本地' }}</span></div>
              <div class="pd-cell"><span class="pd-cell-label">上游产品编码</span><span class="pd-cell-value pd-mono">{{ data.channel_product_code || '—' }}</span></div>
              <!-- 选号接口偶尔与提单接口用不同编码，属于对接细节 -->
              <div class="pd-cell"><span class="pd-cell-label">选号接口编码</span><span class="pd-cell-value pd-mono">{{ data.select_number_code || '（沿用上游编码）' }}</span></div>
              <div class="pd-cell is-span2"><span class="pd-cell-label">渠道备注（内部）</span><span class="pd-cell-value">{{ data.channel_note || '—' }}</span></div>
            </div>

            <div v-if="hasUpstreamRaw(data)" class="pd-block">
              <a-collapse :bordered="false" expand-icon-position="right">
                <a-collapse-item key="raw" header="上游原始数据（upstream_raw）">
                  <pre class="pd-code">{{ prettyJson(data.upstream_raw) }}</pre>
                </a-collapse-item>
              </a-collapse>
            </div>
            </template>
          </div>
        </a-tab-pane>

        <!-- ============ Tab3 详情图文 ============ -->
        <a-tab-pane key="content" title="详情图文">
          <div class="pd-pane">
            <template v-if="data.detail_content">
              <div class="pd-rt-body" v-html="data.detail_content" />
            </template>
            <div v-else class="pd-empty-line">该产品未配置详情图文</div>
          </div>
        </a-tab-pane>
      </a-tabs>
    </a-spin>
  </a-modal>

  <!-- 图片预览 -->
  <a-image-preview
    v-if="previewSrc"
    :src="previewSrc"
    :visible="!!previewSrc"
    @close="previewSrc = ''"
  />
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import { moneyShort } from '@/utils';
  import { getShareProduct } from '@/api/share';
  import { writeClipboard } from '@/utils/clipboard';
  import usePermission from '@/hooks/permission';

  /**
   * 产品只读详情弹窗
   *
   * 产品管理页与订单管理页共用；数据由调用方传 getProductDetail 的结果，
   * 组件内不发请求。
   */
  const props = defineProps<{
    visible: boolean;
    /** getProductDetail 的 data（products 表整行 + 若干派生字段） */
    product: Record<string, any> | null;
    loading?: boolean;
  }>();

  const emit = defineEmits<{ (e: 'update:visible', v: boolean): void }>();

  const visible = computed({
    get: () => props.visible,
    set: (v: boolean) => emit('update:visible', v),
  });

  const perm = usePermission();
  const data = computed(() => props.product);

  /** 当前 Tab（弹窗每次重新挂载，默认回「基础」） */
  const tab = ref('base');

  /* ---------------- 下单链接快捷操作 ---------------- */

  const linkLoading = ref(false);
  const productLink = ref('');

  /** 产品下单链接（当前登录账户的店铺路径，接口内部走 /admin/share/product） */
  const resolveProductLink = async (): Promise<string> => {
    if (productLink.value) return productLink.value;
    const id = Number(data.value?.id ?? 0);
    if (!id) return '';
    const res = await getShareProduct(id);
    productLink.value = String(res?.product_link ?? '');
    return productLink.value;
  };

  const copyLink = async () => {
    linkLoading.value = true;
    try {
      const link = await resolveProductLink();
      if (!link) {
        Message.warning('当前账户没有店铺标识，无法生成下单链接');
        return;
      }
      const ok = await writeClipboard(link);
      ok ? Message.success('下单链接已复制') : Message.error('复制失败，请手动复制');
    } catch (e: any) {
      Message.error(e?.message || '获取下单链接失败');
    } finally {
      linkLoading.value = false;
    }
  };

  const openLink = async () => {
    linkLoading.value = true;
    // 先同步打开窗口，避免 await 之后被浏览器拦截弹窗
    const win = window.open('', '_blank');
    try {
      const link = await resolveProductLink();
      if (!link) {
        win?.close();
        Message.warning('当前账户没有店铺标识，无法生成下单链接');
        return;
      }
      if (win) {
        win.opener = null;
        win.location.replace(link);
      } else {
        window.open(link, '_blank', 'noopener,noreferrer');
      }
    } catch (e: any) {
      win?.close();
      Message.error(e?.message || '获取下单链接失败');
    } finally {
      linkLoading.value = false;
    }
  };

  // 打开弹窗时静默预取；切换产品时清空缓存
  watch(
    () => [props.visible, data.value?.id] as const,
    ([v]) => {
      if (!v) return;
      productLink.value = '';
      resolveProductLink().catch(() => {});
    },
  );

  // 组件实例常驻（父页面不销毁），每次打开都要回到第一个 Tab，
  // 否则会停在上次查看的产品所停留的 Tab 上
  watch(
    () => props.visible,
    (v) => {
      if (v) tab.value = 'base';
    },
  );

  /* ---------------- 图片预览 ---------------- */

  const previewSrc = ref('');
  const openPreview = (src?: string | null) => {
    if (!src) return;
    previewSrc.value = src;
  };

  /* ---------------- 展示辅助 ---------------- */

  /** 金额：只返回数字文本，模板自己带 ¥（否则渲染成 ¥¥125） */
  const moneyText = (v: number | string | null | undefined) => moneyShort(v ?? 0, { prefix: '' });

  const isBroadband = (p: Record<string, any>) => p.product_type === 'broadband';
  const isDevice = (p: Record<string, any>) => p.product_type === 'device';
  const priceLabel = (p: Record<string, any>) =>
    isBroadband(p) && Number(p.broadband_payment_model ?? 0) === 1 ? '年费' : '月租';
  const supportedOperatorsText = (p: Record<string, any>) => {
    const map: Record<string, string> = { mobile: '移动', unicom: '联通', telecom: '电信', broadcast: '广电' };
    return (Array.isArray(p.supported_operators) ? p.supported_operators : [])
      .map((v: string) => map[v] || '')
      .filter(Boolean)
      .join(' / ');
  };

  /**
   * 资费字段兜底
   *
   * 上游导入的产品常常只有 subtitle（如「成都七仔卡39.9元包255G+200分钟」），
   * monthly_fee / data_general / voice_minutes 全是 NULL。
   * C 端已用这套正则兜底，后台详情不兜底就会出现「月租 —」但卡片上明明写着 39.9 元。
   */
  const parseFromText = (p: Record<string, any>, re: RegExp): string => {
    const text = `${p.subtitle ?? ''} ${p.title ?? ''}`;
    const m = String(text).match(re);
    return m ? m[0].replace(/\s+/g, '') : '';
  };

  const monthlyFeeText = (p: Record<string, any>) => {
    const v = String(p.monthly_fee ?? '').trim();
    if (v) return `¥${moneyText(v)}`;
    const parsed = parseFromText(p, /(\d+(?:\.\d+)?)\s*元/);
    return parsed ? `¥${parsed.replace('元', '')}` : '—';
  };

  const installCostText = (p: Record<string, any>) => {
    const n = Number(p.broadband_install_cost ?? 0);
    if (!Number.isFinite(n) || n <= 0) return '—';
    return `¥${moneyText(n)}`;
  };

  const generalText = (p: Record<string, any>) => {
    const v = String(p.data_general ?? '').trim();
    if (v) return v;
    if (isBroadband(p)) {
      const m = `${p.title ?? ''} ${p.subtitle ?? ''}`.match(/(\d+)\s*M(?![a-zA-Z]*B)/i);
      return m ? `${m[1]}M` : '—';
    }
    return parseFromText(p, /\d+\s*[GT]B?/i) || '—';
  };

  const directionalText = (p: Record<string, any>) => {
    const v = String(p.data_directional ?? '').trim();
    return v || parseFromText(p, /定向\s*\d+\s*[GT]B?/i) || '—';
  };

  const voiceText = (p: Record<string, any>) => {
    const v = String(p.voice_minutes ?? '').trim();
    if (v) return /^\d+(?:\.\d+)?$/.test(v) ? `${v}分钟` : v;
    return parseFromText(p, /\d+\s*分钟/) || '—';
  };


  const typeText = (p: Record<string, any>) =>
    p.typeText || (p.product_type === 'broadband' ? '宽带' : p.product_type === 'device' ? '设备' : '号卡');

  const statusText = (p: Record<string, any>) =>
    p.statusText || ({ 0: '草稿', 1: '上架', 2: '下架' } as Record<number, string>)[p.status] || '—';

  const statusColor = (v: number) =>
    ({ 0: 'gray', 1: 'green', 2: 'orange' } as Record<number, string>)[v] ?? 'gray';

  /** 结算模式（列表接口给 rebateText，详情接口只有 rebate_type，这里统一算） */
  const rebateName = (p: Record<string, any>) => {
    if (p.rebateText) return String(p.rebateText);
    const t = Number(p.rebate_type);
    return t === 1 ? '月返' : t === 2 ? '秒返' : '';
  };

  const opName = (v?: string | null) =>
    ({ mobile: '移动', unicom: '联通', telecom: '电信', broadcast: '广电' } as Record<string, string>)[v ?? ''] ?? '—';

  const opColor = (v: string) =>
    ({ mobile: 'blue', unicom: 'red', telecom: 'green', broadcast: 'purple' } as Record<string, string>)[v] ?? 'gray';

  const serviceModeText = (v: number | string) =>
    ({ 1: '直接跳转外链', 2: '下单后跳转外链' } as Record<number, string>)[Number(v)] ?? '系统内下单';

  const verifyModeText = (v: number | string) =>
    ({
      0: '无需验证',
      1: '短信验证',
      2: '实名核验（三要素）',
      3: '双重验证（短信+三要素）',
    } as Record<number, string>)[Number(v)] ?? '无需验证';

  /**
   * 照片要求（三照 + 自定义照片合并表述）
   *
   * 三照（need_idcard_photos）与自定义照片（need_photo4）是两个独立开关，
   * 但运营只关心「这个产品一共要几张照片」，所以合并成一个字段：
   *   都开 → 四张（三照 + 自定义） / 只开三照 → 三张 / 只开自定义 → 一张 / 都不开 → 无需
   */
  const photoText = (p: Record<string, any>) => {
    const idcard = Number(p.need_idcard_photos) === 1;
    const custom = Number(p.need_photo4) === 1;
    if (idcard && custom) return '四张（三照 + 自定义）';
    if (idcard) return '三张（三照）';
    if (custom) return '一张（自定义）';
    return '无需照片';
  };

  /** 自定义照片的标题与提示合并成一句 */
  const photo4Text = (p: Record<string, any>) => {
    const title = String(p.photo4_title ?? '').trim();
    const prompt = String(p.photo4_prompt ?? '').trim();
    if (!title && !prompt) return Number(p.need_photo4) === 1 ? '沿用默认文案' : '—';
    return [title, prompt].filter(Boolean).join('：');
  };

  const ageText = (p: Record<string, any>) => {
    const a = p.age_min;
    const b = p.age_max;
    if ((a === null || a === undefined) && (b === null || b === undefined)) return '不限';
    if (a !== null && a !== undefined && b !== null && b !== undefined) return `${a}-${b} 岁`;
    return a !== null && a !== undefined ? `${a} 岁以上` : `${b} 岁以下`;
  };

  /** 可发地区：优先用调用方转好的文本 */
  const regionText = (p: Record<string, any>) => {
    if (typeof p.regionText === 'string' && p.regionText) return p.regionText;
    const r = p.service_regions;
    if (!r || (typeof r === 'object' && !Object.keys(r).length)) return '全国可发';
    return `已限制 ${Object.keys(r).length} 个省份（详见产品编辑页）`;
  };

  const hasUpstreamRaw = (p: Record<string, any>) => {
    const raw = p.upstream_raw;
    if (!raw) return false;
    if (typeof raw === 'object') return Object.keys(raw as object).length > 0;
    const s = String(raw).trim();
    return s !== '' && s !== '{}';
  };

  const prettyJson = (v: unknown) => {
    let obj: unknown = v;
    if (typeof v === 'string') {
      try {
        obj = JSON.parse(v);
      } catch {
        return v;
      }
    }
    try {
      return JSON.stringify(obj, null, 2);
    } catch {
      return String(v);
    }
  };
</script>

<style scoped lang="less">
  .pd-title {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .pd-title-text {
    overflow: hidden;
    max-width: 480px;
    font-weight: 600;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  /* Tab 栏与内容之间的间距 */
  .pd-tabs {
    margin-top: -4px;

    :deep(.arco-tabs-content) {
      padding-top: 14px;
    }
  }

  /* 内容区：固定高度内部滚动，弹窗高度不随 Tab / 内容变化 */
  .pd-pane {
    display: flex;
    flex-direction: column;
    gap: 12px;
    height: clamp(360px, calc(100vh - 300px), 760px);
    padding-right: 4px;
    overflow-y: auto;
  }

  /*
   * 关键：内容超出 max-height 时只能滚动，不能压缩子项。
   * 否则 .pd-grid 作为 flex 子项会被压扁，单元格文字被遮挡。
   */
  .pd-pane > * {
    flex: 0 0 auto;
  }

  /* ===== 头部 ===== */
  .pd-head {
    display: flex;
    gap: 16px;
    padding-bottom: 14px;
    border-bottom: 1px solid var(--color-border-1);
  }

  .pd-cover {
    position: relative;
    flex: 0 0 96px;
    width: 96px;
    height: 96px;
    overflow: hidden;
    background: var(--color-fill-1);
    border-radius: 8px;

    img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }

    &.is-clickable {
      cursor: zoom-in;
    }
  }

  .pd-cover-empty {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 100%;
    color: var(--color-text-4);
    font-size: 26px;
  }

  .pd-cover-zoom {
    position: absolute;
    inset: auto 0 0 0;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 3px;
    padding: 2px 0;
    color: #fff;
    font-size: 11px;
    background: rgba(0, 0, 0, 0.5);
    opacity: 0;
    transition: opacity 0.2s;
  }

  .pd-cover.is-clickable:hover .pd-cover-zoom {
    opacity: 1;
  }

  .pd-head-main {
    flex: 1;
    min-width: 0;
  }

  .pd-head-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }

  .pd-sub {
    margin-top: 7px;
    color: var(--color-text-2);
    font-size: 13px;
    line-height: 20px;
  }

  .pd-head-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
    margin-top: 7px;
  }

  .pd-meta-item {
    color: var(--color-text-3);
    font-size: 12px;

    b {
      color: var(--color-text-1);
      font-weight: 600;
    }

    /* 最后修改时间用主色强调 */
    &.is-accent b {
      color: rgb(var(--arcoblue-6));
    }
  }

  .pd-money {
    display: flex;
    flex-direction: column;
    gap: 8px;
    flex: 0 0 auto;
    padding-left: 16px;
    border-left: 1px dashed var(--color-border-2);
  }

  .pd-money-block {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 2px;
  }

  .pd-money-label {
    color: var(--color-text-3);
    font-size: 11px;
  }

  .pd-money-commission {
    color: rgb(var(--red-6));
    font-weight: 600;
    font-size: 18px;
    line-height: 24px;
    white-space: nowrap;
  }

  .pd-money-price {
    color: rgb(var(--orange-6));
    font-weight: 600;
    font-size: 15px;
    white-space: nowrap;
  }

  .pd-money-free {
    color: rgb(var(--green-6));
    font-weight: 600;
    font-size: 13px;
    white-space: nowrap;
  }

  /**
   * 数据网格
   *
   * ⚠️ 不要用「容器铺灰底 + 1px gap」画分隔线：
   *    格子数凑不满一行时，空槽位会露出灰底，看起来像一块脏斑。
   *    改为每个单元格自己描边框（inset box-shadow），空槽位就是干净白底。
   */
  .pd-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 1px;
    overflow: visible;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 6px;

    /* 四个核心资费指标一行 */
    &.is-4 {
      grid-template-columns: repeat(4, minmax(0, 1fr));
    }

    /* 稀疏字段用两列，避免为了凑 3 的倍数硬塞占位格 */
    &.is-2 {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }

  .pd-cell {
    display: flex;
    min-width: 0;
    min-height: 58px;
    flex-direction: column;
    gap: 3px;
    padding: 9px 12px;
    background: var(--color-bg-2);
    /* 用内阴影描边，格子间不留可见间隙，空槽位也不会露底色 */
    box-shadow: inset 0 0 0 1px var(--color-border-1);

    &.is-wide {
      grid-column: 1 / -1;
    }

    /* 三列网格里跨两列（与旁边的单列格拼满一行） */
    &.is-span2 {
      grid-column: span 2;
    }
  }

  .pd-cell-label {
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 16px;
  }

  .pd-cell-value {
    min-height: 20px;
    color: var(--color-text-1);
    font-size: 13px;
    line-height: 20px;
    white-space: normal;
    word-break: break-word;

    &.is-wrap {
      word-break: break-all;
    }
  }

  .pd-mono {
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 12px;
  }

  /* ===== 普通区块（无网格） ===== */
  .pd-block {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  .pd-block-title {
    color: var(--color-text-2);
    font-weight: 600;
    font-size: 13px;

    /* 多个区块挨着时留点上间距 */
    &.mt {
      margin-top: 6px;
    }

    &::before {
      display: inline-block;
      width: 3px;
      height: 12px;
      margin-right: 7px;
      vertical-align: -1px;
      background: rgb(var(--arcoblue-6));
      border-radius: 2px;
      content: '';
    }
  }

  .pd-empty-line {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .pd-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }

  .pd-thumb {
    width: 84px;
    height: 84px;
    object-fit: cover;
    border: 1px solid var(--color-border-1);
    border-radius: 6px;
    cursor: zoom-in;
  }

  /* ===== 富文本 ===== */
  .pd-richtext {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }

  .pd-rt-label {
    color: var(--color-text-2);
    font-size: 12px;
    font-weight: 500;
  }

  .pd-rt-body {
    padding: 10px 12px;
    color: var(--color-text-2);
    font-size: 13px;
    line-height: 20px;
    background: var(--color-fill-1);
    border-radius: 6px;

    :deep(img) {
      max-width: 100%;
      height: auto;
    }

    :deep(p) {
      margin: 0 0 6px;

      &:last-child {
        margin-bottom: 0;
      }
    }
  }

  /* 折叠区去掉外框 */
  :deep(.arco-collapse-item) {
    border: none;
  }

  :deep(.arco-collapse-item-header) {
    padding-left: 0;
    padding-right: 0;
    color: var(--color-text-2);
    font-weight: 600;
    font-size: 13px;
    background: transparent;
    border-bottom: none;
  }

  :deep(.arco-collapse-item-content) {
    padding-left: 0;
    padding-right: 0;
    background: transparent;
  }

  /* 上游原始 JSON：限高滚动 */
  .pd-code {
    max-height: 300px;
    margin: 0;
    padding: 10px 12px;
    overflow: auto;
    color: var(--color-text-2);
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 11.5px;
    line-height: 17px;
    white-space: pre-wrap;
    word-break: break-all;
    background: var(--color-fill-1);
    border-radius: 6px;
  }

  @media (max-width: 720px) {
    .pd-grid,
    .pd-grid.is-4 {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .pd-cell.is-span2 {
      grid-column: 1 / -1;
    }

    .pd-head {
      flex-wrap: wrap;
    }

    .pd-money {
      flex-direction: row;
      gap: 20px;
      padding-left: 0;
      border-left: none;
    }

    .pd-money-block {
      align-items: flex-start;
    }
  }
</style>
