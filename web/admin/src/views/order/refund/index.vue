<template>
  <div class="container">
    <Breadcrumb :items="['menu.orders', '退款申请']" />
    <a-card class="general-card">
      <QueryFilter
        :model="queryForm"
        :items="queryItems"
        @search="onSearch"
        @reset="resetQuery"
      />

      <a-row class="refund-toolbar" align="center">
        <a-col :flex="1">
          <div class="refund-filters">
            <button
              type="button"
              class="stat-item"
              :class="{ 'is-active': queryForm.status === undefined }"
              @click="filterStatus(undefined)"
            >
              <span class="stat-label">全部</span>
              <b class="stat-value">{{ allCount }}</b>
            </button>
            <button
              v-for="s in statCards"
              :key="s.key"
              type="button"
              class="stat-item"
              :class="{ 'is-active': queryForm.status === s.key }"
              @click="filterStatus(s.key)"
            >
              <span class="stat-label">{{ s.label }}</span>
              <b class="stat-value">{{ stats[s.key] ?? 0 }}</b>
            </button>
          </div>
        </a-col>
        <a-col :flex="'none'" class="toolbar-right">
          <a-button :loading="loading" @click="load">
            <template #icon><icon-refresh /></template>
            刷新
          </a-button>
        </a-col>
      </a-row>

      <a-table
        row-key="id"
        :data="list"
        :loading="loading"
        :bordered="false"
        :scroll="{ x: '100%' }"
        :pagination="false"
      >
        <template #columns>
          <a-table-column title="退款申请" :width="140">
            <template #cell="{ record }">
              <div class="cell-title">#{{ record.id }}</div>
              <div class="cell-sub">{{ record.created_at }}</div>
            </template>
          </a-table-column>
          <a-table-column title="订单 / 客户" :width="170">
            <template #cell="{ record }">
              <div class="cell-mono">{{ record.order_no }}</div>
              <div class="cell-sub">{{ record.receiver_name || '—' }} · {{ record.receiver_phone || '—' }}</div>
            </template>
          </a-table-column>
          <a-table-column title="产品" :width="150" ellipsis tooltip>
            <template #cell="{ record }">{{ record.product_title || '—' }}</template>
          </a-table-column>
          <a-table-column title="退款金额" :width="95" align="right">
            <template #cell="{ record }">
              <span class="price">¥{{ money(record.amount) }}</span>
            </template>
          </a-table-column>
          <a-table-column title="退款原因" :width="170">
            <template #cell="{ record }">
              <div class="cell-title">{{ record.reasonLabel }}</div>
              <div v-if="record.reason_text" class="cell-sub ellipsis" :title="record.reason_text">
                {{ record.reason_text }}
              </div>
            </template>
          </a-table-column>
          <a-table-column title="状态" :width="80" align="center">
            <template #cell="{ record }">
              <a-tag :color="statusColor(record.status)">{{ record.statusText }}</a-tag>
            </template>
          </a-table-column>
          <a-table-column title="操作" :width="170" align="center" fixed="right">
            <template #cell="{ record }">
              <a-space :size="6">
                <a-button size="mini" class="op-btn op-green" @click="openDetail(record)">详情</a-button>
                <template v-if="canReview(record)">
                  <a-button size="mini" class="op-btn" :loading="reviewingId === record.id" @click="confirmApprove(record)">
                    {{ record.status === 5 ? '重退' : '通过' }}
                  </a-button>
                  <a-button size="mini" class="op-btn op-danger-btn" @click="openReject(record)">拒绝</a-button>
                </template>
              </a-space>
            </template>
          </a-table-column>
        </template>
      </a-table>

      <div class="pager">
        <a-pagination
          v-model:current="pagination.current"
          v-model:page-size="pagination.pageSize"
          :total="pagination.total"
          :page-size-options="[15, 30, 50]"
          show-total
          show-page-size
          @change="load"
          @page-size-change="onPageSizeChange"
        />
      </div>
    </a-card>

    <!-- 详情 -->
    <a-drawer
      v-model:visible="detailVisible"
      :width="680"
      :footer="false"
      :title="detail ? `退款申请 #${detail.request.id}` : '退款申请'"
    >
      <a-spin :loading="detailLoading" style="width: 100%">
        <template v-if="detail">
          <div class="detail-head">
            <a-tag :color="statusColor(detail.request.status)">{{ detail.request.statusText }}</a-tag>
            <span class="detail-amount">¥{{ money(detail.request.amount) }}</span>
          </div>

          <a-descriptions :column="2" bordered size="small" class="mt16">
            <a-descriptions-item label="订单号">{{ detail.order.order_no }}</a-descriptions-item>
            <a-descriptions-item label="订单状态">{{ detail.order.statusText }}</a-descriptions-item>
            <a-descriptions-item label="客户">{{ detail.order.receiver_name }}</a-descriptions-item>
            <a-descriptions-item label="手机号">{{ detail.order.receiver_phone }}</a-descriptions-item>
            <a-descriptions-item label="产品" :span="2">{{ detail.order.product_title || '—' }}</a-descriptions-item>
            <a-descriptions-item label="收货地址" :span="2">{{ detail.order.receiver_address || '—' }}</a-descriptions-item>
            <a-descriptions-item label="支付金额">¥{{ money(detail.order.pay_amount) }}</a-descriptions-item>
            <a-descriptions-item label="支付方式">{{ detail.order.payMethodText || '—' }}</a-descriptions-item>
            <a-descriptions-item label="支付单号" :span="2">{{ detail.order.pay_transaction_id || '—' }}</a-descriptions-item>
            <a-descriptions-item label="支付时间" :span="2">{{ detail.order.pay_time || '—' }}</a-descriptions-item>
          </a-descriptions>

          <div class="detail-section">申请信息</div>
          <a-descriptions :column="2" bordered size="small">
            <a-descriptions-item label="退款原因">{{ detail.request.reasonLabel }}</a-descriptions-item>
            <a-descriptions-item label="申请时间">{{ detail.request.created_at }}</a-descriptions-item>
            <a-descriptions-item label="补充说明" :span="2">
              {{ detail.request.reason_text || '—' }}
            </a-descriptions-item>
            <a-descriptions-item label="申请 IP">{{ detail.request.apply_ip || '—' }}</a-descriptions-item>
            <a-descriptions-item label="拒绝原因">{{ detail.request.reject_reason || '—' }}</a-descriptions-item>
            <a-descriptions-item label="内部备注" :span="2">{{ detail.request.admin_note || '—' }}</a-descriptions-item>
          </a-descriptions>

          <div class="detail-section">退款执行</div>
          <a-descriptions :column="2" bordered size="small">
            <a-descriptions-item label="退款单号" :span="2">{{ detail.request.refund_no || '—' }}</a-descriptions-item>
            <a-descriptions-item label="支付通道">{{ detail.request.gateway || '—' }}</a-descriptions-item>
            <a-descriptions-item label="网关流水号">{{ detail.request.refund_transaction_id || '—' }}</a-descriptions-item>
            <a-descriptions-item label="退款时间">{{ detail.request.refunded_at || '—' }}</a-descriptions-item>
            <a-descriptions-item label="审核人">{{ detail.request.review_admin_name || '—' }}</a-descriptions-item>
            <a-descriptions-item label="网关返回" :span="2">{{ detail.request.gateway_msg || '—' }}</a-descriptions-item>
          </a-descriptions>

          <div v-if="canReview(detail.request)" class="detail-actions">
            <a-button
              type="primary"
              :loading="reviewingId === detail.request.id"
              @click="confirmApprove(detail.request)"
            >{{ detail.request.status === 5 ? '重新退款' : '通过并退款' }}</a-button>
            <a-button status="danger" @click="openReject(detail.request)">拒绝</a-button>
          </div>
        </template>
      </a-spin>
    </a-drawer>

    <!-- 拒绝 -->
    <a-modal v-model:visible="rejectVisible" title="拒绝退款申请" :width="520" @before-ok="submitReject">
      <a-form :model="rejectForm" layout="vertical">
        <a-form-item label="拒绝原因（客户可见）" required>
          <a-textarea v-model="rejectForm.reason" :max-length="255" show-word-limit :auto-size="{ minRows: 3 }" />
        </a-form-item>
        <a-form-item label="内部备注（客户不可见）">
          <a-textarea v-model="rejectForm.note" :max-length="500" show-word-limit :auto-size="{ minRows: 2 }" />
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import usePermission from '@/hooks/permission';
  import {
    approveRefund, getRefundDetail, getRefundList, rejectRefund, RefundRow,
  } from '@/api/refund';

  const perm = usePermission();
  const loading = ref(false);
  const list = ref<RefundRow[]>([]);
  const stats = ref<Record<number, number>>({});
  const queryForm = reactive<Record<string, any>>({
    status: undefined,
    orderNo: '',
    receiverPhone: '',
    dateRange: [],
  });
  const pagination = reactive({ current: 1, pageSize: 15, total: 0 });

  const queryItems = computed(() => [
    { field: 'orderNo', label: '订单号', type: 'input' as const, placeholder: '订单号' },
    { field: 'receiverPhone', label: '手机号', type: 'input' as const, placeholder: '完整手机号' },
    { field: 'dateRange', label: '申请时间', type: 'range' as const },
  ]);

  const statCards = [
    { key: 1, label: '待审核' },
    { key: 2, label: '退款中' },
    { key: 3, label: '已退款' },
    { key: 4, label: '已拒绝' },
    { key: 5, label: '退款失败' },
  ];

  const allCount = computed(() => Object.values(stats.value).reduce((sum, n) => sum + Number(n || 0), 0));

  const money = (v: any) => Number(v ?? 0).toFixed(2);
  const statusColor = (s: number) => ({ 1: 'orange', 2: 'arcoblue', 3: 'green', 4: 'red', 5: 'red' } as Record<number, string>)[s] ?? 'gray';
  const canReview = (row: RefundRow) => perm.has('order.refund') && [1, 5].includes(Number(row.status));

  const load = async () => {
    loading.value = true;
    try {
      const res = await getRefundList({
        page: pagination.current,
        pageSize: pagination.pageSize,
        status: queryForm.status,
        orderNo: queryForm.orderNo || undefined,
        receiverPhone: queryForm.receiverPhone || undefined,
        createdAtStart: queryForm.dateRange?.[0],
        createdAtEnd: queryForm.dateRange?.[1],
      });
      list.value = res.data.list ?? [];
      stats.value = res.data.stats ?? {};
      pagination.total = res.data.total ?? 0;
    } catch {
      list.value = [];
      pagination.total = 0;
    } finally {
      loading.value = false;
    }
  };

  const onSearch = () => {
    pagination.current = 1;
    load();
  };
  const resetQuery = () => {
    Object.assign(queryForm, { status: undefined, orderNo: '', receiverPhone: '', dateRange: [] });
    pagination.current = 1;
    load();
  };
  const filterStatus = (status?: number) => {
    queryForm.status = status === undefined || queryForm.status === status ? undefined : status;
    pagination.current = 1;
    load();
  };
  const onPageSizeChange = (size: number) => {
    pagination.pageSize = size;
    pagination.current = 1;
    load();
  };

  const detailVisible = ref(false);
  const detailLoading = ref(false);
  const detail = ref<{ request: RefundRow; order: Record<string, any> } | null>(null);
  const openDetail = async (row: RefundRow) => {
    detailVisible.value = true;
    detailLoading.value = true;
    detail.value = null;
    try {
      const res = await getRefundDetail(row.id);
      detail.value = res.data;
    } catch {
      detailVisible.value = false;
    } finally {
      detailLoading.value = false;
    }
  };

  const reviewingId = ref(0);
  const confirmApprove = (row: RefundRow) => {
    Modal.warning({
      title: row.status === 5 ? '重新发起退款' : '通过退款申请',
      content: `订单 ${row.order_no}，退款 ¥${money(row.amount)}。将通过原支付通道原路退回，确认继续？`,
      hideCancel: false,
      okText: '确认退款',
      onOk: async () => {
        reviewingId.value = row.id;
        try {
          const res = await approveRefund(row.id);
          Message.success(res.msg || '退款成功');
          detailVisible.value = false;
          load();
          return true;
        } catch {
          load();
          return false;
        } finally {
          reviewingId.value = 0;
        }
      },
    });
  };

  const rejectVisible = ref(false);
  const rejectTarget = ref<RefundRow | null>(null);
  const rejectForm = reactive({ reason: '', note: '' });
  const openReject = (row: RefundRow) => {
    rejectTarget.value = row;
    rejectForm.reason = '';
    rejectForm.note = '';
    rejectVisible.value = true;
  };
  const submitReject = async () => {
    if (!rejectTarget.value) return false;
    if (!rejectForm.reason.trim()) {
      Message.warning('请填写拒绝原因');
      return false;
    }
    try {
      const res = await rejectRefund(rejectTarget.value.id, rejectForm.reason.trim(), rejectForm.note.trim());
      Message.success(res.msg || '已拒绝');
      rejectVisible.value = false;
      detailVisible.value = false;
      load();
      return true;
    } catch {
      return false;
    }
  };

  onMounted(load);
