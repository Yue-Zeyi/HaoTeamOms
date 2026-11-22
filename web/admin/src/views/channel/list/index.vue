<template>
  <div class="container">
    <Breadcrumb :items="['menu.channels']" />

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
      <!-- 筛选 + 主操作：用 flex 而非固定栅格，窄屏自动换行不重叠 -->
      <div class="toolbar">
        <div class="toolbar-filters">
          <a-input
            v-model="keyword"
            placeholder="搜索账户名 / 渠道编码"
            allow-clear
            class="tb-input"
          >
            <template #prefix><icon-search /></template>
          </a-input>
          <div class="tb-cell tb-select">
            <a-select v-model="adapterFilter" placeholder="上游适配器" allow-clear>
              <a-option v-for="a in adapters" :key="a.code" :value="a.code">{{ a.name }}</a-option>
            </a-select>
          </div>
          <div class="tb-cell tb-status">
            <a-select v-model="statusFilter" placeholder="状态" allow-clear>
              <a-option :value="1">启用</a-option>
              <a-option :value="0">停用</a-option>
            </a-select>
          </div>
        </div>
        <div class="toolbar-right">
          <a-tooltip content="刷新">
            <div class="action-icon" @click="load"><icon-refresh :size="18" /></div>
          </a-tooltip>
          <a-button type="primary" class="ml12" @click="openEdit()">
            <template #icon><icon-plus /></template>
            新增渠道账户
          </a-button>
        </div>
      </div>

      <a-table
        :data="filteredList"
        :loading="loading"
        row-key="id"
        :pagination="false"
        :bordered="false"
        :scroll="{ x: 1325 }"
      >
        <template #columns>
          <!-- 1. 账户（名称） -->
          <a-table-column title="账户名称" :width="150">
            <template #cell="{ record }">
              <div class="cell-title">{{ record.name }}</div>
              <div class="cell-sub">#{{ record.id }}</div>
            </template>
          </a-table-column>

          <!-- 2. 上游适配器 -->
          <a-table-column title="上游" :width="100" align="center">
            <template #cell="{ record }">
              <a-tag :color="adapterColor(record.code)">{{ record.adapter_name }}</a-tag>
            </template>
          </a-table-column>

          <!-- 3. 凭证状态 -->
          <a-table-column title="凭证" :width="100" align="center">
            <template #cell="{ record }">
              <a-tag :color="record.credentials_ready ? 'green' : 'red'">
                {{ record.credentials_ready ? '已配置' : '待补全' }}
              </a-tag>
              <div class="cell-sub">{{ readyCount(record) }}/{{ (record.schema || []).length }} 项</div>
            </template>
          </a-table-column>

          <!-- 4. 回调地址 -->
          <a-table-column title="回调地址" :width="280">
            <template #cell="{ record }">
              <div v-if="record.callback_url" class="cb-cell">
                <span class="mono cb-url" :title="fullCallback(record.callback_url)">
                  /callback/channel/{{ (record.callback_token || '').slice(0, 8) }}…
                </span>
                <a-button size="mini" type="text" @click="copyCallback(record)">复制</a-button>
              </div>
              <span v-else class="cell-warn">待生成</span>
            </template>
          </a-table-column>

          <!-- 5. 产品数 -->
          <a-table-column title="产品数" :width="80" align="center">
            <template #cell="{ record }">
              <span class="cell-num">{{ record.product_count }}</span>
            </template>
          </a-table-column>

          <!-- 6. 订单数 -->
          <a-table-column title="订单数" :width="80" align="center">
            <template #cell="{ record }">
              <span class="cell-num">{{ record.order_count }}</span>
            </template>
          </a-table-column>

          <!-- 7. 近7天调用 -->
          <a-table-column title="近7天调用" :width="100" align="center">
            <template #cell="{ record }">
              <span v-if="record.calls_7d" class="cell-num">{{ record.calls_7d }}</span>
              <span v-else class="cell-dim">-</span>
            </template>
          </a-table-column>

          <!-- 8. 最近调用时间 -->
          <a-table-column title="最近调用" :width="155" align="center">
            <template #cell="{ record }">
              <span v-if="record.last_call_at" class="nowrap">{{ record.last_call_at }}</span>
              <span v-else class="cell-dim">暂无</span>
            </template>
          </a-table-column>

          <!-- 9. 状态（开关） -->
          <a-table-column title="启用" :width="80" align="center">
            <template #cell="{ record }">
              <a-switch
                :model-value="record.status === 1"
                :loading="statusChanging === record.id"
                size="small"
                @change="(v: any) => toggleStatus(record, v)"
              />
            </template>
          </a-table-column>

          <!-- 10. 操作 -->
          <a-table-column title="操作" :width="200" fixed="right" align="center">
            <template #cell="{ record }">
              <a-space :size="6">
                <a-button
                  size="mini"
                  class="op-btn op-green"
                  :loading="testingId === record.id"
                  @click="test(record)"
                >测试</a-button>
                <a-button size="mini" class="op-btn" @click="openEdit(record)">编辑</a-button>
                <a-popconfirm content="确认删除该渠道账户？" @ok="remove(record)">
                  <a-button size="mini" class="op-btn op-danger-btn">删除</a-button>
                </a-popconfirm>
              </a-space>
            </template>
          </a-table-column>
        </template>
      </a-table>

      <a-empty v-if="!loading && !filteredList.length" description="没有匹配的渠道账户" class="mt16" />
    </a-card>

    <a-alert class="mt16">
      <template #title>接入顺序</template>
      1. 选择上游适配器并填账户名；2. 把系统生成的<b>回调地址</b>提交给上游；
      3. 上游审核通过后按其要求填入<b>对接凭证</b>（不同上游需要的参数不同，表单会按上游自动列出）；
      4. 用「测试」验证连通性。同一个上游开多个账户时，各自填各自的凭证与回调地址。
    </a-alert>

    <!-- 新增 / 编辑弹窗 -->
    <a-modal
      v-model:visible="editVisible"
      :title="form.id ? `编辑账户 ${form.name}` : '新增渠道账户'"
      @before-ok="submit"
      :width="620"
    >
      <a-form :model="form" layout="vertical">
        <a-form-item label="上游适配器" required field="code" :extra="adapterDesc">
          <a-select
            v-model="form.code"
            :options="adapterOptions"
            placeholder="选择上游"
            :disabled="!!form.id"
            @change="onAdapterChange"
          />
        </a-form-item>
        <a-form-item label="账户名称" required field="name" extra="区分同上游的不同账户，如「卡业联盟-主账户」">
          <a-input v-model="form.name" placeholder="如：卡业联盟-主账户" :max-length="50" show-word-limit />
        </a-form-item>

        <template v-if="currentSchema.length">
          <a-divider orientation="left">对接凭证</a-divider>
          <a-form-item
            v-for="f in currentSchema"
            :key="f.key"
            :label="f.label"
            :required="!!f.required"
            :extra="credentialHelp(f)"
          >
            <a-select
              v-if="f.type === 'select'"
              v-model="form.credentials[f.key]"
              :options="f.options || []"
              allow-clear
            />
            <a-textarea
              v-else-if="f.type === 'textarea'"
              v-model="form.credentials[f.key]"
              :auto-size="{ minRows: 2, maxRows: 4 }"
              :placeholder="credentialPlaceholder(f)"
            />
            <a-input-number
              v-else-if="f.type === 'number'"
              v-model="form.credentials[f.key]"
              style="width: 100%"
            />
            <a-input-password
              v-else-if="f.type === 'password'"
              v-model="form.credentials[f.key]"
              :placeholder="credentialPlaceholder(f)"
              allow-clear
            />
            <a-input
              v-else
              v-model="form.credentials[f.key]"
              :placeholder="credentialPlaceholder(f)"
              allow-clear
            />
          </a-form-item>
        </template>

        <a-form-item v-if="form.id" label="回调地址（已生成，提交给上游）">
          <div class="cb-cell">
            <a-input :model-value="form.callback_url || '—'" readonly class="mono" />
            <a-button size="small" @click="copyText(form.callback_url ? fullCallback(form.callback_url) : '')">复制</a-button>
          </div>
        </a-form-item>
        <a-form-item v-else label="回调地址">
          <div class="cb-hint">
            <icon-info-circle />
            <span>保存后自动生成本账户专属回调地址，无需手填；生成后请复制提交给上游</span>
          </div>
        </a-form-item>

        <a-form-item label="上游侧登记的回调地址（选填）" field="back_url" extra="仅作备注记录">
          <a-input v-model="form.back_url" placeholder="可留空" />
        </a-form-item>
        <a-form-item label="状态" field="status">
          <a-radio-group v-model="form.status">
            <a-radio :value="1">启用</a-radio>
            <a-radio :value="0">停用</a-radio>
          </a-radio-group>
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import {
    IconApps, IconCheckCircle, IconCloseCircle, IconExclamationCircle,
    IconFile, IconStorage,
  } from '@arco-design/web-vue/es/icon';
  import {
    getChannels, saveChannel, deleteChannel, testChannel, setChannelStatus,
    ChannelRow, ChannelAdapter, CredentialField,
  } from '@/api/channel';

  const list = ref<ChannelRow[]>([]);
  const stats = ref<Record<string, number>>({});
  const loading = ref(true);
  const testingId = ref(0);
  const statusChanging = ref(0);
  const editVisible = ref(false);
  const adapters = ref<ChannelAdapter[]>([]);
  const domain = window.location.origin;
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const form = ref<any>({ status: 1, code: undefined, credentials: {} });

  // 筛选
  const keyword = ref('');
  const adapterFilter = ref<string | undefined>(undefined);
  const statusFilter = ref<number | undefined>(undefined);

  const adapterOptions = computed(() =>
    adapters.value.map((a) => ({ label: a.name, value: a.code }))
  );

  const currentAdapter = computed(() =>
    adapters.value.find((a) => a.code === form.value.code)
  );
  const currentSchema = computed<CredentialField[]>(() => currentAdapter.value?.credentials ?? []);
  const adapterDesc = computed(() => currentAdapter.value?.description ?? '');

  /** 前端筛选（数据量小，无需走接口） */
  const filteredList = computed(() => {
    const kw = keyword.value.trim().toLowerCase();
    return list.value.filter((r) => {
      if (kw && !(r.name.toLowerCase().includes(kw) || r.code.toLowerCase().includes(kw))) {
        return false;
      }
      if (adapterFilter.value && r.code !== adapterFilter.value) {
        return false;
      }
      if (statusFilter.value !== undefined && r.status !== statusFilter.value) {
        return false;
      }
      return true;
    });
  });

  const statCards = computed(() => [
    { label: '渠道账户', value: stats.value.total ?? 0, icon: IconApps, bg: 'rgba(var(--arcoblue-6), .1)', color: 'rgb(var(--arcoblue-6))' },
    { label: '已启用', value: stats.value.enabled ?? 0, icon: IconCheckCircle, bg: 'rgba(var(--green-6), .1)', color: 'rgb(var(--green-6))' },
    { label: '已停用', value: stats.value.disabled ?? 0, icon: IconCloseCircle, bg: 'var(--color-fill-2)', color: 'var(--color-text-2)' },
    { label: '凭证待补全', value: stats.value.not_ready ?? 0, icon: IconExclamationCircle, bg: 'rgba(var(--orange-6), .1)', color: 'rgb(var(--orange-6))' },
    { label: '关联产品', value: stats.value.products ?? 0, icon: IconFile, bg: 'rgba(var(--purple-6), .1)', color: 'rgb(var(--purple-6))' },
    { label: '关联订单', value: stats.value.orders ?? 0, icon: IconStorage, bg: 'rgba(var(--cyan-6), .1)', color: 'rgb(var(--cyan-6))' },
  ]);

  const ADAPTER_COLORS: Record<string, string> = {
    kaye: 'arcoblue', guangmeng: 'purple', haoyi: 'green',
    gantanhao: 'orange', haoka172: 'cyan',
  };
  const adapterColor = (code: string) => ADAPTER_COLORS[code] ?? 'gray';

  const fullCallback = (url: string) => `${domain}${url}`;

  /** 已填写的凭证项数 */
  const readyCount = (record: ChannelRow) => {
    const schema = record.schema || [];
    if (!schema.length) return 0;
    let n = 0;
    schema.forEach((f) => {
      if ((record.credentials_masked?.[f.key] ?? '') !== '') n += 1;
    });
    return n;
  };

  const credentialHelp = (f: CredentialField) => {
    if (form.value.id && f.secret) {
      return '留空表示不修改已保存的值';
    }
    return f.hint || '';
  };

  const credentialPlaceholder = (f: CredentialField) => {
    if (f.type === 'password' && form.value.id && form.value.credentials?.[`${f.key}_set`]) {
      return '已配置，留空表示不修改';
    }
    if (f.required) {
      return `请输入${f.label}`;
    }
    return f.hint ? '' : `选填${f.label}`;
  };

  const copyText = async (text: string) => {
    if (!text) return;
    try {
      await navigator.clipboard.writeText(text);
      Message.success('已复制');
    } catch {
      const ta = document.createElement('textarea');
      ta.value = text;
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
      Message.success('已复制');
    }
  };
  const copyCallback = (row: ChannelRow) => {
    if (row.callback_url) copyText(fullCallback(row.callback_url));
  };

  const onAdapterChange = () => {
    const creds: Record<string, any> = {};
    currentSchema.value.forEach((f) => {
      creds[f.key] = f.default ?? '';
    });
    (form.value as any).credentials = creds;
  };

  const load = async () => {
    loading.value = true;
    try {
      const res = await getChannels();
      list.value = res.data.list ?? [];
      adapters.value = res.data.adapters ?? [];
      stats.value = (res.data as any).stats ?? {};
    } finally {
      loading.value = false;
    }
  };

  const openEdit = (row?: ChannelRow) => {
    if (row) {
      const creds: Record<string, any> = {};
      (row.schema || []).forEach((f) => {
        creds[f.key] = f.secret ? '' : (row.credentials_masked?.[f.key] ?? '');
        if (f.secret && row.credentials_masked?.[`${f.key}_set`]) {
          creds[`${f.key}_set`] = true;
        }
      });
      form.value = { ...row, credentials: creds };
    } else {
      const first = adapters.value[0];
      const creds: Record<string, any> = {};
      (first?.credentials ?? []).forEach((f) => { creds[f.key] = f.default ?? ''; });
      form.value = {
        status: 1, code: first?.code, name: '', back_url: '',
        credentials: creds,
      };
    }
    editVisible.value = true;
  };

  const submit = async () => {
    if (!form.value.code) {
      Message.error('请选择上游适配器');
      return false;
    }
    if (!form.value.name) {
      Message.error('请填写账户名称');
      return false;
    }
    for (const f of currentSchema.value) {
      if (!f.required) continue;
      const v = form.value.credentials?.[f.key];
      const alreadySet = form.value.id && form.value.credentials?.[`${f.key}_set`];
      if ((v === undefined || v === null || v === '') && !alreadySet) {
        Message.error(`请填写${f.label}`);
        return false;
      }
    }
    try {
      const creds: Record<string, any> = {};
      Object.entries(form.value.credentials || {}).forEach(([k, v]) => {
        if (!k.endsWith('_set')) creds[k] = v;
      });
      const res = await saveChannel({ ...form.value, credentials: creds });
      Message.success('保存成功');
      editVisible.value = false;
      await load();
      if (!form.value.id && res.data?.callback_url) {
        Message.info({ content: `回调地址已生成：${fullCallback(res.data.callback_url)}`, duration: 6000 });
      }
      return true;
    } catch {
      return false;
    }
  };

  /** 列表内开关直接启用/停用 */
  const toggleStatus = async (row: ChannelRow, on: any) => {
    const next = on ? 1 : 0;
    statusChanging.value = row.id;
    try {
      await setChannelStatus(row.id, next);
      Message.success(next === 1 ? '已启用' : '已停用');
      await load();
    } catch {
      /* interceptor 已提示 */
    } finally {
      statusChanging.value = 0;
    }
  };

  const test = async (row: ChannelRow) => {
    testingId.value = row.id;
    try {
      const res = await testChannel(row.id);
      if (res.data.ok) Message.success(res.data.msg);
      else Message.error(res.data.msg);
    } finally {
      testingId.value = 0;
    }
  };

  const remove = async (row: ChannelRow) => {
    try {
      await deleteChannel(row.id);
      Message.success('已删除');
      await load();
    } catch {
      /* interceptor 已提示 */
    }
  };

  onMounted(load);
