<template>
  <div class="container">
    <Breadcrumb :items="['menu.orders']" />
    <a-card class="general-card">
      <QueryFilter
        :model="queryForm"
        :items="queryItems"
        @search="reload"
        @reset="resetQuery"
      >
        <template #actions>
          <SavedViews
            module="order"
            :model="queryForm"
            :auto-apply-default="!route.query.orderNo"
            @apply="applySavedView"
          />
        </template>
      </QueryFilter>
      <a-divider style="margin: 4px 0 12px 0" />
      <a-row class="order-toolbar" align="center">
        <a-col flex="auto" class="status-chips-col">
          <div class="status-chips">
            <button
              type="button"
              class="status-chip"
              :class="{ 'is-active': queryForm.status === undefined }"
              @click="selectStatus(undefined)"
            >
              <span>全部</span>
              <b>{{ statusTotal }}</b>
            </button>
            <button
              v-for="item in statusFilters"
              :key="item.value"
              type="button"
              class="status-chip"
              :class="{ 'is-active': queryForm.status === item.value }"
              @click="selectStatus(item.value)"
            >
              <i :style="{ background: item.color }"></i>
              <span>{{ item.label }}</span>
              <b>{{ statusCount(item.value) }}</b>
            </button>
          </div>
        </a-col>
        <a-col flex="none" class="toolbar-right">
          <a-button v-if="perm.has('order.refund')" @click="$router.push('/orders/refunds')">
            <template #icon><icon-file /></template>
            退款申请
          </a-button>
          <a-tooltip content="刷新">
            <div class="action-icon" @click="load"><icon-refresh :size="18" /></div>
          </a-tooltip>
        </a-col>
      </a-row>

      <a-alert v-if="loadError" type="error" class="mb12">
        {{ loadError }}
        <a-button size="mini" type="text" @click="load">重新加载</a-button>
      </a-alert>

      <div v-if="selectedKeys.length" class="batch-bar">
        <span class="batch-count">已选 <b>{{ selectedKeys.length }}</b> 单</span>
        <span v-if="isArchivedView && selectedKeys.length > 20" class="batch-hint">彻底删除单次最多 20 单</span>
        <span v-else-if="!isArchivedView && selectedKeys.length > 30" class="batch-hint">重推 / 转交 / 备注单次最多 30 单</span>
        <span v-if="!isArchivedView && selectedKeys.length > 20" class="batch-hint">彻底删除单次最多 20 单</span>
        <a-space :size="8">
          <template v-if="isArchivedView">
            <a-button v-if="perm.has('order.archive')" size="small" :loading="batchUnarchiving" :disabled="selectedKeys.length > 100" @click="confirmUnarchive">
              批量恢复
            </a-button>
            <a-button
              v-if="perm.has('order.purge') && perm.has('order.view.all')"
              size="small"
              status="danger"
              :disabled="selectedKeys.length > 20"
              @click="openPurgeModal"
            >
              彻底删除
            </a-button>
          </template>
          <template v-else>
            <a-button v-if="perm.has('order.push')" size="small" :loading="batchPushing" :disabled="selectedKeys.length > 30" @click="confirmBatchPush">
              批量重推
            </a-button>
            <a-button v-if="perm.has('follow.assign')" size="small" :disabled="selectedKeys.length > 30" @click="openBatchReassign">
              批量转交
            </a-button>
            <a-button v-if="perm.has('order.note')" size="small" :disabled="selectedKeys.length > 30" @click="openBatchNote">
              批量备注
            </a-button>
            <a-button v-if="perm.has('order.edit')" size="small" :disabled="selectedKeys.length > 30" @click="openBatchStatus">
              批量改状态
            </a-button>
            <a-button v-if="perm.has('order.archive')" size="small" :disabled="selectedKeys.length > 100" @click="openArchiveModal">
              批量归档
            </a-button>
            <a-button
              v-if="perm.has('order.purge') && perm.has('order.view.all')"
              size="small"
              status="danger"
              :disabled="selectedKeys.length > 20"
              @click="openPurgeModal"
            >
              彻底删除
            </a-button>
          </template>
          <a-button size="small" type="text" @click="clearSelection">取消选择</a-button>
        </a-space>
      </div>

      <a-table
        v-if="viewMode === 'detail'"
        v-model:selected-keys="selectedKeys"
        :data="list"
        :loading="loading"
        row-key="id"
        :row-selection="{ type: 'checkbox', showCheckedAll: true, onlyCurrent: true }"
        :pagination="pagination"
        page-position="bl"
        :bordered="false"
        :size="tableSize"
        :stripe="false"
        :scroll="{ x: scrollWidth }"
        @page-change="onPage"
        @page-size-change="onPageSizeChange"
      >
        <template #columns>
          <!-- ========== ① 订单信息 ========== -->
          <a-table-column title="订单信息" :width="290" align="center">
            <template #cell="{ record }">
              <div class="cell-group">
                <div class="cell-row">
                  <span class="cell-label">订单号</span>
                  <span class="cell-mono copyable" @click="copyText(record.order_no, '订单号')">
                    {{ record.order_no }}
                  </span>
                  <a-tag v-if="record.orderSource === 'api'" size="small" color="purple" style="margin-left: 4px">API</a-tag>
                  <a-tooltip v-if="record.reject_reason" :content="record.reject_reason">
                    <a-tag :color="statusColor(record.status)" size="small">{{ record.statusText }}</a-tag>
                  </a-tooltip>
                  <a-tag v-else :color="statusColor(record.status)" size="small">{{ record.statusText }}</a-tag>
                  <a-tooltip v-if="record.archived_at" :content="'归档时间：' + record.archived_at + (record.archive_reason ? '；原因：' + record.archive_reason : '')">
                    <a-tag color="gray" size="small">已归档</a-tag>
                  </a-tooltip>
                </div>
                <div v-if="perm.has('product.upstream_info_view')" class="cell-row">
                  <span class="cell-label">上游单号</span>
                  <span class="cell-mono copyable" @click="copyText(record.channel_order_no, '上游单号')">
                    {{ record.channel_order_no || '--' }}
                  </span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">下单时间</span>
                  <span class="nowrap">{{ record.created_at }}</span>
                </div>
                <div class="cell-row is-source">
                  <span class="cell-label">订单来源</span>
                  <template v-if="record.promoUserName || record.promoChannelName">
                    <span v-if="record.promoUserName" class="src-user">{{ record.promoUserName }}</span>
                    <span v-if="record.promoUserName && record.promoChannelName" class="src-sep">·</span>
                    <span v-if="record.promoChannelName" class="src-channel">{{ record.promoChannelName }}</span>
                  </template>
                  <span v-else-if="record.source" class="src-unmatched" :title="'标识未匹配到渠道：' + record.source">
                    未匹配 {{ record.source }}
                  </span>
                  <span v-else>--</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">下单IP</span>
                  <span class="cell-mono copyable" @click="copyText(record.create_ip, '下单IP')">
                    {{ record.create_ip || '--' }}
                  </span>
                </div>
              </div>
            </template>
          </a-table-column>

          <!-- ========== ② 产品信息 ========== -->
          <a-table-column title="产品信息" :width="330">
            <template #cell="{ record }">
              <div class="cell-group">
                <div class="cell-row">
                  <span class="cell-label">订购产品</span>
                  <a-link @click="openProduct(record)">{{ record.product_title }}</a-link>
                  <span class="cell-mono cell-dim">＃{{ record.product_id }}</span>
                </div>
                <div v-if="record.spec_name" class="cell-row">
                  <span class="cell-label">套餐规格</span>
                  <a-tag size="small" color="purple">{{ record.spec_name }}</a-tag>
                  <a-tooltip v-if="record.spec_desc" :content="record.spec_desc">
                    <span class="note-ellipsis">{{ record.spec_desc }}</span>
                  </a-tooltip>
                </div>
                <div v-if="perm.has('order.commission_view')" class="cell-row">
                  <span class="cell-label">结算规则</span>
                  <span v-if="record.commission" class="price">
                    {{ record.rebateText || '' }}¥{{ moneyText(record.commission) }}
                  </span>
                  <span v-else class="cell-dim">--</span>
                </div>
                <div v-if="perm.has('product.upstream_info_view')" class="cell-row">
                  <span class="cell-label">上游渠道</span>
                  <span v-if="record.channelName">{{ record.channelName }}</span>
                  <span v-else class="cell-dim">本地</span>
                  <span v-if="record.channelProductCode" class="cell-mono cell-dim">（{{ record.channelProductCode }}）</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">产品类型</span>
                  <span v-if="record.operatorText || record.typeText" class="pt-text">
                    {{ record.operatorText ? record.operatorText + '｜' : '' }}{{ record.typeText }}
                  </span>
                  <span v-else class="cell-dim">--</span>
                </div>
                <div v-if="perm.has('product.upstream_info_view')" class="cell-row">
                  <span class="cell-label">渠道备注</span>
                  <a-tooltip v-if="record.channelNote" :content="record.channelNote">
                    <span class="note-ellipsis">{{ record.channelNote }}</span>
                  </a-tooltip>
                  <span v-else class="cell-dim">--</span>
                </div>
                <!--
                  「待传照片」是上游特有能力（如极团），本地主状态表达不了。
                  点标签直接打开重传弹窗，省掉「先开详情再找按钮」两步。
                -->
                <div v-if="needPhoto(record)" class="cell-row">
                  <a-tag color="orange" size="small" class="need-photo-tag" @click="openResendFor(record)">
                    待传照片 · 去补传
                  </a-tag>
                </div>
              </div>
            </template>
          </a-table-column>

          <!-- ========== ③ 客户信息 ========== -->
          <a-table-column title="客户信息" :width="370" align="center">
            <template #cell="{ record }">
              <div class="cell-group">
                <div class="cell-row">
                  <span class="cell-label">用户姓名</span>
                  <span class="copyable" @click="copyText(record.receiver_name, '姓名')">{{ record.receiver_name }}</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">联系电话</span>
                  <span class="cell-mono copyable" @click="copyText(record.receiver_phone, '手机号')">{{ record.receiver_phone }}</span>
                  <!-- 同手机号在当前数据范围内的总下单数（>1 才显示，单条时无需重复提示） -->
                  <span
                    v-if="record.phoneOrderCount > 1"
                    class="rel-badge"
                    :title="`查看该手机号的全部关联订单（共 ${record.phoneOrderCount} 单）`"
                    @click.stop="openRelated(record, 'phone')"
                  >{{ record.phoneOrderCount }} 单</span>
                </div>
                <div v-if="record.customer_id && perm.has('customer.view') && perm.hasWecomCustomer()" class="cell-row">
                  <span class="cell-label">客户档案</span>
                  <a-link class="customer-link" @click.stop="openCustomer(record)">
                    {{ record.customerName || ('#' + record.customer_id) }}
                  </a-link>
                  <a-tag v-if="record.customer_match_status === 'link'" size="small" color="arcoblue">专属链接</a-tag>
                  <a-tag v-else-if="record.customer_match_status === 'auto'" size="small" color="green">手机匹配</a-tag>
                  <a-tag v-else-if="record.customer_match_status === 'manual'" size="small">手工</a-tag>
                  <a-tag v-if="record.customer_phone_mismatch" size="small" color="orange">手机号不一致</a-tag>
                </div>
                <div v-else-if="record.customer_match_status === 'pending' && perm.has('customer.view') && perm.hasWecomCustomer()" class="cell-row">
                  <span class="cell-label">客户档案</span>
                  <span class="cell-sub">待匹配（多个客户共用该手机号）</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">证件号码</span>
                  <!-- 默认打码；点「查看」调 detail?reveal=1 拿明文，会写审计日志 -->
                  <span
                    class="cell-mono"
                    :class="{ copyable: record.idcardRevealed }"
                    @click="record.idcardRevealed && copyText(record.receiverIdcard, '身份证')"
                  >
                    {{ record.receiverIdcard && record.receiverIdcard !== '-' ? record.receiverIdcard : '—' }}
                    <a-link
                      v-if="!isDeviceRecord(record) && record.receiverIdcard && record.receiverIdcard !== '-' && !record.idcardRevealed && perm.has('order.idcard.reveal')"
                      class="idcard-reveal"
                      :loading="revealingId === record.id"
                      @click.stop="revealRowIdcard(record)"
                    >查看</a-link>
                    <span v-if="record.idcardAge" class="cell-sub">({{ record.idcardAge }}岁)</span>
                  </span>
                  <span
                    v-if="record.idcardOrderCount > 1"
                    class="rel-badge"
                    :title="`查看该身份证的全部关联订单（共 ${record.idcardOrderCount} 单）`"
                    @click.stop="openRelated(record, 'idcard')"
                  >{{ record.idcardOrderCount }} 单</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">收货地址</span>
                  <span class="copyable" @click="copyText(record.receiver_province + record.receiver_city + record.receiver_district, '收货地址')">{{ record.receiver_province }}{{ record.receiver_city }}{{ record.receiver_district }}</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">详细地址</span>
                  <span class="copyable" @click="copyText(record.receiver_address, '详细地址')">{{ record.receiver_address }}</span>
                </div>
              </div>
            </template>
          </a-table-column>

          <!-- ========== ④ 生产信息 ========== -->
          <a-table-column title="生产信息" :width="300" align="center">
            <template #cell="{ record }">
              <div class="cell-group">
                <div v-if="!isDeviceRecord(record)" class="cell-row">
                  <span class="cell-label">推送状态</span>
                  <a-tag :color="record.push_status === 1 ? 'arcoblue' : record.push_status === 2 ? 'red' : 'gray'">
                    {{ record.pushText }}<span v-if="record.push_count > 1">×{{ record.push_count }}</span>
                  </a-tag>
                </div>
                <div v-if="!isDeviceRecord(record)" class="cell-row">
                  <span class="cell-label">生产号码</span>
                  <span class="cell-mono copyable" @click="copyText(record.select_number, '生产号码')">{{ record.select_number || '--' }}</span>
                  <a-button
                    v-if="record.select_number"
                    size="mini"
                    class="op-btn op-query"
                    @click="checkOnline(record)"
                  >查询</a-button>
                </div>
                <div class="cell-row">
                  <span class="cell-label">ICCID</span>
                  <span class="cell-mono copyable" @click="copyText(record.iccid, 'ICCID')">{{ record.iccid || '--' }}</span>
                </div>
                <div v-if="isDeviceRecord(record)" class="cell-row">
                  <span class="cell-label">设备号</span>
                  <span class="cell-mono copyable" @click="copyText(record.device_no, '设备号')">{{ record.device_no || '--' }}</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">物流公司</span>
                  <span class="copyable" @click="copyText(record.express_company, '物流公司')">{{ record.express_company || '--' }}</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">物流单号</span>
                  <span class="cell-mono copyable" @click="copyText(record.express_no, '物流单号')">{{ record.express_no || '--' }}</span>
                  <a-tooltip
                    v-if="record.logisticsStatus || record.logisticsSubStatus || record.logisticsStatusText === '订阅失败'"
                    content="点击查看完整物流轨迹"
                  >
                    <a-tag
                      size="small"
                      :color="record.logisticsStatusColor || 'arcoblue'"
                      class="logistics-tag"
                      @click="checkExpress(record)"
                    >{{ record.logisticsStatusText }}</a-tag>
                  </a-tooltip>
                  <a-button
                    v-else-if="record.express_no"
                    size="mini"
                    class="op-btn op-query"
                    @click="checkExpress(record)"
                  >查询</a-button>
                </div>
              </div>
            </template>
          </a-table-column>

          <!-- ========== ④.5 支付信息 ========== -->
          <!-- ========== ⑤ 履约状态 ========== -->
          <a-table-column title="履约状态" :width="290" align="center">
            <template #cell="{ record }">
              <div class="cell-group">
                <div class="cell-row">
                  <span class="cell-label">发货状态</span>
                  <a-tag :color="record.ship_status === 3 ? 'green' : record.ship_status === 2 ? 'arcoblue' : 'gray'">
                    {{ record.shipText || '--' }}
                  </a-tag>
                </div>
                <div v-if="!isDeviceRecord(record)" class="cell-row">
                  <span class="cell-label">激活状态</span>
                  <a-tag :color="record.active_status === 2 ? 'green' : 'gray'">{{ record.activeText || '--' }}</a-tag>
                </div>
                <div v-if="!isDeviceRecord(record)" class="cell-row">
                  <span class="cell-label">激活时间</span>
                  <span class="nowrap">{{ record.activation_time || '--' }}</span>
                </div>
                <div v-if="!isDeviceRecord(record) && perm.has('order.finance_view')" class="cell-row">
                  <span class="cell-label">充值状态</span>
                  <span>
                    <a-tag :color="record.charge_status === 2 ? 'green' : 'gray'">{{ record.chargeText || '--' }}</a-tag>
                    <span v-if="perm.has('order.finance_view') && record.charge_status === 2 && record.recharge_amount" class="price">
                      ¥{{ moneyText(record.recharge_amount) }}
                    </span>
                  </span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">发货时间</span>
                  <span class="nowrap">{{ record.completed_at || '--' }}</span>
                </div>
              </div>
            </template>
          </a-table-column>

          <a-table-column v-if="perm.has('order.finance_view')" title="支付信息" :width="240" align="center">
            <template #cell="{ record }">
              <div class="cell-group">
                <div class="cell-row">
                  <span class="cell-label">支付状态</span>
                  <a-tag :color="record.pay_status === 1 ? 'green' : record.pay_status === 2 ? 'orange' : record.pay_status === 3 ? 'red' : 'gray'">
                    {{ record.payText || '待支付' }}
                  </a-tag>
                </div>
                <template v-if="perm.has('order.finance_view')">
                <div class="cell-row">
                  <span class="cell-label">支付金额</span>
                  <span class="nowrap price">¥{{ moneyText(record.pay_amount) }}</span>
                  <a-button
                    v-if="record.pay_status === 1 && Number(record.pay_amount) > 0 && perm.has('order.refund')"
                    size="mini"
                    class="op-btn op-danger-btn refund-btn"
                    @click="openRefund(record)"
                  >退款</a-button>
                </div>
                <div class="cell-row">
                  <span class="cell-label">支付方式</span>
                  <span>{{ record.payMethodText || '--' }}</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">支付单号</span>
                  <span v-if="record.pay_transaction_id" class="cell-mono copyable nowrap" @click="copyText(record.pay_transaction_id, '支付单号')">
                    {{ record.pay_transaction_id }}
                  </span>
                  <span v-else>--</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">支付时间</span>
                  <span class="nowrap">{{ record.pay_time || '--' }}</span>
                </div>
                </template>
              </div>
            </template>
          </a-table-column>

          <!-- ========== ⑥ 备注信息 ========== -->
          <a-table-column title="备注信息" :width="240" align="center">
            <template #cell="{ record }">
              <div class="cell-group">
                <div class="cell-row is-note">
                  <span class="cell-label">内部备注</span>
                  <a-tooltip v-if="record.admin_note" :content="record.admin_note">
                    <span class="note-ellipsis">{{ record.admin_note }}</span>
                  </a-tooltip>
                  <span v-else>--</span>
                </div>
                <div class="cell-row is-note">
                  <span class="cell-label">异常原因</span>
                  <a-tooltip v-if="record.reject_reason" :content="record.reject_reason">
                    <span class="cell-reject note-ellipsis">{{ record.reject_reason }}</span>
                  </a-tooltip>
                  <span v-else>--</span>
                </div>
                <div v-if="perm.has('order.finance_view')" class="cell-row is-note">
                  <span class="cell-label">财务原因</span>
                  <a-tooltip v-if="record.financial_reason" :content="record.financial_reason">
                    <span class="note-ellipsis">{{ record.financial_reason }}</span>
                  </a-tooltip>
                  <span v-else>--</span>
                </div>
              </div>
            </template>
          </a-table-column>

          <!-- ========== 操作（2 字按钮，横向紧凑） ========== -->
          <a-table-column title="操作" :width="110" fixed="right" align="center">
            <template #cell="{ record }">
              <div class="op-actions">
                <a-button size="mini" class="op-btn op-green" @click="openDetail(record)">详情</a-button>
                <a-button v-if="perm.has('order.edit')" size="mini" class="op-btn" @click="openEdit(record)">编辑</a-button>
                <a-button v-if="isDeviceRecord(record) && perm.has('order.express')" size="mini" class="op-btn op-orange" @click="openExpress(record)">发货</a-button>
                <a-button v-else-if="perm.has('order.push') && !isDeviceRecord(record)" size="mini" class="op-btn op-orange" @click="openRepush(record)">重提</a-button>
                <a-button v-if="perm.has('order.note')" size="mini" class="op-btn op-gray" @click="openNote(record)">备注</a-button>
              </div>
            </template>
          </a-table-column>
        </template>
        <template #pagination-left>
          <div class="view-switch pager-view-switch" role="group" aria-label="列表视图模式">
            <button
              type="button"
              class="vs-btn"
              :class="{ 'is-active': isCompactView }"
              @click="onViewModeChange('compact')"
            >常规</button>
            <button
              type="button"
              class="vs-btn"
              :class="{ 'is-active': isDetailView }"
              @click="onViewModeChange('detail')"
            >详细</button>
          </div>
        </template>
      </a-table>
      <!-- 常规模式：一行一个字段（与上方详细模式二选一，v-else 必须紧邻） -->
      <a-table
        v-else
        class="compact-table"
        v-model:selected-keys="selectedKeys"
        :data="list"
        :loading="loading"
        row-key="id"
        :row-selection="{ type: 'checkbox', showCheckedAll: true, onlyCurrent: true, width: 56 }"
        :pagination="pagination"
        page-position="bl"
        :bordered="false"
        size="small"
        :stripe="false"
        @page-change="onPage"
        @page-size-change="onPageSizeChange"
      >
        <template #columns>
          <a-table-column title="订单号" :width="122">
            <template #cell="{ record }">
              <div class="c-cell">
                <span class="cell-mono copyable nowrap" @click="copyText(record.order_no, '订单号')">{{ record.order_no }}</span>
                <a-tag v-if="record.orderSource === 'api'" size="small" color="purple" style="margin-left: 4px">API</a-tag>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="主状态" :width="110">
            <template #cell="{ record }">
              <div class="c-cell">
                <a-tooltip v-if="record.reject_reason" :content="record.reject_reason">
                <a-tag :color="statusColor(record.status)" size="small">{{ record.statusText }}</a-tag>
                </a-tooltip>
                <a-tag v-else :color="statusColor(record.status)" size="small">{{ record.statusText }}</a-tag>
                <a-tooltip v-if="record.archived_at" :content="'归档时间：' + record.archived_at + (record.archive_reason ? '；原因：' + record.archive_reason : '')">
                <a-tag color="gray" size="small">已归档</a-tag>
                </a-tooltip>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="下单时间" :width="180">
            <template #cell="{ record }">
              <div class="c-cell">
                <span class="nowrap">{{ record.created_at }}</span>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="客户姓名" :width="120">
            <template #cell="{ record }">
              <div class="c-cell">
                <span class="copyable nowrap" @click="copyText(record.receiver_name, '姓名')">{{ record.receiver_name }}</span>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="手机号" :width="160">
            <template #cell="{ record }">
              <div class="c-cell">
                <span class="cell-mono copyable nowrap" @click="copyText(record.receiver_phone, '手机号')">{{ record.receiver_phone }}</span>
                <span v-if="record.phoneOrderCount > 1" class="rel-badge" :title="`查看该手机号的全部关联订单（共 ${record.phoneOrderCount} 单）`" @click.stop="openRelated(record, 'phone')">{{ record.phoneOrderCount }} 单</span>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="证件号" :width="290">
            <template #cell="{ record }">
              <div class="c-cell">
                <span class="cell-mono" :class="{ copyable: record.idcardRevealed }" @click="record.idcardRevealed && copyText(record.receiverIdcard, '身份证')">
                {{ record.receiverIdcard && record.receiverIdcard !== '-' ? record.receiverIdcard : '—' }}
                <a-link v-if="!isDeviceRecord(record) && record.receiverIdcard && record.receiverIdcard !== '-' && !record.idcardRevealed && perm.has('order.idcard.reveal')" class="idcard-reveal" :loading="revealingId === record.id" @click.stop="revealRowIdcard(record)">查看</a-link>
                <span v-if="record.idcardAge" class="cell-sub">({{ record.idcardAge }}岁)</span>
                </span>
                <span v-if="record.idcardOrderCount > 1" class="rel-badge" :title="`查看该身份证的全部关联订单（共 ${record.idcardOrderCount} 单）`" @click.stop="openRelated(record, 'idcard')">{{ record.idcardOrderCount }} 单</span>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="收货地址" :width="300">
            <template #cell="{ record }">
              <div class="c-cell">
                <a-tooltip :content="record.receiver_province + record.receiver_city + record.receiver_district + record.receiver_address">
                <span class="copyable addr-ellipsis" @click="copyText(record.receiver_province + record.receiver_city + record.receiver_district + record.receiver_address, '收货地址')">{{ record.receiver_province }}{{ record.receiver_city }}{{ record.receiver_district }} {{ record.receiver_address }}</span>
                </a-tooltip>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="产品" :width="260">
            <template #cell="{ record }">
              <div class="c-cell">
                <a-link @click="openProduct(record)">{{ record.product_title }}</a-link>
                <span class="cell-mono cell-dim">＃{{ record.product_id }}</span>
                <div v-if="record.spec_name" class="cell-sub">
                  规格：{{ record.spec_name }}<template v-if="record.spec_desc"> · {{ record.spec_desc }}</template>
                </div>
              </div>
            </template>
          </a-table-column>

          <a-table-column v-if="perm.has('order.commission_view')" title="佣金" :width="110">
            <template #cell="{ record }">
              <div class="c-cell">
                <span v-if="record.commission" class="price nowrap">{{ record.rebateText || '' }}¥{{ moneyText(record.commission) }}</span>
                <span v-else class="cell-dim">--</span>
              </div>
            </template>
          </a-table-column>

          <a-table-column v-if="perm.has('product.upstream_info_view')" title="上游渠道" :width="240">
            <template #cell="{ record }">
              <div class="c-cell">
                <span v-if="record.channelName">{{ record.channelName }}</span>
                <span v-else class="cell-dim">本地</span>
                <span v-if="record.channelProductCode" class="cell-mono cell-dim">（{{ record.channelProductCode }}）</span>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="订单来源" :width="180">
            <template #cell="{ record }">
              <div class="c-cell">
                <template v-if="record.promoUserName || record.promoChannelName">
                <span v-if="record.promoUserName" class="src-user">{{ record.promoUserName }}</span>
                <span v-if="record.promoUserName && record.promoChannelName" class="src-sep">·</span>
                <span v-if="record.promoChannelName" class="src-channel">{{ record.promoChannelName }}</span>
                </template>
                <span v-else-if="record.source" class="src-unmatched" :title="'标识未匹配到渠道：' + record.source">未匹配</span>
                <span v-else class="cell-dim">--</span>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="推送状态" :width="110">
            <template #cell="{ record }">
              <div class="c-cell">
                <a-tag v-if="!isDeviceRecord(record)" :color="record.push_status === 1 ? 'arcoblue' : record.push_status === 2 ? 'red' : 'gray'">
                {{ record.pushText }}<span v-if="record.push_count > 1">×{{ record.push_count }}</span>
                </a-tag>
                <span v-else class="cell-dim">--</span>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="生产号码" :width="160">
            <template #cell="{ record }">
              <div class="c-cell">
                <template v-if="!isDeviceRecord(record)">
                <span class="cell-mono copyable nowrap" @click="copyText(record.select_number, '生产号码')">{{ record.select_number || '--' }}</span>
                <a-button v-if="record.select_number" size="mini" class="op-btn op-query" @click="checkOnline(record)">查询</a-button>
                </template>
                <span v-else class="cell-dim">--</span>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="ICCID" :width="210">
            <template #cell="{ record }">
              <div class="c-cell">
                <span class="cell-mono copyable nowrap" @click="copyText(record.iccid, 'ICCID')">{{ record.iccid || '--' }}</span>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="物流单号" :width="190">
            <template #cell="{ record }">
              <div class="c-cell">
                <span class="cell-mono copyable nowrap" @click="copyText(record.express_no, '物流单号')">{{ record.express_no || '--' }}</span>
                <a-tooltip v-if="record.logisticsStatus || record.logisticsSubStatus || record.logisticsStatusText === '订阅失败'" content="点击查看完整物流轨迹">
                <a-tag size="small" :color="record.logisticsStatusColor || 'arcoblue'" class="logistics-tag" @click="checkExpress(record)">{{ record.logisticsStatusText }}</a-tag>
                </a-tooltip>
                <a-button v-else-if="record.express_no" size="mini" class="op-btn op-query" @click="checkExpress(record)">查询</a-button>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="发货状态" :width="100">
            <template #cell="{ record }">
              <div class="c-cell">
                <a-tag :color="record.ship_status === 3 ? 'green' : record.ship_status === 2 ? 'arcoblue' : 'gray'">{{ record.shipText || '--' }}</a-tag>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="激活状态" :width="100">
            <template #cell="{ record }">
              <div class="c-cell">
                <a-tag v-if="!isDeviceRecord(record)" :color="record.active_status === 2 ? 'green' : 'gray'">{{ record.activeText || '--' }}</a-tag>
                <span v-else class="cell-dim">--</span>
              </div>
            </template>
          </a-table-column>

          <a-table-column v-if="perm.has('order.finance_view')" title="支付状态" :width="100">
            <template #cell="{ record }">
              <div class="c-cell">
                <a-tag :color="record.pay_status === 1 ? 'green' : record.pay_status === 2 ? 'orange' : record.pay_status === 3 ? 'red' : 'gray'">{{ record.payText || '待支付' }}</a-tag>
              </div>
            </template>
          </a-table-column>

          <a-table-column v-if="perm.has('order.finance_view')" title="支付金额" :width="120">
            <template #cell="{ record }">
              <div class="c-cell">
                <span class="nowrap price">¥{{ moneyText(record.pay_amount) }}</span>
                <a-button v-if="record.pay_status === 1 && Number(record.pay_amount) > 0 && perm.has('order.refund')" size="mini" class="op-btn op-danger-btn refund-btn" @click="openRefund(record)">退款</a-button>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="操作" :width="230" align="center">
            <template #cell="{ record }">
              <div class="op-actions c-actions c-actions-tight">
                              <a-button size="mini" class="op-btn op-green" @click="openDetail(record)">详情</a-button>
                              <a-button v-if="perm.has('order.edit')" size="mini" class="op-btn" @click="openEdit(record)">编辑</a-button>
                              <a-button v-if="isDeviceRecord(record) && perm.has('order.express')" size="mini" class="op-btn op-orange" @click="openExpress(record)">发货</a-button>
                              <a-button v-else-if="perm.has('order.push') && !isDeviceRecord(record)" size="mini" class="op-btn op-orange" @click="openRepush(record)">重提</a-button>
                              <a-button v-if="perm.has('order.note')" size="mini" class="op-btn op-gray" @click="openNote(record)">备注</a-button>
                            </div>
            </template>
          </a-table-column>
        </template>
        <template #pagination-left>
          <div class="view-switch pager-view-switch" role="group" aria-label="列表视图模式">
            <button
              type="button"
              class="vs-btn"
              :class="{ 'is-active': isCompactView }"
              @click="onViewModeChange('compact')"
            >常规</button>
            <button
              type="button"
              class="vs-btn"
              :class="{ 'is-active': isDetailView }"
              @click="onViewModeChange('detail')"
            >详细</button>
          </div>
        </template>
      </a-table>
    </a-card>

    <!-- 产品详情弹窗（只读；与产品管理页共用同一组件） -->
    <ProductDetail v-model:visible="productVisible" :product="productDetail" :loading="productLoading" />

    <!-- 订单详情抽屉：全系统共用同一个组件（订单管理 / 订单跟进） -->
    <OrderDetailDrawer
      ref="detailDrawerRef"
      v-model:visible="detailVisible"
      :order-id="currentId"
      :operable="true"
      @loaded="onDetailLoaded"
      @action="onDetailAction"
    />

    <!-- 推送详情弹窗：请求参数与上游响应原文（只读，排障用） -->
    <a-modal v-model:visible="pushDetailVisible" :width="860" :footer="false">
      <template #title>推送详情</template>
      <template v-if="pushDetail">
        <div class="push-meta">
          <a-tag size="small" color="arcoblue">第 {{ pushDetail.push_no }} 次</a-tag>
          <span class="mono">{{ pushDetail.api_order_id }}</span>
          <a-tag size="small" :color="pushDetail.status === 1 ? 'green' : pushDetail.status === 2 ? 'red' : 'gray'">
            {{ pushDetail.status === 1 ? '成功' : pushDetail.status === 2 ? '失败' : '待推' }}
          </a-tag>
          <span class="cell-sub">{{ pushDetail.pushed_at || '—' }}</span>
        </div>
        <a-alert v-if="pushDetail.error_msg" type="error" class="mb12">{{ pushDetail.error_msg }}</a-alert>
        <div class="push-section-title">请求参数（身份证已打码）</div>
        <pre class="push-code">{{ prettyJson(pushDetail.payload) }}</pre>
        <div class="push-section-title">上游响应</div>
        <pre class="push-code">{{ prettyJson(pushDetail.response) }}</pre>
        <a-empty v-if="!pushDetail.payload && !pushDetail.response" description="该次推送没有留存的请求/响应" />
      </template>
    </a-modal>

    <!-- 手动查单：先展示上游数据与本系统差异，确认后才落库 -->
    <a-modal v-model:visible="queryVisible" :width="780" :footer="false">
      <template #title>上游查单结果</template>
      <a-spin :loading="queryLoading" style="width: 100%">
        <template v-if="queryResult">
          <div class="push-meta">
            <a-tag size="small" color="arcoblue">第 {{ queryResult.push_no }} 次推送</a-tag>
            <span class="mono">{{ queryResult.api_order_id }}</span>
            <span class="cell-sub">查询单号 {{ queryResult.query_target }}</span>
            <span class="cell-sub">{{ queryResult.queried_at }}</span>
          </div>
          <a-alert v-if="queryResult.changed_count === 0" type="success" class="mb12">
            上游数据与本系统一致，无需更新
          </a-alert>
          <a-alert v-else type="warning" class="mb12">
            检测到 {{ queryResult.changed_count }} 项差异，确认后才会写入本系统
          </a-alert>
          <a-collapse
            v-if="queryResult.raw_request || queryResult.raw_response"
            class="query-raw"
            :bordered="false"
          >
            <a-collapse-item key="raw" header="上游原始报文">
              <div class="query-raw-block">
                <div class="query-raw-head">
                  <span>请求（已脱敏）</span>
                  <a-button size="mini" type="text" @click="copyText(prettyJson(queryResult.raw_request), '上游请求')">
                    复制
                  </a-button>
                </div>
                <pre class="query-raw-pre">{{ prettyJson(queryResult.raw_request) }}</pre>
              </div>
              <div class="query-raw-block">
                <div class="query-raw-head">
                  <span>响应（最多保留 16KB）</span>
                  <a-button size="mini" type="text" @click="copyText(prettyJson(queryResult.raw_response), '上游响应')">
                    复制
                  </a-button>
                </div>
                <pre class="query-raw-pre">{{ prettyJson(queryResult.raw_response) }}</pre>
              </div>
            </a-collapse-item>
          </a-collapse>
          <a-table
            row-key="key"
            :data="queryResult.fields"
            :pagination="false"
            size="small"
            :bordered="false"
          >
            <template #columns>
              <a-table-column title="字段" :width="120">
                <template #cell="{ record }">{{ record.label }}</template>
              </a-table-column>
              <a-table-column title="本系统">
                <template #cell="{ record }">
                  <span class="query-value">{{ record.local }}</span>
                </template>
              </a-table-column>
              <a-table-column title="上游">
                <template #cell="{ record }">
                  <span class="query-value" :class="{ 'query-changed': record.changed }">
                    {{ record.upstream }}
                  </span>
                </template>
              </a-table-column>
              <a-table-column title="变化" :width="80" align="center">
                <template #cell="{ record }">
                  <a-tag v-if="record.changed" size="small" color="orange">有变化</a-tag>
                  <span v-else class="cell-sub">一致</span>
                </template>
              </a-table-column>
            </template>
          </a-table>
          <div class="query-actions">
            <a-button @click="queryVisible = false">取消</a-button>
            <a-button
              v-if="perm.has('order.push')"
              type="primary"
              :loading="querySaving"
              :disabled="queryResult.changed_count === 0"
              @click="confirmQuery"
            >
              确认更新本系统
            </a-button>
          </div>
        </template>
        <a-empty v-else-if="!queryLoading" description="暂无查单结果" />
      </a-spin>
    </a-modal>

    <!-- 关联订单弹窗（同手机号 / 同身份证） -->
    <a-modal v-model:visible="relatedVisible" :width="1120" :footer="false">
      <template #title>关联订单</template>
      <div class="rel-head">
        <a-tag :color="relatedType === 'phone' ? 'arcoblue' : 'orange'" size="small">
          {{ relatedType === 'phone' ? '同手机号' : '同身份证' }}
        </a-tag>
        <span class="rel-value">{{ relatedValue || '—' }}</span>
        <span class="rel-total">共 {{ relatedTotal }} 单</span>
        <span v-if="relatedTotal > relatedList.length" class="rel-more">
          仅显示最近 {{ relatedList.length }} 单
        </span>
        <span v-else-if="relatedList.some((r) => r.isCurrent)" class="rel-more">
          当前订单已高亮
        </span>
      </div>
      <a-table
        :data="relatedList"
        :loading="relatedLoading"
        :pagination="false"
        :bordered="false"
        size="small"
        row-key="id"
        :row-class="relatedRowClass"
        :scroll="{ x: '100%' }"
      >
        <template #columns>
          <a-table-column title="订单号" :width="150">
            <template #cell="{ record }">
              <span class="cell-mono">{{ record.order_no }}</span>
            </template>
          </a-table-column>
          <a-table-column title="产品" :width="180" :ellipsis="true" :tooltip="true">
            <template #cell="{ record }">{{ record.productTitle || '—' }}</template>
          </a-table-column>
          <a-table-column title="姓名" :width="70">
            <template #cell="{ record }">{{ record.receiver_name || '—' }}</template>
          </a-table-column>
          <a-table-column title="主状态" :width="80">
            <template #cell="{ record }">{{ record.statusText || '—' }}</template>
          </a-table-column>
          <a-table-column title="发货状态" :width="92">
            <template #cell="{ record }">{{ record.shipText || '—' }}</template>
          </a-table-column>
          <a-table-column title="激活状态" :width="92">
            <template #cell="{ record }">{{ record.activeText || '—' }}</template>
          </a-table-column>
          <a-table-column v-if="perm.has('order.commission_view')" title="佣金" :width="70">
            <template #cell="{ record }">
              <span v-if="record.commission !== null && record.commission !== undefined && record.commission !== ''" class="price nowrap">
                ¥{{ moneyText(record.commission) }}
              </span>
              <span v-else>—</span>
            </template>
          </a-table-column>
          <a-table-column title="来源" :width="130" :ellipsis="true" :tooltip="true">
            <template #cell="{ record }">
              {{ [record.promo_user_name, record.promo_channel_name].filter(Boolean).join(' · ') || '—' }}
            </template>
          </a-table-column>
          <a-table-column title="下单时间" :width="160">
            <template #cell="{ record }"><span class="nowrap">{{ record.created_at }}</span></template>
          </a-table-column>
        </template>
      </a-table>
    </a-modal>

    <!-- 编辑订单弹窗（Tab 分组，全字段） -->
    <a-modal
      v-model:visible="editVisible"
      width="860px"
      :title="`编辑订单 ${editForm.order_no || ''}`"
      :mask-closable="false"
      :esc-to-close="false"
      class="order-edit-modal"
    >
      <div class="edit-modal-body">
        <a-tabs v-model:active-key="editTab" type="line" class="edit-tabs">
          <!-- 订单与发货 -->
          <a-tab-pane key="main" title="订单与发货">
            <a-divider orientation="left">订单状态</a-divider>
            <a-form :model="editForm" layout="vertical">
              <a-row :gutter="16">
                <a-col :span="12">
                  <a-form-item label="主状态">
                    <a-select v-model="editForm.status" allow-clear>
                      <a-option :value="1">待处理</a-option>
                      <a-option :value="2">已提交</a-option>
                      <a-option :value="3">已完成</a-option>
                      <a-option :value="4">订单失败</a-option>
                      <a-option :value="5">异常</a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
                <a-col v-if="perm.has('order.finance_view')" :span="12">
                  <a-form-item label="财务状态">
                    <a-select v-model="editForm.financial_status" allow-clear>
                      <a-option :value="1">待结算</a-option>
                      <a-option :value="2">已结算</a-option>
                      <a-option :value="3">数据修正</a-option>
                      <a-option :value="4">拒绝结算</a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
              </a-row>

              <a-row :gutter="16">
                <a-col v-if="perm.has('order.commission_view')" :span="8">
                  <a-form-item label="佣金（元）">
                    <a-input-number
                      v-model="editForm.commission"
                      :precision="2"
                      :min="0"
                      :disabled="!perm.has('order.commission')"
                      style="width: 100%"
                    />
                  </a-form-item>
                </a-col>
                <a-col v-if="!editForm.isDeviceOrder && perm.has('order.finance_view')" :span="8">
                  <a-form-item label="首充金额（元）">
                    <a-input-number v-model="editForm.recharge_amount" :precision="2" :min="0" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="editForm.isDeviceOrder ? 16 : 8">
                  <a-form-item label="销售渠道">
                    <a-select v-model="editForm.promo_channel_id" placeholder="选择销售渠道" allow-clear>
                      <a-option v-for="sc in salesOptions" :key="sc.value" :value="sc.value">{{ sc.label }}</a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
              </a-row>

              <a-form-item label="推广来源标识" extra="店铺链接 /c/ 段的原始值，用于排查归因">
                <a-input v-model="editForm.source" placeholder="如 xhs001，可为空" allow-clear />
              </a-form-item>

              <a-form-item label="异常原因">
                <a-input v-model="editForm.reject_reason" :max-length="255" placeholder="上游驳回/失败/异常原因" />
              </a-form-item>
              <a-form-item label="内部备注">
                <a-textarea
                  v-model="editForm.admin_note"
                  :auto-size="{ minRows: 3, maxRows: 5 }"
                  :disabled="!perm.has('order.note')"
                  placeholder="仅后台可见"
                />
              </a-form-item>
            </a-form>
            <a-divider orientation="left">发货信息</a-divider>
            <a-form :model="editForm" layout="vertical">
              <a-form-item v-if="!editForm.isDeviceOrder" label="生产号码">
                <a-input v-model="editForm.select_number" placeholder="生产号码 / 选号，留空表示不选号" />
              </a-form-item>

              <a-form-item label="ICCID">
                <a-input v-model="editForm.iccid" />
              </a-form-item>

              <a-form-item v-if="editForm.isDeviceOrder" label="设备号">
                <a-input v-model="editForm.device_no" placeholder="设备号 / SN" />
              </a-form-item>

              <a-row :gutter="16">
                <a-col :span="8">
                  <a-form-item label="发货状态">
                    <a-select v-model="editForm.ship_status" :disabled="!perm.has('order.express')" allow-clear>
                      <a-option :value="1">未发货</a-option>
                      <a-option :value="2">已发货</a-option>
                      <a-option :value="3">已签收</a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="物流公司">
                    <a-input v-model="editForm.express_company" :disabled="!perm.has('order.express')" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="物流单号">
                    <a-input v-model="editForm.express_no" :disabled="!perm.has('order.express')" />
                  </a-form-item>
                </a-col>
              </a-row>

              <a-row v-if="!editForm.isDeviceOrder" :gutter="16">
                <a-col :span="12">
                  <a-form-item label="激活状态">
                    <a-select v-model="editForm.active_status" allow-clear>
                      <a-option :value="1">未激活</a-option>
                      <a-option :value="2">已激活</a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
                <a-col :span="12">
                  <a-form-item label="充值状态">
                    <a-select v-model="editForm.charge_status" allow-clear>
                      <a-option :value="1">未充值</a-option>
                      <a-option :value="2">已充值</a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
              </a-row>

              <a-alert type="info">
                <template v-if="editForm.isDeviceOrder">
                  设备订单发货状态改为「已发货」会记录首次发货时间，并自动推进为「已完成」。
                </template>
                <template v-else>
                  发货状态改为「已发货」会记录首次发货时间；发货 + 激活同时完成时，主状态自动推进为「已完成」。
                </template>
              </a-alert>
            </a-form>
          </a-tab-pane>

          <!-- 客户信息 -->
          <a-tab-pane key="customer" title="客户信息">
            <a-form :model="editForm" layout="vertical">
              <a-row :gutter="16">
                <a-col :span="editForm.isDeviceOrder ? 12 : 8">
                  <a-form-item label="收件人姓名">
                    <a-input v-model="editForm.receiver_name" :max-length="50" />
                  </a-form-item>
                </a-col>
                <a-col :span="editForm.isDeviceOrder ? 12 : 8">
                  <a-form-item label="手机号">
                    <a-input v-model="editForm.receiver_phone" maxlength="11" />
                  </a-form-item>
                </a-col>
                <a-col v-if="!editForm.isDeviceOrder" :span="8">
                  <a-form-item label="身份证号（留空不改）">
                    <a-input v-model="editForm.receiver_idcard" maxlength="18" placeholder="18 位" />
                  </a-form-item>
                </a-col>
              </a-row>

              <a-row :gutter="16">
                <a-col :span="15">
                  <a-form-item label="省 / 市 / 区">
                    <a-cascader
                      v-model="editRegionPath"
                      :options="regionOptions"
                      path-mode
                      allow-clear
                      allow-search
                      placeholder="选择省 / 市 / 区"
                      style="width: 100%"
                      @change="onEditRegionChange"
                    />
                  </a-form-item>
                </a-col>
                <a-col :span="9">
                  <a-form-item label="国标编码">
                    <div class="region-code-box">
                      <span>省 {{ editForm.receiver_province_code || '—' }}</span>
                      <span>市 {{ editForm.receiver_city_code || '—' }}</span>
                      <span>区 {{ editForm.receiver_district_code || '—' }}</span>
                    </div>
                  </a-form-item>
                </a-col>
              </a-row>

              <a-form-item label="详细地址">
                <a-input v-model="editForm.receiver_address" :max-length="255" />
              </a-form-item>
            </a-form>
          </a-tab-pane>


        </a-tabs>
      </div>
      <template #footer>
        <a-space>
          <a-button @click="editVisible = false">取消</a-button>
          <a-button type="primary" :loading="editSaving" @click="submitEdit">保存</a-button>
        </a-space>
      </template>
    </a-modal>

    <!-- 重提弹窗：可切换产品 + 修改收件信息 -->
    <a-modal
      v-model:visible="repushVisible"
      title="重新提交上游"
      :width="680"
      :mask-closable="false"
      :esc-to-close="false"
      :body-style="{ maxHeight: 'calc(100vh - 210px)', overflowY: 'auto' }"
    >
      <a-alert class="mb12">
        修改的收件信息会先保存到本系统，再重新提交上游；身份证留空表示不修改。
        重提会生成新的上游单号（原单号作废）。
      </a-alert>
      <a-form :model="repushForm" layout="vertical">
        <a-form-item label="订单号">
          <a-input :model-value="repushForm.order_no" disabled />
        </a-form-item>
        <a-form-item label="提交产品">
          <a-select
            v-model="repushForm.productId"
            :options="allProducts"
            :disabled="!perm.has('order.edit')"
            placeholder="选择要提交的上游产品"
            allow-search
            @change="onRepushProductChange"
          />
        </a-form-item>
        <div class="repush-hint">当前产品：{{ repushForm.currentTitle }}</div>

        <a-form-item v-if="repushSpecs.length" label="套餐规格" required>
          <a-select
            v-model="repushForm.specId"
            :options="repushSpecOptions"
            :disabled="!perm.has('order.edit')"
            placeholder="请选择套餐规格"
            allow-search
          />
        </a-form-item>

        <template v-if="repushPhotoSlots.length">
          <a-divider orientation="left">材料照片</a-divider>
          <a-alert class="mb12" type="info" :closable="false">
            该产品需要以下材料；已有照片可直接沿用，缺失项需在此上传后才能重提。
          </a-alert>
          <div class="photo-edit-list">
            <div v-for="slot in repushPhotoSlots" :key="slot.key" class="photo-edit-row">
              <div class="photo-edit-info">
                <div class="photo-edit-title">
                  {{ slot.label }}<span class="photo-req">*</span>
                </div>
                <div class="cell-sub">{{ slot.hint }}</div>
              </div>
              <div class="photo-edit-op">
                <a-image
                  v-if="slot.file"
                  :src="slot.file"
                  width="72"
                  height="54"
                  fit="cover"
                  :preview="true"
                />
                <div v-else class="photo-edit-empty">未上传</div>
                <a-upload
                  v-if="perm.has('order.resend_photo')"
                  :custom-request="makeRepushPhotoUploader(slot.key)"
                  :show-file-list="false"
                  accept="image/*"
                >
                  <template #upload-button>
                    <a-space :size="4">
                      <a-button size="small">
                        <template #icon><icon-upload /></template>
                        {{ slot.file ? '替换' : '上传' }}
                      </a-button>
                      <a-tag v-if="repushPhotoTokens[slot.key]" color="green">已选</a-tag>
                    </a-space>
                  </template>
                </a-upload>
              </div>
            </div>
          </div>
        </template>

        <template v-if="perm.has('order.edit')">
        <a-divider orientation="left">收件信息</a-divider>
        <a-row :gutter="16">
          <a-col :span="8">
            <a-form-item label="收件人姓名">
              <a-input v-model="repushForm.receiver_name" :max-length="50" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item label="手机号">
              <a-input v-model="repushForm.receiver_phone" maxlength="11" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item label="身份证号（留空不改）">
              <a-input
                v-model="repushForm.receiver_idcard"
                maxlength="18"
                :placeholder="`留空不改（当前 ${repushForm.maskedIdcard || '—'}）`"
              />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item label="省 / 市 / 区">
          <a-cascader
            v-model="repushRegionPath"
            :options="regionOptions"
            path-mode
            allow-clear
            allow-search
            placeholder="选择省 / 市 / 区"
            style="width: 100%"
            @change="onRepushRegionChange"
          />
        </a-form-item>
        <a-form-item label="详细地址">
          <a-input v-model="repushForm.receiver_address" :max-length="255" />
        </a-form-item>
        </template>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="repushVisible = false">取消</a-button>
          <a-button type="primary" :loading="repushSaving" @click="submitRepush">确认重提</a-button>
        </a-space>
      </template>
    </a-modal>

    <!-- 备注弹窗 -->
    <a-modal v-model:visible="noteVisible" title="订单备注" :mask-closable="false">
      <a-form :model="noteForm" layout="vertical">
        <a-form-item label="订单号">
          <a-input :model-value="noteForm.order_no" disabled />
        </a-form-item>
        <a-form-item label="备注内容">
          <a-textarea
            v-model="noteForm.note"
            :auto-size="{ minRows: 4, maxRows: 8 }"
            placeholder="仅内部可见，如：客户已确认地址、需加急处理等"
            :max-length="2000"
            show-word-limit
          />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="noteVisible = false">取消</a-button>
          <a-button type="primary" :loading="noteSaving" @click="submitNote">保存备注</a-button>
        </a-space>
      </template>
    </a-modal>

    <!-- 退款弹窗 -->
    <a-modal
      v-model:visible="refundVisible"
      title="订单退款"
      :mask-closable="false"
      @before-ok="submitRefund"
    >
      <a-alert class="mb16">
        退款将按订单实付金额<strong>全额退回原支付方式</strong>（API 余额订单退回开放 API 应用余额）；同一订单只能退款一次，退款后支付状态变为「已退款」。
      </a-alert>
      <a-form :model="refundForm" layout="vertical">
        <a-form-item label="订单号">
          <a-input :model-value="refundForm.order_no" disabled />
        </a-form-item>
        <a-form-item label="退款金额">
          <a-input :model-value="`¥${Number(refundForm.paid).toFixed(2)}（全额）`" disabled />
        </a-form-item>
        <a-form-item label="退款原因" field="reason">
          <a-input v-model="refundForm.reason" :max-length="100" placeholder="如：客户取消办理" />
        </a-form-item>
      </a-form>
    </a-modal>

    <!-- 批量备注 -->
    <a-modal
      v-model:visible="batchNoteVisible"
      title="批量备注"
      :mask-closable="false"
      :ok-loading="batchNoteSaving"
      @before-ok="submitBatchNote"
    >
      <a-alert class="mb12">
        将为选中的 {{ selectedKeys.length }} 个订单<strong>追加</strong>内部备注，不覆盖已有备注。
      </a-alert>
      <a-textarea
        v-model="batchNoteText"
        :auto-size="{ minRows: 4, maxRows: 8 }"
        :max-length="500"
        show-word-limit
        placeholder="如：客户要求周末联系，请勿上午致电"
      />
    </a-modal>

    <!-- 批量转交跟进 -->
    <a-modal
      v-model:visible="batchReassignVisible"
      title="批量转交跟进"
      :mask-closable="false"
      :ok-loading="batchReassignSaving"
      @before-ok="submitBatchReassign"
    >
      <a-alert class="mb12" type="info">
        只转交当前未完成的人工跟进任务，<strong>不改变订单推广归属</strong>。
      </a-alert>
      <a-form :model="{ target: batchReassignTarget }" layout="vertical">
        <a-form-item label="转交给">
          <a-select v-model="batchReassignTarget" placeholder="选择员工或公共池" allow-clear>
            <a-option :value="0">公共池（不指定员工）</a-option>
            <a-option v-for="u in ownerFilterOptions" :key="u.value" :value="u.value">
              {{ u.label }}
            </a-option>
          </a-select>
        </a-form-item>
      </a-form>
      <div class="hint">已选 {{ selectedKeys.length }} 个订单；没有待处理跟进任务的订单会跳过。</div>
    </a-modal>

    <!-- 批量修改状态 -->
    <a-modal
      v-model:visible="batchStatusVisible"
      title="批量修改订单状态"
      :mask-closable="false"
      :ok-loading="batchStatusSaving"
      @before-ok="submitBatchStatus"
    >
      <a-alert class="mb12" type="warning">
        只修改本系统字段，<strong>不会自动重推上游或同步渠道</strong>。设为「已完成」时必须同时标记为已激活。
      </a-alert>
      <a-form :model="batchStatusForm" layout="vertical">
        <a-form-item label="主状态">
          <a-select v-model="batchStatusForm.status" placeholder="不修改" allow-clear>
            <a-option :value="1">待处理</a-option>
            <a-option :value="2">已提交</a-option>
            <a-option :value="3">已完成</a-option>
            <a-option :value="4">订单失败</a-option>
            <a-option :value="5">异常</a-option>
          </a-select>
        </a-form-item>
        <a-form-item label="激活状态">
          <a-select v-model="batchStatusForm.active_status" placeholder="不修改" allow-clear>
            <a-option :value="1">未激活</a-option>
            <a-option :value="2">已激活</a-option>
          </a-select>
        </a-form-item>
        <a-form-item label="操作原因（可选）">
          <a-textarea
            v-model="batchStatusForm.reason"
            :max-length="200"
            show-word-limit
            :auto-size="{ minRows: 2, maxRows: 5 }"
            placeholder="如：上游状态人工修正"
          />
        </a-form-item>
      </a-form>
      <div class="hint">已选 {{ selectedKeys.length }} 单；已归档订单会跳过，状态未变化的订单也会跳过。</div>
    </a-modal>

    <!-- 批量归档 -->
    <a-modal
      v-model:visible="archiveVisible"
      title="批量归档"
      :mask-closable="false"
      :ok-loading="archiveSaving"
      @before-ok="submitArchive"
    >
      <a-alert class="mb12">
        仅「已完成 / 订单失败」可归档。归档只从默认列表隐藏，<strong>不影响统计与对账</strong>，可随时恢复。
      </a-alert>
      <a-form :model="{ reason: archiveReason }" layout="vertical">
        <a-form-item label="归档原因（可选）">
          <a-textarea
            v-model="archiveReason"
            :max-length="200"
            show-word-limit
            :auto-size="{ minRows: 3, maxRows: 6 }"
            placeholder="如：历史订单整理、测试单清理"
          />
        </a-form-item>
      </a-form>
      <div class="hint">已选 {{ selectedKeys.length }} 单；有处理中的退款或跟进任务的订单会跳过。</div>
    </a-modal>

    <!-- 彻底删除（仅已归档 + 高危权限） -->
    <a-modal
      v-model:visible="purgeVisible"
      title="彻底删除订单"
      :width="640"
      :footer="false"
      :mask-closable="false"
    >
      <a-spin :loading="purgeLoading" style="width: 100%">
        <template v-if="purgePreview">
          <a-alert v-if="purgePreview.blocked > 0" type="error" class="mb12">
            有 {{ purgePreview.blocked }} 单不存在或已被删除，请重新选择。
          </a-alert>
          <template v-else>
            <div class="purge-summary">
              共删除 <b>{{ purgePreview.eligible }}</b> 单
            </div>
            <div v-if="purgeStats.length" class="purge-stats">
              <div
                v-for="stat in purgeStats"
                :key="stat.label"
                class="purge-stat"
                :class="{ 'is-zero': stat.value === 0 }"
              >
                <span>{{ stat.label }}</span>
                <b>{{ stat.value }}</b>
                <em v-if="stat.sub">{{ stat.sub }}</em>
              </div>
            </div>
            <a-alert type="warning" class="purge-warning">
              <div>将同时删除退款、推送、事件、跟进、通知、渠道日志、API/风控记录及材料照片。</div>
              <div><strong>此操作不可恢复。</strong></div>
            </a-alert>
            <a-input
              v-model="purgeConfirmText"
              class="purge-confirm-input"
              placeholder="输入「永久删除」以确认"
            />
          </template>
        </template>
        <a-empty v-else-if="!purgeLoading" description="没有可删除的订单" />
      </a-spin>
      <div class="purge-footer">
        <a-button @click="purgeVisible = false">取消</a-button>
        <a-button status="danger" :loading="purgeSaving" :disabled="!canConfirmPurge" @click="submitPurge">
          彻底删除
        </a-button>
      </div>
    </a-modal>

    <!-- 物流弹窗：设备订单即「快速发货」，设备号必填 -->
    <a-modal
      v-model:visible="expressVisible"
      :title="expressForm.isDevice ? '设备发货' : '填写物流'"
      @before-ok="submitExpress"
    >
      <a-form :model="expressForm" layout="vertical">
        <a-form-item v-if="expressForm.isDevice" label="设备号 / SN" required field="device_no">
          <a-input v-model="expressForm.deviceNo" placeholder="填写本次发出的设备号 / SN" />
        </a-form-item>
        <a-form-item v-if="expressForm.isDevice" label="发货方式" field="delivery_mode">
          <a-radio-group v-model="expressForm.deliveryMode" type="button">
            <a-radio value="express">快递发货</a-radio>
            <a-radio value="none">自提 / 无需物流</a-radio>
          </a-radio-group>
        </a-form-item>
        <template v-if="expressForm.deliveryMode !== 'none'">
          <a-form-item label="物流公司" required field="company">
          <a-select
            v-model="expressForm.company"
            allow-search
            allow-create
            placeholder="选择或输入快递公司"
            style="width: 100%"
          >
            <a-option v-for="c in EXPRESS_COMPANIES" :key="c" :value="c">{{ c }}</a-option>
          </a-select>
        </a-form-item>
        <a-form-item label="物流单号" required field="no">
          <a-input v-model="expressForm.no" placeholder="填写运单号" />
        </a-form-item>
        </template>
        <a-alert v-else type="info" :show-icon="false">
          自提 / 无需物流：保存后直接完成发货，不生成物流轨迹。
        </a-alert>
      </a-form>
    </a-modal>

    <!-- 实时在网查询结果 -->
    <a-modal v-model:visible="onlineVisible" title="实时在网查询" :footer="false" :width="420">
      <a-spin :loading="onlineLoading" style="width: 100%">
        <div v-if="onlineResult" class="query-result">
          <div class="qr-row"><span class="qr-label">查询号码</span><span class="cell-mono">{{ onlineResult.mobile }}</span></div>
          <div class="qr-row"><span class="qr-label">在网状态</span>
            <a-tag :color="onlineResult.inNet ? 'green' : 'gray'">{{ onlineResult.status || '未知' }}</a-tag>
          </div>
          <div class="qr-row"><span class="qr-label">运营商</span><span>{{ onlineResult.carrier || '--' }}</span></div>
          <div class="qr-row"><span class="qr-label">归属地</span><span>{{ onlineResult.area || '--' }}</span></div>
        </div>
      </a-spin>
    </a-modal>

    <!-- 物流轨迹查询结果 -->
    <a-modal
      v-model:visible="expressQueryVisible"
      :footer="false"
      :width="680"
      :body-style="{ maxHeight: '78vh', overflowY: 'auto' }"
      class="express-modal"
    >
      <template #title>
        <div class="express-modal-title">
          <span>物流轨迹</span>
          <a-tag
            v-if="expressQueryResult?.statusText"
            size="small"
            :color="expressQueryResult.statusColor || 'arcoblue'"
          >{{ expressQueryResult.statusText }}</a-tag>
          <a-button size="mini" type="text" :loading="expressQueryLoading" @click="refreshExpressQuery">
            <template #icon><icon-refresh /></template>
            重新查询
          </a-button>
        </div>
      </template>

      <a-spin :loading="expressQueryLoading" style="width: 100%">
        <div v-if="expressQueryResult" class="express-panel">
          <!-- 运单摘要 -->
          <div class="express-summary">
            <div class="express-summary-main">
              <div class="express-logo-box">
                <img
                  v-if="expressQueryResult.logo"
                  :src="expressQueryResult.logo"
                  class="express-logo"
                  alt=""
                  @error="onExpressLogoError"
                />
                <span v-else class="express-logo-fallback">
                  {{ (expressQueryResult.company || '快').slice(0, 1) }}
                </span>
              </div>
              <div class="express-summary-info">
                <div class="express-company-name">{{ expressQueryResult.company || '快递查询' }}</div>
                <div class="express-number-row">
                  <span class="express-number">{{ expressQueryResult.express_no }}</span>
                  <button type="button" class="express-copy" @click="copyText(expressQueryResult.express_no, '运单号')">
                    <icon-copy /> 复制
                  </button>
                </div>
              </div>
            </div>

            <div class="express-summary-side">
              <div class="express-count">
                <b>{{ expressQueryResult.traces?.length || 0 }}</b>
                <span>条轨迹</span>
              </div>
              <span class="express-update">
                {{ expressQueryResult.traces?.[0]?.time || expressQueryResult.traces?.[0]?.ftime || '暂无更新' }}
              </span>
            </div>
          </div>

          <!-- 轨迹时间线 -->
          <div class="express-section-head">
            <span class="express-section-title">物流轨迹</span>
            <span class="express-section-sub">按时间倒序</span>
          </div>

          <div v-if="expressQueryResult.traces?.length" class="express-traces">
            <div
              v-for="(t, i) in expressQueryResult.traces"
              :key="i"
              class="express-trace"
              :class="{ 'is-latest': i === 0 }"
            >
              <div class="express-trace-axis"><span class="express-trace-dot" /></div>
              <div class="express-trace-body">
                <div class="express-trace-meta">
                  <span class="express-trace-time">{{ t.time || t.ftime || t.datetime || '' }}</span>
                  <a-tag v-if="i === 0" size="small" color="green">最新</a-tag>
                </div>
                <div class="express-trace-text">{{ t.context || t.desc || t.status || JSON.stringify(t) }}</div>
              </div>
            </div>
          </div>
          <a-empty v-else description="暂无物流轨迹" />

          <div class="express-source">
            <template v-if="expressQueryResult.source === 'subscription'">
              <icon-cloud class="express-source-icon" />
              来自本地物流缓存
              <span v-if="expressQueryResult.updated_at">· 更新于 {{ expressQueryResult.updated_at }}</span>
              <span class="express-source-hint">点「重新查询」可实时拉取一次</span>
            </template>
            <template v-else>
              <icon-api class="express-source-icon" />
              ApiZes 实时查询
              <span v-if="expressQueryResult.updated_at">· {{ expressQueryResult.updated_at }}</span>
            </template>
          </div>
        </div>
      </a-spin>
    </a-modal>

    <!-- 修改材料照片 + 客户专属上传链接 -->
    <a-modal v-model:visible="photoVisible" title="修改材料照片" :width="640" :footer="false">
      <a-alert v-if="photoUpstreamDisabled" type="warning" class="mb12">
        该渠道不支持补传照片，修改只会保存到本系统，不会同步到上游。敢探号/天号城需在渠道后台处理。
      </a-alert>
      <a-alert v-if="photoResultMsg" :type="photoResultType" class="mb12">{{ photoResultMsg }}</a-alert>

      <div class="photo-edit-list">
        <div v-for="slot in photoSlots" :key="slot.key" class="photo-edit-row">
          <div class="photo-edit-info">
            <div class="photo-edit-title">
              {{ slot.label }}<span v-if="slot.required" class="photo-req">*</span>
            </div>
            <div class="cell-sub">{{ slot.hint }}</div>
          </div>
          <div class="photo-edit-op">
            <a-image
              v-if="slot.file"
              :src="slot.file"
              width="72"
              height="54"
              fit="cover"
              :preview="true"
            />
            <div v-else class="photo-edit-empty">未上传</div>
            <a-upload
              :custom-request="makePhotoUploader(slot.key)"
              :show-file-list="false"
              accept="image/*"
            >
              <template #upload-button>
                <a-space :size="4">
                  <a-button size="small">
                    <template #icon><icon-upload /></template>
                    {{ slot.file ? '替换' : '上传' }}
                  </a-button>
                  <a-tag v-if="photoTokens[slot.key]" color="green">已选</a-tag>
                </a-space>
              </template>
            </a-upload>
          </div>
        </div>
        <a-empty v-if="!photoSlots.length" description="该订单没有可修改的材料照片" />
      </div>

      <a-divider style="margin: 16px 0" />

      <div class="photo-link-box">
        <div class="photo-link-head">
          <div>
            <div class="photo-link-title">客户自助上传链接</div>
            <div class="cell-sub">客户打开后只能补充/替换照片，看不到订单其他信息</div>
          </div>
          <a-tag v-if="photoLinkExpiresAt" color="arcoblue">有效至 {{ photoLinkExpiresAt }}</a-tag>
        </div>
        <a-input
          v-model="photoLinkUrl"
          readonly
          class="photo-link-input"
          placeholder="正在获取链接…"
        />
        <a-space class="mt8">
          <a-button size="small" type="primary" @click="copyPhotoLink">复制链接</a-button>
          <a-button size="small" @click="regeneratePhotoLink">重新生成</a-button>
          <a-button v-if="canSyncPhotos" size="small" @click="syncCurrentPhotos">仅同步上游</a-button>
        </a-space>
      </div>

      <div class="photo-modal-footer">
        <a-button @click="photoVisible = false">取消</a-button>
        <a-button type="primary" :loading="photoSaving" @click="submitPhotoEdit">保存修改</a-button>
      </div>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { Message, Modal } from '@arco-design/web-vue';
  import usePermission from '@/hooks/permission';
  import type { RequestOption, UploadRequest } from '@arco-design/web-vue';
  import type { HttpResponse } from '@/api/interceptor';
  import { getProductList, getProductDetail, getChannels } from '@/api/channel';
  import { blacklistFromOrder } from '@/api/risk';
  import { getSalesAll, getAdminList } from '@/api/admin';
  import { moneyShort } from '@/utils';
  import ProductDetail from '@/components/product-detail/index.vue';
  import OrderDetailDrawer from '@/components/order-detail-drawer/index.vue';
  import SavedViews from '@/components/saved-views/index.vue';
  import { serviceRegionsText, loadRegions, type RegionNode } from '@/utils/region';
  import {
    getOrderList, getOrderDetail, getRelatedOrders, pushOrder, noteOrder, cancelOrder, setOrderExpress,
    markOrderActivated, settleOrder, uploadOrderPhoto, resendOrderPhotos, updateOrder,
    checkOrderOnline, checkOrderExpress, refundOrder,
    batchPushOrders, batchNoteOrders, batchReassignOrders,
    batchUpdateOrderStatus, batchArchiveOrders, batchUnarchiveOrders, previewPurgeOrders, batchPurgeOrders,
    queryOrderUpstream, confirmOrderUpstream, getOrderPhotoLink,
    OrderRow, OrderDetail, OrderEvent, OrderPush, CallbackLog, QueryPreview, PurgePreview,
  } from '@/api/order';
  import { getFollowDetail, FollowDetail } from '@/api/follow';

  const perm = usePermission();

  const photoLabels: Record<string, string> = {
    idcard_front: '身份证人像面', idcard_back: '身份证国徽面', idcard_hand: '手持身份证', photo4: '第四照',
  };

  const route = useRoute();
  const router = useRouter();
  const queryForm = reactive<Record<string, any>>({
    orderNo: '',
    channelOrderNo: '',
    receiverPhone: '',
    receiverName: '',
    receiverIdcard: '',
    addressKeyword: '',
    selectNumber: '',
    iccid: '',
    expressNo: '',
    createIp: '',
    archived: 0,
    status: undefined,
    pushStatus: undefined,
    shipStatus: undefined,
    activeStatus: undefined,
    chargeStatus: undefined,
    financialStatus: undefined,
    payKind: undefined,
    payMethod: undefined,
    productId: undefined,
    operator: undefined,
    channelId: undefined,
    channelProductCode: '',
    channelNote: '',
    payTxnId: '',
    noteKeyword: '',
    source: '',
    apiOrderId: '',
    productType: undefined as string | undefined,
    promoChannelId: undefined as number | undefined,
    promoUserId: undefined as number | undefined,
    orderSource: undefined as string | undefined,
    hasReject: undefined,
    customerMatchStatus: undefined,
    dateRange: [],
  });
  const productOptions = ref<Array<{ label: string; value: number }>>([]);
  const channelOptions = ref<Array<{ label: string; value: number }>>([]);
  /** 销售渠道下拉（筛选 + 编辑共用） */
  const salesOptions = ref<Array<{ label: string; value: number }>>([]);
  const salesFilterOptions = computed(() => salesOptions.value);
  /** 归属人下拉（仅 admin.view 权限可拉取；无权限时为空不影响筛选） */
  const ownerFilterOptions = ref<Array<{ label: string; value: number }>>([]);

  /* ---------------- 批量操作 ---------------- */
  const selectedKeys = ref<Array<string | number>>([]);
  const batchPushing = ref(false);
  const batchNoteVisible = ref(false);
  const batchNoteSaving = ref(false);
  const batchNoteText = ref('');
  const batchReassignVisible = ref(false);
  const batchReassignSaving = ref(false);
  const batchReassignTarget = ref<number | undefined>(undefined);
  const batchUnarchiving = ref(false);
  const batchStatusVisible = ref(false);
  const batchStatusSaving = ref(false);
  const batchStatusForm = reactive<{ status: number | undefined; active_status: number | undefined; reason: string }>({
    status: undefined,
    active_status: undefined,
    reason: '',
  });
  const archiveVisible = ref(false);
  const archiveReason = ref('');
  const archiveSaving = ref(false);
  const purgeVisible = ref(false);
  const purgeLoading = ref(false);
  const purgeSaving = ref(false);
  const purgePreview = ref<PurgePreview | null>(null);
  const purgeConfirmText = ref('');
  const isArchivedView = computed(() => Number(queryForm.archived) === 1);

  const selectedIds = (): number[] =>
    [...new Set(selectedKeys.value.map((v) => Number(v)).filter((v) => v > 0))];

  const clearSelection = () => { selectedKeys.value = []; };

  const confirmBatchPush = () => {
    const ids = selectedIds();
    if (!ids.length) return;
    Modal.confirm({
      title: '批量重推上游',
      content: `确认重推选中的 ${ids.length} 个订单？订单失败、已完成或非待处理/异常状态的订单会自动跳过。`,
      okText: '确认重推',
      onOk: async () => {
        batchPushing.value = true;
        try {
          const res = await batchPushOrders(ids);
          const d = res.data || ({} as any);
          const failed = Array.isArray(d.failed) ? d.failed : [];
          const skipped = Array.isArray(d.skipped) ? d.skipped : [];
          Message.success(`成功 ${d.success?.length || 0} 单，失败 ${failed.length} 单，跳过 ${skipped.length} 单`);
          if (failed.length) {
            Modal.info({
              title: '以下订单推送失败',
              content: failed.slice(0, 10).map((x: any) => `${x.order_no || '#' + x.id}：${x.msg}`).join('；'),
            });
          }
          clearSelection();
          await load();
        } catch {
          /* 拦截器已提示 */
        } finally {
          batchPushing.value = false;
        }
      },
    });
  };

  const openBatchNote = () => {
    if (!selectedIds().length) return;
    batchNoteText.value = '';
    batchNoteVisible.value = true;
  };

  const submitBatchNote = async (): Promise<boolean> => {
    const ids = selectedIds();
    const note = batchNoteText.value.trim();
    if (!ids.length) return false;
    if (note === '') {
      Message.warning('请填写备注内容');
      return false;
    }
    batchNoteSaving.value = true;
    try {
      const res = await batchNoteOrders(ids, note);
      Message.success(`已为 ${res.data?.done || 0} 个订单追加备注`);
      batchNoteVisible.value = false;
      clearSelection();
      await load();
      return true;
    } catch {
      return false;
    } finally {
      batchNoteSaving.value = false;
    }
  };

  const openBatchReassign = () => {
    if (!selectedIds().length) return;
    batchReassignTarget.value = undefined;
    batchReassignVisible.value = true;
  };

  const submitBatchReassign = async (): Promise<boolean> => {
    const ids = selectedIds();
    if (!ids.length) return false;
    if (batchReassignTarget.value === undefined || batchReassignTarget.value === null) {
      Message.warning('请选择转交目标');
      return false;
    }
    batchReassignSaving.value = true;
    try {
      const res = await batchReassignOrders(ids, Number(batchReassignTarget.value));
      Message.success(`已转交 ${res.data?.orders || 0} 个订单，共 ${res.data?.runs || 0} 个跟进任务`);
      batchReassignVisible.value = false;
      clearSelection();
      await load();
      return true;
    } catch {
      return false;
    } finally {
      batchReassignSaving.value = false;
    }
  };

  /* ---------------- 批量修改状态 ---------------- */
  const openBatchStatus = () => {
    if (!selectedIds().length) return;
    batchStatusForm.status = undefined;
    batchStatusForm.active_status = undefined;
    batchStatusForm.reason = '';
    batchStatusVisible.value = true;
  };

  const submitBatchStatus = async (): Promise<boolean> => {
    const ids = selectedIds();
    if (!ids.length) return false;
    if (batchStatusForm.status === undefined && batchStatusForm.active_status === undefined) {
      Message.warning('请选择主状态或激活状态');
      return false;
    }
    batchStatusSaving.value = true;
    try {
      const payload: { status?: number; active_status?: number; reason?: string } = {
        reason: batchStatusForm.reason.trim(),
      };
      if (batchStatusForm.status !== undefined) payload.status = batchStatusForm.status;
      if (batchStatusForm.active_status !== undefined) payload.active_status = batchStatusForm.active_status;
      const res = await batchUpdateOrderStatus(ids, payload);
      Message.success(`已修改 ${res.data?.updated || 0} 个订单`);
      showSkipped('部分订单未修改', res.data?.skipped || []);
      batchStatusVisible.value = false;
      clearSelection();
      await load();
      return true;
    } catch {
      return false;
    } finally {
      batchStatusSaving.value = false;
    }
  };

  /* ---------------- 归档 / 恢复 / 彻底删除 ---------------- */
  const showSkipped = (title: string, skipped: Array<{ id: number; order_no?: string; msg: string }>) => {
    if (!skipped.length) return;
    Modal.info({
      title,
      content: skipped.slice(0, 10).map((x) => `${x.order_no || '#' + x.id}：${x.msg}`).join('；'),
    });
  };

  const openArchiveModal = () => {
    if (!selectedIds().length) return;
    archiveReason.value = '';
    archiveVisible.value = true;
  };

  const submitArchive = async (): Promise<boolean> => {
    const ids = selectedIds();
    if (!ids.length) return false;
    if (ids.length > 100) {
      Message.warning('单次最多归档 100 单');
      return false;
    }
    archiveSaving.value = true;
    try {
      const res = await batchArchiveOrders(ids, archiveReason.value.trim());
      Message.success(`已归档 ${res.data?.archived || 0} 个订单`);
      showSkipped('部分订单未归档', res.data?.skipped || []);
      archiveVisible.value = false;
      clearSelection();
      await load();
      return true;
    } catch {
      return false;
    } finally {
      archiveSaving.value = false;
    }
  };

  const confirmUnarchive = () => {
    const ids = selectedIds();
    if (!ids.length) return;
    Modal.confirm({
      title: '批量恢复订单',
      content: `确认将选中的 ${ids.length} 个订单恢复到默认列表？`,
      okText: '确认恢复',
      onOk: async () => {
        batchUnarchiving.value = true;
        try {
          const res = await batchUnarchiveOrders(ids);
          Message.success(`已恢复 ${res.data?.restored || 0} 个订单`);
          showSkipped('部分订单未恢复', res.data?.skipped || []);
          clearSelection();
          await load();
        } finally {
          batchUnarchiving.value = false;
        }
      },
    });
  };

  const openPurgeModal = async () => {
    const ids = selectedIds();
    if (!ids.length) return;
    if (ids.length > 20) {
      Message.warning('单次最多彻底删除 20 单');
      return;
    }
    purgeVisible.value = true;
    purgeLoading.value = true;
    purgePreview.value = null;
    purgeConfirmText.value = '';
    try {
      const res = await previewPurgeOrders(ids);
      purgePreview.value = res.data;
    } catch {
      purgeVisible.value = false;
    } finally {
      purgeLoading.value = false;
    }
  };

  const purgeStats = computed(() => {
    const s = purgePreview.value?.summary;
    if (!s) return [];
    return [
      { label: '退款申请', value: s.refunds },
      { label: '推送记录', value: s.pushes },
      { label: '订单事件', value: s.events },
      { label: '跟进记录', value: s.follow },
      { label: '通知', value: s.notifications },
      { label: '渠道日志', value: s.channel_logs },
      { label: 'API 日志', value: s.apizes },
      { label: '风控记录', value: s.risk_hits },
      {
        label: '材料照片',
        value: s.photos,
        sub: s.photos > 0 ? `本地 ${s.photos_local} · 云端 ${s.photos_cloud}` : '',
      },
      { label: '物流订阅', value: s.logistics },
    ];
  });

  const canConfirmPurge = computed(() =>
    !!purgePreview.value
    && purgePreview.value.blocked === 0
    && purgePreview.value.eligible > 0
    && purgeConfirmText.value.trim() === '永久删除'
  );

  const submitPurge = async () => {
    if (!canConfirmPurge.value || purgeSaving.value) return;
    purgeSaving.value = true;
    try {
      const res = await batchPurgeOrders(selectedIds());
      Message.success(`已彻底删除 ${res.data?.deleted || 0} 个订单`);
      purgeVisible.value = false;
      clearSelection();
      await load();
    } catch {
      /* 拦截器已提示 */
    } finally {
      purgeSaving.value = false;
    }
  };

  const queryItems = computed(() => {
    const items = [
      // ===== 常用（按钮行内联）=====
      { field: 'orderNo', label: '订单号', type: 'input' as const, placeholder: '订单号', primary: true },
      { field: 'receiverPhone', label: '客户手机号', type: 'input' as const, placeholder: '客户手机号', primary: true },
      { field: 'receiverName', label: '客户姓名', type: 'input' as const, placeholder: '客户姓名', primary: true },

      // ===== 单号与身份 =====
      { field: 'channelOrderNo', label: '上游单号', type: 'input' as const, placeholder: '上游单号' },
      { field: 'apiOrderId', label: 'API 订单号', type: 'input' as const, placeholder: '下游订单号或片段' },
      { field: 'receiverIdcard', label: '身份证号', type: 'input' as const, placeholder: '18 位身份证号（完整）' },
      { field: 'selectNumber', label: '生产号码', type: 'input' as const, placeholder: '生产号码' },
      { field: 'iccid', label: 'ICCID', type: 'input' as const, placeholder: 'ICCID' },
      { field: 'expressNo', label: '物流单号', type: 'input' as const, placeholder: '物流单号' },
      {
        field: 'productType', label: '产品类型', type: 'select' as const,
        options: [{ label: '号卡', value: 'sim' }, { label: '宽带', value: 'broadband' }, { label: '设备', value: 'device' }],
      },
      { field: 'addressKeyword', label: '收货地址', type: 'input' as const, placeholder: '省/市/区/详址' },

      // ===== 产品与上游渠道 =====
      { field: 'productId', label: '产品', type: 'select' as const, options: productOptions.value },
      { field: 'createIp', label: '下单 IP', type: 'input' as const, placeholder: '下单 IP' },
      {
        field: 'operator', label: '运营商', type: 'select' as const,
        options: [
          { label: '移动', value: 'mobile' }, { label: '联通', value: 'unicom' },
          { label: '电信', value: 'telecom' }, { label: '广电', value: 'broadcast' },
        ],
      },
      {
        field: 'channelId', label: '上游渠道', type: 'select' as const,
        options: channelOptions.value,
      },
      { field: 'channelProductCode', label: '上游产品编码', type: 'input' as const, placeholder: '上游商品编码' },
      { field: 'channelNote', label: '渠道备注', type: 'input' as const, placeholder: '渠道备注关键词' },

      // ===== 订单来源 =====
      { field: 'promoUserId', label: '推广用户', type: 'select' as const, placeholder: '推广用户', options: ownerFilterOptions },
      { field: 'promoChannelId', label: '订单来源', type: 'select' as const, placeholder: '订单来源', options: salesFilterOptions },
      { field: 'source', label: '推广来源标识', type: 'input' as const, placeholder: '如 xhs001（未匹配渠道也保留）' },
      {
        field: 'orderSource', label: '来源类型', type: 'select' as const, placeholder: '来源类型',
        options: [{ label: 'C 端订单', value: 'h5' }, { label: 'API 订单', value: 'api' }],
      },

      // ===== 状态与履约 =====
      {
        field: 'archived', label: '归档状态', type: 'select' as const,
        options: [{ label: '未归档', value: 0 }, { label: '已归档', value: 1 }, { label: '全部', value: -1 }],
      },
      {
        field: 'pushStatus', label: '推送状态', type: 'select' as const,
        options: [{ label: '未推送', value: 0 }, { label: '已推送', value: 1 }, { label: '推送失败', value: 2 }],
      },
      {
        field: 'shipStatus', label: '发货状态', type: 'select' as const,
        options: [{ label: '未发货', value: 1 }, { label: '已发货', value: 2 }, { label: '已签收', value: 3 }],
      },
      {
        field: 'activeStatus', label: '激活状态', type: 'select' as const,
        options: [{ label: '未激活', value: 1 }, { label: '已激活', value: 2 }],
      },
      {
        field: 'chargeStatus', label: '充值状态', type: 'select' as const,
        options: [{ label: '未充值', value: 1 }, { label: '已充值', value: 2 }],
      },
      {
        field: 'financialStatus', label: '财务状态', type: 'select' as const,
        options: [
          { label: '待结算', value: 1 }, { label: '已结算', value: 2 },
          { label: '数据修正', value: 3 }, { label: '拒绝结算', value: 4 },
        ],
      },
      {
        field: 'hasReject', label: '异常原因', type: 'select' as const,
        options: [{ label: '有异常', value: '1' }, { label: '无异常', value: '0' }],
      },
      {
        field: 'customerMatchStatus', label: '客户关联', type: 'select' as const,
        options: [
          { label: '已关联客户', value: 'linked' },
          { label: '专属链接', value: 'link' },
          { label: '手机号匹配', value: 'auto' },
          { label: '手工绑定', value: 'manual' },
          { label: '待确认（多客户）', value: 'pending' },
          { label: '未关联', value: 'unmatched' },
        ],
      },

      // ===== 支付 =====
      {
        field: 'payKind', label: '支付状态', type: 'select' as const,
        options: [
          { label: '未支付', value: 'unpaid' },
          { label: '已支付', value: 'paid' },
          { label: '已退款', value: 'refunded' },
          { label: '支付失败', value: 'failed' },
        ],
      },
      {
        field: 'payMethod', label: '支付方式', type: 'select' as const,
        options: [
          { label: '支付宝', value: 'alipay' },
          { label: '微信支付', value: 'wxpay' },
          { label: '免费', value: 'free' },
          { label: 'API 余额', value: 'balance' },
        ],
      },
      { field: 'payTxnId', label: '支付单号', type: 'input' as const, placeholder: '支付单号' },

      // ===== 备注与时间 =====
      { field: 'noteKeyword', label: '内部备注', type: 'input' as const, placeholder: '备注内容关键词' },
      { field: 'dateRange', label: '下单时间', type: 'range' as const },
    ];

    return items.filter((item) => {
      if (['financialStatus', 'payKind', 'payMethod', 'payTxnId'].includes(item.field) && !perm.has('order.finance_view')) return false;
      if (['channelId', 'channelProductCode', 'channelNote'].includes(item.field) && !perm.has('product.upstream_info_view')) return false;
      if (item.field === 'productId') return perm.has('product.view');
      if (item.field === 'channelId') return perm.has('channel.view');
      if (item.field === 'promoUserId') return perm.has('admin.view');
      if (item.field === 'promoChannelId') return perm.has('sales.view') || perm.has('sales.view.all');
      return true;
    });
  });
  const list = ref<OrderRow[]>([]);
  const badges = ref<Record<string, number>>({});
  const statusFilters = [
    { value: 1, label: '待处理', color: '#ff7d00' },
    { value: 2, label: '已提交', color: '#165dff' },
    { value: 3, label: '已完成', color: '#00b42a' },
    { value: 4, label: '订单失败', color: '#f53f3f' },
    { value: 5, label: '异常', color: '#f76560' },
  ];
  const statusCount = (status: number) => Number(badges.value[String(status)] ?? 0);
  /** 身份证筛选只支持完整 18 位号码：后端用 HMAC 等值匹配，无法按掩码/后四位模糊查 */
  const normalizeIdcardQuery = (): boolean => {
    const raw = String(queryForm.receiverIdcard ?? '').replace(/\s+/g, '').toUpperCase();
    if (raw === '') {
      queryForm.receiverIdcard = '';
      return true;
    }
    if (!/^\d{17}[\dX]$/.test(raw)) {
      Message.warning('请输入完整的 18 位身份证号');
      return false;
    }
    queryForm.receiverIdcard = raw;
    return true;
  };
  const statusTotal = computed(() => statusFilters.reduce((sum, item) => sum + statusCount(item.value), 0));
  const selectStatus = (status?: number) => {
    queryForm.status = status;
    reload();
  };
  const total = ref(0);
  const loading = ref(true);
  const loadError = ref('');
  const tableSize = ref<'mini' | 'small' | 'medium' | 'large'>('medium');

  /**
   * 列表视图模式
   *   compact：一行一个字段（默认，扫视效率高）
   *   detail ：复合单元格（一个单元格多行，信息密度高，排查时用）
   * 选择记在 localStorage，切换不重新请求接口。
   */
  const VIEW_MODE_KEY = 'order_list_view_mode';
  const viewMode = ref<'compact' | 'detail'>('compact');
  // 用 computed 包一层：模板在 v-if/v-else 分支内直接比较 viewMode 会被 TS 判定为不可能分支
  const isCompactView = computed(() => viewMode.value === 'compact');
  const isDetailView = computed(() => viewMode.value === 'detail');
  try {
    const saved = localStorage.getItem(VIEW_MODE_KEY);
    if (saved === 'detail' || saved === 'compact') viewMode.value = saved;
  } catch { /* 隐私模式忽略 */ }
  const onViewModeChange = (v: any) => {
    viewMode.value = v === 'detail' ? 'detail' : 'compact';
    try { localStorage.setItem(VIEW_MODE_KEY, viewMode.value); } catch { /* ignore */ }
  };
  // 常规模式使用自动表格布局：列宽是“最小宽度”，内容更长时自动撑开，整体横向滚动
  // 响应式表格最小宽度：窄屏减小，避免列被压得太窄
  // 列宽合计：290+330+330+300+290+240+240+130 = 2150
  const scrollWidth = computed(() => {
    const w = typeof window !== 'undefined' ? window.innerWidth : 1600;
    if (w >= 1600) return 2150;
    if (w >= 1280) return 2150;
    if (w >= 1024) return 2000;
    return 1870;
  });
  const pagination = reactive({
    total: 0, current: 1, pageSize: 10,
    showTotal: true, showJumper: true, showPageSize: true,
    pageSizeOptions: [10, 20, 50, 100],
  });

  // 产品详情弹窗
  const productVisible = ref(false);
  const productLoading = ref(false);
  const productDetail = ref<Record<string, any> | null>(null);

  const repushVisible = ref(false);
  const repushSaving = ref(false);
  const repushForm = ref<Record<string, any>>({});
  const noteVisible = ref(false);
  const noteSaving = ref(false);
  const noteForm = ref<Record<string, any>>({});
  const allProducts = ref<Array<Record<string, any>>>([]);
  const repushPhotos = ref<Record<string, any>>({});
  const repushPhotoTokens = ref<Record<string, string>>({});
  const repushSpecs = ref<Array<Record<string, any>>>([]);
  const repushSpecOptions = computed(() =>
    repushSpecs.value
      .filter((s) => Number(s.status) === 1)
      .map((s) => ({
        label: s.spec_desc ? `${s.spec_name} · ${s.spec_desc}` : String(s.spec_name),
        value: Number(s.id),
      }))
  );

  const editVisible = ref(false);
  const editSaving = ref(false);
  const editTab = ref('main');
  const editForm = ref<Record<string, any>>({});

  // ---- 省 / 市 / 区三级联动 ----
  type RegionOption = { value: string; label: string; children?: RegionOption[] };
  const regionTree = ref<RegionNode[]>([]);
  const editRegionPath = ref<string[]>([]);
  const repushRegionPath = ref<string[]>([]);

  const toRegionOptions = (nodes: RegionNode[]): RegionOption[] =>
    nodes.map((n) => ({
      value: String(n.code),
      label: n.name,
      ...(n.children?.length ? { children: toRegionOptions(n.children) } : {}),
    }));
  const regionOptions = computed(() => toRegionOptions(regionTree.value));

  const ensureRegionTree = async (): Promise<RegionNode[]> => {
    if (regionTree.value.length) return regionTree.value;
    regionTree.value = await loadRegions();
    return regionTree.value;
  };

  const findRegionNodes = (path: string[], nodes = regionTree.value): RegionNode[] => {
    const out: RegionNode[] = [];
    let level = nodes;
    for (const code of path) {
      const node = level.find((n) => String(n.code) === String(code));
      if (!node) break;
      out.push(node);
      level = node.children ?? [];
    }
    return out;
  };

  /** 订单已有编码优先；编码缺失/失效时按名称回查 */
  const regionPathOf = (record: Record<string, any>): string[] => {
    const codes = [
      record.receiver_province_code,
      record.receiver_city_code,
      record.receiver_district_code,
    ].filter(Boolean).map(String);
    if (codes.length && findRegionNodes(codes).length === codes.length) return codes;

    const path: string[] = [];
    let level = regionTree.value;
    for (const name of [record.receiver_province, record.receiver_city, record.receiver_district]) {
      const text = String(name ?? '').trim();
      if (!text) break;
      const node = level.find((n) => n.name === text || n.short === text);
      if (!node) break;
      path.push(String(node.code));
      level = node.children ?? [];
    }
    return path;
  };

  const applyRegionPath = (path: string[] | undefined, form: Record<string, any>) => {
    const codes = (path ?? []).map(String);
    const nodes = findRegionNodes(codes);
    form.receiver_province = nodes[0]?.name ?? '';
    form.receiver_city = nodes[1]?.name ?? '';
    form.receiver_district = nodes[2]?.name ?? '';
    form.receiver_province_code = codes[0] ?? '';
    form.receiver_city_code = codes[1] ?? '';
    form.receiver_district_code = codes[2] ?? '';
  };

  const onEditRegionChange = (v: any) => {
    editRegionPath.value = Array.isArray(v) ? v.map(String) : [];
    applyRegionPath(editRegionPath.value, editForm.value);
  };
  const onRepushRegionChange = (v: any) => {
    repushRegionPath.value = Array.isArray(v) ? v.map(String) : [];
    applyRegionPath(repushRegionPath.value, repushForm.value);
  };
  const detailVisible = ref(false);
  const detailDrawerRef = ref<any>(null);
  const detailTab = ref('customer');
  const detailLoading = ref(false);
  const followDetail = ref<FollowDetail | null>(null);
  const followLoading = ref(false);
  const followLoadedId = ref(0);
  const detail = ref<OrderDetail | null>(null);
  const events = ref<OrderEvent[]>([]);
  const pushes = ref<OrderPush[]>([]);
  const callbackLogs = ref<CallbackLog[]>([]);
  const logisticsDetail = ref<Record<string, any> | null>(null);
  const adminNote = ref('');

  /* ---- 推送详情（只写不读的字段在这里补展示） ---- */

  const pushDetailVisible = ref(false);
  const pushDetail = ref<OrderPush | null>(null);
  const openPushDetail = (row: OrderPush) => {
    pushDetail.value = row;
    pushDetailVisible.value = true;
  };

  /* ---- 手动查单（预览 → 确认更新）---- */
  const queryVisible = ref(false);
  const queryLoading = ref(false);
  const querySaving = ref(false);
  const queryResult = ref<QueryPreview | null>(null);

  const openPushQuery = async (row: OrderPush) => {
    queryResult.value = null;
    queryVisible.value = true;
    queryLoading.value = true;
    try {
      const res = await queryOrderUpstream(currentId.value, row.id);
      queryResult.value = res.data;
    } catch {
      // 响应拦截器已提示失败原因
      queryVisible.value = false;
    } finally {
      queryLoading.value = false;
    }
  };

  const confirmQuery = async () => {
    if (!queryResult.value) return;
    querySaving.value = true;
    try {
      await confirmOrderUpstream(currentId.value, queryResult.value.token);
      Message.success('已按上游数据更新本系统');
      queryVisible.value = false;
      await refreshDetail();
      await load();
    } finally {
      querySaving.value = false;
    }
  };

  /** JSON 字符串/对象 → 缩进文本；解析失败原样返回 */
  const prettyJson = (v: unknown): string => {
    if (v === null || v === undefined || v === '') return '—';
    let obj: unknown = v;
    if (typeof v === 'string') {
      try {
        obj = JSON.parse(v);
      } catch {
        return v;
      }
    }
    try {
      return JSON.stringify(obj, null, 2);
    } catch {
      return String(v);
    }
  };
  const currentId = ref(0);

  // ---- 退款 ----
  const refundVisible = ref(false);
  const refundForm = reactive({ id: 0, order_no: '', paid: 0, reason: '' });

  const openRefund = (row: Pick<OrderRow, 'id' | 'order_no'> & { pay_amount?: any }) => {
    const paid = Number(row.pay_amount ?? 0);
    Object.assign(refundForm, {
      id: row.id,
      order_no: row.order_no,
      paid,
      reason: '',
    });
    refundVisible.value = true;
  };

  const submitRefund = async () => {
    try {
      const res = await refundOrder(refundForm.id, refundForm.reason);
      Message.success(res.data?.msg || '退款成功');
      refundVisible.value = false;
      load();
      return true;
    } catch {
      return false;
    }
  };

  /** 常用快递公司（仍允许手动输入其它公司） */
  const EXPRESS_COMPANIES = [
    '顺丰速运', '京东物流', '中通快递', '圆通速递', '韵达快递', '申通快递',
    '极兔速递', '邮政EMS', '邮政快递包裹', '德邦快递', '菜鸟速递', '跨越速运',
    '丰网速运', '宅急送', '安能物流', '百世快递',
  ];

  const expressVisible = ref(false);
  const expressForm = reactive({
    id: 0, company: '', no: '', deviceNo: '', isDevice: false,
    deliveryMode: 'express' as 'express' | 'none',
  });

  // ---- 材料照片修改 ----
  const photoVisible = ref(false);
  const photoTokens = ref<Record<string, string>>({});
  const photoSaving = ref(false);
  const photoLinkUrl = ref('');
  const photoLinkExpiresAt = ref('');
  const photoResultMsg = ref('');
  const photoResultType = ref<'success' | 'warning' | 'error'>('success');

  // ---- ApiZes 查询（在网 / 物流轨迹） ----
  const onlineVisible = ref(false);
  const onlineLoading = ref(false);
  const onlineResult = ref<Record<string, any> | null>(null);

  const checkOnline = async (row: OrderRow) => {
    onlineVisible.value = true;
    onlineLoading.value = true;
    onlineResult.value = null;
    try {
      const res = await checkOrderOnline(row.id);
      onlineResult.value = res.data;
    } catch {
      onlineVisible.value = false; // 拦截器已弹错误提示
    } finally {
      onlineLoading.value = false;
    }
  };

  const expressQueryVisible = ref(false);
  const expressQueryLoading = ref(false);
  const expressQueryResult = ref<Record<string, any> | null>(null);
  const expressQueryRow = ref<OrderRow | null>(null);

  const onExpressLogoError = (e: Event) => {
    const img = e.target as HTMLImageElement | null;
    if (img) img.style.display = 'none';
    // 图片失败后切到首字母占位，不显示破图
    if (expressQueryResult.value) expressQueryResult.value.logo = '';
  };

  const checkExpress = async (row: OrderRow, refresh = false) => {
    expressQueryRow.value = row;
    expressQueryVisible.value = true;
    expressQueryLoading.value = true;
    if (!refresh) expressQueryResult.value = null;
    try {
      const res = await checkOrderExpress(row.id, 'auto', refresh);
      expressQueryResult.value = res.data;
    } catch {
      if (!refresh) expressQueryVisible.value = false;
    } finally {
      expressQueryLoading.value = false;
    }
  };

  const refreshExpressQuery = () => {
    if (expressQueryRow.value) checkExpress(expressQueryRow.value, true);
  };

  const checkExpressFromDetail = () => {
    if (currentId.value) checkExpress({ id: currentId.value } as OrderRow);
  };

  // ---- 一键拉黑 ----
  const blacklistRecord = async (row: OrderRow, target: 'phone' | 'idcard') => {
    try {
      const res = await blacklistFromOrder(row.id, target);
      Message.success('已拉黑：' + res.data.masked);
    } catch {
      /* interceptor 已提示 */
    }
  };
  const blacklistCurrent = (target: 'phone' | 'idcard') => blacklistRecord({ id: currentId.value } as OrderRow, target);

  const statusColor = (v: number) =>
    ({
      1: 'orange',    // 待处理
      2: 'arcoblue',  // 已提交
      3: 'green',     // 已完成
      4: 'red',       // 订单失败
      5: 'orangered', // 异常
    } as Record<number, string>)[v] ?? 'gray';
  const rebateLabel = (v: number | null) => (v === 1 ? '月返' : v === 2 ? '秒返' : '本地');
  const photoLabel = (k: string) => photoLabels[k] ?? k;

  /** 重提时按选中的产品计算材料要求 */
  const repushProduct = computed(() =>
    allProducts.value.find((p) => Number(p.value) === Number(repushForm.value.productId)) ?? null
  );
  const repushPhotoSlots = computed(() => {
    const p = repushProduct.value;
    if (!p) return [] as Array<Record<string, any>>;
    const need3 = Number(p.need_idcard_photos) === 1;
    const need4 = Number(p.need_photo4) === 1;
    const defs: Array<Record<string, any>> = [];
    if (need3) {
      defs.push(
        { key: 'idcard_front', label: photoLabels.idcard_front, hint: '请拍摄身份证人像面，四角完整、文字清晰' },
        { key: 'idcard_back', label: photoLabels.idcard_back, hint: '请拍摄身份证国徽面，四角完整、文字清晰' },
        { key: 'idcard_hand', label: photoLabels.idcard_hand, hint: '请上传本人手持身份证的正面半身照' }
      );
    }
    if (need4) {
      defs.push({
        key: 'photo4',
        label: String(p.photo4_title || '补充材料'),
        hint: String(p.photo4_prompt || '按示例拍摄，确保内容完整清晰'),
      });
    }
    return defs.map((d) => {
      const file = String(repushPhotos.value[d.key]?.file ?? '');
      return { ...d, required: true, file: file === '[cleaned]' ? '' : file };
    });
  });

  /** 材料照片槽位：后端要求优先，再把历史订单里已有的照片补进来 */
  const photoSlots = computed(() => {
    const d = detail.value;
    if (!d) return [] as Array<Record<string, any>>;
    const photos = (d.photos ?? {}) as Record<string, any>;
    const seen = new Set<string>();
    const out: Array<Record<string, any>> = [];
    for (const req of d.photoRequirements ?? []) {
      seen.add(req.key);
      out.push({ ...req, file: String(photos[req.key]?.file ?? '') });
    }
    for (const key of Object.keys(photos)) {
      if (seen.has(key)) continue;
      out.push({
        key,
        label: photoLabel(key),
        required: false,
        hint: '',
        demo: '',
        uploaded: true,
        file: String(photos[key]?.file ?? ''),
      });
    }
    return out;
  });

  /** 渠道明确不支持补传（敢探号/天号城）→ 保存仅落本地 */
  const photoUpstreamDisabled = computed(() => {
    const d = detail.value;
    return !!d?.channel_id && d.channelCapabilities?.photos_resend === false;
  });

  const canSyncPhotos = computed(() => {
    const d = detail.value;
    return !!d?.channel_id
      && d.channelCapabilities?.photos_resend === true
      && Object.keys(d.photos ?? {}).length > 0;
  });

  // 详情抽屉用到的辅助渲染
  const PUSH_TEXT: Record<number, string> = { 0: '未推送', 1: '已推送', 2: '推送失败' };
  const SHIP_TEXT: Record<number, string> = { 1: '未发货', 2: '已发货', 3: '已签收' };
  const ACTIVE_TEXT: Record<number, string> = { 1: '未激活', 2: '已激活' };

  const pushTextOf = (d: any) => {
    const t = PUSH_TEXT[Number(d.push_status)] ?? '';
    return Number(d.push_count) > 1 ? `${t} ×${d.push_count}` : t;
  };
  /** 模板里已写 ¥ 前缀，这里只输出缩写后的数字（≥1w → 11.01w） */
  const moneyText = (v: any) => moneyShort(v, { prefix: '' });
  const shipTextOf = (d: any) => SHIP_TEXT[Number(d.ship_status)] ?? '-';
  const activeTextOf = (d: any) => ACTIVE_TEXT[Number(d.active_status)] ?? '-';
  const operatorText = (op?: string) =>
    ({ mobile: '移动', unicom: '联通', telecom: '电信', broadcast: '广电' } as Record<string, string>)[op ?? ''] ?? '-';
  const operatorColor = (op?: string) =>
    ({ mobile: 'blue', unicom: 'red', telecom: 'green', broadcast: 'purple' } as Record<string, string>)[op ?? ''] ?? 'gray';
  /** 省 / 市 / 区 三段国标编码，空段自动省略 */
  const regionCodes = (d: any) =>
    [d.receiver_province_code, d.receiver_city_code, d.receiver_district_code].filter(Boolean).join(' / ') || '—';

  /**
   * 订单详情里的产品类型
   *
   * detail 接口只回传产品快照，没有派生字段 productType（列表接口才有），
   * 直接读 detail.productType 会把宽带误判成号卡。
   */
  const detailIsBroadband = computed(() => {
    const d = detail.value as any;
    return (d?.productType || d?.product_snapshot?.product_type) === 'broadband';
  });

  const isDeviceRecord = (record: any): boolean =>
    (record?.productType || record?.product_snapshot?.product_type) === 'device';

  const detailIsDevice = computed(() => {
    const d = detail.value as any;
    return (d?.productType || d?.product_snapshot?.product_type) === 'device';
  });

  /**
   * 快照里的资费字段兜底
   *
   * 上游导入的产品 monthly_fee / data_general / voice_minutes 常为 NULL，
   * 只有 subtitle 里有「39元包255G+200分钟」。与 C 端、产品详情用同一套正则。
   */
  const snapText = (d: any, re: RegExp): string => {
    const s = `${d?.product_snapshot?.subtitle ?? ''} ${d?.product_snapshot?.title ?? ''}`;
    const m = String(s).match(re);
    return m ? m[0].replace(/\s+/g, '') : '';
  };

  const snapMonthly = (d: any): string => {
    const v = String(d?.product_snapshot?.monthly_fee ?? '').trim();
    if (v) return `¥${moneyText(v)}`;
    const p = snapText(d, /(\d+(?:\.\d+)?)\s*元/);
    return p ? `¥${p.replace('元', '')}` : '—';
  };

  const snapGeneral = (d: any): string => {
    const v = String(d?.product_snapshot?.data_general ?? '').trim();
    if (v) return v;
    if (detailIsBroadband.value) {
      const s = `${d?.product_snapshot?.title ?? ''} ${d?.product_snapshot?.subtitle ?? ''}`;
      const m = s.match(/(\d+)\s*M(?![a-zA-Z]*B)/i);
      return m ? `${m[1]}M` : '—';
    }
    return snapText(d, /\d+\s*[GT]B?/i) || '—';
  };

  const snapDirectional = (d: any): string => {
    const v = String(d?.product_snapshot?.data_directional ?? '').trim();
    return v || snapText(d, /定向\s*\d+\s*[GT]B?/i) || '—';
  };

  const snapVoice = (d: any): string => {
    const v = String(d?.product_snapshot?.voice_minutes ?? '').trim();
    if (v) return /^\d+(?:\.\d+)?$/.test(v) ? `${v}分钟` : v;
    return snapText(d, /\d+\s*分钟/) || '—';
  };
  const eventDotColor = (type: string) =>
    ({
      push: 'arcoblue', push_fail: 'red', pay_success: 'green', refund: 'orange',
      refund_fail: 'red', callback: 'arcoblue', callback_reject: 'orangered',
      h5_create: 'gray', manual: 'gray', query: 'cyan', photo_resend: 'orange',
      pay_duplicate: 'orangered', pay_late: 'red', order_close: 'gray', express: 'cyan',
      refund_request: 'orange', refund_review: 'red',
    } as Record<string, string>)[type] ?? 'gray';

  const eventTypeLabel = (type: string) =>
    ({
      h5_create: '客户下单', push: '推送上游', push_fail: '推送失败',
      callback: '上游回调', callback_reject: '回调拦截', manual: '人工操作',
      query: '实时查询', photo_resend: '补传照片', pay_success: '支付成功',
      refund: '退款', refund_fail: '退款失败', pay_duplicate: '重复支付',
      pay_late: '晚到支付', order_close: '超时关单', express: '物流更新',
      refund_request: '客户退款申请', refund_review: '退款审核',
    } as Record<string, string>)[type] ?? type;

  const eventTypeColor = (type: string) =>
    ({
      h5_create: 'gray', push: 'arcoblue', push_fail: 'red',
      callback: 'purple', callback_reject: 'orangered', manual: 'green',
      query: 'cyan', photo_resend: 'orange', pay_success: 'green',
      refund: 'orange', refund_fail: 'red', pay_duplicate: 'orangered',
      pay_late: 'red', order_close: 'gray', express: 'cyan',
      refund_request: 'orange', refund_review: 'red',
    } as Record<string, string>)[type] ?? 'gray';

  /**
   * 操作人展示
   *
   * order_events.operator 存的是登录名（唯一）；系统/回调类用固定标识。
   * 时间线明确标成「操作人：管理员 xxx」，避免只看到一行灰色小字。
   */
  const SYSTEM_OPERATOR_LABELS: Record<string, string> = {
    system: '系统', auto: '系统自动', h5: '客户（H5 下单）',
    pay: '支付回调', callback: '上游回调', cron: '定时任务',
    logistics: '物流订阅',
    '客户自助上传': '客户（自助上传）',
  };
  const isSystemOperator = (operator: string) =>
    !!SYSTEM_OPERATOR_LABELS[String(operator || '').trim()]
      || !!SYSTEM_OPERATOR_LABELS[String(operator || '').toLowerCase()];
  const operatorLabel = (operator: string) => {
    const raw = String(operator || '').trim();
    if (!raw) return '系统';
    if (SYSTEM_OPERATOR_LABELS[raw]) return SYSTEM_OPERATOR_LABELS[raw];
    if (SYSTEM_OPERATOR_LABELS[raw.toLowerCase()]) return SYSTEM_OPERATOR_LABELS[raw.toLowerCase()];
    // 新事件已存成「显示名（登录名 #ID）」，直接展示，不再加前缀
    if (/[（(].+[）)]$/.test(raw)) return raw;
    return `管理员 ${raw}`;
  };
  const operatorInitial = (operator: string) =>
    operatorLabel(operator).replace(/^管理员\s*/, '').slice(0, 1) || '系';

  /**
   * 时间线明细：把事件 content 里的结构化结果展开成「字段：值」
   *
   * 之前只拼一行文本，查询类事件（实时在网/物流轨迹）的结果完全看不到；
   * 现在按事件类型取可读字段，忽略上游原始报文（raw 可能几十 KB）。
   */
  type TimelineDetail = { label: string; value: string; tone?: 'ok' | 'danger'; block?: boolean };

  const MAIN_STATUS_TEXT: Record<number, string> = {
    1: '待处理', 2: '已提交', 3: '已完成', 4: '订单失败', 5: '异常',
  };
  const FINANCIAL_STATUS_TEXT: Record<number, string> = {
    1: '待结算', 2: '已结算', 3: '数据修正', 4: '拒绝结算',
  };
  const CHARGE_STATUS_TEXT: Record<number, string> = { 1: '未充值', 2: '已充值' };
  const LOGISTICS_STATUS_TEXT: Record<string, string> = {
    WAIT_ACCEPT: '待揽收', ACCEPT: '已揽收', TRANSPORT: '运输中', DELIVERING: '派件中',
    AGENT_SIGN: '已代签收', SIGN: '已签收', FAILED: '包裹异常',
    ISSUE: '问题件', RETURN: '退回件', RETURN_SIGN: '退回签收', REFUSE_SIGN: '拒收',
    DELIVER_ABNORMAL: '派件异常', CONTACT_FAIL: '无法联系', OVER_AREA: '超区',
    RETENTION: '滞留件', DAMAGE: '破损', STA_INBOUND: '已入柜/驿站',
  };

  const onlineStatusText = (v: any): { text: string; tone?: 'ok' | 'danger' } => {
    const s = String(v ?? '').trim();
    if (['1', '正常', '在网', 'normal', 'online'].includes(s)) return { text: '在网', tone: 'ok' };
    if (['0', '2', '空号', '停机', '不在网', 'offline'].includes(s)) return { text: '不在网', tone: 'danger' };
    return { text: s || '未知' };
  };

  const eventDetails = (ev: OrderEvent): TimelineDetail[] => {
    let raw: any = ev.content;
    if (!raw) return [];
    if (typeof raw === 'string') {
      try {
        raw = JSON.parse(raw);
      } catch {
        return [{ label: '内容', value: String(raw), block: true }];
      }
    }
    if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return [];

    const out: TimelineDetail[] = [];
    const add = (label: string, value: any, tone?: 'ok' | 'danger', block = false) => {
      if (value === undefined || value === null) return;
      const text = String(value).trim();
      if (text === '') return;
      out.push({ label, value: text, tone, block });
    };
    const money = (v: any) => `¥${Number(v).toFixed(2)}`;

    // ---- 实时在网查询结果 ----
    const isOnlineQuery = raw.carrier !== undefined || raw.area !== undefined;
    if (isOnlineQuery) {
      const online = onlineStatusText(raw.status);
      add('在网状态', online.text, online.tone);
      add('运营商', raw.carrier);
      add('归属地', raw.area);
    }

    // ---- 通用字段 ----
    add('备注', raw.note, undefined, true);
    // ---- 后台编辑：旧值 → 新值 ----
    if (Array.isArray(raw.changes)) {
      raw.changes.forEach((c: any) => {
        if (!c || typeof c !== 'object' || !c.field) return;
        const hasOld = c.old !== null && c.old !== undefined;
        const oldText = hasOld ? (String(c.old).trim() || '空') : '';
        const newText = String(c.new ?? '').trim() || '空';
        const text = hasOld ? `${oldText} → ${newText}` : `改为 ${newText}`;
        add(String(c.field), text, undefined, text.length > 40);
      });
    }
    add('产品', raw.product);
    if (raw.sale_price !== undefined && raw.sale_price !== null) add('售价', money(raw.sale_price));
    add('选号', raw.select_number);
    if (Array.isArray(raw.keys) && raw.keys.length) {
      add('照片', raw.keys.map((k: string) => photoLabels[k] ?? k).join('、'), undefined, true);
    }
    if (raw.amount !== undefined && raw.amount !== null) add('金额', money(raw.amount));
    add('支付方式', raw.method);
    add('支付通道', raw.provider);
    add('交易号', raw.transaction_id);
    add('退款单号', raw.refund_no);
    add('退款流水', raw.refund_id);
    add('原因', raw.reason, undefined, true);
    add('退款说明', raw.reason_text, undefined, true);
    add('错误', raw.error, 'danger', true);
    add('上游返回', raw.msg, 'danger', true);
    if (raw.minutes !== undefined) add('支付窗口', `${raw.minutes} 分钟`);
    add('回调账户', raw.callback_channel_id !== undefined ? `#${raw.callback_channel_id}` : '');
    add('订单账户', raw.order_channel_id !== undefined ? `#${raw.order_channel_id}` : '');

    // ---- 物流轨迹查询 ----
    add('运单号', raw.express_no);
    add('快递公司', raw.company);
    if (raw.trace_count !== undefined) add('轨迹条数', `${raw.trace_count} 条`);
    add('最新轨迹时间', raw.latest_time);
    add('最新轨迹', raw.latest_text, undefined, true);

    // ---- 物流订阅回调 ----
    if (raw.sub_status || raw.logistics_status || (raw.status && !isOnlineQuery)) {
      const code = String(raw.sub_status || raw.logistics_status || raw.status).toUpperCase();
      add('物流状态', LOGISTICS_STATUS_TEXT[code] ?? code);
    }
    add('状态说明', raw.desc, undefined, true);
    add('轨迹时间', raw.time);

    // ---- 上游回调 / 手动查单：normalized 里挑业务字段 ----
    const n = raw.normalized;
    if (n && typeof n === 'object' && !Array.isArray(n)) {
      if (n.status !== undefined && n.status !== null) {
        add('主状态', MAIN_STATUS_TEXT[Number(n.status)] ?? String(n.status));
      }
      add('上游状态', n.upstream_status_name || n.upstream_order_status);
      if (n.express_no) {
        add('物流', [n.express, n.express_no].filter(Boolean).join(' '), undefined, true);
      }
      add('上游单号', n.channel_order_no);
      add('选号', n.select_number);
      add('ICCID', n.iccid);
      if (n.ship_status !== undefined) add('发货状态', SHIP_TEXT[Number(n.ship_status)] ?? n.ship_status);
      if (n.active_status !== undefined) add('激活状态', ACTIVE_TEXT[Number(n.active_status)] ?? n.active_status);
      if (n.charge_status !== undefined) add('充值状态', CHARGE_STATUS_TEXT[Number(n.charge_status)] ?? n.charge_status);
      if (n.financial_status !== undefined) add('财务状态', FINANCIAL_STATUS_TEXT[Number(n.financial_status)] ?? n.financial_status);
      if (n.recharge_amount !== undefined && n.recharge_amount !== null) add('首充金额', money(n.recharge_amount));
      add('激活时间', n.activation_time);
      add('失败原因', n.reject_reason || n.remark, 'danger', true);
    }

    return out;
  };

  const load = async () => {
    if (!normalizeIdcardQuery()) return;
    loading.value = true;
    loadError.value = '';
    try {
      const res = await getOrderList({
        page: pagination.current,
        pageSize: pagination.pageSize,
        archived: queryForm.archived,
        status: queryForm.status,
        pushStatus: queryForm.pushStatus,
        shipStatus: queryForm.shipStatus,
        activeStatus: queryForm.activeStatus,
        chargeStatus: queryForm.chargeStatus,
        financialStatus: perm.has('order.finance_view') ? queryForm.financialStatus : undefined,
        payKind: perm.has('order.finance_view') ? queryForm.payKind : undefined,
        payMethod: perm.has('order.finance_view') ? queryForm.payMethod : undefined,
        orderNo: queryForm.orderNo || undefined,
        channelOrderNo: queryForm.channelOrderNo || undefined,
        apiOrderId: queryForm.apiOrderId || undefined,
        receiverPhone: queryForm.receiverPhone || undefined,
        receiverName: queryForm.receiverName || undefined,
        receiverIdcard: queryForm.receiverIdcard || undefined,
        addressKeyword: queryForm.addressKeyword || undefined,
        selectNumber: queryForm.selectNumber || undefined,
        iccid: queryForm.iccid || undefined,
        expressNo: queryForm.expressNo || undefined,
        createIp: queryForm.createIp || undefined,
        productId: queryForm.productId,
        operator: queryForm.operator,
        channelId: perm.has('product.upstream_info_view') ? queryForm.channelId : undefined,
        channelProductCode: perm.has('product.upstream_info_view') ? (queryForm.channelProductCode || undefined) : undefined,
        channelNote: perm.has('product.upstream_info_view') ? (queryForm.channelNote || undefined) : undefined,
        payTxnId: perm.has('order.finance_view') ? (queryForm.payTxnId || undefined) : undefined,
        noteKeyword: queryForm.noteKeyword || undefined,
        source: queryForm.source || undefined,
        productType: queryForm.productType || undefined,
        promoChannelId: queryForm.promoChannelId || undefined,
        promoUserId: queryForm.promoUserId || undefined,
        orderSource: queryForm.orderSource || undefined,
        hasReject: queryForm.hasReject,
        customerMatchStatus: queryForm.customerMatchStatus || undefined,
        createdAtStart: queryForm.dateRange?.[0],
        createdAtEnd: queryForm.dateRange?.[1],
      });
      list.value = res.data.list ?? [];
      badges.value = res.data.badges ?? {};
      total.value = res.data.total ?? 0;
      pagination.total = res.data.total ?? 0;
      selectedKeys.value = [];
    } catch (e: any) {
      loadError.value = e?.message || '加载失败，请稍后重试';
      list.value = [];
      badges.value = {};
      total.value = 0;
      pagination.total = 0;
      selectedKeys.value = [];
    } finally {
      loading.value = false;
    }
  };
  const reload = () => {
    pagination.current = 1;
    load();
  };
  const onPage = (page: number) => {
    pagination.current = page;
    load();
  };
  const onPageSizeChange = (size: number) => {
    pagination.pageSize = size;
    pagination.current = 1;
    load();
  };
  const resetQueryForm = () => {
    Object.assign(queryForm, {
      orderNo: '', channelOrderNo: '', apiOrderId: '', receiverPhone: '', receiverName: '', receiverIdcard: '', addressKeyword: '',
      selectNumber: '', iccid: '', expressNo: '', createIp: '',
      archived: 0,
      status: undefined, pushStatus: undefined, shipStatus: undefined,
      activeStatus: undefined, chargeStatus: undefined,
      financialStatus: undefined, payKind: undefined, payMethod: undefined, productId: undefined, operator: undefined,
      channelId: undefined, channelProductCode: '', channelNote: '', payTxnId: '', noteKeyword: '',
      source: '', productType: undefined, promoChannelId: undefined, promoUserId: undefined, orderSource: undefined, hasReject: undefined, customerMatchStatus: undefined, dateRange: [],
    });
  };
  const resetQuery = () => {
    resetQueryForm();
    reload();
  };
  const applySavedView = (query: Record<string, any>) => {
    resetQueryForm();
    Object.assign(queryForm, query || {});
    reload();
  };
  /** 产品列表单页上限 50：逐页拉全量，避免超过 50 个产品时筛选/重提缺失选项 */
  const fetchAllProducts = async (params: Record<string, any> = {}) => {
    const all: any[] = [];
    for (let page = 1; page <= 100; page += 1) {
      const res = await getProductList({ ...params, page, pageSize: 50 });
      const list = res.data?.list ?? [];
      all.push(...list);
      if (all.length >= Number(res.data?.total ?? 0) || list.length < 50) break;
    }
    return all;
  };
  const loadProductOptions = async () => {
    if (!perm.has('product.view')) return;
    try {
      const all = await fetchAllProducts();
      productOptions.value = all.map((p: any) => ({ label: p.title, value: p.id }));
    } catch {
      /* 忽略 */
    }
  };

  const loadChannelOptions = async () => {
    if (!perm.has('channel.view')) return;
    try {
      const chRes = await getChannels();
      channelOptions.value = (chRes.data.list ?? []).map((c: any) => ({ label: c.name, value: c.id }));
    } catch {
      /* 忽略 */
    }
  };

  // 是否显示"更多"菜单（有任意可用操作）
  const hasActions = (record: OrderRow) =>
    [1, 2, 3, 5].includes(record.status) || true; // 拉黑始终可用

  // 通用复制（clipboard API + execCommand 兜底）
  /** 打开客户管理页并自动展开该客户详情 */
  const openCustomer = (record: OrderRow) => {
    if (!record.customer_id) return;
    window.open(`/manage/customers/list?customer_id=${record.customer_id}`, '_blank');
  };

  const copyText = async (text: any, label: string) => {
    const v = text === null || text === undefined || text === '' ? '' : String(text);
    if (!v) {
      Message.warning(`没有可复制的${label}`);
      return;
    }
    let ok = false;
    try {
      await navigator.clipboard.writeText(v);
      ok = true;
    } catch {
      // 降级：模拟 textarea + execCommand（兼容无焦点/非安全上下文）
      try {
        const ta = document.createElement('textarea');
        ta.value = v;
        ta.style.cssText = 'position:fixed;left:-9999px;top:0;opacity:0';
        document.body.appendChild(ta);
        ta.select();
        ok = document.execCommand('copy');
        document.body.removeChild(ta);
      } catch {
        ok = false;
      }
    }
    if (ok) {
      Message.success(`已复制${label}：${v.length > 24 ? v.slice(0, 24) + '...' : v}`);
    } else {
      Message.error('复制失败，请手动选择复制');
    }
  };

  // 编辑订单（打开编辑抽屉）
  /** 列表接口的金额字段是字符串，InputNumber 需要 number 才能回显 */
  const editNum = (v: unknown): number | undefined => {
    if (v === undefined || v === null || v === '') return undefined;
    const n = Number(v);
    return Number.isFinite(n) ? n : undefined;
  };

  const openEdit = async (record: OrderRow) => {
    await ensureRegionTree();
    editTab.value = 'main';
    editForm.value = {
      id: record.id,
      order_no: record.order_no,
      receiver_name: record.receiver_name,
      receiver_phone: record.receiver_phone,
      receiver_province: record.receiver_province ?? '',
      receiver_city: record.receiver_city ?? '',
      receiver_district: record.receiver_district ?? '',
      receiver_province_code: (record as any).receiver_province_code ?? '',
      receiver_city_code: (record as any).receiver_city_code ?? '',
      receiver_district_code: (record as any).receiver_district_code ?? '',
      receiver_address: record.receiver_address ?? '',
      select_number: record.select_number ?? '',
      receiver_idcard: '',
      status: record.status,
      financial_status: (record as any).financial_status ?? undefined,
      ship_status: (record as any).ship_status ?? undefined,
      active_status: (record as any).active_status ?? undefined,
      charge_status: (record as any).charge_status ?? undefined,
      express_company: (record as any).express_company ?? '',
      express_no: (record as any).express_no ?? '',
      iccid: (record as any).iccid ?? '',
      device_no: (record as any).device_no ?? '',
      isDeviceOrder: (record.productType || (record as any).product_snapshot?.product_type) === 'device',
      commission: editNum((record as any).commission),
      recharge_amount: editNum((record as any).recharge_amount),
      source: (record as any).source ?? '',
      promo_channel_id: (record as any).promoChannelId ?? undefined,
      reject_reason: (record as any).reject_reason ?? '',
      admin_note: record.admin_note ?? '',
    };
    editRegionPath.value = regionPathOf(record as Record<string, any>);
    if (editRegionPath.value.length) applyRegionPath(editRegionPath.value, editForm.value);
    editVisible.value = true;
  };

  const confirmPush = (record: OrderRow) => {
    Modal.confirm({
      title: record.push_count > 0 ? '重新推送上游' : '推送到上游',
      content: `订单 ${record.order_no} 将提交到上游渠道，确认继续？`,
      onOk: () => push(record),
    });
  };
  const confirmCancel = (record: OrderRow) => {
    Modal.confirm({
      title: '置为订单失败',
      content: `确认将订单 ${record.order_no} 置为失败？置为失败后不可恢复。`,
      okButtonProps: { status: 'danger' },
      onOk: () => cancel(record),
    });
  };

  /* ---------------- 关联订单（同手机号 / 同身份证） ---------------- */

  const relatedVisible = ref(false);
  const relatedLoading = ref(false);
  const relatedType = ref<'phone' | 'idcard'>('phone');
  const relatedValue = ref('');
  const relatedList = ref<OrderRow[]>([]);
  const relatedTotal = ref(0);

  /** 当前订单整行浅高亮，避免同一客户多单时看串 */
  const relatedRowClass = (record: OrderRow) => (record.isCurrent ? 'rel-row-current' : '');

  /** 点「N 单」标签：类型与展示值取自当前行，查询条件由后端按订单 id 反查 */
  const openRelated = async (record: OrderRow, type: 'phone' | 'idcard') => {
    relatedType.value = type;
    relatedValue.value = type === 'phone' ? record.receiver_phone : (record.receiverIdcard || '');
    relatedList.value = [];
    relatedTotal.value = 0;
    relatedVisible.value = true;
    relatedLoading.value = true;
    try {
      const res = await getRelatedOrders(record.id, type, { page: 1, pageSize: 50 });
      relatedList.value = res.data.list ?? [];
      relatedTotal.value = res.data.total ?? 0;
    } finally {
      relatedLoading.value = false;
    }
  };

  const followStateLabel = (s: string) => ({
    pending: '未开始', current: '当前', processing: '处理中', done: '已完成',
    skipped: '已跳过', deferred: '延后处理', error: '执行失败',
  } as Record<string, string>)[s] || s;

  const followActionLabel = (a: string) => ({
    start: '启动流程', enter: '进入节点', claim: '认领任务', complete: '完成节点',
    skip: '跳过节点', force: '强行完成', defer: '延后回访', reassign: '转交任务',
    wait: '等待条件', end: '流程结束', error: '执行失败', cancel: '取消流程',
  } as Record<string, string>)[a] || a;

  const loadFollowDetail = async (orderId: number, force = false) => {
    if (!orderId || !perm.has('follow.view')) return;
    if (!force && followLoadedId.value === orderId) return;
    followLoading.value = true;
    try {
      const res = await getFollowDetail(orderId);
      followDetail.value = res.data;
      followLoadedId.value = orderId;
    } catch {
      followDetail.value = null;
    } finally {
      followLoading.value = false;
    }
  };

  const onDetailTabChange = (key: string | number) => {
    if (String(key) === 'follow') loadFollowDetail(currentId.value);
  };

  const goFollowWorkbench = () => {
    const id = currentId.value;
    if (!id) return;
    detailVisible.value = false;
    router.push({ path: '/follow/index', query: { tab: 'workbench', order_id: String(id) } });
  };

  /** 共享详情抽屉加载完成后，把数据同步给页面上的操作弹窗 */
  const onDetailLoaded = (payload: any) => {
    detail.value = payload.order;
    events.value = payload.events ?? [];
    pushes.value = payload.pushes ?? [];
    callbackLogs.value = payload.callbackLogs ?? [];
    logisticsDetail.value = payload.logistics ?? null;
    adminNote.value = String(payload.order?.admin_note ?? '');
  };

  /** 共享详情内的操作按钮 → 订单管理已有的弹窗/流程 */
  const onDetailAction = (action: string, payload?: any) => {
    if (payload && payload.id && payload.order_no) {
      detail.value = payload;
      currentId.value = payload.id;
    }
    switch (action) {
      case 'photo-edit': openPhotoEditor(); break;
      case 'photo-link': copyPhotoLink(); break;
      case 'push-query': openPushQuery(payload); break;
      case 'push-detail': openPushDetail(payload); break;
      case 'refund': openRefund(payload); break;
      case 'express-query': checkExpressFromDetail(); break;
      case 'push': pushCurrent(); break;
      case 'express': openExpressCurrent(); break;
      case 'activate': markActivatedCurrent(); break;
      case 'settle': settleCurrent(); break;
      case 'cancel': cancelCurrent(); break;
      case 'blacklist': blacklistCurrent(payload?.target || 'phone'); break;
      default: break;
    }
  };

  const openDetail = (row: OrderRow) => {
    currentId.value = row.id;
    detailVisible.value = true;
  };

  const refreshDetail = () => detailDrawerRef.value?.reload?.();
  const afterAction = (msg: string) => {
    Message.success(msg);
    load();
    if (detailVisible.value) refreshDetail();
  };

  /**
   * 列表行内查看身份证明文
   *
   * 走 detail?reveal=1（后端会写一条「后台查看身份证明文」事件），
   * 拿到明文后直接把该行单元格替换掉，之后点单元格即复制。
   */
  const revealingId = ref(0);
  const revealRowIdcard = async (record: any) => {
    revealingId.value = record.id;
    try {
      const res = await getOrderDetail(record.id, true);
      const plain = res.data.order.receiver_idcard_plain;
      if (plain) {
        record.receiverIdcard = plain;
        record.idcardRevealed = true;
      }
    } finally {
      revealingId.value = 0;
    }
  };

  const revealIdcard = async () => {
    const res = await getOrderDetail(currentId.value, true);
    if (detail.value) detail.value.receiver_idcard_plain = res.data.order.receiver_idcard_plain;
  };

  const doPush = async (id: number) => {
    try {
      const res = (await pushOrder(id)) as unknown as HttpResponse<null>;
      afterAction(res.msg || '推送成功');
    } catch {
      /* interceptor 提示失败原因 */
    }
  };
  const push = (row: OrderRow) => doPush(row.id);
  const pushCurrent = () => doPush(currentId.value);

  // 保存编辑
  // 打开产品详情弹窗（与产品管理页共用 components/product-detail）
  const openProduct = async (record: OrderRow) => {
    // 产品详情接口需要 product.view；订单查看权限不含产品权限时避免触发 403
    if (!perm.has('product.view')) {
      Message.warning('没有查看产品详情的权限');
      return;
    }
    productVisible.value = true;
    productLoading.value = true;
    productDetail.value = null;
    try {
      const res = await getProductDetail(record.product_id);
      // regionText：可发地区是 6 位码，弹窗要展示名称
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

  /** 拉取目标产品的套餐规格；切换产品后重置规格选择 */
  const loadRepushSpecs = async (productId?: number, preferredId?: number) => {
    repushSpecs.value = [];
    repushForm.value.specId = undefined;
    if (!productId) return;
    try {
      const res = await getProductDetail(Number(productId));
      const specs = Array.isArray(res.data?.specs) ? res.data.specs : [];
      repushSpecs.value = specs;
      const active = specs.filter((s: any) => Number(s.status) === 1);
      const preferred = active.find((s: any) => Number(s.id) === Number(preferredId || 0));
      repushForm.value.specId = preferred ? Number(preferred.id) : (active[0] ? Number(active[0].id) : undefined);
    } catch {
      /* 规格加载失败不阻塞普通产品重提 */
    }
  };

  // 重提（可选产品重新提交上游）
  const openRepush = async (record: OrderRow) => {
    if (record.status === 4) {
      Message.warning('订单已失败，不可重提');
      return;
    }
    const [, detailRes] = await Promise.all([
      ensureRegionTree(),
      getOrderDetail(record.id).catch(() => null),
    ]);
    repushPhotos.value = (detailRes?.data.order.photos ?? {}) as Record<string, any>;
    repushPhotoTokens.value = {};
    repushForm.value = {
      id: record.id,
      order_no: record.order_no,
      productId: record.product_id,
      specId: Number(detailRes?.data.order?.spec_id || 0) || undefined,
      currentTitle: record.product_title,
      receiver_name: record.receiver_name ?? '',
      receiver_phone: record.receiver_phone ?? '',
      receiver_idcard: '',
      maskedIdcard: record.receiverIdcard ?? '',
      receiver_province: record.receiver_province ?? '',
      receiver_city: record.receiver_city ?? '',
      receiver_district: record.receiver_district ?? '',
      receiver_province_code: (record as any).receiver_province_code ?? '',
      receiver_city_code: (record as any).receiver_city_code ?? '',
      receiver_district_code: (record as any).receiver_district_code ?? '',
      receiver_address: record.receiver_address ?? '',
    };
    repushRegionPath.value = regionPathOf(record as Record<string, any>);
    if (repushRegionPath.value.length) applyRegionPath(repushRegionPath.value, repushForm.value);
    repushVisible.value = true;
    void loadRepushSpecs(record.product_id, Number(detailRes?.data.order?.spec_id || 0));
    if (!allProducts.value.length) {
      try {
        const list = await fetchAllProducts({ status: 1 });
        allProducts.value = list
          .filter((p: any) => p.source_type === 2)
          .map((p: any) => ({ ...p, label: `${p.title}（${p.channel_product_code}）`, value: p.id }));
      } catch { /* ignore */ }
    }
    // 当前产品可能已下架（不在 status=1 列表里），单拉详情保证照片要求能显示
    if (!allProducts.value.some((p) => Number(p.value) === Number(record.product_id))) {
      try {
        const res = await getProductDetail(record.product_id);
        const p = res.data;
        allProducts.value = [
          ...allProducts.value,
          { ...p, label: `${p.title}（${p.channel_product_code || '—'}）`, value: p.id },
        ];
      } catch {
        /* 产品已删除时不阻塞重提 */
      }
    }
  };

  /** 切换产品后清空已选照片 token（保留订单已有照片预览），并刷新规格选项 */
  const onRepushProductChange = () => {
    repushPhotoTokens.value = {};
    void loadRepushSpecs(Number(repushForm.value.productId || 0));
  };

  const submitRepush = async () => {
    const f = repushForm.value;
    const name = String(f.receiver_name ?? '').trim();
    const phone = String(f.receiver_phone ?? '').replace(/\D/g, '');
    const address = String(f.receiver_address ?? '').trim();
    if (!name) {
      Message.warning('请填写收件人姓名');
      return;
    }
    if (!/^1\d{10}$/.test(phone)) {
      Message.warning('手机号格式不正确');
      return;
    }
    if (!f.receiver_province || !f.receiver_city) {
      Message.warning('请选择省 / 市 / 区');
      return;
    }
    if (!address) {
      Message.warning('请填写详细地址');
      return;
    }
    if (f.receiver_idcard && !/^\d{17}[\dX]$/i.test(String(f.receiver_idcard).trim())) {
      Message.warning('身份证号应为 18 位');
      return;
    }
    if (repushSpecs.value.length) {
      const activeSpecs = repushSpecs.value.filter((s) => Number(s.status) === 1);
      if (!activeSpecs.length) {
        Message.warning('该产品的套餐规格均已停用，无法重提');
        return;
      }
      if (!Number(f.specId)) {
        Message.warning('请选择套餐规格');
        return;
      }
    }
    const missingPhotos = repushPhotoSlots.value.filter(
      (slot) => slot.required && !slot.file && !repushPhotoTokens.value[slot.key]
    );
    if (missingPhotos.length) {
      Message.warning(`请上传${missingPhotos.map((s) => s.label).join('、')}`);
      return;
    }

    repushSaving.value = true;
    try {
      const photos: Record<string, string> = {};
      Object.keys(repushPhotoTokens.value).forEach((key) => {
        if (repushPhotoTokens.value[key]) photos[key] = repushPhotoTokens.value[key];
      });
      const receiver = {
        receiver_name: name,
        receiver_phone: phone,
        receiver_province: f.receiver_province,
        receiver_city: f.receiver_city,
        receiver_district: f.receiver_district ?? '',
        receiver_province_code: f.receiver_province_code ?? '',
        receiver_city_code: f.receiver_city_code ?? '',
        receiver_district_code: f.receiver_district_code ?? '',
        receiver_address: address,
        ...(f.receiver_idcard ? { receiver_idcard: String(f.receiver_idcard).trim() } : {}),
        ...(Object.keys(photos).length ? { photos } : {}),
      };
      const res = (await pushOrder(f.id, f.productId, receiver, f.specId ? Number(f.specId) : undefined)) as unknown as HttpResponse<null>;
      repushVisible.value = false;
      afterAction(res.msg || '重提成功');
    } catch (e: any) {
      // 推送失败时，收件信息/照片可能已保存到本地；清掉已转正的 token 并刷新
      const meta = e?.data;
      if (meta?.photos_changed?.length) {
        repushPhotoTokens.value = {};
        try {
          const d = await getOrderDetail(f.id);
          repushPhotos.value = d.data.order.photos ?? {};
        } catch {
          /* 忽略刷新失败 */
        }
      }
      load();
    } finally {
      repushSaving.value = false;
    }
  };

  // 备注
  const openNote = (record: OrderRow) => {
    noteForm.value = { id: record.id, order_no: record.order_no, note: record.admin_note ?? '' };
    noteVisible.value = true;
  };

  const submitNote = async () => {
    noteSaving.value = true;
    try {
      await noteOrder(noteForm.value.id, noteForm.value.note);
      Message.success('备注已保存');
      noteVisible.value = false;
      load();
    } catch {
      /* interceptor */
    } finally {
      noteSaving.value = false;
    }
  };

  const submitEdit = async () => {
    if (
      editForm.value.isDeviceOrder
      && Number(editForm.value.ship_status) >= 2
      && !String(editForm.value.device_no || '').trim()
    ) {
      Message.warning('设备订单请填写设备号 / SN 后再发货');
      return;
    }
    editSaving.value = true;
    try {
      const payload: Record<string, any> = { id: editForm.value.id };
      ['receiver_name', 'receiver_phone', 'receiver_province', 'receiver_city',
       'receiver_district', 'receiver_province_code', 'receiver_city_code', 'receiver_district_code',
       'receiver_address', 'select_number', 'admin_note',
       'express_company', 'express_no', 'iccid', 'device_no', 'source', 'promo_channel_id', 'reject_reason'].forEach((k) => {
        payload[k] = editForm.value[k] ?? '';
      });
      ['status', 'financial_status', 'ship_status', 'active_status', 'charge_status'].forEach((k) => {
        if (editForm.value[k] !== undefined && editForm.value[k] !== null) {
          payload[k] = editForm.value[k];
        }
      });
      ['commission', 'recharge_amount'].forEach((k) => {
        if (editForm.value[k] !== undefined && editForm.value[k] !== null) {
          payload[k] = editForm.value[k];
        }
      });
      // 支付信息只读，不再随订单编辑提交
      if (editForm.value.receiver_idcard) {
        payload.receiver_idcard = editForm.value.receiver_idcard;
      }
      const res = await updateOrder(payload);
      if (res.data.changed > 0) {
        Message.success('已更新：' + res.data.fields.join('、'));
      } else {
        Message.info('没有变更');
      }
      editVisible.value = false;
      load();
    } catch {
      /* interceptor */
    } finally {
      editSaving.value = false;
    }
  };

  const saveNote = async () => {
    await noteOrder(currentId.value, adminNote.value);
    afterAction('备注已保存');
  };

  const cancel = async (row: OrderRow) => {
    try {
      await cancelOrder(row.id);
      afterAction('订单已置为失败');
    } catch {
      /* 提示 */
    }
  };
  const cancelCurrent = () => cancelOrder(currentId.value).then(() => afterAction('订单已置为失败'));

  const markActivated = async (row: OrderRow) => {
    await markOrderActivated(row.id);
    afterAction('已标记激活');
  };
  const markActivatedCurrent = () => markOrderActivated(currentId.value).then(() => afterAction('已标记激活'));

  const settleCurrent = () => settleOrder(currentId.value).then(() => afterAction('已置为已结算，订单已完成'));

  const openExpress = (row: OrderRow) => {
    expressForm.id = row.id;
    expressForm.company = row.express_company ?? '';
    expressForm.no = row.express_no ?? '';
    expressForm.deviceNo = (row as any).device_no ?? '';
    expressForm.isDevice = (row.productType || (row as any).product_snapshot?.product_type) === 'device';
    expressForm.deliveryMode = expressForm.isDevice && expressForm.company === '自提/无需物流' ? 'none' : 'express';
    expressVisible.value = true;
  };
  const openExpressCurrent = () => openExpress({
    id: currentId.value,
    express_company: detail.value?.express_company,
    express_no: detail.value?.express_no,
    device_no: detail.value?.device_no,
    productType: detail.value?.productType || detail.value?.product_snapshot?.product_type,
  } as unknown as OrderRow);
  const submitExpress = async () => {
    if (expressForm.isDevice && !expressForm.deviceNo.trim()) {
      Message.warning('请填写设备号 / SN');
      return false;
    }
    const noLogistics = expressForm.isDevice && expressForm.deliveryMode === 'none';
    if (!noLogistics && !expressForm.company.trim()) {
      Message.warning('请选择或填写物流公司');
      return false;
    }
    if (!noLogistics && !expressForm.no.trim()) {
      Message.warning('请填写物流单号');
      return false;
    }
    try {
      await setOrderExpress(
        expressForm.id,
        noLogistics ? '自提/无需物流' : expressForm.company.trim(),
        noLogistics ? '' : expressForm.no.trim(),
        expressForm.isDevice ? expressForm.deviceNo.trim() : undefined,
        noLogistics ? 'none' : 'express',
      );
      afterAction(noLogistics ? '已确认发货（自提/无需物流）' : '物流已保存');
      return true;
    } catch {
      return false;
    }
  };

  // ---- 材料照片修改 / 客户上传链接 ----

  /** 静默刷新详情（不打开抽屉），用于列表标签进入弹窗后保存 */
  const refreshPhotoData = async () => {
    if (!currentId.value) return;
    try {
      const res = await getOrderDetail(currentId.value);
      detail.value = res.data.order;
      events.value = res.data.events ?? [];
      pushes.value = res.data.pushes ?? [];
      callbackLogs.value = res.data.callbackLogs ?? [];
    } catch {
      /* 静默：下一次操作会重新拉取 */
    }
  };

  const openPhotoEditor = async () => {
    if (!detail.value?.id) return;
    photoTokens.value = {};
    photoResultMsg.value = '';
    photoResultType.value = 'success';
    photoLinkUrl.value = '';
    photoLinkExpiresAt.value = String(detail.value.photoLinkExpiresAt ?? '');
    photoVisible.value = true;
    try {
      const res = await getOrderPhotoLink(detail.value.id, false);
      photoLinkUrl.value = res.data.url;
      photoLinkExpiresAt.value = res.data.expires_at;
    } catch (e: any) {
      Message.error(e?.message || '客户上传链接获取失败');
    }
  };

  /**
   * 列表里点「待传照片」直接开修改弹窗
   *
   * 弹窗依赖 detail（要展示已有照片、提交时用 detail.id），
   * 所以从列表进来时先拉一次详情再开窗；不打开详情抽屉。
   */
  const openResendFor = async (record: any) => {
    if (detail.value?.id !== record.id) {
      currentId.value = record.id;
      try {
        const res = await getOrderDetail(record.id);
        detail.value = res.data.order;
        events.value = res.data.events ?? [];
        pushes.value = res.data.pushes ?? [];
        callbackLogs.value = res.data.callbackLogs ?? [];
      } catch (e: any) {
        Message.error(e?.message || '订单详情加载失败');
        return;
      }
    }
    await openPhotoEditor();
  };

  /** 是否展示「待传照片」标记：上游状态文字命中 + 订单未终态 */
  const needPhoto = (record: any) => {
    const statusText = String(record.upstream_status_text ?? '');
    return (statusText.includes('待传照片')
      || statusText.includes('待上传照片')
      || statusText.includes('待证件上传')
      || statusText.includes('待上传证件'))
      && ![3, 4, 6].includes(Number(record.status));
  };

  const makePhotoUploader = (key: string) => {
    return (option: RequestOption): UploadRequest => {
      uploadOrderPhoto(option.fileItem!.file as File)
        .then((res) => {
          photoTokens.value = { ...photoTokens.value, [key]: res.data.token };
          Message.success(`${photoLabel(key)} 已选择`);
          option.onSuccess(res.data);
        })
        .catch((e) => {
          option.onError(e);
          Message.error(e?.message || '照片上传失败');
        });
      return { abort: () => undefined };
    };
  };

  const makeRepushPhotoUploader = (key: string) => {
    return (option: RequestOption): UploadRequest => {
      uploadOrderPhoto(option.fileItem!.file as File)
        .then((res) => {
          repushPhotoTokens.value = { ...repushPhotoTokens.value, [key]: res.data.token };
          Message.success(`${photoLabel(key)} 已选择`);
          option.onSuccess(res.data);
        })
        .catch((e) => {
          option.onError(e);
          Message.error(e?.message || '照片上传失败');
        });
      return { abort: () => undefined };
    };
  };

  const submitPhotoEdit = async () => {
    const id = Number(detail.value?.id ?? 0);
    if (!id) return;
    if (Object.keys(photoTokens.value).length === 0) {
      Message.warning('请先选择要修改的照片');
      return;
    }

    photoSaving.value = true;
    photoResultMsg.value = '';
    try {
      const res = await resendOrderPhotos(id, photoTokens.value);
      photoTokens.value = {};
      const { upstream_synced: synced, upstream_msg: msg } = res.data;

      if (synced === true) {
        photoVisible.value = false;
        Message.success('照片已修改并同步上游');
        await refreshPhotoData();
        load();
      } else if (synced === false) {
        photoResultType.value = 'warning';
        photoResultMsg.value = `照片已保存本地，但${msg}。可点「仅同步上游」重试。`;
        Message.warning('照片已保存本地，上游同步失败');
        await refreshPhotoData();
        load();
      } else {
        photoVisible.value = false;
        Message.success(`照片已保存本地（${msg}）`);
        await refreshPhotoData();
        load();
      }
    } catch (e: any) {
      Message.error(e?.message || '照片保存失败');
    } finally {
      photoSaving.value = false;
    }
  };

  /** 不换图，只把当前照片重新同步上游（上次失败后重试） */
  const syncCurrentPhotos = async () => {
    const id = Number(detail.value?.id ?? 0);
    if (!id) return;
    photoSaving.value = true;
    photoResultMsg.value = '';
    try {
      const res = await resendOrderPhotos(id, {}, true);
      if (res.data.upstream_synced === true) {
        Message.success('照片已同步上游');
        photoResultMsg.value = '';
        photoVisible.value = false;
        await refreshPhotoData();
      } else if (res.data.upstream_synced === false) {
        photoResultType.value = 'warning';
        photoResultMsg.value = res.data.upstream_msg || '上游同步失败';
        Message.warning('上游同步失败');
      } else {
        photoResultType.value = 'success';
        photoResultMsg.value = res.data.upstream_msg || '该订单不需要同步上游';
        Message.info(photoResultMsg.value);
      }
    } catch (e: any) {
      Message.error(e?.message || '同步失败');
    } finally {
      photoSaving.value = false;
    }
  };

  const copyPhotoLink = async () => {
    if (!photoLinkUrl.value && detail.value?.id) {
      try {
        const res = await getOrderPhotoLink(detail.value.id, false);
        photoLinkUrl.value = res.data.url;
        photoLinkExpiresAt.value = res.data.expires_at;
      } catch (e: any) {
        Message.error(e?.message || '链接获取失败');
        return;
      }
    }
    if (photoLinkUrl.value) {
      await copyText(photoLinkUrl.value, '上传链接');
    }
  };

  const regeneratePhotoLink = () => {
    const id = Number(detail.value?.id ?? 0);
    if (!id) return;
    Modal.confirm({
      title: '重新生成客户上传链接',
      content: '重新生成后，之前发给客户的链接会立即失效。确认继续？',
      okButtonProps: { status: 'danger' },
      onOk: async () => {
        try {
          const res = await getOrderPhotoLink(id, true);
          photoLinkUrl.value = res.data.url;
          photoLinkExpiresAt.value = res.data.expires_at;
          Message.success('已重新生成，旧链接已失效');
        } catch (e: any) {
          Message.error(e?.message || '重新生成失败');
        }
      },
    });
  };

  /** 销售渠道下拉（无 sales.view 权限时静默失败，不影响订单页） */
  const loadSalesOptions = async () => {
    try {
      const res = await getSalesAll();
      salesOptions.value = res.data.list.map((x) => ({ label: x.label, value: x.id }));
    } catch {
      /* 权限不足或无渠道时忽略 */
    }
  };

  /** 归属人下拉（无 admin.view 权限时静默失败） */
  const loadOwnerOptions = async () => {
    try {
      const all: any[] = [];
      for (let page = 1; page <= 100; page += 1) {
        const res: any = await getAdminList({ page, pageSize: 100 });
        const rows = res.data?.list ?? [];
        all.push(...rows);
        if (all.length >= Number(res.data?.total ?? 0) || rows.length < 100) break;
      }
      ownerFilterOptions.value = all
        .filter((u) => u.status === 1)
        .map((u) => ({ label: u.name || u.username, value: u.id }));
    } catch {
      /* 无 admin.view 权限时忽略 */
    }
  };

  onMounted(() => {
    // 右下角新订单卡片跳转过来时按订单号定位
    if (route.query.orderNo) queryForm.orderNo = String(route.query.orderNo);
    // 区划数据：产品详情弹窗要展示可发地区名称（6 位码 → 名称）
    ensureRegionTree();
    load();
    loadProductOptions();
    loadChannelOptions();
    if (perm.has('sales.view') || perm.has('sales.view.all')) loadSalesOptions();
    if (perm.has('admin.view')) loadOwnerOptions();
  });

  watch(
    () => route.query.orderNo,
    (v) => {
      if (!v) return;
      queryForm.orderNo = String(v);
      load();
    }
  );
</script>

<script lang="ts">
  export default { name: 'OrderList' };
</script>

<style scoped lang="less">


  // ===== 订单详情抽屉 =====

  /* 标题：订单号 + 主状态 + 下单时间 */
  .od-title {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .od-no {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 15px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  }

  .od-title-sub {
    color: var(--color-text-3);
    font-size: 12px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  }

  /* 状态总览：全抽屉唯一的状态展示区 */
  .od-status {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px 22px;
    padding: 2px 0 14px;
    border-bottom: 1px solid var(--color-border-1);
  }

  .od-status-item {
    display: flex;
    align-items: center;
    gap: 6px;
  }

  .od-label {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    white-space: nowrap;
  }

  /* 字段网格：标签在上、值在下，比 descriptions 的边框表格更透气 */
  .od-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 1px;
    overflow: visible;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 6px;

    &.is-2 {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    &.is-4 {
      grid-template-columns: repeat(4, minmax(0, 1fr));
    }
  }

  .od-cell {
    display: flex;
    min-width: 0;
    min-height: 58px;
    flex-direction: column;
    gap: 3px;
    padding: 9px 12px;
    background: var(--color-bg-2);
    /* 内阴影描边：空槽位不会露出灰底 */
    box-shadow: inset 0 0 0 1px var(--color-border-1);

    &.is-wide {
      grid-column: 1 / -1;
    }

    &.is-span2 {
      grid-column: span 2;
    }
  }

  .od-value {
    min-height: 20px;
    color: var(--color-text-1);
    font-size: 13px;
    line-height: 20px;
    white-space: normal;
    word-break: break-word;

    &.is-wrap {
      word-break: break-all;
    }
  }

  .od-link {
    margin-left: 6px;
    font-size: 12px;
  }

  .od-section-title {
    margin-top: 4px;
    color: var(--color-text-2);
    font-weight: 600;
    font-size: 13px;

    &::before {
      display: inline-block;
      width: 3px;
      height: 12px;
      margin-right: 7px;
      vertical-align: -1px;
      background: rgb(var(--arcoblue-6));
      border-radius: 2px;
      content: '';
    }
  }

  .od-pane {
    display: flex;
    flex-direction: column;
    gap: 10px;
    max-height: calc(100vh - 340px);
    padding-right: 4px;
    overflow-y: auto;
  }

  /* 超出高度时只滚动，禁止压缩网格/字段，否则身份证等行会被裁掉 */
  .od-pane > * {
    flex: 0 0 auto;
  }

  /* 产品摘要卡：标题 + 标签 + 下单时售价 */
  .od-product {
    display: flex;
    align-items: center;
    gap: 16px;
    padding: 12px 14px;
    background: linear-gradient(105deg, rgba(var(--arcoblue-6), 0.06), transparent 70%);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
  }

  .od-product-main {
    flex: 1;
    min-width: 0;
  }

  .od-product-title {
    overflow: hidden;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 14px;
    line-height: 22px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .od-product-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 6px;
  }

  .od-product-price {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 2px;
    flex: 0 0 auto;
  }

  .od-free {
    color: rgb(var(--green-6));
    font-weight: 600;
    font-size: 15px;
  }

  .od-hint {
    color: var(--color-text-3);
    font-size: 12px;
  }

  /* 佣金后面的「月返 / 秒返」跟在金额同一行，留点间距 */
  .od-value .od-hint {
    margin-left: 6px;
  }

  .od-refund {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
  }

  .od-alert {
    margin-top: 2px;
  }

  .detail-tabs {
    margin-top: 4px;

    :deep(.arco-tabs-content) {
      padding-top: 14px;
    }
  }

  .od-section-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-top: 4px;

    .od-section-title {
      margin-top: 0;
    }
  }

  .photo-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
  }

  .photo-item {
    text-align: center;
  }

  .photo-label {
    margin-top: 6px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .photo-req {
    margin-left: 2px;
    color: rgb(var(--red-6));
  }

  .photo-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    width: 110px;
    height: 82px;
    gap: 4px;
    color: var(--color-text-4);
    font-size: 11px;
    background: var(--color-fill-2);
    border: 1px dashed var(--color-border-2);
    border-radius: 6px;
  }

  .photo-edit-list {
    display: flex;
    flex-direction: column;
  }

  .photo-edit-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 12px 0;
    border-bottom: 1px solid var(--color-border-1);

    &:last-child {
      border-bottom: none;
    }
  }

  .photo-edit-info {
    flex: 1;
    min-width: 0;
  }

  .photo-edit-title {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 13px;
    line-height: 20px;
  }

  .photo-edit-op {
    display: flex;
    align-items: center;
    gap: 10px;
    flex: 0 0 auto;
  }

  .photo-edit-empty {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 72px;
    height: 54px;
    color: var(--color-text-4);
    font-size: 11px;
    background: var(--color-fill-2);
    border: 1px dashed var(--color-border-2);
    border-radius: 6px;
  }

  .photo-link-box {
    padding: 12px 14px;
    background: var(--color-fill-1);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
  }

  .photo-link-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 10px;
  }

  .photo-link-title {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 13px;
    line-height: 20px;
  }

  .photo-link-input {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
  }

  .photo-modal-footer {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 18px;
  }

  .event-timeline {
    padding-right: 8px;
  }

  .event-head {
    display: flex;
    align-items: flex-start;
    gap: 8px;
  }

  .event-title {
    flex: 0 1 auto;
    min-width: 0;
    color: var(--color-text-1);
    font-size: 13px;
    line-height: 20px;
  }

  .event-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-top: 4px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  .event-operator {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    color: var(--color-text-2);
  }

  .event-avatar {
    display: inline-flex;
    width: 18px;
    height: 18px;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: rgba(var(--arcoblue-6), 0.1);
    color: rgb(var(--arcoblue-6));
    font-size: 10px;
    font-weight: 600;
    line-height: 18px;

    &.is-system {
      background: var(--color-fill-2);
      color: var(--color-text-3);
    }
  }

  .event-time {
    flex: 0 0 auto;
    margin-left: auto;
    margin-top: 2px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    white-space: nowrap;
  }

  .event-head .arco-tag {
    flex: 0 0 auto;
    margin-top: 2px;
  }

  .event-detail {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
    gap: 5px 22px;
    margin-top: 6px;
    padding: 8px 11px;
    background: var(--color-fill-1);
    border-radius: 5px;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 18px;
  }

  .event-detail-row {
    display: flex;
    min-width: 0;
    gap: 4px;
  }

  .event-detail-row.is-block {
    grid-column: 1 / -1;
  }

  .event-detail-label {
    flex: 0 0 auto;
    color: var(--color-text-3);
  }

  .event-detail-value {
    min-width: 0;
    color: var(--color-text-1);
    word-break: break-word;
  }

  .event-detail-value.is-ok {
    color: rgb(var(--green-6));
  }

  .event-detail-value.is-danger {
    color: rgb(var(--red-6));
  }

  /* 回调原文：默认折叠，避免时间线被 JSON 撑爆 */
  .push-code,
  .callback-json {
    max-height: 320px;
    margin: 8px 0 0;
    padding: 10px 12px;
    overflow: auto;
    color: var(--color-text-2);
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 11.5px;
    line-height: 17px;
    white-space: pre-wrap;
    word-break: break-all;
    background: var(--color-fill-1);
    border-radius: 6px;
  }

  .callback-card {
    padding: 12px;
    margin-bottom: 10px;
    background: var(--color-fill-1);
    border: 1px solid var(--color-border-2);
    border-radius: 6px;
  }

  .callback-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  .callback-card .callback-json {
    background: var(--color-bg-2);
  }

  .callback-response {
    margin-top: 8px;
  }

  /* ===== 推送详情弹窗 ===== */
  .push-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 12px;
  }

  .push-section-title {
    margin: 12px 0 6px;
    color: var(--color-text-2);
    font-weight: 600;
    font-size: 13px;
  }

  .push-code {
    margin-top: 0;
    max-height: 260px;
  }

  /* ===== 手动查单 ===== */
  .query-value {
    font-size: 13px;
    word-break: break-all;
  }

  .query-changed {
    color: rgb(var(--orange-6));
    font-weight: 600;
  }

  .query-raw {
    margin-top: 12px;
  }

  .query-raw-block + .query-raw-block {
    margin-top: 10px;
  }

  .query-raw-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 12px;
    color: var(--color-text-3);
  }

  .query-raw-pre {
    max-height: 240px;
    margin: 6px 0 0;
    padding: 10px 12px;
    overflow: auto;
    border-radius: 6px;
    background: var(--color-fill-1);
    color: var(--color-text-1);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
    line-height: 1.6;
    white-space: pre-wrap;
    word-break: break-all;
  }

  .query-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 16px;
  }

  .detail-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    padding: 12px 0 0;
    margin-top: 16px;
    border-top: 1px solid var(--color-border-1);
  }

  /* ===== 订单详情 → 订单跟进 ===== */
  .follow-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;

    .od-section-title { margin: 0; }
  }

  .follow-instance {
    margin-bottom: 12px;
    padding: 14px;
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
    padding: 7px 10px;
    border-radius: 6px;
    background: var(--color-fill-1);
    color: var(--color-text-2);
    font-size: 12px;

    b { color: var(--color-text-1); }
  }

  .follow-steps {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 12px;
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

  .follow-step.is-deferred .follow-dot {
    border-color: rgb(var(--orange-6));
    color: rgb(var(--orange-6));
  }

  .follow-step.is-error .follow-dot {
    border-color: rgb(var(--red-6));
    background: rgb(var(--red-6));
    color: #fff;
  }

  .follow-step-title {
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 19px;
  }

  .follow-step.is-current .follow-step-title {
    color: rgb(var(--arcoblue-6));
    font-weight: 500;
  }

  .follow-step-meta {
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 17px;
  }

  .follow-logs {
    margin-top: 16px;
  }

  .follow-log {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 6px 0;
    border-bottom: 1px dashed var(--color-border-1);
    color: var(--color-text-3);
    font-size: 11px;
  }

  .follow-log-action {
    flex: 0 0 auto;
    color: var(--color-text-2);
    font-weight: 500;
  }

  .follow-log-name { flex: 0 0 auto; }
  .follow-log-time { margin-left: auto; white-space: nowrap; }

  // ===== 操作按钮（参考极团：彩色胶囊）=====
  .op-btn {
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

  // 绿色（详情类）
  .op-green {
    color: rgb(var(--green-6)) !important;
    background: rgba(var(--green-6), 0.09) !important;

    &:hover {
      color: rgb(var(--green-7)) !important;
      background: rgba(var(--green-6), 0.16) !important;
    }
  }

  // 退款按钮（支付金额后面）
  .cell-row > .refund-btn,
  .refund-btn {
    flex: 0 0 auto !important;
    width: auto !important;
    height: 20px !important;
    padding: 0 6px !important;
    margin-left: 6px;
    font-size: 11px !important;
    line-height: 20px !important;
    border-radius: 3px;
  }

  // 查询按钮（在网 / 物流轨迹，单元格内小胶囊）
  // 注意：.cell-row > :last-child 会命中按钮，需更高优先级覆盖 flex
  .cell-row > .op-query,
  .op-query {
    flex: 0 0 auto !important;
    width: auto !important;
    min-width: 0 !important;
    height: 20px !important;
    padding: 0 6px !important;
    margin-left: 4px;
    color: rgb(var(--arcoblue-6)) !important;
    font-size: 11px !important;
    line-height: 20px !important;
    background: rgba(var(--arcoblue-6), 0.1) !important;
    border: none !important;
    border-radius: 3px;

    &:hover {
      background: rgba(var(--arcoblue-6), 0.2) !important;
    }
  }

  // 查询结果弹窗
  .query-result {
    padding: 4px 0;
  }

  .qr-row {
    display: flex;
    align-items: center;
    padding: 8px 0;
    font-size: 13px;
    border-bottom: 1px solid var(--color-border-1);

    &:last-child {
      border-bottom: none;
    }
  }

  .qr-label {
    width: 84px;
    color: var(--color-text-3);
  }

  .express-modal-title {
    display: flex;
    width: 100%;
    align-items: center;
    gap: 8px;
    padding-right: 24px;
  }

  .express-modal-title .arco-btn {
    margin-left: auto;
  }

  .express-panel {
    padding: 2px 0 4px;
  }

  .express-summary {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 16px 18px;
    border: 1px solid var(--color-border-1);
    border-radius: 10px;
    background: linear-gradient(135deg, rgba(var(--arcoblue-6), 0.08), rgba(var(--arcoblue-6), 0.02) 60%, var(--color-bg-2));
  }

  .express-summary-main {
    display: flex;
    min-width: 0;
    align-items: center;
    gap: 12px;
  }

  .express-logo-box {
    display: flex;
    flex: 0 0 48px;
    width: 48px;
    height: 48px;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    background: #fff;
    border: 1px solid var(--color-border-1);
    border-radius: 10px;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
  }

  .express-logo {
    width: 36px;
    height: 36px;
    object-fit: contain;
  }

  .express-logo-fallback {
    display: flex;
    width: 36px;
    height: 36px;
    align-items: center;
    justify-content: center;
    border-radius: 8px;
    background: rgba(var(--arcoblue-6), 0.1);
    color: rgb(var(--arcoblue-6));
    font-size: 18px;
    font-weight: 600;
  }

  .express-summary-info {
    min-width: 0;
  }

  .express-company-name {
    color: var(--color-text-1);
    font-size: 16px;
    font-weight: 600;
    line-height: 22px;
  }

  .express-number-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-top: 3px;
  }

  .express-number {
    color: var(--color-text-2);
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 12.5px;
    letter-spacing: 0.2px;
  }

  .express-copy {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    padding: 0;
    color: rgb(var(--arcoblue-6));
    background: transparent;
    border: 0;
    font-size: 11.5px;
    cursor: pointer;
  }

  .express-copy:hover {
    opacity: 0.75;
  }

  .express-summary-side {
    flex: 0 0 auto;
    text-align: right;
  }

  .express-count b {
    color: var(--color-text-1);
    font-size: 24px;
    font-weight: 600;
    line-height: 28px;
  }

  .express-count span {
    margin-left: 4px;
    color: var(--color-text-3);
    font-size: 11px;
  }

  .express-update {
    display: block;
    margin-top: 2px;
    color: var(--color-text-3);
    font-size: 11px;
    white-space: nowrap;
  }

  .express-section-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin: 18px 0 10px;
  }

  .express-section-title {
    position: relative;
    padding-left: 10px;
    color: var(--color-text-2);
    font-size: 13px;
    font-weight: 600;
  }

  .express-section-title::before {
    position: absolute;
    top: 50%;
    left: 0;
    width: 3px;
    height: 13px;
    background: rgb(var(--arcoblue-6));
    border-radius: 2px;
    content: '';
    transform: translateY(-50%);
  }

  .express-section-sub {
    color: var(--color-text-3);
    font-size: 11px;
  }

  .express-traces {
    max-height: 46vh;
    padding-right: 4px;
    overflow-y: auto;
  }

  .express-trace {
    position: relative;
    display: flex;
    gap: 10px;
  }

  .express-trace:not(:last-child) {
    padding-bottom: 10px;
  }

  .express-trace-axis {
    position: relative;
    display: flex;
    flex: 0 0 10px;
    justify-content: center;
    padding-top: 14px;
  }

  .express-trace-axis::after {
    position: absolute;
    top: 24px;
    bottom: -2px;
    left: 50%;
    width: 1px;
    background: var(--color-border-2);
    content: '';
    transform: translateX(-50%);
  }

  .express-trace:last-child .express-trace-axis::after {
    display: none;
  }

  .express-trace-dot {
    position: relative;
    z-index: 1;
    width: 8px;
    height: 8px;
    background: var(--color-fill-3);
    border-radius: 50%;
    box-shadow: 0 0 0 3px var(--color-bg-2);
  }

  .express-trace.is-latest .express-trace-dot {
    background: rgb(var(--green-6));
    box-shadow: 0 0 0 3px rgba(var(--green-6), 0.14);
  }

  .express-trace-body {
    flex: 1;
    min-width: 0;
    padding: 10px 12px;
    background: var(--color-fill-1);
    border: 1px solid transparent;
    border-radius: 8px;
  }

  .express-trace.is-latest .express-trace-body {
    background: rgba(var(--green-6), 0.06);
    border-color: rgba(var(--green-6), 0.16);
  }

  .express-trace-meta {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 4px;
  }

  .express-trace-time {
    color: var(--color-text-3);
    font-size: 11.5px;
  }

  .express-trace-text {
    color: var(--color-text-1);
    font-size: 13px;
    line-height: 20px;
    white-space: normal;
    word-break: break-word;
  }

  .express-source {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    margin-top: 12px;
    color: var(--color-text-3);
    font-size: 11px;
    text-align: center;
    flex-wrap: wrap;
  }

  .express-source-icon {
    font-size: 12px;
  }

  .express-source-hint {
    margin-left: 6px;
    color: var(--color-text-4);
  }

  // 灰色（更多/次要）
  .op-gray {
    color: rgb(var(--gray-9)) !important;
    background: var(--color-fill-2) !important;

    &:hover {
      color: rgb(var(--gray-10)) !important;
      background: var(--color-fill-3) !important;
    }
  }

  // 红色（危险操作）
  .op-danger-btn {
    color: rgb(var(--red-6)) !important;
    background: rgba(var(--red-6), 0.09) !important;

    &:hover {
      color: rgb(var(--red-7)) !important;
      background: rgba(var(--red-6), 0.16) !important;
    }
  }

  .op-primary {
    font-weight: 500;
  }

  .op-danger {
    color: rgb(var(--red-6));
  }

  // 垂直排列的操作按钮
  // ===== 分组单元格（标签: 值 多行） =====
  // 表头：强制左对齐，与单元格 label 起点一致
  :deep(.arco-table-th) {
    padding: 12px 16px !important;

    .arco-table-cell,
    .arco-table-cell-align-center,
    .arco-table-cell-align-left {
      display: block !important;
      padding: 0 !important;
      text-align: left !important;
    }

    .arco-table-th-item-title {
      display: inline !important;
      width: auto !important;
      text-align: left !important;
    }
  }

  .cell-group {
    display: flex;
    flex-direction: column;
    gap: 5px;
    padding: 0;
    text-align: left;
  }

  .cell-row {
    display: flex;
    gap: 6px;
    align-items: baseline;
    font-size: 13px;
    line-height: 18px;
    color: var(--color-text-1);
    white-space: nowrap;   // 默认不换行
    overflow: hidden;
  }

  // 备注列允许换行（仅该列）
  // 产品类型：统一纯文本，格式「电信｜号卡」「联通｜宽带」
  .pt-text {
    color: var(--color-text-1);
  }

  // 订单来源：用户蓝 / 渠道橙，纯文字双色区分（不用标签）
  .src-user {
    color: rgb(var(--arcoblue-6));
    font-weight: 500;
  }

  .src-channel {
    color: rgb(var(--orange-6));
    font-weight: 500;
  }

  .src-sep {
    margin: 0 3px;
    color: var(--color-text-3);
  }

  .src-unmatched {
    color: rgb(var(--gold-6));
  }

  .src-code {
    margin-left: 3px;
    color: var(--color-text-3);
    font-size: 11px;
    font-family: Menlo, Consolas, monospace;
  }

  /* 行政区划编码：弱化的等宽小字，跟在地区名后面 */
  .region-code {
    margin-left: 8px;
    padding: 1px 6px;
    color: var(--color-text-3);
    font-size: 11px;
    font-family: Menlo, Consolas, monospace;
    background: var(--color-fill-1);
    border-radius: 3px;
    cursor: help;
  }

  .need-photo-alert {
  margin: 0 0 12px;
  font-size: 12.5px;
}