</script>

<style scoped lang="less">
.container {
  padding: 0 20px 20px;
}

.toolbar-right {
  display: flex;
  align-items: center;
  justify-content: end;
  margin-left: 16px;
}

.refund-toolbar {
  margin-bottom: 16px;
}

.refund-filters {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
}

.stat-item {
  display: inline-flex;
  align-items: baseline;
  gap: 8px;
  padding: 8px 16px;
  border: 1px solid var(--color-border-1);
  border-radius: 8px;
  background: var(--color-bg-2);
  color: inherit;
  font: inherit;
  line-height: 1;
  white-space: nowrap;
  cursor: pointer;
  outline: none;
  transition: all 0.15s;

  &:hover,
  &.is-active {
    border-color: rgb(var(--arcoblue-6));
    background: rgba(var(--arcoblue-6), 0.06);
  }
}

.stat-label {
  color: var(--color-text-3);
  font-size: 12px;
}

.stat-value {
  color: var(--color-text-1);
  font-size: 18px;
}

.cell-title {
  color: var(--color-text-1);
  font-size: 13px;
  line-height: 20px;
}

.cell-sub {
  color: var(--color-text-3);
  font-size: 12px;
  line-height: 17px;
  margin-top: 2px;
}

.cell-mono {
  font-family: 'SF Mono', Menlo, Consolas, monospace;
  font-size: 13px;
  white-space: nowrap;
}

