<template>
  <div>
      <!-- 4 个筛选项都较窄，cellMinWidth=170 让它们并进一行（默认 210 会 3+1 折行） -->
      <QueryFilter
        :model="query"
        :items="queryItems"
        :cell-min-width="170"
        @search="reload"
        @reset="resetQuery"
      />
      <a-divider style="margin: 4px 0 12px 0" />
      <a-row style="margin-bottom: 16px">
        <a-col :span="12">
          <span class="hint">出站请求与上游回调全量记录，保留 30 天</span>
        </a-col>
        <a-col :span="12" style="display: flex; align-items: center; justify-content: end">
          <a-space :size="10" align="center">
            <a-tag v-if="debugStatus?.active" color="orange">
              调试模式 {{ countdownText }}
            </a-tag>
            <a-button
              v-if="canSensitive && !debugStatus?.active"
              size="small"
              type="outline"
              @click="openDebugStart"
            >开启调试模式</a-button>
            <a-button
              v-if="canSensitive && debugStatus?.active"
              size="small"
              status="danger"
              @click="stopDebug"
            >关闭调试</a-button>
            <a-tooltip content="刷新">
              <div class="action-icon" @click="reload"><icon-refresh :size="18" /></div>
            </a-tooltip>
          </a-space>
        </a-col>
      </a-row>

      <a-alert v-if="debugStatus?.active" type="warning" class="mb12">
        调试模式开启中：{{ debugScopeText }}，原因：{{ debugStatus.reason }}，操作人：{{ debugStatus.operator_name }}，剩余 {{ countdownText }}。
        仅调试期间新产生的日志会额外保存加密原始报文（24 小时后自动清理），base64 图片只记录大小与哈希摘要。
      </a-alert>

      <a-table
        :data="list"
        :loading="loading"
        row-key="id"
        :pagination="pagination"
        :bordered="false"
        :size="tableSize"
        :scroll="{ x: '100%' }"
        @page-change="onPage"
        @page-size-change="onPageSize"
      >
        <template #columns>
          <a-table-column title="ID" data-index="id" :width="70" />
          <a-table-column title="渠道" data-index="channelName" :width="120" />
          <a-table-column title="方向" :width="110">
            <template #cell="{ record }">
              <a-tag :color="record.direction === 1 ? 'arcoblue' : 'green'">{{ record.directionText }}</a-tag>
            </template>
          </a-table-column>
          <a-table-column title="接口路径" :width="220">
            <template #cell="{ record }">
              <span class="mono">{{ record.api_path }}</span>
            </template>
          </a-table-column>
          <a-table-column title="耗时" :width="95">
            <template #cell="{ record }">
              <span v-if="record.cost_ms !== null" class="nowrap">{{ record.cost_ms }} ms</span>
              <span v-else class="sub">-</span>
            </template>
          </a-table-column>
          <a-table-column title="来源 IP" data-index="source_ip" :width="130" />
          <a-table-column title="请求内容">
            <template #cell="{ record }">
              <a-typography-text class="preview" ellipsis>{{ record.request_preview || '-' }}</a-typography-text>
            </template>
          </a-table-column>
          <a-table-column title="时间" data-index="created_at" :width="170" />
          <a-table-column title="操作" :width="90" fixed="right">
            <template #cell="{ record }">
              <a-button size="mini" @click="openDetail(record)">查看</a-button>
            </template>
          </a-table-column>
        </template>
      </a-table>

    <a-drawer v-model:visible="detailVisible" width="680px" title="日志详情" :footer="false">
      <a-spin :loading="detailLoading" style="width: 100%">
        <template v-if="detail">
          <a-descriptions :column="2" size="medium">
            <a-descriptions-item label="渠道">{{ detail.channelName }}</a-descriptions-item>
            <a-descriptions-item label="方向">{{ detail.directionText }}</a-descriptions-item>
            <a-descriptions-item label="接口">{{ detail.api_path }}</a-descriptions-item>
            <a-descriptions-item label="耗时">{{ detail.cost_ms !== null ? detail.cost_ms + 'ms' : '-' }}</a-descriptions-item>
            <a-descriptions-item label="来源 IP">{{ detail.source_ip || '-' }}</a-descriptions-item>
            <a-descriptions-item label="时间">{{ detail.created_at }}</a-descriptions-item>
          </a-descriptions>
          <div class="detail-actions">
            <a-space>
              <a-tag v-if="detail.hasDebug" color="orange" size="small">调试原文可用</a-tag>
              <a-tag v-else size="small">仅脱敏日志</a-tag>
              <a-button
                v-if="detail.hasDebug && canSensitive"
                size="small"
                type="primary"
                :loading="rawLoading"
                @click="toggleRaw"
              >{{ rawMode ? '返回脱敏日志' : '查看原始报文' }}</a-button>
            </a-space>
          </div>
          <a-alert v-if="rawMode" type="warning" class="mb12">
            当前显示原始报文（含敏感信息），本次查看已写入审计日志；原文将在 {{ rawPayload?.expires_at || '-' }} 自动清除。
          </a-alert>
          <a-divider orientation="left">{{ rawMode ? '原始请求' : '请求（脱敏）' }}</a-divider>
          <pre class="code-block">{{ pretty(rawMode ? rawPayload?.request : detail.request) }}</pre>
          <a-divider orientation="left">{{ rawMode ? '原始响应' : '响应（脱敏）' }}</a-divider>
          <pre class="code-block">{{ pretty(rawMode ? rawPayload?.response : detail.response) }}</pre>
        </template>
      </a-spin>
    </a-drawer>

    <a-modal
      v-model:visible="debugModal"
      title="开启渠道日志调试模式"
      :width="520"
      :footer="false"
      :mask-closable="false"
    >
      <a-alert type="warning" class="mb12">
        调试模式下仅在有效期内为新产生的日志额外保存加密原始报文；普通日志仍保持脱敏。
        base64 证件照永不保存原文，只记录大小与哈希摘要。查看原文需要「查看上游日志原始报文」权限并记审计。
      </a-alert>
      <a-form :model="debugForm" layout="vertical">
        <a-form-item label="调试范围">
          <a-select v-model="debugForm.channelId">
            <a-option :value="0">全部渠道（含支付/物流公共回调）</a-option>
            <a-option v-for="c in channels" :key="c.id" :value="c.id">
              {{ c.name }}（{{ c.code }}）
            </a-option>
          </a-select>
        </a-form-item>
        <a-form-item label="持续时长">
          <a-radio-group v-model="debugForm.minutes" type="button">
            <a-radio :value="10">10 分钟</a-radio>
            <a-radio :value="30">30 分钟</a-radio>
            <a-radio :value="60">60 分钟</a-radio>
            <a-radio :value="120">120 分钟</a-radio>
          </a-radio-group>
        </a-form-item>
        <a-form-item label="调试原因" required>
          <a-input
            v-model="debugForm.reason"
            :max-length="200"
            show-word-limit
            placeholder="如：排查号码之家提单 422 字段错误"
          />
        </a-form-item>
      </a-form>
      <div class="modal-footer">
        <a-space>
          <a-button @click="debugModal = false">取消</a-button>
          <a-button type="primary" :loading="debugStarting" @click="submitDebugStart">开启调试</a-button>
        </a-space>
      </div>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import usePermission from '@/hooks/permission';
  import {
    getLogList, getLogDetail, LogRow,
    getChannelLogDebugStatus, startChannelLogDebug, stopChannelLogDebug, getChannelLogDebugPayload,
  } from '@/api/risk';
  import { getChannels, ChannelRow } from '@/api/channel';

  const perm = usePermission();
  const canSensitive = computed(() => perm.has('channel.log_sensitive'));
  const list = ref<LogRow[]>([]);
  const channels = ref<ChannelRow[]>([]);
  const loading = ref(true);
  const tableSize = ref<'mini' | 'small' | 'medium' | 'large'>('medium');
  const pagination = reactive({
    total: 0, current: 1, pageSize: 20,
    showTotal: true, showJumper: true, showPageSize: true,
    pageSizeOptions: [10, 20, 50],
  });
  const query = reactive<Record<string, any>>({
    channelId: undefined, direction: undefined, apiPath: '', dateRange: [],
  });

  const queryItems = computed(() => {
    const items = [
      {
        field: 'channelId', label: '渠道', type: 'select' as const,
        options: channels.value.map((c) => ({ label: c.name, value: c.id })),
      },
      {
        field: 'direction', label: '方向', type: 'select' as const,
        options: [{ label: '出站请求', value: 1 }, { label: '入站回调', value: 2 }],
      },
      { field: 'apiPath', label: '接口路径', type: 'input' as const, placeholder: '如 selectProduct' },
      { field: 'dateRange', label: '时间范围', type: 'range' as const },
    ];
    return items.filter((item) => item.field !== 'channelId' || perm.has('channel.view'));
  });

  const detailVisible = ref(false);
  const detailLoading = ref(false);
  const detail = ref<Record<string, any> | null>(null);
  const rawMode = ref(false);
  const rawLoading = ref(false);
  const rawPayload = ref<Record<string, any> | null>(null);

  /* ---------------- 受控调试模式 ---------------- */
  const debugStatus = ref<Record<string, any> | null>(null);
  const debugDeadline = ref(0);
  const nowTick = ref(Date.now());
  const debugModal = ref(false);
  const debugStarting = ref(false);
  const debugForm = reactive({ channelId: 0, minutes: 30, reason: '' });
  let tickTimer: number | undefined;
  let statusRefreshing = false;

  const countdownText = computed(() => {
    const left = Math.max(0, Math.floor((debugDeadline.value - nowTick.value) / 1000));
    const m = Math.floor(left / 60);
    const sec = left % 60;
    return `${String(m).padStart(2, '0')}:${String(sec).padStart(2, '0')}`;
  });
  const debugScopeText = computed(() => {
    if (!debugStatus.value) return '';
    return Number(debugStatus.value.channel_id) > 0
      ? `渠道：${debugStatus.value.channel_name || '#' + debugStatus.value.channel_id}`
      : '全部渠道';
  });

  const applyDebugStatus = (data: Record<string, any> | null) => {
    debugStatus.value = data;
    debugDeadline.value = data?.active
      ? Date.now() + Math.max(0, Number(data.remaining_seconds || 0)) * 1000
      : 0;
  };
  const loadDebugStatus = async () => {
    if (statusRefreshing) return;
    statusRefreshing = true;
    try {
      const res = await getChannelLogDebugStatus();
      applyDebugStatus(res.data);
    } catch {
      /* 无权限或接口异常不影响日志列表 */
    } finally {
      statusRefreshing = false;
    }
  };
  const openDebugStart = () => {
    debugForm.channelId = 0;
    debugForm.minutes = 30;
    debugForm.reason = '';
    debugModal.value = true;
  };
  const submitDebugStart = async () => {
    const reason = debugForm.reason.trim();
    if (reason.length < 2) {
      Message.warning('请填写调试原因（至少 2 个字）');
      return;
    }
    debugStarting.value = true;
    try {
      const res = await startChannelLogDebug({
        channel_id: Number(debugForm.channelId) || 0,
        minutes: Number(debugForm.minutes) || 30,
        reason,
      });
      applyDebugStatus(res.data);
      debugModal.value = false;
      Message.success('调试模式已开启，仅对开启后新产生的日志生效');
    } catch (e: any) {
      Message.error(e?.response?.data?.msg || e?.message || '开启调试模式失败');
    } finally {
      debugStarting.value = false;
    }
  };
  const stopDebug = async () => {
    try {
      const res = await stopChannelLogDebug();
      applyDebugStatus(res.data);
      Message.success('调试模式已关闭');
    } catch (e: any) {
      Message.error(e?.response?.data?.msg || e?.message || '关闭调试模式失败');
    }
  };

  const load = async () => {
    loading.value = true;
    try {
      const res = await getLogList({
        page: pagination.current,
        pageSize: pagination.pageSize,
        channelId: query.channelId,
        direction: query.direction,
        apiPath: query.apiPath || undefined,
        dateStart: query.dateRange?.[0],
        dateEnd: query.dateRange?.[1],
      });
      list.value = res.data.list ?? [];
      pagination.total = res.data.total ?? 0;
    } finally {
      loading.value = false;
    }
  };
  const reload = () => { pagination.current = 1; load(); };
  const onPage = (p: number) => { pagination.current = p; load(); };
  const onPageSize = (s: number) => { pagination.pageSize = s; pagination.current = 1; load(); };
  const resetQuery = () => {
    query.channelId = undefined; query.direction = undefined; query.apiPath = '';
    query.dateRange = [];
    reload();
  };

  const openDetail = async (row: LogRow) => {
    detailVisible.value = true;
    detailLoading.value = true;
    rawMode.value = false;
    rawPayload.value = null;
    try {
      const res = await getLogDetail(row.id);
      detail.value = res.data;
    } finally {
      detailLoading.value = false;
    }
  };

  const toggleRaw = async () => {
    if (rawMode.value) {
      rawMode.value = false;
      return;
    }
    if (!detail.value?.id) return;
    rawLoading.value = true;
    try {
      const res = await getChannelLogDebugPayload(Number(detail.value.id));
      rawPayload.value = res.data;
      rawMode.value = true;
    } catch (e: any) {
      Message.error(e?.response?.data?.msg || e?.message || '获取原始报文失败');
    } finally {
      rawLoading.value = false;
    }
  };

  const pretty = (v: any) => {
    if (v === null || v === undefined || v === '') return '（空）';
    if (typeof v === 'string') {
      try { return JSON.stringify(JSON.parse(v), null, 2); } catch { return v; }
    }
    return JSON.stringify(v, null, 2);
  };

  onMounted(async () => {
    await load();
    await loadDebugStatus();
    tickTimer = window.setInterval(() => {
      nowTick.value = Date.now();
      if (debugStatus.value?.active && debugDeadline.value > 0 && nowTick.value >= debugDeadline.value) {
        void loadDebugStatus();
        void load();
      }
    }, 1000);
    if (!perm.has('channel.view') && !perm.has('product.import')) return;
    try {
      const res = await getChannels();
      channels.value = res.data.list ?? [];
    } catch {
      /* 无渠道权限时只隐藏渠道筛选 */
    }
  });

  onBeforeUnmount(() => {
    if (tickTimer) window.clearInterval(tickTimer);
  });
</script>

<script lang="ts">
  export default { name: 'ChannelLogTable' };
</script>

<style scoped lang="less">
  .query-form {
    :deep(.arco-form-item) { margin-bottom: 16px; }
    :deep(.arco-form-item-label-col) { padding-bottom: 4px; }
  }
  .action-icon {
    display: flex;
    align-items: center;
    margin-left: 12px;
    color: var(--color-text-2);
    cursor: pointer;

    &:hover { color: rgb(var(--arcoblue-6)); }
  }
  .hint { color: var(--color-text-3); font-size: 12px; }
  .mono { font-family: 'SF Mono', Menlo, Consolas, monospace; font-size: 12px; }
  .sub { color: var(--color-text-3); }
  .nowrap { white-space: nowrap; }
  .preview { font-size: 12px; color: var(--color-text-2); }
  .detail-actions {
    margin: 4px 0 12px;
  }
  .modal-footer {
    display: flex;
    justify-content: flex-end;
    margin-top: 16px;
  }
  .code-block {
    padding: 12px;
    margin: 0;
    overflow: auto;
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 12px;
    line-height: 1.6;
    background: var(--color-fill-1);
    border-radius: 4px;
    white-space: pre-wrap;
    word-break: break-all;
  }
</style>
