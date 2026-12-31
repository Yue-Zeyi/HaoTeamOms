<template>
  <div class="container">
    <Breadcrumb :items="['menu.sales']" />

    <!-- 统计卡（与风控/渠道页一致：位于筛选区上方） -->
    <a-row :gutter="16" class="stat-row">
      <a-col :xs="12" :sm="8" :md="6" :lg="6" v-for="s in statCards" :key="s.label">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-body">
            <div class="stat-icon" :style="{ background: s.bg, color: s.color }">
              <component :is="s.icon" />
            </div>
            <div class="stat-meta">
              <div class="stat-value" :style="{ color: s.valueColor || undefined }">{{ s.value }}</div>
              <div class="stat-label">{{ s.label }}</div>
            </div>
          </div>
        </a-card>
      </a-col>
    </a-row>

    <a-card class="general-card" :bordered="false">
      <QueryFilter :model="queryForm" :items="queryItems" @search="onSearch" @reset="resetQuery" />
      <a-divider style="margin: 4px 0 12px 0" />

      <a-row class="toolbar" align="center">
        <a-col :span="12">
          <a-space>
            <a-button v-if="perm.has('sales.write')" type="primary" @click="openCreate">
              <template #icon><icon-plus /></template>
              新增渠道
            </a-button>
          </a-space>
        </a-col>
        <a-col :span="12" class="toolbar-right">
          <span class="hint">销售渠道用于区分投放平台，与用户店铺链接（/site/s/…）可自由组合</span>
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
        :pagination="{ total, current: page, pageSize, showTotal: true }"
        :bordered="false"
        row-key="id"
        :scroll="{ x: 1520 }"
        @page-change="onPageChange"
      >
        <template #columns>
          <a-table-column title="渠道" :width="210" fixed="left">
            <template #cell="{ record }">
              <div class="ch-name">{{ record.name }}</div>
              <div class="ch-sub">
                <a-tag v-if="record.platform" size="small" :color="platformColor(record.platform)">{{ record.platform_text }}</a-tag>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="推广标识" :width="120">
            <template #cell="{ record }">
              <span class="code-chip">{{ record.code }}</span>
            </template>
          </a-table-column>

          <a-table-column title="推广链接" :width="150">
            <template #cell="{ record }">
              <button class="copy-btn" @click="copyLink(record)">
                <icon-copy /> 复制链接
              </button>
            </template>
          </a-table-column>

          <a-table-column title="负责人" :width="120">
            <template #cell="{ record }">
              <span v-if="record.owner_name" class="cell-main">{{ record.owner_name }}</span>
              <span v-else class="cell-sub">未指定</span>
            </template>
          </a-table-column>

          <a-table-column title="累计订单" :width="100" align="right">
            <template #cell="{ record }">
              <span class="num">{{ record.total_orders }}</span>
            </template>
          </a-table-column>

          <a-table-column title="本月订单" :width="100" align="right">
            <template #cell="{ record }">
              <span class="num">{{ record.month_orders }}</span>
            </template>
          </a-table-column>

          <a-table-column v-if="perm.has('order.commission_view')" title="本月佣金" :width="120" align="right">
            <template #cell="{ record }">
              <span class="price">¥{{ moneyText(record.month_commission) }}</span>
            </template>
          </a-table-column>

          <a-table-column v-if="perm.has('order.commission_view')" title="累计佣金" :width="120" align="right">
            <template #cell="{ record }">
              <span class="price">¥{{ moneyText(record.total_commission) }}</span>
            </template>
          </a-table-column>

          <a-table-column title="备注" :width="180">
            <template #cell="{ record }">
              <a-tooltip v-if="record.remark" :content="record.remark">
                <span class="remark">{{ record.remark }}</span>
              </a-tooltip>
              <span v-else class="cell-sub">—</span>
            </template>
          </a-table-column>

          <a-table-column title="启用" :width="80" align="center">
            <template #cell="{ record }">
              <a-switch
                v-if="perm.has('sales.write') && !record.is_openapi_linked"
                :model-value="record.status === 1"
                size="small"
                @change="(v: string | number | boolean) => toggleStatus(record, Boolean(v))"
              />
              <a-tooltip v-else-if="record.is_openapi_linked" content="由开放 API 应用自动创建，请在「开放 API」中启停">
                <a-tag :color="record.status === 1 ? 'green' : 'gray'" size="small">
                  {{ record.status === 1 ? '启用' : '停用' }}
                </a-tag>
              </a-tooltip>
              <a-tag v-else :color="record.status === 1 ? 'green' : 'gray'" size="small">
                {{ record.status === 1 ? '启用' : '停用' }}
              </a-tag>
            </template>
          </a-table-column>

          <a-table-column title="操作" :width="200" fixed="right" align="center">
            <template #cell="{ record }">
              <a-space :size="6">
                <button class="op-btn op-green" @click="openAnalytics(record)">分析</button>
                <button v-if="perm.has('sales.write') && !record.is_openapi_linked" class="op-btn" @click="openEdit(record)">编辑</button>
                <button v-if="perm.has('sales.del') && !record.is_openapi_linked" class="op-btn op-danger-btn" @click="removeChannel(record)">删除</button>
                <a-tooltip v-if="record.is_openapi_linked" content="由开放 API 应用自动创建，请在「开放 API」中管理">
                  <a-tag size="small" color="purple">API 自动创建</a-tag>
                </a-tooltip>
              </a-space>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-card>

    <!-- ============ 新建/编辑抽屉 ============ -->
    <a-drawer v-model:visible="drawerVisible" :width="520" :title="form.id ? '编辑销售渠道' : '新增销售渠道'" :mask-closable="false" :esc-to-close="false" unmount-on-close @cancel="drawerVisible = false">
      <a-form :model="form" layout="vertical">
        <a-form-item label="渠道名称" field="name" required extra="如「小红书-官方号」「抖音-达人A」">
          <a-input v-model="form.name" placeholder="请输入渠道名称" :max-length="50" show-word-limit />
        </a-form-item>

        <a-form-item
          label="推广标识"
          field="code"
          :extra="form.id ? '创建后不可修改（已用于历史归因与已发出的链接）' : '留空自动生成，如 xhs001；只能小写字母/数字/下划线/短横线'"
        >
          <a-input v-model="form.code" :disabled="!!form.id" placeholder="留空自动生成" :max-length="32" show-word-limit>
            <template v-if="form.code" #prefix>/c/</template>
          </a-input>
        </a-form-item>

        <a-form-item label="平台" field="platform" extra="可直接输入自定义平台，或点下方快捷标签">
          <div class="platform-field">
            <a-input v-model="form.platform" placeholder="如 小红书 / 抖音，也可自定义" :max-length="20" allow-clear />
            <div class="platform-chips">
              <button
                v-for="p in platforms"
                :key="p"
                type="button"
                class="p-chip"
                :class="{ active: form.platform === p }"
                @click="form.platform = p"
              >
                {{ p }}
              </button>
            </div>
          </div>
        </a-form-item>

        <a-form-item label="负责人" field="owner_id" extra="仅用于业绩归属，不影响下单">
          <a-select v-model="form.owner_id" placeholder="选择负责人" allow-clear>
            <a-option v-for="u in owners" :key="u.id" :value="u.id">{{ u.name }}（{{ u.username }}）</a-option>
          </a-select>
        </a-form-item>

        <a-form-item label="备注" field="remark">
          <a-textarea v-model="form.remark" :auto-size="{ minRows: 2, maxRows: 4 }" placeholder="如 主推账号、合作方式" :max-length="255" />
        </a-form-item>

        <a-row :gutter="16">
          <a-col :span="12">
            <a-form-item label="状态" field="status">
              <a-switch v-model="form.status" :checked-value="1" :unchecked-value="0" />
              <span class="switch-hint">{{ form.status === 1 ? '启用中' : '已停用' }}</span>
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item label="排序" field="sort" extra="数值越大越靠前">
              <a-input-number v-model="form.sort" :min="0" :max="9999" style="width: 100%" />
            </a-form-item>
          </a-col>
        </a-row>

        <div class="code-preview">
          完整推广链接按「负责人店铺码 + 渠道码」生成，需先在渠道上绑定负责人；保存后可在列表复制。
        </div>

        <a-alert type="info" class="mt16">
          归因为<strong>实时</strong>：用户从哪个链接进来下单，就归属哪个渠道，不记录缓存、不设有效期。
        </a-alert>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerVisible = false">取消</a-button>
          <a-button type="primary" :loading="saving" @click="submit">保存</a-button>
        </a-space>
      </template>
    </a-drawer>

    <SalesAnalyticsDrawer
      v-model:visible="analyticsVisible"
      :sales-id="analyticsId"
      :channel-name="analyticsName"
    />
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import usePermission from '@/hooks/permission';
  import {
    IconPlus, IconRefresh, IconShareAlt, IconCopy, IconApps, IconUserGroup, IconThunderbolt,
  } from '@arco-design/web-vue/es/icon';
  import {
    getSalesList, saveSales, toggleSalesStatus, deleteSales, SalesChannel, SalesListData,
  } from '@/api/admin';
  import { getAdminList } from '@/api/admin';
  import { moneyShort } from '@/utils';
  import SalesAnalyticsDrawer from '@/components/sales-analytics-drawer/index.vue';

  /* ---------------- 列表 ---------------- */
  const perm = usePermission();

  const analyticsVisible = ref(false);
  const analyticsId = ref(0);
  const analyticsName = ref('');
  const openAnalytics = (row: SalesChannel) => {
    analyticsId.value = row.id;
    analyticsName.value = row.name;
    analyticsVisible.value = true;
  };

  const loading = ref(false);
  const loadError = ref('');
  const list = ref<SalesChannel[]>([]);
  const total = ref(0);
  const page = ref(1);
  const pageSize = ref(20);
  const stats = ref<SalesListData['stats']>({ total: 0, enabled: 0, month_orders: 0, month_commission: 0 });
  const platforms = ref<string[]>([]);
  /** 筛选下拉：预设 + 列表里出现过的自定义平台，去重 */
  const platformFilterOptions = computed(() => {
    const set = new Set<string>(platforms.value);
    list.value.forEach((r) => { if (r.platform) set.add(r.platform); });
    return Array.from(set).map((p) => ({ value: p, label: p }));
  });

  /** 模板已写 ¥，这里只输出缩写后的数字 */
  const moneyText = (v: any) => moneyShort(v, { prefix: '' });

  const queryForm = reactive({ keyword: '', platform: '', status: undefined as string | undefined });
  const queryItems = computed(() => [
    { field: 'keyword', label: '关键词', type: 'input' as const, placeholder: '渠道名称/标识' },
    {
      field: 'platform',
      label: '平台',
      type: 'select' as const,
      placeholder: '平台',
      options: platformFilterOptions.value,
    },
    {
      field: 'status',
      label: '状态',
      type: 'select' as const,
      placeholder: '状态',
      options: [
        { value: '1', label: '启用' },
        { value: '0', label: '停用' },
      ],
    },
  ]);

  const statCards = computed(() => [
    { label: '渠道总数', value: stats.value.total, icon: IconApps, bg: 'rgba(var(--arcoblue-6), .1)', color: 'rgb(var(--arcoblue-6))', valueColor: '' },
    { label: '启用中', value: stats.value.enabled, icon: IconThunderbolt, bg: 'rgba(var(--green-6), .1)', color: 'rgb(var(--green-6))', valueColor: '' },
    { label: '本月归因订单', value: stats.value.month_orders, icon: IconShareAlt, bg: 'rgba(var(--purple-6), .1)', color: 'rgb(var(--purple-6))', valueColor: '' },
    ...(perm.has('order.commission_view') ? [
      { label: '本月归因佣金', value: `¥${moneyText(stats.value.month_commission)}`, icon: IconUserGroup, bg: 'rgba(var(--red-6), .1)', color: 'rgb(var(--red-6))', valueColor: 'rgb(var(--red-6))' },
    ] : []),
  ]);


  const onSearch = () => {
    page.value = 1;
    load();
  };

  const resetQuery = () => {
    queryForm.keyword = '';
    queryForm.platform = '';
    queryForm.status = undefined;
    page.value = 1;
    load();
  };
  const onPageChange = (p: number) => {
    page.value = p;
    load();
  };

  const load = async () => {
    loading.value = true;
    loadError.value = '';
    try {
      const res = await getSalesList({
        keyword: queryForm.keyword || undefined,
        platform: queryForm.platform || undefined,
        status: queryForm.status,
        page: page.value,
        pageSize: pageSize.value,
      });
      list.value = res.data.list;
      total.value = res.data.total;
      stats.value = res.data.stats;
      platforms.value = res.data.platforms;
    } catch (e: any) {
      loadError.value = e?.message || '加载失败，请稍后重试';
      list.value = [];
      total.value = 0;
    } finally {
      loading.value = false;
    }
  };

  const platformColor = (p: string | null) =>
    ({
      小红书: 'red', 抖音: 'gray', 快手: 'orange', 微信: 'green',
      视频号: 'lime', B站: 'blue', 知乎: 'arcoblue', 微博: 'gold',
    } as Record<string, string>)[p ?? ''] ?? 'gray';

  /* ---------------- 复制链接 ---------------- */
  const copyLink = async (row: SalesChannel) => {
    if (!row.full_url) {
      Message.warning('该渠道未绑定负责人，暂无完整推广链接');
      return;
    }
    try {
      await navigator.clipboard.writeText(row.full_url);
      Message.success(`已复制：${row.full_url}`);
    } catch {
      // 兜底：部分浏览器 http 下无 clipboard API
      const ta = document.createElement('textarea');
      ta.value = row.full_url;
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
      Message.success('已复制推广链接');
    }
  };

  /* ---------------- 负责人候选 ---------------- */
  const owners = ref<Array<{ id: number; name: string; username: string }>>([]);
  const loadOwners = async () => {
    if (!perm.has('admin.view')) return;
    try {
      const all: any[] = [];
      for (let page = 1; page <= 100; page += 1) {
        const res: any = await getAdminList({ page, pageSize: 100 });
        const rows = res.data?.list ?? [];
        all.push(...rows);
        if (all.length >= Number(res.data?.total ?? 0) || rows.length < 100) break;
      }
      owners.value = all
        .filter((u) => u.status === 1)
        .map((u) => ({ id: u.id, name: u.name, username: u.username }));
    } catch {
      /* 无 admin.view 权限时静默（负责人非必填） */
    }
  };

  /* ---------------- 新建/编辑 ---------------- */
  const drawerVisible = ref(false);
  const saving = ref(false);
  const form = reactive({
    id: 0,
    code: '',
    name: '',
    platform: '',
    owner_id: undefined as number | undefined,
    remark: '',
    status: 1,
    sort: 0,
  });

  const resetForm = () => {
    form.id = 0;
    form.code = '';
    form.name = '';
    form.platform = '';
    form.owner_id = undefined;
    form.remark = '';
    form.status = 1;
    form.sort = 0;
  };

  const openCreate = () => {
    resetForm();
    drawerVisible.value = true;
  };

  const openEdit = (row: SalesChannel) => {
    form.id = row.id;
    form.code = row.code;
    form.name = row.name;
    form.platform = row.platform ?? '';
    form.owner_id = row.owner_id ?? undefined;
    form.remark = row.remark ?? '';
    form.status = row.status;
    form.sort = row.sort;
    drawerVisible.value = true;
  };

  const submit = async () => {
    if (!form.name.trim()) {
      Message.warning('请填写渠道名称');
      return;
    }
    saving.value = true;
    try {
      await saveSales({
        id: form.id,
        name: form.name,
        code: form.id ? form.code : (form.code || undefined),
        platform: form.platform,
        owner_id: form.owner_id,
        remark: form.remark,
        status: form.status,
        sort: form.sort,
      });
      Message.success(form.id ? '已保存' : '渠道已创建');
      drawerVisible.value = false;
      load();
    } catch (e: any) {
      Message.error(e?.response?.data?.msg || e?.message || '保存失败');
    } finally {
      saving.value = false;
    }
  };

  const toggleStatus = async (row: SalesChannel, on: boolean) => {
    try {
      await toggleSalesStatus(row.id, on ? 1 : 0);
      row.status = on ? 1 : 0;
      Message.success(on ? '已启用' : '已停用（该渠道新订单不再归因）');
    } catch (e: any) {
      Message.error(e?.response?.data?.msg || e?.message || '操作失败');
    }
  };

  const removeChannel = (row: SalesChannel) => {
    Modal.warning({
      title: '删除销售渠道',
      content: `确认删除「${row.name}」？已产生订单的渠道无法删除，请改用停用。`,
      hideCancel: false,
      okText: '确认删除',
      cancelText: '取消',
      onOk: async () => {
        try {
          await deleteSales(row.id);
          Message.success('已删除');
          load();
        } catch (e: any) {
          Message.error(e?.response?.data?.msg || e?.message || '删除失败');
        }
      },
    });
  };

  onMounted(() => {
    load();
    loadOwners();
  });