.ellipsis {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.price {
  color: rgb(var(--red-6));
  font-size: 13px;
  font-weight: 500;
  white-space: nowrap;
}

.pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 16px;
}

.detail-head {
  display: flex;
  align-items: center;
  gap: 12px;
}

.detail-amount {
  color: rgb(var(--red-6));
  font-size: 24px;
  font-weight: 600;
}

.detail-section {
  margin: 20px 0 10px;
  padding-left: 8px;
  border-left: 3px solid rgb(var(--arcoblue-6));
  color: var(--color-text-1);
  font-size: 13px;
  font-weight: 600;
  line-height: 16px;
}

.detail-actions {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  margin-top: 20px;
}

.op-btn {
  height: 26px;
  padding: 0 10px;
  border: none !important;
  border-radius: 4px;
  color: rgb(var(--arcoblue-6)) !important;
  background: rgba(var(--arcoblue-6), 0.09) !important;
  font-size: 13px;

  &:hover {
    background: rgba(var(--arcoblue-6), 0.16) !important;
  }
}

.op-green {
  color: rgb(var(--green-6)) !important;
  background: rgba(var(--green-6), 0.09) !important;
}

.op-danger-btn {
  color: rgb(var(--red-6)) !important;
  background: rgba(var(--red-6), 0.09) !important;
}

.mt16 {
  margin-top: 16px;
}
</style>
