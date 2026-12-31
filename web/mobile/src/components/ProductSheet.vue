<template>
  <van-popup
    :show="modelValue"
    position="bottom"
    round
    teleport="body"
    :style="{ height: '90%' }"
    @update:show="(v) => emit('update:modelValue', v)"
    @opened="load"
  >
    <div class="psheet">
      <van-nav-bar :title="p?.title || '产品资料'" left-arrow @click-left="close">
        <template #right><span class="nav-close" @click="close">关闭</span></template>
      </van-nav-bar>

      <div class="psheet-body">
        <van-loading v-if="loading" class="loading" size="24" vertical>加载中…</van-loading>

        <template v-else-if="p">
          <!-- 封面 + 标题 -->
          <div class="card">
            <div class="p-head">
              <div class="p-cover">
                <img v-if="p.cover_img && !coverBroken" :src="p.cover_img" alt="" @error="coverBroken = true" />
                <van-icon v-else name="photo-o" size="26" color="#c9cdd4" />
              </div>
              <div class="p-head-info">
                <p class="p-title">{{ p.title }}</p>
                <p class="p-sub">{{ p.subtitle || '—' }}</p>
                <div class="p-tags">
                  <span class="tag" :class="statusClass(p.status)">{{ p.statusText || statusLabel(p.status) }}</span>
                  <span v-if="p.typeText" class="tag tag-blue">{{ p.typeText }}</span>
                  <span v-if="p.operatorText" class="tag tag-gray">{{ p.operatorText }}</span>
                </div>
              </div>
            </div>
            <div class="p-sell" v-if="sellingPoints.length">
              <span v-for="s in sellingPoints" :key="s" class="p-sell-tag">{{ s }}</span>
            </div>
          </div>

          <!-- 资费四格 -->
          <div class="card">
            <div class="card-title"><span>资费信息</span></div>
            <div class="grid4">
              <div class="g-item">
                <b class="g-val">{{ feeText }}</b>
                <span class="g-label">{{ p.product_type === 'device' ? '售价' : '月租' }}</span>
              </div>
              <div class="g-item">
                <b class="g-val">{{ p.data_general || '—' }}</b>
                <span class="g-label">通用流量</span>
              </div>
              <div class="g-item">
                <b class="g-val">{{ p.data_directional || '—' }}</b>
                <span class="g-label">定向流量</span>
              </div>
              <div class="g-item">
                <b class="g-val">{{ voiceText }}</b>
                <span class="g-label">通话</span>
              </div>
            </div>
            <div class="kv" v-if="p.contract_period"><span class="k">合约期</span><span class="v">{{ p.contract_period }}</span></div>
            <div class="kv" v-if="ageText"><span class="k">年龄限制</span><span class="v">{{ ageText }}</span></div>
            <div class="kv" v-if="p.upstream_commission">
              <span class="k">佣金</span>
              <span class="v price">{{ p.rebateText || '' }}¥{{ Number(p.upstream_commission).toFixed(2) }}</span>
            </div>
          </div>

          <!-- 办理要求 -->
          <div class="card">
            <div class="card-title"><span>办理要求</span></div>
            <div class="kv"><span class="k">材料照片</span><span class="v">{{ photoRequireText }}</span></div>
            <div class="kv"><span class="k">选号</span><span class="v">{{ p.need_select_number ? '支持在线选号' : '不支持选号' }}</span></div>
            <div class="kv"><span class="k">可发地区</span><span class="v">{{ regionText }}</span></div>
            <div class="kv" v-if="p.channelName"><span class="k">上游渠道</span><span class="v">{{ p.channelName }}</span></div>
            <div class="kv" v-if="p.channel_product_code">
              <span class="k">上游编码</span>
              <span class="v mono tap" @click="copyText(p.channel_product_code, '上游编码已复制')">
                {{ p.channel_product_code }}<van-icon name="description" class="ci" />
              </span>
            </div>
          </div>

          <!-- 首充与激活说明 -->
          <div class="card" v-if="p.first_charge_desc || p.activation_desc || p.delivery_desc">
            <div class="card-title"><span>首充与激活</span></div>
            <div class="kv" v-if="p.first_charge_desc"><span class="k">首充要求</span><span class="v">{{ p.first_charge_desc }}</span></div>
            <div class="kv" v-if="p.activation_desc"><span class="k">激活方式</span><span class="v">{{ p.activation_desc }}</span></div>
            <div class="kv" v-if="p.delivery_desc"><span class="k">配送方式</span><span class="v">{{ p.delivery_desc }}</span></div>
          </div>

          <!-- 详情图文 -->
          <div class="card" v-if="p.detail_content">
            <div class="card-title"><span>商品详情</span></div>
            <!-- eslint-disable-next-line vue/no-v-html -->
            <div class="rich" v-html="p.detail_content"></div>
          </div>

          <div class="bottom-space"></div>
        </template>

        <div v-else class="empty-tip">产品不存在</div>
      </div>

      <div class="psheet-actions" v-if="p">
        <van-button block round type="primary" plain @click="promote">
          <van-icon name="share-o" />&nbsp;推广这个产品
        </van-button>
      </div>
    </div>

    <van-action-sheet
      v-model:show="promoteVisible"
      :title="p?.title"
      cancel-text="取消"
      :actions="promoteActions"
      @select="onPromoteSelect"
    />
  </van-popup>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { showToast } from 'vant';