</script>

<script lang="ts">
  export default { name: 'ChannelList' };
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
  // 工具栏：左侧筛选项弹性伸缩 + 右侧按钮固定，窄屏整体换行
  .toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    align-items: center;
    margin-bottom: 16px;
  }

  .toolbar-filters {
    display: flex;
    flex: 1 1 320px;      // 基准 320px：低于此宽度整块换到下一行
    flex-wrap: wrap;
    gap: 12px;
    min-width: 0;
  }

  // 控件以 flex 基准宽度并排，空间不足才换行（不再用固定像素导致重叠）
  .tb-input {
    flex: 1 1 200px;
    min-width: 150px;
    max-width: 260px;
  }

  // a-select 不把 class 透传到根节点，用外层 div 承担 flex，内部占满
  .tb-cell {
    display: flex;
    min-width: 0;

    :deep(.arco-select) {
      width: 100%;
    }
  }

  .tb-select {
    flex: 1 1 150px;
    min-width: 130px;
    max-width: 200px;
  }

  .tb-status {
    flex: 1 1 110px;
    min-width: 100px;
    max-width: 140px;
  }

  .toolbar-right {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: end;
    margin-left: auto;
  }

  .action-icon {
    display: flex;
    padding: 4px;
    cursor: pointer;

    &:hover {
      color: rgb(var(--arcoblue-6));
    }
  }

  .ml4 {
    margin-left: 4px;
  }

  .ml12 {
    margin-left: 12px;
  }

  // ===== 单元格 =====
  .cell-title {
    color: var(--color-text-1);
    font-size: 13px;
    line-height: 20px;
  }

  .cell-sub {
    margin-top: 2px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 17px;
  }

  .cell-unit {
    color: var(--color-text-3);
    font-size: 11px;
    font-weight: normal;
  }

  .cell-num {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 14px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  }

  .cell-id {
    color: var(--color-text-3);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
  }

  .cell-warn {
    color: rgb(var(--orange-6));
    font-size: 12px;
  }

  .cell-dim {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
  }

  .nowrap {
    white-space: nowrap;
  }

  // 凭证
  .cred-status {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 4px;
  }

  .cred-count {
    color: var(--color-text-3);
    font-size: 11px;
  }

  .cred-row {
    display: flex;
    gap: 8px;
    align-items: baseline;
    line-height: 19px;
  }

  .cred-label {
    flex-shrink: 0;
    width: 100px;
    color: var(--color-text-3);
    font-size: 12px;
    white-space: nowrap;
  }

  .cred-val {
    min-width: 0;
    overflow: hidden;
    color: var(--color-text-2);
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .cred-more {
    margin-top: 2px;
    font-size: 12px;
  }

  // 回调地址
  .cb-cell {
    display: flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
  }

  .cb-url {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    color: var(--color-text-2);
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .cb-hint {
    display: flex;
    align-items: flex-start;
    gap: 6px;
    padding: 8px 12px;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.6;
    background: var(--color-fill-1);
    border-radius: 4px;
  }

  // 操作按钮（彩色胶囊）
  .op-btn {
    height: 26px;
    padding: 0 8px;
    color: rgb(var(--arcoblue-6)) !important;
    font-size: 13px;
    line-height: 26px;
    background: rgba(var(--arcoblue-6), 0.09) !important;
    border: none !important;
    border-radius: 4px;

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
  }

  .mt16 {
    margin-top: 16px;
  }
</style>
