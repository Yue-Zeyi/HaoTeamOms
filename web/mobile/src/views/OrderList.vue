<template>
  <div class="page-flush">
    <!-- 搜索 -->
    <div class="search-bar">
      <van-search
        v-model="keyword"
        shape="round"
        placeholder="订单号 / 手机号 / 客户姓名"
        :clearable="true"
        @search="reload"
        @clear="reload"
      />
    </div>

    <!-- 状态 Tab -->
    <van-tabs
      v-model:active="activeStatus"
      sticky
      :offset-top="0"
      background="#fff"
      color="#165DFF"
      title-active-color="#165DFF"
      @change="reload"
    >
      <van-tab v-for="t in statusTabs" :key="t.value" :name="t.value">
        <template #title>
          {{ t.label }}<span v-if="t.count" class="tab-count">{{ t.count }}</span>
        </template>
      </van-tab>
    </van-tabs>

    <!-- 列表 -->
    <van-pull-refresh v-model="refreshing" @refresh="onRefresh">
      <van-list
        v-model:loading="loading"
        :finished="finished"
        :finished-text="list.length ? '没有更多了' : ''"
        :error="loadError"
        error-text="加载失败，点击重试"
        @load="fetchPage"
      >
        <div v-for="row in list" :key="row.id" class="order-card" @click="openDetail(row)">
          <!-- 单号（点击复制）+ 主状态 -->
          <div class="oc-head">
            <span class="oc-no tap" @click.stop="copyText(row.order_no, '订单号已复制')">
              {{ row.order_no }}<van-icon name="description" class="ci" />
            </span>
            <span class="tag" :class="statusClass(row.status)">{{ row.statusText || statusText(row.status) }}</span>
          </div>

          <!-- 产品（点击看产品资料） -->
          <div class="oc-product" :class="{ link: canViewProduct }" @click.stop="openProduct(row)">
            <span class="oc-title">{{ row.product_title || '—' }}</span>
            <van-icon v-if="canViewProduct" name="arrow" class="chev" />
          </div>

          <!-- 客户：姓名 / 手机号（复制）/ 选号（复制） -->
          <div class="oc-row">
            <span class="oc-name">{{ row.receiver_name || '—' }}</span>
            <span v-if="row.receiver_phone" class="oc-phone tap" @click.stop="copyText(row.receiver_phone, '手机号已复制')">
              {{ row.receiver_phone }}<van-icon name="description" class="ci" />
            </span>
            <span v-if="row.select_number" class="oc-num tap" @click.stop="copyText(row.select_number, '生产号码已复制')">
              {{ row.select_number }}<van-icon name="description" class="ci" />
            </span>
          </div>

          <!-- 来源 / 时间 / 金额 -->
          <div class="oc-row oc-meta">
            <span v-if="row.promoUserName || row.promoChannelName" class="oc-src">
              {{ row.promoUserName || '' }}<template v-if="row.promoUserName && row.promoChannelName"> · </template>{{ row.promoChannelName || '' }}
            </span>
            <span v-else class="oc-src muted">本地单</span>
            <span class="oc-time">{{ (row.created_at || '').slice(5, 16) }}</span>
            <span class="oc-amount">
              <b v-if="Number(row.pay_amount) > 0" class="price">¥{{ Number(row.pay_amount).toFixed(2) }}</b>
              <b v-else class="muted small">免费</b>
            </span>
          </div>

          <div v-if="row.reject_reason" class="oc-reject">{{ row.reject_reason }}</div>
          <div v-else-if="row.upstream_status_text" class="oc-upstream">{{ row.upstream_status_text }}</div>

          <!-- 快捷操作：整卡可点进详情，这里给出明确入口 -->
          <div class="oc-actions">
            <button type="button" class="qa qa-blue" @click.stop="openDetail(row)">详情</button>
            <button v-if="canEdit" type="button" class="qa" @click.stop="openEdit(row)">编辑</button>
            <button v-if="canPush(row)" type="button" class="qa qa-orange" @click.stop="quickPush(row)">重推</button>
          </div>
        </div>

        <div v-if="loading && !list.length" class="skeleton-wrap">
          <van-skeleton v-for="i in 3" :key="i" :row="3" class="skeleton-item" />
        </div>
        <div v-if="!loading && !list.length && !refreshing" class="empty-tip">
          没有符合条件的订单
        </div>
      </van-list>
    </van-pull-refresh>

    <p class="list-tip">共 {{ total }} 条</p>

    <OrderSheet v-model="sheetVisible" :order-id="currentId" :initial-edit="sheetEdit" @updated="reload" />
    <ProductSheet v-model="productVisible" :product-id="productId" />
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { showConfirmDialog, showSuccessToast, showToast } from 'vant';
import { get, post } from '@/api/request';
import { copyText } from '@/utils/clipboard';
import { useUserStore } from '@/store/user';
import OrderSheet from '@/components/OrderSheet.vue';
import ProductSheet from '@/components/ProductSheet.vue';

