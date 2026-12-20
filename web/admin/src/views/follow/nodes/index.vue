<template>
  <div class="container" :class="{ 'is-embedded': embedded }">
    <Breadcrumb v-if="!embedded" :items="['menu.follow.nodes']" />
    <a-card class="general-card">
      <QueryFilter :model="queryForm" :items="queryItems" @search="load" @reset="resetQuery" />
      <a-divider style="margin: 4px 0 12px 0" />

      <a-row class="toolbar" align="center">
        <a-col :span="12">
          <a-button type="primary" @click="openEdit()">
            <template #icon><icon-plus /></template>
            新建节点
          </a-button>
        </a-col>
        <a-col :span="12" class="toolbar-right">
          <span class="hint">节点修改不会影响已发布流程，发布后生成新版本</span>
          <a-tooltip content="刷新">
            <div class="action-icon" @click="load"><icon-refresh :size="18" /></div>
          </a-tooltip>
        </a-col>
      </a-row>

      <a-table :data="list" :loading="loading" :bordered="false" :pagination="false" :scroll="{ x: 980 }" row-key="id">
        <template #columns>
          <a-table-column title="节点" :width="180">
            <template #cell="{ record }">
              <div class="cell-title">{{ record.title }}</div>
              <div class="cell-sub">{{ record.description || record.typeLabel }}</div>
            </template>
          </a-table-column>
          <a-table-column title="类型" :width="96">
            <template #cell="{ record }">
              <a-tag :color="({ manual: 'arcoblue', wait: 'orange', auto: 'green', condition: 'purple' } as Record<string, string>)[record.node_type] || 'gray'">
                {{ record.typeLabel }}
              </a-tag>
            </template>
          </a-table-column>
          <a-table-column title="负责人" :width="110">
            <template #cell="{ record }">{{ assigneeLabel(record) }}</template>
          </a-table-column>
          <a-table-column title="时限" :width="100">
            <template #cell="{ record }">{{ record.sla_minutes ? record.sla_minutes + ' 分钟' : '不限制' }}</template>
          </a-table-column>
          <a-table-column title="动作/字段" :width="140">
            <template #cell="{ record }">
              {{ (record.actions || []).length }} 动作 · {{ (record.fields || []).length }} 字段
            </template>
          </a-table-column>
          <a-table-column title="状态" :width="70">
            <template #cell="{ record }">
              <a-tag :color="record.status === 1 ? 'green' : 'gray'">{{ record.status === 1 ? '启用' : '停用' }}</a-tag>
            </template>
          </a-table-column>
          <a-table-column title="更新时间" :width="150">
            <template #cell="{ record }"><span class="cell-time">{{ shortTime(record.updated_at) }}</span></template>
          </a-table-column>
          <a-table-column title="操作" :width="140" align="center" fixed="right">
            <template #cell="{ record }">
              <a-space :size="6">
                <a-button size="mini" class="op-btn op-green" @click="openEdit(record)">编辑</a-button>
                <a-popconfirm content="删除节点不会影响已发布的流程，确认？" @ok="remove(record)">
                  <a-button size="mini" class="op-btn op-danger-btn">删除</a-button>
                </a-popconfirm>
              </a-space>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-card>

    <a-drawer
      v-model:visible="editVisible"
      :width="760"
      :footer="false"
      :title="nodeForm.id ? `编辑节点：${nodeForm.title}` : '新建跟进节点'"
    >
      <a-form :model="nodeForm" layout="vertical">
        <a-row :gutter="16">
          <a-col :span="12">
            <a-form-item label="节点名称" required>
              <a-input v-model="nodeForm.title" :max-length="100" show-word-limit placeholder="如：联系客户选号" />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item label="节点类型">
              <a-select v-model="nodeForm.node_type">
                <a-option value="manual">人工节点</a-option>
                <a-option value="wait">等待节点</a-option>
                <a-option value="auto">自动节点</a-option>
                <a-option value="condition">条件节点</a-option>
              </a-select>
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item label="状态">
              <a-switch v-model="nodeForm.status" :checked-value="1" :unchecked-value="0" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item label="节点说明（SOP 指引）">
          <a-textarea v-model="nodeForm.description" :max-length="500" show-word-limit :auto-size="{ minRows: 2 }" />
        </a-form-item>

        <a-row :gutter="16">
          <a-col :span="8">
            <a-form-item label="负责人">
              <a-select v-model="nodeForm.assignee_type">
                <a-option value="order_owner">订单负责人</a-option>
                <a-option value="specific_admin">指定员工</a-option>
                <a-option value="pool">公共池</a-option>
              </a-select>
            </a-form-item>
          </a-col>
          <a-col v-if="nodeForm.assignee_type === 'specific_admin'" :span="8">
            <a-form-item label="指定员工">
              <a-select v-model="nodeForm.assignee_id" allow-search>
                <a-option v-for="a in admins" :key="a.id" :value="a.id">{{ a.name }}（{{ a.username }}）</a-option>
              </a-select>
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item label="节点时限（分钟）" extra="0 表示不限制">
              <a-input-number v-model="nodeForm.sla_minutes" :min="0" :max="100000" style="width: 100%" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item label="允许跳过">
              <a-switch v-model="nodeForm.allow_skip" :checked-value="1" :unchecked-value="0" />
            </a-form-item>
          </a-col>
        </a-row>

        <a-alert v-if="nodeForm.id" type="warning" class="force-alert">
          <div class="force-head">
            <a-checkbox v-model="forceOverwrite" :disabled="nodeTypeChanged">
              强制覆盖旧版本（影响在途/历史订单）
            </a-checkbox>
          </div>
          <div class="force-hint">
            默认只更新节点库，不改已发布流程；勾选后会把本次修改直接写入所有引用该节点的流程版本，
            正在处理和历史订单会立即使用新节点内容。
            <template v-if="nodeTypeChanged">节点类型已修改，不能强制覆盖，请新建节点后替换流程。</template>
          </div>
        </a-alert>

        <!-- 人工 / 自动节点：动作 -->
        <template v-if="nodeForm.node_type === 'manual' || nodeForm.node_type === 'auto'">
          <div class="section-head">
            <div>
              <b>节点动作</b>
              <span v-if="nodeForm.node_type === 'manual'">按顺序展示；表单字段是完成节点前必须填写的</span>
              <span v-else>自动节点进入后自动执行以下动作（目前支持修改订单字段）</span>
            </div>
            <a-dropdown v-if="nodeForm.node_type === 'manual'" trigger="click" @select="addAction">
              <a-button size="small">
                <template #icon><icon-plus /></template>
                添加动作
              </a-button>
              <template #content>
                <a-doption value="instruction">说明文字</a-doption>
                <a-doption value="copy">复制话术</a-doption>
                <a-doption value="link">打开链接</a-doption>
                <a-doption value="call">拨打电话</a-doption>
                <a-doption value="form">表单字段</a-doption>
                <a-doption value="upload">上传提示</a-doption>
                <a-doption value="order_update">修改订单字段</a-doption>
              </template>
            </a-dropdown>
            <a-button v-else size="small" @click="addAction('order_update')">
              <template #icon><icon-plus /></template>
              添加自动动作
            </a-button>
          </div>

          <div v-for="(a, ai) in nodeForm.actions" :key="ai" class="action-card">
            <div class="action-card-head">
              <a-tag>{{ actionLabel(a.type) }}</a-tag>
              <a-button size="mini" type="text" status="danger" @click="nodeForm.actions.splice(ai, 1)">删除</a-button>
            </div>

            <a-textarea
              v-if="a.type === 'instruction'"
              v-model="a.content"
              placeholder="给员工看的操作说明"
              :auto-size="{ minRows: 2 }"
            />
            <template v-else-if="a.type === 'copy'">
              <a-input v-model="a.label" placeholder="按钮名称，如：复制话术" />
              <a-textarea v-model="a.text" placeholder="要复制的文本" :auto-size="{ minRows: 2 }" class="mt8" />
            </template>
            <template v-else-if="a.type === 'link'">
              <a-input v-model="a.label" placeholder="按钮名称，如：打开选号页" />
              <a-input v-model="a.url" placeholder="链接地址，如 https://..." class="mt8" />
            </template>
            <a-input v-else-if="a.type === 'call'" v-model="a.label" placeholder="按钮名称，如：拨打电话" />
            <template v-else-if="a.type === 'upload'">
              <a-input v-model="a.label" placeholder="按钮名称，如：上传材料" />
              <div class="cell-sub mt8">第一版上传动作只显示提示，材料请到订单详情处理。</div>
            </template>
            <template v-else-if="a.type === 'order_update'">
              <a-select v-model="a.field" style="width: 100%">
                <a-option value="admin_note">内部备注</a-option>
                <a-option value="reject_reason">异常原因</a-option>
                <a-option value="source">推广来源</a-option>
              </a-select>
              <a-input v-model="a.value" placeholder="写入值" class="mt8" />
            </template>
            <template v-else-if="a.type === 'form'">
              <div class="field-list">
                <div v-for="(f, fi) in a.fields" :key="fi" class="field-row">
                  <a-input v-model="f.key" placeholder="字段 key，如 contact_result" />
                  <a-input v-model="f.label" placeholder="字段名称" />
                  <a-select v-model="f.type">
                    <a-option value="text">文本</a-option>
                    <a-option value="textarea">多行文本</a-option>
                    <a-option value="number">数字</a-option>
                    <a-option value="select">下拉选择</a-option>
                    <a-option value="switch">开关</a-option>
                  </a-select>
                  <a-checkbox v-model="f.required">必填</a-checkbox>
                  <a-input v-model="f.optionsText" placeholder="选项 label=value，逗号分隔" />
                  <a-button size="mini" type="text" status="danger" @click="a.fields.splice(fi, 1)">删</a-button>
                </div>
                <a-button size="small" @click="addFormField(a)">添加字段</a-button>
              </div>
            </template>
          </div>
          <a-empty v-if="!nodeForm.actions.length" description="还没有动作，点击右上角添加" />
        </template>

        <!-- 条件节点：分支条件在流程编辑器的连线上配置 -->
        <a-alert v-else-if="nodeForm.node_type === 'condition'" type="info" class="force-alert">
          条件节点本身不执行动作，也不产生待办；请在流程编辑器中为节点连线配置分支条件。
        </a-alert>

        <!-- 等待节点：等待条件 -->
        <template v-else-if="nodeForm.node_type === 'wait'">
          <div class="section-head">
            <div>
              <b>等待条件</b>
              <span>订单字段满足条件后自动进入下一节点</span>
            </div>
          </div>
          <a-row :gutter="10">
            <a-col :span="10">
              <a-form-item label="订单字段">
                <a-select v-model="nodeForm.waitField" allow-search>
                  <a-option value="order.push_status">推送状态</a-option>
                  <a-option value="order.pay_status">支付状态</a-option>
                  <a-option value="order.select_number">选号号码</a-option>
                  <a-option value="order.express_no">物流单号</a-option>
                  <a-option value="order.active_status">激活状态</a-option>
                  <a-option value="order.charge_status">充值状态</a-option>
                  <a-option value="order.number_status">号码状态（旧）</a-option>
                </a-select>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item label="操作符">
                <a-select v-model="nodeForm.waitOp">
                  <a-option value="eq">等于</a-option>
                  <a-option value="not_empty">不为空</a-option>
                  <a-option value="empty">为空</a-option>
                  <a-option value="gt">大于</a-option>
                  <a-option value="contains">包含</a-option>
                </a-select>
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item label="比较值">
                <a-input v-model="nodeForm.waitValue" placeholder="not_empty/empty 可留空" />
              </a-form-item>
            </a-col>
          </a-row>
        </template>

        <div class="drawer-actions">
          <a-button @click="editVisible = false">取消</a-button>
          <a-button type="primary" :loading="saving" @click="submit">保存</a-button>
        </div>
      </a-form>
    </a-drawer>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import usePermission from '@/hooks/permission';
  import { getAdminList } from '@/api/admin';
  import {
    deleteFollowNode, FollowNodeRow, getFollowNodeDetail, getFollowNodes, saveFollowNode,
  } from '@/api/follow';

  defineProps<{ embedded?: boolean }>();

  const perm = usePermission();
  const loading = ref(false);
  const list = ref<FollowNodeRow[]>([]);
  const queryForm = reactive<{ keyword: string; node_type?: string; status?: number }>({
    keyword: '',
    node_type: undefined,
    status: undefined,
  });
  const queryItems = computed(() => [
    { field: 'keyword', label: '节点名称', type: 'input' as const, placeholder: '节点名称' },
    {
      field: 'node_type', label: '节点类型', type: 'select' as const,
      options: [
        { label: '人工节点', value: 'manual' },
        { label: '等待节点', value: 'wait' },
        { label: '自动节点', value: 'auto' },
        { label: '条件节点', value: 'condition' },
      ],
    },
    {
      field: 'status', label: '状态', type: 'select' as const,
      options: [{ label: '启用', value: 1 }, { label: '停用', value: 0 }],
    },
  ]);
  const admins = ref<Array<{ id: number; name: string; username: string }>>([]);

  const actionLabels: Record<string, string> = {
    instruction: '说明文字', copy: '复制话术', link: '打开链接', call: '拨打电话',
    form: '表单字段', upload: '上传提示', order_update: '修改订单字段',
  };
  const actionLabel = (t: string) => actionLabels[t] || t;
  const shortTime = (v: string) => (v || '').slice(0, 16);
  const forceOverwrite = ref(false);
  const originalNodeType = ref('');
  const nodeTypeChanged = computed(() => !!nodeForm.id && nodeForm.node_type !== originalNodeType.value);
  const assigneeLabel = (row: FollowNodeRow) => ({
    order_owner: '订单负责人', specific_admin: '指定员工', pool: '公共池',
  } as Record<string, string>)[row.assignee_type] || row.assignee_type;

  const load = async () => {
    loading.value = true;
    try {
      const res = await getFollowNodes({
        keyword: queryForm.keyword || undefined,
        node_type: queryForm.node_type,
        status: queryForm.status,
      });
      list.value = res.data.list || [];
    } finally {
      loading.value = false;
    }
  };

  const resetQuery = () => {
    queryForm.keyword = '';
    queryForm.node_type = undefined;
    queryForm.status = undefined;
    load();
  };

  const defaultAction = (type: string) => {
    if (type === 'instruction') return { type, content: '' };
    if (type === 'copy') return { type, label: '复制话术', text: '' };
    if (type === 'link') return { type, label: '打开链接', url: '' };
    if (type === 'call') return { type, label: '拨打电话' };
    if (type === 'upload') return { type, label: '上传材料' };
    if (type === 'order_update') return { type, field: 'admin_note', value: '' };
    return { type: 'form', fields: [] };
  };

  const editVisible = ref(false);
  const saving = ref(false);
  const nodeForm = reactive<Record<string, any>>({
    id: 0, title: '', node_type: 'manual', description: '', assignee_type: 'order_owner',
    assignee_id: undefined, sla_minutes: 0, allow_skip: 0, status: 1,
    actions: [] as Array<Record<string, any>>,
    waitField: 'order.push_status', waitOp: 'eq', waitValue: '',
    auto: null as Record<string, any> | null,
  });

  const openEdit = async (row?: FollowNodeRow) => {
    if (row) {
      const res = await getFollowNodeDetail(row.id);
      const d = res.data;
      Object.assign(nodeForm, {
        id: d.id,
        title: d.title,
        node_type: d.node_type,
        description: d.description || '',
        assignee_type: d.assignee_type || 'order_owner',
        assignee_id: d.assignee_id || undefined,
        sla_minutes: Number(d.sla_minutes || 0),
        allow_skip: Number(d.allow_skip || 0),
        status: Number(d.status ?? 1),
        actions: (d.actions || []).map((a: any) => ({
          ...a,
          fields: (a.fields || []).map((f: any) => ({
            ...f,
            optionsText: Array.isArray(f.options)
              ? f.options.map((o: any) => `${o.label}=${o.value}`).join(',')
              : '',
          })),
        })),
        waitField: d.wait?.field || 'order.push_status',
        waitOp: d.wait?.op || 'eq',
        waitValue: d.wait?.value ?? '',
        auto: d.auto ?? null,
      });
      originalNodeType.value = String(d.node_type || '');
      forceOverwrite.value = false;
    } else {
      Object.assign(nodeForm, {
        id: 0, title: '', node_type: 'manual', description: '', assignee_type: 'order_owner',
        assignee_id: undefined, sla_minutes: 0, allow_skip: 0, status: 1,
        actions: [], waitField: 'order.push_status', waitOp: 'eq', waitValue: '',
        auto: null,
      });
    }
    editVisible.value = true;
  };

  const addAction = (type: any) => {
    nodeForm.actions.push(defaultAction(type));
  };
  const addFormField = (action: any) => {
    action.fields.push({ key: '', label: '', type: 'text', required: false, optionsText: '' });
  };

  const serializeActions = () => nodeForm.actions.map((a: any) => {
    if (a.type !== 'form') return { ...a };
    return {
      type: 'form',
      fields: (a.fields || []).map((f: any) => {
        const options = String(f.optionsText || '')
          .split(',')
          .map((s) => s.trim())
          .filter(Boolean)
          .map((s) => {
            const [label, value] = s.split('=').map((x) => x.trim());
            return { label: label || value, value: value || label };
          });
        return { key: f.key, label: f.label, type: f.type, required: !!f.required, options };
      }),
    };
  });

  const submit = async () => {
    if (!nodeForm.title.trim()) {
      Message.warning('请填写节点名称');
      return;
    }
    if (nodeForm.node_type === 'manual' && nodeForm.actions.some((a: any) => a.type === 'form' && !(a.fields || []).length)) {
      Message.warning('表单动作至少添加一个字段');
      return;
    }
    if (nodeForm.node_type === 'wait' && !nodeForm.waitField) {
      Message.warning('请选择等待字段');
      return;
    }
    saving.value = true;
    try {
      const res: any = await saveFollowNode({
        id: nodeForm.id || undefined,
        title: nodeForm.title,
        node_type: nodeForm.node_type,
        description: nodeForm.description,
        assignee_type: nodeForm.assignee_type,
        assignee_id: nodeForm.assignee_id,
        sla_minutes: nodeForm.sla_minutes,
        allow_skip: nodeForm.allow_skip,
        status: nodeForm.status,
        actions: ['manual', 'auto'].includes(nodeForm.node_type) ? serializeActions() : [],
        fields: [],
        wait: nodeForm.node_type === 'wait'
          ? { field: nodeForm.waitField, op: nodeForm.waitOp, value: nodeForm.waitValue }
          : null,
        // 自动节点已有扩展配置在不改类型时原样保留，避免被前端清空
        auto: nodeForm.node_type === 'auto' && nodeForm.id && nodeForm.node_type === originalNodeType.value
          ? nodeForm.auto
          : null,
        force_overwrite: forceOverwrite.value && !nodeTypeChanged.value ? 1 : 0,
      });
      const ov = res.data?.overwrite;
      if (ov) {
        Message.success(`节点已保存并覆盖 ${ov.versions} 个流程版本、${ov.runs} 条订单任务`);
      } else {
        Message.success('节点已保存');
      }
      editVisible.value = false;
      await load();
    } finally {
      saving.value = false;
    }
  };

  const remove = async (row: FollowNodeRow) => {
    await deleteFollowNode(row.id);
    Message.success('已删除');
    await load();
  };

  defineExpose({ refresh: load });

  onMounted(async () => {
    await load();
    if (!perm.has('admin.view')) return;
    try {
      const all: any[] = [];
      for (let page = 1; page <= 100; page += 1) {
        const res: any = await getAdminList({ page, pageSize: 100 });
        const rows = res.data?.list || [];
        all.push(...rows);
        if (all.length >= Number(res.data?.total ?? 0) || rows.length < 100) break;
      }
      admins.value = all
        .filter((a: any) => a.status === 1)
        .map((a: any) => ({ id: a.id, name: a.name || a.username, username: a.username }));
    } catch {
      /* 无权限时静默 */
    }
  });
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
  .action-card {
    margin-bottom: 10px; padding: 12px;
    border: 1px solid var(--color-border-1); border-radius: 8px;
    background: var(--color-bg-2);
  }
  .action-card-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; }
  .field-list { display: flex; flex-direction: column; gap: 8px; }
  .field-row {
    display: grid;
    grid-template-columns: 1.2fr 1fr 110px auto 1.6fr 32px;
    align-items: center;
    gap: 6px;
  }
  .drawer-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px; }
  .mt8 { margin-top: 8px; }
  .force-alert { margin: 12px 0 4px; }
  .force-head { margin-bottom: 4px; }
  .force-hint { color: var(--color-text-3); font-size: 12px; line-height: 18px; }
  .op-btn {
    height: 26px; padding: 0 10px; border: none !important; border-radius: 4px;
    color: rgb(var(--arcoblue-6)) !important; background: rgba(var(--arcoblue-6), 0.09) !important; font-size: 13px;
  }
  .op-green { color: rgb(var(--green-6)) !important; background: rgba(var(--green-6), 0.09) !important; }
  .op-danger-btn { color: rgb(var(--red-6)) !important; background: rgba(var(--red-6), 0.09) !important; }
</style>
