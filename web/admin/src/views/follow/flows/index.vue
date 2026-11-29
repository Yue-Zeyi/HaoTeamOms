<template>
  <div class="container" :class="{ 'is-embedded': embedded }">
    <Breadcrumb v-if="!embedded" :items="['menu.follow.flows']" />
    <a-card class="general-card">
      <QueryFilter :model="queryForm" :items="queryItems" @search="load" @reset="resetQuery" />
      <a-divider style="margin: 4px 0 12px 0" />

      <a-row class="toolbar" align="center">
        <a-col :span="12">
          <a-button type="primary" @click="openEdit()">
            <template #icon><icon-plus /></template>
            新建流程
          </a-button>
        </a-col>
        <a-col :span="12" class="toolbar-right">
          <span class="hint">发布后新订单按新版本执行，在途订单保持原版本</span>
          <a-tooltip content="刷新">
            <div class="action-icon" @click="load"><icon-refresh :size="18" /></div>
          </a-tooltip>
        </a-col>
      </a-row>

      <a-table :data="list" :loading="loading" :bordered="false" :pagination="false" :scroll="{ x: 940 }" row-key="id">
        <template #columns>
          <a-table-column title="流程" :width="220">
            <template #cell="{ record }">
              <div class="cell-title">{{ record.name }}</div>
              <div class="cell-sub">{{ record.code || '无标识' }} · {{ typeLabel(record.flow_type) }}</div>
            </template>
          </a-table-column>
          <a-table-column title="状态" :width="90">
            <template #cell="{ record }">
              <a-tag :color="statusColor(record.status)">{{ record.statusText }}</a-tag>
            </template>
          </a-table-column>
          <a-table-column title="版本" :width="70">
            <template #cell="{ record }">v{{ record.current_version }}</template>
          </a-table-column>
          <a-table-column title="节点数" :width="80">
            <template #cell="{ record }">{{ nodeCount(record) }}</template>
          </a-table-column>
          <a-table-column title="绑定产品" :width="90">
            <template #cell="{ record }">{{ record.product_count }}</template>
          </a-table-column>
          <a-table-column title="更新时间" :width="160">
            <template #cell="{ record }"><span class="cell-time">{{ shortTime(record.updated_at) }}</span></template>
          </a-table-column>
          <a-table-column title="操作" :width="230" align="center" fixed="right">
            <template #cell="{ record }">
              <a-space :size="6">
                <a-button size="mini" class="op-btn op-green" @click="openEdit(record)">编辑</a-button>
                <a-button
                  v-if="record.current_version > 0"
                  size="mini"
                  class="op-btn"
                  :loading="publishingId === record.id"
                  @click="confirmPublish(record)"
                >发布</a-button>
                <a-button size="mini" class="op-btn op-gray" @click="showVersions(record)">版本</a-button>
                <a-popconfirm content="归档后不能再被新产品绑定，确认？" @ok="archive(record)">
                  <a-button size="mini" class="op-btn op-danger-btn">归档</a-button>
                </a-popconfirm>
              </a-space>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-card>

    <a-drawer
      v-model:visible="editVisible"
      :width="820"
      :footer="false"
      :title="flowForm.id ? `编辑流程：${flowForm.name}` : '新建跟进流程'"
    >
      <a-form :model="flowForm" layout="vertical">
        <a-row :gutter="16">
          <a-col :span="12">
            <a-form-item label="流程名称" required>
              <a-input v-model="flowForm.name" :max-length="100" show-word-limit />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item label="流程类型">
              <a-select v-model="flowForm.flow_type">
                <a-option value="main">主办理流程</a-option>
                <a-option value="after_sale">售后流程</a-option>
                <a-option value="custom">自定义</a-option>
              </a-select>
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item label="流程标识" extra="可选">
              <a-input v-model="flowForm.code" placeholder="standard_card" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item label="说明">
          <a-input v-model="flowForm.description" :max-length="500" show-word-limit />
        </a-form-item>

        <div class="section-head">
          <div>
            <b>流程节点</b>
            <span>从「节点库」选择节点，按顺序组合；订单会从第一个节点开始执行</span>
          </div>
          <a-button size="small" @click="openAddNodes">
            <template #icon><icon-plus /></template>
            从节点库添加
          </a-button>
        </div>

        <a-alert v-if="!flowNodes.length" type="info">
          还没有节点。请先到「节点库」创建节点（如：联系客户选号、等待发货、通知物流单号），再回来添加。
        </a-alert>
        <div v-else class="node-sequence">
          <div v-for="(n, i) in flowNodes" :key="n._key" class="seq-node">
            <span class="seq-index">{{ i + 1 }}</span>
            <div class="seq-main">
              <div class="seq-title">{{ n.title }}</div>
              <div class="seq-meta">
                {{ typeLabel(n.type) }}
                <template v-if="n.sla_minutes"> · 时限 {{ n.sla_minutes }} 分钟</template>
                <template v-if="n.assignee?.type"> · {{ assigneeLabel(n.assignee.type) }}</template>
                <template v-if="n.actions?.length"> · {{ n.actions.length }} 个动作</template>
              </div>
            </div>
            <a-space :size="4">
              <a-button size="mini" :disabled="i === 0" @click="moveNode(i, -1)">上移</a-button>
              <a-button size="mini" :disabled="i === flowNodes.length - 1" @click="moveNode(i, 1)">下移</a-button>
              <a-button size="mini" status="danger" @click="flowNodes.splice(i, 1)">移除</a-button>
            </a-space>
          </div>
        </div>

        <div class="flow-tip">
          流程按顺序执行；客户未接、需要延后等情况，员工在节点里用「延后回访」处理，不需要额外分支。
        </div>

        <div class="drawer-actions">
          <a-button @click="editVisible = false">取消</a-button>
          <a-button :loading="saving" @click="saveDraft()">保存草稿</a-button>
          <a-button type="primary" :loading="publishingId === flowForm.id" :disabled="!flowForm.id" @click="publishCurrent">
            发布新版本
          </a-button>
        </div>
      </a-form>
    </a-drawer>

    <a-modal v-model:visible="addNodesVisible" title="从节点库添加节点" :width="640" @before-ok="appendNodes">
      <div class="node-picker-toolbar">
        <a-input v-model="nodeKeyword" allow-clear placeholder="搜索节点名称/说明" style="flex: 1">
          <template #prefix><icon-search /></template>
        </a-input>
        <a-select v-model="nodeTypeFilter" allow-clear placeholder="节点类型" style="width: 120px">
          <a-option value="manual">人工节点</a-option>
          <a-option value="wait">等待节点</a-option>
        </a-select>
      </div>
      <div class="node-picker-meta">
        <a-checkbox
          :model-value="allFilteredSelected"
          :indeterminate="someFilteredSelected"
          @change="(v: any) => toggleAllFiltered(Boolean(v))"
        >全选当前结果</a-checkbox>
        <span v-if="selectedNodeIds.length">
          已选 {{ selectedNodeIds.length }} 个
          <a-link @click="selectedNodeIds = []">清空</a-link>
        </span>
      </div>
      <a-spin :loading="nodeLoading" style="width: 100%">
        <a-checkbox-group v-model="selectedNodeIds" direction="vertical" class="node-picker-list" style="width: 100%">
          <a-checkbox v-for="n in filteredNodeOptions" :key="n.id" :value="n.id" class="node-option">
            <span class="node-option-body">
              <span class="node-option-title">{{ n.title }}</span>
              <span class="node-option-meta">{{ n.typeLabel }}<template v-if="n.sla_minutes"> · {{ n.sla_minutes }} 分钟</template></span>
            </span>
          </a-checkbox>
        </a-checkbox-group>
        <a-empty v-if="!nodeOptions.length && !nodeLoading" description="节点库还没有启用节点，请先到「节点库」创建" />
        <a-empty v-else-if="!filteredNodeOptions.length && !nodeLoading" description="没有匹配的节点，换个关键词试试" />
      </a-spin>
    </a-modal>

    <a-modal v-model:visible="versionsVisible" title="版本历史" :footer="false" :width="600">
      <a-table :data="versions" :pagination="false" size="small" :bordered="false">
        <template #columns>
          <a-table-column title="版本" :width="80">
            <template #cell="{ record }">v{{ record.version }}</template>
          </a-table-column>
          <a-table-column title="说明" data-index="note" />
          <a-table-column title="发布时间" data-index="published_at" />
        </template>
      </a-table>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import {
    archiveFollowFlow, FollowFlowRow, FollowNodeRow, getFollowFlowDetail, getFollowFlows,
    getFollowNodeOptions, publishFollowFlow, saveFollowFlow,
  } from '@/api/follow';

  defineProps<{ embedded?: boolean }>();

  const loading = ref(false);
  const list = ref<FollowFlowRow[]>([]);
  const queryForm = reactive<{ keyword: string; status?: number; flow_type?: string }>({
    keyword: '',
    status: undefined,
    flow_type: undefined,
  });
  const queryItems = computed(() => [
    { field: 'keyword', label: '流程名称', type: 'input' as const, placeholder: '流程名称' },
    {
      field: 'flow_type', label: '流程类型', type: 'select' as const,
      options: [{ label: '主办理', value: 'main' }, { label: '售后', value: 'after_sale' }, { label: '自定义', value: 'custom' }],
    },
    {
      field: 'status', label: '状态', type: 'select' as const,
      options: [{ label: '草稿', value: 0 }, { label: '已发布', value: 1 }, { label: '已归档', value: 2 }],
    },
  ]);

  const typeLabel = (t: string) => ({ main: '主办理', after_sale: '售后', custom: '自定义', manual: '人工节点', wait: '等待节点', auto: '自动节点', condition: '条件节点', start: '开始', end: '结束' } as Record<string, string>)[t] || t;
  const statusColor = (s: number) => ({ 0: 'gray', 1: 'green', 2: 'red' } as Record<number, string>)[s] || 'gray';
  const assigneeLabel = (t: string) => ({ order_owner: '订单负责人', specific_admin: '指定员工', pool: '公共池' } as Record<string, string>)[t] || t;
  const nodeCount = (row: FollowFlowRow) => Array.isArray(row.definition?.nodes) ? Math.max(0, (row.definition?.nodes?.length ?? 0) - 2) : 0;
  const shortTime = (v: string) => (v || '').slice(0, 16);

  const load = async () => {
    loading.value = true;
    try {
      const res = await getFollowFlows({
        keyword: queryForm.keyword || undefined,
        status: queryForm.status,
        flow_type: queryForm.flow_type,
      });
      list.value = res.data.list || [];
    } finally {
      loading.value = false;
    }
  };

  const resetQuery = () => {
    queryForm.keyword = '';
    queryForm.status = undefined;
    queryForm.flow_type = undefined;
    load();
  };

  const editVisible = ref(false);
  const flowForm = reactive<Record<string, any>>({
    id: 0, name: '', code: '', flow_type: 'main', description: '',
  });
  const flowNodes = ref<Array<Record<string, any>>>([]);

  const addNodesVisible = ref(false);
  const nodeLoading = ref(false);
  const nodeOptions = ref<FollowNodeRow[]>([]);
  const selectedNodeIds = ref<number[]>([]);
  const nodeKeyword = ref('');
  const nodeTypeFilter = ref<string | undefined>();
  const filteredNodeOptions = computed(() => {
    const kw = nodeKeyword.value.trim().toLowerCase();
    return nodeOptions.value.filter((n) => {
      if (nodeTypeFilter.value && n.node_type !== nodeTypeFilter.value) return false;
      if (!kw) return true;
      return [n.title, n.description, n.typeLabel]
        .filter(Boolean)
        .some((v) => String(v).toLowerCase().includes(kw));
    });
  });
  const allFilteredSelected = computed(() => {
    const ids = filteredNodeOptions.value.map((n) => n.id);
    return ids.length > 0 && ids.every((id) => selectedNodeIds.value.includes(id));
  });
  const someFilteredSelected = computed(() => {
    const ids = filteredNodeOptions.value.map((n) => n.id);
    const selected = ids.filter((id) => selectedNodeIds.value.includes(id)).length;
    return selected > 0 && selected < ids.length;
  });
  const toggleAllFiltered = (checked: boolean) => {
    const ids = filteredNodeOptions.value.map((n) => n.id);
    if (checked) {
      selectedNodeIds.value = Array.from(new Set([...selectedNodeIds.value, ...ids]));
    } else {
      selectedNodeIds.value = selectedNodeIds.value.filter((id) => !ids.includes(id));
    }
  };

  const toFlowNode = (n: any) => ({
    _key: `step_${Date.now()}_${Math.random().toString(36).slice(2, 7)}`,
    library_node_id: n.library_node_id || n.id || null,
    type: n.type || n.node_type || 'manual',
    title: n.title || '',
    description: n.description || '',
    assignee: n.assignee || { type: n.assignee_type || 'order_owner', admin_id: n.assignee_id || undefined },
    sla_minutes: Number(n.sla_minutes || 0),
    allow_skip: Number(n.allow_skip || 0),
    actions: Array.isArray(n.actions) ? n.actions : [],
    fields: Array.isArray(n.fields) ? n.fields : [],
    wait: n.wait && typeof n.wait === 'object' ? n.wait : null,
  });

  const openEdit = async (row?: FollowFlowRow) => {
    if (row) {
      const res = await getFollowFlowDetail(row.id);
      const d = res.data;
      Object.assign(flowForm, {
        id: d.id, name: d.name, code: d.code || '', flow_type: d.flow_type || 'main', description: d.description || '',
      });
      const nodes = Array.isArray(d.definition?.nodes) ? (d.definition?.nodes ?? []) : [];
      flowNodes.value = nodes
        .filter((n: any) => !['start', 'end'].includes(n.type))
        .map((n: any) => toFlowNode(n));
    } else {
      Object.assign(flowForm, { id: 0, name: '', code: '', flow_type: 'main', description: '' });
      flowNodes.value = [];
    }
    editVisible.value = true;
  };

  const loadNodeOptions = async () => {
    nodeLoading.value = true;
    try {
      const res = await getFollowNodeOptions();
      nodeOptions.value = res.data.list || [];
    } finally {
      nodeLoading.value = false;
    }
  };

  const openAddNodes = async () => {
    selectedNodeIds.value = [];
    nodeKeyword.value = '';
    nodeTypeFilter.value = undefined;
    addNodesVisible.value = true;
    if (!nodeOptions.value.length) await loadNodeOptions();
  };

  const appendNodes = () => {
    if (!selectedNodeIds.value.length) {
      Message.warning('请选择节点');
      return false;
    }
    for (const id of selectedNodeIds.value) {
      const n = nodeOptions.value.find((x) => x.id === id);
      if (n) flowNodes.value.push(toFlowNode(n));
    }
    addNodesVisible.value = false;
    return true;
  };

  const moveNode = (index: number, delta: number) => {
    const target = index + delta;
    if (target < 0 || target >= flowNodes.value.length) return;
    const [item] = flowNodes.value.splice(index, 1);
    flowNodes.value.splice(target, 0, item);
  };

  const buildDefinition = () => {
    const nodes: any[] = [{ key: 'start', type: 'start', title: '开始' }];
    const edges: any[] = [];
    let prev = 'start';
    flowNodes.value.forEach((n, i) => {
      const key = `step_${i + 1}`;
      nodes.push({
        key,
        library_node_id: n.library_node_id,
        type: n.type,
        title: n.title,
        description: n.description || '',
        assignee: n.assignee || { type: 'order_owner' },
        sla_minutes: Number(n.sla_minutes || 0),
        allow_skip: Number(n.allow_skip || 0),
        actions: n.actions || [],
        fields: n.fields || [],
        wait: n.wait || undefined,
      });
      edges.push({ from: prev, to: key, priority: 1 });
      prev = key;
    });
    nodes.push({ key: 'end', type: 'end', title: '结束', outcome: 'done' });
    edges.push({ from: prev, to: 'end', priority: 1 });
    return { version: 1, nodes, edges };
  };

  const saving = ref(false);
  const publishingId = ref(0);

  const saveDraft = async (silent = false) => {
    if (!flowForm.name.trim()) {
      Message.warning('请填写流程名称');
      return false;
    }
    if (!flowNodes.value.length) {
      Message.warning('请至少添加一个节点');
      return false;
    }
    saving.value = true;
    try {
      const res = await saveFollowFlow({
        id: flowForm.id || undefined,
        name: flowForm.name,
        code: flowForm.code,
        flow_type: flowForm.flow_type,
        description: flowForm.description,
        definition: buildDefinition(),
      });
      flowForm.id = res.data.id;
      if (!silent) Message.success('草稿已保存');
      await load();
      return true;
    } catch {
      return false;
    } finally {
      saving.value = false;
    }
  };

  const publish = async (id: number) => {
    publishingId.value = id;
    try {
      const res: any = await publishFollowFlow(id);
      Message.success(res.msg || '已发布');
      await load();
    } finally {
      publishingId.value = 0;
    }
  };

  const confirmPublish = (row: FollowFlowRow) => {
    Modal.confirm({
      title: `发布流程：${row.name}`,
      content: '发布后新订单将使用新版本，在途订单保持原版本。确认发布当前草稿？',
      onOk: () => publish(row.id),
    });
  };

  const publishCurrent = async () => {
    if (!flowForm.id) {
      Message.warning('请先保存草稿');
      return;
    }
    const ok = await saveDraft(true);
    if (!ok) return;
    await publish(flowForm.id);
  };

  const archive = async (row: FollowFlowRow) => {
    await archiveFollowFlow(row.id);
    Message.success('已归档');
    await load();
  };

  const versionsVisible = ref(false);
  const versions = ref<Array<Record<string, any>>>([]);
  const showVersions = async (row: FollowFlowRow) => {
    const res = await getFollowFlowDetail(row.id);
    versions.value = res.data.versions || [];
    versionsVisible.value = true;
  };

  defineExpose({ refresh: load });

  onMounted(load);
