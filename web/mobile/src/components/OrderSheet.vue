<template>
  <van-popup
    :show="modelValue"
    position="bottom"
    round
    :style="{ height: '92%' }"
    :close-on-click-overlay="false"
    @update:show="(v) => emit('update:modelValue', v)"
    @opened="onOpened"
  >
    <div class="sheet">
      <van-nav-bar
        :title="view === 'edit' ? '编辑订单' : (order?.order_no || '订单详情')"
        :left-arrow="view === 'edit'"
        left-text=""
        @click-left="view = 'detail'"
      >
        <template #right>
          <span class="nav-close" @click="close">关闭</span>
        </template>
      </van-nav-bar>

      <!-- ============ 详情视图 ============ -->
      <div v-if="view === 'detail'" class="sheet-body">
        <van-loading v-if="loading" class="loading" size="24" vertical>加载中…</van-loading>

        <template v-else-if="order">
          <!-- 概览：状态 + 金额 + 单号 -->
          <div class="head">
            <div class="head-tags">
              <span class="tag" :class="statusClass(order.status)">{{ order.statusText || statusText(order.status) }}</span>
              <span class="tag tag-gray">{{ order.pushText || pushLabel(order.push_status) }}</span>
              <span class="tag tag-gray">{{ order.payText || payLabel(order.pay_status) }}</span>
            </div>
            <div class="head-row">
              <b v-if="Number(order.pay_amount) > 0" class="price head-amount">¥{{ Number(order.pay_amount).toFixed(2) }}</b>
              <b v-else class="head-amount muted">免费单</b>
              <span class="head-time">{{ order.created_at || '' }}</span>
            </div>

            <div class="head-lines">
              <div class="hl tap" @click="copyText(order.order_no, '订单号已复制')">
                <span class="hl-k">订单号</span>
                <span class="hl-v mono">{{ order.order_no }}</span>
                <van-icon name="description" class="ci" />
              </div>
              <div v-if="order.channel_order_no" class="hl tap" @click="copyText(order.channel_order_no, '上游单号已复制')">
                <span class="hl-k">上游单号</span>
                <span class="hl-v mono">{{ order.channel_order_no }}</span>
                <van-icon name="description" class="ci" />
              </div>
              <div v-if="sourceText" class="hl">
                <span class="hl-k">订单来源</span>
                <span class="hl-v">{{ sourceText }}</span>
              </div>
            </div>

            <div v-if="upstreamNote" class="upstream-note">{{ upstreamNote }}</div>
          </div>

          <!-- 客户信息 -->
          <div class="card">
            <div class="card-title">
              <span>客户信息</span>
              <span class="extra link" @click="copyCustomer">复制收件信息</span>
            </div>
            <div class="kv">
              <span class="k">姓名</span>
              <span class="v">{{ order.receiver_name || '—' }}</span>
            </div>
            <div class="kv">
              <span class="k">手机号</span>
              <span class="v tap" @click="copyText(order.receiver_phone, '手机号已复制')">
                <span class="mono">{{ order.receiver_phone || '—' }}</span>
                <van-icon v-if="order.receiver_phone" name="description" class="ci" />
              </span>
            </div>
            <div v-if="idcardText" class="kv">
              <span class="k">证件号</span>
              <span class="v">
                <span class="mono">{{ idcardText }}</span>
                <van-icon name="description" class="ci" @click="copyText(idcardText, '证件号已复制')" />
                <span v-if="canRevealIdcard" class="mini-link" @click="toggleIdcard">
                  {{ idcardPlain ? '隐藏' : '查看原号' }}
                </span>
              </span>
            </div>
            <div class="kv">
              <span class="k">收货地址</span>
              <span class="v tap" @click="copyText(addressText, '收货地址已复制')">
                {{ addressText || '—' }}
                <van-icon v-if="addressText" name="description" class="ci" />
              </span>
            </div>
          </div>

          <!-- 材料照片 -->
          <div class="card" v-if="photoList.length">
            <div class="card-title"><span>材料照片</span><span class="extra">{{ photoList.length }} 张</span></div>
            <div class="photo-grid">
              <div v-for="(p, i) in photoList" :key="p.key" class="photo-item" @click="previewPhotos(i)">
                <img :src="p.file" alt="" @error="onPhotoError" />
                <span class="photo-label">{{ p.label }}</span>
              </div>
            </div>
          </div>

          <!-- 产品信息（点击打开产品资料） -->
          <div class="card">
            <div class="card-title">
              <span>产品信息</span>
              <span v-if="productClickable" class="extra link" @click="openProduct">产品资料</span>
            </div>
            <div class="prod" :class="{ link: productClickable }" @click="openProduct">
              <div class="prod-cover">
                <img v-if="productCover" :src="productCover" alt="" @error="productCoverBroken = true" />
                <van-icon v-else name="photo-o" size="20" color="#c9cdd4" />
              </div>
              <div class="prod-main">
                <p class="prod-title">{{ productTitle }}</p>
                <p class="prod-sub">＃{{ order.product_id }}{{ order.channelName ? ' · ' + order.channelName : ' · 本地产品' }}</p>
              </div>
              <van-icon v-if="productClickable" name="arrow" class="chev" />
            </div>
            <div v-if="order.channelProductCode" class="kv">
              <span class="k">上游编码</span>
              <span class="v mono tap" @click="copyText(order.channelProductCode, '上游编码已复制')">
                {{ order.channelProductCode }}<van-icon name="description" class="ci" />
              </span>
            </div>
            <div v-if="order.commission" class="kv">
              <span class="k">佣金</span>
              <span class="v price">{{ order.rebateText || '' }}¥{{ Number(order.commission).toFixed(2) }}</span>
            </div>
            <div v-if="order.channelNote" class="kv">
              <span class="k">渠道备注</span>
              <span class="v">{{ order.channelNote }}</span>
            </div>
          </div>

          <!-- 履约与物流 -->
          <div class="card">
            <div class="card-title"><span>履约与物流</span></div>
            <div class="kv"><span class="k">发货</span><span class="v">{{ order.shipText || shipLabel(order.ship_status) }}</span></div>
            <div class="kv"><span class="k">激活</span><span class="v">{{ order.activeText || (Number(order.active_status) === 2 ? '已激活' : '未激活') }}</span></div>
            <div class="kv">
              <span class="k">充值</span>
              <span class="v">
                {{ order.chargeText || (Number(order.charge_status) === 2 ? '已充值' : '未充值') }}
                <template v-if="Number(order.recharge_amount) > 0"> · 首充 ¥{{ Number(order.recharge_amount).toFixed(2) }}</template>
              </span>
            </div>
            <div v-if="order.select_number" class="kv">
              <span class="k">生产号码</span>
              <span class="v mono tap" @click="copyText(order.select_number, '生产号码已复制')">
                {{ order.select_number }}<van-icon name="description" class="ci" />
              </span>
            </div>
            <div v-if="order.iccid" class="kv">
              <span class="k">ICCID</span>
              <span class="v mono tap" @click="copyText(order.iccid, 'ICCID 已复制')">
                {{ order.iccid }}<van-icon name="description" class="ci" />
              </span>
            </div>
            <div v-if="order.express_no" class="kv">
              <span class="k">物流</span>
              <span class="v tap" @click="copyText(expressText, '物流信息已复制')">
                {{ order.express_company || '' }} {{ order.express_no }}
                <van-icon name="description" class="ci" />
              </span>
            </div>
            <div v-if="order.submitted_at" class="kv"><span class="k">提交上游</span><span class="v">{{ order.submitted_at }}</span></div>
            <div v-if="order.completed_at" class="kv"><span class="k">发货时间</span><span class="v">{{ order.completed_at }}</span></div>
            <div v-if="order.activation_time" class="kv"><span class="k">激活时间</span><span class="v">{{ order.activation_time }}</span></div>
            <div v-if="order.reject_reason" class="kv"><span class="k">异常原因</span><span class="v danger">{{ order.reject_reason }}</span></div>
            <div v-if="order.admin_note" class="kv"><span class="k">内部备注</span><span class="v">{{ order.admin_note }}</span></div>
          </div>

          <!-- 推送记录 -->
          <div class="card" v-if="pushes.length">
            <div class="card-title"><span>推送记录</span><span class="extra">{{ pushes.length }} 次</span></div>
            <div v-for="(p, i) in pushes.slice(0, 6)" :key="p.id || i" class="push-row">
              <span class="push-no">第 {{ p.push_no }} 次</span>
              <span class="tag" :class="p.status === 1 ? 'tag-green' : p.status === 2 ? 'tag-red' : 'tag-gray'">
                {{ p.status === 1 ? '成功' : p.status === 2 ? '失败' : '待推' }}
              </span>
              <span class="push-time">{{ (p.pushed_at || p.created_at || '').slice(5, 16) }}</span>
            </div>
          </div>

          <!-- 最近动态 -->
          <div class="card" v-if="events.length">
            <div class="card-title"><span>最近动态</span></div>
            <div class="timeline">
              <div v-for="(e, i) in events" :key="i" class="tl-item">
                <span class="tl-dot" :class="'tl-' + (e.level || 1)"></span>
                <div class="tl-body">
                  <p class="tl-title">{{ e.title || e.type || '事件' }}</p>
                  <p v-if="formatContent(e.content)" class="tl-content">{{ formatContent(e.content) }}</p>
                  <p class="tl-time">{{ e.created_at || '' }}</p>
                </div>
              </div>
            </div>
          </div>
          <div class="bottom-space"></div>
        </template>

        <div v-else class="empty-tip">订单不存在或无权查看</div>
      </div>

      <!-- ============ 编辑视图 ============ -->
      <div v-else class="sheet-body">
        <van-form @submit="saveEdit">
          <div class="card">
            <div class="card-title"><span>收件信息</span></div>
            <van-field v-model="form.receiver_name" label="姓名" placeholder="收件人姓名" />
            <van-field v-model="form.receiver_phone" label="手机号" type="tel" maxlength="11" placeholder="11 位手机号" />
            <van-field
              v-model="regionText"
              label="省市区"
              readonly
              is-link
              placeholder="点击选择"
              @click="regionVisible = true"
            />
            <van-field v-model="form.receiver_address" label="详细地址" type="textarea" rows="2" autosize placeholder="街道 / 小区 / 门牌号" />
            <van-field v-model="form.receiver_idcard" label="身份证" placeholder="留空表示不修改" />
          </div>

          <div class="card">
            <div class="card-title"><span>订单状态</span></div>
            <div class="chip-group">
              <p class="cg-label">主状态</p>
              <div class="chips">
                <button
                  v-for="s in STATUS_OPTS"
                  :key="s.value"
                  type="button"
                  class="chip"
                  :class="{ on: form.status === s.value }"
                  @click="form.status = s.value"
                >{{ s.label }}</button>
              </div>
            </div>
            <div v-if="user.has('order.express')" class="chip-group">
              <p class="cg-label">发货状态</p>
              <div class="chips">
                <button
                  v-for="s in SHIP_OPTS"
                  :key="s.value"
                  type="button"
                  class="chip"
                  :class="{ on: form.ship_status === s.value }"
                  @click="form.ship_status = s.value"
                >{{ s.label }}</button>
              </div>
            </div>
            <div v-if="user.has('order.finance_view')" class="chip-group">
              <p class="cg-label">财务状态</p>
              <div class="chips">
                <button
                  v-for="s in FIN_OPTS"
                  :key="s.value"
                  type="button"
                  class="chip"
                  :class="{ on: form.financial_status === s.value }"
                  @click="form.financial_status = s.value"
                >{{ s.label }}</button>
              </div>
            </div>
          </div>

          <div class="card">
            <div class="card-title"><span>物流与备注</span></div>
            <van-field v-if="user.has('order.express')" v-model="form.express_company" label="物流公司" placeholder="如 顺丰速运" />
            <van-field v-if="user.has('order.express')" v-model="form.express_no" label="物流单号" placeholder="运单号" />
            <van-field v-model="form.iccid" label="ICCID" placeholder="选填" />
            <van-field v-if="user.has('order.commission')" v-model="form.commission" label="佣金" type="number" placeholder="预计佣金" />
            <van-field v-model="form.reject_reason" label="异常原因" placeholder="选填" />
            <van-field v-if="user.has('order.note')" v-model="form.admin_note" label="内部备注" type="textarea" rows="2" autosize maxlength="500" show-word-limit />
          </div>

          <div class="edit-actions">
            <van-button block round type="primary" native-type="submit" :loading="saving">保存</van-button>
          </div>
        </van-form>
      </div>

      <!-- 详情页底部操作栏 -->
      <div v-if="view === 'detail' && order" class="sheet-actions">
        <van-button v-if="user.has('order.edit')" size="small" plain @click="startEdit">编辑</van-button>
        <van-button v-if="user.has('order.push') && order.status !== 4 && Number(order.channel_id) > 0" size="small" type="primary" plain @click="onPush">重推</van-button>
        <van-button size="small" plain @click="moreVisible = true">更多</van-button>
      </div>
    </div>

    <!-- 产品资料（与订单详情共用同一弹窗组件） -->
    <ProductSheet v-model="productVisible" :product-id="productId" />

    <!-- 省市区选择 -->
    <van-popup v-model:show="regionVisible" position="bottom" round>
      <van-cascader
        v-model="regionCode"
        :options="regionOptions"
        title="选择省 / 市 / 区"
        @close="regionVisible = false"
        @finish="onRegionFinish"
      />
    </van-popup>

    <!-- 物流弹层 -->
    <van-dialog v-model:show="expressVisible" title="填写物流" show-cancel-button confirm-button-text="保存" @confirm="saveExpress">
      <van-cell-group inset>
        <van-field v-model="expressForm.company" label="物流公司" placeholder="如 顺丰速运" />
        <van-field v-model="expressForm.no" label="物流单号" placeholder="运单号" />
      </van-cell-group>
    </van-dialog>

    <!-- 更多操作 -->
    <van-action-sheet
      v-model:show="moreVisible"
      cancel-text="取消"
      :actions="moreActions"
      @select="onMoreSelect"
    />

    <!-- 备注弹层 -->
    <van-dialog v-model:show="noteVisible" title="内部备注" show-cancel-button confirm-button-text="保存" @confirm="saveNote">
      <van-field v-model="noteText" type="textarea" rows="3" autosize maxlength="500" show-word-limit placeholder="仅后台可见" />
    </van-dialog>
  </van-popup>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { showConfirmDialog, showImagePreview, showSuccessToast, showToast } from 'vant';
