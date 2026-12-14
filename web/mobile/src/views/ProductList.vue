<template>
  <div class="page-flush">
    <div class="sticky-head">
      <van-search v-model="keyword" shape="round" placeholder="产品标题 / 上游编码" @search="reload" @clear="reload" />
      <van-tabs v-model:active="activeType" background="#fff" color="#165DFF" title-active-color="#165DFF" @change="reload">
        <van-tab v-for="t in TYPE_TABS" :key="t.value" :name="t.value" :title="t.label" />
      </van-tabs>
      <van-dropdown-menu active-color="#165DFF">
        <van-dropdown-item v-model="filterStatus" :options="STATUS_OPTS" @change="reload" />
        <van-dropdown-item v-model="filterOperator" :options="OPERATOR_OPTS" @change="reload" />
      </van-dropdown-menu>
    </div>

    <van-pull-refresh v-model="refreshing" @refresh="onRefresh">
      <van-list
        v-model:loading="loading"
        :finished="finished"
        :finished-text="list.length ? '没有更多了' : ''"
        :error="loadError"
        error-text="加载失败，点击重试"
        @load="fetchPage"
      >
        <div v-for="p in list" :key="p.id" class="p-card" @click="openSheet(p)">
          <div class="p-main">
            <div class="p-cover">
              <img v-if="p.cover_img && !brokenCovers.has(p.id)" :src="p.cover_img" alt="" loading="lazy" @error="brokenCovers.add(p.id)" />
              <van-icon v-else name="photo-o" size="24" color="#c9cdd4" />
            </div>
            <div class="p-info">
              <div class="p-title">
                <span class="p-name">{{ p.title }}</span>
                <span class="tag" :class="statusClass(p.status)">{{ p.statusText || statusLabel(p.status) }}</span>
              </div>
              <p class="p-sub">{{ p.subtitle || '—' }}</p>
              <div class="p-tags" v-if="pointsOf(p).length">
                <span v-for="t in pointsOf(p)" :key="t" class="p-tag">{{ t }}</span>
              </div>
            </div>
          </div>

          <div class="li-divider"></div>

          <div class="p-foot">
            <span class="price">{{ p.rebateText || rebateLabel(p.rebate_type) }}¥{{ Number(p.upstream_commission || 0).toFixed(2) }}</span>
            <div class="p-actions">
              <button type="button" class="p-btn" @click.stop="openPromote(p)">
                <van-icon name="share-o" size="14" /> 推广
              </button>
              <van-switch
                v-if="canWrite"
                :model-value="p.status === 1"
                size="20px"
                :loading="switching === p.id"
                @click.stop
                @update:model-value="(v) => toggle(p, v)"
              />
            </div>
          </div>
        </div>

        <div v-if="loading && !list.length" class="skeleton-wrap">
          <van-skeleton v-for="i in 3" :key="i" avatar :row="3" class="skeleton-item" />
        </div>
        <div v-if="!loading && !list.length && !refreshing" class="empty-tip">暂无产品</div>
      </van-list>
    </van-pull-refresh>

    <ProductSheet v-model="sheetVisible" :product-id="currentProductId" />

    <!-- 推广动作 -->
    <van-action-sheet
      v-model:show="promoteVisible"
      :title="promoteItem?.title"
      cancel-text="取消"
      :actions="promoteActions"
      @select="onPromoteSelect"
    />
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { showSuccessToast, showToast } from 'vant';
import { get, post } from '@/api/request';
import { useUserStore } from '@/store/user';
import ProductSheet from '@/components/ProductSheet.vue';

const user = useUserStore();
/** 封面加载失败的 product.id：回退成占位图标，避免出现浏览器破图 */
const brokenCovers = reactive(new Set<number>());
const canWrite = computed(() => user.has('product.write'));

const TYPE_TABS = [
  { label: '全部', value: '' },
  { label: '号卡', value: 'sim' },
  { label: '宽带', value: 'broadband' },
  { label: '设备', value: 'device' },
];

const STATUS_OPTS = [
  { text: '全部状态', value: '' },
  { text: '上架', value: '1' },
  { text: '下架', value: '2' },
  { text: '草稿', value: '0' },
];
const OPERATOR_OPTS = [
  { text: '全部运营商', value: '' },
  { text: '移动', value: 'mobile' },
  { text: '联通', value: 'unicom' },
  { text: '电信', value: 'telecom' },
  { text: '广电', value: 'broadcast' },
];

const keyword = ref('');
const activeType = ref('');
const filterStatus = ref('');
const filterOperator = ref('');
const list = ref<any[]>([]);
const page = ref(1);
const pageSize = 20;
const loading = ref(false);
const finished = ref(false);
const refreshing = ref(false);
const loadError = ref(false);
const switching = ref(0);

const promoteVisible = ref(false);
const promoteItem = ref<any>(null);
const sheetVisible = ref(false);
const currentProductId = ref(0);

function openSheet(p: any) {
  currentProductId.value = p.id;
  sheetVisible.value = true;
}

