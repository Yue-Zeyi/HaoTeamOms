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
          <a-button :loading="exporting" @click="exportCsv">
            <template #icon><icon-download /></template>
            导出 CSV
          </a-button>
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
                  <span v-if="record.commission" class="price">¥{{ moneyText(record.commission) }}</span>
                  <span v-else class="cell-dim">--</span>
                  <span class="cell-dim">/ {{ record.rebateText || '--' }}</span>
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
                    {{ record.operatorText || '—' }}/{{ record.typeText }}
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
          <a-table-column title="客户信息" :width="330" align="center">
            <template #cell="{ record }">
              <div class="cell-group">
                <div class="cell-row">
                  <span class="cell-label">用户姓名</span>
                  <span class="copyable" @click="copyText(record.receiver_name, '姓名')">{{ record.receiver_name }}</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">联系电话</span>
                  <span class="cell-mono copyable" @click="copyText(record.receiver_phone, '手机号')">{{ record.receiver_phone }}</span>
                </div>
                <div class="cell-row">
                  <span class="cell-label">证件号码</span>
                  <span class="cell-mono copyable" @click="copyText(record.receiverIdcard, '身份证')">
                    {{ record.receiverIdcard }}
                    <span v-if="record.idcardAge" class="cell-sub">(年龄:{{ record.idcardAge }})</span>
                  </span>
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
                  <a-button
                    v-if="record.express_no"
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
                    v-if="record.pay_status === 1 && Number(record.pay_amount) > 0"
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
                  <span v-if="record.reject_reason" class="cell-reject">{{ record.reject_reason }}</span>
                  <span v-else>--</span>
                </div>
                <div class="cell-row is-note">
                  <span class="cell-label">财务原因</span>
                  <span>{{ record.financial_reason || '--' }}</span>
                </div>
              </div>
            </template>
          </a-table-column>

          <!-- ========== 操作（垂直排列） ========== -->
          <a-table-column title="操作" :width="130" fixed="right" align="center">
            <template #cell="{ record }">
              <div class="op-vertical">
                <a-button size="mini" long class="op-btn op-green" @click="openDetail(record)">查看详情</a-button>
                <a-button size="mini" long class="op-btn" @click="openEdit(record)">编辑订单</a-button>
                <a-button size="mini" long class="op-btn op-orange" @click="openRepush(record)">重新提交</a-button>
                <a-button size="mini" long class="op-btn op-gray" @click="openNote(record)">添加备注</a-button>
              </div>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-card>

    <!-- 产品详情弹窗 -->
    <a-modal v-model:visible="productVisible" width="640px" title="产品详情" :footer="false">
      <a-spin :loading="productLoading" style="width: 100%">
        <template v-if="productDetail">
          <a-descriptions :column="2" size="medium">
            <a-descriptions-item label="产品名称" :span="2">{{ productDetail.title }}</a-descriptions-item>
            <a-descriptions-item label="产品ID">{{ productDetail.id }}</a-descriptions-item>
            <a-descriptions-item label="类型">{{ productDetail.product_type === 'sim' ? '号卡' : '宽带' }}</a-descriptions-item>
            <a-descriptions-item label="运营商">{{ productDetail.operator || '-' }}</a-descriptions-item>
            <a-descriptions-item label="月租">{{ productDetail.monthly_fee ? '¥' + productDetail.monthly_fee : '-' }}</a-descriptions-item>
            <a-descriptions-item label="通用流量">{{ productDetail.data_general || '-' }}</a-descriptions-item>
            <a-descriptions-item label="定向流量">{{ productDetail.data_directional || '-' }}</a-descriptions-item>
            <a-descriptions-item label="通话">{{ productDetail.voice_minutes || '-' }}</a-descriptions-item>
            <a-descriptions-item label="合约期">{{ productDetail.contract_period || '-' }}</a-descriptions-item>
            <a-descriptions-item label="年龄限制">
              {{ productDetail.age_min || '?' }}-{{ productDetail.age_max || '?' }} 岁
            </a-descriptions-item>
            <a-descriptions-item label="佣金">{{ productDetail.upstream_commission ? '¥' + productDetail.upstream_commission : '-' }}</a-descriptions-item>
            <a-descriptions-item label="结算模式">
              {{ productDetail.rebate_type === 1 ? '月返' : productDetail.rebate_type === 2 ? '秒返' : '-' }}
            </a-descriptions-item>
            <a-descriptions-item label="配送方式">{{ productDetail.delivery_method || '-' }}</a-descriptions-item>
            <a-descriptions-item label="上游编码">{{ productDetail.channel_product_code || '-' }}</a-descriptions-item>
            <a-descriptions-item label="办理材料" :span="2">
              <a-space wrap size="mini">
                <a-tag v-if="productDetail.need_select_number === 1" size="small">选号</a-tag>
                <a-tag v-if="productDetail.need_sms_code === 1" size="small" color="cyan">短信</a-tag>
                <a-tag v-if="productDetail.need_idcard_photos === 1" size="small" color="orange">三照</a-tag>
                <a-tag v-if="productDetail.need_photo4 === 1" size="small" color="purple">四照</a-tag>
              </a-space>
            </a-descriptions-item>
          </a-descriptions>
          <template v-if="productDetail.activation_desc">
            <a-divider orientation="left">激活说明</a-divider>
            <div class="product-desc">{{ productDetail.activation_desc }}</div>
          </template>
          <template v-if="productDetail.first_charge_desc">
            <a-divider orientation="left">首充说明</a-divider>
            <div class="product-desc">{{ productDetail.first_charge_desc }}</div>
          </template>
        </template>
      </a-spin>
    </a-modal>

    <!-- 详情抽屉 -->
    <a-drawer v-model:visible="detailVisible" width="860px" :footer="false">
      <template #title>
        <div class="drawer-title">
          <span class="drawer-order-no">{{ detail?.order_no || '订单详情' }}</span>
          <a-tag v-if="detail" size="small" :color="statusColor(detail.status)">{{ detail.statusText }}</a-tag>
          <a-tag v-if="detail?.numberText" size="small">{{ detail.numberText }}</a-tag>
          <a-tag v-if="detail?.financialText" size="small" color="green">{{ detail.financialText }}</a-tag>
        </div>
      </template>

      <a-spin :loading="detailLoading" style="width: 100%">
        <template v-if="detail">
          <!-- 关键指标条 -->
          <div class="kpi-strip">
            <div class="kpi-item">
              <div class="kpi-label">推送状态</div>
              <div class="kpi-value">
                <a-tag :color="detail.push_status === 1 ? 'arcoblue' : detail.push_status === 2 ? 'red' : 'gray'">
                  {{ pushTextOf(detail) }}
                </a-tag>
              </div>
            </div>
            <div class="kpi-item">
              <div class="kpi-label">支付</div>
              <div class="kpi-value">
                <a-tag :color="detail.pay_status === 1 ? 'green' : detail.pay_status === 2 ? 'orange' : 'gray'">
                  {{ detail.payText || '待支付' }}
                </a-tag>
                <span v-if="Number(detail.pay_amount) > 0" class="price ml6">
                  ¥{{ moneyText(detail.pay_amount) }}
                </span>
              </div>
            </div>
            <div class="kpi-item">
              <div class="kpi-label">佣金</div>
              <div class="kpi-value price">
                {{ detail.commission ? `¥${detail.commission}` : '--' }}
                <span class="cell-sub">{{ rebateLabel(detail.rebate_type) }}</span>
              </div>
            </div>
            <div class="kpi-item">
              <div class="kpi-label">推送次数</div>
              <div class="kpi-value">{{ detail.push_count || 0 }}</div>
            </div>
          </div>

          <a-tabs v-model:active-key="detailTab" type="line" size="medium" class="detail-tabs">
            <!-- ============ 1. 客户信息 ============ -->
            <a-tab-pane key="customer" title="客户信息">
              <a-descriptions :column="2" size="medium" bordered>
                <a-descriptions-item label="姓名">{{ detail.receiver_name }}</a-descriptions-item>
                <a-descriptions-item label="手机号">
                  <span class="mono copyable" @click="copyText(detail.receiver_phone, '手机号')">{{ detail.receiver_phone }}</span>
                </a-descriptions-item>
                <a-descriptions-item label="身份证" :span="2">
                  <a-space>
                    <span class="mono">{{ detail.receiver_idcard_plain || detail.receiver_idcard_masked }}</span>
                    <a-link v-if="!detail.receiver_idcard_plain" @click="revealIdcard">查看明文</a-link>
                    <a-link v-else @click="copyText(detail.receiver_idcard_plain, '身份证')">复制</a-link>
                  </a-space>
                </a-descriptions-item>
                <a-descriptions-item label="收货地区" :span="2">
                  {{ detail.receiver_province }} {{ detail.receiver_city }} {{ detail.receiver_district }}
                  <!-- 行政区划编码：名称可能重复/变更，编码唯一，便于与物流、上游对账 -->
                  <span
                    v-if="detail.receiver_province_code"
                    class="region-code"
                    :title="'行政区划编码（省 / 市 / 区县）'"
                  >
                    {{ detail.receiver_province_code }}
                    <template v-if="detail.receiver_city_code">/{{ detail.receiver_city_code }}</template>
                    <template v-if="detail.receiver_district_code">/{{ detail.receiver_district_code }}</template>
                  </span>
                </a-descriptions-item>
                <a-descriptions-item label="详细地址" :span="2">{{ detail.receiver_address }}</a-descriptions-item>
                <a-descriptions-item label="选号">{{ detail.select_number || '-' }}</a-descriptions-item>
                <a-descriptions-item label="订单来源">
                  <template v-if="detail.promo_user_name || detail.promo_channel_name">
                    <span v-if="detail.promo_user_name" class="src-user">
                      {{ detail.promo_user_name }}<span class="src-code">{{ detail.promo_user_code }}</span>
                    </span>
                    <span v-if="detail.promo_user_name && detail.promo_channel_name" class="src-sep">·</span>
                    <span v-if="detail.promo_channel_name" class="src-channel">{{ detail.promo_channel_name }}</span>
                  </template>
                  <template v-else-if="detail.source">
                    <span class="src-unmatched">未匹配 {{ detail.source }}</span>
                  </template>
                  <template v-else>-</template>
                </a-descriptions-item>
                <a-descriptions-item label="下单 IP">{{ detail.create_ip || '-' }}</a-descriptions-item>
                <a-descriptions-item label="下单时间">{{ detail.created_at }}</a-descriptions-item>
                <a-descriptions-item label="下单 UA" :span="2">
                  <span class="ua-text">{{ detail.create_ua || '-' }}</span>
                </a-descriptions-item>
              </a-descriptions>
            </a-tab-pane>

            <!-- ============ 2. 产品与上游 ============ -->
            <a-tab-pane key="product" title="产品与上游">
              <a-descriptions :column="2" size="medium" bordered>
                <a-descriptions-item label="产品名称" :span="2">
                  {{ detail.product_snapshot?.title || '-' }}
                </a-descriptions-item>
                <a-descriptions-item label="资费">
                  {{ detail.product_snapshot?.monthly_fee ? detail.product_snapshot.monthly_fee + ' 元/月' : '-' }}
                </a-descriptions-item>
                <a-descriptions-item label="产品类型">
                  {{ operatorText(detail.product_snapshot?.operator) }} / {{ detail.productType === 'broadband' ? '宽带' : '号卡' }}
                </a-descriptions-item>
                <a-descriptions-item label="流量">
                  通用 {{ detail.product_snapshot?.data_general || '-' }} / 定向 {{ detail.product_snapshot?.data_directional || '-' }}
                </a-descriptions-item>
                <a-descriptions-item label="通话">{{ detail.product_snapshot?.voice_minutes || '-' }}</a-descriptions-item>
                <a-descriptions-item label="合约期">{{ detail.product_snapshot?.contract_period || '-' }}</a-descriptions-item>
                <a-descriptions-item label="配送方式">{{ detail.product_snapshot?.delivery_method || '-' }}</a-descriptions-item>
              </a-descriptions>

              <a-divider orientation="left">上游推送</a-divider>
              <a-descriptions :column="2" size="medium" bordered>
                <a-descriptions-item label="上游渠道">{{ detail.channelName || '本地产品' }}</a-descriptions-item>
                <a-descriptions-item label="上游单号">
                  <span v-if="detail.channel_order_no" class="mono copyable" @click="copyText(detail.channel_order_no, '上游单号')">
                    {{ detail.channel_order_no }}
                  </span>
                  <span v-else>-</span>
                </a-descriptions-item>
                <a-descriptions-item label="推送状态">
                  <a-tag :color="detail.push_status === 1 ? 'arcoblue' : detail.push_status === 2 ? 'red' : 'gray'">
                    {{ pushTextOf(detail) }}
                  </a-tag>
                </a-descriptions-item>
                <a-descriptions-item label="推送次数">{{ detail.push_count || 0 }}</a-descriptions-item>
                <a-descriptions-item label="提交上游时间" :span="2">{{ detail.submitted_at || '-' }}</a-descriptions-item>
                <a-descriptions-item v-if="detail.reject_reason" label="异常原因" :span="2">
                  <span class="cell-reject">{{ detail.reject_reason }}</span>
                </a-descriptions-item>
              </a-descriptions>

              <template v-if="pushes.length">
                <a-divider orientation="left">推送记录（{{ pushes.length }} 次）</a-divider>
                <a-table :data="pushes" :pagination="false" size="small" :bordered="false">
                  <template #columns>
                    <a-table-column title="#" :width="50">
                      <template #cell="{ record }">{{ record.push_no }}</template>
                    </a-table-column>
                    <a-table-column title="apiOrderId" :width="180">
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
                  </template>
                </a-table>
              </template>
            </a-tab-pane>

            <!-- ============ 3. 支付信息 ============ -->
            <a-tab-pane key="pay" title="支付信息">
              <a-descriptions :column="2" size="medium" bordered>
                <a-descriptions-item label="支付状态">
                  <a-tag :color="detail.pay_status === 1 ? 'green' : detail.pay_status === 2 ? 'orange' : detail.pay_status === 3 ? 'red' : 'gray'">
                    {{ detail.payText || '待支付' }}
                  </a-tag>
                </a-descriptions-item>
                <a-descriptions-item label="支付金额">
                  <span class="price">¥{{ moneyText(detail.pay_amount) }}</span>
                </a-descriptions-item>
                <a-descriptions-item label="支付方式">{{ detail.payMethodText || '-' }}</a-descriptions-item>
                <a-descriptions-item label="支付时间">{{ detail.pay_time || '-' }}</a-descriptions-item>
                <a-descriptions-item label="支付单号" :span="2">
                  <span v-if="detail.pay_transaction_id" class="mono copyable" @click="copyText(detail.pay_transaction_id, '支付单号')">
                    {{ detail.pay_transaction_id }}
                  </span>
                  <span v-else>-</span>
                </a-descriptions-item>
              </a-descriptions>

              <template v-if="detail.pay_status === 1 && Number(detail.pay_amount) > 0">
                <a-divider orientation="left">退款</a-divider>
                <a-space>
                  <a-button status="danger" @click="openRefund(detail)">发起退款</a-button>
                  <span class="cell-sub">退款将原路退回客户支付账户，全额退款后状态变为「已退款」</span>
                </a-space>
              </template>
            </a-tab-pane>

            <!-- ============ 4. 履约与物流 ============ -->
            <a-tab-pane key="fulfill" title="履约与物流">
              <a-descriptions :column="2" size="medium" bordered>
                <a-descriptions-item label="发货状态">
                  <a-tag :color="detail.ship_status === 3 ? 'green' : detail.ship_status === 2 ? 'arcoblue' : 'gray'">
                    {{ shipTextOf(detail) }}
                  </a-tag>
                </a-descriptions-item>
                <a-descriptions-item label="激活状态">
                  <a-tag :color="detail.active_status === 2 ? 'green' : 'gray'">{{ activeTextOf(detail) }}</a-tag>
                </a-descriptions-item>
                <a-descriptions-item label="激活时间">{{ detail.activation_time || '-' }}</a-descriptions-item>
                <a-descriptions-item label="首充金额">
                  <span v-if="detail.recharge_amount" class="price">¥{{ moneyText(detail.recharge_amount) }}</span>
                  <span v-else>-</span>
                </a-descriptions-item>
                <a-descriptions-item label="物流公司">{{ detail.express_company || '-' }}</a-descriptions-item>
                <a-descriptions-item label="物流单号">
                  <span v-if="detail.express_no" class="mono">{{ detail.express_no }}</span>
                  <span v-else>-</span>
                </a-descriptions-item>
                <a-descriptions-item label="ICCID" :span="2">
                  <span class="mono">{{ detail.iccid || '-' }}</span>
                </a-descriptions-item>
                <a-descriptions-item label="发货时间">{{ detail.completed_at || '-' }}</a-descriptions-item>
                <a-descriptions-item label="财务状态">{{ detail.financialText || '-' }}</a-descriptions-item>
                <a-descriptions-item v-if="detail.financial_reason" label="财务原因" :span="2">
                  {{ detail.financial_reason }}
                </a-descriptions-item>
              </a-descriptions>

              <template v-if="Object.keys(detail.photos ?? {}).length">
                <a-divider orientation="left">材料照片</a-divider>
                <div class="photo-grid">
                  <div v-for="(p, key) in detail.photos" :key="key" class="photo-item">
                    <a-image :src="p.file" width="110" height="82" fit="cover" :preview="true" />
                    <div class="photo-label">{{ photoLabel(String(key)) }}</div>
                  </div>
                </div>
              </template>
            </a-tab-pane>

            <!-- ============ 5. 备注与时间线 ============ -->
            <a-tab-pane key="timeline" title="备注与时间线">
              <a-divider orientation="left">内部备注</a-divider>
              <a-textarea v-model="adminNote" :auto-size="{ minRows: 3, maxRows: 6 }" placeholder="仅后台可见，如客户特殊要求、沟通记录等" />
              <a-button size="small" class="mt8" type="primary" @click="saveNote">保存备注</a-button>

              <a-divider orientation="left">操作时间线（{{ events.length }} 条）</a-divider>
              <a-timeline class="event-timeline">
                <a-timeline-item v-for="ev in events" :key="ev.id" :dot-color="eventDotColor(ev.type)">
                  <div class="event-title">{{ ev.title }}</div>
                  <div class="cell-sub">{{ ev.created_at }} · {{ ev.operator }}</div>
                </a-timeline-item>
              </a-timeline>
              <a-empty v-if="!events.length" description="暂无事件记录" />
            </a-tab-pane>
          </a-tabs>

          <!-- 上游要求补传照片时的醒目提示（如极团「待传照片」状态） -->
          <a-alert
            v-if="String(detail.upstream_status_text || '').includes('待传照片')"
            type="warning"
            class="need-photo-alert"
          >
            上游要求补传材料照片（状态：{{ detail.upstream_status_text }}），请点下方「重传照片」重新上传
          </a-alert>

          <!-- 操作按钮区（固定在底部） -->
          <div class="detail-actions">
            <a-button v-if="[1, 5].includes(detail.status)" type="primary" @click="pushCurrent">
              {{ detail.push_count > 0 ? '重推上游' : '推送上游' }}
            </a-button>
            <a-button v-if="[2, 3].includes(detail.status)" @click="openExpressCurrent">填物流</a-button>
            <a-button v-if="[2, 3].includes(detail.status)" @click="markActivatedCurrent">标记已激活</a-button>
            <a-button v-if="detail.photos && Object.keys(detail.photos).length" @click="openResend">重传照片</a-button>
            <a-popconfirm v-if="[1, 2, 5].includes(detail.status)" content="确认取消该订单？" @ok="cancelCurrent">
              <a-button status="danger">取消订单</a-button>
            </a-popconfirm>
            <a-dropdown trigger="click">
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

    <!-- 编辑订单弹窗（全字段） -->
    <a-modal v-model:visible="editVisible" width="720px" :title="`编辑订单 ${editForm.order_no || ''}`">
      <a-alert class="mb12">身份证留空表示不修改；已推送订单修改后需点「重提」同步上游</a-alert>
      <a-form :model="editForm" layout="vertical">
        <a-divider orientation="left">收件信息</a-divider>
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
          <a-col :span="8">
            <a-form-item label="省份"><a-input v-model="editForm.receiver_province" /></a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item label="城市"><a-input v-model="editForm.receiver_city" /></a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item label="区县"><a-input v-model="editForm.receiver_district" /></a-form-item>
          </a-col>
        </a-row>
        <!-- 行政区划编码：下单时由后端按名称反查写入，一般不手改 -->
        <a-alert class="mb12" type="info" :closable="false">
          地址编码由后端按「省/市/区」名称自动反查写入（国标 6 位码）。修改上面的地区名称并保存后，
          编码会随之更新；这里仅供核对，手工改动可能造成编码与名称不一致。
        </a-alert>
        <a-row :gutter="16">
          <a-col :span="8">
            <a-form-item label="省份编码" extra="GB/T 2260，6 位">
              <a-input v-model="editForm.receiver_province_code" maxlength="6" placeholder="如 510000" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item label="城市编码" extra="6 位">
              <a-input v-model="editForm.receiver_city_code" maxlength="6" placeholder="如 510100" />
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item label="区县编码" extra="6 位">
              <a-input v-model="editForm.receiver_district_code" maxlength="6" placeholder="如 510107" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item label="详细地址">
          <a-input v-model="editForm.receiver_address" :max-length="255" />
        </a-form-item>
        <a-form-item label="选号">
          <a-input v-model="editForm.select_number" placeholder="留空表示不选号" />
        </a-form-item>

        <a-divider orientation="left">订单字段</a-divider>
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
            <a-form-item label="物流公司"><a-input v-model="editForm.express_company" /></a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item label="物流单号"><a-input v-model="editForm.express_no" /></a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item label="ICCID"><a-input v-model="editForm.iccid" /></a-form-item>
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
            <a-form-item label="订单来源">
              <a-select v-model="editForm.promo_channel_id" placeholder="选择销售渠道" allow-clear>
                <a-option v-for="sc in salesOptions" :key="sc.value" :value="sc.value">{{ sc.label }}</a-option>
              </a-select>
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item label="异常原因">
          <a-input v-model="editForm.reject_reason" :max-length="255" />
        </a-form-item>
        <a-form-item label="内部备注">
          <a-textarea v-model="editForm.admin_note" :auto-size="{ minRows: 2, maxRows: 4 }" />
        </a-form-item>

        <a-divider orientation="left">支付信息</a-divider>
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
          <a-col :span="12">
            <a-form-item label="支付单号" extra="支付平台返回的交易号，线下收款可手工补录">
              <a-input v-model="editForm.pay_transaction_id" :max-length="64" placeholder="支付宝/微信/易支付交易号" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item label="支付时间">
              <a-input :model-value="editForm.pay_time || ''" disabled placeholder="支付成功时自动写入" />
            </a-form-item>
          </a-col>
        </a-row>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="editVisible = false">取消</a-button>
          <a-button type="primary" :loading="editSaving" @click="submitEdit">保存</a-button>
        </a-space>
      </template>
    </a-modal>

    <!-- 重提弹窗 -->
    <a-modal v-model:visible="repushVisible" title="重新提交上游" :mask-closable="false">
      <a-alert class="mb12">
        重提会生成新的上游单号（原单号作废），可切换产品后提交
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
          />
        </a-form-item>
        <div class="repush-hint">当前产品：{{ repushForm.currentTitle }}</div>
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
    <a-modal v-model:visible="expressQueryVisible" title="物流轨迹" :footer="false" :width="520">
      <a-spin :loading="expressQueryLoading" style="width: 100%">
        <div v-if="expressQueryResult">
          <a-descriptions :column="2" size="small" class="mb16">
            <a-descriptions-item label="运单号">{{ expressQueryResult.express_no }}</a-descriptions-item>
            <a-descriptions-item label="快递公司">{{ expressQueryResult.company || '--' }}</a-descriptions-item>
          </a-descriptions>
          <a-timeline v-if="expressQueryResult.traces?.length">
            <a-timeline-item v-for="(t, i) in expressQueryResult.traces" :key="i">
              <div class="trace-text">{{ t.status || t.context || t.desc || JSON.stringify(t) }}</div>
              <div class="trace-time">{{ t.time || t.ftime || t.datetime || '' }}</div>
            </a-timeline-item>
          </a-timeline>
          <a-empty v-else description="暂无物流轨迹" />
        </div>
      </a-spin>
    </a-modal>

    <!-- 重传照片弹窗 -->
    <a-modal v-model:visible="resendVisible" title="重传材料照片" @before-ok="submitResend">
      <a-alert class="mb12">上传后点击对应材料完成替换；保存时同步重传给上游</a-alert>
      <a-form :model="resendTokens" layout="vertical">
        <a-form-item v-for="label in ['身份证人像面', '身份证国徽面', '手持身份证', '第四照']" :key="label" :label="label" :field="photoKeyByLabel(label)">
          <a-upload :custom-request="makeUploader(label)" :show-file-list="false" accept="image/*">
            <template #upload-button>
              <a-space>
                <a-button size="small">
                  <template #icon><icon-upload /></template>
                  选择图片
                </a-button>
                <a-tag v-if="resendTokens[photoKeyByLabel(label)]" color="green">已选</a-tag>
              </a-space>
            </template>
          </a-upload>
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import type { RequestOption, UploadRequest } from '@arco-design/web-vue';
  import type { HttpResponse } from '@/api/interceptor';
  import { getProductList, getProductDetail, getChannels } from '@/api/channel';
  import { blacklistFromOrder } from '@/api/risk';
  import { getSalesAll, getAdminList } from '@/api/admin';
  import { moneyShort } from '@/utils';
  import {
    getOrderList, getOrderDetail, pushOrder, noteOrder, cancelOrder, setOrderExpress,
    markOrderActivated, uploadOrderPhoto, resendOrderPhotos, updateOrder,
    checkOrderOnline, checkOrderExpress, refundOrder,
    OrderRow, OrderDetail, OrderEvent, OrderPush,
  } from '@/api/order';

  const statusLabels: Record<string, string> = { 1: '待处理', 2: '处理中', 3: '已发货', 4: '已激活', 5: '异常', 6: '已取消' };
  const photoLabels: Record<string, string> = {
    idcard_front: '身份证人像面', idcard_back: '身份证国徽面', idcard_hand: '手持身份证', photo4: '第四照',
  };
  const photoKeyByLabel = (label: string) =>
    Object.keys(photoLabels).find((k) => photoLabels[k] === label) ?? '';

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
    payStatus: undefined,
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

  const queryItems = computed(() => [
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
      field: 'payStatus', label: '支付状态', type: 'select' as const,
      options: [
        { label: '待支付', value: 0 }, { label: '已支付', value: 1 },
        { label: '已退款', value: 2 }, { label: '支付失败', value: 3 },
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
  ]);
  const list = ref<OrderRow[]>([]);
  const badges = ref<Record<string, number>>({});
  const total = ref(0);
  const loading = ref(true);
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
  const allProducts = ref<Array<{ label: string; value: number }>>([]);

  const editVisible = ref(false);
  const editSaving = ref(false);
  const editForm = ref<Record<string, any>>({});
  const detailVisible = ref(false);
  const detailTab = ref('customer');
  const detailLoading = ref(false);
  const detail = ref<OrderDetail | null>(null);
  const events = ref<OrderEvent[]>([]);
  const pushes = ref<OrderPush[]>([]);
  const adminNote = ref('');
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
  const resendVisible = ref(false);
  const resendTokens = ref<Record<string, string>>({});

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

  const checkExpress = async (row: OrderRow) => {
    expressQueryVisible.value = true;
    expressQueryLoading.value = true;
    expressQueryResult.value = null;
    try {
      const res = await checkOrderExpress(row.id);
      expressQueryResult.value = res.data;
    } catch {
      expressQueryVisible.value = false;
    } finally {
      expressQueryLoading.value = false;
    }
  };

  // ---- 导出 CSV ----
  const exporting = ref(false);
  const exportCsv = async () => {
    exporting.value = true;
    try {
      const params = new URLSearchParams();
      ['orderNo','channelOrderNo','receiverPhone','receiverName','selectNumber','iccid','expressNo','source','channelProductCode','channelNote','payTxnId','noteKeyword'].forEach((k) => {
        if (queryForm[k]) params.append(k, queryForm[k]);
      });
      if (queryForm.status !== undefined) params.append('status', queryForm.status);
      if (queryForm.pushStatus !== undefined) params.append('pushStatus', queryForm.pushStatus);
      if (queryForm.payStatus !== undefined) params.append('payStatus', queryForm.payStatus);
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
  const eventDotColor = (type: string) =>
    ({
      push: 'arcoblue', push_fail: 'red', pay_success: 'green', refund: 'orange',
      refund_fail: 'red', callback: 'arcoblue', callback_reject: 'orangered',
      h5_create: 'gray', manual: 'gray',
    } as Record<string, string>)[type] ?? 'gray';

  const load = async () => {
    loading.value = true;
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
        payStatus: queryForm.payStatus,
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
      financialStatus: undefined, payStatus: undefined, productId: undefined, operator: undefined,
      channelId: undefined, channelProductCode: '', channelNote: '', payTxnId: '', noteKeyword: '',
      source: '', productType: undefined, promoChannelId: undefined, promoUserId: undefined, hasReject: undefined, dateRange: [],
    });
    reload();
  };
  const loadProductOptions = async () => {
    try {
      const res = await getProductList({ page: 1, pageSize: 200 });
      productOptions.value = (res.data.list ?? []).map((p: any) => ({ label: p.title, value: p.id }));
      // 加载渠道选项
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
  const openEdit = (record: OrderRow) => {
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
      express_company: (record as any).express_company ?? '',
      express_no: (record as any).express_no ?? '',
      iccid: (record as any).iccid ?? '',
      commission: (record as any).commission ?? null,
      recharge_amount: (record as any).recharge_amount ?? null,
      source: (record as any).source ?? '',
    promo_channel_id: (record as any).promoChannelId ?? undefined,
      reject_reason: (record as any).reject_reason ?? '',
      admin_note: record.admin_note ?? '',
      pay_status: record.pay_status ?? undefined,
      pay_amount: record.pay_amount ?? 0,
      pay_method: record.pay_method ?? undefined,
      pay_transaction_id: record.pay_transaction_id ?? '',
      pay_time: record.pay_time ?? '',
    };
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
      title: '取消订单',
      content: `确认取消订单 ${record.order_no}？取消后不可恢复。`,
      okButtonProps: { status: 'danger' },
      onOk: () => cancel(record),
    });
  };

  const openDetail = async (row: OrderRow) => {
    currentId.value = row.id;
    detailTab.value = 'customer';
    detailVisible.value = true;
    detailLoading.value = true;
    try {
      const res = await getOrderDetail(row.id);
      detail.value = res.data.order;
      events.value = res.data.events ?? [];
      pushes.value = res.data.pushes ?? [];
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
  // 打开产品详情弹窗
  const openProduct = async (record: OrderRow) => {
    productVisible.value = true;
    productLoading.value = true;
    productDetail.value = null;
    try {
      const res = await getProductDetail(record.product_id);
      productDetail.value = res.data;
    } catch {
      Message.error('产品不存在或已删除');
      productVisible.value = false;
    } finally {
      productLoading.value = false;
    }
  };

  // 重提（可选产品重新提交上游）
  const openRepush = async (record: OrderRow) => {
    if ([4, 6].includes(record.status)) {
      Message.warning('已激活 / 已取消的订单不可重提');
      return;
    }
    repushForm.value = {
      id: record.id,
      order_no: record.order_no,
      productId: record.product_id,
      currentTitle: record.product_title,
    };
    repushVisible.value = true;
    if (!allProducts.value.length) {
      try {
        const res = await getProductList({ page: 1, pageSize: 200, status: 1 });
        allProducts.value = (res.data.list ?? [])
          .filter((p: any) => p.source_type === 2)
          .map((p: any) => ({ label: `${p.title}（${p.channel_product_code}）`, value: p.id }));
      } catch { /* ignore */ }
    }
  };

  const submitRepush = async () => {
    repushSaving.value = true;
    try {
      const res = (await pushOrder(repushForm.value.id, repushForm.value.productId)) as unknown as HttpResponse<null>;
      Message.success(res.msg || '重提成功');
      repushVisible.value = false;
      load();
    } catch {
      /* interceptor */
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
      ['status', 'number_status', 'financial_status'].forEach((k) => {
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
      afterAction('订单已取消');
    } catch {
      /* 提示 */
    }
  };
  const cancelCurrent = () => cancelOrder(currentId.value).then(() => afterAction('订单已取消'));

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

  // 重传照片
  const openResend = () => {
    resendTokens.value = {};
    resendVisible.value = true;
  };

  /**
   * 列表里点「待传照片」直接开重传弹窗
   *
   * 重传弹窗依赖 detail（要展示已有照片、提交时用 detail.id），
   * 所以从列表进来时先拉一次详情再开窗。
   */
  const openResendFor = async (record: any) => {
    // 只取数据，不打开详情抽屉（用户点的是「去补传」，不该被弹窗挡住）
    if (detail.value?.id !== record.id) {
      currentId.value = record.id;
      try {
        const res = await getOrderDetail(record.id);
        detail.value = res.data.order;
        events.value = res.data.events ?? [];
        pushes.value = res.data.pushes ?? [];
      } catch (e: any) {
        Message.error(e?.message || '订单详情加载失败');
        return;
      }
    }
    openResend();
  };

  /** 是否展示「待传照片」标记：上游状态文字命中 + 订单未终态 */
  const needPhoto = (record: any) =>
    String(record.upstream_status_text ?? '').includes('待传照片')
    && ![3, 4, 6].includes(Number(record.status));
  const makeUploader = (label: string) => {
    return (option: RequestOption): UploadRequest => {
      uploadOrderPhoto(option.fileItem!.file as File)
        .then((res) => {
          resendTokens.value = { ...resendTokens.value, [photoKeyByLabel(label)]: res.data.token };
          Message.success(`${label} 已选`);
          option.onSuccess(res.data);
        })
        .catch((e) => option.onError(e));
      return { abort: () => undefined };
    };
  };
  const submitResend = async () => {
    if (Object.keys(resendTokens.value).length === 0) {
      Message.warning('请先选择要重传的照片');
      return false;
    }
    try {
      await resendOrderPhotos(currentId.value, resendTokens.value);
      afterAction('照片已重传');
      return true;
    } catch {
      return false;
    }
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
    load();
    loadProductOptions();
    loadSalesOptions();
    loadOwnerOptions();
  });
</script>

<script lang="ts">
  export default { name: 'OrderList' };
</script>

<style scoped lang="less">


  // ===== 订单详情抽屉 =====
  .drawer-title {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .drawer-order-no {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 15px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  }

  .kpi-strip {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 12px;
    padding: 14px 16px;
    margin-bottom: 4px;
    background: var(--color-fill-1);
    border-radius: 8px;
  }

  .kpi-item {
    min-width: 0;
  }

  .kpi-label {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
  }

  .kpi-value {
    display: flex;
    align-items: center;
    gap: 4px;
    margin-top: 4px;
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 14px;
    line-height: 22px;
    white-space: nowrap;
  }

  .ml6 {
    margin-left: 2px;
  }

  .detail-tabs {
    margin-top: 4px;

    :deep(.arco-tabs-content) {
      max-height: calc(100vh - 320px);
      padding-top: 16px;
      overflow-y: auto;
    }
  }

  .ua-text {
    color: var(--color-text-3);
    font-size: 12px;
    word-break: break-all;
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

  .event-timeline {
    max-height: 420px;
    padding-right: 8px;
    overflow-y: auto;
  }

  .event-title {
    color: var(--color-text-1);
    font-size: 13px;
    line-height: 20px;
  }

  .detail-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    padding: 12px 0 0;
    margin-top: 16px;
    border-top: 1px solid var(--color-border-1);
  }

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

  .trace-text {
    color: var(--color-text-1);
    font-size: 13px;
  }

  .trace-time {
    margin-top: 2px;
    color: var(--color-text-3);
    font-size: 12px;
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
  // 产品类型：统一纯文本，不区分样式（移动/号卡、联通/宽带）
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

  // 只有内部备注这类长文本才允许省略
  .cell-row.is-note > :last-child {
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .op-vertical {
    display: flex;
    flex-direction: column;
    gap: 4px;
    align-items: stretch;
    height: 100%;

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

  // 操作列单元格占满高度，按钮垂直均分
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
</style>
