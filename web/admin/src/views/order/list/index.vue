<template>
  <div class="container">
    <Breadcrumb :items="['menu.orders']" />
    <a-card class="general-card">
      <QueryFilter
        :model="queryForm"
        :items="queryItems"
        @search="reload"
        @reset="resetQuery"
      />
      <a-divider style="margin: 4px 0 12px 0" />
      <a-row style="margin-bottom: 12px">
        <a-col :span="24" style="display: flex; align-items: center; justify-content: end">
          <a-button v-if="perm.has('order.refund')" style="margin-right: 8px" @click="$router.push('/orders/refunds')">
            <template #icon><icon-file /></template>
            退款申请
          </a-button>
          <a-button v-if="perm.has('order.export')" :loading="exporting" @click="exportCsv">
            <template #icon><icon-download /></template>
            导出 CSV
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
      <a-table
        :data="list"
        :loading="loading"
        row-key="id"
        :pagination="pagination"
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
                  <a-tooltip v-if="record.reject_reason" :content="record.reject_reason">
                    <a-tag :color="statusColor(record.status)" size="small">{{ record.statusText }}</a-tag>
                  </a-tooltip>
                  <a-tag v-else :color="statusColor(record.status)" size="small">{{ record.statusText }}</a-tag>
                </div>
                <div class="cell-row">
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
                <div class="cell-row">
                  <span class="cell-label">结算规则</span>
                  <span v-if="record.commission" class="price">
                    {{ record.rebateText || '' }}¥{{ moneyText(record.commission) }}
                  </span>
                  <span v-else class="cell-dim">--</span>
                </div>
                <div class="cell-row">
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
                <div class="cell-row">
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
                <div class="cell-row">
                  <span class="cell-label">证件号码</span>
                  <!-- 默认打码；点「查看」调 detail?reveal=1 拿明文，会写审计日志 -->
                  <span
                    class="cell-mono"
                    :class="{ copyable: record.idcardRevealed }"
                    @click="record.idcardRevealed && copyText(record.receiverIdcard, '身份证')"
                  >
                    {{ record.receiverIdcard || '—' }}
                    <a-link
                      v-if="record.receiverIdcard && !record.idcardRevealed"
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
                <div class="cell-row">
                  <span class="cell-label">推送状态</span>
                  <a-tag :color="record.push_status === 1 ? 'arcoblue' : record.push_status === 2 ? 'red' : 'gray'">
                    {{ record.pushText }}<span v-if="record.push_count > 1">×{{ record.push_count }}</span>
                  </a-tag>
                </div>
                <div class="cell-row">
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
                <div class="cell-row">
                  <span class="cell-label">激活状态</span>
                  <a-tag :color="record.active_status === 2 ? 'green' : 'gray'">{{ record.activeText || '--' }}</a-tag>
                </div>
                <div class="cell-row">
                  <span class="cell-label">激活时间</span>
                  <span class="nowrap">{{ record.activation_time || '--' }}</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">充值状态</span>
                  <span>
                    <a-tag :color="record.charge_status === 2 ? 'green' : 'gray'">{{ record.chargeText || '--' }}</a-tag>
                    <span v-if="record.charge_status === 2 && record.recharge_amount" class="price">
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

          <a-table-column title="支付信息" :width="240" align="center">
            <template #cell="{ record }">
              <div class="cell-group">
                <div class="cell-row">
                  <span class="cell-label">支付状态</span>
                  <a-tag :color="record.pay_status === 1 ? 'green' : record.pay_status === 2 ? 'orange' : record.pay_status === 3 ? 'red' : 'gray'">
                    {{ record.payText || '待支付' }}
                  </a-tag>
                </div>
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
                <div class="cell-row is-note">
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
                <a-button v-if="perm.has('order.push')" size="mini" class="op-btn op-orange" @click="openRepush(record)">重提</a-button>
                <a-button v-if="perm.has('order.note')" size="mini" class="op-btn op-gray" @click="openNote(record)">备注</a-button>
              </div>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-card>

    <!-- 产品详情弹窗（只读；与产品管理页共用同一组件） -->
    <ProductDetail v-model:visible="productVisible" :product="productDetail" :loading="productLoading" />

    <!-- 订单详情抽屉 -->
    <a-drawer v-model:visible="detailVisible" width="900px" :footer="false">
      <template #title>
        <div class="od-title">
          <span class="od-no">{{ detail?.order_no || '订单详情' }}</span>
          <span v-if="detail" class="od-title-sub">{{ detail.created_at }}</span>
        </div>
      </template>

      <a-spin :loading="detailLoading" style="width: 100%">
        <template v-if="detail">
          <!--
            状态总览：整个抽屉里**唯一**展示状态的地方。
            下面各 Tab 只放明细字段，不再重复「推送状态 / 支付状态 / 发货状态」，
            避免同一个值在标题、KPI 条、多个 Tab 里反复出现。
          -->
          <div class="od-status">
            <div class="od-status-item">
              <span class="od-label">主状态</span>
              <a-tag size="small" :color="statusColor(detail.status)">{{ detail.statusText }}</a-tag>
            </div>
            <div class="od-status-item">
              <span class="od-label">推送</span>
              <a-tag size="small" :color="detail.push_status === 1 ? 'arcoblue' : detail.push_status === 2 ? 'red' : 'gray'">
                {{ pushTextOf(detail) }}
              </a-tag>
            </div>
            <div class="od-status-item">
              <span class="od-label">号码</span>
              <a-tag size="small" :color="detail.number_status === 3 ? 'green' : detail.number_status === 2 ? 'arcoblue' : 'gray'">
                {{ detail.numberText || '未选号' }}
              </a-tag>
            </div>
            <div class="od-status-item">
              <span class="od-label">发货</span>
              <a-tag size="small" :color="detail.ship_status === 3 ? 'green' : detail.ship_status === 2 ? 'arcoblue' : 'gray'">
                {{ detail.ship_status ? shipTextOf(detail) : '未发货' }}
              </a-tag>
            </div>
            <div class="od-status-item">
              <span class="od-label">激活</span>
              <a-tag size="small" :color="detail.active_status === 2 ? 'green' : 'gray'">
                {{ detail.active_status ? activeTextOf(detail) : '未激活' }}
              </a-tag>
            </div>
            <div class="od-status-item">
              <span class="od-label">支付</span>
              <a-tag size="small" :color="detail.pay_status === 1 ? 'green' : detail.pay_status === 2 ? 'orange' : detail.pay_status === 3 ? 'red' : 'gray'">
                {{ detail.payText || '待支付' }}
              </a-tag>
            </div>
            <div class="od-status-item">
              <span class="od-label">财务</span>
              <a-tag size="small" :color="detail.financial_status === 2 ? 'green' : detail.financial_status === 4 ? 'red' : 'gray'">
                {{ detail.financialText || '未结算' }}
              </a-tag>
            </div>
          </div>

          <a-tabs v-model:active-key="detailTab" type="line" class="detail-tabs" @change="onDetailTabChange">
            <!-- ============ 1. 客户信息 ============ -->
            <a-tab-pane key="customer" title="客户信息">
              <div class="od-pane">
                <div class="od-section-title">收件人</div>
                <div class="od-grid">
                  <div class="od-cell">
                    <span class="od-label">姓名</span>
                    <span class="od-value">{{ detail.receiver_name || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">手机号</span>
                    <span class="od-value mono copyable" @click="copyText(detail.receiver_phone, '手机号')">{{ detail.receiver_phone || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">选号</span>
                    <span class="od-value mono">{{ detail.select_number || '—' }}</span>
                  </div>
                  <div class="od-cell is-wide">
                    <span class="od-label">身份证</span>
                    <span class="od-value mono">
                      {{ detail.receiver_idcard_plain || detail.receiver_idcard_masked || '—' }}
                      <a-link
                        v-if="!detail.receiver_idcard_plain && detail.receiver_idcard_masked"
                        class="od-link"
                        @click="revealIdcard"
                      >查看明文</a-link>
                      <a-link
                        v-else-if="detail.receiver_idcard_plain"
                        class="od-link"
                        @click="copyText(detail.receiver_idcard_plain, '身份证')"
                      >复制</a-link>
                    </span>
                  </div>
                </div>

                <div class="od-section-title">收货地址</div>
                <div class="od-grid">
                  <div class="od-cell is-span2">
                    <span class="od-label">省 / 市 / 区</span>
                    <span class="od-value">
                      {{ [detail.receiver_province, detail.receiver_city, detail.receiver_district].filter(Boolean).join(' ') || '—' }}
                    </span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">行政区划编码</span>
                    <span class="od-value mono">{{ regionCodes(detail) }}</span>
                  </div>
                  <div class="od-cell is-wide">
                    <span class="od-label">详细地址</span>
                    <span class="od-value is-wrap">{{ detail.receiver_address || '—' }}</span>
                  </div>
                </div>

                <div class="od-section-title">订单来源</div>
                <div class="od-grid">
                  <div class="od-cell">
                    <span class="od-label">推广用户</span>
                    <span class="od-value">
                      <template v-if="detail.promo_user_name">
                        <span class="src-user">{{ detail.promo_user_name }}</span>
                        <span v-if="detail.promo_user_code" class="src-code">{{ detail.promo_user_code }}</span>
                      </template>
                      <template v-else>—</template>
                    </span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">销售渠道</span>
                    <span class="od-value">
                      <span v-if="detail.promo_channel_name" class="src-channel">{{ detail.promo_channel_name }}</span>
                      <template v-else>—</template>
                    </span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">来源标识</span>
                    <span class="od-value mono">
                      <template v-if="detail.source">
                        <span :class="{ 'src-unmatched': !detail.promo_channel_name }">
                          {{ detail.promo_channel_name ? detail.source : `未匹配 ${detail.source}` }}
                        </span>
                      </template>
                      <template v-else>—</template>
                    </span>
                  </div>
                </div>

                <div class="od-section-title">下单环境</div>
                <div class="od-grid">
                  <div class="od-cell">
                    <span class="od-label">下单 IP</span>
                    <span class="od-value mono">{{ detail.create_ip || '—' }}</span>
                  </div>
                  <div class="od-cell is-span2">
                    <span class="od-label">下单 UA</span>
                    <span class="od-value is-wrap">{{ detail.create_ua || '—' }}</span>
                  </div>
                </div>

                <template v-if="photoSlots.length">
                  <div class="od-section-head">
                    <div class="od-section-title">材料照片</div>
                    <a-space :size="8">
                      <a-button v-if="perm.has('order.resend_photo')" size="small" type="primary" @click="openPhotoEditor">修改照片</a-button>
                      <a-button v-if="perm.has('order.resend_photo')" size="small" @click="copyPhotoLink">复制上传链接</a-button>
                    </a-space>
                  </div>
                  <div class="photo-grid">
                    <div v-for="slot in photoSlots" :key="slot.key" class="photo-item">
                      <a-image
                        v-if="slot.file"
                        :src="slot.file"
                        width="110"
                        height="82"
                        fit="cover"
                        :preview="true"
                      />
                      <div v-else class="photo-empty">
                        <icon-image :size="22" />
                        <span>待上传</span>
                      </div>
                      <div class="photo-label">
                        {{ slot.label }}<span v-if="slot.required" class="photo-req">*</span>
                      </div>
                    </div>
                  </div>
                </template>
              </div>
            </a-tab-pane>

            <!-- ============ 2. 产品与推送 ============ -->
            <a-tab-pane key="product" title="产品与推送">
              <div class="od-pane">
                <div class="od-product">
                  <div class="od-product-main">
                    <div class="od-product-title">{{ detail.product_snapshot?.title || '—' }}</div>
                    <div class="od-product-tags">
                      <a-tag size="small" :color="operatorColor(detail.product_snapshot?.operator)">
                        {{ operatorText(detail.product_snapshot?.operator) || '—' }}
                      </a-tag>
                      <a-tag size="small" :color="detailIsBroadband ? 'purple' : 'arcoblue'">
                        {{ detailIsBroadband ? '宽带' : '号卡' }}
                      </a-tag>
                      <a-tag size="small" color="orange">{{ rebateLabel(detail.rebate_type) }}</a-tag>
                    </div>
                  </div>
                  <div class="od-product-price">
                    <span class="od-label">下单时售价</span>
                    <span v-if="Number(detail.product_snapshot?.sale_price) > 0" class="price">
                      ¥{{ moneyText(detail.product_snapshot.sale_price) }}
                    </span>
                    <span v-else class="od-free">免费</span>
                  </div>
                </div>

                <div class="od-grid is-4">
                  <div class="od-cell">
                    <span class="od-label">月租</span>
                    <span class="od-value">{{ snapMonthly(detail) }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">{{ detailIsBroadband ? '宽带速率' : '通用流量' }}</span>
                    <span class="od-value">{{ snapGeneral(detail) }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">{{ detailIsBroadband ? '附加说明' : '定向流量' }}</span>
                    <span class="od-value">{{ snapDirectional(detail) }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">通话</span>
                    <span class="od-value">{{ snapVoice(detail) }}</span>
                  </div>
                </div>
                <div class="od-grid">
                  <div class="od-cell">
                    <span class="od-label">合约期</span>
                    <span class="od-value">{{ detail.product_snapshot?.contract_period || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">配送方式</span>
                    <span class="od-value">{{ detail.product_snapshot?.delivery_method || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">产品 ID</span>
                    <span class="od-value mono">#{{ detail.product_id }}</span>
                  </div>
                </div>

                <div class="od-section-title">上游推送</div>
                <div class="od-grid is-4">
                  <div class="od-cell">
                    <span class="od-label">上游渠道</span>
                    <span class="od-value">{{ detail.channelName || '本地产品' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">上游产品编码</span>
                    <span class="od-value mono">{{ detail.channelProductCode || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">上游单号</span>
                    <span
                      class="od-value mono"
                      :class="{ copyable: !!detail.channel_order_no }"
                      @click="detail.channel_order_no && copyText(detail.channel_order_no, '上游单号')"
                    >{{ detail.channel_order_no || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">提交上游时间</span>
                    <span class="od-value">{{ detail.submitted_at || '—' }}</span>
                  </div>
                </div>

                <a-alert v-if="detail.reject_reason" type="error" class="od-alert">
                  异常原因：{{ detail.reject_reason }}
                </a-alert>

                <template v-if="pushes.length">
                  <div class="od-section-title">推送记录（{{ pushes.length }} 次）</div>
                  <a-table :data="pushes" :pagination="false" size="small" :bordered="false">
                    <template #columns>
                      <a-table-column title="#" :width="50">
                        <template #cell="{ record }">{{ record.push_no }}</template>
                      </a-table-column>
                      <a-table-column title="系统订单号（提交上游）" :width="200">
                        <template #cell="{ record }">
                          <span class="mono">{{ record.api_order_id }}</span>
                        </template>
                      </a-table-column>
                      <a-table-column title="状态" :width="90">
                        <template #cell="{ record }">
                          <a-tag size="small" :color="record.status === 1 ? 'green' : record.status === 2 ? 'red' : 'gray'">
                            {{ record.status === 1 ? '成功' : record.status === 2 ? '失败' : '待推' }}
                          </a-tag>
                        </template>
                      </a-table-column>
                      <a-table-column title="时间" :width="160">
                        <template #cell="{ record }">
                          <span class="nowrap">{{ record.pushed_at || '-' }}</span>
                        </template>
                      </a-table-column>
                      <a-table-column title="失败原因">
                        <template #cell="{ record }">{{ record.error_msg || '-' }}</template>
                      </a-table-column>
                      <a-table-column title="操作" :width="130">
                        <template #cell="{ record }">
                          <a-space :size="10">
                            <a-link v-if="detail?.channelCapabilities?.query && perm.has('order.push')" @click="openPushQuery(record)">查单</a-link>
                            <a-link @click="openPushDetail(record)">详情</a-link>
                          </a-space>
                        </template>
                      </a-table-column>
                    </template>
                  </a-table>
                </template>
              </div>
            </a-tab-pane>

            <!-- ============ 3. 上游回调记录 ============ -->
            <a-tab-pane key="callback" title="回调记录">
              <div class="od-pane">
                <div class="od-section-title">上游回调记录（{{ callbackLogs.length }} 条）</div>
                <p class="od-hint">展示最近 30 条入站回调；请求参数已脱敏，仅用于排查上游状态为何未落库。</p>
                <div v-for="log in callbackLogs" :key="log.id" class="callback-card">
                  <div class="callback-head">
                    <span class="cell-mono">{{ log.created_at }}</span>
                    <a-tag size="small" color="arcoblue">{{ log.api_path }}</a-tag>
                    <span class="cell-sub">IP {{ log.source_ip || '-' }}</span>
                    <a-button size="mini" type="text" @click="copyText(prettyJson(log.request), '回调请求')">复制请求</a-button>
                  </div>
                  <pre class="callback-json">{{ prettyJson(log.request) }}</pre>
                  <div v-if="log.response" class="callback-response">
                    <span class="od-section-title">上游应答</span>
                    <pre class="callback-json">{{ prettyJson(log.response) }}</pre>
                  </div>
                </div>
                <a-empty v-if="!callbackLogs.length" description="暂无上游回调记录" />
              </div>
            </a-tab-pane>

            <!-- ============ 4. 履约与结算 ============ -->
            <a-tab-pane key="fulfill" title="履约与结算">
              <div class="od-pane">
                <div class="od-section-title">物流与激活</div>
                <div class="od-grid">
                  <div class="od-cell">
                    <span class="od-label">物流公司</span>
                    <span class="od-value">{{ detail.express_company || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">物流单号</span>
                    <span
                      class="od-value mono"
                      :class="{ copyable: !!detail.express_no }"
                      @click="detail.express_no && copyText(detail.express_no, '物流单号')"
                    >{{ detail.express_no || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">物流轨迹</span>
                    <span class="od-value">
                      <a-tooltip
                        v-if="logisticsDetail?.logistics_status || logisticsDetail?.sub_status || logisticsDetail?.statusText === '订阅失败'"
                        content="点击查看完整物流轨迹"
                      >
                        <a-tag
                          size="small"
                          :color="logisticsDetail?.statusColor || 'arcoblue'"
                          class="logistics-tag"
                          @click="checkExpressFromDetail"
                        >{{ logisticsDetail?.statusText }}</a-tag>
                      </a-tooltip>
                      <a-button
                        v-else-if="detail.express_no"
                        size="mini"
                        class="op-btn op-query"
                        @click="checkExpressFromDetail"
                      >查询轨迹</a-button>
                      <span v-else>—</span>
                    </span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">ICCID</span>
                    <span
                      class="od-value mono"
                      :class="{ copyable: !!detail.iccid }"
                      @click="detail.iccid && copyText(detail.iccid, 'ICCID')"
                    >{{ detail.iccid || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">发货时间</span>
                    <span class="od-value">{{ detail.completed_at || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">激活时间</span>
                    <span class="od-value">{{ detail.activation_time || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">首充金额</span>
                    <span v-if="detail.recharge_amount" class="od-value price">¥{{ moneyText(detail.recharge_amount) }}</span>
                    <span v-else class="od-value">—</span>
                  </div>
                  <div v-if="detail.financial_reason" class="od-cell is-wide">
                    <span class="od-label">财务原因</span>
                    <span class="od-value is-wrap">{{ detail.financial_reason }}</span>
                  </div>
                </div>

                <div class="od-section-title">结算与支付</div>
                <div class="od-grid">
                  <div class="od-cell">
                    <span class="od-label">佣金</span>
                    <span class="od-value">
                      <span class="price">¥{{ moneyText(detail.commission) }}</span>
                      <span class="od-hint">{{ rebateLabel(detail.rebate_type) }}</span>
                    </span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">支付金额</span>
                    <span class="od-value price">¥{{ moneyText(detail.pay_amount) }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">支付方式</span>
                    <span class="od-value">{{ detail.payMethodText || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">支付时间</span>
                    <span class="od-value">{{ detail.pay_time || '—' }}</span>
                  </div>
                  <div class="od-cell is-span2">
                    <span class="od-label">支付单号</span>
                    <span
                      class="od-value mono is-wrap"
                      :class="{ copyable: !!detail.pay_transaction_id }"
                      @click="detail.pay_transaction_id && copyText(detail.pay_transaction_id, '支付单号')"
                    >{{ detail.pay_transaction_id || '—' }}</span>
                  </div>
                </div>

                <div v-if="detail.pay_status === 1 && Number(detail.pay_amount) > 0" class="od-refund">
                  <a-button v-if="perm.has('order.refund')" status="danger" size="small" @click="openRefund(detail)">发起退款</a-button>
                  <span class="od-hint">原路退回客户支付账户；全额退款后支付状态变为「已退款」</span>
                </div>
              </div>
            </a-tab-pane>

            <!-- ============ 5. 订单跟进 ============ -->
            <a-tab-pane v-if="perm.has('follow.view')" key="follow" title="订单跟进">
              <div class="od-pane">
                <div class="follow-head">
                  <div class="od-section-title">跟进流程</div>
                  <a-space :size="8">
                    <a-button size="mini" :loading="followLoading" @click="loadFollowDetail(currentId)">刷新</a-button>
                    <a-button size="mini" type="primary" @click="goFollowWorkbench">去工作台处理</a-button>
                  </a-space>
                </div>

                <a-spin :loading="followLoading" style="width: 100%">
                  <template v-if="followDetail && followDetail.flows.length">
                    <div v-for="f in followDetail.flows" :key="f.id" class="follow-instance">
                      <div class="follow-instance-head">
                        <div>
                          <b>{{ f.flow_name }}</b>
                          <span class="follow-version">v{{ f.flow_version }}</span>
                        </div>
                        <a-tag :color="f.status === 1 ? 'arcoblue' : f.status === 2 ? 'green' : 'gray'" size="small">
                          {{ f.statusText }}
                        </a-tag>
                      </div>
                      <div class="follow-current">当前节点：<b>{{ f.current_node_title || '—' }}</b></div>
                      <div class="follow-steps">
                        <div
                          v-for="(st, idx) in f.steps"
                          :key="st.key"
                          class="follow-step"
                          :class="`is-${st.state}`"
                        >
                          <span class="follow-dot">{{ st.state === 'done' ? '✓' : idx + 1 }}</span>
                          <div class="follow-step-body">
                            <div class="follow-step-title">{{ st.title }}</div>
                            <div class="follow-step-meta">
                              {{ st.runStatusText || followStateLabel(st.state) }}
                              <template v-if="st.due_at"> · 截止 {{ st.due_at }}</template>
                              <template v-if="st.next_at"> · 回访 {{ st.next_at }}</template>
                            </div>
                          </div>
                        </div>
                      </div>
                    </div>

                    <div v-if="followDetail.logs.length" class="follow-logs">
                      <div class="od-section-title">最近跟进记录</div>
                      <div v-for="log in followDetail.logs.slice(0, 8)" :key="log.id" class="follow-log">
                        <span class="follow-log-action">{{ followActionLabel(log.action_type) }}</span>
                        <span class="follow-log-name">{{ log.operator_name || 'system' }}</span>
                        <span class="follow-log-time">{{ log.created_at }}</span>
                      </div>
                    </div>
                  </template>
                  <a-empty v-else-if="!followLoading" description="该订单还没有启动跟进流程">
                    <a-button size="small" type="primary" @click="goFollowWorkbench">去订单跟进处理</a-button>
                  </a-empty>
                </a-spin>
              </div>
            </a-tab-pane>

            <!-- ============ 6. 备注与时间线 ============ -->
            <a-tab-pane key="timeline" title="备注与时间线">
              <div class="od-pane">
                <div class="od-section-title">内部备注</div>
                <a-textarea
                  v-model="adminNote"
                  :auto-size="{ minRows: 3, maxRows: 6 }"
                  :style="{ minHeight: '76px' }"
                  :disabled="!perm.has('order.note')"
                  placeholder="仅后台可见，如客户特殊要求、沟通记录等"
                />
                <div v-if="perm.has('order.note')">
                  <a-button size="small" class="mt8" type="primary" @click="saveNote">保存备注</a-button>
                </div>

                <div class="od-section-title">操作时间线（{{ events.length }} 条）</div>
                <a-timeline class="event-timeline">
                  <a-timeline-item v-for="ev in events" :key="ev.id" :dot-color="eventDotColor(ev.type)">
                    <div class="event-head">
                      <div class="event-title">{{ ev.title }}</div>
                      <a-tag size="small" :color="eventTypeColor(ev.type)">{{ eventTypeLabel(ev.type) }}</a-tag>
                      <span class="event-time">{{ ev.created_at }}</span>
                    </div>
                    <div class="event-meta">
                      <span class="event-operator">
                        <span class="event-avatar" :class="{ 'is-system': isSystemOperator(ev.operator) }">
                          {{ operatorInitial(ev.operator) }}
                        </span>
                        操作人：{{ operatorLabel(ev.operator) }}
                      </span>
                    </div>
                    <div v-if="eventDetails(ev).length" class="event-detail">
                      <div
                        v-for="(d, di) in eventDetails(ev)"
                        :key="di"
                        class="event-detail-row"
                        :class="{ 'is-block': d.block }"
                      >
                        <span class="event-detail-label">{{ d.label }}：</span>
                        <span class="event-detail-value" :class="d.tone ? `is-${d.tone}` : ''">{{ d.value }}</span>
                      </div>
                    </div>
                  </a-timeline-item>
                </a-timeline>
                <a-empty v-if="!events.length" description="暂无事件记录" />
              </div>
            </a-tab-pane>
          </a-tabs>

          <!-- 上游要求补传照片时的醒目提示（极团「待传照片」/号易「待证件上传」） -->
          <a-alert
            v-if="['待传照片', '待上传照片', '待证件上传', '待上传证件'].some((s) => String(detail?.upstream_status_text || '').includes(s))"
            type="warning"
            class="need-photo-alert"
          >
            上游要求补传材料照片（状态：{{ detail.upstream_status_text }}），请到「客户信息 → 材料照片」点「修改照片」重新上传
          </a-alert>

          <!-- 操作按钮区（固定在底部） -->
          <div class="detail-actions">
            <a-button v-if="[1, 5].includes(detail.status) && perm.has('order.push')" type="primary" @click="pushCurrent">
              {{ detail.push_count > 0 ? '重推上游' : '推送上游' }}
            </a-button>
            <a-button v-if="[2, 3].includes(detail.status) && perm.has('order.express')" @click="openExpressCurrent">填物流</a-button>
            <a-button v-if="[2, 3].includes(detail.status) && perm.has('order.activate')" @click="markActivatedCurrent">标记已激活</a-button>
            <a-popconfirm v-if="[1, 2, 5].includes(detail.status) && perm.has('order.cancel')" content="确认将该订单置为失败？置为失败后不可恢复。" @ok="cancelCurrent">
              <a-button status="danger">置为订单失败</a-button>
            </a-popconfirm>
            <a-dropdown v-if="perm.has('order.blacklist')" trigger="click">
              <a-button status="warning">拉黑客户</a-button>
              <template #content>
                <a-doption @click="blacklistCurrent('phone')">拉黑手机号</a-doption>
                <a-doption @click="blacklistCurrent('idcard')">拉黑身份证</a-doption>
              </template>
            </a-dropdown>
          </div>
        </template>
      </a-spin>
    </a-drawer>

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
          <a-table-column title="佣金" :width="70">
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
          <!-- 收件信息 -->
          <a-tab-pane key="receiver" title="收件信息">
            <a-form :model="editForm" layout="vertical">
              <a-row :gutter="16">
                <a-col :span="8">
                  <a-form-item label="收件人姓名">
                    <a-input v-model="editForm.receiver_name" :max-length="50" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="手机号">
                    <a-input v-model="editForm.receiver_phone" maxlength="11" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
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

          <!-- 订单与结算 -->
          <a-tab-pane key="order" title="订单与结算">
            <a-form :model="editForm" layout="vertical">
              <a-row :gutter="16">
                <a-col :span="8">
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
                <a-col :span="8">
                  <a-form-item label="号码状态">
                    <a-select v-model="editForm.number_status" allow-clear>
                      <a-option :value="1">未激活</a-option>
                      <a-option :value="2">已激活</a-option>
                      <a-option :value="3">激活且充值</a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
                <a-col :span="8">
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
                <a-col :span="8">
                  <a-form-item label="佣金（元）">
                    <a-input-number v-model="editForm.commission" :precision="2" :min="0" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="首充金额（元）">
                    <a-input-number v-model="editForm.recharge_amount" :precision="2" :min="0" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="销售渠道">
                    <a-select v-model="editForm.promo_channel_id" placeholder="选择销售渠道" allow-clear>
                      <a-option v-for="sc in salesOptions" :key="sc.value" :value="sc.value">{{ sc.label }}</a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
              </a-row>

              <a-form-item label="推广来源标识" extra="推广链接里的 ?c= 原始值，用于排查归因">
                <a-input v-model="editForm.source" placeholder="如 xhs001，可为空" allow-clear />
              </a-form-item>

              <a-form-item label="异常原因">
                <a-input v-model="editForm.reject_reason" :max-length="255" placeholder="上游驳回/失败/异常原因" />
              </a-form-item>
              <a-form-item label="内部备注">
                <a-textarea v-model="editForm.admin_note" :auto-size="{ minRows: 3, maxRows: 5 }" placeholder="仅后台可见" />
              </a-form-item>
            </a-form>
          </a-tab-pane>

          <!-- 生成发货 -->
          <a-tab-pane key="fulfill" title="生成发货">
            <a-form :model="editForm" layout="vertical">
              <a-form-item label="生产号码">
                <a-input v-model="editForm.select_number" placeholder="生产号码 / 选号，留空表示不选号" />
              </a-form-item>

              <a-form-item label="ICCID">
                <a-input v-model="editForm.iccid" />
              </a-form-item>

              <a-row :gutter="16">
                <a-col :span="8">
                  <a-form-item label="发货状态">
                    <a-select v-model="editForm.ship_status" allow-clear>
                      <a-option :value="1">未发货</a-option>
                      <a-option :value="2">已发货</a-option>
                      <a-option :value="3">已签收</a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="物流公司">
                    <a-input v-model="editForm.express_company" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="物流单号">
                    <a-input v-model="editForm.express_no" />
                  </a-form-item>
                </a-col>
              </a-row>

              <a-row :gutter="16">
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
                发货状态改为「已发货」会记录首次发货时间；发货 + 激活同时完成时，主状态自动推进为「已完成」。
              </a-alert>
            </a-form>
          </a-tab-pane>

          <!-- 支付信息 -->
          <a-tab-pane key="payment" title="支付信息">
            <a-form :model="editForm" layout="vertical">
              <a-row :gutter="16">
                <a-col :span="8">
                  <a-form-item label="支付状态">
                    <a-select v-model="editForm.pay_status" allow-clear>
                      <a-option :value="0">待支付</a-option>
                      <a-option :value="1">已支付</a-option>
                      <a-option :value="2">已退款</a-option>
                      <a-option :value="3">支付失败</a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="支付金额（元）">
                    <a-input-number v-model="editForm.pay_amount" :precision="2" :min="0" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="支付方式">
                    <a-select v-model="editForm.pay_method" allow-clear placeholder="免费单选「免费」">
                      <a-option value="free">免费</a-option>
                      <a-option value="epay">易支付</a-option>
                      <a-option value="alipay">支付宝</a-option>
                      <a-option value="wxpay">微信支付</a-option>
                    </a-select>
                  </a-form-item>
                </a-col>
              </a-row>

              <a-row :gutter="16">
                <a-col :span="16">
                  <a-form-item label="支付单号" extra="支付平台返回的交易号，线下收款可手工补录">
                    <a-input v-model="editForm.pay_transaction_id" :max-length="64" placeholder="支付宝/微信/易支付交易号" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="支付时间">
                    <a-input :model-value="editForm.pay_time || ''" disabled placeholder="支付成功时自动写入" />
                  </a-form-item>
                </a-col>
              </a-row>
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
            placeholder="选择要提交的上游产品"
            allow-search
            @change="onRepushProductChange"
          />
        </a-form-item>
        <div class="repush-hint">当前产品：{{ repushForm.currentTitle }}</div>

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
        退款将原路退回客户支付账户，请确认金额。全额退款后订单支付状态变为「已退款」。
      </a-alert>
      <a-form :model="refundForm" layout="vertical">
        <a-form-item label="订单号">
          <a-input :model-value="refundForm.order_no" disabled />
        </a-form-item>
        <a-form-item label="已支付金额">
          <a-input :model-value="`¥${Number(refundForm.paid).toFixed(2)}`" disabled />
        </a-form-item>
        <a-form-item label="退款金额（元）" field="amount" required extra="等于已支付金额时视为全额退款">
          <a-input-number
            v-model="refundForm.amount"
            :min="0.01"
            :max="refundForm.paid"
            :precision="2"
            style="width: 100%"
          />
        </a-form-item>
        <a-form-item label="退款原因" field="reason">
          <a-input v-model="refundForm.reason" :max-length="100" placeholder="如：客户取消办理" />
        </a-form-item>
      </a-form>
    </a-modal>

    <!-- 物流弹窗 -->
    <a-modal v-model:visible="expressVisible" title="填写物流" @before-ok="submitExpress">
      <a-form :model="expressForm" layout="vertical">
        <a-form-item label="快递公司" required field="company">
          <a-input v-model="expressForm.company" placeholder="如 京东 / 顺丰 / 邮政" />
        </a-form-item>
        <a-form-item label="运单号" required field="no">
          <a-input v-model="expressForm.no" />
        </a-form-item>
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
  import { serviceRegionsText, loadRegions, type RegionNode } from '@/utils/region';
  import {
    getOrderList, getOrderDetail, getRelatedOrders, pushOrder, noteOrder, cancelOrder, setOrderExpress,
    markOrderActivated, uploadOrderPhoto, resendOrderPhotos, updateOrder,
    checkOrderOnline, checkOrderExpress, refundOrder,
    queryOrderUpstream, confirmOrderUpstream, getOrderPhotoLink,
    OrderRow, OrderDetail, OrderEvent, OrderPush, CallbackLog, QueryPreview,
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
    addressKeyword: '',
    selectNumber: '',
    iccid: '',
    expressNo: '',
    status: undefined,
    pushStatus: undefined,
    shipStatus: undefined,
    activeStatus: undefined,
    chargeStatus: undefined,
    numberStatus: undefined,
    financialStatus: undefined,
    payKind: undefined,
    productId: undefined,
    operator: undefined,
    channelId: undefined,
    channelProductCode: '',
    channelNote: '',
    payTxnId: '',
    noteKeyword: '',
    source: '',
    productType: undefined as string | undefined,
    promoChannelId: undefined as number | undefined,
    promoUserId: undefined as number | undefined,
    hasReject: undefined,
    dateRange: [],
  });
  const productOptions = ref<Array<{ label: string; value: number }>>([]);
  const channelOptions = ref<Array<{ label: string; value: number }>>([]);
  /** 销售渠道下拉（筛选 + 编辑共用） */
  const salesOptions = ref<Array<{ label: string; value: number }>>([]);
  const salesFilterOptions = computed(() => salesOptions.value);
  /** 归属人下拉（仅 admin.view 权限可拉取；无权限时为空不影响筛选） */
  const ownerFilterOptions = ref<Array<{ label: string; value: number }>>([]);

  const queryItems = computed(() => {
    const items = [
    // ===== 常用（按钮行内联）=====
    { field: 'orderNo', label: '订单号', type: 'input' as const, placeholder: '订单号', primary: true },
    { field: 'receiverPhone', label: '手机号', type: 'input' as const, placeholder: '完整手机号', primary: true },
    {
      field: 'status', label: '主状态', type: 'select' as const, primary: true,
      options: [
        { label: '待处理', value: 1 }, { label: '已提交', value: 2 }, { label: '已完成', value: 3 },
        { label: '订单失败', value: 4 }, { label: '异常', value: 5 },
      ],
    },
    // ===== 单号类 =====
    { field: 'channelOrderNo', label: '上游单号', type: 'input' as const, placeholder: '上游单号' },
    { field: 'receiverName', label: '客户姓名', type: 'input' as const, placeholder: '客户姓名' },
    { field: 'selectNumber', label: '生产号码', type: 'input' as const, placeholder: '生产号码' },
    { field: 'iccid', label: 'ICCID', type: 'input' as const, placeholder: 'ICCID' },
    { field: 'expressNo', label: '物流单号', type: 'input' as const, placeholder: '物流单号' },
    // 地址关键词：跨省/市/区/详址匹配，用来确认某地区有没有发过货
    { field: 'addressKeyword', label: '收货地址', type: 'input' as const, placeholder: '省/市/区/详址' },
    // ===== 状态类（完整）=====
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
      field: 'payKind', label: '支付状态', type: 'select' as const,
      options: [
        { label: '未支付', value: 'unpaid' },
        { label: '已支付（真实支付）', value: 'paid' },
        { label: '已支付（免费单）', value: 'free' },
        { label: '已退款', value: 'refunded' },
        { label: '支付失败', value: 'failed' },
      ],
    },
    {
      field: 'hasReject', label: '异常原因', type: 'select' as const,
      options: [{ label: '有异常', value: '1' }, { label: '无异常', value: '0' }],
    },
    // ===== 关联与来源 =====
    { field: 'productId', label: '产品', type: 'select' as const, options: productOptions.value },
    {
      field: 'productType', label: '产品类型', type: 'select' as const,
      options: [{ label: '号卡', value: 'sim' }, { label: '宽带', value: 'broadband' }],
    },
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
    { field: 'promoUserId', label: '推广用户', type: 'select' as const, placeholder: '推广用户', options: ownerFilterOptions },
    { field: 'promoChannelId', label: '订单来源', type: 'select' as const, placeholder: '订单来源', options: salesFilterOptions },
    // ===== 支付 / 备注 =====
    { field: 'payTxnId', label: '支付单号', type: 'input' as const, placeholder: '支付单号' },
    { field: 'noteKeyword', label: '内部备注', type: 'input' as const, placeholder: '备注内容关键词' },
    // ===== 时间 =====
    { field: 'dateRange', label: '下单时间', type: 'range' as const },
    ];

    return items.filter((item) => {
      if (item.field === 'productId') return perm.has('product.view');
      if (item.field === 'channelId') return perm.has('channel.view');
      if (item.field === 'promoUserId') return perm.has('admin.view');
      if (item.field === 'promoChannelId') return perm.has('sales.view') || perm.has('sales.view.all');
      return true;
    });
  });
  const list = ref<OrderRow[]>([]);
  const badges = ref<Record<string, number>>({});
  const total = ref(0);
  const loading = ref(true);
  const loadError = ref('');
  const tableSize = ref<'mini' | 'small' | 'medium' | 'large'>('medium');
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

  const editVisible = ref(false);
  const editSaving = ref(false);
  const editTab = ref('receiver');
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
  const refundForm = reactive({ id: 0, order_no: '', paid: 0, amount: 0, reason: '' });

  const openRefund = (row: Pick<OrderRow, 'id' | 'order_no'> & { pay_amount?: any }) => {
    const paid = Number(row.pay_amount ?? 0);
    Object.assign(refundForm, {
      id: row.id,
      order_no: row.order_no,
      paid,
      amount: paid,
      reason: '',
    });
    refundVisible.value = true;
  };

  const submitRefund = async () => {
    if (!refundForm.amount || refundForm.amount <= 0) {
      Message.error('请填写退款金额');
      return false;
    }
    try {
      const res = await refundOrder(refundForm.id, refundForm.amount, refundForm.reason);
      Message.success(res.data?.msg || '退款成功');
      refundVisible.value = false;
      load();
      return true;
    } catch {
      return false;
    }
  };

  const expressVisible = ref(false);
  const expressForm = reactive({ id: 0, company: '', no: '' });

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

  // ---- 导出 CSV ----
  const exporting = ref(false);
  const exportCsv = async () => {
    exporting.value = true;
    try {
      const params = new URLSearchParams();
      ['orderNo','channelOrderNo','receiverPhone','receiverName','selectNumber','iccid','expressNo','source','channelProductCode','channelNote','payTxnId','noteKeyword','addressKeyword','operator','productType'].forEach((k) => {
        if (queryForm[k]) params.append(k, queryForm[k]);
      });
      if (queryForm.status !== undefined) params.append('status', queryForm.status);
      if (queryForm.pushStatus !== undefined) params.append('pushStatus', queryForm.pushStatus);
      if (queryForm.payKind !== undefined) params.append('payKind', queryForm.payKind);
      if (queryForm.shipStatus !== undefined) params.append('shipStatus', queryForm.shipStatus);
      if (queryForm.activeStatus !== undefined) params.append('activeStatus', queryForm.activeStatus);
      if (queryForm.chargeStatus !== undefined) params.append('chargeStatus', queryForm.chargeStatus);
      if (queryForm.numberStatus !== undefined) params.append('numberStatus', queryForm.numberStatus);
      if (queryForm.financialStatus !== undefined) params.append('financialStatus', queryForm.financialStatus);
      if (queryForm.channelId !== undefined) params.append('channelId', queryForm.channelId);
      if (queryForm.promoChannelId !== undefined) params.append('promoChannelId', queryForm.promoChannelId);
      if (queryForm.promoUserId !== undefined) params.append('promoUserId', queryForm.promoUserId);
      if (queryForm.hasReject !== undefined) params.append('hasReject', queryForm.hasReject);
      if (queryForm.productId) params.append('productId', String(queryForm.productId));
      if (queryForm.dateRange?.[0]) params.append('createdAtStart', queryForm.dateRange[0]);
      if (queryForm.dateRange?.[1]) params.append('createdAtEnd', queryForm.dateRange[1]);
      const token = localStorage.getItem('token') ?? '';
      const resp = await fetch(`/admin/order/export?${params.toString()}`, {
        headers: { Authorization: `Bearer ${token}` },
      });
      if (!resp.ok) throw new Error('导出失败');
      const blob = await resp.blob();
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `orders_${new Date().toISOString().slice(0, 10)}.csv`;
      a.click();
      URL.revokeObjectURL(url);
      Message.success('导出成功');
    } catch (e: any) {
      Message.error(e.message || '导出失败');
    } finally {
      exporting.value = false;
    }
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
  const NUMBER_STATUS_TEXT: Record<number, string> = {
    1: '未激活', 2: '已激活', 3: '激活且充值',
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
      if (n.number_status !== undefined) add('号码状态', NUMBER_STATUS_TEXT[Number(n.number_status)] ?? n.number_status);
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
    loading.value = true;
    loadError.value = '';
    try {
      const res = await getOrderList({
        page: pagination.current,
        pageSize: pagination.pageSize,
        status: queryForm.status,
        pushStatus: queryForm.pushStatus,
        shipStatus: queryForm.shipStatus,
        activeStatus: queryForm.activeStatus,
        chargeStatus: queryForm.chargeStatus,
        numberStatus: queryForm.numberStatus,
        financialStatus: queryForm.financialStatus,
        payKind: queryForm.payKind,
        orderNo: queryForm.orderNo || undefined,
        channelOrderNo: queryForm.channelOrderNo || undefined,
        receiverPhone: queryForm.receiverPhone || undefined,
        receiverName: queryForm.receiverName || undefined,
        addressKeyword: queryForm.addressKeyword || undefined,
        selectNumber: queryForm.selectNumber || undefined,
        iccid: queryForm.iccid || undefined,
        expressNo: queryForm.expressNo || undefined,
        productId: queryForm.productId,
        operator: queryForm.operator,
        channelId: queryForm.channelId,
        channelProductCode: queryForm.channelProductCode || undefined,
        channelNote: queryForm.channelNote || undefined,
        payTxnId: queryForm.payTxnId || undefined,
        noteKeyword: queryForm.noteKeyword || undefined,
        source: queryForm.source || undefined,
        productType: queryForm.productType || undefined,
        promoChannelId: queryForm.promoChannelId || undefined,
        promoUserId: queryForm.promoUserId || undefined,
        hasReject: queryForm.hasReject,
        createdAtStart: queryForm.dateRange?.[0],
        createdAtEnd: queryForm.dateRange?.[1],
      });
      list.value = res.data.list ?? [];
      badges.value = res.data.badges ?? {};
      total.value = res.data.total ?? 0;
      pagination.total = res.data.total ?? 0;
    } catch (e: any) {
      loadError.value = e?.message || '加载失败，请稍后重试';
      list.value = [];
      total.value = 0;
      pagination.total = 0;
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
  const resetQuery = () => {
    Object.assign(queryForm, {
      orderNo: '', channelOrderNo: '', receiverPhone: '', receiverName: '', addressKeyword: '',
      selectNumber: '', iccid: '', expressNo: '',
      status: undefined, pushStatus: undefined, shipStatus: undefined,
      activeStatus: undefined, chargeStatus: undefined, numberStatus: undefined,
      financialStatus: undefined, payKind: undefined, productId: undefined, operator: undefined,
      channelId: undefined, channelProductCode: '', channelNote: '', payTxnId: '', noteKeyword: '',
      source: '', productType: undefined, promoChannelId: undefined, promoUserId: undefined, hasReject: undefined, dateRange: [],
    });
    reload();
  };
  const loadProductOptions = async () => {
    if (!perm.has('product.view')) return;
    try {
      const res = await getProductList({ page: 1, pageSize: 200 });
      productOptions.value = (res.data.list ?? []).map((p: any) => ({ label: p.title, value: p.id }));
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

  // 复制订单号
  const copyOrderNo = async (record: OrderRow) => {
    try {
      await navigator.clipboard.writeText(record.order_no);
      Message.success('已复制：' + record.order_no);
    } catch {
      Message.error('复制失败');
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
    editTab.value = 'receiver';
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
      number_status: (record as any).number_status ?? undefined,
      financial_status: (record as any).financial_status ?? undefined,
      ship_status: (record as any).ship_status ?? undefined,
      active_status: (record as any).active_status ?? undefined,
      charge_status: (record as any).charge_status ?? undefined,
      express_company: (record as any).express_company ?? '',
      express_no: (record as any).express_no ?? '',
      iccid: (record as any).iccid ?? '',
      commission: editNum((record as any).commission),
      recharge_amount: editNum((record as any).recharge_amount),
      source: (record as any).source ?? '',
      promo_channel_id: (record as any).promoChannelId ?? undefined,
      reject_reason: (record as any).reject_reason ?? '',
      admin_note: record.admin_note ?? '',
      pay_status: record.pay_status ?? undefined,
      pay_amount: editNum(record.pay_amount) ?? 0,
      pay_method: record.pay_method ?? undefined,
      pay_transaction_id: record.pay_transaction_id ?? '',
      pay_time: record.pay_time ?? '',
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
    skipped: '已跳过', deferred: '待回传', error: '执行失败',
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

  const openDetail = async (row: OrderRow) => {
    currentId.value = row.id;
    detailTab.value = 'customer';
    detailVisible.value = true;
    detailLoading.value = true;
    followDetail.value = null;
    followLoadedId.value = 0;
    try {
      const res = await getOrderDetail(row.id);
      detail.value = res.data.order;
      events.value = res.data.events ?? [];
      pushes.value = res.data.pushes ?? [];
      callbackLogs.value = res.data.callbackLogs ?? [];
      logisticsDetail.value = res.data.logistics ?? null;
      adminNote.value = (detail.value?.admin_note as string) ?? '';
    } finally {
      detailLoading.value = false;
    }
  };

  const refreshDetail = () => openDetail({ id: currentId.value } as OrderRow);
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
    productVisible.value = true;
    productLoading.value = true;
    productDetail.value = null;
    try {
      const res = await getProductDetail(record.product_id);
      // regionText：可发地区是 6 位码，弹窗要展示名称
      productDetail.value = { ...res.data, regionText: serviceRegionsText(res.data.service_regions) };
    } catch {
      Message.error('产品不存在或已删除');
      productVisible.value = false;
    } finally {
      productLoading.value = false;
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
    if (!allProducts.value.length) {
      try {
        const res = await getProductList({ page: 1, pageSize: 200, status: 1 });
        allProducts.value = (res.data.list ?? [])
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

  /** 切换产品后清空已选照片 token（保留订单已有照片预览） */
  const onRepushProductChange = () => {
    repushPhotoTokens.value = {};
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
      const res = (await pushOrder(f.id, f.productId, receiver)) as unknown as HttpResponse<null>;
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
    editSaving.value = true;
    try {
      const payload: Record<string, any> = { id: editForm.value.id };
      ['receiver_name', 'receiver_phone', 'receiver_province', 'receiver_city',
       'receiver_district', 'receiver_province_code', 'receiver_city_code', 'receiver_district_code',
       'receiver_address', 'select_number', 'admin_note',
       'express_company', 'express_no', 'iccid', 'source', 'promo_channel_id', 'reject_reason'].forEach((k) => {
        payload[k] = editForm.value[k] ?? '';
      });
      ['status', 'number_status', 'financial_status', 'ship_status', 'active_status', 'charge_status'].forEach((k) => {
        if (editForm.value[k] !== undefined && editForm.value[k] !== null) {
          payload[k] = editForm.value[k];
        }
      });
      ['commission', 'recharge_amount'].forEach((k) => {
        if (editForm.value[k] !== undefined && editForm.value[k] !== null) {
          payload[k] = editForm.value[k];
        }
      });
      // 支付信息（人工修正）
      if (editForm.value.pay_status !== undefined && editForm.value.pay_status !== null) {
        payload.pay_status = editForm.value.pay_status;
      }
      if (editForm.value.pay_amount !== undefined && editForm.value.pay_amount !== null) {
        payload.pay_amount = editForm.value.pay_amount;
      }
      if (editForm.value.pay_method !== undefined) {
        payload.pay_method = editForm.value.pay_method ?? '';
      }
      payload.pay_transaction_id = editForm.value.pay_transaction_id ?? '';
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

  const openExpress = (row: OrderRow) => {
    expressForm.id = row.id;
    expressForm.company = row.express_company ?? '';
    expressForm.no = row.express_no ?? '';
    expressVisible.value = true;
  };
  const openExpressCurrent = () => openExpress({ id: currentId.value, express_company: detail.value?.express_company, express_no: detail.value?.express_no } as OrderRow);
  const submitExpress = async () => {
    try {
      await setOrderExpress(expressForm.id, expressForm.company, expressForm.no);
      afterAction('物流已保存');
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
      const res = await getAdminList({ page: 1, pageSize: 100 });
      ownerFilterOptions.value = res.data.list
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