/** 卖点标签：兼容数组、JSON 字符串、逗号分隔三种存法 */
function pointsOf(p: any): string[] {
  const v = p?.selling_points;
  if (Array.isArray(v)) return v.filter(Boolean).slice(0, 4);
  if (typeof v === 'string' && v) {
    try {
      const j = JSON.parse(v);
      if (Array.isArray(j)) return j.filter(Boolean).slice(0, 4);
    } catch {
      /* 落到逗号拆分 */
    }
    return v.split(/[,，]/).map((x) => x.trim()).filter(Boolean).slice(0, 4);
  }
  return [];
}

function rebateLabel(t?: any) {
  // 接口 rebate_type 是数字：1 秒返 / 2 月返（老数据可能是字符串）
  const v = String(t ?? '');
  if (v === '1' || v === 'second') return '秒返';
  if (v === '2' || v === 'month') return '月返';
  return '';
}
function statusLabel(s: any) {
  return { 0: '草稿', 1: '上架', 2: '下架' }[Number(s)] || '未知';
}
function statusClass(s: any) {
  const v = Number(s);
  if (v === 1) return 'tag-green';
  if (v === 0) return 'tag-orange';
  return 'tag-gray';
}

/** 产品推广链接：店铺路径 + 产品 ID */
function productLink(id: number) {
  return `${location.origin}/site/s/${user.shopCode}/product/${id}`;
}
function shopLink() {
  return `${location.origin}/site/s/${user.shopCode}`;
}

const promoteActions = computed(() => [
  { name: '复制产品推广链接', subname: productLink(promoteItem.value?.id || 0), value: 'product' },
  { name: '复制店铺链接', subname: shopLink(), value: 'shop' },
  { name: '复制推广文案', subname: '标题 + 链接，可直接发群', value: 'text' },
]);

async function openPromote(p: any) {
  promoteItem.value = p;
  await user.fetchShop();
  if (!user.shopCode) {
    showToast('店铺码未配置，请联系管理员');
    return;
  }
  promoteVisible.value = true;
}

async function onPromoteSelect(action: any) {
  const p = promoteItem.value;
  let text = '';
  if (action.value === 'product') text = productLink(p.id);
  else if (action.value === 'shop') text = shopLink();
  else text = `${p.title}\n${productLink(p.id)}`;
  const ok = await copyText(text);
  promoteVisible.value = false;
  showSuccessToast(ok ? '已复制' : '复制失败');
}

async function copyText(text: string) {
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(text);
    } else {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      ta.remove();
    }
    return true;
  } catch {
    return false;
  }
}

async function fetchPage() {
  loadError.value = false;
  try {
    const q: Record<string, any> = { page: page.value, pageSize };
    if (activeType.value) q.product_type = activeType.value;
    if (filterStatus.value !== '') q.status = filterStatus.value;
    if (filterOperator.value) q.operator = filterOperator.value;
    if (keyword.value.trim()) q.keyword = keyword.value.trim();
    const data: any = await get('/admin/product/list', q);
    const rows = Array.isArray(data?.list) ? data.list : [];
    if (page.value === 1) list.value = rows;
    else list.value = list.value.concat(rows);
    finished.value = rows.length < pageSize;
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

async function toggle(p: any, on: boolean) {
  switching.value = p.id;
  try {
    await post('/admin/product/status', { id: p.id, status: on ? 1 : 2 });
    p.status = on ? 1 : 2;
    showSuccessToast(on ? '已上架' : '已下架');
  } catch {
    showToast('操作失败');
  } finally {
    switching.value = 0;
  }
}

onMounted(() => {
  loading.value = true;
  fetchPage();
  user.fetchShop();
});
</script>

<style scoped>
.sticky-head { position: sticky; top: 0; z-index: 10; background: #fff; }
.sticky-head :deep(.van-search) { padding: 8px var(--gap); }
.sticky-head :deep(.van-tabs__wrap) { border-bottom: 1px solid var(--line); }

.skeleton-wrap { padding: var(--gap); }
.skeleton-item { padding: 14px var(--card-pad); margin-bottom: var(--gap); background: #fff; border-radius: var(--radius); }

.p-card {
  padding: 14px var(--card-pad);
  margin: var(--gap) var(--gap) 0;
  background: #fff;
  border-radius: var(--radius);
}
.p-main { display: flex; gap: 12px; }
.p-cover {
  flex: none;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 76px;
  height: 76px;
  overflow: hidden;
  background: var(--line-light);
  border-radius: 10px;
}
.p-cover img { width: 100%; height: 100%; object-fit: cover; }
.p-info { flex: 1; min-width: 0; }
.p-title { display: flex; align-items: flex-start; gap: 8px; }
.p-name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  font-size: 15px;
  font-weight: 600;
  line-height: 22px;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.p-sub {
  margin: 4px 0 0;
  overflow: hidden;
  font-size: 12px;
  line-height: 18px;
  color: var(--ink-3);
  white-space: nowrap;
  text-overflow: ellipsis;
}
.p-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
.p-tag {
  padding: 0 6px;
  border-radius: 4px;
  background: var(--brand-soft);
  color: var(--brand);
  font-size: 11px;
  line-height: 18px;
  white-space: nowrap;
}
.p-foot { display: flex; align-items: center; justify-content: space-between; }
.p-actions { display: flex; align-items: center; gap: 12px; }
.p-btn {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 0 10px;
  height: 28px;
  border: 0;
  border-radius: 6px;
  background: var(--brand-soft);
  color: var(--brand);
  font-size: 12px;
  line-height: 28px;
}
</style>
