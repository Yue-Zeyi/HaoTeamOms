<template>
  <div class="follow-page" :class="{ 'is-embedded': embedded }">
    <div v-if="!embedded" class="page-head">
      <div>
        <h1>客服工作台</h1>
        <p>按节点推进订单，逾期和待分配任务优先处理</p>
      </div>
      <a-button :loading="loading" @click="refreshAll">
        <template #icon><icon-refresh /></template>
        刷新
      </a-button>
    </div>

    <div class="kpi-row">
      <button
        v-for="k in kpis"
        :key="k.key"
        type="button"
        class="kpi-card"
        :class="[`is-${k.tone}`, { 'is-active': k.key !== 'unconfigured' && bucket === k.key }]"
        @click="onKpiClick(k.key)"
      >
        <span class="kpi-label">{{ k.label }}</span>
        <b class="kpi-value">{{ stats[k.key] ?? 0 }}</b>
      </button>
    </div>

    <div class="workbench">
      <!-- 左：任务队列 -->
      <a-card :bordered="false" class="queue-card">
        <div class="queue-head">
          <div>
            <b>任务队列</b>
            <span class="queue-total">{{ total }} 条 · {{ bucketLabel(bucket) }}</span>
          </div>
          <a-button size="mini" type="text" :loading="loading" @click="loadTasks()">刷新</a-button>
        </div>

        <div class="queue-filters">
          <a-input-search
            v-model="keyword"
            size="small"
            allow-clear
            placeholder="订单/客户/手机号/节点"
            style="width: 100%"
            @search="reloadTasks"
          />
        </div>

        <div class="queue-filters second">
          <a-select
            v-model="scope"
            size="small"
            :style="{ width: perm.has('product.view') ? '120px' : '100%' }"
            @change="reloadTasks"
          >
            <a-option value="mine">我的任务</a-option>
            <a-option v-if="perm.has('follow.view.all')" value="all">全部任务</a-option>
          </a-select>
          <a-select
            v-if="perm.has('product.view')"
            v-model="productId"
            size="small"
            allow-clear
            allow-search
            placeholder="全部产品"
            style="flex: 1"
            @change="reloadTasks"
          >
            <a-option v-for="p in productOptions" :key="p.value" :value="p.value">{{ p.label }}</a-option>
          </a-select>
        </div>

        <a-spin :loading="loading" style="width: 100%">
          <div class="task-list">
            <button
              v-for="t in tasks"
              :key="t.id"
              type="button"
              class="task-card"
              :class="{ 'is-active': selectedOrderId === t.order_id, 'is-overdue': t.bucket === 'overdue' }"
              @click="onTaskClick(t.order_id)"
            >
              <div class="task-top">
                <span class="task-order copyable" title="点击复制订单号" @click.stop="copyText(t.order_no, '订单号')">{{ t.order_no }}</span>
                <a-tag size="small" :color="bucketColor(t.bucket)">{{ bucketLabel(t.bucket) }}</a-tag>
              </div>
              <div class="task-product copyable" title="查看产品详情" @click.stop="openProduct(t.product_id)">{{ t.product_title || '未命名产品' }}</div>
              <div class="task-customer"><span class="copyable" title="点击复制客户姓名" @click.stop="copyText(t.receiver_name || '', '客户姓名')">{{ t.receiver_name || '—' }}</span> · <span class="copyable" title="点击复制手机号" @click.stop="copyText(t.receiver_phone || '', '手机号')">{{ t.receiver_phone || '—' }}</span></div>
              <div class="task-node">{{ t.node_title }}</div>
              <div class="task-bottom">
                <span>{{ dueText(t) }}</span>
                <span>{{ t.assignee_name || '公共池' }}</span>
              </div>
            </button>
            <a-empty v-if="!tasks.length && !loading" description="当前队列没有任务" />
          </div>
        </a-spin>

        <div v-if="total > 0" class="queue-pager">
          <a-pagination
            v-model:current="pagination.current"
            v-model:page-size="pagination.pageSize"
            :total="total"
            :page-size-options="[20, 50]"
            size="small"
            show-total
            @change="loadTasks()"
            @page-size-change="onPageSizeChange"
          />
        </div>
      </a-card>

      <!-- 右：订单详情 -->
      <a-card :bordered="false" class="detail-card">
        <a-spin :loading="detailLoading" style="width: 100%">
          <template v-if="detail">
            <div class="detail-head">
              <div class="detail-title">
                <span class="detail-order copyable" title="点击复制订单号" @click="copyText(detail.order.order_no, '订单号')">{{ detail.order.order_no }}</span>
                <a-tag :color="orderStatusColor(detail.order.status)">{{ detail.order.statusText }}</a-tag>
              </div>
              <a-button v-if="perm.has('order.view')" size="mini" @click="openOrderDetail">查看订单</a-button>
            </div>

            <div class="order-grid">
              <div class="og-item"><span>产品</span><b class="copyable" title="查看产品详情" @click.stop="openProduct(detail.order.product_id)">{{ detail.order.product_title || '—' }}</b></div>
              <div class="og-item"><span>客户</span><b><span class="copyable" title="点击复制客户姓名" @click="copyText(detail.order.receiver_name || '', '客户姓名')">{{ detail.order.receiver_name }}</span> · <span class="copyable" title="点击复制手机号" @click="copyText(detail.order.receiver_phone || '', '手机号')">{{ detail.order.receiver_phone }}</span></b></div>
              <div class="og-item"><span>下单时间</span><b>{{ detail.order.created_at }}</b></div>
              <div class="og-item"><span>生产号码</span><b class="copyable" title="点击复制生产号码" @click="copyText(detail.order.select_number || '', '生产号码')">{{ detail.order.select_number || '—' }}</b></div>
              <div class="og-item"><span>物流</span><b class="copyable" title="点击复制物流单号" @click="copyText(detail.order.express_no || '', '物流单号')">{{ detail.order.express_company || '—' }} {{ detail.order.express_no || '' }}</b></div>
              <div v-if="detail.order.spec_name" class="og-item"><span>套餐规格</span><b>{{ detail.order.spec_name }}<template v-if="detail.order.spec_desc"> · {{ detail.order.spec_desc }}</template></b></div>
              <div v-if="perm.has('order.finance_view')" class="og-item"><span>支付</span><b>{{ detail.order.payMethodText || '—' }} ¥{{ Number(detail.order.pay_amount || 0).toFixed(2) }}</b></div>
              <div class="og-item span2"><span>地址</span><b class="copyable" title="点击复制收货地址" @click="copyText(`${detail.order.region || ''} ${detail.order.receiver_address || ''}`, '收货地址')">{{ detail.order.region }} {{ detail.order.receiver_address }}</b></div>
              <div v-if="detail.order.admin_note" class="og-item span2"><span>备注</span><b>{{ detail.order.admin_note }}</b></div>
            </div>

            <template v-if="detail.flows.length">
              <a-tabs v-if="detail.flows.length > 1" v-model:active-key="activeFlowId" size="small" class="flow-tabs">
                <a-tab-pane v-for="f in detail.flows" :key="String(f.id)" :title="`${f.flow_name}（v${f.flow_version}）`" />
              </a-tabs>

              <template v-if="activeFlow">
                <div class="flow-status-line">
                  <span>当前节点：<b>{{ activeFlow.current_node_title || '—' }}</b></span>
                  <a-tag :color="activeFlow.status === 1 ? 'arcoblue' : activeFlow.status === 2 ? 'green' : 'gray'">
                    {{ activeFlow.statusText }}
                  </a-tag>
                </div>

                <div class="stepper">
                  <div
                    v-for="(s, i) in activeFlow.steps"
                    :key="s.key"
                    class="step"
                    :class="`is-${s.state}`"
                  >
                    <div class="step-line" v-if="i < activeFlow.steps.length - 1" />
                    <div class="step-dot">{{ s.state === 'done' ? '✓' : i + 1 }}</div>
                    <div class="step-title">{{ s.title }}</div>
                    <div class="step-desc">{{ stepDesc(s) }}</div>
                  </div>
                </div>

                <div v-if="activeFlow.current_run && activeFlow.status === 1" class="node-panel">
                  <div class="node-panel-head">
                    <div>
                      <b>{{ activeFlow.current_node_title || activeFlow.current_run.node_title }}</b>
                      <span class="node-meta">
                        {{ runStatusText(activeFlow.current_run.status) }}
                        <template v-if="activeFlow.current_run.due_at"> · 截止 {{ activeFlow.current_run.due_at }}</template>
                        <template v-if="activeFlow.current_run.next_at"> · 回访 {{ activeFlow.current_run.next_at }}</template>
                      </span>
                    </div>
                    <a-tag v-if="isRunOverdue(activeFlow.current_run)" color="red">已逾期</a-tag>
                  </div>

                  <a-alert v-if="Number(activeFlow.current_run.status) === 6" type="error" class="mb12">
                    {{ activeFlow.current_run.error_msg || '节点自动执行失败' }}
                  </a-alert>

                  <template v-if="String(activeFlow.current_run.node_type) === 'manual'">
                    <div v-for="(a, ai) in nodeActions" :key="ai" class="action-block">
                      <template v-if="a.type === 'instruction'">
                        <div class="instruction">{{ a.content }}</div>
                      </template>
                      <template v-else-if="a.type === 'copy'">
                        <a-button size="small" @click="copyAction(a.text || '')">
                          <template #icon><icon-copy /></template>
                          {{ a.label || '复制话术' }}
                        </a-button>
                      </template>
                      <template v-else-if="a.type === 'link'">
                        <a-button size="small" @click="openActionLink(a.url || '')">
                          <template #icon><icon-link /></template>
                          {{ a.label || '打开链接' }}
                        </a-button>
                      </template>
                      <template v-else-if="a.type === 'call'">
                        <a :href="`tel:${detail.order.receiver_phone}`" class="call-link">
                          <icon-phone /> 拨打 {{ detail.order.receiver_phone }}
                        </a>
                      </template>
                      <template v-else-if="a.type === 'form'">
                        <div v-for="f in (a.fields || [])" :key="f.key" class="form-row">
                          <label>{{ f.label }}<em v-if="f.required">*</em></label>
                          <a-select
                            v-if="f.type === 'select' || f.type === 'radio'"
                            v-model="actionForm[f.key]"
                            size="small"
                            style="width: 100%"
                          >
                            <a-option v-for="o in (f.options || [])" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                          </a-select>
                          <a-switch v-else-if="f.type === 'switch'" v-model="actionForm[f.key]" size="small" class="form-switch" />
                          <a-textarea
                            v-else-if="f.type === 'textarea'"
                            v-model="actionForm[f.key]"
                            :auto-size="{ minRows: 2, maxRows: 4 }"
                            size="small"
                          />
                          <a-input v-else v-model="actionForm[f.key]" size="small" />
                        </div>
                      </template>
                      <template v-else-if="a.type === 'upload'">
                        <a-alert type="info">材料上传请到订单详情 → 客户信息 → 材料照片处理</a-alert>
                      </template>
                      <template v-else>
                        <a-tag color="gray">{{ a.type }}</a-tag>
                        <span class="action-hint">{{ a.label || '该动作请在订单详情中处理' }}</span>
                      </template>
                    </div>

                    <div v-for="f in (activeFlow.current_node?.fields || [])" :key="f.key" class="form-row">
                      <label>{{ f.label }}<em v-if="f.required">*</em></label>
                      <a-select
                        v-if="f.type === 'select' || f.type === 'radio'"
                        v-model="actionForm[f.key]"
                        size="small"
                        style="width: 100%"
                      >
                        <a-option v-for="o in (f.options || [])" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                      </a-select>
                      <a-switch v-else-if="f.type === 'switch'" v-model="actionForm[f.key]" size="small" class="form-switch" />
                      <a-textarea
                        v-else-if="f.type === 'textarea'"
                        v-model="actionForm[f.key]"
                        :auto-size="{ minRows: 2, maxRows: 4 }"
                        size="small"
                      />
                      <a-input v-else v-model="actionForm[f.key]" size="small" />
                    </div>
                  </template>

                  <div class="node-actions">
                    <a-button
                      v-if="canClaim"
                      type="primary"
                      size="small"
                      :loading="acting"
                      @click="claimCurrent"
                    >认领任务</a-button>

                    <template v-if="canComplete">
                      <a-button type="primary" size="small" :loading="acting" @click="completeCurrent">完成当前节点</a-button>
                      <a-button size="small" :loading="acting" @click="openAction('defer')">延后回访</a-button>
                      <a-button v-if="perm.has('follow.skip')" size="small" @click="openAction('skip')">跳过节点</a-button>
                      <a-button v-if="perm.has('follow.force')" status="warning" size="small" @click="openAction('force')">强行完成</a-button>
                    </template>
                    <a-button v-if="perm.has('follow.assign') && perm.has('admin.view')" size="small" @click="openAction('reassign')">转交</a-button>
                  </div>
                </div>

                <a-empty v-else-if="activeFlow.status === 2" description="流程已完成，可在业务时间线查看处理记录" />
                <a-empty v-else-if="activeFlow.status === 3" description="流程已取消" />
                <a-empty v-else description="流程当前在等待条件或自动节点，无需人工处理" />

                <div class="timeline">
                  <div class="timeline-title">业务时间线（{{ detail.logs.length }}）</div>
                  <div v-for="log in detail.logs" :key="log.id" class="timeline-item">
                    <span class="timeline-dot" />
                    <div class="timeline-body">
                      <div class="timeline-head">
                        <b>{{ logActionLabel(log.action_type) }}</b>
                        <span>{{ log.operator_name || '系统' }} · {{ log.created_at }}</span>
                      </div>
                      <div v-if="logText(log)" class="timeline-text">{{ logText(log) }}</div>
                    </div>
                  </div>
                </div>
              </template>
            </template>

            <a-empty v-else description="该订单没有跟进流程实例" />
          </template>
          <a-empty v-else description="从左侧选择一个任务" />
        </a-spin>
      </a-card>
    </div>

    <!-- 动作弹窗 -->
    <a-modal
      v-model:visible="actionVisible"
      :title="actionTitle"
      :width="460"
      @before-ok="submitAction"
    >
      <a-form :model="actionForm" layout="vertical">
        <a-form-item v-if="actionType === 'defer'" label="下次回访时间" required>
          <a-date-picker v-model="deferAt" show-time value-format="YYYY-MM-DD HH:mm:ss" style="width: 100%" />
        </a-form-item>
        <a-form-item v-if="actionType === 'reassign'" label="转交给" required>
          <a-select v-model="reassignAdminId" allow-search style="width: 100%">
            <a-option v-for="a in adminOptions" :key="a.id" :value="a.id">{{ a.name }}（{{ a.username }}）</a-option>
          </a-select>
        </a-form-item>
        <a-form-item :label="actionType === 'defer' ? '延后原因' : '原因'" :required="actionType !== 'defer'">
          <a-textarea v-model="actionReason" :max-length="255" show-word-limit :auto-size="{ minRows: 3 }" />
        </a-form-item>
      </a-form>
    </a-modal>

    <!-- 未配置流程 -->
    <a-modal v-model:visible="unconfiguredVisible" title="未配置流程" :footer="false" :width="760">
      <div class="unconfigured-toolbar">
        <a-input-search
          v-model="unconfiguredKeyword"
          allow-clear
          placeholder="搜索订单号 / 客户 / 手机号"
          @search="loadUnconfigured(1)"
          @press-enter="loadUnconfigured(1)"
        />
        <span class="unconfigured-total">共 {{ unconfiguredTotal }} 单</span>
      </div>
      <a-spin :loading="unconfiguredLoading" style="width: 100%">
        <div class="unconfigured-list">
          <div v-for="o in unconfiguredList" :key="o.id" class="unconfigured-row">
            <div>
              <b>{{ o.order_no }}</b>
              <span class="cell-sub">{{ o.product_title || '—' }} · {{ o.receiver_name }} · {{ o.receiver_phone }}</span>
            </div>
            <a-button size="small" type="primary" @click="openStart(o)">选择流程并启动</a-button>
          </div>
        </div>
        <a-empty v-if="!unconfiguredList.length && !unconfiguredLoading" description="没有匹配的在途订单" />
        <div v-if="unconfiguredTotal > unconfiguredPageSize" class="unconfigured-pager">
          <a-pagination
            v-model:current="unconfiguredPage"
            :total="unconfiguredTotal"
            :page-size="unconfiguredPageSize"
            size="small"
            show-total
            @change="loadUnconfigured"
          />
        </div>
      </a-spin>
    </a-modal>

    <OrderDetailDrawer v-model:visible="orderDetailVisible" :order-id="orderDetailId" />

    <ProductDetail v-model:visible="productVisible" :product="productDetail" :loading="productLoading" />

    <a-modal
      v-model:visible="startVisible"
      title="启动跟进流程"
      :width="440"
      @before-ok="submitStart"
    >
      <a-form :model="startForm" layout="vertical">
        <a-form-item label="订单">
          <a-input :model-value="startOrder?.order_no" disabled />
        </a-form-item>
        <a-form-item label="跟进流程" required>
          <a-select v-model="startForm.flow_id" allow-search style="width: 100%">
            <a-option v-for="f in flowOptions" :key="f.id" :value="f.id">{{ f.name }}（v{{ f.current_version }}）</a-option>
          </a-select>
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import { useRoute, useRouter } from 'vue-router';
  import usePermission from '@/hooks/permission';
  import { useUserStore } from '@/store';
  import { getAdminList } from '@/api/admin';
  import { getProductList, getProductDetail } from '@/api/channel';
  import { serviceRegionsText, loadRegions } from '@/utils/region';
  import OrderDetailDrawer from '@/components/order-detail-drawer/index.vue';
  import ProductDetail from '@/components/product-detail/index.vue';
  import {
    claimFollowTask, completeFollowTask, deferFollowTask, FollowDetail, FollowFlowOption,
    FollowStats, FollowTask, forceFollowTask, getFollowDetail, getFollowFlowOptions,
    getFollowStats, getFollowTasks, getUnconfiguredOrders, reassignFollowTask, skipFollowTask,
    startFollow,
  } from '@/api/follow';

  defineProps<{ embedded?: boolean }>();

  const perm = usePermission();
  const router = useRouter();
  const route = useRoute();
  const userStore = useUserStore();

  const loading = ref(false);
  const detailLoading = ref(false);
  const acting = ref(false);
  const stats = reactive<FollowStats>({
    current: 0, deferred: 0, overdue: 0, unassigned: 0, completed: 0, unconfigured: 0,
  });
  const tasks = ref<FollowTask[]>([]);
  const total = ref(0);
  const detail = ref<FollowDetail | null>(null);
  const selectedOrderId = ref(0);
  const activeFlowId = ref('');

  // 产品详情（与订单管理页共用同一个只读弹窗）
  const productVisible = ref(false);
  const productLoading = ref(false);
  const productDetail = ref<Record<string, any> | null>(null);
  const openProduct = async (productId?: number | null) => {
    if (!productId) {
      Message.warning('产品不存在或已删除');
      return;
    }
    // 有些账号只有跟进权限、没有产品权限，避免点击产品名触发 403
    if (!perm.has('product.view')) {
      Message.warning('没有查看产品详情的权限');
      return;
    }
    productVisible.value = true;
    productLoading.value = true;
    productDetail.value = null;
    try {
      // 可发地区是 6 位码，必须先加载区划缓存再转名称（并发请求，不增加等待）
      const [res] = await Promise.all([getProductDetail(productId), loadRegions()]);
      productDetail.value = {
        ...res.data,
        regionText: serviceRegionsText(
          res.data.service_regions,
          Number(res.data.region_mode) === 2 ? 2 : 1,
        ),
      };
    } catch {
      Message.error('产品不存在或已删除');
      productVisible.value = false;
    } finally {
      productLoading.value = false;
    }
  };
  const actionForm = reactive<Record<string, any>>({});

  const scope = ref('mine');
  const bucket = ref('current');
  const keyword = ref('');
  const productId = ref<number | undefined>();
  const productOptions = ref<Array<{ label: string; value: number }>>([]);
  const pagination = reactive({ current: 1, pageSize: 20 });

  const allKpis = [
    { key: 'current', label: '现在处理', tone: 'blue' },
    { key: 'deferred', label: '延后处理', tone: 'orange' },
    { key: 'overdue', label: '逾期', tone: 'red' },
    { key: 'unassigned', label: '待分配', tone: 'gray' },
    { key: 'unconfigured', label: '未配置流程', tone: 'gray' },
    { key: 'completed', label: '已完成', tone: 'green' },
  ] as const;

  // 「未配置流程」弹窗依赖 follow.flow，没有配置权限时不展示该指标
  const kpis = computed(() => allKpis.filter((k) => k.key !== 'unconfigured' || perm.has('follow.flow')));

  const buckets = [
    { value: 'current', label: '现在处理' },
    { value: 'deferred', label: '延后处理' },
    { value: 'overdue', label: '逾期' },
    { value: 'unassigned', label: '待分配' },
    { value: 'completed', label: '已完成' },
  ];

  const bucketLabel = (b: string) => buckets.find((x) => x.value === b)?.label || '任务';
  const bucketColor = (b: string) => ({
    current: 'arcoblue', deferred: 'orange', overdue: 'red', unassigned: 'gray', completed: 'green',
  } as Record<string, string>)[b] || 'gray';
  const runStatusText = (s: any) => ({
    0: '待处理', 1: '处理中', 2: '延后处理', 3: '已完成', 4: '已跳过', 5: '已取消', 6: '执行失败',
  } as Record<number, string>)[Number(s)] || '';
  const orderStatusColor = (s: number) => ({ 1: 'orange', 2: 'arcoblue', 3: 'green', 4: 'red', 5: 'red' } as Record<number, string>)[s] || 'gray';

  const activeFlow = computed(() => {
    if (!detail.value) return null;
    return detail.value.flows.find((f) => String(f.id) === activeFlowId.value) || detail.value.flows[0] || null;
  });
  const currentNode = computed(() => activeFlow.value?.current_node || null);
  const nodeActions = computed(() => {
    const actions = currentNode.value?.actions;
    return Array.isArray(actions) ? actions.filter((a: any) => a && typeof a === 'object') : [];
  });
  const canClaim = computed(() => {
    if (!perm.has('follow.handle')) return false;
    const run = activeFlow.value?.current_run;
    if (!run || Number(run.node_type) === 0) return false;
    if (String(run.node_type) !== 'manual') return false;
    if (![0, 1].includes(Number(run.status))) return false;
    if (Number(run.assignee_id) > 0) return Number(run.assignee_id) === Number(userStore.accountId);
    return perm.has('follow.handle');
  });
  const canComplete = computed(() => {
    if (!perm.has('follow.handle')) return false;
    const run = activeFlow.value?.current_run;
    return !!run
      && String(run.node_type) === 'manual'
      && [0, 1].includes(Number(run.status))
      && (Number(run.assignee_id || 0) === 0 || Number(run.assignee_id) === Number(userStore.accountId) || perm.has('follow.view.all'));
  });

  const dueText = (t: FollowTask) => {
    const status = Number(t.status);
    if (status === 3 || status === 4) {
      const at = t.completed_at ? String(t.completed_at).slice(0, 16) : '';
      return `${status === 4 ? '已跳过' : '已完成'}${at ? ` · ${at}` : ''}`;
    }
    const due = t.next_at || t.due_at;
    if (!due) return '未设置截止';
    const overdue = new Date(String(due).replace(/-/g, '/')).getTime() < Date.now();
    return overdue ? `已逾期 · ${due}` : `截止 ${due}`;
  };
  const stepDesc = (s: any) => s.runStatusText || (s.state === 'current' ? '当前' : s.state === 'done' ? '已完成' : '未开始');
  const isRunOverdue = (run: any) => {
    if (!run) return false;
    if (![0, 1, 2].includes(Number(run.status))) return false;
    const due = run.next_at || run.due_at;
    return !!due && new Date(String(due).replace(/-/g, '/')).getTime() < Date.now();
  };

  const loadStats = async () => {
    try {
      const res = await getFollowStats(scope.value === 'mine' ? { scope: 'mine' } : {});
      Object.assign(stats, res.data);
    } catch {
      /* 静默 */
    }
  };

  const loadTasks = async (autoSelect = false) => {
    loading.value = true;
    try {
      const res = await getFollowTasks({
        scope: scope.value,
        bucket: bucket.value,
        keyword: keyword.value || undefined,
        productId: productId.value,
        page: pagination.current,
        pageSize: pagination.pageSize,
      });
      tasks.value = res.data.list || [];
      total.value = res.data.total || 0;
      if (autoSelect) {
        if (tasks.value.length) {
          await selectOrder(tasks.value[0].order_id);
          syncOrderQuery(tasks.value[0].order_id);
        } else {
          selectedOrderId.value = 0;
          detail.value = null;
          syncOrderQuery(null);
        }
      }
    } finally {
      loading.value = false;
    }
  };

  const reloadTasks = async () => {
    pagination.current = 1;
    await Promise.all([loadStats(), loadTasks(true)]);
  };

  let selectSeq = 0;
  const selectOrder = async (orderId: number) => {
    const seq = ++selectSeq;
    const prevId = selectedOrderId.value;
    selectedOrderId.value = orderId;
    detailLoading.value = true;
    try {
      const res = await getFollowDetail(orderId);
      // 快速连续点击时丢弃过期响应，避免先返回的旧任务覆盖新任务详情
      if (seq !== selectSeq) return;
      detail.value = res.data;
      const flows = res.data.flows || [];
      const running = flows.find((f) => Number(f.status) === 1) || flows[0];
      activeFlowId.value = running ? String(running.id) : '';
      resetActionForm();
    } catch (e) {
      // 失败时回滚选中项，保证「查看订单」等操作与当前详情一致
      if (seq === selectSeq) {
        selectedOrderId.value = prevId;
        if (!prevId) detail.value = null;
      }
      throw e;
    } finally {
      if (seq === selectSeq) detailLoading.value = false;
    }
  };

  /** 同步 URL 中的 order_id（路由已设 keepQueryState，不会重建页面） */
  const syncOrderQuery = (orderId: number | null) => {
    const query = { ...route.query };
    if (orderId && orderId > 0) {
      query.order_id = String(orderId);
    } else {
      delete query.order_id;
    }
    router.replace({ query });
  };

  /** 点击任务卡片：选中并写入 URL */
  const onTaskClick = async (orderId: number) => {
    try {
      await selectOrder(orderId);
      syncOrderQuery(orderId);
    } catch {
      /* 订单被删除/无权查看时保留当前详情，错误由请求拦截器提示 */
    }
  };

  /** 根据当前节点状态推断任务所属 KPI 桶 */
  const deriveBucket = (run: any): string | null => {
    if (!run) return null;
    const status = Number(run.status);
    const ts = (v: any) => (v ? new Date(String(v).replace(' ', 'T')).getTime() || 0 : 0);
    const now = Date.now();
    if (status === 2) {
      return ts(run.next_at) > now ? 'deferred' : 'overdue';
    }
    if (status === 0 || status === 1) {
      if (run.due_at && ts(run.due_at) < now) return 'overdue';
      return run.assignee_id ? 'current' : 'unassigned';
    }
    return null;
  };

  /** 从通知/外链定位订单，并把 KPI/队列切到该任务所在桶 */
  const focusOrder = async (orderId: number) => {
    await selectOrder(orderId);
    const nextBucket = deriveBucket(activeFlow.value?.current_run);
    if (nextBucket) bucket.value = nextBucket;
    // 主管从通知进入时任务可能不属于自己，切到「全部任务」确保目标在队列里
    if (perm.has('follow.view.all')) scope.value = 'all';
  };

  watch(
    () => route.query.order_id,
    async (v) => {
      const orderId = Number(v || 0);
      if (orderId > 0 && orderId !== selectedOrderId.value) {
        try {
          await focusOrder(orderId);
        } catch {
          /* 订单不存在/无权查看，错误由请求拦截器提示 */
        }
        await loadTasks(false);
      }
    }
  );

  const refreshAll = async () => {
    await Promise.all([loadStats(), loadTasks(false)]);
    if (selectedOrderId.value) await selectOrder(selectedOrderId.value);
  };

  defineExpose({ refresh: refreshAll });

  const onKpiClick = async (key: string) => {
    if (key === 'unconfigured') {
      if (!perm.has('follow.flow')) return;
      await openUnconfigured();
      return;
    }
    bucket.value = key;
    pagination.current = 1;
    await loadTasks(true);
  };

  const resetActionForm = () => {
    Object.keys(actionForm).forEach((k) => delete actionForm[k]);
    const node: any = activeFlow.value?.current_node;
    const fields: any[] = [];
    if (Array.isArray(node?.fields)) fields.push(...node.fields);
    for (const a of node?.actions || []) {
      if (a?.type === 'form' && Array.isArray(a.fields)) fields.push(...a.fields);
    }
    fields.forEach((f) => {
      if (f?.key) actionForm[f.key] = f.default ?? (f.type === 'switch' ? false : '');
    });
  };

  watch(activeFlowId, () => resetActionForm());

  const claimCurrent = async () => {
    const run = activeFlow.value?.current_run;
    if (!run) return;
    acting.value = true;
    try {
      const res: any = await claimFollowTask(Number(run.id));
      Message.success(res.msg || '已认领');
      bucket.value = 'current';
      await refreshAll();
    } finally {
      acting.value = false;
    }
  };

  const completeCurrent = async () => {
    const run = activeFlow.value?.current_run;
    if (!run) return;
    acting.value = true;
    try {
      const res: any = await completeFollowTask(Number(run.id), { ...actionForm });
      Message.success(res.msg || '已完成');
      await refreshAll();
    } finally {
      acting.value = false;
    }
  };

  // 动作弹窗
  const actionVisible = ref(false);
  const actionType = ref<'defer' | 'skip' | 'force' | 'reassign'>('defer');
  const actionReason = ref('');
  const deferAt = ref('');
  const reassignAdminId = ref<number | undefined>();
  const adminOptions = ref<Array<{ id: number; name: string; username: string }>>([]);
  const actionTitle = computed(() => ({
    defer: '延后回访', skip: '跳过节点', force: '强行完成节点', reassign: '转交任务',
  } as Record<string, string>)[actionType.value]);

  const openAction = (type: 'defer' | 'skip' | 'force' | 'reassign') => {
    actionType.value = type;
    actionReason.value = '';
    deferAt.value = '';
    reassignAdminId.value = undefined;
    actionVisible.value = true;
  };

  const submitAction = async () => {
    const run = activeFlow.value?.current_run;
    if (!run) return false;
    if (actionType.value === 'defer' && !deferAt.value) {
      Message.warning('请选择回访时间');
      return false;
    }
    if (actionType.value !== 'defer' && !actionReason.value.trim()) {
      Message.warning('请填写原因');
      return false;
    }
    if (actionType.value === 'reassign' && !reassignAdminId.value) {
      Message.warning('请选择转交人');
      return false;
    }
    acting.value = true;
    try {
      if (actionType.value === 'defer') {
        await deferFollowTask(Number(run.id), deferAt.value, actionReason.value.trim());
      } else if (actionType.value === 'skip') {
        await skipFollowTask(Number(run.id), actionReason.value.trim());
      } else if (actionType.value === 'force') {
        await forceFollowTask(Number(run.id), actionReason.value.trim());
      } else {
        await reassignFollowTask(Number(run.id), Number(reassignAdminId.value));
      }
      Message.success('操作成功');
      actionVisible.value = false;
      await refreshAll();
      return true;
    } catch {
      return false;
    } finally {
      acting.value = false;
    }
  };

  const copyText = async (text: any, label = '内容') => {
    const v = String(text ?? '').trim();
    if (!v) return;
    let ok = false;
    try {
      await navigator.clipboard.writeText(v);
      ok = true;
    } catch {
      // HTTP 站点 / 无剪贴板权限时降级
      try {
        const ta = document.createElement('textarea');
        ta.value = v;
        ta.style.position = 'fixed';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        ok = document.execCommand('copy');
        document.body.removeChild(ta);
      } catch {
        ok = false;
      }
    }
    if (ok) {
      Message.success(`已复制${label}`);
    } else {
      Message.warning('复制失败，请手动复制');
    }
  };

  const copyAction = (text: string) => copyText(text, '话术');
  const openActionLink = (url: string) => {
    if (!url) return;
    window.open(url, '_blank', 'noopener');
  };
  const orderDetailVisible = ref(false);
  const orderDetailId = ref(0);
  const openOrderDetail = () => {
    if (!selectedOrderId.value) return;
    orderDetailId.value = selectedOrderId.value;
    orderDetailVisible.value = true;
  };

  const logActionLabel = (type: string) => ({
    start: '启动流程', enter: '进入节点', claim: '认领任务', complete: '完成节点',
    force: '强行完成', skip: '跳过节点', defer: '延后回访', resume: '恢复处理',
    reassign: '转交任务', cancel: '流程取消', end: '流程结束', wait: '等待条件',
    finish: '流程结束', error: '自动执行失败',
  } as Record<string, string>)[type] || type;
  const logText = (log: any) => {
    const c = log.content || {};
    if (c.reason) return `原因：${c.reason}`;
    if (c.next_at) return `下次回访：${c.next_at}`;
    if (c.result && typeof c.result === 'object') {
      const vals = Object.entries(c.result).filter(([, v]) => v !== '' && v !== null);
      if (vals.length) return vals.map(([k, v]) => `${k}：${v}`).join(' · ');
    }
    if (c.error) return c.error;
    return '';
  };

  // 未配置流程
  const unconfiguredVisible = ref(false);
  const unconfiguredLoading = ref(false);
  const unconfiguredList = ref<FollowTask[]>([]);
  const unconfiguredKeyword = ref('');
  const unconfiguredPage = ref(1);
  const unconfiguredPageSize = 20;
  const unconfiguredTotal = ref(0);
  const flowOptions = ref<FollowFlowOption[]>([]);
  const startVisible = ref(false);
  const startOrder = ref<FollowTask | null>(null);
  const startFlowId = ref<number | undefined>();
  const startForm = reactive({ flow_id: undefined as number | undefined });

  const loadUnconfigured = async (page = unconfiguredPage.value) => {
    unconfiguredLoading.value = true;
    try {
      const res = await getUnconfiguredOrders({
        page,
        pageSize: unconfiguredPageSize,
        keyword: unconfiguredKeyword.value.trim() || undefined,
      });
      unconfiguredList.value = res.data.list || [];
      unconfiguredTotal.value = Number(res.data.total || 0);
      unconfiguredPage.value = Number(res.data.page || page);
    } finally {
      unconfiguredLoading.value = false;
    }
  };

  const openUnconfigured = async () => {
    unconfiguredVisible.value = true;
    unconfiguredKeyword.value = '';
    unconfiguredPage.value = 1;
    await loadUnconfigured(1);
  };
  const openStart = (o: FollowTask) => {
    startOrder.value = o;
    startFlowId.value = flowOptions.value[0]?.id;
    startForm.flow_id = startFlowId.value;
    startVisible.value = true;
  };
  const submitStart = async () => {
    if (!startOrder.value || !startFlowId.value) {
      Message.warning('请选择流程');
      return false;
    }
    try {
      startFlowId.value = startForm.flow_id;
      const res: any = await startFollow(startOrder.value.id, startFlowId.value);
      Message.success(res.msg || '已启动');
      startVisible.value = false;
      unconfiguredVisible.value = false;
      await refreshAll();
      return true;
    } catch {
      return false;
    }
  };

  onMounted(async () => {
    // 各选项依赖不同权限，按权限分别加载，避免越权请求弹出 403
    const jobs: Array<Promise<void>> = [];
    if (perm.has('follow.flow')) {
      jobs.push(getFollowFlowOptions().then((flowRes) => {
        flowOptions.value = flowRes.data.list || [];
      }).catch(() => undefined));
    }
    if (perm.has('product.view')) {
      jobs.push((async () => {
        const all: any[] = [];
        for (let page = 1; page <= 100; page += 1) {
          const prodRes: any = await getProductList({ page, pageSize: 50 });
          const rows = prodRes.data?.list || [];
          all.push(...rows);
          if (all.length >= Number(prodRes.data?.total ?? 0) || rows.length < 50) break;
        }
        productOptions.value = all.map((p: any) => ({ label: p.title, value: p.id }));
      })().catch(() => undefined));
    }
    if (perm.has('follow.assign') && perm.has('admin.view')) {
      jobs.push((async () => {
        const all: any[] = [];
        for (let page = 1; page <= 100; page += 1) {
          const adminRes: any = await getAdminList({ page, pageSize: 100 });
          const rows = adminRes.data?.list || [];
          all.push(...rows);
          if (all.length >= Number(adminRes.data?.total ?? 0) || rows.length < 100) break;
        }
        adminOptions.value = all
          .filter((a: any) => a.status === 1)
          .map((a: any) => ({ id: a.id, name: a.name || a.username, username: a.username }));
      })().catch(() => undefined));
    }
    await Promise.all(jobs);
    const targetOrderId = Number(route.query.order_id || 0);
    if (targetOrderId > 0) {
      // 通知/外链：先定位订单并按任务状态切到对应 KPI 桶，再加载队列
      try {
        await focusOrder(targetOrderId);
      } catch {
        /* 订单不存在/无权查看，错误由请求拦截器提示 */
      }
      await Promise.all([loadStats(), loadTasks(false)]);
    } else {
      await Promise.all([loadStats(), loadTasks(true)]);
    }
  });

  const onPageSizeChange = (size: number) => {
    pagination.pageSize = size;
    pagination.current = 1;
    loadTasks();
  };