import { get, post } from '@/api/request';
import { copyText } from '@/utils/clipboard';
import { useUserStore } from '@/store/user';
import ProductSheet from '@/components/ProductSheet.vue';

const props = defineProps<{ modelValue: boolean; orderId: number; initialEdit?: boolean }>();
const emit = defineEmits<{ 'update:modelValue': [boolean]; updated: [] }>();

const user = useUserStore();
const view = ref<'detail' | 'edit'>('detail');
const order = ref<any>(null);
const events = ref<any[]>([]);
const pushes = ref<any[]>([]);
const loading = ref(false);
const saving = ref(false);

const STATUS_OPTS = [
  { label: '待处理', value: 1 },
  { label: '已提交', value: 2 },
  { label: '已完成', value: 3 },
  { label: '失败', value: 4 },
  { label: '异常', value: 5 },
];
const SHIP_OPTS = [
  { label: '未发货', value: 1 },
  { label: '已发货', value: 2 },
  { label: '已签收', value: 3 },
];
const FIN_OPTS = [
  { label: '待结算', value: 1 },
  { label: '已结算', value: 2 },
  { label: '拒绝结算', value: 4 },
];

const form = reactive<any>({
  receiver_name: '', receiver_phone: '', receiver_province: '', receiver_city: '', receiver_district: '',
  receiver_address: '', receiver_idcard: '', status: 1, ship_status: 1, financial_status: 1,
  express_company: '', express_no: '', iccid: '', commission: '', reject_reason: '', admin_note: '',
});