.need-photo-tag {
  cursor: pointer;
  font-weight: 500;

  &:hover { opacity: 0.82; }
}

.cell-row.is-note {
    white-space: normal;
    word-break: break-all;
    line-height: 17px;
  }

  // 可点击复制的字段
  .copyable {
    cursor: copy;
    border-bottom: 1px dashed transparent;
    transition: border-color 0.2s;

    &:hover {
      border-bottom-color: var(--color-text-4);
    }
  }

  .cell-dim {
    color: var(--color-text-3);
    font-size: 12px;
    white-space: nowrap;
  }

  .cell-label {
    flex-shrink: 0;
    width: 58px;
    color: var(--color-text-3);
    font-size: 12px;
    white-space: nowrap;
  }

  /* 关联订单数标签：跟在手机号 / 身份证后面，点击查看关联订单 */
  .rel-badge {
    flex-shrink: 0;
    padding: 0 6px;
    color: rgb(var(--arcoblue-6));
    font-size: 11px;
    line-height: 16px;
    white-space: nowrap;
    background: rgba(var(--arcoblue-6), 0.09);
    border-radius: 8px;
    cursor: pointer;
    transition: background 0.2s;

    &:hover {
      background: rgba(var(--arcoblue-6), 0.16);
    }
  }

  // 值列：完整显示不省略（时间/单号等不能截断）
  .cell-row > :last-child {
    flex: 1;
    min-width: 0;
    overflow: visible;
    white-space: nowrap;
  }

  // 标签类（a-tag）不需要 flex:1 撑满
  .cell-row > .arco-tag {
    flex: 0 0 auto;
  }

  // 关联单数标签同理，否则会被 .cell-row > :last-child 拉成一条通栏色块
  .cell-row > .rel-badge {
    flex: 0 0 auto;
  }

  // 只有内部备注这类长文本才允许省略
  .cell-row.is-note > :last-child {
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .op-actions {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 4px;

    .op-btn {
      width: 100%;
      height: 26px;
      min-height: 26px;
      margin: 0 !important;
      padding: 0 6px;
      font-size: 12px;
      letter-spacing: 0.5px;
      line-height: 26px;
    }
  }

  // 操作列单元格
  :deep(.arco-table-td:last-child) {
    padding: 10px 8px;
  }

  // 橙色（重提）
  .op-orange {
    color: #ff7d00 !important;
    background: rgba(255, 125, 0, 0.09) !important;

    &:hover {
      color: #d96a00 !important;
      background: rgba(255, 125, 0, 0.18) !important;
    }
  }

  // 禁用态按钮（保持占位，避免行内按钮数量不一致）
  .op-disabled {
    color: rgb(var(--gray-4)) !important;
    background: var(--color-fill-1) !important;
    cursor: not-allowed;
  }

  // 按钮组间距
  :deep(.arco-table-td) .arco-space {
    flex-wrap: nowrap;
    gap: 6px !important;
  }


  // 操作列内 space 紧凑排布
  :deep(.arco-table-td) .arco-space {
    flex-wrap: nowrap;
  }

  // ===== 单元格排版优化：统一行高与对齐 =====
  :deep(.arco-table-td) {
    vertical-align: middle;
    padding: 10px 16px;
    word-break: keep-all; // 数字/单号不折行

    // 内层 cell 去掉重复 padding（外层 td 已提供 16px）
    > .arco-table-cell {
      padding: 0 !important;
    }

    .arco-table-td-content {
      padding: 0 !important;
    }

    // 双行单元格主次文本
    .cell-title {
      margin: 0;
      color: var(--color-text-1);
      font-size: 13px;
      line-height: 20px;
    }

    /* 身份证「查看」链接：跟在打码值后面，不抢视觉 */
  .idcard-reveal {
    margin-left: 4px;
    font-size: 12px;
  }

  .cell-sub {
      margin-top: 2px;
      color: var(--color-text-3);
      font-size: 12px;
      line-height: 17px;
    }
  }

  // 表头居中对齐操作列 / 状态类列
  :deep(.arco-table-th) {
    font-weight: 500;
  }

  .product-desc {
    color: var(--color-text-2);
    font-size: 13px;
    line-height: 1.7;
    white-space: pre-wrap;
  }

  .repush-hint {
    margin-top: -8px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .edit-modal-body {
    max-height: calc(100vh - 240px);
    padding-right: 4px;
    overflow-y: auto;
  }

  .edit-tabs :deep(.arco-tabs-content) {
    min-height: 360px;
    padding-top: 18px;
  }

  .edit-tabs :deep(.arco-tabs-tab) {
    padding: 8px 0;
  }

  /* 第一个 Tab 与表单左边界对齐（Arco 默认给每个 Tab 16px 左右外边距） */
  .edit-tabs :deep(.arco-tabs-tab:first-child) {
    margin-left: 0;
  }

  .region-code-box {
    display: flex;
    align-items: center;
    gap: 10px;
    height: 32px;
    padding: 0 10px;
    overflow-x: auto;
    white-space: nowrap;
    border-radius: 4px;
    background: var(--color-fill-1);
    color: var(--color-text-2);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
    line-height: 32px;
  }

  .region-code-box span {
    flex: 0 0 auto;
  }

  .note-ellipsis {
    display: block;
    overflow: hidden;
    max-width: 160px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .nowrap {
    white-space: nowrap;
  }
  .order-toolbar {
    flex-wrap: nowrap;
    margin-bottom: 12px;
  }

  .batch-bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-bottom: 12px;
    padding: 8px 12px;
    background: rgba(var(--arcoblue-6), 0.06);
    border: 1px solid rgba(var(--arcoblue-6), 0.18);
    border-radius: 6px;
  }

  .batch-count {
    color: var(--color-text-2);
    font-size: 13px;
  }

  .batch-count b {
    color: rgb(var(--arcoblue-6));
    font-size: 15px;
  }

  .batch-hint {
    color: rgb(var(--orange-6));
    font-size: 12px;
  }

  .purge-summary {
    color: var(--color-text-2);
    font-size: 14px;
    line-height: 22px;
  }

  .purge-summary b {
    color: rgb(var(--green-6));
    font-size: 18px;
  }

  .purge-stats {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 8px;
    margin-top: 12px;
  }

  .purge-stat {
    display: flex;
    flex-direction: column;
    min-width: 0;
    padding: 8px 10px;
    background: var(--color-fill-1);
    border-radius: 6px;
  }

  .purge-stat span {
    overflow: hidden;
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 16px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .purge-stat b {
    color: var(--color-text-1);
    font-size: 18px;
    font-weight: 600;
    line-height: 24px;
  }

  .purge-stat em {
    overflow: hidden;
    color: var(--color-text-3);
    font-size: 10px;
    font-style: normal;
    line-height: 14px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .purge-stat.is-zero b {
    color: var(--color-text-4);
    font-weight: 400;
  }

  .purge-warning {
    margin-top: 12px;

    :deep(.arco-alert-content) {
      line-height: 20px;
    }
  }

  .purge-confirm-input {
    margin-top: 12px;
  }

  .purge-footer {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 16px;
  }

  .status-chips-col {
    min-width: 0;
    overflow-x: auto;
    scrollbar-width: none;

    &::-webkit-scrollbar {
      display: none;
    }
  }

  .status-chips {
    display: flex;
    width: max-content;
    min-width: 100%;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
  }

  .status-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 32px;
    padding: 0 12px;
    border: 0;
    border-radius: 16px;
    outline: none;
    background: var(--color-fill-2);
    color: var(--color-text-2);
    font-family: inherit;
    font-size: 13px;
    line-height: 1;
    white-space: nowrap;
    cursor: pointer;
    user-select: none;
    transition: color 0.2s, background 0.2s, box-shadow 0.2s;

    i {
      display: block;
      width: 6px;
      height: 6px;
      border-radius: 50%;
    }

    b {
      color: var(--color-text-1);
      font-weight: 600;
      font-variant-numeric: tabular-nums;
    }

    &:hover {
      color: rgb(var(--arcoblue-6));
      background: rgba(var(--arcoblue-6), 0.06);

      b { color: rgb(var(--arcoblue-6)); }
    }

    &.is-active {
      color: rgb(var(--arcoblue-6));
      background: rgba(var(--arcoblue-6), 0.1);
      box-shadow: inset 0 0 0 1px rgba(var(--arcoblue-6), 0.18);

      b { color: rgb(var(--arcoblue-6)); }
    }
  }

  .toolbar-right {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 8px;
    padding-left: 12px;
  }

  @media (max-width: 1200px) {
    .status-chips {
      gap: 6px;
    }

    .status-chip {
      gap: 5px;
      padding: 0 9px;
    }
  }

  /* 常规 / 详细 视图切换：分段控件，与工具栏按钮同高 */
  .view-switch {
    display: inline-flex;
    align-items: center;
    box-sizing: border-box;
    height: 32px;
    padding: 2px;
    background: var(--color-fill-2);
    border-radius: 4px;

    .vs-btn {
      height: 28px;
      padding: 0 12px;
      border: 0;
      border-radius: 3px;
      background: transparent;
      color: var(--color-text-2);
      font-size: 13px;
      line-height: 28px;
      cursor: pointer;
      transition: background-color 0.15s, color 0.15s, box-shadow 0.15s;

      &:hover { color: rgb(var(--arcoblue-6)); }

      &.is-active {
        background: var(--color-bg-2);
        color: rgb(var(--arcoblue-6));
        font-weight: 500;
        box-shadow: 0 1px 2px rgba(0, 0, 0, 0.08);
      }
    }
  }

  /* 视图切换放到分页行最左侧，页码仍靠右 */
  .pager-view-switch {
    flex-shrink: 0;
    margin-right: 12px;
  }
  .general-card :deep(.arco-table-pagination) {
    flex-wrap: wrap;
    row-gap: 8px;
    .arco-pagination { margin-left: auto; }
  }

  /* 常规模式：一行一个字段，内容完整显示（换行不截断） */
  .compact-table {
    /* 自适应列宽：忽略列上的固定 width，按内容自动撑开；整体横向滚动 */
    :deep(.arco-table-element) {
      width: max-content !important;
      min-width: 100% !important;
      table-layout: auto !important;
    }

    :deep(col) {
      width: auto !important;
      min-width: 0 !important;
      max-width: none !important;
    }

    /* 勾选列保持固定窄列，其余列全部按内容自适应 */
    :deep(col:first-child) {
      width: 56px !important;
      min-width: 56px !important;
      max-width: 56px !important;
    }

    :deep(.arco-table-content) {
      overflow-x: auto;
      overflow-y: hidden;
    }

    :deep(.arco-table-td),
    :deep(.arco-table-th) {
      padding: 8px 12px;
      white-space: nowrap;
    }

    :deep(.arco-table-cell) {
      overflow: hidden;
      white-space: nowrap;
    }

    /*
      勾选列对齐：项目全局有「表头对齐」规则会给 th 的 cell 加
      padding:12px 16px + display:block + text-align:left（均带 !important），
      这里必须用同级 !important 覆盖，否则表头勾选框和行内差 5px。
    */
    :deep(.arco-table-th:first-child) {
      padding: 0 !important;
    }

    :deep(.arco-table-th:first-child .arco-table-cell),
    :deep(.arco-table-td:first-child .arco-table-cell) {
      display: flex !important;
      align-items: center;
      justify-content: center;
      width: 100% !important;
      padding: 0 !important;
      text-align: center !important;
    }

    .c-cell {
      display: block;
      min-width: 0;
      min-height: 22px;
      line-height: 22px;
      white-space: nowrap;
    }

    .c-cell > * {
      margin-right: 6px;
      vertical-align: middle;
    }

    .c-cell > *:last-child {
      margin-right: 0;
    }

    /* 常规模式全部单行显示：列宽由内容自动撑开，不换行 */
    .c-cell .note-ellipsis,
    .c-cell .addr-ellipsis {
      display: inline;
      max-width: none;
      white-space: nowrap;
      overflow: visible;
      text-overflow: clip;
      line-height: 22px;
    }

    /* 操作列一行显示（详细模式仍保持纵向，遵循项目规范） */
    .c-actions {
      flex-direction: row;
      flex-wrap: nowrap;
      gap: 4px;
      justify-content: center;

      .op-btn {
        width: auto;
        padding: 0 7px;
      }
    }

    /* 常规模式操作列：4 个按钮一行，单元格内边距略收，避免被裁 */
    .c-actions-tight {
      gap: 3px;
    }
  }
  .action-icon {
    display: flex;
    align-items: center;
    margin-left: 12px;
    color: var(--color-text-2);
    cursor: pointer;

    &:hover { color: rgb(var(--arcoblue-6)); }
  }
  .order-no {
    display: inline-block;
    white-space: nowrap;
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 12px;
  }

  .product-desc {
    color: var(--color-text-2);
    font-size: 13px;
    line-height: 1.7;
    white-space: pre-wrap;
  }

  .repush-hint {
    margin-top: -8px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .note-ellipsis {
    display: block;
    overflow: hidden;
    max-width: 160px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .nowrap { white-space: nowrap; }
  .page-tabs {
    margin-bottom: 4px;
  }
  .cell-sub { font-size: 12px; color: var(--color-text-3); }
  .cell-title { font-weight: 500; color: var(--color-text-1); }
  .cell-reject { color: rgb(var(--red-6)); font-size: 12px; }

  // 佣金 / 支付金额统一红色（与产品列表、销售渠道保持一致）
  .price {
    color: rgb(var(--red-6));
    font-weight: 500;
    white-space: nowrap;
  }

  /* ===== 关联订单弹窗 ===== */
  .rel-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 12px;
  }

  .rel-value {
    color: var(--color-text-1);
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 13px;
    white-space: nowrap;
  }

  .rel-total {
    color: var(--color-text-2);
    font-size: 12px;
  }

  .rel-more {
    color: var(--color-text-3);
    font-size: 12px;
  }

  /* 当前订单整行高亮 */
  :deep(.rel-row-current .arco-table-td) {
    background: rgba(var(--arcoblue-6), 0.06);
  }

  /* 物流订阅状态标签（点击看完整轨迹） */
  .logistics-tag {
    margin-left: 6px;
    cursor: pointer;
    user-select: none;
    transition: opacity 0.15s;

    &:hover { opacity: 0.78; }
  }
</style>