</script>

<style scoped lang="less">
  .follow-page {
    padding: 0 20px 20px;
  }

  .follow-page.is-embedded {
    padding: 0;
  }

  .page-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 16px;
  }

  .page-head h1 {
    margin: 0;
    color: var(--color-text-1);
    font-size: 20px;
    font-weight: 600;
  }

  .page-head p {
    margin: 4px 0 0;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .kpi-row {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 16px;
  }

  .kpi-card {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 16px;
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
    background: var(--color-bg-2);
    color: inherit;
    cursor: pointer;
    font: inherit;
    text-align: left;
    transition: all 0.15s;

    &:hover,
    &.is-active {
      border-color: rgb(var(--arcoblue-6));
      background: rgba(var(--arcoblue-6), 0.05);
    }
  }

  .kpi-label {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .kpi-value {
    color: var(--color-text-1);
    font-size: 24px;
    letter-spacing: -0.5px;
  }

  .kpi-card.is-red .kpi-value { color: rgb(var(--red-6)); }
  .kpi-card.is-orange .kpi-value { color: rgb(var(--orange-6)); }
  .kpi-card.is-green .kpi-value { color: rgb(var(--green-6)); }

  .workbench {
    display: flex;
    align-items: flex-start;
    gap: 16px;
  }

  .queue-card {
    flex: 0 0 380px;
    width: 380px;
    min-height: 720px;
    border-radius: 8px;
  }

  .detail-card {
    flex: 1;
    min-width: 0;
    min-height: 720px;
    border-radius: 8px;
  }

  .queue-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 12px;
  }

  .queue-head b {
    color: var(--color-text-1);
    font-size: 14px;
  }

  .queue-total {
    margin-left: 8px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .queue-filters {
    display: flex;
    gap: 8px;
    margin-bottom: 8px;

    &.second {
      margin-bottom: 12px;
    }
  }

  .task-list {
    min-height: 560px;
  }

  .copyable {
    cursor: pointer;

    &:hover {
      color: rgb(var(--arcoblue-6));
      text-decoration: underline;
    }
  }

  .task-card {
    display: block;
    width: 100%;
    margin-bottom: 8px;
    padding: 12px;
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
    background: var(--color-bg-2);
    color: inherit;
    cursor: pointer;
    font: inherit;
    text-align: left;
    transition: all 0.15s;

    &:hover {
      border-color: rgba(var(--arcoblue-6), 0.5);
    }

    &.is-active {
      border-color: rgb(var(--arcoblue-6));
      background: rgba(var(--arcoblue-6), 0.04);
    }

    &.is-overdue {
      border-left: 3px solid rgb(var(--red-6));
    }
  }

  .task-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
  }

  .task-order {
    color: var(--color-text-1);
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 13px;
    font-weight: 600;
  }

  .task-product {
    margin-top: 7px;
    overflow: hidden;
    color: var(--color-text-1);
    font-size: 13px;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .task-customer,
  .task-node,
  .task-bottom {
    margin-top: 4px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 17px;
  }

  .task-node {
    color: var(--color-text-2);
  }

  .task-bottom {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
  }

  .queue-pager {
    display: flex;
    justify-content: flex-end;
    margin-top: 12px;
  }

  .detail-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
  }

  .detail-title {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .detail-order {
    color: var(--color-text-1);
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 16px;
    font-weight: 600;
  }

  .order-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 10px 20px;
    padding: 14px;
    border-radius: 8px;
    background: var(--color-fill-1);
  }

  .og-item {
    display: flex;
    min-width: 0;
    gap: 8px;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 18px;

    span {
      flex: 0 0 auto;
      color: var(--color-text-3);
    }

    b {
      overflow: hidden;
      color: var(--color-text-1);
      font-weight: 500;
      text-overflow: ellipsis;
    }

    &.span2 {
      grid-column: span 2;
    }
  }

  .flow-tabs {
    margin-top: 8px;
  }

  .flow-status-line {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: 8px;
    padding: 10px 12px;
    border-radius: 8px;
    background: rgba(var(--arcoblue-6), 0.05);
    color: var(--color-text-2);
    font-size: 12px;

    b { color: var(--color-text-1); }
  }

  .stepper {
    display: flex;
    overflow-x: auto;
    gap: 0;
    padding: 20px 4px 14px;
  }

  .step {
    position: relative;
    flex: 1 0 90px;
    min-width: 90px;
    text-align: center;
  }

  .step-line {
    position: absolute;
    top: 12px;
    left: 50%;
    width: 100%;
    height: 2px;
    background: var(--color-border-2);
  }

  .step.is-done .step-line,
  .step.is-current .step-line,
  .step.is-processing .step-line {
    background: rgba(var(--green-6), 0.45);
  }

  .step-dot {
    position: relative;
    z-index: 1;
    display: inline-flex;
    width: 25px;
    height: 25px;
    align-items: center;
    justify-content: center;
    border: 1px solid var(--color-border-2);
    border-radius: 50%;
    background: var(--color-bg-2);
    color: var(--color-text-3);
    font-size: 11px;
  }

  .step.is-done .step-dot {
    border-color: rgb(var(--green-6));
    background: rgb(var(--green-6));
    color: #fff;
  }

  .step.is-current .step-dot,
  .step.is-processing .step-dot {
    border-color: rgb(var(--arcoblue-6));
    background: rgb(var(--arcoblue-6));
    color: #fff;
  }

  .step.is-deferred .step-dot {
    border-color: rgb(var(--orange-6));
    color: rgb(var(--orange-6));
  }

  .step.is-error .step-dot {
    border-color: rgb(var(--red-6));
    background: rgb(var(--red-6));
    color: #fff;
  }

  .step-title {
    margin-top: 6px;
    overflow: hidden;
    color: var(--color-text-2);
    font-size: 12px;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .step.is-current .step-title,
  .step.is-processing .step-title {
    color: rgb(var(--arcoblue-6));
    font-weight: 600;
  }

  .step-desc {
    margin-top: 2px;
    color: var(--color-text-3);
    font-size: 10px;
  }

  .node-panel {
    margin-top: 4px;
    padding: 14px;
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
  }

  .node-panel-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;

    b {
      display: block;
      color: var(--color-text-1);
      font-size: 14px;
    }
  }

  .node-meta {
    color: var(--color-text-3);
    font-size: 11px;
  }

  .action-block {
    margin-bottom: 10px;
  }

  .instruction {
    padding: 9px 11px;
    border-radius: 6px;
    background: var(--color-fill-1);
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 18px;
  }

  .action-hint {
    margin-left: 8px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .call-link {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    color: rgb(var(--arcoblue-6));
    font-size: 12px;
  }

  .form-row {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    margin: 8px 0;

    label {
      flex: 0 0 120px;
      padding-top: 5px;
      color: var(--color-text-2);
      font-size: 12px;
      text-align: right;
    }

    em {
      margin-left: 2px;
      color: rgb(var(--red-6));
      font-style: normal;
    }

    // 开关是固定宽度控件，不能被 flex:1 / min-width:0 影响
    > :not(label):not(.form-switch) {
      flex: 1;
      min-width: 0;
    }

    > .form-switch {
      flex: 0 0 auto;
      align-self: center;
    }
  }

  .node-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 14px;
    padding-top: 12px;
    border-top: 1px solid var(--color-border-1);
  }

  .timeline {
    margin-top: 20px;
  }

  .timeline-title {
    margin-bottom: 10px;
    color: var(--color-text-1);
    font-size: 13px;
    font-weight: 600;
  }

  .timeline-item {
    display: flex;
    gap: 10px;
    padding-bottom: 12px;
  }

  .timeline-dot {
    flex: 0 0 8px;
    width: 8px;
    height: 8px;
    margin-top: 5px;
    border-radius: 50%;
    background: rgb(var(--arcoblue-6));
  }

  .timeline-body {
    min-width: 0;
    flex: 1;
  }

  .timeline-head {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    color: var(--color-text-3);
    font-size: 11px;

    b { color: var(--color-text-1); font-size: 12px; }
  }

  .timeline-text {
    margin-top: 3px;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 17px;
    word-break: break-word;
  }

  .unconfigured-toolbar {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 10px;

    :deep(.arco-input-search) { flex: 1; }
  }

  .unconfigured-total {
    flex: 0 0 auto;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .unconfigured-list {
    max-height: 52vh;
    overflow-y: auto;
    padding-right: 4px;
  }

  .unconfigured-pager {
    display: flex;
    justify-content: flex-end;
    margin-top: 12px;
  }

  .unconfigured-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 10px 0;
    border-bottom: 1px solid var(--color-border-1);

    b {
      display: block;
      color: var(--color-text-1);
      font-family: 'SF Mono', Menlo, Consolas, monospace;
      font-size: 13px;
    }
  }

  .cell-sub {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .mb12 {
    margin-bottom: 12px;
  }

  @media (max-width: 1200px) {
    .kpi-row {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }

    .workbench {
      flex-direction: column;
    }

    .queue-card {
      flex: none;
      width: 100%;
      min-height: auto;
    }

    .task-list {
      min-height: auto;
    }

    .detail-card {
      width: 100%;
    }
  }

  // 宽屏：左右两栏与屏幕高度对齐，列表/详情各自内部滚动
  @media (min-width: 1201px) {
    .follow-page.is-embedded {
      display: flex;
      flex-direction: column;
      // 订单跟进页顶部已收紧 24px，工作台同步增加可用高度，保持贴合视口
      height: calc(100vh - 224px);
      min-height: 460px;
    }

    .kpi-row {
      flex: 0 0 auto;
    }

    .workbench {
      flex: 1 1 auto;
      min-height: 0;
      align-items: stretch;
    }

    .queue-card,
    .detail-card {
      display: flex;
      flex-direction: column;
      height: 100%;
      min-height: 0;
    }

    .queue-card :deep(.arco-card-body),
    .detail-card :deep(.arco-card-body) {
      display: flex;
      flex: 1 1 auto;
      flex-direction: column;
      min-height: 0;
      overflow: hidden;
    }

    .queue-card :deep(.arco-spin) {
      flex: 1 1 auto;
      min-height: 0;
    }

    .task-list {
      height: 100%;
      min-height: 0;
      padding-right: 4px;
      overflow-y: auto;
    }

    .detail-card :deep(.arco-spin) {
      flex: 1 1 auto;
      min-height: 0;
      overflow-y: auto;
    }

    .queue-pager {
      flex: 0 0 auto;
    }
  }
</style>