const productTitle = computed(() => {
  const o = order.value;
  if (!o) return '—';
  return o.product_title || o.product_snapshot?.title || '—';
});
const productCoverBroken = ref(false);
const productCover = computed(() =>
  productCoverBroken.value ? '' : String(order.value?.product_snapshot?.cover_img || ''),
);
const productClickable = computed(() => user.has('product.view') && Number(order.value?.product_id) > 0);

const sourceText = computed(() => {
  const o = order.value;
  if (!o) return '';
  const user0 = o.promo_user_name || '';
  const channel = o.promo_channel_name || '';
  if (user0 && channel) return `${user0} · ${channel}`;
  return user0 || channel || '';
});

const addressText = computed(() => {
  const o = order.value;
  if (!o) return '';
  const region = [o.receiver_province, o.receiver_city, o.receiver_district].filter(Boolean).join('');
  const detail = String(o.receiver_address || '');
  return `${region}${region && detail ? ' ' : ''}${detail}`.trim();
});

const expressText = computed(() => {
  const o = order.value;
  if (!o) return '';
  return [o.express_company, o.express_no].filter(Boolean).join(' ');
});

/** 待传照片 / 上游状态这类本地主状态表达不了的信息，置顶提示 */
const upstreamNote = computed(() => {
  const o = order.value;
  if (!o) return '';
  const text = String(o.upstream_status_text || '');
  if (!text) return '';
  if ([3, 4, 6].includes(Number(o.status))) return '';
  return text;
});