const route = useRoute();
const user = useUserStore();

const STATUS_TABS = [
  { label: '全部', value: '' },
  { label: '待处理', value: '1' },
  { label: '已提交', value: '2' },
  { label: '已完成', value: '3' },
  { label: '失败', value: '4' },
  { label: '异常', value: '5' },
];

const keyword = ref('');
const activeStatus = ref<string>((route.query.status as string) || '');
const statusTabs = ref(STATUS_TABS.map((t) => ({ ...t, count: 0 })));

const list = ref<any[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = 20;
const loading = ref(false);
const finished = ref(false);
const refreshing = ref(false);
const loadError = ref(false);

const canViewProduct = computed(() => user.has('product.view'));
const canEdit = computed(() => user.has('order.edit'));
/** 只有关联了上游渠道、且未失败的订单才谈得上「重推」，本地单/设备单不显示（否则点了只会报错） */
const canPush = (row: any) =>
  user.has('order.push') && Number(row.status) !== 4 && Number(row.channel_id) > 0;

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

/** 搜索词按长度自动识别：11 位手机号 / 9-10 位订单号 / 其它当姓名 */
function buildQuery() {
  const kw = keyword.value.trim();
  const q: Record<string, any> = { page: page.value, pageSize };
  if (activeStatus.value) q.status = Number(activeStatus.value);
  if (kw) {
    if (/^1[3-9]\d{9}$/.test(kw)) q.receiverPhone = kw;
    else if (/^\d{9,10}$/.test(kw)) q.orderNo = kw;
    else q.receiverName = kw;
  }
  return q;
}

async function fetchPage() {
  loadError.value = false;
  try {
    const data: any = await get('/admin/order/list', buildQuery());
    const rows = Array.isArray(data?.list) ? data.list : [];
    if (page.value === 1) {
      list.value = rows;
      const badges = data?.badges || {};
      statusTabs.value = STATUS_TABS.map((t) => ({
        ...t,
        count: t.value ? Number(badges[t.value] ?? badges[Number(t.value)] ?? 0) : Number(data?.total ?? 0),
      }));
    } else {
      list.value = list.value.concat(rows);
    }
    total.value = Number(data?.total ?? list.value.length);
    finished.value = list.value.length >= total.value || rows.length < pageSize;
    if (rows.length) page.value += 1;
  } catch {
    loadError.value = true;
    finished.value = true;
  } finally {
    loading.value = false;
    refreshing.value = false;
  }
}

function reload() {
  page.value = 1;
  finished.value = false;
  list.value = [];
  loading.value = true;
  fetchPage();
}

function onRefresh() {
  page.value = 1;
  finished.value = false;
  fetchPage();
}

const sheetVisible = ref(false);
const sheetEdit = ref(false);
const currentId = ref(0);

/** 详情用弹窗打开：保留列表滚动位置，关闭即回到原处 */
function openDetail(row: any) {
  sheetEdit.value = false;
  currentId.value = row.id;
  sheetVisible.value = true;
}

/** 卡片「编辑」：直接以编辑态打开同一个弹窗 */
function openEdit(row: any) {
  sheetEdit.value = true;
  currentId.value = row.id;
  sheetVisible.value = true;
}

/** 卡片「重推」：二次确认后按当前产品重新提交上游，订单号不变 */
async function quickPush(row: any) {
  try {
    await showConfirmDialog({
      title: '重新推送',
      message: `确认将订单 ${row.order_no} 重新提交上游？订单号不变。`,
    });
  } catch {
    return;
  }
  try {
    const res: any = await post('/admin/order/push', { id: row.id });
    showSuccessToast(res?.msg || '已推送');
    reload();
  } catch (e: any) {
    showToast(e?.message || '推送失败');
  }
}

/** 产品资料弹窗（无 product.view 时产品行不可点，避免 403 提示） */
const productVisible = ref(false);
const productId = ref(0);
function openProduct(row: any) {
  if (!canViewProduct.value || !row.product_id) return;
  productId.value = Number(row.product_id);
  productVisible.value = true;
}

onMounted(() => {
  loading.value = true;
  fetchPage();
  // 通知/深链：/orders/{id} 会带 open 参数跳过来
  const openId = Number(route.query.open || 0);
  if (openId > 0) {
    currentId.value = openId;
    sheetVisible.value = true;
  }
});
</script>

<style scoped>
.page-flush { background: var(--bg); }
.search-bar { position: sticky; top: 0; z-index: 10; background: #fff; }
.search-bar :deep(.van-search) { padding: 8px var(--gap); }

:deep(.van-tabs__wrap) { border-bottom: 1px solid var(--line); }
.tab-count { margin-left: 3px; font-size: 10px; color: var(--ink-3); }

.skeleton-wrap { padding: var(--gap); }
.skeleton-item { padding: 14px var(--card-pad); margin-bottom: var(--gap); background: #fff; border-radius: var(--radius); }

.order-card {
  padding: 14px var(--card-pad);
  margin: var(--gap) var(--gap) 0;
  background: #fff;
  border-radius: var(--radius);
  transition: background 0.15s;
}
.order-card:active { background: #fafbfc; }

.oc-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.oc-no { font-size: 14px; font-weight: 600; font-family: var(--mono); letter-spacing: 0.2px; }

.oc-product { display: flex; align-items: center; gap: 4px; margin-top: 7px; }
.oc-title {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  font-size: 13px;
  color: var(--ink-2);
  white-space: nowrap;
  text-overflow: ellipsis;
}
.oc-product.link .oc-title { color: var(--ink-1); }
.chev { flex: none; font-size: 12px; color: var(--ink-3); }

.oc-row { display: flex; align-items: center; gap: 12px; margin-top: 6px; font-size: 13px; }
.oc-name { flex: none; max-width: 42%; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.oc-phone { flex: none; color: var(--ink-2); font-family: var(--mono); font-size: 12.5px; }
.oc-num { flex: none; color: var(--ink-3); font-family: var(--mono); font-size: 12.5px; }
.oc-meta { justify-content: space-between; margin-top: 8px; padding-top: 8px; border-top: 1px dashed var(--line-light); font-size: 12px; color: var(--ink-3); }
.oc-src { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.oc-time { flex: none; }
.oc-amount { flex: none; }

.oc-reject {
  margin-top: 8px;
  padding: 6px 8px;
  background: rgba(245, 63, 63, 0.06);
  border-radius: 6px;
  font-size: 12px;
  color: var(--danger);
}
.oc-upstream {
  margin-top: 8px;
  padding: 6px 8px;
  background: rgba(255, 125, 0, 0.07);
  border-radius: 6px;
  font-size: 12px;
  color: #d25f00;
}

/* 卡片快捷操作：浅色胶囊，与桌面端操作列同一套视觉语义 */
.oc-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 10px; }
.qa {
  height: 28px;
  padding: 0 13px;
  border: 0;
  border-radius: 6px;
  background: #f2f3f5;
  color: var(--ink-2);
  font-size: 12.5px;
  line-height: 28px;
  transition: opacity 0.12s;
}
.qa:active { opacity: 0.6; }
.qa-blue { background: rgba(22, 93, 255, 0.09); color: #165dff; }
.qa-orange { background: rgba(255, 125, 0, 0.1); color: #d25f00; }
.list-tip { padding: 14px 0 var(--gap); font-size: 12px; color: var(--ink-3); text-align: center; }
</style>