import { get } from '@/api/request';
import { copyText } from '@/utils/clipboard';
import { useUserStore } from '@/store/user';

const props = defineProps<{ modelValue: boolean; productId: number }>();
const emit = defineEmits<{ 'update:modelValue': [boolean] }>();

const user = useUserStore();
const p = ref<any>(null);
const loading = ref(false);
const coverBroken = ref(false);

const sellingPoints = computed(() => {
  const v = p.value?.selling_points;
  if (Array.isArray(v)) return v;
  if (typeof v === 'string' && v) {
    try {
      const j = JSON.parse(v);
      return Array.isArray(j) ? j : v.split(/[,，]/).filter(Boolean);
    } catch {
      return v.split(/[,，]/).filter(Boolean);
    }
  }
  return [];
});

const feeText = computed(() => {
  const v = p.value?.monthly_fee;
  if (p.value?.product_type === 'device') {
    return Number(p.value?.sale_price) > 0 ? `¥${Number(p.value.sale_price).toFixed(0)}` : '—';
  }
  return v === null || v === undefined ? '—' : `¥${Number(v).toFixed(0)}`;
});

const ageText = computed(() => {
  const a = p.value?.age_min;
  const b = p.value?.age_max;
  if (a === null && b === null) return '';
  return `${a || 0} - ${b || '不限'} 岁`;
});

const voiceText = computed(() => {
  const v = p.value?.voice_minutes;
  if (v === null || v === undefined || v === '') return '—';
  const s = String(v).trim();
  return /分钟|min/i.test(s) ? s : `${s}分钟`;
});

const allRegions = ref<any[]>([]);

async function ensureRegions() {
  if (allRegions.value.length) return;
  try {
    const data = await fetch('/storage/regions.json').then((r) => r.json());
    allRegions.value = Array.isArray(data) ? data : [];
  } catch {
    allRegions.value = [];
  }
}

function regionNameOf(code: string): string {
  const walk = (nodes: any[]): string => {
    for (const n of nodes || []) {
      if (String(n?.code ?? '') === String(code)) return String(n?.name ?? '');
      const child = walk(n?.children || []);
      if (child) return child;
    }
    return '';
  };
  return walk(allRegions.value) || String(code);
}

const photoRequireText = computed(() => {
  const parts: string[] = [];
  if (Number(p.value?.need_idcard_photos) === 1) parts.push('身份证三照');
  if (Number(p.value?.need_photo4) === 1) parts.push(p.value?.photo4_title || '第四照');
  return parts.length ? parts.join(' + ') : '无需照片';
});

const regionText = computed(() => {
  const raw = p.value?.service_regions;
  let list: any = raw;
  if (typeof raw === 'string' && raw) {
    try { list = JSON.parse(raw); } catch { list = null; }
  }
  if (!list) return '全国可发';
  if (Array.isArray(list)) {
    if (!list.length) return '全国可发';
    const provinces = new Set<string>();
    list.forEach((it: any) => {
      if (typeof it === 'string') provinces.add(it);
      else if (it?.province) provinces.add(it.province);
    });
    const arr = [...provinces];
    if (!arr.length) return '全国可发';
    if (arr.length <= 3) return `仅发 ${arr.join('、')}`;
    return `可发 ${arr.length} 个省份`;
  }
  if (typeof list === 'object') {
    const entries = Object.entries(list as Record<string, any[]>);
    if (!entries.length) return '全国可发';
    const provCodes = allRegions.value.map((r) => String(r.code)).filter(Boolean);
    const allowed = new Set(entries.map(([code]) => String(code)));
    if (provCodes.length && provCodes.every((code) => allowed.has(code))) return '全国可发';
    const names = entries.map(([code, cities]) => {
      const prov = regionNameOf(code);
      const cityList = Array.isArray(cities) ? cities : [];
      if (!cityList.length) return prov;
      return `${prov}（${cityList.slice(0, 5).map((c) => regionNameOf(String(c))).join('、')}${cityList.length > 5 ? '等' : ''}）`;
    });
    if (names.length === 1) return `仅发 ${names[0]}`;
    if (names.length <= 3) return `仅发 ${names.join('、')}`;
    const excluded = provCodes.filter((code) => !allowed.has(code));
    if (excluded.length && excluded.length <= 6) {
      return `全国大部分地区可发（${excluded.map(regionNameOf).join('、')}除外）`;
    }
    return `可发 ${names.length} 个省份`;
  }
  return '全国可发';
});