/* ---------- 身份证：默认脱敏，有权限才按需拉明文（服务端记审计） ---------- */
const idcardPlain = ref('');
const idcardText = computed(() => {
  const o = order.value;
  if (!o) return '';
  return idcardPlain.value || o.receiver_idcard_plain || o.receiver_idcard_masked || '';
});
const canRevealIdcard = computed(() => {
  const o = order.value;
  return user.has('order.idcard.reveal') && !!o?.receiver_idcard_masked && !o?.idcard_error;
});

async function toggleIdcard() {
  if (idcardPlain.value) {
    idcardPlain.value = '';
    return;
  }
  try {
    const data: any = await get('/admin/order/detail', { id: props.orderId, reveal: 1 });
    const plain = String(data?.order?.receiver_idcard_plain || '');
    if (!plain) {
      showToast('无法查看证件原号');
      return;
    }
    idcardPlain.value = plain;
  } catch {
    /* 拦截器已提示 */
  }
}

/* ---------- 产品资料 ---------- */
const productVisible = ref(false);
const productId = computed(() => Number(order.value?.product_id || 0));
function openProduct() {
  if (!productClickable.value) return;
  productVisible.value = true;
}

/* ---------- 复制 ---------- */
function copyCustomer() {
  const o = order.value;
  if (!o) return;
  const lines = [`${o.receiver_name || ''} ${o.receiver_phone || ''}`.trim(), addressText.value].filter(Boolean);
  copyText(lines.join('\n'), '收件信息已复制');
}