</script>

<style scoped lang="less">
  .container { padding: 0 20px 20px; }
  .container.is-embedded { padding: 0; }
  .toolbar { margin-bottom: 16px; }
  .toolbar-right { display: flex; align-items: center; justify-content: end; }
  .hint { color: var(--color-text-3); font-size: 12px; }
  .cell-title { color: var(--color-text-1); font-size: 13px; line-height: 20px; }
  .cell-sub { color: var(--color-text-3); font-size: 12px; line-height: 17px; margin-top: 2px; }
  .cell-time { white-space: nowrap; }

  .section-head {
    display: flex; align-items: flex-start; justify-content: space-between; gap: 12px;
    margin: 18px 0 10px;
    b { display: block; color: var(--color-text-1); font-size: 13px; }
    span { display: block; margin-top: 3px; color: var(--color-text-3); font-size: 12px; }
  }

  .node-sequence {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  .seq-node {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 12px;
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
    background: var(--color-bg-2);
  }

  .seq-index {
    display: inline-flex;
    flex: 0 0 24px;
    width: 24px;
    height: 24px;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: rgba(var(--arcoblue-6), 0.09);
    color: rgb(var(--arcoblue-6));
    font-size: 12px;
    font-weight: 600;
  }

  .seq-main { flex: 1; min-width: 0; }
  .seq-title { color: var(--color-text-1); font-size: 13px; font-weight: 600; }
  .seq-meta { margin-top: 2px; color: var(--color-text-3); font-size: 11px; }

  .flow-tip {
    margin-top: 12px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  .node-picker-toolbar {
    display: flex;
    gap: 8px;
    margin-bottom: 10px;
  }

  .node-picker-meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    min-height: 22px;
    margin-bottom: 6px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .node-picker-list {
    max-height: 420px;
    overflow-y: auto;
    padding-right: 4px;
  }

  .node-option {
    width: 100%;
    padding: 9px 0;
    border-bottom: 1px solid var(--color-border-1);
  }

  .node-option-body {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  .node-option-title {
    color: var(--color-text-1);
    font-size: 13px;
  }

  .node-option-meta {
    color: var(--color-text-3);
    font-size: 11px;
  }

  .drawer-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px; }

  .op-btn {
    height: 26px; padding: 0 10px; border: none !important; border-radius: 4px;
    color: rgb(var(--arcoblue-6)) !important; background: rgba(var(--arcoblue-6), 0.09) !important; font-size: 13px;
  }
  .op-green { color: rgb(var(--green-6)) !important; background: rgba(var(--green-6), 0.09) !important; }
  .op-gray { color: rgb(var(--gray-9)) !important; background: var(--color-fill-2) !important; }
  .op-danger-btn { color: rgb(var(--red-6)) !important; background: rgba(var(--red-6), 0.09) !important; }
</style>
