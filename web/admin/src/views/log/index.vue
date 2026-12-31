<template>
  <div class="container">
    <Breadcrumb :items="['menu.log']" />
    <a-card class="general-card" :bordered="false">
      <a-tabs v-model:active-key="tab" type="line" size="large" lazy-load class="log-tabs">
        <!-- ============ 操作日志（人在后台做了什么）============ -->
        <a-tab-pane v-if="perm.has('log.audit')" key="audit" title="操作日志">
          <QueryFilter
            :model="query"
            :items="queryItems"
            @search="reload"
            @reset="resetQuery"
          />
          <a-divider style="margin: 4px 0 12px 0" />

          <a-row style="margin-bottom: 16px">
            <a-col :span="16">
              <span class="hint">
                记录后台所有写操作（登录、订单处理、产品、渠道、配置、退款等），敏感字段已脱敏
              </span>
            </a-col>
            <a-col :span="8" class="toolbar-right">
              <a-tooltip content="刷新">
                <div class="action-icon" @click="load"><icon-refresh :size="18" /></div>
              </a-tooltip>
            </a-col>
          </a-row>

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
              <a-table-column title="分类" :width="110">
                <template #cell="{ record }">
                  <a-tag :color="catColor(record.category)" size="small">{{ record.categoryText }}</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="级别" :width="80">
                <template #cell="{ record }">
                  <a-tag :color="levelColor(record.level)" size="small">{{ record.levelText }}</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="操作内容" :width="220">
                <template #cell="{ record }">
                  <div class="cell-title">{{ record.title }}</div>
                  <div class="cell-sub mono">{{ record.action }}</div>
                </template>
              </a-table-column>
              <a-table-column title="关联订单" :width="140">
                <template #cell="{ record }">
                  <span v-if="record.order_no" class="mono copyable" @click="copyText(record.order_no)">
                    {{ record.order_no }}
                  </span>
                  <span v-else class="sub">-</span>
                </template>
              </a-table-column>
              <a-table-column title="对象" :width="130">
                <template #cell="{ record }">
                  <span v-if="record.target_type" class="mono">
                    {{ record.target_type }}#{{ record.target_id ?? '-' }}
                  </span>
                  <span v-else class="sub">-</span>
                </template>
              </a-table-column>
              <a-table-column title="操作人" :width="120">
                <template #cell="{ record }">
                  {{ record.admin_name || 'system' }}
                </template>
              </a-table-column>
              <a-table-column title="IP" data-index="ip" :width="130">
                <template #cell="{ record }">
                  <span class="mono">{{ record.ip || '-' }}</span>
                </template>
              </a-table-column>
              <a-table-column title="时间" data-index="created_at" :width="165" />
              <a-table-column title="操作" :width="80" fixed="right" align="center">
                <template #cell="{ record }">
                  <a-button size="mini" @click="openDetail(record)">详情</a-button>
                </template>
              </a-table-column>
            </template>
          </a-table>
        </a-tab-pane>

        <!-- ============ ApiZes 日志 ============ -->
        <a-tab-pane v-if="perm.has('log.apizes')" key="apizes" title="ApiZes 日志">
          <!-- 统计卡片（总调用/成功失败/累计积分/平均耗时）已按需求移除 -->
          <QueryFilter
            :model="azQuery"
            :items="azQueryItems"
            @search="azReload"
            @reset="azReset"
          />
          <a-divider style="margin: 4px 0 12px 0" />

          <a-table
            :data="azList"
            :loading="azLoading"
            row-key="id"
            :pagination="azPagination"
            :bordered="false"
            :size="tableSize"
            :scroll="{ x: '100%' }"
            @page-change="azOnPage"
            @page-size-change="azOnPageSize"
          >
            <template #columns>
              <a-table-column title="ID" data-index="id" :width="70" />
              <a-table-column title="接口" :width="120">
                <template #cell="{ record }">
                  <a-tag :color="apiColor(record.api)" size="small">{{ azApiOptions[record.api] || record.api }}</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="场景" :width="110">
                <template #cell="{ record }">
                  <span class="sub">{{ azSceneOptions[record.scene] || record.scene || '-' }}</span>
                </template>
              </a-table-column>
              <a-table-column title="结果" :width="80" align="center">
                <template #cell="{ record }">
                  <a-tag :color="record.ok ? 'green' : 'red'" size="small">{{ record.ok ? '成功' : '失败' }}</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="耗时" :width="90" align="center">
                <template #cell="{ record }">
                  <span v-if="record.cost_ms !== null" :class="{ fail: record.cost_ms > 3000 }">{{ record.cost_ms }} ms</span>
                  <span v-else>-</span>
                </template>
              </a-table-column>
              <a-table-column title="积分" :width="80" align="center">
                <template #cell="{ record }">
                  <span>{{ Number(record.points) || 0 }}</span>
                </template>
              </a-table-column>
              <a-table-column title="请求参数" :width="220">
                <template #cell="{ record }">
                  <a-typography-text class="mono-sm" ellipsis :content="record.request || '-'">{{ record.request || '-' }}</a-typography-text>
                </template>
              </a-table-column>
              <a-table-column title="错误信息">
                <template #cell="{ record }">
                  <span v-if="record.error_msg" class="fail">{{ record.error_msg }}</span>
                  <span v-else class="sub">-</span>
                </template>
              </a-table-column>
              <a-table-column title="订单" :width="100">
                <template #cell="{ record }">
                  <span v-if="record.order_id" class="mono">#{{ record.order_id }}</span>
                  <span v-else class="sub">-</span>
                </template>
              </a-table-column>
              <a-table-column title="操作人" :width="100">
                <template #cell="{ record }">{{ record.operator || '-' }}</template>
              </a-table-column>
              <a-table-column title="时间" data-index="created_at" :width="165" />
              <a-table-column title="操作" :width="80" fixed="right" align="center">
                <template #cell="{ record }">
                  <a-button size="mini" @click="openAzDetail(record)">详情</a-button>
                </template>
              </a-table-column>
            </template>
          </a-table>
        </a-tab-pane>

        <!-- ============ 上游日志（与上游的请求/响应原文）============ -->
        <a-tab-pane v-if="perm.has('log.channel')" key="channel" title="上游日志">
          <ChannelLogTable />
        </a-tab-pane>

        <!-- ============ 通知日志（发给谁、是否成功）============ -->
        <a-tab-pane v-if="perm.has('notify.view')" key="notify" title="通知日志">
          <QueryFilter
            :model="ntQuery"
            :items="ntQueryItems"
            @search="reloadNotify"
            @reset="resetNotifyQuery"
          />
          <a-divider style="margin: 4px 0 12px 0" />

          <a-row style="margin-bottom: 16px">
            <a-col :span="16">
              <a-space :size="16">
                <span class="hint">今日 {{ ntStats.today }} 条</span>
                <span class="hint">成功 {{ ntStats.ok }}</span>
                <span class="hint" :class="{ fail: ntStats.failed > 0 }">失败 {{ ntStats.failed }}</span>
                <span class="hint">待发 {{ ntStats.pending }}</span>
              </a-space>
            </a-col>
            <a-col :span="8" style="text-align: right">
              <a-button @click="loadNotify">
                <template #icon><icon-refresh /></template>
                刷新
              </a-button>
            </a-col>
          </a-row>

          <a-table
            :data="ntRows"
            :loading="ntLoading"
            :bordered="false"
            :pagination="{ current: ntPage, pageSize: 20, total: ntTotal, showTotal: true }"
            row-key="id"
            size="small"
            :scroll="{ x: 950 }"
            @page-change="onNotifyPage"
          >
            <template #columns>
              <a-table-column title="时间" :width="140">
                <template #cell="{ record }">
                  <div class="cell-title">{{ String(record.created_at).slice(0, 10) }}</div>
                  <div class="cell-sub">{{ String(record.created_at).slice(11, 19) }}</div>
                </template>
              </a-table-column>
              <a-table-column title="事件" :width="105">
                <template #cell="{ record }">
                  <a-tag :color="ntLevelColor(record.level)" size="small">{{ record.eventText }}</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="标题" data-index="title" :width="200" ellipsis tooltip />
              <a-table-column title="订单号" :width="105">
                <template #cell="{ record }">
                  <span v-if="record.order_no" class="mono">{{ record.order_no }}</span>
                  <span v-else class="cell-sub">-</span>
                </template>
              </a-table-column>
              <a-table-column title="投递" :width="220">
                <template #cell="{ record }">
                  <a-space wrap :size="4">
                    <a-tag
                      v-for="d in record.deliveries"
                      :key="d.id"
                      :color="d.status === 1 ? 'green' : (d.status === 2 ? 'red' : 'gray')"
                      size="small"
                    >
                      {{ ntChannelLabel(d.channel) }}<template v-if="d.channel === 'site' && d.admin_name">·{{ d.admin_name }}</template>{{ d.status === 2 && d.attempts > 1 ? ` ×${d.attempts}` : '' }}
                    </a-tag>
                    <span v-if="!record.deliveries?.length" class="cell-sub">无</span>
                  </a-space>
                </template>
              </a-table-column>
              <a-table-column title="状态" :width="90">
                <template #cell="{ record }">
                  <a-tag :color="ntDispatchColor(record.dispatch)" size="small">
                    {{ record.dispatchText }}
                  </a-tag>
                </template>
              </a-table-column>
              <a-table-column title="操作" :width="90" align="center" fixed="right">
                <template #cell="{ record }">
                  <a-button size="mini" class="op-btn op-gray" @click="openNotifyDetail(record)">详情</a-button>
                </template>
              </a-table-column>
            </template>
          </a-table>
        </a-tab-pane>

        <!-- ============ 验证记录（短信 / 三要素）============ -->
        <a-tab-pane v-if="perm.has('log.verify')" key="verify" title="验证记录">
          <QueryFilter
            :model="vfQuery"
            :items="vfQueryItems"
            @search="reloadVerify"
            @reset="resetVerifyQuery"
          />
          <a-divider style="margin: 4px 0 12px 0" />

          <a-row style="margin-bottom: 16px">
            <a-col :span="16">
              <span class="hint">短信验证码 / 三要素核验的调用记录与结果（请求 / 响应 / 积分在「ApiZes 日志」中查看）</span>
            </a-col>
            <a-col :span="8" style="text-align: right">
              <a-button @click="loadVerify">
                <template #icon><icon-refresh /></template>
                刷新
              </a-button>
            </a-col>
          </a-row>

          <a-table
            :data="vfRows"
            :loading="vfLoading"
            :bordered="false"
            :pagination="{ current: vfPage, pageSize: 20, total: vfTotal, showTotal: true }"
            row-key="id"
            size="small"
            :scroll="{ x: 1140 }"
            @page-change="onVerifyPage"
          >
            <template #columns>
              <a-table-column title="ID" data-index="id" :width="60" />
              <a-table-column title="类型" :width="100">
                <template #cell="{ record }">
                  <a-tag :color="record.type === 1 ? 'arcoblue' : 'purple'" size="small">{{ record.typeText }}</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="手机号" :width="120">
                <template #cell="{ record }"><span class="mono">{{ record.mobile }}</span></template>
              </a-table-column>
              <a-table-column title="验证对象" :width="150" ellipsis tooltip>
                <template #cell="{ record }">{{ record.target || '-' }}</template>
              </a-table-column>
              <a-table-column title="结果" :width="80">
                <template #cell="{ record }">
                  <a-tag
                    size="small"
                    :color="record.result === null ? 'gray' : (record.result === 1 ? 'green' : 'red')"
                  >{{ record.resultText }}</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="IP" :width="110">
                <template #cell="{ record }"><span class="mono">{{ record.ip || '-' }}</span></template>
              </a-table-column>
              <a-table-column title="过期时间" :width="150">
                <template #cell="{ record }"><span class="nowrap">{{ record.expire_at || '-' }}</span></template>
              </a-table-column>
              <a-table-column title="核销时间" :width="150">
                <template #cell="{ record }"><span class="nowrap">{{ record.used_at || '-' }}</span></template>
              </a-table-column>
              <a-table-column title="创建时间" :width="150">
                <template #cell="{ record }"><span class="nowrap">{{ record.created_at }}</span></template>
              </a-table-column>
              <a-table-column title="操作" :width="70" fixed="right" align="center">
                <template #cell="{ record }">
                  <a-button size="mini" class="op-btn op-gray" @click="openVerifyDetail(record)">详情</a-button>
                </template>
              </a-table-column>
            </template>
          </a-table>
        </a-tab-pane>
      </a-tabs>
    </a-card>

    <!-- 通知详情 -->
    <a-drawer v-model:visible="ntDetailVisible" width="680px" title="通知详情" :footer="false">
      <template v-if="ntDetail">
        <a-descriptions :column="2" size="medium" bordered>
          <a-descriptions-item label="事件">{{ ntDetail.eventText }}</a-descriptions-item>
          <a-descriptions-item label="状态">
            <a-tag :color="ntDispatchColor(ntDetail.dispatch)">{{ ntDetail.dispatchText }}</a-tag>
          </a-descriptions-item>
          <a-descriptions-item label="关联订单">{{ ntDetail.order_no || '-' }}</a-descriptions-item>
          <a-descriptions-item label="级别">{{ ['-', '普通', '重要', '紧急'][ntDetail.level] || '-' }}</a-descriptions-item>
          <a-descriptions-item label="标题" :span="2">{{ ntDetail.title }}</a-descriptions-item>
        </a-descriptions>

        <a-divider orientation="left">消息内容</a-divider>
        <pre class="json-block">{{ ntDetail.content }}</pre>

        <a-divider orientation="left">投递明细</a-divider>
        <a-table :data="ntDetail.deliveries || []" :pagination="false" size="mini" :bordered="false">
          <template #columns>
            <a-table-column title="通道" :width="90">
              <template #cell="{ record }">{{ ntChannelLabel(record.channel) }}</template>
            </a-table-column>
            <a-table-column title="目标" data-index="target" ellipsis tooltip />
            <a-table-column title="状态" :width="80">
              <template #cell="{ record }">
                <a-tag :color="record.status === 1 ? 'green' : (record.status === 2 ? 'red' : 'gray')" size="small">
                  {{ ['待发', '成功', '失败'][record.status] || '-' }}
                </a-tag>
              </template>
            </a-table-column>
            <a-table-column title="尝试" data-index="attempts" :width="60" />
            <a-table-column title="操作" :width="80">
              <template #cell="{ record }">
                <a-button
                  v-if="record.channel !== 'site' && record.status === 2 && perm.has('notify.admin')"
                  size="mini"
                  class="op-btn"
                  @click="retryNotify(record.id)"
                >
                  重发
                </a-button>
              </template>
            </a-table-column>
          </template>
        </a-table>

        <template v-if="ntDetail.deliveries?.some((d: any) => d.error_msg)">
          <a-divider orientation="left">错误信息</a-divider>
          <pre class="json-block fail">{{ ntDetail.deliveries.filter((d: any) => d.error_msg).map((d: any) => `${ntChannelLabel(d.channel)}: ${d.error_msg}`).join('\n') }}</pre>
        </template>
      </template>
    </a-drawer>


    <!-- 验证记录详情 -->
    <a-drawer v-model:visible="vfDetailVisible" width="720px" title="验证记录详情" :footer="false">
      <template v-if="vfDetail">
        <a-descriptions :column="2" size="medium" bordered>
          <a-descriptions-item label="类型">{{ vfDetail.typeText }}</a-descriptions-item>
          <a-descriptions-item label="结果">
            <a-tag :color="vfDetail.result === null ? 'gray' : (vfDetail.result === 1 ? 'green' : 'red')">
              {{ vfDetail.resultText }}
            </a-tag>
          </a-descriptions-item>
          <a-descriptions-item label="手机号"><span class="mono">{{ vfDetail.mobile }}</span></a-descriptions-item>
          <a-descriptions-item label="IP"><span class="mono">{{ vfDetail.ip || '-' }}</span></a-descriptions-item>
          <a-descriptions-item label="业务 ID" :span="2"><span class="mono">{{ vfDetail.biz_id || '-' }}</span></a-descriptions-item>
          <a-descriptions-item label="验证对象" :span="2">{{ vfDetail.target || '-' }}</a-descriptions-item>
          <a-descriptions-item label="创建时间">{{ vfDetail.created_at }}</a-descriptions-item>
          <a-descriptions-item label="过期时间">{{ vfDetail.expire_at || '-' }}</a-descriptions-item>
          <a-descriptions-item label="核销时间" :span="2">{{ vfDetail.used_at || '-' }}</a-descriptions-item>
        </a-descriptions>
        <div class="verify-actions">
          <a-button v-if="perm.has('log.apizes')" type="primary" size="small" @click="openVerifyApiLog(vfDetail)">查看调用日志</a-button>
          <span v-if="perm.has('log.apizes')" class="hint">请求参数 / 上游响应 / HTTP 状态 / 积分消耗在「ApiZes 日志」中，按场景 verify + 当天时间筛选</span>
        </div>
      </template>
    </a-drawer>

    <!-- ApiZes 调用详情 -->
    <a-drawer v-model:visible="azDetailVisible" width="720px" title="ApiZes 调用详情" :footer="false">
      <template v-if="azDetail">
        <a-descriptions :column="2" size="medium" bordered>
          <a-descriptions-item label="接口">{{ azApiOptions[azDetail.api] || azDetail.api }}</a-descriptions-item>
          <a-descriptions-item label="场景">{{ azSceneOptions[azDetail.scene] || azDetail.scene || '-' }}</a-descriptions-item>
          <a-descriptions-item label="结果">
            <a-tag :color="azDetail.ok ? 'green' : 'red'">{{ azDetail.ok ? '成功' : '失败' }}</a-tag>
          </a-descriptions-item>
          <a-descriptions-item label="HTTP 状态">{{ azDetail.http_code ?? '-' }}</a-descriptions-item>
          <a-descriptions-item label="耗时">{{ azDetail.cost_ms }} ms</a-descriptions-item>
          <a-descriptions-item label="消耗积分">{{ Number(azDetail.points) || 0 }}</a-descriptions-item>
          <a-descriptions-item label="关联订单">{{ azDetail.order_id ? '#' + azDetail.order_id : '-' }}</a-descriptions-item>
          <a-descriptions-item label="操作人">{{ azDetail.operator || '-' }}</a-descriptions-item>
          <a-descriptions-item label="请求路径" :span="2">
            <span class="mono">{{ azDetail.api_path }}</span>
          </a-descriptions-item>
          <a-descriptions-item v-if="azDetail.error_msg" label="错误信息" :span="2">
            <span class="fail">{{ azDetail.error_msg }}</span>
          </a-descriptions-item>
          <a-descriptions-item label="时间" :span="2">{{ azDetail.created_at }}</a-descriptions-item>
        </a-descriptions>
        <a-divider orientation="left">请求参数（已脱敏）</a-divider>
        <pre class="json-block">{{ formatJson(azDetail.request) }}</pre>
        <a-divider orientation="left">响应原文</a-divider>
        <pre class="json-block">{{ formatJson(azDetail.response) }}</pre>
      </template>
    </a-drawer>

    <!-- 操作日志详情 -->
    <a-drawer v-model:visible="detailVisible" width="720px" title="操作日志详情" :footer="false">
      <template v-if="detail">
        <a-descriptions :column="2" size="medium" bordered>
          <a-descriptions-item label="分类">{{ detail.categoryText }}</a-descriptions-item>
          <a-descriptions-item label="级别">{{ detail.levelText }}</a-descriptions-item>
          <a-descriptions-item label="标题" :span="2">{{ detail.title }}</a-descriptions-item>
          <a-descriptions-item label="动作" :span="2">
            <span class="mono">{{ detail.action }}</span>
          </a-descriptions-item>
          <a-descriptions-item label="操作人">{{ detail.admin_name || 'system' }}</a-descriptions-item>
          <a-descriptions-item label="操作人ID">{{ detail.admin_id ?? '-' }}</a-descriptions-item>
          <a-descriptions-item label="关联订单">
            <span class="mono">{{ detail.order_no || '-' }}</span>
          </a-descriptions-item>
          <a-descriptions-item label="对象">
            <span class="mono">{{ detail.target_type ? `${detail.target_type}#${detail.target_id}` : '-' }}</span>
          </a-descriptions-item>
          <a-descriptions-item label="IP">{{ detail.ip || '-' }}</a-descriptions-item>
          <a-descriptions-item label="时间">{{ detail.created_at }}</a-descriptions-item>
          <a-descriptions-item label="User-Agent" :span="2">
            <span class="ua">{{ detail.ua || '-' }}</span>
          </a-descriptions-item>
        </a-descriptions>

        <a-divider orientation="left">明细</a-divider>
        <pre class="json-block">{{ formatDetail(detail.detail) }}</pre>
      </template>
    </a-drawer>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue';
  import { Message } from '@arco-design/web-vue';
  import axios from 'axios';
  import { writeClipboard } from '@/utils/clipboard';
  import usePermission from '@/hooks/permission';
  import ChannelLogTable from '@/components/channel-log-table.vue';

  /**
   * Tab 初值按路由决定：
   *   /logs/channel（兼容旧链接）→ 直接打开「上游日志」
   *   其它 → 操作日志
   * 早期这里写死 'audit'，访问旧链接时 Tab 不跟着切，页面会停在操作日志。
   */
  import { useRoute } from 'vue-router';
  const route = useRoute();
  const perm = usePermission();
  const tabPermission: Record<string, string> = {
    audit: 'log.audit',
    apizes: 'log.apizes',
    channel: 'log.channel',
    notify: 'notify.view',
    verify: 'log.verify',
  };
  const canTab = (key: string) => !!tabPermission[key] && perm.has(tabPermission[key]);
  // 支持 ?tab=notify 直达（navbar 铃铛「查看全部」用）
  const tabFromQuery = String(route.query.tab || '');
  const fallbackOrder = route.name === 'ChannelLog'
    ? ['channel', 'audit', 'apizes', 'notify', 'verify']
    : ['audit', 'apizes', 'channel', 'notify', 'verify'];
  const tab = ref(
    canTab(tabFromQuery)
      ? tabFromQuery
      : (fallbackOrder.find(canTab) || 'audit')
  );
  const loading = ref(false);
  const detailVisible = ref(false);
  const detail = ref<Record<string, any> | null>(null);
  const tableSize = ref<'mini' | 'small' | 'medium' | 'large'>('medium');

  // ===== 通知日志 =====
  const ntRows = ref<Array<Record<string, any>>>([]);
  const ntTotal = ref(0);
  const ntPage = ref(1);
  const ntLoading = ref(false);
  const ntStats = reactive<Record<string, any>>({ today: 0, ok: 0, failed: 0, pending: 0 });
  const ntDetailVisible = ref(false);
  const ntDetail = ref<Record<string, any> | null>(null);

  const ntQuery = reactive<Record<string, any>>({
    keyword: '', event: '', dispatch: undefined, dateRange: [],
  });

  const ntQueryItems = computed(() => [
    { field: 'keyword', label: '关键词', type: 'input', placeholder: '标题/订单号' },
    {
      field: 'event', label: '事件', type: 'select',
      options: [
        { value: 'order.created', label: '新订单' },
        { value: 'order.shipped', label: '已发货' },
        { value: 'order.activated', label: '已激活' },
        { value: 'order.problem', label: '订单异常' },
        { value: 'order.refund_request', label: '新退款申请' },
        { value: 'follow.task_assigned', label: '新跟进任务' },
        { value: 'follow.task_overdue', label: '跟进任务逾期' },
        { value: 'system.channel_down', label: '渠道故障' },
        { value: 'report.daily', label: '经营日报' },
      ],
    },
    {
      field: 'dispatch', label: '状态', type: 'select',
      options: [
        { value: 0, label: '待发' },
        { value: 1, label: '发送中' },
        { value: 2, label: '全部成功' },
        { value: 3, label: '部分失败' },
        { value: 4, label: '全部失败' },
        { value: 5, label: '已忽略' },
      ],
    },
    { field: 'dateRange', label: '时间', type: 'range' },
  ]);

  const ntChannelLabel = (c: string) =>
    ({ site: '站内信', webhook: 'Webhook', mail: '邮件', wecom_app: '企业微信' } as Record<string, string>)[c] || c;
  const ntLevelColor = (lv: number) => (lv === 3 ? 'red' : lv === 2 ? 'orange' : 'gray');
  const ntDispatchColor = (d: number) => {
    if (d === 2) return 'green';
    if (d === 3) return 'orange';
    if (d === 4) return 'red';
    if (d === 5) return 'gray';
    return 'gray';
  };

  const loadNotify = async () => {
    ntLoading.value = true;
    try {
      const params: Record<string, any> = { page: ntPage.value, pageSize: 20 };
      if (ntQuery.keyword) params.keyword = ntQuery.keyword;
      if (ntQuery.event) params.event = ntQuery.event;
      if (ntQuery.dispatch !== undefined && ntQuery.dispatch !== null && ntQuery.dispatch !== '') {
        params.dispatch = ntQuery.dispatch;
      }
      if (Array.isArray(ntQuery.dateRange) && ntQuery.dateRange.length === 2) {
        params.startDate = ntQuery.dateRange[0];
        params.endDate = ntQuery.dateRange[1];
      }
      const r = await axios.get<never, { code: number; data: any }>('/admin/notify/list', { params });
      ntRows.value = r.data?.list ?? [];
      ntTotal.value = r.data?.total ?? 0;
      Object.assign(ntStats, r.data?.stats ?? {});
    } finally {
      ntLoading.value = false;
    }
  };

  const reloadNotify = () => {
    ntPage.value = 1;
    loadNotify();
  };

  const resetNotifyQuery = () => {
    Object.assign(ntQuery, { keyword: '', event: '', dispatch: undefined, dateRange: [] });
    reloadNotify();
  };

  const onNotifyPage = (p: number) => {
    ntPage.value = p;
    loadNotify();
  };

  const openNotifyDetail = (row: Record<string, any>) => {
    ntDetail.value = row;
    ntDetailVisible.value = true;
  };

  const retryNotify = async (deliveryId: number) => {
    try {
      const r = await axios.post<never, { code: number; msg: string }>('/admin/notify/retry', {
        delivery_id: deliveryId,
      });
      Message.success(r.msg || '已重发');
      await loadNotify();
      // 刷新抽屉里的数据
      const fresh = ntRows.value.find((x) => x.id === ntDetail.value?.id);
      if (fresh) ntDetail.value = fresh;
    } catch (e: any) {
      Message.error(e?.msg || '重发失败');
    }
  };

  // ===== 验证记录 =====
  const vfRows = ref<Array<Record<string, any>>>([]);
  const vfTotal = ref(0);
  const vfPage = ref(1);
  const vfLoading = ref(false);
  const vfDetailVisible = ref(false);
  const vfDetail = ref<Record<string, any> | null>(null);
  const vfQuery = reactive<Record<string, any>>({ type: undefined, mobile: '', result: undefined, dateRange: [] });

  const vfQueryItems = computed(() => [
    {
      field: 'type', label: '类型', type: 'select',
      options: [
        { value: 1, label: '短信验证码' },
        { value: 2, label: '三要素核验' },
      ],
    },
    { field: 'mobile', label: '手机号', type: 'input', placeholder: '手机号' },
    {
      field: 'result', label: '结果', type: 'select',
      options: [
        { value: 1, label: '通过' },
        { value: 0, label: '未通过' },
      ],
    },
    { field: 'dateRange', label: '时间', type: 'range' },
  ]);

  const loadVerify = async () => {
    vfLoading.value = true;
    try {
      const params: Record<string, any> = { page: vfPage.value, pageSize: 20 };
      if (vfQuery.type !== undefined && vfQuery.type !== '') params.type = vfQuery.type;
      if (vfQuery.mobile) params.mobile = vfQuery.mobile;
      if (vfQuery.result !== undefined && vfQuery.result !== '') params.result = vfQuery.result;
      if (Array.isArray(vfQuery.dateRange) && vfQuery.dateRange.length === 2) {
        params.dateStart = vfQuery.dateRange[0];
        params.dateEnd = vfQuery.dateRange[1];
      }
      const r = await axios.get<never, { code: number; data: any }>('/admin/log/verify', { params });
      vfRows.value = r.data?.list ?? [];
      vfTotal.value = r.data?.total ?? 0;
    } finally {
      vfLoading.value = false;
    }
  };

  const reloadVerify = () => {
    vfPage.value = 1;
    loadVerify();
  };

  const resetVerifyQuery = () => {
    Object.assign(vfQuery, { type: undefined, mobile: '', result: undefined, dateRange: [] });
    reloadVerify();
  };

  const onVerifyPage = (p: number) => {
    vfPage.value = p;
    loadVerify();
  };

  const openVerifyDetail = async (row: Record<string, any>) => {
    const r = await axios.get<never, { code: number; data: any }>('/admin/log/verifyDetail', {
      params: { id: row.id },
    });
    vfDetail.value = r.data;
    vfDetailVisible.value = true;
  };

  // ===== ApiZes 日志 =====
  const azList = ref<Array<Record<string, any>>>([]);
  const azLoading = ref(false);
  const azApiOptions = ref<Record<string, string>>({});
  const azSceneOptions = ref<Record<string, string>>({});
  const azQuery = reactive<Record<string, any>>({ api: undefined, scene: undefined, ok: undefined, keyword: '', dateRange: [] });
  const azPagination = reactive({
    total: 0, current: 1, pageSize: 20,
    showTotal: true, showJumper: true, showPageSize: true,
    pageSizeOptions: [20, 50, 100],
  });
  /** ApiZes 筛选项（与其它页面统一用 QueryFilter 渲染） */
  const azQueryItems = computed(() => [
    { field: 'keyword', label: '关键词', type: 'input' as const, placeholder: '错误信息 / 参数' },
    {
      field: 'api', label: '接口', type: 'select' as const,
      options: Object.entries(azApiOptions.value).map(([v, l]) => ({ label: String(l), value: v })),
    },
    {
      field: 'scene', label: '场景', type: 'select' as const,
      options: Object.entries(azSceneOptions.value).map(([v, l]) => ({ label: String(l), value: v })),
    },
    {
      field: 'ok', label: '结果', type: 'select' as const,
      options: [{ label: '成功', value: 1 }, { label: '失败', value: 0 }],
    },
    { field: 'dateRange', label: '时间范围', type: 'range' as const },
  ]);

  const azDetailVisible = ref(false);
  const azDetail = ref<Record<string, any> | null>(null);

  const apiColor = (api: string) =>
    ({ real_online: 'arcoblue', real_three: 'purple', send_sms: 'orange', express: 'green', balance: 'gray' } as Record<string, string>)[api] ?? 'gray';

  const azLoad = async () => {
    azLoading.value = true;
    try {
      const res = await axios.get('/admin/log/apizes', {
        params: {
          page: azPagination.current,
          pageSize: azPagination.pageSize,
          api: azQuery.api,
          scene: azQuery.scene,
          ok: azQuery.ok,
          keyword: azQuery.keyword || undefined,
          dateStart: azQuery.dateRange?.[0],
          dateEnd: azQuery.dateRange?.[1],
        },
      });
      const d = res.data;
      azList.value = d.list ?? [];
      azPagination.total = d.total ?? 0;
      azApiOptions.value = d.apiOptions ?? {};
      azSceneOptions.value = d.sceneOptions ?? {};
    } finally {
      azLoading.value = false;
    }
  };
  const azReload = () => { azPagination.current = 1; azLoad(); };
  const azOnPage = (p: number) => { azPagination.current = p; azLoad(); };
  const azOnPageSize = (s: number) => { azPagination.pageSize = s; azPagination.current = 1; azLoad(); };
  const azReset = () => {
    Object.assign(azQuery, { api: undefined, scene: undefined, ok: undefined, keyword: '', dateRange: [] });
    azReload();
  };
  const openAzDetail = (row: Record<string, any>) => {
    azDetail.value = row;
    azDetailVisible.value = true;
  };

  /** 验证记录 → ApiZes 日志：两表无外键，按 scene=verify + 当天时间定位 */
  const openVerifyApiLog = (row: Record<string, any>) => {
    if (!perm.has('log.apizes')) {
      Message.warning('没有查看 ApiZes 日志的权限');
      return;
    }
    vfDetailVisible.value = false;
    const day = String(row.created_at || '').slice(0, 10);
    Object.assign(azQuery, {
      api: undefined,
      scene: 'verify',
      ok: undefined,
      keyword: '',
      dateRange: day ? [day, day] : [],
    });
    azPagination.current = 1;
    if (tab.value === 'apizes') {
      azLoad();
    } else {
      // 清空列表让 watch(tab) 统一触发一次加载，避免切 Tab + 手动调用发出两次请求
      azList.value = [];
      tab.value = 'apizes';
    }
  };
  const formatJson = (v: any) => {
    if (!v) return '（无）';
    try {
      return JSON.stringify(typeof v === 'string' ? JSON.parse(v) : v, null, 2);
    } catch {
      return String(v);
    }
  };

  const list = ref<Array<Record<string, any>>>([]);
  const categories = ref<Record<string, string>>({});
  const levels = ref<Record<number, string>>({});
  const total = ref(0);

  const pagination = reactive({
    total: 0, current: 1, pageSize: 20,
    showTotal: true, showJumper: true, showPageSize: true,
    pageSizeOptions: [20, 50, 100],
  });

  const query = reactive<Record<string, any>>({
    category: undefined,
    level: undefined,
    keyword: '',
    adminName: '',
    orderNo: '',
    ip: '',
    dateRange: [],
  });

  const queryItems = computed(() => [
    { field: 'keyword', label: '关键词', type: 'input' as const, placeholder: '标题 / 订单号' },
    { field: 'adminName', label: '操作人', type: 'input' as const, placeholder: '操作人' },
    {
      field: 'category', label: '分类', type: 'select' as const,
      options: Object.entries(categories.value).map(([v, l]) => ({ label: l, value: v })),
    },
    {
      field: 'level', label: '级别', type: 'select' as const,
      options: [{ label: '信息', value: 1 }, { label: '警告', value: 2 }, { label: '错误', value: 3 }],
    },
    { field: 'orderNo', label: '订单号', type: 'input' as const, placeholder: '完整订单号' },
    { field: 'ip', label: 'IP', type: 'input' as const, placeholder: 'IP 地址' },
    { field: 'dateRange', label: '时间范围', type: 'range' as const },
  ]);

  const catColor = (c: string) =>
    ({
      auth: 'arcoblue', admin: 'purple', order: 'green', product: 'cyan',
      channel: 'orange', pay: 'red', risk: 'gold', setting: 'magenta', system: 'gray',
    } as Record<string, string>)[c] ?? 'gray';

  const levelColor = (l: number) =>
    ({ 1: 'gray', 2: 'orange', 3: 'red' } as Record<number, string>)[l] ?? 'gray';

  const load = async () => {
    loading.value = true;
    try {
      const res = await axios.get('/admin/log/audit', {
        params: {
          page: pagination.current,
          pageSize: pagination.pageSize,
          category: query.category,
          level: query.level,
          keyword: query.keyword || undefined,
          adminName: query.adminName || undefined,
          orderNo: query.orderNo || undefined,
          ip: query.ip || undefined,
          dateStart: query.dateRange?.[0],
          dateEnd: query.dateRange?.[1],
        },
      });
      const d = res.data;
      list.value = d.list ?? [];
      total.value = d.total ?? 0;
      pagination.total = d.total ?? 0;
      categories.value = d.categories ?? {};
      levels.value = d.levels ?? {};
    } finally {
      loading.value = false;
    }
  };

  const reload = () => {
    pagination.current = 1;
    load();
  };

  const onPage = (p: number) => {
    pagination.current = p;
    load();
  };
  const onPageSize = (s: number) => {
    pagination.pageSize = s;
    pagination.current = 1;
    load();
  };

  const resetQuery = () => {
    Object.assign(query, {
      category: undefined, level: undefined, keyword: '',
      adminName: '', orderNo: '', ip: '', dateRange: [],
    });
    reload();
  };

  const openDetail = async (row: Record<string, any>) => {
    detailVisible.value = true;
    detail.value = null;
    try {
      const res = await axios.get('/admin/log/auditDetail', { params: { id: row.id } });
      detail.value = res.data;
    } catch {
      detailVisible.value = false;
    }
  };

  const formatDetail = (d: any) => (d ? JSON.stringify(d, null, 2) : '（无明细）');

  const copyText = async (text: string) => {
    if (await writeClipboard(text)) Message.success('已复制');
    else Message.warning('复制失败，请手动复制');
  };

  watch(tab, (v) => {
    if (v === 'apizes' && !azList.value.length) azLoad();
    if (v === 'notify' && !ntRows.value.length) loadNotify();
    if (v === 'verify' && !vfRows.value.length) loadVerify();
  });

  onMounted(() => {
    // watch 不会在初始化时触发，按当前 Tab 加载，避免无权限的 Tab 提前请求
    if (tab.value === 'audit') load();
    if (tab.value === 'apizes') azLoad();
    if (tab.value === 'notify') loadNotify();
    if (tab.value === 'verify') loadVerify();
  });
