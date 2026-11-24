<template>
  <!--
    产品详情弹窗（只读）
    ──────────────────────────────────────────
    产品管理页「详情」按钮、订单管理页「产品名称」点击共用此组件，
    保证同一产品在两处看到的信息完全一致。

    数据由调用方传入（product），组件不自己发请求 —— 两处已有的接口
    返回字段一致（getProductDetail），避免组件内再判来源。
  -->
  <a-modal
    v-model:visible="visible"
    :width="720"
    :footer="false"
    :mask-closable="true"
    modal-class="product-detail-modal"
    unmount-on-close
  >
    <template #title>
      <div class="pd-title">
        <span class="pd-title-text">{{ data?.title || '产品详情' }}</span>
        <a-tag v-if="data" :color="statusColor(data.status)" size="small">{{ statusText(data) }}</a-tag>
        <a-tag v-if="data?.upstream_status === 2" color="red" size="small">上游下架</a-tag>
      </div>
    </template>

    <a-spin :loading="loading" style="width: 100%">
      <div v-if="data" class="pd-body">
        <!-- ===== 头部：封面 + 核心标识 ===== -->
        <div class="pd-head">
          <div
            class="pd-cover"
            :class="{ 'is-clickable': !!data.cover_img }"
            @click="openPreview(data.cover_img)"
          >
            <img v-if="data.cover_img" :src="data.cover_img" alt="" />
            <div v-else class="pd-cover-empty"><icon-image /></div>
            <div v-if="data.cover_img" class="pd-cover-zoom">
              <icon-zoom-in /> 点击放大
            </div>
          </div>

          <div class="pd-head-main">
            <div class="pd-head-tags">
              <a-tag v-if="data.operatorText" size="small" :color="opColor(data.operator || '')">
                {{ data.operatorText }}
              </a-tag>
              <a-tag size="small">{{ typeText(data) }}</a-tag>
              <a-tag v-if="data.rebateText" size="small" color="orange">{{ data.rebateText }}</a-tag>
            </div>
            <div class="pd-sub">{{ data.subtitle || '—' }}</div>
            <div class="pd-id">
              <span class="pd-id-item">产品 ID <b>#{{ data.id }}</b></span>
              <span class="pd-id-item">销量 <b>{{ data.sold_count ?? 0 }}</b></span>
              <span class="pd-id-item">排序 <b>{{ data.sort ?? 0 }}</b></span>
            </div>
          </div>

          <!-- 头部右侧：金额突出展示 -->
          <div class="pd-money">
            <div class="pd-money-block">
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

        <!-- ===== 资费与规格 ===== -->
        <section class="pd-section">
          <header class="pd-sec-head">资费与规格</header>
          <div class="pd-grid">
            <div class="pd-cell">
              <span class="pd-cell-label">月租</span>
              <span class="pd-cell-value">{{ data.monthly_fee ? `¥${data.monthly_fee}` : '—' }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">{{ isBroadband(data) ? '宽带速率' : '通用流量' }}</span>
              <span class="pd-cell-value">{{ data.data_general || '—' }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">{{ isBroadband(data) ? '附加说明' : '定向流量' }}</span>
              <span class="pd-cell-value">{{ data.data_directional || '—' }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">通话</span>
              <span class="pd-cell-value">{{ data.voice_minutes || '—' }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">合约期</span>
              <span class="pd-cell-value">{{ data.contract_period || '—' }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">年龄限制</span>
              <span class="pd-cell-value">{{ ageText(data) }}</span>
            </div>
          </div>
        </section>

        <!-- ===== 办理要求 ===== -->
        <section class="pd-section">
          <header class="pd-sec-head">办理要求</header>
          <div class="pd-grid">
            <div class="pd-cell">
              <span class="pd-cell-label">下单验证</span>
              <span class="pd-cell-value">{{ verifyModeText(data.verify_mode) }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">办理材料</span>
              <span class="pd-cell-value">{{ photoText(data) }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">配送方式</span>
              <span class="pd-cell-value">{{ data.delivery_method || '—' }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">结算模式</span>
              <span class="pd-cell-value">{{ data.rebateText || '—' }}</span>
            </div>
            <!-- 短信验证码：与下单验证分开展示，避免「无需验证」与「需要短信」看混 -->
            <div class="pd-cell">
              <span class="pd-cell-label">上游短信码</span>
              <span class="pd-cell-value">{{ Number(data.need_sms_code) === 1 ? '需要' : '不需要' }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">需要选号</span>
              <span class="pd-cell-value">{{ Number(data.need_select_number) === 1 ? '是' : '否' }}</span>
            </div>
            <!-- 可发地区可能很长，独占一行 -->
            <div class="pd-cell is-wide">
              <span class="pd-cell-label">可发地区</span>
              <span class="pd-cell-value is-wrap">{{ regionsText(data) }}</span>
            </div>
          </div>
        </section>

        <!-- ===== 对接信息 ===== -->
        <section class="pd-section">
          <header class="pd-sec-head">对接信息</header>
          <div class="pd-grid">
            <div class="pd-cell">
              <span class="pd-cell-label">对接渠道</span>
              <span class="pd-cell-value">{{ data.channelName || '本地' }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">上游产品编码</span>
              <span class="pd-cell-value pd-mono">{{ data.channel_product_code || '—' }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">来源</span>
              <span class="pd-cell-value">{{ data.sourceText || '—' }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">创建时间</span>
              <span class="pd-cell-value">{{ data.created_at || '—' }}</span>
            </div>
            <div v-if="data.channel_note" class="pd-cell is-wide">
              <span class="pd-cell-label">渠道备注</span>
              <span class="pd-cell-value is-wrap">{{ data.channel_note }}</span>
            </div>
          </div>
        </section>

        <!-- ===== 卖点 ===== -->
        <section v-if="(data.selling_points || []).length" class="pd-section">
          <header class="pd-sec-head">产品卖点</header>
          <div class="pd-tags">
            <a-tag v-for="pt in data.selling_points" :key="pt" size="small" color="arcoblue">{{ pt }}</a-tag>
          </div>
        </section>

        <!-- ===== 说明类（富文本）===== -->
        <section v-if="data.activation_desc || data.first_charge_desc || data.delivery_desc" class="pd-section">
          <header class="pd-sec-head">说明</header>
          <div class="pd-richtext">
            <template v-if="data.activation_desc">
              <div class="pd-rt-label">激活说明</div>
              <div class="pd-rt-body" v-html="data.activation_desc" />
            </template>
            <template v-if="data.first_charge_desc">
              <div class="pd-rt-label">首充说明</div>
              <div class="pd-rt-body" v-html="data.first_charge_desc" />
            </template>
            <template v-if="data.delivery_desc">
              <div class="pd-rt-label">发货/安装说明</div>
              <div class="pd-rt-body" v-html="data.delivery_desc" />
            </template>
          </div>
        </section>
      </div>
    </a-spin>
  </a-modal>

  <!-- 封面大图预览：点击遮罩或图片关闭 -->
  <a-image-preview
    v-if="previewSrc"
    :src="previewSrc"
    :visible="!!previewSrc"
    @close="previewSrc = ''"
  />
</template>

<script lang="ts" setup>
  import { computed, ref } from 'vue';
  import { moneyShort } from '@/utils';

  /**
   * 产品只读详情弹窗
   *
   * 产品管理页「详情」与订单管理页「产品名称」共用，字段来自后端
   * getProductDetail（两处接口一致），因此组件内不做请求、只渲染。
   */
  const props = defineProps<{
    visible: boolean;
    /** 产品详情数据（后端 getProductDetail 的 data） */
    product: Record<string, any> | null;
    loading?: boolean;
  }>();

  const emit = defineEmits<{ (e: 'update:visible', v: boolean): void }>();

  const visible = computed({
    get: () => props.visible,
    set: (v: boolean) => emit('update:visible', v),
  });

  const data = computed(() => props.product);

  /* ---------------- 封面预览 ---------------- */

  const previewSrc = ref('');

  const openPreview = (src?: string | null) => {
    if (!src) return;
    previewSrc.value = src;
  };

  /* ---------------- 展示辅助 ---------------- */

  const moneyText = (v: number | string | null | undefined) => moneyShort(v ?? 0);

  const isBroadband = (p: Record<string, any>) => p.product_type === 'broadband';

  const typeText = (p: Record<string, any>) =>
    p.typeText || (p.product_type === 'broadband' ? '宽带' : '号卡');

  const statusText = (p: Record<string, any>) =>
    p.statusText || ({ 0: '草稿', 1: '上架', 2: '下架' } as Record<number, string>)[p.status] || '—';

  const statusColor = (v: number) =>
    ({ 0: 'gray', 1: 'green', 2: 'orange' } as Record<number, string>)[v] ?? 'gray';

  const opColor = (v: string) =>
    ({ mobile: 'blue', unicom: 'red', telecom: 'green', broadcast: 'purple' } as Record<string, string>)[v] ?? 'gray';

  const verifyModeText = (v: number | string) =>
    ({ 0: '无需验证', 1: '短信验证', 2: '三要素', 3: '短信+三要素' } as Record<number, string>)[Number(v)] ??
    '无需验证';

  /**
   * 照片需求（四种组合，与产品卡片同一套文案）
   *
   * 三照（need_idcard_photos）与自定义照片（need_photo4）是独立开关：
   *   都不开 → 无需照片；只开自定义 → 1 张；只开三照 → 3 张；都开 → 4 张
   */
  const photoText = (p: Record<string, any>) => {
    const idcard = Number(p.need_idcard_photos) === 1;
    const custom = Number(p.need_photo4) === 1;
    if (idcard && custom) return '需传四张（三照 + 自定义）';
    if (idcard) return '需传三张（三照）';
    if (custom) return '需传一张（自定义）';
    return '无需照片';
  };

  const ageText = (p: Record<string, any>) => {
    const a = p.age_min;
    const b = p.age_max;
    if ((a === null || a === undefined) && (b === null || b === undefined)) return '不限';
    if (a !== null && a !== undefined && b !== null && b !== undefined) return `${a}-${b} 岁`;
    return a !== null && a !== undefined ? `${a} 岁以上` : `${b} 岁以下`;
  };

  /**
   * 可发地区文本
   *
   * service_regions 已是 {省6位码: [市6位码]}，用 regionText 转名称；
   * 该工具在列表页也用于卡片展示，逻辑一致。
   */
  const regionsText = (p: Record<string, any>) => {
    const t = p.regionText;
    if (typeof t === 'string' && t) return t;
    // 兜底：调用方没带 regionText 时显示配置状态
    const r = p.service_regions;
    if (!r || (typeof r === 'object' && !Object.keys(r).length)) return '全国可发';
    return '已配置（详见产品编辑）';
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
    max-width: 460px;
    font-weight: 600;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .pd-body {
    display: flex;
    flex-direction: column;
    gap: 18px;
  }

  /* ===== 头部 ===== */
  .pd-head {
    display: flex;
    gap: 16px;
    padding-bottom: 16px;
    border-bottom: 1px solid var(--color-border-1);
  }

  .pd-cover {
    position: relative;
    flex: 0 0 108px;
    width: 108px;
    height: 108px;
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
    font-size: 28px;
  }

  /* 「点击放大」提示：hover 才出现，不干扰阅读 */
  .pd-cover-zoom {
    position: absolute;
    inset: auto 0 0 0;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    padding: 3px 0;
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
    margin-top: 8px;
    color: var(--color-text-2);
    font-size: 13px;
    line-height: 20px;
  }

  .pd-id {
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
    margin-top: 10px;
  }

  .pd-id-item {
    color: var(--color-text-3);
    font-size: 12px;

    b {
      color: var(--color-text-1);
      font-weight: 600;
    }
  }

  .pd-money {
    display: flex;
    flex-direction: column;
    gap: 10px;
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
  }

  .pd-money-price {
    color: rgb(var(--orange-6));
    font-weight: 600;
    font-size: 15px;
  }

  .pd-money-free {
    color: rgb(var(--green-6));
    font-weight: 600;
    font-size: 13px;
  }

  /* ===== 区块 ===== */
  .pd-section {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }

  .pd-sec-head {
    color: var(--color-text-2);
    font-weight: 600;
    font-size: 13px;
    line-height: 20px;

    /* 左侧色条，区块标题一眼区分 */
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

  /* 数据网格：固定 3 列，间距一致，对齐整齐 */
  .pd-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 1px;
    overflow: hidden;
    background: var(--color-border-1);
    border: 1px solid var(--color-border-1);
    border-radius: 6px;
  }

  .pd-cell {
    display: flex;
    flex-direction: column;
    gap: 3px;
    padding: 10px 12px;
    background: var(--color-bg-2);

    &.is-wide {
      grid-column: 1 / -1;
    }
  }

  .pd-cell-label {
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 16px;
  }

  .pd-cell-value {
    overflow: hidden;
    color: var(--color-text-1);
    font-size: 13px;
    line-height: 20px;
    white-space: nowrap;
    text-overflow: ellipsis;

    &.is-wrap {
      white-space: normal;
      word-break: break-all;
    }
  }

  .pd-mono {
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 12px;
  }

  .pd-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }

  /* ===== 富文本说明 ===== */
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

  @media (max-width: 640px) {
    .pd-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }
</style>
