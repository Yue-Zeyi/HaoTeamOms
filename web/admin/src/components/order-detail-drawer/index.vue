<template>
  <a-drawer
    :visible="visible"
    width="860px"
    :footer="false"
    unmount-on-close
    @cancel="emit('update:visible', false)"
  >
    <template #title>
      <div class="od-title">
        <span class="od-no copyable" title="点击复制订单号" @click="copyText(order?.order_no, '订单号')">{{ order?.order_no || '订单详情' }}</span>
        <span v-if="order" class="od-sub">{{ order.created_at }}</span>
      </div>
    </template>

    <a-spin :loading="loading" style="width: 100%">
      <template v-if="order">
        <div class="od-status">
          <div class="od-status-item">
            <span>主状态</span>
            <a-tag size="small" :color="statusColor(order.status)">{{ order.statusText || '—' }}</a-tag>
          </div>
          <div class="od-status-item">
            <span>推送</span>
            <a-tag size="small" :color="order.push_status === 1 ? 'arcoblue' : order.push_status === 2 ? 'red' : 'gray'">
              {{ pushText }}
            </a-tag>
          </div>
          <div class="od-status-item">
            <span>号码</span>
            <a-tag size="small" :color="order.number_status === 3 ? 'green' : order.number_status === 2 ? 'arcoblue' : 'gray'">
              {{ order.numberText || '未选号' }}
            </a-tag>
          </div>
          <div class="od-status-item">
            <span>发货</span>
            <a-tag size="small" :color="order.ship_status === 3 ? 'green' : order.ship_status === 2 ? 'arcoblue' : 'gray'">
              {{ order.shipText || '未发货' }}
            </a-tag>
          </div>
          <div class="od-status-item">
            <span>激活</span>
            <a-tag size="small" :color="order.active_status === 2 ? 'green' : 'gray'">
              {{ order.activeText || '未激活' }}
            </a-tag>
          </div>
          <div class="od-status-item">
            <span>支付</span>
            <a-tag size="small" :color="order.pay_status === 1 ? 'green' : order.pay_status === 2 ? 'orange' : order.pay_status === 3 ? 'red' : 'gray'">
              {{ order.payText || '待支付' }}
            </a-tag>
          </div>
          <div class="od-status-item">
            <span>财务</span>
            <a-tag size="small" :color="order.financial_status === 2 ? 'green' : order.financial_status === 4 ? 'red' : 'gray'">
              {{ order.financialText || '未结算' }}
            </a-tag>
          </div>
        </div>

        <a-alert v-if="order.reject_reason" type="warning" class="mb12">
          异常原因：{{ order.reject_reason }}
        </a-alert>

        <a-tabs v-model:active-key="tab" type="line" @change="onTabChange">
          <a-tab-pane key="customer" title="客户信息">
            <a-descriptions :column="2" bordered size="small">
              <a-descriptions-item label="客户姓名"><span class="copyable" @click="copyText(order.receiver_name, '客户姓名')">{{ order.receiver_name || '—' }}</span></a-descriptions-item>
              <a-descriptions-item label="联系电话"><span class="mono copyable" @click="copyText(order.receiver_phone, '手机号')">{{ order.receiver_phone || '—' }}</span></a-descriptions-item>
              <a-descriptions-item label="身份证号">{{ order.receiver_idcard_masked || '—' }}</a-descriptions-item>
              <a-descriptions-item label="下单 IP">{{ order.create_ip || '—' }}</a-descriptions-item>
              <a-descriptions-item label="收货地区" :span="2">{{ regionText }}</a-descriptions-item>
              <a-descriptions-item label="详细地址" :span="2"><span class="copyable" @click="copyText(order.receiver_address, '收货地址')">{{ order.receiver_address || '—' }}</span></a-descriptions-item>
              <a-descriptions-item label="订单来源" :span="2">{{ sourceText }}</a-descriptions-item>
              <a-descriptions-item label="内部备注" :span="2">{{ order.admin_note || '—' }}</a-descriptions-item>
            </a-descriptions>

            <template v-if="photos.length">
              <div class="od-section">材料照片</div>
              <div class="photo-list">
                <div v-for="p in photos" :key="p.key" class="photo-item">
                  <a-image :src="p.file" width="108" height="76" fit="cover" :preview="true" />
                  <span>{{ p.label }}</span>
                </div>
              </div>
            </template>
          </a-tab-pane>

          <a-tab-pane key="product" title="产品与推送">
            <a-descriptions :column="2" bordered size="small">
              <a-descriptions-item label="产品标题" :span="2"><span class="copyable" @click="copyText(product.title, '产品名称')">{{ product.title || '—' }}</span></a-descriptions-item>
              <a-descriptions-item label="产品 ID">{{ order.product_id || '—' }}</a-descriptions-item>
              <a-descriptions-item label="产品类型">{{ product.product_type === 'broadband' ? '宽带' : '号卡' }}</a-descriptions-item>
              <a-descriptions-item label="月租">{{ product.monthly_fee ?? '—' }}</a-descriptions-item>
              <a-descriptions-item label="结算">{{ order.rebateText || product.rebate_type || '—' }}</a-descriptions-item>
              <a-descriptions-item label="佣金">¥{{ money(order.commission ?? product.commission) }}</a-descriptions-item>
              <a-descriptions-item label="上游渠道">{{ order.channelName || '本地' }}</a-descriptions-item>
              <a-descriptions-item label="上游编码">{{ order.channelProductCode || '—' }}</a-descriptions-item>
              <a-descriptions-item label="上游单号" :span="2">{{ order.channel_order_no || '—' }}</a-descriptions-item>
              <a-descriptions-item label="渠道备注" :span="2">{{ order.channelNote || '—' }}</a-descriptions-item>
              <a-descriptions-item label="上游状态" :span="2">{{ order.upstream_status_text || '—' }}</a-descriptions-item>
            </a-descriptions>

            <div class="od-section">推送记录（{{ pushes.length }} 次）</div>
            <a-table v-if="pushes.length" :data="pushes" :pagination="false" size="small" :bordered="false" row-key="id">
              <template #columns>
                <a-table-column title="版本" :width="64"><template #cell="{ record }">v{{ record.push_no }}</template></a-table-column>
                <a-table-column title="状态" :width="90">
                  <template #cell="{ record }">
                    <a-tag size="small" :color="record.status === 1 ? 'green' : record.status === 2 ? 'red' : 'gray'">{{ pushStatusText(record.status) }}</a-tag>
                  </template>
                </a-table-column>
                <a-table-column title="上游单号" :width="170"><template #cell="{ record }"><span class="mono">{{ record.api_order_id || '—' }}</span></template></a-table-column>
                <a-table-column title="推送时间" :width="170"><template #cell="{ record }">{{ record.pushed_at || '—' }}</template></a-table-column>
                <a-table-column title="错误" data-index="error_msg" />
              </template>
            </a-table>
            <a-empty v-else description="暂无推送记录" />

          </a-tab-pane>

          <a-tab-pane key="callback" title="回调记录">
            <div v-for="log in callbackLogs" :key="log.id" class="callback-card">
              <div class="callback-head">
                <span class="mono">{{ log.api_path }}</span>
                <span>{{ log.created_at }} · {{ log.source_ip || '—' }}</span>
              </div>
              <pre class="callback-pre">{{ formatPayload(log.request) }}</pre>
              <pre class="callback-pre">{{ formatPayload(log.response) }}</pre>
            </div>
            <a-empty v-if="!callbackLogs.length" description="暂无上游回调记录" />
          </a-tab-pane>

          <a-tab-pane key="fulfill" title="履约与结算">
            <a-descriptions :column="2" bordered size="small">
              <a-descriptions-item label="生产号码">{{ order.select_number || '—' }}</a-descriptions-item>
              <a-descriptions-item label="ICCID">{{ order.iccid || '—' }}</a-descriptions-item>
              <a-descriptions-item label="发货状态">{{ order.shipText || '未发货' }}</a-descriptions-item>
              <a-descriptions-item label="物流公司">{{ order.express_company || '—' }}</a-descriptions-item>
              <a-descriptions-item label="物流单号">{{ order.express_no || '—' }}</a-descriptions-item>
              <a-descriptions-item label="激活状态">{{ order.activeText || '未激活' }}</a-descriptions-item>
              <a-descriptions-item label="首充金额">¥{{ money(order.recharge_amount) }}</a-descriptions-item>
              <a-descriptions-item label="激活时间">{{ order.activation_time || '—' }}</a-descriptions-item>
              <a-descriptions-item label="发货时间" :span="2">{{ order.completed_at || '—' }}</a-descriptions-item>
              <a-descriptions-item label="佣金">¥{{ money(order.commission) }}</a-descriptions-item>
              <a-descriptions-item label="财务状态">{{ order.financialText || '未结算' }}</a-descriptions-item>
              <a-descriptions-item label="支付金额">¥{{ money(order.pay_amount) }}</a-descriptions-item>
              <a-descriptions-item label="支付方式">{{ order.payMethodText || order.pay_method || '—' }}</a-descriptions-item>
              <a-descriptions-item label="支付时间" :span="2">{{ order.pay_time || '—' }}</a-descriptions-item>
            </a-descriptions>
            <a-alert v-if="order.financial_reason" type="warning" class="mt12">财务原因：{{ order.financial_reason }}</a-alert>
          </a-tab-pane>

          <a-tab-pane v-if="perm.has('follow.view')" key="follow" title="订单跟进">
            <a-spin :loading="followLoading" style="width: 100%">
              <template v-if="followDetail && followDetail.flows.length">
                <div v-for="f in followDetail.flows" :key="f.id" class="follow-instance">
                  <div class="follow-instance-head">
                    <div><b>{{ f.flow_name }}</b><span class="follow-version">v{{ f.flow_version }}</span></div>
                    <a-tag size="small" :color="f.status === 1 ? 'arcoblue' : f.status === 2 ? 'green' : 'gray'">{{ f.statusText }}</a-tag>
                  </div>
                  <div class="follow-current">当前节点：<b>{{ f.current_node_title || '—' }}</b></div>
                  <div class="follow-steps">
                    <div v-for="(st, idx) in f.steps" :key="st.key" class="follow-step" :class="`is-${st.state}`">
                      <span class="follow-dot">{{ st.state === 'done' ? '✓' : idx + 1 }}</span>
                      <div class="follow-step-body">
                        <div class="follow-step-title">{{ st.title }}</div>
                        <div class="follow-step-meta">
                          {{ st.runStatusText || followStateLabel(st.state) }}
                          <template v-if="st.due_at"> · 截止 {{ st.due_at }}</template>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
                <div v-if="followDetail.logs.length" class="follow-logs">
                  <div class="od-section">最近跟进记录</div>
                  <div v-for="log in followDetail.logs.slice(0, 8)" :key="log.id" class="follow-log">
                    <span class="follow-log-action">{{ followActionLabel(log.action_type) }}</span>
                    <span class="follow-log-name">{{ log.operator_name || 'system' }}</span>
                    <span class="follow-log-time">{{ log.created_at }}</span>
                  </div>
                </div>
              </template>
              <a-empty v-else-if="!followLoading" description="该订单还没有启动跟进流程" />
            </a-spin>
          </a-tab-pane>

          <a-tab-pane key="timeline" title="备注与时间线">
            <div class="od-section">内部备注</div>
            <a-textarea v-model="adminNote" :auto-size="{ minRows: 3, maxRows: 6 }" :disabled="!perm.has('order.note')" placeholder="仅后台可见" />
            <a-button v-if="perm.has('order.note')" size="small" type="primary" class="mt8" :loading="savingNote" @click="saveNote">保存备注</a-button>

            <div class="od-section">操作时间线（{{ events.length }} 条）</div>
            <div class="event-list">
              <div v-for="ev in events" :key="ev.id" class="event-item">
                <span class="event-dot" />
                <div class="event-body">
                  <div class="event-head">
                    <b>{{ ev.title }}</b>
                    <span>{{ ev.operator || 'system' }} · {{ ev.created_at }}</span>
                  </div>
                  <div v-if="ev.content" class="event-content">{{ ev.content }}</div>
                </div>
              </div>
              <a-empty v-if="!events.length" description="暂无操作记录" />
            </div>
          </a-tab-pane>
        </a-tabs>
      </template>
    </a-spin>
  </a-drawer>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import usePermission from '@/hooks/permission';
  import { getOrderDetail, noteOrder, OrderDetail, OrderEvent, OrderPush, CallbackLog } from '@/api/order';
  import { getFollowDetail, FollowDetail } from '@/api/follow';

  const props = defineProps<{ visible: boolean; orderId: number }>();
  const emit = defineEmits<{ 'update:visible': [boolean] }>();

  const perm = usePermission();
  const loading = ref(false);
  const savingNote = ref(false);
  const tab = ref('customer');
  const order = ref<OrderDetail | null>(null);
  const events = ref<OrderEvent[]>([]);
  const pushes = ref<OrderPush[]>([]);
  const callbackLogs = ref<CallbackLog[]>([]);
  const logistics = ref<Record<string, any> | null>(null);
  const adminNote = ref('');
  const followDetail = ref<FollowDetail | null>(null);
  const followLoading = ref(false);
  let loadedId = 0;

  const product = computed<Record<string, any>>(() => order.value?.product_snapshot || {});
  const regionText = computed(() => {
    const o: any = order.value || {};
    return [o.receiver_province, o.receiver_city, o.receiver_district].filter(Boolean).join(' / ') || '—';
  });
  const sourceText = computed(() => {
    const o: any = order.value || {};
    const parts = [o.promo_user_name, o.promo_channel_name].filter(Boolean);
    return parts.length ? parts.join(' · ') : (o.source || '直接下单');
  });
  const pushText = computed(() => {
    const s = Number(order.value?.push_status || 0);
    return s === 1 ? '已推送' : s === 2 ? '推送失败' : '未推送';
  });
  const photos = computed(() => {
    const labels: Record<string, string> = {
      idcard_front: '身份证人像面', idcard_back: '身份证国徽面', idcard_hand: '手持身份证', photo4: '第四照',
    };
    return Object.entries(order.value?.photos || {})
      .filter(([, v]: any) => v?.file && v.file !== '[cleaned]')
      .map(([key, v]: any) => ({ key, file: v.file, label: labels[key] || key }));
  });

  const statusColor = (s: number) => ({ 1: 'gray', 2: 'arcoblue', 3: 'green', 4: 'red', 5: 'orange' } as Record<number, string>)[s] || 'gray';
  const money = (v: any) => Number(v || 0).toFixed(2);

  const load = async () => {
    if (!props.orderId) return;
    if (loadedId === props.orderId) return;
    loading.value = true;
    try {
      const res = await getOrderDetail(props.orderId);
      order.value = res.data.order;
      events.value = res.data.events || [];
      pushes.value = res.data.pushes || [];
      callbackLogs.value = res.data.callbackLogs || [];
      logistics.value = res.data.logistics || null;
      adminNote.value = String(res.data.order?.admin_note || '');
      followDetail.value = null;
      loadedId = props.orderId;
    } catch {
      order.value = null;
    } finally {
      loading.value = false;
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

  const saveNote = async () => {
    if (!order.value) return;
    savingNote.value = true;
    try {
      await noteOrder(order.value.id, adminNote.value);
      order.value.admin_note = adminNote.value;
      Message.success('备注已保存');
    } finally {
      savingNote.value = false;
    }
  };

  const loadFollow = async () => {
    if (!order.value || followDetail.value || followLoading.value) return;
    followLoading.value = true;
    try {
      const res = await getFollowDetail(order.value.id);
      followDetail.value = res.data;
    } catch {
      followDetail.value = null;
    } finally {
      followLoading.value = false;
    }
  };

  const onTabChange = (key: string | number) => {
    if (String(key) === 'follow') loadFollow();
  };

  const followStateLabel = (s: string) => ({
    pending: '未开始', current: '当前', processing: '处理中', done: '已完成',
    skipped: '已跳过', deferred: '待回传', error: '执行失败',
  } as Record<string, string>)[s] || s;

  const followActionLabel = (a: string) => ({
    start: '启动流程', enter: '进入节点', claim: '认领任务', complete: '完成节点',
    skip: '跳过节点', force: '强行完成', defer: '延后回访', reassign: '转交任务',
    wait: '等待条件', end: '流程结束', error: '执行失败', cancel: '取消流程',
  } as Record<string, string>)[a] || a;

  const pushStatusText = (s: number) => ({ 0: '待推送', 1: '已推送', 2: '推送失败' } as Record<number, string>)[s] || '—';
  const formatPayload = (v: any) => {
    if (v === null || v === undefined || v === '') return '—';
    if (typeof v === 'string') return v;
    try { return JSON.stringify(v, null, 2); } catch { return String(v); }
  };

  watch(
    () => [props.visible, props.orderId] as const,
    ([visible]) => {
      if (visible) {
        tab.value = 'customer';
        followDetail.value = null;
        // 每次重新打开都刷新，避免关闭后订单状态/照片已变化仍显示旧数据
        loadedId = 0;
        load();
      }
    },
    { immediate: true }
  );
</script>

<style scoped lang="less">
  .od-title {
    display: flex;
    align-items: baseline;
    gap: 10px;
  }

  .od-no {
    color: var(--color-text-1);
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 15px;
    font-weight: 600;
  }

  .od-sub {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .od-status {
    display: flex;
    flex-wrap: wrap;
    gap: 10px 20px;
    margin-bottom: 16px;
    padding: 12px 14px;
    border-radius: 8px;
    background: var(--color-fill-1);
  }

  .od-status-item {
    display: flex;
    align-items: center;
    gap: 6px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .mb12 {
    margin-bottom: 12px;
  }

  .od-section {
    margin: 16px 0 8px;
    color: var(--color-text-1);
    font-size: 13px;
    font-weight: 600;
  }

  .photo-list {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
  }

  .photo-item {
    display: flex;
    flex-direction: column;
    gap: 4px;
    color: var(--color-text-3);
    font-size: 11px;
  }

  .event-list {
    display: flex;
    flex-direction: column;
    gap: 0;
  }

  .event-item {
    display: flex;
    gap: 10px;
    padding-bottom: 14px;
  }

  .event-dot {
    flex: 0 0 8px;
    width: 8px;
    height: 8px;
    margin-top: 6px;
    border-radius: 50%;
    background: rgb(var(--arcoblue-6));
  }

  .event-body {
    min-width: 0;
    flex: 1;
  }

  .event-head {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    color: var(--color-text-3);
    font-size: 11px;

    b { color: var(--color-text-1); font-size: 12px; }
  }

  .event-content {
    margin-top: 4px;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 18px;
    word-break: break-word;
  }

  .mono {
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    white-space: nowrap;
  }

  .copyable {
    cursor: pointer;

    &:hover {
      color: rgb(var(--arcoblue-6));
      text-decoration: underline;
    }
  }

  .mt8 { margin-top: 8px; }
  .mt12 { margin-top: 12px; }

  .callback-card {
    margin-top: 8px;
    padding: 10px 12px;
    border: 1px solid var(--color-border-1);
    border-radius: 6px;
    background: var(--color-fill-1);
  }

  .callback-head {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    color: var(--color-text-3);
    font-size: 11px;
  }

  .callback-pre {
    max-height: 160px;
    margin: 8px 0 0;
    overflow: auto;
    color: var(--color-text-2);
    font-size: 11px;
    line-height: 17px;
    white-space: pre-wrap;
    word-break: break-all;
  }

  .follow-instance {
    margin-bottom: 12px;
    padding: 12px;
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
  }

  .follow-instance-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;

    b { color: var(--color-text-1); font-size: 13px; }
  }

  .follow-version {
    margin-left: 6px;
    color: var(--color-text-3);
    font-size: 11px;
  }

  .follow-current {
    margin-top: 8px;
    padding: 6px 9px;
    border-radius: 6px;
    background: var(--color-fill-1);
    color: var(--color-text-2);
    font-size: 12px;
  }

  .follow-steps {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 10px;
  }

  .follow-step {
    display: flex;
    align-items: flex-start;
    gap: 8px;
  }

  .follow-dot {
    display: inline-flex;
    flex: 0 0 22px;
    width: 22px;
    height: 22px;
    align-items: center;
    justify-content: center;
    border: 1px solid var(--color-border-2);
    border-radius: 50%;
    color: var(--color-text-3);
    font-size: 11px;
  }

  .follow-step.is-done .follow-dot {
    border-color: rgb(var(--green-6));
    background: rgb(var(--green-6));
    color: #fff;
  }

  .follow-step.is-current .follow-dot,
  .follow-step.is-processing .follow-dot {
    border-color: rgb(var(--arcoblue-6));
    background: rgb(var(--arcoblue-6));
    color: #fff;
  }

  .follow-step.is-error .follow-dot {
    border-color: rgb(var(--red-6));
    background: rgb(var(--red-6));
    color: #fff;
  }

  .follow-step-title { color: var(--color-text-2); font-size: 12px; line-height: 19px; }
  .follow-step-meta { color: var(--color-text-3); font-size: 11px; line-height: 17px; }
  .follow-logs { margin-top: 14px; }

  .follow-log {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 6px 0;
    border-bottom: 1px dashed var(--color-border-1);
    color: var(--color-text-3);
    font-size: 11px;
  }

  .follow-log-action { color: var(--color-text-2); font-weight: 500; }
  .follow-log-time { margin-left: auto; white-space: nowrap; }
</style>