</script>

<script lang="ts">
  export default { name: 'SystemLog' };
</script>

<style scoped lang="less">
  /**
   * Tab 顶部微调
   *
   * .arco-tabs-tab 自带 padding: 10px 0（大尺寸，总高 44px），
   * 叠加卡片内边距 20px 后 Tab 文字距卡片顶端是 30px，
   * 比普通卡片标题明显更空。负 margin 抵掉 8px。
   */
  .log-tabs {
    margin-top: -8px;
  }

  .hint {
    color: var(--color-text-3);
    font-size: 13px;
  }

  .toolbar-right {
    display: flex;
    align-items: center;
    justify-content: end;
  }

  .action-icon {
    display: flex;
    padding: 4px;
    cursor: pointer;

    &:hover {
      color: rgb(var(--arcoblue-6));
    }
  }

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

  .nowrap { white-space: nowrap; }

  .mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
  }

  .copyable {
    cursor: pointer;

    &:hover {
      color: rgb(var(--arcoblue-6));
    }
  }

  .sub {
    color: var(--color-text-3);
  }

  .ua {
    color: var(--color-text-3);
    font-size: 12px;
    word-break: break-all;
  }


  .mono-sm {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
  }

  .verify-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-top: 16px;
  }

  .json-block {
    padding: 12px 16px;
    margin: 0;
    overflow-x: auto;
    color: var(--color-text-1);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
    line-height: 1.7;
    background: var(--color-fill-1);
    border-radius: 6px;
    white-space: pre-wrap;
    word-break: break-all;
  }
</style>
