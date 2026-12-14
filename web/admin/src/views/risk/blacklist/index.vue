<template>
  <div class="container">
    <Breadcrumb :items="['menu.risk']" />

    <!-- 统计卡 -->
    <a-row :gutter="16" class="stat-row">
      <a-col :xs="12" :sm="8" :md="4" v-for="s in statCards" :key="s.label">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-body">
            <div class="stat-icon" :style="{ background: s.bg, color: s.color }">
              <component :is="s.icon" />
            </div>
            <div class="stat-meta">
              <div class="stat-value" :style="{ color: s.color }">{{ s.value }}</div>
              <div class="stat-label">{{ s.label }}</div>
            </div>
          </div>
        </a-card>
      </a-col>
    </a-row>

    <a-card class="general-card" :bordered="false">
      <QueryFilter
        :model="query"
        :items="queryItems"
        @search="reload"
        @reset="resetQuery"
      >
        <template #actions>
          <SavedViews module="risk" :model="query" @apply="applySavedView" />
        </template>
      </QueryFilter>
      <a-divider style="margin: 4px 0 12px 0" />

      <a-row class="toolbar" align="center">
        <a-col :span="12">
          <a-space>
            <a-button v-if="perm.has('risk.write')" type="primary" @click="openAdd">
              <template #icon><icon-plus /></template>
              新增拉黑
            </a-button>
            <a-button v-if="perm.has('risk.hits')" @click="goHits">
              <template #icon><icon-exclamation-circle /></template>
              风控命中记录
            </a-button>
          </a-space>
        </a-col>
        <a-col :span="12" class="toolbar-right">
          <span class="hint">身份证号仅存加密哈希，下单时自动拦截</span>
          <a-tooltip content="刷新">
            <div class="action-icon ml12" @click="load"><icon-refresh :size="18" /></div>
          </a-tooltip>
        </a-col>
      </a-row>

      <a-alert v-if="loadError" type="error" class="mb12">
        {{ loadError }}
        <a-button size="mini" type="text" @click="load">重新加载</a-button>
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
          <a-table-column title="ID" data-index="id" :width="80" />
          <a-table-column title="类型" :width="100" align="center">
            <template #cell="{ record }">
              <a-tag :color="typeColor(record.type)">{{ record.typeText }}</a-tag>
            </template>
          </a-table-column>
          <a-table-column title="内容（打码）" :width="200">
            <template #cell="{ record }">
              <span class="mono">{{ record.value_masked }}</span>
            </template>
          </a-table-column>
          <a-table-column title="拉黑原因" :width="240">
            <template #cell="{ record }">
              <a-tooltip v-if="record.reason" :content="record.reason">
                <span class="reason-ellipsis">{{ record.reason }}</span>
              </a-tooltip>
              <span v-else class="sub">-</span>
            </template>
          </a-table-column>
          <a-table-column title="操作人" data-index="operator" :width="110" />
          <a-table-column title="生效" :width="80" align="center">
            <template #cell="{ record }">
              <a-switch
                v-if="perm.has('risk.write')"
                :model-value="record.status === 1"
                :loading="statusChanging === record.id"
                size="small"
                @change="(v: any) => toggleStatus(record, v)"
              />
              <a-tag v-else :color="record.status === 1 ? 'red' : 'gray'" size="small">
                {{ record.status === 1 ? '拦截中' : '已解除' }}
              </a-tag>
            </template>
          </a-table-column>
          <a-table-column title="状态" :width="100" align="center">
            <template #cell="{ record }">
              <a-tag :color="record.status === 1 ? 'red' : 'gray'" size="small">
                {{ record.status === 1 ? '拦截中' : '已解除' }}
              </a-tag>
            </template>
          </a-table-column>
          <a-table-column title="拉黑时间" data-index="created_at" :width="170" />
          <a-table-column title="操作" :width="130" fixed="right" align="center">
            <template #cell="{ record }">
              <!-- 启用/解除由「生效」列的开关控制，这里只保留编辑与删除 -->
              <a-space :size="6">
                <a-button v-if="perm.has('risk.write')" size="mini" class="op-btn" @click="openEdit(record)">编辑</a-button>
                <a-button v-if="perm.has('risk.write')" size="mini" class="op-btn op-danger-btn" @click="confirmRemove(record)">删除</a-button>
              </a-space>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-card>

    <!-- 新增拉黑 -->
    <a-modal
      v-model:visible="addVisible"
      :title="form.id ? '编辑黑名单' : '新增拉黑'"
      :mask-closable="false"
      :esc-to-close="false"
      @before-ok="submitForm"
      :width="520"
    >
      <a-alert class="mb16">
        身份证号仅存加密哈希不保存明文；IP 与手机号存明文。命中后下单直接拒绝。
      </a-alert>
      <a-form :model="form" layout="vertical">
        <a-form-item label="类型" required>
          <a-radio-group v-model="form.type" type="button">
            <a-radio :value="1">手机号</a-radio>
            <a-radio :value="2">身份证</a-radio>
            <a-radio :value="3">IP</a-radio>
          </a-radio-group>
        </a-form-item>
        <a-form-item
          :label="valueLabel"
          :required="!form.id"
          field="value"
          :extra="form.id ? `当前：${form.currentMasked}；留空表示不修改` : ''"
        >
          <a-input v-model="form.value" :placeholder="form.id ? '留空表示不修改' : valuePlaceholder" allow-clear />
        </a-form-item>
        <a-form-item label="拉黑原因" field="reason">
          <a-input v-model="form.reason" placeholder="如：恶意刷单 / 资料造假" :max-length="255" allow-clear />
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue';
  import { useRouter } from 'vue-router';
  import { Message, Modal } from '@arco-design/web-vue';
  import usePermission from '@/hooks/permission';
  import SavedViews from '@/components/saved-views/index.vue';
  import {
    IconCheckCircle, IconCloseCircle, IconLock, IconIdcard, IconDesktop,
  } from '@arco-design/web-vue/es/icon';
  import { getBlacklist, addBlacklist, editBlacklist, toggleBlacklist, deleteBlacklist, BlacklistRow } from '@/api/risk';

  const list = ref<BlacklistRow[]>([]);
  const stats = ref<Record<string, number>>({});
  const loading = ref(true);
  const loadError = ref('');
  const statusChanging = ref(0);
  const router = useRouter();
  const perm = usePermission();
  const tableSize = ref<'mini' | 'small' | 'medium' | 'large'>('medium');
  const pagination = reactive({
    total: 0, current: 1, pageSize: 15,
    showTotal: true, showJumper: true, showPageSize: true,
    pageSizeOptions: [10, 15, 20, 50],
  });
  const query = reactive<Record<string, any>>({
    type: undefined, keyword: '', status: undefined,
  });

  const queryItems = computed(() => [
    { field: 'keyword', label: '关键词', type: 'input' as const, placeholder: '打码号码 / 原因' },
    {
      field: 'type', label: '类型', type: 'select' as const,
      options: [{ label: '手机号', value: 1 }, { label: '身份证', value: 2 }, { label: 'IP', value: 3 }],
    },
    {
      field: 'status', label: '状态', type: 'select' as const,
      options: [{ label: '拦截中', value: 1 }, { label: '已解除', value: 0 }],
    },
  ]);

  const statCards = computed(() => [
    { label: '黑名单总数', value: stats.value.total ?? 0, icon: IconLock, bg: 'rgba(var(--arcoblue-6), .1)', color: 'rgb(var(--arcoblue-6))' },
    { label: '拦截中', value: stats.value.active ?? 0, icon: IconCheckCircle, bg: 'rgba(var(--red-6), .1)', color: 'rgb(var(--red-6))' },
    { label: '已解除', value: stats.value.released ?? 0, icon: IconCloseCircle, bg: 'var(--color-fill-2)', color: 'var(--color-text-2)' },
    { label: '手机号', value: stats.value.phone ?? 0, icon: IconIdcard, bg: 'rgba(var(--orange-6), .1)', color: 'rgb(var(--orange-6))' },
    { label: '身份证', value: stats.value.idcard ?? 0, icon: IconIdcard, bg: 'rgba(var(--red-6), .1)', color: 'rgb(var(--red-6))' },
    { label: 'IP', value: stats.value.ip ?? 0, icon: IconDesktop, bg: 'rgba(var(--purple-6), .1)', color: 'rgb(var(--purple-6))' },
  ]);

  const addVisible = ref(false);
  const form = reactive<{
    id: number;
    type: number;
    value: string;
    reason: string;
    /** 编辑时回显的打码值（身份证存哈希，拿不到明文） */
    currentMasked: string;
  }>({ id: 0, type: 1, value: '', reason: '', currentMasked: '' });

  const valueLabel = computed(() => ({ 1: '手机号', 2: '身份证号', 3: 'IP 地址' } as Record<number, string>)[form.type] ?? '内容');
  const valuePlaceholder = computed(() => ({
    1: '11 位手机号', 2: '18 位身份证号（仅存哈希）', 3: '如 1.2.3.4',
  } as Record<number, string>)[form.type] ?? '');

  const typeColor = (t: number) => ({ 1: 'orange', 2: 'red', 3: 'purple' } as Record<number, string>)[t] ?? 'gray';

  /** 跳转风控命中记录 */
  const goHits = () => router.push('/risk/hits');

  const load = async () => {
    loading.value = true;
    loadError.value = '';
    try {
      const res = await getBlacklist({
        page: pagination.current,
        pageSize: pagination.pageSize,
        type: query.type,
        keyword: query.keyword || undefined,
        status: query.status,
      });
      list.value = res.data.list ?? [];
      pagination.total = res.data.total ?? 0;
      stats.value = (res.data as any).stats ?? {};
    } catch (e: any) {
      loadError.value = e?.message || '加载失败，请稍后重试';
      list.value = [];
      pagination.total = 0;
    } finally {
      loading.value = false;
    }
  };
  const reload = () => { pagination.current = 1; load(); };
  const onPage = (p: number) => { pagination.current = p; load(); };
  const onPageSize = (s: number) => { pagination.pageSize = s; pagination.current = 1; load(); };
  const resetQueryForm = () => {
    query.type = undefined; query.keyword = ''; query.status = undefined;
  };
  const resetQuery = () => {
    resetQueryForm();
    reload();
  };
  const applySavedView = (q: Record<string, any>) => {
    resetQueryForm();
    Object.assign(query, q || {});
    reload();
  };

  const openAdd = () => {
    form.type = 1; form.value = ''; form.reason = '';
    // 新增：清空编辑态
    form.id = 0;
    form.currentMasked = '';
    form.value = '';
    form.reason = '';
    addVisible.value = true;
  };

  /** 打开编辑：类型与原因回填，内容留空（留空 = 不修改） */
  const openEdit = (row: BlacklistRow) => {
    form.id = row.id;
    form.type = row.type;
    form.value = '';
    form.reason = row.reason ?? '';
    form.currentMasked = row.value_masked ?? '';
    addVisible.value = true;
  };

  const submitForm = async () => {
    // 新增必须填内容；编辑可留空（只改原因时不必重输证件号）
    if (!form.id && !form.value.trim()) {
      Message.warning('请填写内容');
      return false;
    }
    try {
      const res = form.id
        ? await editBlacklist({ id: form.id, type: form.type, value: form.value, reason: form.reason })
        : await addBlacklist({ type: form.type, value: form.value, reason: form.reason });
      Message.success(form.id ? `已保存：${res.data.masked}` : `已拉黑：${res.data.masked}`);
      addVisible.value = false;
      await reload();
      return true;
    } catch {
      return false;
    }
  };

  /** 开关切换：恢复拦截 / 解除拦截 */
  const toggleStatus = async (row: BlacklistRow, on: any) => {
    const next = on ? 1 : 0;
    statusChanging.value = row.id;
    try {
      await toggleBlacklist(row.id, next);
      Message.success(next === 1 ? '已恢复拦截' : '已解除拦截');
      await load();
    } finally {
      statusChanging.value = 0;
    }
  };

  const confirmRemove = (row: BlacklistRow) => {
    Modal.confirm({
      title: '彻底删除',
      content: `确认删除 ${row.value_masked} 的黑名单记录？删除后不可恢复。`,
      okButtonProps: { status: 'danger' },
      onOk: () => remove(row),
    });
  };

  const remove = async (row: BlacklistRow) => {
    await deleteBlacklist(row.id);
    Message.success('已删除');
    await load();
  };

  onMounted(load);
