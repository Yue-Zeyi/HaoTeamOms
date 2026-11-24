<template>
  <!--
    产品详情弹窗（只读，展示 products 表全部字段）
    ──────────────────────────────────────────
    产品管理页「详情」与订单管理页「产品名称」点击共用此组件。

    数据由调用方传入（product），组件不自己发请求；调用方传 `getProductDetail`
    的返回值 —— 列表接口为省流量只挑部分列，详情接口才是全字段。
  -->
  <a-modal
    v-model:visible="visible"
    :width="860"
    :footer="false"
    :mask-closable="true"
    modal-class="product-detail-modal"
    unmount-on-close
  >
    <template #title>
      <div class="pd-title">
        <span class="pd-title-text">{{ data?.title || '产品详情' }}</span>
        <a-tag v-if="data" :color="statusColor(data.status)" size="small">{{ statusText(data) }}</a-tag>
        <a-tag v-if="data" size="small" :color="isBroadband(data) ? 'purple' : 'arcoblue'">
          {{ typeText(data) }}
        </a-tag>
      </div>
    </template>

    <a-spin :loading="loading" style="width: 100%">
      <div v-if="data" class="pd-body">
        <!-- ===== 头部：封面 + 核心标识 + 金额 ===== -->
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
              <a-tag v-if="data.operatorText || data.operator" size="small" :color="opColor(data.operator || '')">
                {{ data.operatorText || opName(data.operator) }}
              </a-tag>
              <a-tag v-if="rebateName(data)" size="small" color="orange">{{ rebateName(data) }}</a-tag>
              <a-tag v-if="data.upstream_status === 2" size="small" color="red">上游已下架</a-tag>
            </div>

            <div class="pd-sub">{{ data.subtitle || '—' }}</div>

            <div class="pd-head-meta">
              <span class="pd-meta-item">产品 ID <b>#{{ data.id }}</b></span>
              <span class="pd-meta-item">排序 <b>{{ data.sort ?? 0 }}</b></span>
              <span class="pd-meta-item">销量 <b>{{ data.sold_count ?? 0 }}</b></span>
            </div>

            <!-- 时间信息单独一行；最后修改时间用主色强调，排查「产品为什么变了」先看它 -->
            <div class="pd-head-time">
              <span class="pd-meta-item">创建 <b>{{ data.created_at || '—' }}</b></span>
              <span class="pd-meta-item is-accent">最后修改 <b>{{ data.updated_at || '—' }}</b></span>
            </div>
          </div>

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

        <!-- ===== 基础信息 ===== -->
        <section class="pd-section">
          <header class="pd-sec-head">基础信息</header>
          <div class="pd-grid">
            <div class="pd-cell"><span class="pd-cell-label">产品类型</span><span class="pd-cell-value">{{ typeText(data) }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">运营商</span><span class="pd-cell-value">{{ data.operatorText || opName(data.operator) }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">上架状态</span><span class="pd-cell-value">{{ statusText(data) }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">自动推单</span><span class="pd-cell-value">{{ Number(data.auto_push) === 1 ? '开启' : '关闭' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">定时下架</span><span class="pd-cell-value">{{ data.take_down_time || '未设置' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">归属地说明</span><span class="pd-cell-value">{{ data.location_desc || '—' }}</span></div>
            <div class="pd-cell is-wide"><span class="pd-cell-label">产品标题</span><span class="pd-cell-value is-wrap">{{ data.title || '—' }}</span></div>
            <div class="pd-cell is-wide"><span class="pd-cell-label">资费描述</span><span class="pd-cell-value is-wrap">{{ data.subtitle || '—' }}</span></div>
          </div>
        </section>

        <!-- ===== 资费与规格 ===== -->
        <section class="pd-section">
          <header class="pd-sec-head">资费与规格</header>
          <div class="pd-grid">
            <div class="pd-cell"><span class="pd-cell-label">月租</span><span class="pd-cell-value">{{ data.monthly_fee ? `¥${data.monthly_fee}` : '—' }}</span></div>
            <div class="pd-cell">
              <span class="pd-cell-label">{{ isBroadband(data) ? '宽带速率' : '通用流量' }}</span>
              <span class="pd-cell-value">{{ data.data_general || '—' }}</span>
            </div>
            <div class="pd-cell">
              <span class="pd-cell-label">{{ isBroadband(data) ? '附加说明' : '定向流量' }}</span>
              <span class="pd-cell-value">{{ data.data_directional || '—' }}</span>
            </div>
            <div class="pd-cell"><span class="pd-cell-label">通话</span><span class="pd-cell-value">{{ data.voice_minutes || '—' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">合约期</span><span class="pd-cell-value">{{ data.contract_period || '—' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">年龄限制</span><span class="pd-cell-value">{{ ageText(data) }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">配送方式</span><span class="pd-cell-value">{{ data.delivery_method || '—' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">结算模式</span><span class="pd-cell-value">{{ rebateName(data) || '—' }}</span></div>
            <div class="pd-cell">
              <span class="pd-cell-label">商品售价</span>
              <span class="pd-cell-value">{{ Number(data.sale_price) > 0 ? `¥${moneyText(data.sale_price)}` : '免费申领' }}</span>
            </div>
            <div class="pd-cell is-wide"><span class="pd-cell-label">结算规则说明</span><span class="pd-cell-value is-wrap">{{ data.settlement_note || '—' }}</span></div>
          </div>
        </section>

        <!-- ===== 办理要求 ===== -->
        <section class="pd-section">
          <header class="pd-sec-head">办理要求</header>
          <div class="pd-grid">
            <div class="pd-cell"><span class="pd-cell-label">下单验证</span><span class="pd-cell-value">{{ verifyModeText(data.verify_mode) }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">需要选号</span><span class="pd-cell-value">{{ Number(data.need_select_number) === 1 ? '是' : '否' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">上游短信码</span><span class="pd-cell-value">{{ Number(data.need_sms_code) === 1 ? '需要' : '不需要' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">三照</span><span class="pd-cell-value">{{ Number(data.need_idcard_photos) === 1 ? '需要' : '不需要' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">自定义照片</span><span class="pd-cell-value">{{ Number(data.need_photo4) === 1 ? '需要' : '不需要' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">照片总需求</span><span class="pd-cell-value">{{ photoText(data) }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">选号接口编码</span><span class="pd-cell-value pd-mono">{{ data.select_number_code || '（沿用上游编码）' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">自定义照片标题</span><span class="pd-cell-value">{{ data.photo4_title || '—' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">自定义照片提示</span><span class="pd-cell-value">{{ data.photo4_prompt || '—' }}</span></div>
            <!-- 自定义照片示例图（产品级；三照示例图是系统级，不在这里） -->
            <div v-if="data.photo4_demo" class="pd-cell">
              <span class="pd-cell-label">自定义照片示例</span>
              <img class="pd-thumb" :src="data.photo4_demo" alt="" @click="openPreview(data.photo4_demo)" />
            </div>
            <div class="pd-cell is-wide">
              <span class="pd-cell-label">可发地区</span>
              <span class="pd-cell-value is-wrap">{{ regionText(data) }}</span>
            </div>
          </div>
        </section>

        <!-- ===== 对接信息 ===== -->
        <section class="pd-section">
          <header class="pd-sec-head">对接信息</header>
          <div class="pd-grid">
            <div class="pd-cell"><span class="pd-cell-label">来源</span><span class="pd-cell-value">{{ data.sourceText || (Number(data.source_type) === 2 ? '上游导入' : '本地创建') }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">渠道 ID</span><span class="pd-cell-value pd-mono">{{ data.channel_id ?? '—' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">对接渠道</span><span class="pd-cell-value">{{ data.channelName || '本地' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">上游产品编码</span><span class="pd-cell-value pd-mono">{{ data.channel_product_code || '—' }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">上游在售状态</span><span class="pd-cell-value">{{ upstreamText(data.upstream_status) }}</span></div>
            <div class="pd-cell"><span class="pd-cell-label">本地状态值</span><span class="pd-cell-value pd-mono">{{ data.status }}</span></div>
            <div class="pd-cell is-wide"><span class="pd-cell-label">渠道备注（内部）</span><span class="pd-cell-value is-wrap">{{ data.channel_note || '—' }}</span></div>
          </div>
        </section>

        <!-- ===== 卖点 ===== -->
        <section class="pd-section">
          <header class="pd-sec-head">产品卖点</header>
          <div v-if="(data.selling_points || []).length" class="pd-tags">
            <a-tag v-for="pt in data.selling_points" :key="pt" size="small" color="arcoblue">{{ pt }}</a-tag>
          </div>
          <div v-else class="pd-empty-line">未设置卖点</div>
        </section>

        <!-- ===== 图片 ===== -->
        <section class="pd-section">
          <header class="pd-sec-head">图片素材</header>
          <div class="pd-imgs">
            <div class="pd-img-item">
              <span class="pd-cell-label">封面图</span>
              <img
                v-if="data.cover_img"
                class="pd-thumb is-lg"
                :src="data.cover_img"
                alt=""
                @click="openPreview(data.cover_img)"
              />
              <div v-else class="pd-thumb is-lg is-empty">未上传</div>
            </div>
            <div class="pd-img-item is-grow">
              <span class="pd-cell-label">详情图（{{ (data.detail_images || []).length }} 张）</span>
              <div v-if="(data.detail_images || []).length" class="pd-thumb-list">
                <img
                  v-for="(img, i) in data.detail_images"
                  :key="i"
                  class="pd-thumb"
                  :src="img"
                  alt=""
                  @click="openPreview(img)"
                />
              </div>
              <div v-else class="pd-thumb is-empty">未上传</div>
            </div>
          </div>
        </section>

        <!-- ===== 说明文案（富文本） ===== -->
        <section v-if="hasDesc(data)" class="pd-section">
          <header class="pd-sec-head">说明文案</header>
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

        <!-- ===== 详情图文（默认折叠，内容可能很长） ===== -->
        <section v-if="data.detail_content" class="pd-section pd-collapse">
          <a-collapse :bordered="false" expand-icon-position="right">
            <a-collapse-item key="detail" header="详情图文（C 端详情页正文）">
              <div class="pd-rt-body" v-html="data.detail_content" />
            </a-collapse-item>
          </a-collapse>
        </section>

        <!-- ===== 上游原始快照（排查对接问题用） ===== -->
        <section v-if="hasUpstreamRaw(data)" class="pd-section pd-collapse">
          <a-collapse :bordered="false" expand-icon-position="right">
            <a-collapse-item key="raw" header="上游原始数据（upstream_raw）">
              <pre class="pd-code">{{ prettyJson(data.upstream_raw) }}</pre>
            </a-collapse-item>
          </a-collapse>
        </section>
      </div>
    </a-spin>
  </a-modal>

  <!-- 图片预览：点击遮罩关闭 -->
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
   * 产品只读详情弹窗（覆盖 products 表全部业务字段）
   *
   * 产品管理页与订单管理页共用；字段来自后端 getProductDetail（全字段），
   * 因此组件内不做请求，只负责展示。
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

  const data = computed(() => props.product);

  /* ---------------- 图片预览 ---------------- */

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

  /** 结算模式（后端两个接口一处返回 rebateText、一处只有 rebate_type，这里统一算） */
  const rebateName = (p: Record<string, any>) => {
    if (p.rebateText) return String(p.rebateText);
    const t = Number(p.rebate_type);
    return t === 1 ? '月返' : t === 2 ? '秒返' : '';
  };

  const opName = (v?: string | null) =>
    ({ mobile: '移动', unicom: '联通', telecom: '电信', broadcast: '广电' } as Record<string, string>)[v ?? ''] ?? '—';

  const opColor = (v: string) =>
    ({ mobile: 'blue', unicom: 'red', telecom: 'green', broadcast: 'purple' } as Record<string, string>)[v] ?? 'gray';

  const verifyModeText = (v: number | string) =>
    ({
      0: '无需验证',
      1: '短信验证',
      2: '实名核验（三要素）',
      3: '双重验证（短信+三要素）',
    } as Record<number, string>)[Number(v)] ?? '无需验证';

  /** 上游在售状态（null = 纯本地产品，从未同步过） */
  const upstreamText = (v: unknown) => {
    if (v === null || v === undefined || v === '') return '—（纯本地）';
    return Number(v) === 1 ? '在售' : '已下架';
  };

  /** 照片需求（三照与自定义照片是两个独立开关） */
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

  /** 可发地区：优先用调用方转好的文本，否则按省份数粗描述 */
  const regionText = (p: Record<string, any>) => {
    if (typeof p.regionText === 'string' && p.regionText) return p.regionText;
    const r = p.service_regions;
    if (!r || (typeof r === 'object' && !Object.keys(r).length)) return '全国可发';
    return `已限制 ${Object.keys(r).length} 个省份（详见产品编辑页）`;
  };

  const hasDesc = (p: Record<string, any>) =>
    !!(p.activation_desc || p.first_charge_desc || p.delivery_desc);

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
    max-width: 520px;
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

  .pd-head-meta,
  .pd-head-time {
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
    margin-top: 8px;
  }

  .pd-head-time {
    margin-top: 4px;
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

  /* 数据网格：3 列，1px 间隙形成分隔线 */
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
    padding: 9px 12px;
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

  .pd-empty-line {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .pd-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }

  /* ===== 图片 ===== */
  .pd-imgs {
    display: flex;
    gap: 20px;
    align-items: flex-start;
  }

  .pd-img-item {
    display: flex;
    flex-direction: column;
    gap: 6px;

    &.is-grow {
      flex: 1;
      min-width: 0;
    }
  }

  .pd-thumb {
    width: 72px;
    height: 72px;
    object-fit: cover;
    border: 1px solid var(--color-border-1);
    border-radius: 6px;
    cursor: zoom-in;

    &.is-lg {
      width: 96px;
      height: 96px;
    }

    &.is-empty {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      color: var(--color-text-3);
      font-size: 11px;
      cursor: default;
      background: var(--color-fill-1);
    }
  }

  .pd-thumb-list {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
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

  /* 折叠区去掉外框，与其它区块视觉一致 */
  .pd-collapse {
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
  }

  /* 上游原始 JSON：等宽 + 限高滚动，避免撑爆弹窗 */
  .pd-code {
    max-height: 320px;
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
    .pd-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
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
