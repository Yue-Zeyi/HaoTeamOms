<template>
  <div class="container">
    <Breadcrumb :items="['menu.customers', 'menu.customers.list']" />

    <a-row :gutter="16" class="stat-row">
      <a-col :xs="12" :sm="6">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-value">{{ stats.total }}</div>
          <div class="stat-label">客户总数</div>
        </a-card>
      </a-col>
      <a-col :xs="12" :sm="6">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-value">{{ stats.new_month }}</div>
          <div class="stat-label">本月新增</div>
        </a-card>
      </a-col>
      <a-col :xs="12" :sm="6">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-value">{{ stats.linked }}</div>
          <div class="stat-label">已关联订单 · {{ stats.link_rate }}%</div>
        </a-card>
      </a-col>
      <a-col :xs="12" :sm="6">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-value" :class="{ danger: stats.overdue_follow > 0 }">{{ stats.overdue_follow }}</div>
          <div class="stat-label">跟进逾期 · {{ stats.overdue_rate }}%</div>
        </a-card>
      </a-col>
    </a-row>

    <a-card class="general-card" :bordered="false">
      <QueryFilter :model="queryForm" :items="queryItems" @search="onSearch" @reset="resetQuery">
        <template #actions>
          <SavedViews
            module="customer"
            :model="queryForm"
            :auto-apply-default="!route.query.customer_id"
            @apply="applySavedView"
          />
        </template>
      </QueryFilter>
      <a-divider style="margin: 4px 0 12px 0" />

      <a-row class="toolbar" align="center">
        <a-col :span="12">
          <a-space>
            <a-button type="primary" @click="openMyContactWay">
              <template #icon><icon-qrcode /></template>
              我的活码
            </a-button>
            <a-button v-if="perm.has('customer.view.all')" @click="perfVisible = true">服务人业绩</a-button>
          </a-space>
        </a-col>
        <a-col :span="12" class="toolbar-right">
          <span class="hint">活码用于客户扫码加你并自动建档；专属链接用于客户下单归因</span>
          <a-tooltip content="刷新">
            <div class="action-icon" @click="load"><icon-refresh :size="18" /></div>
          </a-tooltip>
        </a-col>
      </a-row>

      <a-table
        :data="list"
        :loading="loading"
        :pagination="{ total, current: page, pageSize, showTotal: true }"
        :bordered="false"
        row-key="id"
        :scroll="{ x: 1140 }"
        @page-change="onPageChange"
      >
        <template #columns>
          <a-table-column title="客户" :width="160" fixed="left">
            <template #cell="{ record }">
              <div class="cust-cell">
                <a-avatar :size="34" :image-url="record.avatar || undefined" class="cust-avatar">
                  {{ (record.name || record.staff_remark || '客').slice(0, 1) }}
                </a-avatar>
                <div class="cust-meta">
                  <div class="cell-title">{{ record.name || record.staff_remark || '未命名客户' }}</div>
                  <div class="cell-sub">{{ record.staff_remark || record.external_userid || '—' }}</div>
                </div>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="手机号" :width="115">
            <template #cell="{ record }">
              <span v-if="record.primary_phone" class="cell-mono">{{ record.primary_phone }}</span>
              <span v-else class="cell-sub">—</span>
            </template>
          </a-table-column>

          <a-table-column title="服务人" :width="90">
            <template #cell="{ record }">
              <span class="cell-title">{{ record.service_admin_name || '—' }}</span>
            </template>
          </a-table-column>

          <a-table-column title="推广人" :width="90">
            <template #cell="{ record }">
              <span class="cell-title">{{ record.promo_admin_name || '—' }}</span>
            </template>
          </a-table-column>

          <a-table-column title="来源" :width="80">
            <template #cell="{ record }">
              <a-tag size="small" :color="sourceColor(record.source_type)">
                {{ sourceText(record.source_type) }}
              </a-tag>
              <div v-if="record.source_channel_name" class="cell-sub">{{ record.source_channel_name }}</div>
            </template>
          </a-table-column>

          <a-table-column title="订单" :width="110">
            <template #cell="{ record }">
              <div class="cell-title">{{ record.order_count }} 单</div>
              <div v-if="perm.has('order.finance_view')" class="cell-sub">¥{{ money(record.order_amount) }}</div>
            </template>
          </a-table-column>

          <a-table-column title="最近下单/互动" :width="120">
            <template #cell="{ record }">
              <div class="cell-sub">下单 {{ shortTime(record.last_order_at) || '—' }}</div>
              <div class="cell-sub">互动 {{ shortTime(record.last_active_at) || '—' }}</div>
            </template>
          </a-table-column>

          <a-table-column title="标签" :width="140">
            <template #cell="{ record }">
              <div v-if="record.tags?.length" class="tag-line">
                <a-tag v-for="tag in record.tags.slice(0, 3)" :key="tag" size="small">{{ tag }}</a-tag>
                <span v-if="record.tags.length > 3" class="cell-sub">+{{ record.tags.length - 3 }}</span>
              </div>
              <span v-else class="cell-sub">—</span>
            </template>
          </a-table-column>

          <a-table-column title="状态" :width="70">
            <template #cell="{ record }">
              <a-tag size="small" :color="record.status === 1 ? 'green' : 'gray'">
                {{ statusText(record.status) }}
              </a-tag>
            </template>
          </a-table-column>

          <a-table-column title="操作" :width="165" fixed="right" align="center">
            <template #cell="{ record }">
              <a-space :size="6">
                <a-button class="op-btn op-green" size="mini" @click="openDetail(record)">详情</a-button>
                <a-button v-if="perm.has('customer.link')" class="op-btn" size="mini" @click="makeLink(record)">
                  链接
                </a-button>
                <a-button
                  v-if="perm.has('customer.bind')"
                  class="op-btn op-gray"
                  size="mini"
                  @click="openBind(record)"
                >
                  绑单
                </a-button>
              </a-space>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-card>

    <!-- 客户详情 -->
    <a-drawer v-model:visible="detailVisible" :width="820" title="客户详情" :footer="false" unmount-on-close>
      <a-spin :loading="detailLoading" style="width: 100%">
        <template v-if="detail">
          <div class="detail-head">
            <div class="detail-person">
              <a-avatar :size="46" :image-url="detail.customer.avatar || undefined">
                {{ (detail.customer.name || '客').slice(0, 1) }}
              </a-avatar>
              <div>
                <div class="detail-name">{{ detail.customer.name || '未命名客户' }}</div>
                <div class="cell-sub">
                  {{ sourceText(detail.customer.source_type) }} · 添加于 {{ shortTime(detail.customer.wecom_added_at) || '—' }}
                </div>
              </div>
            </div>
            <a-space>
              <a-button v-if="perm.has('customer.edit')" size="small" @click="openEdit">编辑</a-button>
              <a-button v-if="perm.has('customer.transfer') && perm.has('admin.view')" size="small" @click="openTransfer">转交</a-button>
              <a-button v-if="perm.has('customer.link')" size="small" @click="makeLink(detail.customer)">专属链接</a-button>
              <a-button v-if="perm.has('customer.bind')" size="small" @click="openBind(detail.customer)">绑定历史订单</a-button>
              <a-dropdown v-if="perm.has('customer.merge') || perm.has('customer.edit')">
                <a-button size="small">更多 <icon-down /></a-button>
                <template #content>
                  <a-doption
                    v-if="perm.has('customer.edit') && detail.customer.status !== 3 && detail.customer.status !== 2"
                    @click="toggleStatus"
                  >
                    {{ detail.customer.status === 1 ? '停用客户' : '恢复客户' }}
                  </a-doption>
                  <a-doption v-if="perm.has('customer.merge')" class="danger-item" divided @click="openMerge">
                    合并客户
                  </a-doption>
                </template>
              </a-dropdown>
            </a-space>
          </div>

          <a-descriptions :column="2" layout="horizontal" bordered class="detail-desc">
            <a-descriptions-item label="手机号">{{ detail.customer.primary_phone || '—' }}</a-descriptions-item>
            <a-descriptions-item label="年龄">{{ detail.customer.age ?? '—' }}</a-descriptions-item>
            <a-descriptions-item label="服务人">{{ detail.service_admin?.name || '—' }}</a-descriptions-item>
            <a-descriptions-item label="推广人">{{ detail.promo_admin?.name || '—' }}</a-descriptions-item>
            <a-descriptions-item label="订单数">{{ detail.customer.order_count }}</a-descriptions-item>
            <a-descriptions-item v-if="perm.has('order.finance_view')" label="累计收款">¥{{ money(detail.customer.order_amount) }}</a-descriptions-item>
            <a-descriptions-item label="外部联系人 ID" :span="2">
              <span class="cell-mono">{{ detail.customer.external_userid || '—' }}</span>
            </a-descriptions-item>
            <a-descriptions-item label="备注" :span="2">{{ detail.customer.remark || '—' }}</a-descriptions-item>
          </a-descriptions>

          <div class="section-block">
            <div class="section-head-row">
              <b>标签</b>
              <a-space size="small">
                <span class="cell-sub">仅手工标签可编辑</span>
                <a-button
                  v-if="perm.has('customer.tags')"
                  size="mini"
                  :loading="wecomTagPushing"
                  @click="pushTagsToWecom"
                >同步到企微</a-button>
              </a-space>
            </div>
            <div class="tag-edit">
              <a-tag
                v-for="tag in manualTags"
                :key="'manual-' + tag"
                :closable="perm.has('customer.tags')"
                @close="removeTag(tag)"
              >
                {{ tag }}
              </a-tag>
              <a-tag v-for="tag in autoTags" :key="'auto-' + tag" color="gray">{{ tag }}</a-tag>
              <a-tag v-for="tag in wecomTags" :key="'wecom-' + tag" color="arcoblue">{{ tag }}</a-tag>
              <template v-if="perm.has('customer.tags')">
                <a-input
                  v-model="newTag"
                  size="mini"
                  placeholder="新增标签"
                  class="tag-input"
                  @press-enter="addTag"
                />
                <a-button size="mini" :disabled="!newTag.trim()" @click="addTag">添加</a-button>
              </template>
            </div>
          </div>

          <div class="section-block">
            <div class="section-head-row"><b>备注记录</b></div>
            <div v-if="perm.has('customer.edit')" class="note-input">
              <a-textarea v-model="newNote" placeholder="记录沟通情况…" :auto-size="{ minRows: 2, maxRows: 4 }" />
              <a-button type="primary" size="small" :loading="noteSaving" @click="addNote">添加备注</a-button>
            </div>
            <a-timeline v-if="detail.notes?.length" class="note-list">
              <a-timeline-item v-for="n in detail.notes" :key="n.id">
                <div class="note-head">
                  <b>{{ n.admin_name || n.username || '系统' }}</b>
                  <span class="cell-sub">{{ shortTime(n.created_at) }}</span>
                </div>
                <div class="note-content">{{ n.content }}</div>
              </a-timeline-item>
            </a-timeline>
            <a-empty v-else description="暂无备注" />
          </div>

          <div class="section-block">
            <div class="section-head-row"><b>客户时间线</b></div>
            <a-timeline v-if="timelineItems.length" class="timeline-list">
              <a-timeline-item v-for="(t, idx) in timelineItems" :key="idx" :dot-color="timelineColor(t.type)">
                <div class="note-head">
                  <b>{{ t.title }}</b>
                  <span class="cell-sub">{{ shortTime(t.time) }}</span>
                </div>
                <div v-if="t.desc" class="note-content">{{ t.desc }}</div>
              </a-timeline-item>
            </a-timeline>
            <a-empty v-else description="暂无时间线" />
          </div>

          <div class="section-block">
            <div class="section-head-row">
              <b>
                关联订单（{{ detail.order_total }}）
                <span v-if="detail.order_total > detail.orders.length" class="cell-sub">
                  ，仅显示最近 {{ detail.orders.length }} 条
                </span>
              </b>
              <a-button v-if="perm.has('customer.bind')" size="mini" @click="openBind(detail.customer)">
                绑定历史订单
              </a-button>
            </div>
            <a-table
              :data="detail.orders"
              :pagination="false"
              row-key="id"
              size="small"
              :bordered="false"
              :scroll="{ x: 790 }"
            >
              <template #columns>
                <a-table-column title="订单号" data-index="order_no" :width="120" />
                <a-table-column title="客户" data-index="receiver_name" :width="90" />
                <a-table-column title="手机号" data-index="receiver_phone" :width="120" />
                <a-table-column v-if="perm.has('order.finance_view')" title="金额" :width="90">
                  <template #cell="{ record }">¥{{ money(record.pay_amount) }}</template>
                </a-table-column>
                <a-table-column title="状态" :width="90">
                  <template #cell="{ record }">{{ orderStatusText(record.status) }}</template>
                </a-table-column>
                <a-table-column title="下单时间" :width="120">
                  <template #cell="{ record }">{{ shortTime(record.created_at) }}</template>
                </a-table-column>
                <a-table-column v-if="perm.has('customer.bind')" title="操作" :width="80" align="center">
                  <template #cell="{ record }">
                    <a-button type="text" size="mini" status="danger" @click="unbindOrder(record)">
                      解绑
                    </a-button>
                  </template>
                </a-table-column>
              </template>
            </a-table>
          </div>
        </template>
      </a-spin>
    </a-drawer>

    <!-- 编辑资料 -->
    <a-modal v-model:visible="editVisible" title="编辑客户资料" :on-before-ok="saveEdit" :ok-loading="editSaving">
      <a-form :model="editForm" layout="vertical">
        <a-row :gutter="16">
          <a-col :span="12">
            <a-form-item label="姓名"><a-input v-model="editForm.name" :max-length="100" /></a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item label="手机号"><a-input v-model="editForm.primary_phone" :max-length="20" /></a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item label="年龄"><a-input-number v-model="editForm.age" :min="0" :max="120" /></a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item label="性别">
              <a-select v-model="editForm.gender">
                <a-option :value="0">未知</a-option>
                <a-option :value="1">男</a-option>
                <a-option :value="2">女</a-option>
              </a-select>
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item label="员工备注"><a-input v-model="editForm.staff_remark" :max-length="100" /></a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item label="客户备注"><a-input v-model="editForm.remark" :max-length="500" /></a-form-item>
          </a-col>
        </a-row>
      </a-form>
    </a-modal>

    <!-- 转交 -->
    <a-modal v-model:visible="transferVisible" title="转交客户" :on-before-ok="doTransfer" :ok-loading="transferSaving">
      <a-form :model="{}" layout="vertical">
        <a-form-item label="新服务人" extra="转交后客户档案归新服务人，历史订单归属不变">
          <a-select v-model="transferTarget" allow-search placeholder="选择账户">
            <a-option v-for="a in adminOptions" :key="a.id" :value="a.id" :label="a.name || a.username" />
          </a-select>
        </a-form-item>
      </a-form>
    </a-modal>

    <!-- 合并客户 -->
    <a-modal v-model:visible="mergeVisible" title="合并客户" :on-before-ok="doMerge" :ok-loading="mergeSaving">
      <a-alert type="warning" class="mb16">
        当前客户会被标记为已合并，订单/手机号/备注/标签迁移到目标客户。此操作不可撤销。
      </a-alert>
      <a-form :model="{}" layout="vertical">
        <a-form-item label="目标客户 ID">
          <a-input-number v-model="mergeTarget" :min="1" placeholder="请输入目标客户 ID" />
        </a-form-item>
      </a-form>
    </a-modal>

    <!-- 绑定历史订单 -->
    <a-modal
      v-model:visible="bindVisible"
      title="绑定历史订单"
      :width="780"
      :on-before-ok="doBind"
      :ok-loading="bindSaving"
      ok-text="绑定所选"
    >
      <a-alert type="info" class="mb16">
        只列出与该客户手机号一致、尚未关联客户的订单。绑定后可在客户详情中查看。
      </a-alert>
      <a-spin :loading="bindLoading" style="width: 100%">
        <a-table
          v-if="bindRows.length"
          :data="bindRows"
          :pagination="false"
          row-key="id"
          size="small"
          :bordered="false"
          :scroll="{ x: 700 }"
          :row-selection="{ type: 'checkbox', showCheckedAll: true }"
          v-model:selectedKeys="bindSelected"
        >
          <template #columns>
            <a-table-column title="订单号" data-index="order_no" :width="130" />
            <a-table-column title="客户" data-index="receiver_name" :width="100" />
            <a-table-column title="手机号" data-index="receiver_phone" :width="120" />
            <a-table-column v-if="perm.has('order.finance_view')" title="金额" :width="90">
              <template #cell="{ record }">¥{{ money(record.pay_amount) }}</template>
            </a-table-column>
            <a-table-column title="状态" :width="90">
              <template #cell="{ record }">{{ orderStatusText(record.status) }}</template>
            </a-table-column>
            <a-table-column title="下单时间" :width="120">
              <template #cell="{ record }">{{ shortTime(record.created_at) }}</template>
            </a-table-column>
          </template>
        </a-table>
        <a-empty v-else-if="!bindLoading" description="没有可绑定的订单" />
      </a-spin>
    </a-modal>

    <!-- 专属链接 -->
    <a-modal v-model:visible="linkVisible" title="客户专属下单链接" :footer="false" :width="560">
      <a-result v-if="linkInfo" status="success" title="链接已生成">
        <template #subtitle>
          <div class="link-sub">有效期至 {{ linkInfo.expires_at }}，过期后需重新生成</div>
        </template>
        <template #extra>
          <div class="link-box">
            <a-input :model-value="linkInfo.url" readonly />
            <a-button type="primary" @click="copyLink">复制链接</a-button>
          </div>
          <div class="link-tip">客户打开后下单，订单会自动关联到该客户档案。</div>
        </template>
      </a-result>
    </a-modal>

    <!-- 我的活码 -->
    <a-modal v-model:visible="qrVisible" title="我的企业微信活码" :footer="false" :width="480">
      <a-spin :loading="qrLoading" style="width: 100%">
        <template v-if="qrInfo">
          <div class="qr-wrap">
            <img :src="qrInfo.qr_code" alt="企业微信活码" class="qr-img" />
            <div class="qr-tip">
              客户扫码添加你后，企微回调会自动建立客户档案，并把客户归属到你的店铺。
            </div>
            <div class="qr-meta">活码标识：<span class="cell-mono">{{ qrInfo.state }}</span></div>
            <div class="qr-actions">
              <a-button size="small" type="outline" @click="copyQrCode">复制活码链接</a-button>
            </div>
            <div class="qr-note">
              这是「员工联系我活码」，不是客户专属下单链接。<br />
              它会自动作为你店铺 C 端「联系客服」二维码；如果店铺设置里上传了自定义客服二维码，则以自定义为准。<br />
              客户专属下单链接请在客户详情里生成。
            </div>
          </div>
        </template>
        <a-result
          v-else-if="qrError"
          status="warning"
          title="活码生成失败"
          :subtitle="qrError"
        >
          <template #extra>
            <a-button type="primary" size="small" @click="openMyContactWay">重试</a-button>
          </template>
        </a-result>
        <a-empty v-else description="暂未生成活码" />
      </a-spin>
    </a-modal>

    <!-- 服务人业绩 -->
    <a-modal v-model:visible="perfVisible" title="服务人业绩" :footer="false" :width="760">
      <p class="perf-hint">
        按客户归属的服务人统计已关联订单；订单需先关联到客户才会计入。仅具备「查看全部客户」权限的账号可查看团队数据，按订单数排序展示前 10 名。
      </p>
      <a-table
        v-if="stats.service_perf.length"
        :data="stats.service_perf"
        :pagination="false"
        row-key="service_admin_id"
        size="small"
        :bordered="false"
      >
        <template #columns>
          <a-table-column title="服务人" :width="150">
            <template #cell="{ record }">{{ record.name }}</template>
          </a-table-column>
          <a-table-column title="客户数" data-index="customers" :width="100" />
          <a-table-column title="订单数" data-index="orders" :width="100" />
          <a-table-column v-if="perm.has('order.finance_view')" title="累计收款" :width="130">
            <template #cell="{ record }">¥{{ money(record.amount) }}</template>
          </a-table-column>
          <a-table-column v-if="perm.has('order.commission_view')" title="预估佣金" :width="130">
            <template #cell="{ record }">¥{{ money(record.commission) }}</template>
          </a-table-column>
        </template>
      </a-table>
      <a-empty v-else description="暂无业绩数据" />
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import axios from 'axios';
  import { useRoute } from 'vue-router';
  import usePermission from '@/hooks/permission';
  import SavedViews from '@/components/saved-views/index.vue';
  import { writeClipboard } from '@/utils/clipboard';

  const perm = usePermission();
  const route = useRoute();

  const loading = ref(false);
  const list = ref<any[]>([]);
  const total = ref(0);
  const page = ref(1);
  const pageSize = ref(20);
  const adminOptions = ref<Array<{ id: number; username: string; name: string }>>([]);
  const salesOptions = ref<Array<{ label: string; value: number }>>([]);
  const perfVisible = ref(false);
  const stats = reactive<any>({
    total: 0, new_month: 0, linked: 0, link_rate: 0, overdue_follow: 0, overdue_rate: 0,
    service_perf: [], sources: {},
  });

  const queryForm = reactive<Record<string, any>>({
    name: '',
    phone: '',
    externalUserid: '',
    remark: '',
    staffRemark: '',
    serviceAdminId: undefined,
    promoAdminId: undefined,
    status: undefined,
    channelId: undefined,
    sourceType: undefined,
    hasOrder: undefined,
    dateRange: [],
  });

  const queryItems = computed(() => {
    const items: any[] = [
      { field: 'name', label: '客户姓名', type: 'input', placeholder: '客户姓名', primary: true },
      { field: 'phone', label: '手机号', type: 'input', placeholder: '手机号', primary: true },
      { field: 'status', label: '状态', type: 'select', options: statusOptions, primary: true },
      { field: 'externalUserid', label: '外部联系人 ID', type: 'input', placeholder: '外部联系人 ID' },
      { field: 'remark', label: '客户备注', type: 'input', placeholder: '客户备注' },
      { field: 'staffRemark', label: '员工备注', type: 'input', placeholder: '员工备注' },
    ];
    if (perm.has('admin.view')) {
      items.push(
        { field: 'serviceAdminId', label: '服务人', type: 'select', options: adminSelectOptions.value },
        { field: 'promoAdminId', label: '推广人', type: 'select', options: adminSelectOptions.value },
      );
    }
    if (perm.has('sales.view') || perm.has('sales.view.all')) {
      items.push({ field: 'channelId', label: '销售渠道', type: 'select', options: salesOptions.value });
    }
    items.push(
      { field: 'sourceType', label: '来源', type: 'select', options: sourceOptions },
      { field: 'hasOrder', label: '有无订单', type: 'select', options: hasOrderOptions },
      { field: 'dateRange', label: '创建时间', type: 'range' },
    );
    return items;
  });

  const statusOptions = [
    { label: '正常', value: 1 },
    { label: '已停用', value: 4 },
    { label: '已合并', value: 3 },
    { label: '已删除', value: 2 },
  ];
  const sourceOptions = [
    { label: '活码添加', value: 'contact_way' },
    { label: '手工/导入', value: 'manual' },
    { label: '通讯录同步', value: 'import' },
  ];
  const hasOrderOptions = [
    { label: '有订单', value: '1' },
    { label: '无订单', value: '0' },
  ];
  const adminSelectOptions = computed(() =>
    adminOptions.value.map((a) => ({ label: a.name || a.username, value: a.id })),
  );

  const load = async () => {
    loading.value = true;
    try {
      const params: Record<string, any> = {
        page: page.value,
        pageSize: pageSize.value,
        name: queryForm.name || undefined,
        phone: queryForm.phone || undefined,
        externalUserid: queryForm.externalUserid || undefined,
        remark: queryForm.remark || undefined,
        staffRemark: queryForm.staffRemark || undefined,
        serviceAdminId: queryForm.serviceAdminId || undefined,
        promoAdminId: queryForm.promoAdminId || undefined,
        status: queryForm.status ?? undefined,
        channelId: queryForm.channelId || undefined,
        sourceType: queryForm.sourceType || undefined,
        hasOrder: queryForm.hasOrder ?? undefined,
      };
      if (queryForm.dateRange?.[0]) params.createdAtStart = queryForm.dateRange[0];
      if (queryForm.dateRange?.[1]) params.createdAtEnd = queryForm.dateRange[1];
      const res: any = await axios.get('/admin/customer/list', { params });
      list.value = res?.data?.list ?? [];
      total.value = Number(res?.data?.total ?? 0);
      loadStats();
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '客户列表加载失败');
      list.value = [];
      total.value = 0;
    } finally {
      loading.value = false;
    }
  };

  const loadStats = async () => {
    try {
      const res: any = await axios.get('/admin/customer/stats');
      Object.assign(stats, res?.data ?? {});
    } catch {
      /* 看板失败不影响列表 */
    }
  };

  const onSearch = () => {
    page.value = 1;
    load();
  };

  const resetQueryForm = () => {
    Object.assign(queryForm, {
      name: '',
      phone: '',
      externalUserid: '',
      remark: '',
      staffRemark: '',
      serviceAdminId: undefined,
      promoAdminId: undefined,
      status: undefined,
      channelId: undefined,
      sourceType: undefined,
      hasOrder: undefined,
      dateRange: [],
    });
  };
  const resetQuery = () => {
    resetQueryForm();
    page.value = 1;
    load();
  };
  const applySavedView = (query: Record<string, any>) => {
    resetQueryForm();
    Object.assign(queryForm, query || {});
    page.value = 1;
    load();
  };

  const onPageChange = (p: number) => {
    page.value = p;
    load();
  };

  const loadAdmins = async () => {
    if (!perm.has('admin.view')) return;
    try {
      const all: any[] = [];
      for (let page = 1; page <= 100; page += 1) {
        const res: any = await axios.get('/admin/admin/list', { params: { page, pageSize: 100 } });
        const rows = res?.data?.list ?? [];
        all.push(...rows);
        if (all.length >= Number(res?.data?.total ?? 0) || rows.length < 100) break;
      }
      adminOptions.value = all.map((a: any) => ({
        id: a.id, username: a.username, name: a.name,
      }));
    } catch {
      adminOptions.value = [];
    }
  };

  const loadChannels = async () => {
    if (!(perm.has('sales.view') || perm.has('sales.view.all'))) return;
    try {
      const all: any[] = [];
      for (let page = 1; page <= 50; page += 1) {
        const res: any = await axios.get('/admin/sales/list', { params: { page, pageSize: 100 } });
        const list = res?.data?.list ?? [];
        all.push(...list);
        if (all.length >= Number(res?.data?.total ?? 0) || list.length < 100) break;
      }
      salesOptions.value = all.map((c: any) => ({ label: c.name, value: c.id }));
    } catch {
      salesOptions.value = [];
    }
  };

  const sourceText = (v: string) =>
    ({ contact_way: '活码添加', manual: '手工/导入', import: '通讯录同步', order: '订单匹配' } as Record<string, string>)[v] || '—';
  const sourceColor = (v: string) => (v === 'contact_way' ? 'arcoblue' : v === 'order' ? 'orange' : 'gray');
  const statusText = (v: number) => ({ 1: '正常', 2: '已删除', 3: '已合并', 4: '已停用' } as Record<number, string>)[v] || '—';
  const money = (v: any) => Number(v || 0).toFixed(2);
  const shortTime = (v: string | null) => (v ? String(v).slice(5, 16) : '');
  const orderStatusText = (v: number) =>
    ({ 1: '待处理', 2: '已提交', 3: '已完成', 4: '订单失败', 5: '异常', 6: '已取消' } as Record<number, string>)[v] || '—';

  /* ---------------- 详情 ---------------- */
  const detailVisible = ref(false);
  const detailLoading = ref(false);
  const detail = ref<any>(null);
  const timelineItems = ref<any[]>([]);
  const timelineColor = (type: string) =>
    ({ customer: 'arcoblue', order: 'green', order_event: 'gray', follow: 'orange', note: 'purple', audit: 'gray' } as Record<string, string>)[type] || 'gray';

  const manualTags = computed(() =>
    (detail.value?.tags ?? []).filter((t: any) => t.tag_type === 'manual').map((t: any) => t.tag),
  );
  const autoTags = computed(() =>
    (detail.value?.tags ?? []).filter((t: any) => t.tag_type === 'auto').map((t: any) => t.tag),
  );
  const wecomTags = computed(() =>
    (detail.value?.tags ?? []).filter((t: any) => t.tag_type === 'wecom').map((t: any) => t.tag),
  );

  const openDetail = async (row: any) => {
    detailVisible.value = true;
    detailLoading.value = true;
    detail.value = null;
    timelineItems.value = [];
    try {
      const [res, tl]: any[] = await Promise.all([
        axios.get('/admin/customer/detail', { params: { id: row.id } }),
        axios.get('/admin/customer/timeline', { params: { id: row.id } }).catch(() => null),
      ]);
      detail.value = res?.data ?? null;
      timelineItems.value = tl?.data?.list ?? [];
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '客户详情加载失败');
    } finally {
      detailLoading.value = false;
    }
  };

  /* ---------------- 编辑 ---------------- */
  const editVisible = ref(false);
  const editSaving = ref(false);
  const editForm = reactive<any>({ id: 0, name: '', primary_phone: '', age: null, gender: 0, staff_remark: '', remark: '' });

  const openEdit = () => {
    if (!detail.value) return;
    const c = detail.value.customer;
    Object.assign(editForm, {
      id: c.id,
      name: c.name || '',
      primary_phone: c.primary_phone || '',
      age: c.age ?? null,
      gender: c.gender ?? 0,
      staff_remark: c.staff_remark || '',
      remark: c.remark || '',
    });
    editVisible.value = true;
  };

  const saveEdit = async () => {
    editSaving.value = true;
    try {
      await axios.post('/admin/customer/save', { ...editForm });
      Message.success('已保存');
      editVisible.value = false;
      await openDetail({ id: editForm.id });
      load();
      return true;
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '保存失败');
      return false;
    } finally {
      editSaving.value = false;
    }
  };

  /* ---------------- 标签 / 备注 ---------------- */
  const newTag = ref('');
  const wecomTagPushing = ref(false);
  const allTags = computed(() => (detail.value?.tags ?? []).map((t: any) => t.tag));

  const saveTags = async (tags: string[]) => {
    if (!detail.value) return null;
    const res: any = await axios.post('/admin/customer/tags', { id: detail.value.customer.id, tags });
    await openDetail({ id: detail.value.customer.id });
    load();
    return res?.data?.wecom_sync ?? null;
  };

  const tagSyncTip = (sync: any, okText: string) => {
    if (sync?.ok) {
      Message.success(`${okText}，已同步企微`);
      return;
    }
    if (sync?.msg && !sync?.skipped) {
      Message.warning(`${okText}，但企微同步失败：${sync.msg}`);
      return;
    }
    Message.success(okText);
  };

  const addTag = async () => {
    const tag = newTag.value.trim();
    if (!tag) return;
    if (allTags.value.includes(tag)) {
      Message.warning('标签已存在');
      return;
    }
    try {
      const sync = await saveTags([...manualTags.value, tag]);
      newTag.value = '';
      tagSyncTip(sync, '已添加');
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '添加失败');
    }
  };
  const removeTag = async (tag: string) => {
    try {
      const sync = await saveTags(manualTags.value.filter((t: string) => t !== tag));
      tagSyncTip(sync, '已删除');
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '删除失败');
    }
  };

  const pushTagsToWecom = async () => {
    if (!detail.value || wecomTagPushing.value) return;
    wecomTagPushing.value = true;
    try {
      const res: any = await axios.post('/admin/customer/pushTags', { id: detail.value.customer.id });
      const sync = res?.data?.wecom_sync;
      if (sync?.ok) Message.success(sync.msg || '已同步到企微');
      else if (sync?.skipped) Message.warning(sync.msg || '未开启企微标签同步');
      else Message.error(sync?.msg || '同步失败');
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '同步失败');
    } finally {
      wecomTagPushing.value = false;
    }
  };

  const newNote = ref('');
  const noteSaving = ref(false);
  const addNote = async () => {
    if (!detail.value || !newNote.value.trim()) return;
    noteSaving.value = true;
    try {
      await axios.post('/admin/customer/note', { id: detail.value.customer.id, content: newNote.value.trim() });
      newNote.value = '';
      await openDetail({ id: detail.value.customer.id });
      Message.success('备注已添加');
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '备注失败');
    } finally {
      noteSaving.value = false;
    }
  };

  /* ---------------- 转交 / 合并 ---------------- */
  const transferVisible = ref(false);
  const transferSaving = ref(false);
  const transferTarget = ref<number | undefined>();
  const openTransfer = () => {
    if (!perm.has('admin.view')) {
      Message.warning('没有查看账户列表的权限，无法选择新服务人');
      return;
    }
    transferTarget.value = detail.value?.customer?.service_admin_id ?? undefined;
    transferVisible.value = true;
  };
  const doTransfer = async () => {
    if (!detail.value || !transferTarget.value) {
      Message.warning('请选择新服务人');
      return false;
    }
    transferSaving.value = true;
    try {
      await axios.post('/admin/customer/transfer', {
        id: detail.value.customer.id,
        service_admin_id: transferTarget.value,
      });
      Message.success('已转交');
      transferVisible.value = false;
      await openDetail({ id: detail.value.customer.id });
      load();
      return true;
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '转交失败');
      return false;
    } finally {
      transferSaving.value = false;
    }
  };

  const mergeVisible = ref(false);
  const mergeSaving = ref(false);
  const mergeTarget = ref<number | undefined>();
  const openMerge = () => {
    mergeTarget.value = undefined;
    mergeVisible.value = true;
  };
  const doMerge = async () => {
    if (!detail.value || !mergeTarget.value) {
      Message.warning('请输入目标客户 ID');
      return false;
    }
    mergeSaving.value = true;
    try {
      await axios.post('/admin/customer/merge', {
        id: detail.value.customer.id,
        target_id: mergeTarget.value,
      });
      Message.success('已合并');
      mergeVisible.value = false;
      detailVisible.value = false;
      load();
      return true;
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '合并失败');
      return false;
    } finally {
      mergeSaving.value = false;
    }
  };

  const toggleStatus = async () => {
    if (!detail.value) return;
    const c = detail.value.customer;
    if (c.status === 3 || c.status === 2) {
      Message.warning('已合并/已删除客户不可修改状态');
      return;
    }
    const next = c.status === 1 ? 4 : 1;
    try {
      await axios.post('/admin/customer/status', { id: c.id, status: next });
      Message.success(next === 4 ? '已停用' : '已恢复');
      await openDetail({ id: c.id });
      load();
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '操作失败');
    }
  };

  const unbindOrder = async (order: any) => {
    if (!detail.value) return;
    try {
      await axios.post('/admin/customer/unbindOrders', {
        id: detail.value.customer.id,
        order_ids: [order.id],
      });
      Message.success('已解绑');
      await openDetail({ id: detail.value.customer.id });
      load();
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '解绑失败');
    }
  };

  /* ---------------- 专属链接 ---------------- */
  const linkVisible = ref(false);
  const linkInfo = ref<any>(null);
  const makeLink = async (row: any) => {
    try {
      const res: any = await axios.post('/admin/customer/link', { id: row.id, days: 7 });
      linkInfo.value = res?.data ?? null;
      linkVisible.value = true;
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '生成链接失败');
    }
  };
  const copyLink = async () => {
    if (linkInfo.value?.url && (await writeClipboard(linkInfo.value.url))) {
      Message.success('已复制专属链接');
    }
  };

  /* ---------------- 绑定历史订单 ---------------- */
  const bindVisible = ref(false);
  const bindLoading = ref(false);
  const bindSaving = ref(false);
  const bindCustomerId = ref(0);
  const bindRows = ref<any[]>([]);
  const bindSelected = ref<number[]>([]);

  const openBind = async (row: any) => {
    bindCustomerId.value = Number(row.id);
    bindRows.value = [];
    bindSelected.value = [];
    bindVisible.value = true;
    bindLoading.value = true;
    try {
      const res: any = await axios.get('/admin/customer/matchPreview', { params: { id: row.id } });
      bindRows.value = res?.data?.list ?? [];
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '匹配订单失败');
    } finally {
      bindLoading.value = false;
    }
  };
  const doBind = async () => {
    if (!bindSelected.value.length) {
      Message.warning('请选择订单');
      return false;
    }
    bindSaving.value = true;
    try {
      const res: any = await axios.post('/admin/customer/bindOrders', {
        id: bindCustomerId.value,
        order_ids: bindSelected.value,
      });
      Message.success(`已绑定 ${res?.data?.bound ?? 0} 单`);
      bindVisible.value = false;
      if (detailVisible.value && detail.value?.customer?.id === bindCustomerId.value) {
        await openDetail({ id: bindCustomerId.value });
      }
      load();
      return true;
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '绑定失败');
      return false;
    } finally {
      bindSaving.value = false;
    }
  };

  /* ---------------- 活码 ---------------- */
  const qrVisible = ref(false);
  const qrInfo = ref<any>(null);
  const qrLoading = ref(false);
  const qrError = ref('');
  const openMyContactWay = async () => {
    qrVisible.value = true;
    qrLoading.value = true;
    qrInfo.value = null;
    qrError.value = '';
    try {
      const res: any = await axios.post('/admin/wecom/contactWay', {});
      qrInfo.value = res?.data ?? null;
      if (!qrInfo.value?.qr_code) {
        qrError.value = '企业微信未返回二维码地址，请检查客户联系接口权限';
      }
    } catch (e: any) {
      qrError.value = e?.msg || e?.message || '生成活码失败';
    } finally {
      qrLoading.value = false;
    }
  };
  const copyQrCode = async () => {
    if (qrInfo.value?.qr_code && (await writeClipboard(String(qrInfo.value.qr_code)))) {
      Message.success('已复制活码链接');
    }
  };

  onMounted(async () => {
    loadAdmins();
    loadChannels();
    await load();
    const cid = Number(route.query.customer_id || 0);
    if (cid > 0) openDetail({ id: cid });
  });

  watch(
    () => route.query.customer_id,
    (v) => {
      const cid = Number(v || 0);
      if (cid > 0) openDetail({ id: cid });
    }
  );
