<template>
  <div class="follow-page">
    <div class="follow-head">
      <van-tabs v-model:active="activeBucket" background="#fff" color="#165DFF" title-active-color="#165DFF" @change="reload">
        <van-tab v-for="b in buckets" :key="b.value" :name="b.value">
          <template #title>{{ b.label }}<span v-if="b.count" class="tab-count">{{ b.count }}</span></template>
        </van-tab>
      </van-tabs>
      <div v-if="canAll" class="scope-bar">
        <span class="scope-hint">共 {{ total }} 个任务</span>
        <div class="seg">
          <button type="button" class="seg-item" :class="{ on: scope === 'mine' }" @click="setScope('mine')">我的任务</button>
          <button type="button" class="seg-item" :class="{ on: scope === 'all' }" @click="setScope('all')">全部任务</button>
        </div>
      </div>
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
        <div v-for="task in list" :key="task.id" class="task-card">
          <div class="tc-head">
            <span class="mono tap" @click="copyText(task.order_no, '订单号已复制')">
              {{ task.order_no || '—' }}<van-icon v-if="task.order_no" name="description" class="ci" />
            </span>
            <span class="tag" :class="dueClass(task)">{{ dueText(task) }}</span>
          </div>
          <div class="tc-node">{{ task.node_title || task.node_key || '跟进节点' }}</div>
          <div class="tc-row">
            <span>{{ task.receiver_name || '—' }}</span>
            <span v-if="task.receiver_phone" class="mono tap" @click="copyText(task.receiver_phone, '手机号已复制')">
              {{ task.receiver_phone }}<van-icon name="description" class="ci" />
            </span>
          </div>
          <div class="tc-actions">
            <van-button size="mini" type="primary" plain @click="openTask(task)">查看订单</van-button>
            <van-button v-if="canHandle(task)" size="mini" type="primary" @click="onComplete(task)">完成</van-button>
            <van-button v-if="canHandle(task)" size="mini" plain @click="onDefer(task)">延后</van-button>
          </div>
        </div>

        <div v-if="!loading && !list.length && !refreshing" class="empty-tip">该分类下暂无任务</div>
      </van-list>
    </van-pull-refresh>

    <OrderSheet v-model="sheetVisible" :order-id="currentOrderId" @updated="reload" />
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { showConfirmDialog, showSuccessToast, showToast } from 'vant';
import { get, post } from '@/api/request';
import { copyText } from '@/utils/clipboard';
import { useUserStore } from '@/store/user';
import OrderSheet from '@/components/OrderSheet.vue';


const user = useUserStore();

const BUCKETS = [
  { label: '现在处理', value: 'current', count: 0 },
  { label: '逾期', value: 'overdue', count: 0 },
  { label: '待后回传', value: 'deferred', count: 0 },
  { label: '待分配', value: 'unassigned', count: 0 },
  { label: '已完成', value: 'completed', count: 0 },
];

const activeBucket = ref('current');
const scope = ref<'mine' | 'all'>('mine');
const canAll = computed(() => user.has('follow.view.all'));
/** 切换任务范围：我的 / 全部 */
function setScope(v: 'mine' | 'all') {
  if (scope.value === v) return;
  scope.value = v;
  reload();
}
const buckets = ref(BUCKETS.map((b) => ({ ...b })));
const list = ref<any[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = 20;
const loading = ref(false);
const finished = ref(false);
const refreshing = ref(false);
const loadError = ref(false);

function dueText(task: any) {
  if (task.status === 3 || task.status === 4) return '已完成';
  if (!task.due_at) return '未设期限';
  return `截止 ${String(task.due_at).slice(5, 16)}`;
}
function dueClass(task: any) {
  if (task.status === 3) return 'tag-green';
  if (task.status === 4) return 'tag-gray';
  if (activeBucket.value === 'overdue') return 'tag-red';
  return 'tag-blue';
}
function canHandle(task: any) {
  return user.has('follow.handle') && activeBucket.value !== 'completed' && task.status !== 3 && task.status !== 4;
}

async function fetchStats() {
  try {
    const s: any = await get('/admin/follow/stats');
    buckets.value = BUCKETS.map((b) => ({ ...b, count: Number(s?.[b.value] ?? 0) }));
  } catch {
    /* 无 follow.view 时忽略 */
  }
}

async function fetchPage() {
  loadError.value = false;
  try {
    const data: any = await get('/admin/follow/tasks', {
      bucket: activeBucket.value,
      scope: scope.value,
      page: page.value,
      pageSize,
    });
    const rows = Array.isArray(data?.list) ? data.list : [];
    if (page.value === 1) {
      list.value = rows;
      total.value = Number(data?.total ?? rows.length);
    } else {
      list.value = list.value.concat(rows);
    }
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

const sheetVisible = ref(false);
const currentOrderId = ref(0);

function openTask(task: any) {
  if (!task.order_id) return;
  currentOrderId.value = Number(task.order_id);
  sheetVisible.value = true;
}

async function onComplete(task: any) {
  try {
    await showConfirmDialog({ title: '完成节点', message: `确认完成「${task.node_title || '当前节点'}」？` });
  } catch {
    return;
  }
  try {
    await post('/admin/follow/complete', { id: task.id });
    showSuccessToast('已完成');
    reload();
    fetchStats();
  } catch (e: any) {
    showToast(e?.message || '操作失败');
  }
}

async function onDefer(task: any) {
  const minutes = 60;
  try {
    await showConfirmDialog({ title: '延后处理', message: `将任务延后 ${minutes} 分钟，可在「待后回传」里找到。` });
  } catch {
    return;
  }
  try {
    await post('/admin/follow/defer', { id: task.id, minutes });
    showSuccessToast('已延后');
    reload();
    fetchStats();
  } catch (e: any) {
    showToast(e?.message || '操作失败');
  }
}

onMounted(() => {
  fetchStats();
  loading.value = true;
  fetchPage();
});
</script>

<style scoped>
.follow-page { min-height: 100%; background: var(--bg); }
.follow-head { position: sticky; top: 0; z-index: 10; background: #fff; }
:deep(.van-tabs__wrap) { border-bottom: 1px solid var(--line); }
/* 任务范围：左侧计数 + 右侧胶囊开关 */
.scope-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 8px var(--card-pad);
  background: #fff;
  border-bottom: 1px solid var(--line-light);
}
.scope-hint { font-size: 12px; color: var(--ink-3); }
.seg {
  display: flex;
  flex: none;
  padding: 3px;
  background: #f2f3f5;
  border-radius: 8px;
}
.seg-item {
  height: 26px;
  padding: 0 12px;
  border: 0;
  border-radius: 6px;
  background: transparent;
  color: var(--ink-2);
  font-family: inherit;
  font-size: 12.5px;
  line-height: 26px;
  transition: background 0.15s, color 0.15s, box-shadow 0.15s;
}
.seg-item.on {
  background: #fff;
  color: var(--brand);
  font-weight: 500;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08);
}
.tab-count { margin-left: 3px; font-size: 10px; color: var(--ink-3); }

.task-card {
  padding: 14px var(--card-pad);
  margin: var(--gap) var(--gap) 0;
  background: #fff;
  border-radius: var(--radius);
}
.tc-head { display: flex; align-items: center; justify-content: space-between; font-size: 14px; font-weight: 600; }
.tc-node { margin-top: 6px; font-size: 13px; color: var(--ink-2); }
.tc-row { display: flex; gap: 12px; margin-top: 4px; font-size: 13px; color: var(--ink-3); }
.tc-actions { display: flex; gap: 8px; justify-content: flex-end; margin-top: 10px; }
</style>
