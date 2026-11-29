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
          <a-tooltip content="刷新">
            <div class="action-icon" @click="load"><icon-refresh :size="18" /></div>
          </a-tooltip>
        </a-col>
      </a-row>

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
          <a-divider orientation="left">请求</a-divider>
          <pre class="code-block">{{ pretty(detail.request) }}</pre>
          <a-divider orientation="left">响应</a-divider>
          <pre class="code-block">{{ pretty(detail.response) }}</pre>
        </template>
      </a-spin>
    </a-drawer>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue';
  import usePermission from '@/hooks/permission';
  import { getLogList, getLogDetail, LogRow } from '@/api/risk';
  import { getChannels, ChannelRow } from '@/api/channel';

  const perm = usePermission();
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
    try {
      const res = await getLogDetail(row.id);
      detail.value = res.data;
    } finally {
      detailLoading.value = false;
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
    if (!perm.has('channel.view')) return;
    try {
      const res = await getChannels();
      channels.value = res.data.list ?? [];
    } catch {
      /* 无渠道权限时只隐藏渠道筛选 */
    }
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