</script>

<script lang="ts">
  export default { name: 'SalesList' };
</script>

<style scoped lang="less">
  .stat-row {
    margin-bottom: 16px;
  }

  .stat-card {
    :deep(.arco-card-body) {
      padding: 16px !important;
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
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 22px;
    line-height: 28px;
    letter-spacing: -0.3px;
    font-variant-numeric: tabular-nums;
  }

  .stat-label {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    white-space: nowrap;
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

  .ml12 {
    margin-left: 12px;
  }

  .ch-name {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    line-height: 19px;
  }

  .ch-sub {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-top: 2px;
  }

  .code-chip {
    display: inline-block;
    padding: 1px 7px;
    color: var(--color-text-2);
    font-size: 12px;
    font-family: Menlo, Consolas, monospace;
    background: var(--color-fill-2);
    border-radius: 4px;
  }

  .copy-btn {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    height: 26px;
    padding: 0 10px;
    color: rgb(var(--arcoblue-6));
    font-size: 12.5px;
    background: rgba(var(--arcoblue-6), 0.09);
    border: none;
    border-radius: 4px;
    cursor: pointer;

    &:hover {
      background: rgba(var(--arcoblue-6), 0.16);
    }
  }

  .cell-main {
    color: var(--color-text-1);
    font-size: 13px;
  }

  .cell-sub {
    color: var(--color-text-3);
    font-size: 12.5px;
  }

  .num {
    color: var(--color-text-1);
    font-size: 13px;
    font-variant-numeric: tabular-nums;
  }

  .price {
    color: rgb(var(--red-6));
    font-weight: 500;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
  }

  .remark {
    display: block;
    overflow: hidden;
    color: var(--color-text-2);
    font-size: 12.5px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .action-icon {
    display: flex;
    margin-left: 12px;
    color: var(--color-text-2);
    cursor: pointer;

    &:hover {
      color: rgb(var(--primary-6));
    }
  }

  .op-btn {
    height: 26px;
    padding: 0 10px;
    color: rgb(var(--arcoblue-6)) !important;
    font-size: 13px;
    line-height: 26px;
    background: rgba(var(--arcoblue-6), 0.09) !important;
    border: none !important;
    border-radius: 4px;
    cursor: pointer;

    &:hover {
      background: rgba(var(--arcoblue-6), 0.16) !important;
    }
  }

  .op-green {
    color: rgb(var(--green-6)) !important;
    background: rgba(var(--green-6), 0.09) !important;

    &:hover {
      background: rgba(var(--green-6), 0.16) !important;
    }
  }

  .op-danger-btn {
    color: rgb(var(--red-6)) !important;
    background: rgba(var(--red-6), 0.09) !important;

    &:hover {
      background: rgba(var(--red-6), 0.16) !important;
    }

    &:disabled {
      color: var(--color-text-4) !important;
      background: var(--color-fill-2) !important;
      cursor: not-allowed;
    }
  }

  // 平台输入 + 快捷标签（纵向排列，避免被 form-item 的 flex 挤到同一行）
  .platform-field {
    display: flex;
    flex-direction: column;
    width: 100%;
  }

  .platform-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 8px;
  }

  :deep(.arco-form-item-content) {
    flex-wrap: wrap;
  }

  .p-chip {
    height: 26px;
    padding: 0 10px;
    color: var(--color-text-2);
    font-size: 12px;
    background: var(--color-fill-2);
    border: 1px solid transparent;
    border-radius: 13px;
    cursor: pointer;
    transition: all 0.15s;

    &:hover {
      color: rgb(var(--arcoblue-6));
      background: rgba(var(--arcoblue-6), 0.08);
    }

    &.active {
      color: rgb(var(--arcoblue-6));
      font-weight: 500;
      background: rgba(var(--arcoblue-6), 0.1);
      border-color: rgba(var(--arcoblue-6), 0.4);
    }
  }

  .switch-hint {
    margin-left: 8px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .code-preview {
    padding: 10px 12px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    background: var(--color-fill-1);
    border-radius: 6px;
    word-break: break-all;

    span {
      color: rgb(var(--arcoblue-6));
      font-family: Menlo, Consolas, monospace;
    }
  }
</style>