</script>

<script lang="ts">
  export default { name: 'Blacklist' };
</script>

<style scoped lang="less">
  // ===== 统计卡 =====
  .stat-row {
    margin-bottom: 16px;
  }

  .stat-card {
    :deep(.arco-card-body) {
      padding: 16px;
    }
  }

  .stat-body {
    display: flex;
    align-items: center;
    gap: 12px;
  }

  .stat-icon {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    width: 40px;
    height: 40px;
    font-size: 19px;
    border-radius: 10px;
  }

  .stat-meta {
    min-width: 0;
  }

  .stat-value {
    font-weight: 600;
    font-size: 22px;
    line-height: 28px;
    letter-spacing: -0.3px;
  }

  .stat-label {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    white-space: nowrap;
  }

  // ===== 工具栏 =====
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

  .action-icon {
    display: flex;
    padding: 4px;
    cursor: pointer;

    &:hover {
      color: rgb(var(--arcoblue-6));
    }
  }

  .ml12 {
    margin-left: 12px;
  }

  .mt16 {
    margin-top: 16px;
  }

  // ===== 单元格 =====
  .mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
  }

  .sub {
    color: var(--color-text-3);
  }

  .reason-ellipsis {
    display: block;
    overflow: hidden;
    color: var(--color-text-2);
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  // ===== 操作按钮（彩色胶囊）=====
  .op-btn {
    flex: 0 0 auto !important;
    width: auto !important;
    height: 26px;
    padding: 0 10px;
    color: rgb(var(--arcoblue-6)) !important;
    font-size: 13px;
    line-height: 26px;
    background: rgba(var(--arcoblue-6), 0.09) !important;
    border: none !important;
    border-radius: 4px;

    &:hover {
      color: rgb(var(--arcoblue-7)) !important;
      background: rgba(var(--arcoblue-6), 0.16) !important;
    }
  }

  .op-gray {
    color: rgb(var(--gray-9)) !important;
    background: var(--color-fill-2) !important;

    &:hover {
      color: rgb(var(--gray-10)) !important;
      background: var(--color-fill-3) !important;
    }
  }

  .op-danger-btn {
    color: rgb(var(--red-6)) !important;
    background: rgba(var(--red-6), 0.09) !important;

    &:hover {
      color: rgb(var(--red-7)) !important;
      background: rgba(var(--red-6), 0.16) !important;
    }
  }
</style>