const promoteVisible = ref(false);
const promoteActions = computed(() => [
  { name: '复制产品推广链接', subname: productLink(), value: 'product' },
  { name: '复制店铺链接', subname: shopLink(), value: 'shop' },
  { name: '复制推广文案', subname: '标题 + 链接', value: 'text' },
]);

function productLink() {
  return `${location.origin}/site/s/${user.shopCode}/product/${props.productId}`;
}
function shopLink() {
  return `${location.origin}/site/s/${user.shopCode}`;
}

async function load() {
  if (!props.productId) return;
  loading.value = true;
  coverBroken.value = false;
  try {
    const [product] = await Promise.all([
      get('/admin/product/detail', { id: props.productId }),
      ensureRegions(),
    ]);
    p.value = product;
    await user.fetchShop();
  } catch {
    p.value = null;
  } finally {
    loading.value = false;
  }
}

function close() {
  emit('update:modelValue', false);
}

async function promote() {
  if (!user.shopCode) {
    showToast('店铺码未配置，请联系管理员');
    return;
  }
  promoteVisible.value = true;
}

async function onPromoteSelect(action: any) {
  const text =
    action.value === 'product' ? productLink()
      : action.value === 'shop' ? shopLink()
        : `${p.value?.title}\n${productLink()}`;
  promoteVisible.value = false;
  await copyText(text, '已复制');
}

/** 弹窗保持打开时切换产品（如从订单详情连点不同订单）也要重新拉数据 */
watch(
  () => props.productId,
  (v) => { if (v && props.modelValue) load(); },
);

function statusLabel(s: any) { return { 0: '草稿', 1: '上架', 2: '下架' }[Number(s)] || '未知'; }
function statusClass(s: any) {
  const v = Number(s);
  if (v === 1) return 'tag-green';
  if (v === 0) return 'tag-orange';
  return 'tag-gray';
}
</script>

<style scoped>
.psheet { display: flex; flex-direction: column; height: 100%; background: var(--bg); }
.psheet :deep(.van-nav-bar) { flex: none; }
.nav-close { font-size: 14px; color: var(--ink-2); }
.psheet-body { flex: 1; overflow-y: auto; padding: var(--gap); -webkit-overflow-scrolling: touch; }
.psheet-actions {
  flex: none;
  padding: 10px var(--card-pad) calc(10px + env(safe-area-inset-bottom));
  background: #fff;
  border-top: 1px solid var(--line);
}
.loading { padding-top: 60px; }
.bottom-space { height: 4px; }

.p-head { display: flex; gap: 12px; }
.p-cover {
  flex: none;
  display: flex; align-items: center; justify-content: center;
  width: 84px; height: 84px; overflow: hidden;
  background: var(--line-light); border-radius: 10px;
}
.p-cover img { width: 100%; height: 100%; object-fit: cover; }
.p-head-info { flex: 1; min-width: 0; }
.p-title { margin: 0; font-size: 16px; font-weight: 600; line-height: 1.4; }
.p-sub { margin: 4px 0 0; font-size: 12px; color: var(--ink-3); }
.p-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }

.p-sell { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 12px; padding-top: 12px; border-top: 1px dashed var(--line); }
.p-sell-tag {
  padding: 0 8px; border-radius: 4px;
  background: var(--brand-soft); color: var(--brand);
  font-size: 12px; line-height: 22px;
}

.grid4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin-bottom: 12px; }
.g-item { padding: 10px 6px; background: var(--bg); border-radius: 8px; text-align: center; }
.g-val { display: block; font-size: 15px; font-weight: 600; line-height: 1.3; color: var(--ink-1); }
.g-label { display: block; margin-top: 2px; font-size: 11px; color: var(--ink-3); }

.rich { font-size: 13px; color: var(--ink-2); overflow: hidden; }
.rich :deep(img) { max-width: 100%; height: auto; display: block; }
</style>
