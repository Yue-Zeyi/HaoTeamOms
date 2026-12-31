<template>
    <a-drawer :visible="visible" width="900px" :footer="false" unmount-on-close @cancel="closeDrawer">
      <template #title>
        <div class="od-title">
          <span class="od-no copyable" title="点击复制订单号" @click="copyText(detail?.order_no, '订单号')">{{ detail?.order_no || '订单详情' }}</span>
          <span v-if="detail" class="od-title-sub">{{ detail.created_at }}</span>
        </div>
      </template>

      <a-spin :loading="loading" style="width: 100%">
        <template v-if="detail">
          <a-alert v-if="detail.archived_at" type="info" class="od-archive-alert">
            该订单已归档于 {{ detail.archived_at }}
            <span v-if="detail.archivedByName"> · {{ detail.archivedByName }}</span>
            <span v-if="detail.archive_reason"> · 原因：{{ detail.archive_reason }}</span>
          </a-alert>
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
            <div v-if="!detailIsDevice" class="od-status-item">
              <span class="od-label">推送</span>
              <a-tag size="small" :color="detail.push_status === 1 ? 'arcoblue' : detail.push_status === 2 ? 'red' : 'gray'">
                {{ pushTextOf(detail) }}
              </a-tag>
            </div>
            <div class="od-status-item">
              <span class="od-label">发货</span>
              <a-tag size="small" :color="detail.ship_status === 3 ? 'green' : detail.ship_status === 2 ? 'arcoblue' : 'gray'">
                {{ detail.ship_status ? shipTextOf(detail) : '未发货' }}
              </a-tag>
            </div>
            <div v-if="!detailIsDevice" class="od-status-item">
              <span class="od-label">激活</span>
              <a-tag size="small" :color="detail.active_status === 2 ? 'green' : 'gray'">
                {{ detail.activeText || activeTextOf(detail) || '未激活' }}
              </a-tag>
            </div>
            <div v-if="!detailIsDevice && perm.has('order.finance_view')" class="od-status-item">
              <span class="od-label">充值</span>
              <a-tag size="small" :color="detail.charge_status === 2 ? 'green' : 'gray'">
                {{ CHARGE_STATUS_TEXT[Number(detail.charge_status)] || detail.chargeText || '未充值' }}
              </a-tag>
            </div>
            <div v-if="perm.has('order.finance_view')" class="od-status-item">
              <span class="od-label">支付</span>
              <a-tag size="small" :color="detail.pay_status === 1 ? 'green' : detail.pay_status === 2 ? 'orange' : detail.pay_status === 3 ? 'red' : 'gray'">
                {{ detail.payText || '待支付' }}
              </a-tag>
            </div>
            <div v-if="perm.has('order.finance_view')" class="od-status-item">
              <span class="od-label">财务</span>
              <a-tag size="small" :color="detail.financial_status === 2 ? 'green' : detail.financial_status === 4 ? 'red' : 'gray'">
                {{ detail.financialText || '未结算' }}
              </a-tag>
            </div>
          </div>

          <a-tabs v-model:active-key="detailTab" type="line" class="detail-tabs" @change="onDetailTabChange">
            <!-- ============ 1. 基本信息 ============ -->
            <a-tab-pane key="customer" title="基本信息">
              <div class="od-pane">
                <div class="od-section-title">收件人</div>
                <div class="od-grid">
                  <div class="od-cell">
                    <span class="od-label">姓名</span>
                    <span class="od-value copyable" title="点击复制客户姓名" @click="copyText(detail.receiver_name, '客户姓名')">{{ detail.receiver_name || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">手机号</span>
                    <span class="od-value mono copyable" @click="copyText(detail.receiver_phone, '手机号')">{{ detail.receiver_phone || '—' }}</span>
                  </div>
                  <div v-if="!detailIsDevice" class="od-cell">
                    <span class="od-label">选号</span>
                    <span class="od-value mono">{{ detail.select_number || '—' }}</span>
                  </div>
                  <div v-if="!detailIsDevice" class="od-cell is-wide">
                    <span class="od-label">身份证</span>
                    <span class="od-value mono">
                      {{ detail.receiver_idcard_plain || detail.receiver_idcard_masked || '—' }}
                      <a-link
                        v-if="!detail.receiver_idcard_plain && detail.receiver_idcard_masked && perm.has('order.idcard.reveal')"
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

                <template v-if="detail.customer">
                  <div class="od-section-title">客户档案</div>
                  <div class="od-grid">
                    <div class="od-cell">
                      <span class="od-label">客户</span>
                      <span class="od-value">
                        <a-link v-if="perm.has('customer.view') && perm.hasWecomCustomer()" class="od-link" @click="openCustomer">
                          {{ detail.customer.name || ('#' + detail.customer.id) }}
                        </a-link>
                        <template v-else>{{ detail.customer.name || ('#' + detail.customer.id) }}</template>
                      </span>
                    </div>
                    <div class="od-cell">
                      <span class="od-label">匹配方式</span>
                      <span class="od-value">
                        <a-tag v-if="detail.customer_match_status === 'link'" size="small" color="arcoblue">专属链接</a-tag>
                        <a-tag v-else-if="detail.customer_match_status === 'auto'" size="small" color="green">手机匹配</a-tag>
                        <a-tag v-else-if="detail.customer_match_status === 'manual'" size="small">手工绑定</a-tag>
                        <a-tag v-else size="small" color="gray">{{ detail.customer_match_status || '未匹配' }}</a-tag>
                        <a-tag v-if="detail.customer_phone_mismatch" size="small" color="orange">手机号不一致</a-tag>
                      </span>
                    </div>
                    <div class="od-cell">
                      <span class="od-label">服务人</span>
                      <span class="od-value">{{ detail.service_admin_name || '—' }}</span>
                    </div>
                  </div>
                </template>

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
                    <span class="od-value is-wrap copyable" title="点击复制详细地址" @click="copyText(detail.receiver_address, '详细地址')">{{ detail.receiver_address || '—' }}</span>
                  </div>
                </div>

                <template v-if="detail.reject_reason">
                  <div class="od-section-title">异常原因</div>
                  <a-alert type="error" class="od-alert">
                    {{ detail.reject_reason }}
                  </a-alert>
                </template>

                <div class="od-section-title">订单来源</div>
                <div class="od-grid">
                  <div class="od-cell">
                    <span class="od-label">来源类型</span>
                    <span class="od-value">
                      <a-tag v-if="detail.order_source === 'api'" size="small" color="purple">API 订单</a-tag>
                      <template v-else>C 端订单</template>
                    </span>
                  </div>
                  <div v-if="detail.order_source === 'api' && detail.api_order_id" class="od-cell is-wide">
                    <span class="od-label">下游订单号</span>
                    <span class="od-value mono copyable" title="点击复制下游订单号" @click="copyText(detail.api_order_id, '下游订单号')">
                      {{ detail.api_order_id }}
                    </span>
                  </div>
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
                      <a-button v-if="operable && perm.has('order.resend_photo')" size="small" type="primary" @click="openPhotoEditor">修改照片</a-button>
                      <a-button v-if="operable && perm.has('order.resend_photo')" size="small" @click="copyPhotoLink">复制上传链接</a-button>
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
            <a-tab-pane key="product" :title="detailIsDevice ? '产品信息' : '产品与推送'">
              <div class="od-pane">
                <div class="od-product">
                  <div class="od-product-main">
                    <div class="od-product-title copyable" title="点击复制产品名称" @click="copyText(detail.product_snapshot?.title, '产品名称')">{{ detail.product_snapshot?.title || '—' }}</div>
                    <div v-if="detail.spec_name" class="od-product-spec">
                      已选规格：{{ detail.spec_name }}<span v-if="detail.spec_desc"> · {{ detail.spec_desc }}</span>
                    </div>
                    <div class="od-product-tags">
                      <a-tag v-if="detailIsDevice" size="small" color="orange">
                        支持 {{ supportedOperatorsText(detail.product_snapshot) || '—' }}
                      </a-tag>
                      <a-tag v-else size="small" :color="operatorColor(detail.product_snapshot?.operator)">
                        {{ operatorText(detail.product_snapshot?.operator) || '—' }}
                      </a-tag>
                      <a-tag size="small" :color="detailIsDevice ? 'orange' : detailIsBroadband ? 'purple' : 'arcoblue'">
                        {{ detailIsDevice ? '设备' : detailIsBroadband ? '宽带' : '号卡' }}
                      </a-tag>
                      <a-tag v-if="!detailIsDevice && perm.has('order.commission_view')" size="small" color="orange">{{ rebateLabel(detail.rebate_type) }}</a-tag>
                    </div>
                  </div>
                  <div v-if="perm.has('order.finance_view')" class="od-product-price">
                    <span class="od-label">下单时售价</span>
                    <span v-if="Number(detail.product_snapshot?.sale_price) > 0" class="price">
                      ¥{{ moneyText(detail.product_snapshot.sale_price) }}
                    </span>
                    <span v-else class="od-free">免费</span>
                  </div>
                </div>

                <template v-if="detailIsDevice">
                  <div class="od-grid is-4">
                    <div v-if="perm.has('order.finance_view')" class="od-cell">
                      <span class="od-label">售价</span>
                      <span class="od-value">{{ Number(detail.product_snapshot?.sale_price) > 0 ? `¥${moneyText(detail.product_snapshot.sale_price)}` : '免费' }}</span>
                    </div>
                    <div class="od-cell">
                      <span class="od-label">发货方式</span>
                      <span class="od-value">{{ detail.product_snapshot?.delivery_method || '—' }}</span>
                    </div>
                    <div class="od-cell is-span2">
                      <span class="od-label">支持运营商</span>
                      <span class="od-value">{{ supportedOperatorsText(detail.product_snapshot) || '—' }}</span>
                    </div>
                    <div class="od-cell">
                      <span class="od-label">产品 ID</span>
                      <span class="od-value mono">#{{ detail.product_id }}</span>
                    </div>
                  </div>
                </template>
                <template v-else>
                <div class="od-grid is-4">
                  <div class="od-cell">
                    <span class="od-label">{{ snapPriceLabel(detail) }}</span>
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
                </template>

                <div v-if="!detailIsDevice" class="od-section-title">上游推送</div>
                <div v-if="!detailIsDevice" class="od-grid is-4">
                  <div v-if="perm.has('product.upstream_info_view')" class="od-cell">
                    <span class="od-label">上游渠道</span>
                    <span class="od-value">{{ detail.channelName || '本地产品' }}</span>
                  </div>
                  <div v-if="perm.has('product.upstream_info_view')" class="od-cell">
                    <span class="od-label">上游产品编码</span>
                    <span class="od-value mono">{{ detail.channelProductCode || '—' }}</span>
                  </div>
                  <div v-if="perm.has('product.upstream_info_view')" class="od-cell">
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
                            <a-link v-if="operable && detail?.channelCapabilities?.query && perm.has('order.push')" @click="openPushQuery(record)">查单</a-link>
                            <a-link v-if="operable" @click="openPushDetail(record)">详情</a-link>
                          </a-space>
                        </template>
                      </a-table-column>
                    </template>
                  </a-table>
                </template>
              </div>
            </a-tab-pane>

            <!-- ============ 3. 上游回调记录 ============ -->
            <a-tab-pane v-if="!detailIsDevice" key="callback" title="回调记录">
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
                  <div v-if="detailIsDevice" class="od-cell">
                    <span class="od-label">设备号</span>
                    <span
                      class="od-value mono"
                      :class="{ copyable: !!detail.device_no }"
                      @click="detail.device_no && copyText(detail.device_no, '设备号')"
                    >{{ detail.device_no || '—' }}</span>
                  </div>
                  <div class="od-cell">
                    <span class="od-label">发货时间</span>
                    <span class="od-value">{{ detail.completed_at || '—' }}</span>
                  </div>
                  <div v-if="!detailIsDevice" class="od-cell">
                    <span class="od-label">激活时间</span>
                    <span class="od-value">{{ detail.activation_time || '—' }}</span>
                  </div>
                  <div v-if="!detailIsDevice && perm.has('order.finance_view')" class="od-cell">
                    <span class="od-label">首充金额</span>
                    <span v-if="detail.recharge_amount" class="od-value price">¥{{ moneyText(detail.recharge_amount) }}</span>
                    <span v-else class="od-value">—</span>
                  </div>
                  <div v-if="detail.financial_reason && perm.has('order.finance_view')" class="od-cell is-wide">
                    <span class="od-label">财务原因</span>
                    <span class="od-value is-wrap">{{ detail.financial_reason }}</span>
                  </div>
                </div>

                <template v-if="perm.has('order.commission_view') || perm.has('order.finance_view')">
                <div class="od-section-title">结算与支付</div>
                <div class="od-grid">
                  <div v-if="perm.has('order.commission_view')" class="od-cell">
                    <span class="od-label">佣金</span>
                    <span class="od-value">
                      <span class="price">¥{{ moneyText(detail.commission) }}</span>
                      <span class="od-hint">{{ rebateLabel(detail.rebate_type) }}</span>
                    </span>
                  </div>
                  <template v-if="perm.has('order.finance_view')">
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
                  </template>
                </div>
                </template>

                <div v-if="canQueryPay && perm.has('order.finance_view')" class="od-pay-query">
                  <a-button size="mini" :loading="payQuerying" @click="queryPayStatus">查询支付状态</a-button>
                  <span class="od-hint">回调丢失或延迟时，向支付平台主动确认</span>
                </div>

                <div v-if="perm.has('order.finance_view') && detail.pay_status === 1 && Number(detail.pay_amount) > 0" class="od-refund">
                  <a-button v-if="operable && perm.has('order.refund')" status="danger" size="small" @click="openRefund(detail)">发起退款</a-button>
                  <span class="od-hint">{{ detail.pay_method === 'balance' ? '退回开放 API 应用余额' : '原路退回客户支付账户' }}；全额退款后支付状态变为「已退款」</span>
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
                    <a-button v-if="operable" size="mini" type="primary" @click="goFollowWorkbench">去工作台处理</a-button>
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
                    <a-button v-if="operable" size="small" type="primary" @click="goFollowWorkbench">去订单跟进处理</a-button>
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
                <div v-for="group in eventGroups" :key="group.date" class="event-day">
                  <div class="event-day-head">
                    <span>{{ group.label }}</span>
                    <em>{{ group.items.length }} 条</em>
                  </div>
                  <a-timeline class="event-timeline">
                    <a-timeline-item v-for="ev in group.items" :key="ev.id" :dot-color="eventDotColor(ev.type)">
                      <div class="event-head">
                        <div class="event-title">{{ eventTitle(ev) }}</div>
                        <a-tag size="small" :color="eventTypeColor(ev.type)">{{ eventTypeLabel(ev.type) }}</a-tag>
                        <span class="event-time" :title="ev.created_at">{{ eventClock(ev.created_at) }}</span>
                      </div>
                      <div class="event-meta">
                        <span class="event-operator">
                          <span class="event-avatar" :class="{ 'is-system': isSystemOperator(ev.operator) }">
                            {{ operatorInitial(ev.operator) }}
                          </span>
                          {{ operatorLabel(ev.operator) }}
                        </span>
                        <span class="event-source">{{ eventSourceLabel(ev.operator) }}</span>
                      </div>
                      <div v-if="eventDetailMap[ev.id]?.length" class="event-detail">
                        <div
                          v-for="(d, di) in visibleEventDetails(ev)"
                          :key="di"
                          class="event-detail-row"
                          :class="{ 'is-block': d.block }"
                        >
                          <span class="event-detail-label">{{ d.label }}：</span>
                          <span class="event-detail-value" :class="d.tone ? `is-${d.tone}` : ''">{{ d.value }}</span>
                        </div>
                        <a-button
                          v-if="eventHasMore(ev)"
                          type="text"
                          size="mini"
                          class="event-more"
                          @click="toggleEventDetails(ev.id)"
                        >
                          {{ expandedEvents.has(ev.id) ? '收起' : `展开全部 ${eventDetailMap[ev.id].length} 项` }}
                        </a-button>
                      </div>
                    </a-timeline-item>
                  </a-timeline>
                </div>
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
            上游要求补传材料照片（状态：{{ detail.upstream_status_text }}），请到「基本信息 → 材料照片」点「修改照片」重新上传
          </a-alert>

          <!-- 操作按钮区（固定在底部） -->
          <div v-if="operable" class="detail-actions">
            <a-button v-if="!detailIsDevice && [1, 5].includes(detail.status) && perm.has('order.push')" type="primary" @click="pushCurrent">
              {{ detail.push_count > 0 ? '重推上游' : '推送上游' }}
            </a-button>
            <a-button v-if="(detailIsDevice ? detail.status === 1 : [2, 3].includes(detail.status)) && perm.has('order.express')" @click="openExpressCurrent">{{ detailIsDevice ? '发货' : '填物流' }}</a-button>
            <a-button v-if="!detailIsDevice && [2, 3].includes(detail.status) && perm.has('order.activate')" @click="markActivatedCurrent">标记已激活</a-button>
            <a-popconfirm
              v-if="detail.status !== 4 && detail.financial_status !== 2 && perm.has('order.settle')"
              content="确认置为已结算？结算状态变为已结算，订单状态变为已完成。"
              @ok="settleCurrent"
            >
              <a-button status="success">置为结算</a-button>
            </a-popconfirm>
            <a-popconfirm v-if="[1, 2, 5].includes(detail.status) && perm.has('order.cancel')" content="确认将该订单置为失败？置为失败后不可恢复。" @ok="cancelCurrent">
              <a-button status="danger">置为订单失败</a-button>
            </a-popconfirm>
            <a-dropdown v-if="perm.has('order.blacklist') || perm.has('risk.write')" trigger="click">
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
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue';
  import { useRouter } from 'vue-router';
  import { Message } from '@arco-design/web-vue';
  import usePermission from '@/hooks/permission';
  import { moneyShort } from '@/utils';
  import { getOrderDetail, noteOrder, queryOrderPay } from '@/api/order';
  import type { OrderDetail, OrderEvent, OrderPush, CallbackLog } from '@/api/order';
  import { getFollowDetail, FollowDetail } from '@/api/follow';

  const props = withDefaults(defineProps<{
    visible: boolean;
    orderId: number;
    /** 是否展示详情内的操作按钮；订单管理为 true，嵌入工作台时只读 */
    operable?: boolean;
  }>(), { operable: false });
  const emit = defineEmits<{
    (e: 'update:visible', v: boolean): void;
    (e: 'action', action: string, payload?: any): void;
    (e: 'loaded', payload: { order: OrderDetail; events: OrderEvent[]; pushes: OrderPush[]; callbackLogs: CallbackLog[]; logistics: Record<string, any> | null }): void;
  }>();

  const perm = usePermission();
  const router = useRouter();
  const loading = ref(false);
  const payQuerying = ref(false);
  const savingNote = ref(false);
  const detailTab = ref('customer');
  const detail = ref<OrderDetail | null>(null);
  const events = ref<OrderEvent[]>([]);
  const pushes = ref<OrderPush[]>([]);
  const callbackLogs = ref<CallbackLog[]>([]);
  const logisticsDetail = ref<Record<string, any> | null>(null);
  const adminNote = ref('');
  const followDetail = ref<FollowDetail | null>(null);
  const followLoading = ref(false);
  const followLoadedId = ref(0);
  const currentId = computed(() => props.orderId);
  let loadedId = 0;

  /** 时间线默认只展示前 4 项变更，避免一条编辑事件铺满整屏 */
  const EVENT_DETAIL_PREVIEW = 4;
  const expandedEvents = ref<Set<number>>(new Set());

  const photoLabels: Record<string, string> = {
    idcard_front: '身份证人像面', idcard_back: '身份证国徽面', idcard_hand: '手持身份证', photo4: '第四照',
  };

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

  /** 只有订单管理（可操作）且已选支付宝/微信支付时才允许查单 */
  const canQueryPay = computed(() => props.operable
    && !!detail.value
    && Number(detail.value.pay_amount) > 0
    && ['alipay', 'wxpay'].includes(String(detail.value.pay_method || ''))
    && Number(detail.value.pay_status) !== 2);

  const queryPayStatus = async () => {
    if (!detail.value || payQuerying.value) return;
    payQuerying.value = true;
    try {
      const res = await queryOrderPay(detail.value.id);
      const r = res.data;
      if (r.updated) {
        Message.success(r.msg || '支付平台已支付，订单已补记');
        await load(true);
      } else if (r.supported) {
        Message.info(r.msg || `支付平台状态：${r.statusText || '未知'}`);
      } else {
        Message.warning(r.msg || '该支付通道不支持自动查单');
      }
    } catch (e: any) {
      Message.error(e?.message || '查单失败');
    } finally {
      payQuerying.value = false;
    }
  };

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
  const supportedOperatorsText = (snapshot: any) => {
    const map: Record<string, string> = { mobile: '移动', unicom: '联通', telecom: '电信', broadcast: '广电' };
    return (Array.isArray(snapshot?.supported_operators) ? snapshot.supported_operators : [])
      .map((v: string) => map[v] || '')
      .filter(Boolean)
      .join(' / ');
  };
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

  const snapPriceLabel = (d: any): string =>
    detailIsBroadband.value && Number(d?.product_snapshot?.broadband_payment_model ?? 0) === 1 ? '年费' : '月租';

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

  /** 按自然日分组，最近日期在上 */
  const eventGroups = computed(() => {
    const groups: Array<{ date: string; label: string; items: OrderEvent[] }> = [];
    const map: Record<string, number> = {};
    const today = new Date();
    const yesterday = new Date(today);
    yesterday.setDate(today.getDate() - 1);
    const fmtDate = (d: Date) =>
      `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    for (const ev of events.value) {
      const date = String(ev.created_at || '').slice(0, 10);
      if (!date) continue;
      if (map[date] === undefined) {
        map[date] = groups.length;
        const label = date === fmtDate(today) ? '今天' : date === fmtDate(yesterday) ? '昨天' : date;
        groups.push({ date, label, items: [] });
      }
      groups[map[date]].items.push(ev);
    }
    return groups;
  });

  /** 事件来源：客户 / 后台 / 系统 / 回调 */
  const eventSourceLabel = (operator: string): string => {
    const raw = String(operator || '').trim();
    const lower = raw.toLowerCase();
    if (lower === 'h5' || raw === '客户自助上传') return '客户';
    if (lower === 'pay') return '支付回调';
    if (lower === 'callback') return '上游回调';
    if (lower === 'cron') return '定时任务';
    if (['system', 'auto', 'logistics'].includes(lower)) return '系统';
    return '后台';
  };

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

  /** 历史人工编辑事件里可能落的是字段 key，时间线统一翻成中文 */
  const CHANGE_FIELD_LABELS: Record<string, string> = {
    pay_time: '支付时间',
    pay_status: '支付状态',
    pay_method: '支付方式',
    pay_amount: '支付金额',
    pay_transaction_id: '支付交易号',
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
        add(CHANGE_FIELD_LABELS[String(c.field)] ?? String(c.field), text, undefined, text.length > 40);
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

  /** 解析事件 content（对象），供标题压缩与详情渲染复用 */
  const parseEventContent = (ev: OrderEvent): Record<string, any> | null => {
    let raw: any = ev.content;
    if (!raw) return null;
    if (typeof raw === 'string') {
      try {
        raw = JSON.parse(raw);
      } catch {
        return null;
      }
    }
    return raw && typeof raw === 'object' && !Array.isArray(raw) ? raw : null;
  };

  /** 手工编辑事件标题压缩为「编辑订单（N 项变更）」，具体变更放详情行 */
  const eventTitle = (ev: OrderEvent): string => {
    const raw = parseEventContent(ev);
    const changes = raw?.changes;
    if (
      ev.type === 'manual'
      && String(ev.title || '').startsWith('编辑订单')
      && Array.isArray(changes)
      && changes.length > 0
    ) {
      return `编辑订单（${changes.length} 项变更）`;
    }
    return ev.title;
  };

  /** 每个事件的明细只解析一次 */
  const eventDetailMap = computed<Record<number, TimelineDetail[]>>(() => {
    const map: Record<number, TimelineDetail[]> = {};
    for (const ev of events.value) {
      map[ev.id] = eventDetails(ev);
    }
    return map;
  });

  const visibleEventDetails = (ev: OrderEvent): TimelineDetail[] => {
    const list = eventDetailMap.value[ev.id] ?? [];
    return expandedEvents.value.has(ev.id) ? list : list.slice(0, EVENT_DETAIL_PREVIEW);
  };

  const eventHasMore = (ev: OrderEvent): boolean =>
    (eventDetailMap.value[ev.id]?.length ?? 0) > EVENT_DETAIL_PREVIEW;

  const toggleEventDetails = (id: number) => {
    const next = new Set(expandedEvents.value);
    if (next.has(id)) next.delete(id);
    else next.add(id);
    expandedEvents.value = next;
  };

  /** 时间线按天分组，事件行只显示时分，完整时间放 title */
  const eventClock = (value: string): string => {
    const m = String(value || '').match(/\s(\d{2}:\d{2})/);
    return m ? m[1] : String(value || '');
  };

  const prettyJson = (v: unknown): string => {
    if (v === null || v === undefined || v === '') return '—';
    let obj: unknown = v;
    if (typeof v === 'string') {
      try { obj = JSON.parse(v); } catch { return v; }
    }
    try { return JSON.stringify(obj, null, 2); } catch { return String(v); }
  };

  const openCustomer = () => {
    if (!detail.value?.customer?.id) return;
    window.open(`/manage/customers/list?customer_id=${detail.value.customer.id}`, '_blank');
  };

  const copyText = async (text: any, label = '内容') => {
    const v = String(text ?? '').trim();
    if (!v) return;
    let ok = false;
    try {
      await navigator.clipboard.writeText(v);
      ok = true;
    } catch {
      try {
        const ta = document.createElement('textarea');
        ta.value = v;
        ta.style.position = 'fixed';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        ok = document.execCommand('copy');
        document.body.removeChild(ta);
      } catch { ok = false; }
    }
    if (ok) Message.success(`已复制${label}`);
    else Message.warning('复制失败，请手动复制');
  };

  const load = async (force = false) => {
    if (!props.orderId) return;
    if (!force && loadedId === props.orderId) return;
    loading.value = true;
    try {
      const res = await getOrderDetail(props.orderId);
      detail.value = res.data.order;
      events.value = res.data.events || [];
      expandedEvents.value = new Set();
      pushes.value = res.data.pushes || [];
      callbackLogs.value = res.data.callbackLogs || [];
      logisticsDetail.value = res.data.logistics || null;
      adminNote.value = String(res.data.order?.admin_note || '');
      followDetail.value = null;
      followLoadedId.value = 0;
      loadedId = props.orderId;
      emit('loaded', {
        order: res.data.order,
        events: res.data.events || [],
        pushes: res.data.pushes || [],
        callbackLogs: res.data.callbackLogs || [],
        logistics: res.data.logistics || null,
      });
    } catch {
      detail.value = null;
    } finally {
      loading.value = false;
    }
  };

  const reload = () => load(true);
  const closeDrawer = () => emit('update:visible', false);

  const saveNote = async () => {
    if (!detail.value) return;
    savingNote.value = true;
    try {
      await noteOrder(detail.value.id, adminNote.value);
      detail.value.admin_note = adminNote.value;
      Message.success('备注已保存');
    } finally {
      savingNote.value = false;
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

  const loadFollowDetail = async (orderId = props.orderId, force = false) => {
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
    if (String(key) === 'follow') loadFollowDetail();
  };

  const goFollowWorkbench = () => {
    if (!props.orderId) return;
    closeDrawer();
    router.push({ path: '/follow/index', query: { tab: 'workbench', order_id: String(props.orderId) } });
  };

  const revealIdcard = async () => {
    try {
      const res = await getOrderDetail(props.orderId, true);
      if (detail.value) detail.value.receiver_idcard_plain = res.data.order.receiver_idcard_plain;
    } catch { /* 拦截器提示 */ }
  };

  const emitAction = (action: string, payload?: any) => {
    if (!props.operable) return;
    emit('action', action, payload);
  };
  const openPhotoEditor = () => emitAction('photo-edit', detail.value);
  const copyPhotoLink = () => emitAction('photo-link', detail.value);
  const openPushQuery = (row: OrderPush) => emitAction('push-query', row);
  const openPushDetail = (row: OrderPush) => emitAction('push-detail', row);
  const openRefund = (row: any) => emitAction('refund', row);
  const checkExpressFromDetail = () => emitAction('express-query', detail.value);
  const pushCurrent = () => emitAction('push', detail.value);
  const openExpressCurrent = () => emitAction('express', detail.value);
  const markActivatedCurrent = () => emitAction('activate', detail.value);
  const settleCurrent = () => emitAction('settle', detail.value);
  const cancelCurrent = () => emitAction('cancel', detail.value);
  const blacklistCurrent = (target: 'phone' | 'idcard') => emitAction('blacklist', { target, order: detail.value });

  watch(
    () => [props.visible, props.orderId] as const,
    ([visible]) => {
      if (visible) {
        detailTab.value = 'customer';
        followDetail.value = null;
        loadedId = 0;
        load();
      }
    },
    { immediate: true }
  );

  defineExpose({ reload });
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
  .od-archive-alert {
    margin-bottom: 12px;
  }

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

  .od-product-spec {
    margin-top: 3px;
    color: rgb(var(--orange-6));
    font-size: 12px;
    line-height: 18px;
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

  .od-pay-query {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-top: 10px;
  }

  .od-pay-query + .od-refund {
    margin-top: 10px;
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

  .event-day + .event-day {
    margin-top: 4px;
  }

  .event-day-head {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 10px 0 8px;
    padding-bottom: 4px;
    color: var(--color-text-2);
    font-size: 12px;
    font-weight: 600;
    border-bottom: 1px dashed var(--color-border-1);
  }

  .event-day-head em {
    color: var(--color-text-3);
    font-size: 11px;
    font-style: normal;
    font-weight: 400;
  }

  .event-timeline {
    padding-right: 8px;
  }

  .event-source {
    padding: 0 5px;
    color: var(--color-text-3);
    font-size: 10px;
    line-height: 16px;
    background: var(--color-fill-1);
    border-radius: 3px;
  }

  .event-head {
    display: flex;
    flex-wrap: wrap;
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
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }

  .event-head .arco-tag {
    flex: 0 0 auto;
    margin-top: 2px;
  }

  .event-detail {
    display: flex;
    flex-direction: column;
    gap: 4px;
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
    display: flex;
  }

  .event-more {
    align-self: flex-start;
    height: 20px;
    padding: 0;
    color: rgb(var(--arcoblue-6));
    font-size: 11px;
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



  /* 共享详情基础类（订单管理原详情抽屉也依赖这些类） */
  .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; white-space: nowrap; }
  .copyable { cursor: pointer; }
  .copyable:hover { color: rgb(var(--arcoblue-6)); text-decoration: underline; }
  .price { color: rgb(var(--red-6)); font-weight: 500; white-space: nowrap; }
  .nowrap { white-space: nowrap; }
  .cell-sub { color: var(--color-text-3); font-size: 12px; line-height: 17px; }
  .cell-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; white-space: nowrap; }
  .mb12 { margin-bottom: 12px; }
  .mb16 { margin-bottom: 16px; }
  .mt8 { margin-top: 8px; }
  .mt12 { margin-top: 12px; }
</style>
