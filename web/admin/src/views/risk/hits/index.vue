<template>
  <div class="container">
    <Breadcrumb :items="['menu.risk', 'menu.risk.hits']" />

    <!-- 概览卡 -->
    <a-row :gutter="16" class="stat-row">
      <a-col :xs="12" :sm="8" :md="6">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-label">今日命中</div>
          <div class="stat-value">{{ stats.today }}</div>
        </a-card>
      </a-col>
      <a-col :xs="12" :sm="8" :md="6">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-label">近 7 天命中</div>
          <div class="stat-value">{{ stats.week }}</div>
        </a-card>
      </a-col>
      <a-col :xs="12" :sm="8" :md="6">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-label">累计命中</div>
          <div class="stat-value">{{ stats.total }}</div>
        </a-card>
      </a-col>
      <a-col :xs="12" :sm="8" :md="6">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-label">仅记录放行→下单</div>
          <div class="stat-value">
            {{ stats.logConverted }}<em>/ {{ stats.logTotal }}</em>
          </div>
        </a-card>
      </a-col>
    </a-row>

    <a-card class="general-card" :bordered="false">
      <QueryFilter :model="queryForm" :items="queryItems" @search="reload" @reset="resetQuery" />

      <a-row class="toolbar" align="center">
        <a-col :span="12">
          <span class="hint">命中记录只读，用于调阈值与排查误伤；清理请到「系统设置 → 数据清理」</span>
        </a-col>
        <a-col :span="12" class="toolbar-right">
          <a-space>
            <a-button @click="load">
              <template #icon><icon-refresh /></template>
              刷新
            </a-button>
          </a-space>
        </a-col>
      </a-row>

      <a-table
        :data="rows"
        :loading="loading"
        :bordered="false"
        :pagination="{ current: page, pageSize, total, showTotal: true }"
        row-key="id"
        size="small"
        :scroll="{ x: 965 }"
        @page-change="onPage"
      >
        <template #columns>
          <a-table-column title="时间" data-index="created_at" :width="120">
            <template #cell="{ record }">
              <div class="cell-title">{{ String(record.created_at).slice(0, 10) }}</div>
              <div class="cell-sub">{{ String(record.created_at).slice(11, 19) }}</div>
            </template>
          </a-table-column>
          <a-table-column title="命中规则" data-index="rule_name" :width="160">
            <template #cell="{ record }">
              <div class="cell-title">{{ record.rule_name }}</div>
              <div class="cell-sub">{{ record.rule_id }}</div>
            </template>
          </a-table-column>
          <!-- 维度值都很短（手机号/IP 地址/收货地区…），强制不折行 -->
          <a-table-column title="维度" data-index="dimension" :width="100">
            <template #cell="{ record }">
              <span class="cell-nowrap">{{ record.dimension }}</span>
            </template>
          </a-table-column>
          <a-table-column title="命中值" data-index="dimensionValue" :width="135">
            <template #cell="{ record }">
              <span class="cell-mono">{{ record.dimensionValue || '-' }}</span>
            </template>
          </a-table-column>
          <a-table-column title="计数/阈值" :width="92">
            <template #cell="{ record }">
              <b :class="record.hit_count >= record.threshold ? 'cell-price' : ''">
                {{ record.hit_count }}
              </b>
              <span class="cell-sub"> / {{ record.threshold }}</span>
            </template>
          </a-table-column>
          <a-table-column title="动作" :width="92">
            <template #cell="{ record }">
              <a-tag :color="actionColor(record.action)" size="small">{{ record.actionText }}</a-tag>
            </template>
          </a-table-column>
          <a-table-column title="订单号" :width="120">
            <template #cell="{ record }">
              <span v-if="record.orderNo" class="cell-mono">{{ record.orderNo }}</span>
              <span v-else class="cell-sub">未成单</span>
            </template>
          </a-table-column>
          <a-table-column title="来源 IP" data-index="ip" :width="126">
            <template #cell="{ record }">
              <span class="cell-mono">{{ record.ip || '-' }}</span>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-card>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue';
  import axios from 'axios';

  const loading = ref(false);
  const rows = ref<any[]>([]);
  const total = ref(0);
  const page = ref(1);
  const pageSize = ref(20);

  const stats = reactive<Record<string, any>>({
    today: 0, week: 0, total: 0, logTotal: 0, logConverted: 0,
    byAction: [], byRule: [],
  });

  const queryForm = reactive<Record<string, any>>({
    keyword: '', dimension: '', action: '', dateRange: [],
  });

  const queryItems = computed(() => [
    // 不使用 primary：本页只有 4 个筛选项，全部放进网格区一行更整齐
    { field: 'keyword', label: '关键词', type: 'input', placeholder: '命中值/订单号/规则名' },
    {
      field: 'dimension', label: '维度', type: 'select',
      options: [
        { value: '手机号', label: '手机号' },
        { value: '身份证', label: '身份证' },
        { value: 'IP', label: 'IP' },
        { value: '收货人', label: '收货人' },
        { value: '收货地区', label: '收货地区' },
        { value: '产品', label: '产品' },
      ],
    },
    {
      field: 'action', label: '动作', type: 'select',
      options: [
        { value: 1, label: '拒绝' },
        { value: 2, label: '人机验证' },
        { value: 3, label: '短信验证' },
        { value: 4, label: '仅记录' },
      ],
    },
    { field: 'dateRange', label: '时间', type: 'range' },
  ]);

  const actionColor = (a: number) => {
    if (a === 1) return 'red';
    if (a === 3) return 'orange';
    if (a === 2) return 'arcoblue';
    return 'gray';
  };

  const load = async () => {
    loading.value = true;
    try {
      const params: Record<string, any> = { page: page.value, pageSize: pageSize.value };
      if (queryForm.keyword) params.keyword = queryForm.keyword;
      if (queryForm.dimension) params.dimension = queryForm.dimension;
      if (queryForm.action) params.action = queryForm.action;
      if (Array.isArray(queryForm.dateRange) && queryForm.dateRange.length === 2) {
        params.startDate = queryForm.dateRange[0];
        params.endDate = queryForm.dateRange[1];
      }
      const r = await axios.get<never, { code: number; data: any }>('/admin/risk_hit/list', { params });
      rows.value = r.data?.list ?? [];
      total.value = r.data?.total ?? 0;
      Object.assign(stats, r.data?.stats ?? {});
    } finally {
      loading.value = false;
    }
  };

  const reload = () => {
    page.value = 1;
    load();
  };

  const resetQuery = () => {
    Object.assign(queryForm, { keyword: '', dimension: '', action: '', dateRange: [] });
    reload();
  };

  const onPage = (p: number) => {
    page.value = p;
    load();
  };

  onMounted(load);
</script>

<script lang="ts">
  export default { name: 'RiskHits' };
</script>

<style scoped lang="less">
  .stat-row {
    margin-bottom: 16px;
  }

  .stat-card {
    :deep(.arco-card-body) {
      padding: 16px 18px !important;
    }
  }

  .stat-label {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  .stat-value {
    margin-top: 2px;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 24px;
    line-height: 32px;
    letter-spacing: -0.3px;
    font-variant-numeric: tabular-nums;

    em {
      margin-left: 4px;
      color: var(--color-text-3);
      font-style: normal;
      font-weight: normal;
      font-size: 13px;
    }
  }

  .toolbar {
    margin-bottom: 16px;
  }

  .toolbar-right {
    display: flex;
    align-items: center;
    justify-content: end;
  }

  .hint {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .cell-title {
    color: var(--color-text-1);
    font-size: 13px;
    line-height: 20px;
    white-space: nowrap;
  }

  .cell-sub {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 17px;
    white-space: nowrap;
  }

  .cell-mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
    white-space: nowrap;
  }

  .cell-nowrap {
    white-space: nowrap;
  }

  :deep(.arco-table-td) {
    vertical-align: middle;
    padding: 10px 12px;
  }
</style>