function copyAll() {
  const o = order.value;
  if (!o) return;
  const lines = [`订单号：${o.order_no}`];
  if (productTitle.value && productTitle.value !== '—') lines.push(`产品：${productTitle.value}`);
  lines.push(`客户：${`${o.receiver_name || '—'} ${o.receiver_phone || ''}`.trim()}`);
  if (addressText.value) lines.push(`地址：${addressText.value}`);
  if (o.select_number) lines.push(`号码：${o.select_number}`);
  if (o.iccid) lines.push(`ICCID：${o.iccid}`);
  if (expressText.value) lines.push(`物流：${expressText.value}`);
  lines.push(`状态：${o.statusText || statusText(o.status)}`);
  copyText(lines.join('\n'), '订单信息已复制');
}

const PHOTO_LABELS: Record<string, string> = {
  idcard_front: '人像面', idcard_back: '国徽面', idcard_hand: '手持照', photo4: '其他材料', custom: '其他材料',
};
const photoList = computed(() => {
  const raw = order.value?.photos;
  if (!raw || typeof raw !== 'object') return [];
  return Object.entries(raw)
    .filter(([, v]: any) => v && typeof v === 'object' && v.file && v.file !== '[cleaned]')
    .map(([key, v]: any) => ({ key, file: v.file, label: PHOTO_LABELS[key] || key }));
});

/* ---------- 省市区 ---------- */
const regionVisible = ref(false);
const regionCode = ref('');
const regionOptions = ref<any[]>([]);
const regionText = computed(() => {
  const p = form.receiver_province, c = form.receiver_city, d = form.receiver_district;
  return p ? `${p}${c || ''}${d || ''}` : '';
});

function mapRegionNodes(nodes: any): any[] {
  if (!Array.isArray(nodes)) return [];
  return nodes.map((n: any) => ({
    text: String(n?.name ?? n?.text ?? ''),
    value: String(n?.code ?? n?.value ?? ''),
    ...(Array.isArray(n?.children) && n.children.length ? { children: mapRegionNodes(n.children) } : {}),
  }));
}

async function loadRegions() {
  if (regionOptions.value.length) return;
  try {
    const data: any = await fetch('/storage/regions.json').then((r) => r.json());
    regionOptions.value = mapRegionNodes(data);
  } catch {
    showToast('地址数据加载失败');
  }
}

function onRegionFinish({ selectedOptions }: any) {
  if (selectedOptions?.length) {
    form.receiver_province = selectedOptions[0]?.text || '';
    form.receiver_city = selectedOptions[1]?.text || '';
    form.receiver_district = selectedOptions[2]?.text || '';
  }
  regionVisible.value = false;
}

/* ---------- 数据加载 ---------- */
/** 打开时需要直接进编辑态（列表「编辑」按钮）：等数据落地后再切，避免拿到空表单 */
let wantEdit = false;