</script>

<style scoped lang="less">
  .container { padding: 0 20px 20px; }
  .stat-row { margin-bottom: 16px; }
  .stat-card { border-radius: 8px; }
  .stat-value { font-size: 24px; line-height: 32px; font-weight: 600; color: var(--color-text-1); }
  .stat-value.danger { color: rgb(var(--red-6)); }
  .stat-label { margin-top: 2px; color: var(--color-text-3); font-size: 12px; }
  .toolbar { margin-bottom: 16px; }
  .toolbar-right { display: flex; align-items: center; justify-content: end; }
  .hint { color: var(--color-text-3); font-size: 12px; margin-right: 12px; }
  .action-icon {
    display: flex;
    cursor: pointer;
    color: var(--color-text-2);
    &:hover { color: rgb(var(--arcoblue-6)); }
  }

  .cust-cell { display: flex; align-items: center; gap: 8px; min-width: 0; }
  .cust-avatar { flex: 0 0 auto; background: rgb(var(--arcoblue-6)); }
  .cust-meta { min-width: 0; }
  .cell-title { font-size: 13px; line-height: 20px; color: var(--color-text-1); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .cell-sub { font-size: 12px; line-height: 17px; color: var(--color-text-3); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .cell-mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px; white-space: nowrap; }
  .tag-line { display: flex; gap: 4px; flex-wrap: nowrap; overflow: hidden; }

  .op-btn {
    height: 26px;
    padding: 0 10px;
    font-size: 13px;
    line-height: 26px;
    color: rgb(var(--arcoblue-6)) !important;
    background: rgba(var(--arcoblue-6), 0.09) !important;
    border: none !important;
    border-radius: 4px;
  }
  .op-green { color: rgb(var(--green-6)) !important; background: rgba(var(--green-6), 0.09) !important; }
  .op-gray { color: var(--color-text-2) !important; background: var(--color-fill-2) !important; }

  .detail-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px; }
  .detail-person { display: flex; align-items: center; gap: 12px; }
  .detail-name { font-size: 17px; font-weight: 500; color: var(--color-text-1); }
  .detail-desc { margin-bottom: 8px; }

  .section-block { padding: 16px 0; border-top: 1px solid var(--color-border-1); }
  .section-head-row { display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px; }
  .tag-edit { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
  .tag-input { width: 120px; }
  .note-input { margin-bottom: 14px; }
  .note-input :deep(.arco-textarea) { margin-bottom: 8px; }
  .note-list { padding-top: 4px; }
  .note-head { display: flex; gap: 10px; align-items: baseline; }
  .note-content { margin-top: 4px; color: var(--color-text-2); font-size: 13px; line-height: 1.6; white-space: pre-wrap; }

  .link-sub { color: var(--color-text-3); }
  .link-box { display: flex; gap: 8px; width: 100%; }
  .link-tip { margin-top: 10px; color: var(--color-text-3); font-size: 12px; }

  .qr-wrap { text-align: center; }
  .qr-img { width: 260px; height: 260px; object-fit: contain; }
  .qr-tip { margin-top: 12px; color: var(--color-text-3); font-size: 12px; line-height: 1.6; }
  .qr-meta { margin-top: 8px; color: var(--color-text-3); font-size: 12px; }
  .qr-actions { margin-top: 10px; }
  .qr-note {
    margin-top: 14px;
    padding: 9px 12px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 1.7;
    background: var(--color-fill-1);
    border-radius: 6px;
    text-align: left;
  }

  .perf-hint {
    margin: 0 0 12px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 1.7;
  }

  .danger-item { color: rgb(var(--red-6)); }
</style>