async function load() {
  if (!props.orderId) {
    wantEdit = false;
    return;
  }
  loading.value = true;
  productCoverBroken.value = false;
  try {
    const data: any = await get('/admin/order/detail', { id: props.orderId });
    order.value = data?.order || data || null;
    events.value = Array.isArray(data?.events) ? data.events.slice(0, 8) : [];
    pushes.value = Array.isArray(data?.pushes) ? data.pushes : [];
    idcardPlain.value = String(order.value?.receiver_idcard_plain || '');
  } catch {
    order.value = null;
    events.value = [];
    pushes.value = [];
  } finally {
    loading.value = false;
    if (wantEdit) {
      wantEdit = false;
      if (order.value) startEdit();
    }
  }
}

function onOpened() {
  view.value = 'detail';
  wantEdit = Boolean(props.initialEdit) && user.has('order.edit');
  load();
  loadRegions();
}

function close() {
  emit('update:modelValue', false);
}

/* ---------- 编辑 ---------- */
function startEdit() {
  const o = order.value || {};
  Object.assign(form, {
    receiver_name: o.receiver_name || '',
    receiver_phone: o.receiver_phone || '',
    receiver_province: o.receiver_province || '',
    receiver_city: o.receiver_city || '',
    receiver_district: o.receiver_district || '',
    receiver_address: o.receiver_address || '',
    receiver_idcard: '',
    status: Number(o.status) || 1,
    ship_status: Number(o.ship_status) || 1,
    financial_status: Number(o.financial_status) || 1,
    express_company: o.express_company || '',
    express_no: o.express_no || '',
    iccid: o.iccid || '',
    commission: o.commission ?? '',
    reject_reason: o.reject_reason || '',
    admin_note: o.admin_note || '',
  });
  regionCode.value = '';
  view.value = 'edit';
}

async function saveEdit() {
  if (saving.value) return;
  saving.value = true;
  try {
    const orig = order.value || {};
    const payload: Record<string, any> = {
      id: props.orderId,
      receiver_name: form.receiver_name,
      receiver_phone: form.receiver_phone,
      receiver_province: form.receiver_province,
      receiver_city: form.receiver_city,
      receiver_district: form.receiver_district,
      receiver_address: form.receiver_address,
      express_company: form.express_company,
      express_no: form.express_no,
      iccid: form.iccid,
      reject_reason: form.reject_reason,
      admin_note: form.admin_note,
    };
    // 状态字段只在确实变化时提交，避免无权限账号因回传未变字段被后端 403
    if (Number(form.status) !== Number(orig.status)) payload.status = form.status;
    if (Number(form.ship_status) !== Number(orig.ship_status ?? 1)) payload.ship_status = form.ship_status;
    if (user.has('order.finance_view')
      && Number(form.financial_status) !== Number(orig.financial_status)) {
      payload.financial_status = form.financial_status;
    }
    if (form.receiver_idcard) payload.receiver_idcard = form.receiver_idcard;
    if (form.commission !== '' && form.commission !== null) payload.commission = form.commission;
    await post('/admin/order/update', payload);
    showSuccessToast('已保存');
    view.value = 'detail';
    await load();
    emit('updated');
  } catch {
    /* 拦截器已提示 */
  } finally {
    saving.value = false;
  }
}

/* ---------- 快捷操作 ---------- */
async function onPush() {
  try {
    await showConfirmDialog({ title: '重新推送', message: '将按当前产品信息重新提交上游，订单号不变。' });
  } catch { return; }
  try {
    const res: any = await post('/admin/order/push', { id: props.orderId });
    showSuccessToast(res?.msg || '已推送');
    load();
    emit('updated');
  } catch (e: any) {
    showToast(e?.message || '推送失败');
  }
}

const expressVisible = ref(false);
const expressForm = reactive({ company: '', no: '' });
function onExpress() {
  expressForm.company = order.value?.express_company || '';
  expressForm.no = order.value?.express_no || '';
  expressVisible.value = true;
}
async function saveExpress() {
  if (!expressForm.company.trim() || !expressForm.no.trim()) {
    showToast('请填写物流公司和单号');
    return;
  }
  try {
    await post('/admin/order/setExpress', { id: props.orderId, company: expressForm.company.trim(), no: expressForm.no.trim() });
    showSuccessToast('已保存');
    expressVisible.value = false;
    load();
    emit('updated');
  } catch { /* 已提示 */ }
}

const moreVisible = ref(false);

const moreActions = computed(() => {
  const list: Array<{ name: string; value: string; color?: string }> = [
    { name: '复制订单信息', value: 'copy' },
  ];
  if (user.has('order.express')) list.push({ name: '填写物流', value: 'express' });
  if (user.has('order.note')) list.push({ name: '内部备注', value: 'note' });
  if (user.has('order.activate')) list.push({ name: '标记已激活', value: 'activated' });
  if (user.has('order.settle')) list.push({ name: '置为结算', value: 'settle' });
  if (user.has('order.cancel')) list.push({ name: '取消订单', value: 'cancel', color: '#f53f3f' });
  return list;
});

async function onMoreSelect(action: any) {
  moreVisible.value = false;
  if (action.value === 'copy') return copyAll();
  if (action.value === 'express') return onExpress();
  if (action.value === 'note') return onNote();
  if (action.value === 'activated') return doAction('markActivated', '标记已激活', { id: props.orderId });
  if (action.value === 'settle') return doAction('settle', '置为结算', { id: props.orderId });
  if (action.value === 'cancel') return cancelOrder();
}

async function doAction(path: string, label: string, payload: Record<string, any>) {
  try {
    await showConfirmDialog({ title: label, message: `确认对订单 ${order.value?.order_no || ''} 执行「${label}」？` });
  } catch { return; }
  try {
    const res: any = await post(`/admin/order/${path}`, payload);
    showSuccessToast(res?.msg || '操作成功');
    await load();
    emit('updated');
  } catch (e: any) {
    showToast(e?.message || '操作失败');
  }
}

async function cancelOrder() {
  try {
    await showConfirmDialog({
      title: '取消订单',
      message: '将把订单置为「订单失败」，已发货 / 已失败的订单不可操作。',
    });
  } catch { return; }
  try {
    await post('/admin/order/cancel', { id: props.orderId });
    showSuccessToast('已取消');
    await load();
    emit('updated');
  } catch (e: any) {
    showToast(e?.message || '取消失败');
  }
}

const noteVisible = ref(false);
const noteText = ref('');
function onNote() {
  noteText.value = order.value?.admin_note || '';
  noteVisible.value = true;
}
async function saveNote() {
  try {
    await post('/admin/order/note', { id: props.orderId, note: noteText.value });
    showSuccessToast('已保存');
    noteVisible.value = false;
    load();
    emit('updated');
  } catch { /* 已提示 */ }
}

/* ---------- 工具 ---------- */
function statusText(s: number) {
  return { 1: '待处理', 2: '已提交', 3: '已完成', 4: '订单失败', 5: '异常' }[s] || '—';
}
function statusClass(s: number) {
  if (s === 1) return 'tag-orange';
  if (s === 2) return 'tag-blue';
  if (s === 3) return 'tag-green';
  if (s === 4) return 'tag-red';
  return 'tag-gray';
}
function shipLabel(s: any) { return { 1: '未发货', 2: '已发货', 3: '已签收' }[Number(s)] || '未发货'; }
function pushLabel(s: any) { return { 1: '已推送', 2: '推送失败' }[Number(s)] || '待推送'; }
function payLabel(s: any) { return { 0: '待支付', 1: '已支付', 2: '已退款', 3: '支付失败' }[Number(s)] || '未知'; }

function formatContent(content?: string) {
  const c = String(content || '');
  if (!c) return '';
  if (c.trim().startsWith('{')) {
    try {
      const j = JSON.parse(c);
      if (Array.isArray(j.changes)) {
        return j.changes.map((x: any) => `${x.field}：${x.old || '空'} → ${x.new || '空'}`).join('；');
      }
      const readable = j.remark || j.reason || j.msg || j.message || j.reject_reason ||
        j.normalized?.remark || j.normalized?.reject_reason || '';
      return readable ? String(readable) : '';
    } catch { /* 落到截断 */ }
  }
  return c.length > 110 ? `${c.slice(0, 110)}…` : c;
}

function onPhotoError(e: Event) {
  (e.target as HTMLImageElement).style.display = 'none';
}
function previewPhotos(index: number) {
  showImagePreview({ images: photoList.value.map((p) => p.file), startPosition: index });
}
</script>

<style scoped>
.sheet { display: flex; flex-direction: column; height: 100%; background: var(--bg); }
.sheet :deep(.van-nav-bar) { flex: none; }
.nav-close { font-size: 14px; color: var(--ink-2); }
.sheet-body { flex: 1; overflow-y: auto; padding: var(--gap); -webkit-overflow-scrolling: touch; }
.sheet-actions {
  flex: none;
  display: flex;
  gap: 10px;
  padding: 10px var(--card-pad) calc(10px + env(safe-area-inset-bottom));
  background: #fff;
  border-top: 1px solid var(--line);
}
.sheet-actions .van-button { flex: 1; }
.loading { padding-top: 60px; }
.bottom-space { height: 4px; }

.head { padding: var(--card-pad); margin-bottom: var(--gap); background: #fff; border-radius: var(--radius); }
.head-tags { display: flex; flex-wrap: wrap; gap: 6px; }
.head-row { display: flex; align-items: baseline; justify-content: space-between; margin-top: 10px; }
.head-amount { font-size: 24px; }
.head-time { font-size: 12px; color: var(--ink-3); }

.head-lines { margin-top: 12px; padding-top: 10px; border-top: 1px dashed var(--line-light); }
.hl { display: flex; align-items: center; gap: 10px; padding: 3px 0; font-size: 13px; line-height: 20px; }
.hl-k { flex: none; width: 58px; color: var(--ink-3); }
.hl-v { flex: 1; min-width: 0; word-break: break-all; }
.upstream-note {
  margin-top: 10px;
  padding: 6px 8px;
  background: rgba(255, 125, 0, 0.08);
  border-radius: 6px;
  font-size: 12px;
  color: #d25f00;
}

.copy-ico { margin-left: 6px; color: var(--ink-3); vertical-align: -1px; }
.mini-link { margin-left: 10px; font-size: 12px; color: var(--brand); }
.danger { color: var(--danger); }

.photo-grid { display: flex; flex-wrap: wrap; gap: 10px; }
.photo-item { position: relative; width: 88px; height: 88px; overflow: hidden; background: var(--line-light); border-radius: 8px; }
.photo-item img { width: 100%; height: 100%; object-fit: cover; }
.photo-label {
  position: absolute; left: 0; right: 0; bottom: 0;
  padding: 2px 0; background: rgba(0, 0, 0, 0.45);
  color: #fff; font-size: 11px; text-align: center;
}

.prod { display: flex; align-items: center; gap: 10px; margin-bottom: 6px; }
.prod-cover {
  flex: none;
  display: flex; align-items: center; justify-content: center;
  width: 46px; height: 46px; overflow: hidden;
  background: var(--line-light); border-radius: 8px;
}
.prod-cover img { width: 100%; height: 100%; object-fit: cover; }
.prod-main { flex: 1; min-width: 0; }
.prod-title { margin: 0; font-size: 14px; line-height: 20px; }
.prod.link .prod-title { color: var(--ink-1); }
.prod-sub { margin: 2px 0 0; font-size: 12px; line-height: 17px; color: var(--ink-3); }
.chev { flex: none; font-size: 12px; color: var(--ink-3); }

.push-row { display: flex; align-items: center; gap: 8px; padding: 7px 0; border-bottom: 1px solid var(--line-light); font-size: 13px; }
.push-row:last-child { border-bottom: 0; }
.push-no { color: var(--ink-2); }
.push-time { margin-left: auto; font-size: 12px; color: var(--ink-3); }

.timeline { padding-top: 2px; }
.tl-item { position: relative; display: flex; gap: 10px; padding-bottom: 12px; }
.tl-item::before { content: ""; position: absolute; left: 3px; top: 12px; bottom: 0; width: 1px; background: var(--line); }
.tl-item:last-child::before { display: none; }
.tl-dot { flex: none; width: 7px; height: 7px; margin-top: 7px; border-radius: 50%; background: var(--brand); }
.tl-dot.tl-2 { background: var(--warning); }
.tl-dot.tl-3 { background: var(--danger); }
.tl-body { min-width: 0; }
.tl-title { margin: 0; font-size: 13px; }
.tl-content { margin: 2px 0 0; font-size: 12px; color: var(--ink-2); word-break: break-all; }
.tl-time { margin: 2px 0 0; font-size: 11px; color: var(--ink-3); }

.edit-actions { padding: 4px 0 20px; }

/* 状态选择：三列胶囊，避免横向 radio 在窄屏挤成一团 */
.chip-group { margin-bottom: 14px; }
.chip-group:last-child { margin-bottom: 0; }
.cg-label { margin: 0 0 8px; font-size: 13px; line-height: 18px; color: var(--ink-3); }
.chips { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
.chip {
  height: 34px;
  padding: 0 4px;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: #f7f8fa;
  color: var(--ink-2);
  font-family: inherit;
  font-size: 13px;
  line-height: 32px;
  text-align: center;
  transition: background 0.15s, border-color 0.15s, color 0.15s;
}
.chip:active { opacity: 0.7; }
.chip.on {
  border-color: var(--brand);
  background: var(--brand-soft);
  color: var(--brand);
  font-weight: 500;
}
</style>
