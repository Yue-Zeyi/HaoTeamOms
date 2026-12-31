<template>
  <div class="container">
    <Breadcrumb :items="['menu.products']" />
    <a-card class="general-card">
      <QueryFilter
        :model="queryForm"
        :items="queryItems"
        @search="onSearch"
        @reset="resetQuery"
      >
        <template #actions>
          <SavedViews
            module="product"
            :model="queryForm"
            :auto-apply-default="!route.query.keyword"
            @apply="applySavedView"
          />
        </template>
      </QueryFilter>
      <a-divider style="margin: 4px 0 12px 0" />
      <div class="product-toolbar">
        <div class="type-tabs" role="tablist" aria-label="产品类型">
          <button
            v-for="t in productTypeTabs"
            :key="t.value"
            type="button"
            class="type-tab"
            :class="{ active: currentProductType === t.value }"
            role="tab"
            :aria-selected="currentProductType === t.value"
            @click="switchProductType(t.value)"
          >
            {{ t.label }}
          </button>
        </div>

        <a-space :size="12" class="toolbar-actions">
          <template v-if="canBatch">
            <span v-if="selectedIds.length" class="sel-count">已选 {{ selectedIds.length }}</span>
            <a-checkbox
              :model-value="allSelected"
              :indeterminate="someSelected"
              @change="toggleSelectAll"
            >
              全选当页
            </a-checkbox>
          </template>
          <a-dropdown v-if="canBatch" :disabled="!selectedIds.length" @select="onBatchAction">
            <a-button :disabled="!selectedIds.length">
              批量操作
              <icon-down style="margin-left: 4px" />
            </a-button>
            <template #content>
                <a-doption v-if="perm.has('product.write')" value="online">批量上架</a-doption>
                <a-doption v-if="perm.has('product.write')" value="offline">批量下架</a-doption>
                <a-doption v-if="perm.has('product.write')" value="sort_top" divided>批量置顶</a-doption>
                <a-doption v-if="perm.has('product.write')" value="sort_untop">取消置顶</a-doption>
                <a-doption v-if="perm.has('product.write')" value="sort_first">移到最前</a-doption>
                <a-doption v-if="perm.has('product.write')" value="sort_last">移到最后</a-doption>
                <a-doption v-if="perm.has('product.del')" value="delete" class="batch-danger" divided>批量删除</a-doption>
            </template>
          </a-dropdown>
          <a-button v-if="perm.has('product.write')" type="primary" @click="openEdit()">
            <template #icon><icon-plus /></template>
            新建产品
          </a-button>
          <a-button v-if="perm.has('product.import')" @click="openImport">
            <template #icon><icon-cloud-download /></template>
            从上游导入
          </a-button>
          <a-button v-if="perm.has('product.write')" @click="sortVisible = true">
            <template #icon><icon-swap /></template>
            排序管理
          </a-button>
          <a-tooltip content="刷新">
            <div class="action-icon" @click="load"><icon-refresh :size="18" /></div>
          </a-tooltip>
        </a-space>
      </div>
      <!-- ===== 卡片网格布局 ===== -->
      <a-alert v-if="loadError" type="error" class="mb12">
        {{ loadError }}
        <a-button size="mini" type="text" @click="load">重新加载</a-button>
      </a-alert>
      <a-spin :loading="loading" style="width: 100%">
        <div class="product-grid">
          <div
            v-for="p in list"
            :key="p.id"
            class="product-card is-clickable"
            :class="{ 'is-selected': isSelected(p.id) }"
            title="点击查看详情"
            @click="openDetail(p)"
          >
            <!-- 多选：卡片左上角，点击不打开详情 -->
            <div v-if="canBatch" class="card-select" @click.stop>
              <a-checkbox
                :model-value="isSelected(p.id)"
                @change="(v) => toggleSelect(p.id, v)"
              />
            </div>
            <!--
              第一层：封面 + 标题/运营商 + 描述 + 关键要求
                左：封面（含产品 ID）
                右第一行：标题 + 运营商标签 + 状态
                右第二行：资费描述（副标题）
                右第三行：月返/秒返 · 照片需求 · 验证要求
            -->
            <!-- 置顶：C 端和后台都排在最前；黄色实心表示已置顶 -->
            <button
              v-if="perm.has('product.write')"
              type="button"
              class="card-top-btn"
              :class="{ 'is-top': Number(p.is_top) === 1 }"
              :title="Number(p.is_top) === 1 ? '取消置顶' : '置顶（C端优先展示）'"
              :disabled="togglingTopId === p.id"
              @click.stop="toggleTop(p)"
            >
              <icon-pushpin />
            </button>
            <!-- 上下架开关：卡片右上角，与标题行同高 -->
            <a-tooltip v-if="perm.has('product.write')" :content="p.status === 1 ? '已上架，点击下架' : '已下架，点击上架'" mini>
              <a-switch
                :model-value="p.status === 1"
                size="small"
                class="card-status-switch"
                :loading="togglingId === p.id"
                @click.stop
                @change="(v: string | number | boolean) => toggleStatus(p, !!v)"
              />
            </a-tooltip>
            <a-tag v-else class="card-status-switch" :color="p.status === 1 ? 'green' : 'gray'" size="small">
              {{ p.status === 1 ? '已上架' : '已下架' }}
            </a-tag>

            <div class="card-head">
              <div class="card-cover">
                <img v-if="p.cover_img" :src="p.cover_img" alt="" />
                <div v-else class="cover-empty"><icon-image /></div>
                <span class="card-id">#{{ p.id }}</span>
                <span class="card-sort">排序 {{ p.sort }}</span>
              </div>

              <div class="card-head-main">
                <!-- 标题行：运营商标签跟在标题后面（与标题同排，不再占描述行） -->
                <div class="head-line1">
                  <a-tag v-if="isDeviceRow(p)" size="small" color="purple" class="head-tag">设备</a-tag>
                  <a-tag v-else-if="p.operatorText" size="small" :color="opColor(p.operator || '')" class="head-tag">
                    {{ p.operatorText }}
                  </a-tag>
                  <span class="card-title" :title="p.title">{{ p.title }}</span>
                  <a-tag v-if="Number(p.spec_count) > 0" color="purple" size="small" class="head-tag">多规格 {{ p.spec_count }}</a-tag>
                  <a-tag v-if="Number(p.hide_in_shop) === 1" color="gold" size="small" class="head-tag">店铺隐藏</a-tag>
                  <a-tag v-if="Number(p.service_mode) === 1" color="orange" size="small" class="head-tag">直接跳转</a-tag>
                  <a-tag v-else-if="Number(p.service_mode) === 2" color="orange" size="small" class="head-tag">下单后跳转</a-tag>
                  <a-tag v-if="Number(p.openapi_enabled) === 1" color="purple" size="small" class="head-tag">API</a-tag>
                  <a-tag v-if="p.status !== 1" color="gray" size="small" class="head-tag">{{ p.statusText }}</a-tag>
                </div>

                <div v-if="!isDeviceRow(p)" class="head-line2" :title="p.subtitle">{{ p.subtitle || '—' }}</div>

                <!-- 卖点：中性浅灰胶囊，弱化展示；设备同样展示 -->
                <div v-if="(p.selling_points || []).length" class="selling-tags">
                  <span v-for="pt in (p.selling_points || []).slice(0, 4)" :key="pt" class="selling-tag">
                    {{ pt }}
                  </span>
                </div>
              </div>
            </div>

            <!--
              第二层：对接信息 + 卖点
                第一行：对接渠道 / 上游产品编码 / 渠道备注
                第二行：产品卖点标签
            -->
            <div class="card-mid">
              <!--
                对接信息：对接：渠道 编码 [备注]
                编码可点击复制（运营经常要把编码贴到上游后台查单）
              -->
              <div v-if="!isDeviceRow(p) && perm.has('product.upstream_info_view')" class="mid-row">
                <span class="mid-origin">
                  <span class="mid-dim">对接渠道：</span>
                  <span class="mid-channel" :title="p.channelName || '本地'">{{ p.channelName || '本地' }}</span>
                </span>
                <button
                  v-if="p.channel_product_code"
                  type="button"
                  class="mid-code"
                  :title="`点击复制 ${p.channel_product_code}`"
                  @click.stop="copyText(String(p.channel_product_code), '上游编码')"
                >
                  <span>{{ p.channel_product_code }}</span>
                  <icon-copy />
                </button>
                <span v-if="p.channel_note" class="mid-note" :title="p.channel_note">
                  [{{ p.channel_note }}]
                </span>
              </div>

              <!--
                要求项（原在头部第三行，与卖点对调）：
                支付、选号、照片、验证一律显示，含「无需 xx」——
                运营扫一眼就知道这产品要不要材料，不用去详情里查
              -->
              <div class="req-row">
                <span
                  class="req-item"
                  :class="Number(p.sale_price) > 0 ? 'is-paid' : 'is-free'"
                >
                  <span class="req-icon">
                    <icon-tag v-if="Number(p.sale_price) > 0" />
                    <icon-gift v-else />
                  </span>
                  {{ Number(p.sale_price) > 0 ? `付费¥${moneyText(p.sale_price)}` : '免费下单' }}
                </span>
                <template v-if="isDeviceRow(p)">
                  <span class="req-item">
                    <span class="req-icon">
                      <svg viewBox="0 0 24 24" width="13" height="13" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M3 7h11v9H3z" />
                        <path d="M14 10h3.2l2.8 3.2V16h-6z" />
                        <circle cx="7" cy="18" r="1.6" />
                        <circle cx="17.2" cy="18" r="1.6" />
                      </svg>
                    </span>{{ p.delivery_method || '—' }}
                  </span>
                  <span class="req-item">
                    <span class="req-icon"><icon-apps /></span>支持 {{ p.operatorText || '—' }}
                  </span>
                </template>
                <template v-else>
                  <span class="req-item" :class="{ 'is-none': Number(p.need_select_number) !== 1 }">
                    <span class="req-icon"><icon-apps /></span>{{ Number(p.need_select_number) === 1 ? '可选号' : '无需选号' }}
                  </span>
                  <span class="req-item" :class="{ 'is-none': photoText(p) === '无需照片' }">
                    <span class="req-icon"><icon-camera /></span>{{ photoText(p) }}
                  </span>
                  <span class="req-item" :class="{ 'is-none': Number(p.verify_mode) === 0 }">
                    <span class="req-icon"><icon-safe /></span>{{ verifyLabel(p.verify_mode) }}
                  </span>
                </template>
              </div>

              <!-- 商品级累计表现（访问统计上线后开始累计） -->
              <div
                class="prod-metrics"
                title="订单=累计订单量；发货=已发货或已激活；激活=已激活订单；转化=访问统计上线后的订单量/商品访问量（访问量≥5 才计算）；异常=失败或异常/订单量；退款仅在产生退款时显示"
              >
                <span title="累计订单量">订单 <b>{{ p.orders_total ?? 0 }}</b></span>
                <span title="已发货或已激活">发货 <b>{{ p.shipped_total ?? 0 }}</b></span>
                <span v-if="!isDeviceRow(p)" title="已激活">激活 <b>{{ p.active_total ?? 0 }}</b></span>
                <span>转化 <b>{{ rateText(p.conversion_rate) }}</b></span>
                <span>异常 <b :class="{ 'is-warn': Number(p.exception_rate) > 0 }">{{ rateText(p.exception_rate) }}</b></span>
                <span v-if="Number(p.refund_rate) > 0">退款 <b class="is-warn">{{ rateText(p.refund_rate) }}</b></span>
              </div>

              <!-- 定时下架：已上架且设了时间的才提示 -->
              <div v-if="p.take_down_time && p.status === 1" class="mid-timer">
                <icon-clock-circle />
                定时下架 {{ p.take_down_time.slice(0, 16) }}
              </div>
            </div>

            <!--
              第三层：金额 + 操作
                金额去掉「佣金」「售价」标签（¥ 与颜色已能区分），
                否则横向空间不足，标签会被挤成竖排
            -->
            <div class="card-foot">
              <!--
                佣金把「月返/秒返」合并进金额，如「月返¥119」，不再单独占一个要求项；
                支付信息已在要求行显示，此处不再重复售价。
              -->
              <div class="foot-money">
                <span v-if="perm.has('product.commission_view') && Number(p.upstream_commission ?? 0) > 0" class="money-commission" title="推广佣金">
                  <span
                    v-if="p.rebateText"
                    class="commission-type"
                    :class="Number(p.rebate_type) === 2 ? 'is-seconds' : 'is-monthly'"
                  >{{ p.rebateText }}</span>
                  <span class="commission-amount">¥{{ moneyText(p.upstream_commission) }}</span>
                </span>
              </div>

              <!-- 详情已改为点击整张卡片触发，这里只保留动作按钮 -->
              <div class="foot-actions" @click.stop>
                <a-button v-if="perm.has('product.write')" size="mini" class="op-btn" @click="openEdit(p)">编辑</a-button>
                <a-button
                  v-if="perm.has('product.write')"
                  size="mini"
                  class="op-btn"
                  :loading="cloningId === p.id"
                  @click="cloneOne(p)"
                >克隆</a-button>
                <a-button size="mini" class="op-btn op-green" @click="openShare(p)">推广</a-button>
                <a-button v-if="perm.has('product.del')" size="mini" class="op-btn op-danger-btn" @click="confirmRemove(p)">删除</a-button>
              </div>
            </div>
          </div>
        </div>
        <div v-if="!list.length && !loading && !loadError" class="page-empty">暂无产品，点击「新建产品」或「从上游导入」</div>
      </a-spin>

      <!-- 分页 -->
      <div class="card-pager">
        <a-pagination
          :total="pagination.total"
          :current="pagination.current"
          :page-size="pagination.pageSize"
          show-total
          show-jumper
          @change="onPage"
        />
      </div>
    </a-card>

    <!-- 产品详情弹窗（只读；产品页与订单页共用同一组件） -->
    <ProductDetail v-model:visible="detailVisible" :product="detailData" :loading="detailLoading" />

    <!-- 编辑/新建产品抽屉（Tab 分组） -->
    <a-drawer
      v-model:visible="editVisible"
      :width="1080"
      :title="form.id ? `编辑产品 #${form.id}` : '新建产品'"
      :mask-closable="false"
      :esc-to-close="false"
    >
      <a-tabs v-model:active-key="formTab" type="line" size="large">
        <!-- ========== Tab1 基础信息 ========== -->
        <a-tab-pane key="basic" title="基础信息">
          <a-form :model="form" layout="vertical" class="form-block">
            <a-row :gutter="16">
              <a-col :span="12">
                <a-form-item label="产品类型" required field="product_type">
                  <a-radio-group v-model="form.product_type" type="button" @change="onProductTypeChange">
                    <a-radio value="sim">号卡</a-radio>
                    <a-radio value="broadband">宽带</a-radio>
                    <a-radio value="device">设备</a-radio>
                  </a-radio-group>
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item v-if="isDeviceForm" label="支持运营商（多选）" field="supported_operators">
                  <a-select
                    v-model="form.supported_operators"
                    multiple
                    allow-clear
                    placeholder="请选择设备支持的运营商"
                  >
                    <a-option value="mobile">移动</a-option>
                    <a-option value="unicom">联通</a-option>
                    <a-option value="telecom">电信</a-option>
                    <a-option value="broadcast">广电</a-option>
                  </a-select>
                </a-form-item>
                <a-form-item v-else label="运营商" field="operator">
                  <a-select v-model="form.operator" allow-clear placeholder="宽带可不选">
                    <a-option value="mobile">移动</a-option>
                    <a-option value="unicom">联通</a-option>
                    <a-option value="telecom">电信</a-option>
                    <a-option value="broadcast">广电</a-option>
                  </a-select>
                </a-form-item>
              </a-col>
            </a-row>
            <a-form-item label="产品标题" required field="title">
              <a-input v-model="form.title" :max-length="100" show-word-limit :placeholder="isDeviceForm ? '如：随身 WiFi 4G 版' : '如：电信太原白虹卡39元包150G'" />
            </a-form-item>
            <a-form-item :label="isDeviceForm ? '副标题（详情页可选）' : '资费摘要（卡片副标题）'" field="subtitle">
              <a-input v-model="form.subtitle" :max-length="200" show-word-limit :placeholder="isDeviceForm ? '可留空，不参与设备卡片展示' : '如：39元包150G通用+300分钟'" />
            </a-form-item>
            <a-form-item v-if="!isDeviceForm" label="归属地说明" field="location_desc" extra="展示在 C 端商品卡与详情，如「成都」；上游导入时会自动填充">
              <a-input v-model="form.location_desc" :max-length="100" show-word-limit placeholder="如：成都" />
            </a-form-item>
            <a-form-item label="卖点标签（回车添加，最多 6 个）" field="selling_points">
              <a-input-tag v-model="form.selling_points" placeholder="如：19元192G，回车添加" :max-tag-count="6" allow-clear />
            </a-form-item>
            <a-row :gutter="16">
              <a-col :span="12">
                <a-form-item
                  label="综合排序值（越大越靠前）"
                  field="sort"
                  extra="置顶优先；同值按新品优先；只影响 C 端「综合」排序"
                >
                  <a-input-number v-model="form.sort" :min="0" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item label="上架状态" field="status">
                  <a-radio-group v-model="form.status" type="button">
                    <a-radio :value="0">草稿</a-radio>
                    <a-radio :value="1">上架</a-radio>
                    <a-radio :value="2">下架</a-radio>
                  </a-radio-group>
                </a-form-item>
              </a-col>
            </a-row>

            <a-form-item
              label="店铺展示"
              field="hide_in_shop"
              extra="选择「仅分享链接可见」后，产品不会出现在店铺首页、搜索和筛选结果中，只能通过单独分享的产品详情链接进入下单；后台仍可在「推广」中获取链接和海报"
            >
              <a-radio-group v-model="form.hide_in_shop" type="button">
                <a-radio :value="0">店铺正常展示</a-radio>
                <a-radio :value="1">仅分享链接可见</a-radio>
              </a-radio-group>
            </a-form-item>

            <a-divider orientation="left">办理方式</a-divider>
            <a-form-item
              label="办理方式"
              field="service_mode"
              extra="系统内下单：正常走订单流程；直接跳转外链：点击办理直接打开链接、不创建订单；下单后跳转外链：先创建订单，免费单下单后 / 付费单支付成功后自动跳转"
            >
              <a-radio-group v-model="form.service_mode" type="button">
                <a-radio :value="0">系统内下单</a-radio>
                <a-radio :value="1">直接跳转外链</a-radio>
                <a-radio :value="2">下单后跳转外链</a-radio>
              </a-radio-group>
            </a-form-item>
            <a-form-item
              v-if="Number(form.service_mode) !== 0"
              label="跳转链接"
              required
              field="redirect_url"
              extra="仅支持 http/https；可使用占位符 {order_no} 订单号、{order_id} 订单ID、{spec_id} 规格ID（下单后跳转模式可用）"
            >
              <a-input v-model="form.redirect_url" :max-length="1000" show-word-limit placeholder="https://example.com/apply?order={order_no}" />
            </a-form-item>

            <!--
              定时下架
              由 product:offline 命令每分钟扫描，到期自动把 status 改为 2（下架）。
              清空表示取消定时；时间必须在未来（保存时前端校验）。
            -->
            <a-row :gutter="16">
              <a-col :span="8">
                <a-form-item
                  label="定时下架"
                  field="take_down_time"
                  extra="到时间后自动下架（宝塔每分钟扫描）。留空则不自动下架"
                >
                  <a-date-picker
                    v-model="form.take_down_time"
                    show-time
                    value-format="YYYY-MM-DD HH:mm:ss"
                    format="YYYY-MM-DD HH:mm"
                    placeholder="选择下架时间"
                    style="width: 100%"
                    @clear="form.take_down_time = ''"
                  />
                </a-form-item>
              </a-col>
              <a-col :span="8">
                <a-form-item label=" " v-if="form.take_down_time">
                  <a-button size="small" @click="form.take_down_time = ''">取消定时</a-button>
                </a-form-item>
              </a-col>
            </a-row>

            <template v-if="isDeviceForm">
              <a-divider orientation="left">设备销售</a-divider>
              <a-row :gutter="16">
                <a-col :span="8">
                  <a-form-item label="销售价格（元）" field="sale_price">
                    <a-input-number v-model="form.sale_price" :min="0" :precision="2" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="发货方式" field="delivery_method">
                    <a-input v-model="form.delivery_method" placeholder="如：快递包邮 / 顺丰到付 / 上门自提" />
                  </a-form-item>
                </a-col>
                <a-col v-if="perm.has('product.commission_view')" :span="8">
                  <a-form-item label="推广佣金（元）" field="upstream_commission">
                    <a-input-number v-model="form.upstream_commission" :min="0" :precision="2" style="width: 100%" />
                  </a-form-item>
                </a-col>
              </a-row>
              <a-row :gutter="16">
                <a-col :span="12">
                  <a-form-item label="购买年龄下限" field="age_min" extra="留空表示不限；C 端展示「适用年龄」">
                    <a-input-number v-model="form.age_min" :min="0" :max="120" style="width: 100%" placeholder="如 18" />
                  </a-form-item>
                </a-col>
                <a-col :span="12">
                  <a-form-item label="购买年龄上限" field="age_max">
                    <a-input-number v-model="form.age_max" :min="0" :max="120" style="width: 100%" placeholder="如 70" />
                  </a-form-item>
                </a-col>
              </a-row>
              <a-form-item
                label="配置方式"
                field="region_mode"
                extra="按禁发：只排除勾选地区；按可发：只配送勾选地区"
              >
                <a-radio-group v-model="form.region_mode" type="button">
                  <a-radio :value="2">按禁发地区</a-radio>
                  <a-radio :value="1">按可发地区</a-radio>
                </a-radio-group>
              </a-form-item>
              <a-form-item
                field="service_regions"
                :label="form.region_mode === 2 ? '禁发地区' : '可发地区'"
                :extra="form.region_mode === 2
                  ? '勾选表示禁发；全部不选 = 全国可发；勾省 = 全省禁发；展开勾市 = 只禁发这些市'
                  : '勾选表示可发；全部不选 = 全国可发；勾省 = 全省可发；展开勾市 = 只发这些市'"
                class="region-form-item"
              >
                <RegionTreeSelect
                  v-model="form.service_regions"
                  :mode="form.region_mode === 2 ? 'exclude' : 'allow'"
                />
              </a-form-item>
            </template>

            <template v-if="!isDeviceForm && perm.has('product.upstream_info_view')">
            <a-divider orientation="left">来源与上游</a-divider>
            <a-alert v-if="!channelOptions.length" class="mb16" type="warning">
              还没有可用的上游渠道账户，请先到「对接渠道」新增并启用
            </a-alert>
            <!-- 渠道与编码是强关联的两个字段，并排两栏（12/12） -->
            <a-row :gutter="16">
              <a-col :span="12">
                <a-form-item
                  label="上游渠道"
                  field="channel_id"
                  extra="留空表示纯本地产品，下单不推上游"
                >
                  <a-select
                    v-model="form.channel_id"
                    :options="channelOptions"
                    placeholder="纯本地产品（不推上游）"
                    allow-clear
                    allow-search
                    @change="onChannelChange"
                  />
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item
                  label="上游产品编码"
                  field="channel_product_code"
                  :extra="form.channel_id ? '提单时按此编码下单（必填）' : '选择渠道后填写'"
                >
                  <a-input
                    v-model="form.channel_product_code"
                    :max-length="50"
                    :disabled="!form.channel_id"
                    :placeholder="form.channel_id ? '如上游商品编码' : '请先选择上游渠道'"
                    allow-clear
                  />
                </a-form-item>
              </a-col>
            </a-row>

            <a-form-item
              label="渠道备注（内部使用）"
              field="channel_note"
              extra="标记上游对接人、结算/发货注意事项；仅后台可见，不展示给客户"
            >
              <a-input
                v-model="form.channel_note"
                :max-length="255"
                show-word-limit
                placeholder="如：对接人 庞小玲；仅工作日发货"
              />
            </a-form-item>
            </template>

            <a-divider orientation="left">客服跟进</a-divider>
            <a-row :gutter="16">
              <a-col :span="12">
                <a-form-item
                  label="跟进流程"
                  field="follow_flow_id"
                  extra="订单创建后自动启动；留空则进入「未配置流程」池"
                >
                  <a-select
                    v-model="form.follow_flow_id"
                    :options="followFlowOptions"
                    placeholder="不启动跟进流程"
                    allow-clear
                    allow-search
                  />
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item label="说明">
                  <span class="cell-sub">产品差异较大时，先到「流程配置」复制一份流程再绑定。</span>
                </a-form-item>
              </a-col>
            </a-row>

            <a-form-item label="产品封面（C 端卡片主图）" field="cover_img"
              extra="建议 1:1 或 4:3，小于 2MB。C 端产品列表与详情页顶部使用">
              <div class="img-uploader">
                <a-upload :custom-request="uploadCover" :show-file-list="false" accept="image/*">
                  <template #upload-button>
                    <div class="cover-box">
                      <img v-if="form.cover_img" :src="form.cover_img" alt="" />
                      <div v-else class="cover-add">
                        <icon-plus />
                        <span>上传封面</span>
                      </div>
                    </div>
                  </template>
                </a-upload>
                <a-button v-if="form.cover_img" size="mini" type="text" status="danger" @click="form.cover_img = ''">
                  移除
                </a-button>
              </div>
            </a-form-item>

            <template v-if="!isDeviceForm">
              <a-divider orientation="left">说明文案</a-divider>
              <a-form-item
                label="首充说明"
                field="first_charge_desc"
                extra="纯文字；右上角首充角标会自动拼成「首充50享优惠」，详情页也直接展示这段文字"
              >
                <a-input
                  v-model="form.first_charge_desc"
                  :max-length="200"
                  show-word-limit
                  placeholder="如：首充50元享优惠 / 激活后一次性首充100"
                />
              </a-form-item>
              <a-form-item label="激活说明" field="activation_desc" extra="C 端详情页「激活说明」区块">
                <RichEditor v-model="form.activation_desc" :height="260" />
              </a-form-item>
            </template>
          </a-form>
        </a-tab-pane>

        <!-- ========== Tab2 套餐与价格 ========== -->
        <a-tab-pane v-if="!isDeviceForm" key="package" title="套餐与价格">
          <a-form :model="form" layout="vertical" class="form-block">
            <a-divider orientation="left">套餐规格（可选）</a-divider>
            <a-alert class="mb12" type="info">
              不添加规格时按当前单规格商品下单；添加后 C 端详情页会展示「选择套餐」，用户必须选中一个规格才能下单。
              规格描述可填写资费说明；上游编码留空则沿用商品编码，佣金留空则沿用商品佣金；规格跳转链接留空则沿用商品跳转链接。
            </a-alert>
            <div v-if="(form.specs || []).length" class="spec-editor-wrap" :class="{ 'has-redirect': Number(form.service_mode) !== 0 }">
              <div class="spec-row spec-head-row" :style="{ gridTemplateColumns: specGridColumns }">
                <span>规格名称 *</span>
                <span>规格描述</span>
                <span v-if="perm.has('product.upstream_info_view')">上游编码</span>
                <span v-if="Number(form.service_mode) !== 0">跳转链接（可选）</span>
                <span v-if="perm.has('product.commission_view')">佣金（元）</span>
                <span>排序</span>
                <span>启用</span>
                <span>操作</span>
              </div>
              <div
                v-for="(sp, idx) in form.specs"
                :key="sp._key || sp.id || idx"
                class="spec-row"
                :style="{ gridTemplateColumns: specGridColumns }"
              >
                <a-input v-model="sp.spec_name" :max-length="100" placeholder="如 300M" />
                <a-input v-model="sp.spec_desc" :max-length="255" placeholder="如 480元/年 · 300M宽带" />
                <a-input v-if="perm.has('product.upstream_info_view')" v-model="sp.upstream_code" :max-length="100" placeholder="留空沿用商品编码" />
                <a-input v-if="Number(form.service_mode) !== 0" v-model="sp.redirect_url" :max-length="1000" placeholder="留空沿用商品链接" />
                <a-input-number
                  v-if="perm.has('product.commission_view')"
                  v-model="sp.commission"
                  :min="0"
                  :precision="2"
                  placeholder="沿用"
                  style="width: 100%"
                />
                <a-input-number
                  v-model="sp.sort"
                  :min="0"
                  placeholder="默认 10"
                  style="width: 100%"
                />
                <a-switch v-model="sp.status" :checked-value="1" :unchecked-value="0" />
                <a-button size="mini" status="danger" @click="removeSpec(idx)">删除</a-button>
              </div>
            </div>
            <a-button class="mt8 spec-add-btn" @click="addSpec">
              <template #icon><icon-plus /></template>
              添加规格
            </a-button>
            <a-divider orientation="left">套餐参数</a-divider>
            <!-- 套餐参数统一三栏；宽带按单宽/融合切换关联字段 -->
            <a-form-item v-if="isBbForm" label="宽带类型" field="is_converged">
              <a-radio-group v-model="form.is_converged" type="button">
                <a-radio :value="0">单宽</a-radio>
                <a-radio :value="1">融合宽带</a-radio>
              </a-radio-group>
              <span class="field-hint">融合宽带可填写通用流量、定向流量和通话</span>
            </a-form-item>
            <a-form-item v-if="isBbForm" label="付费方式" field="broadband_payment_model">
              <a-radio-group v-model="form.broadband_payment_model" type="button">
                <a-radio :value="0">包月</a-radio>
                <a-radio :value="1">包年</a-radio>
              </a-radio-group>
              <span class="field-hint">包年时下方填写的「年费」按年展示</span>
            </a-form-item>

            <a-row v-if="isBbForm" :gutter="16">
              <a-col :span="8">
                <a-form-item :label="form.broadband_payment_model === 1 ? '年费（元）' : '月租（元）'" field="monthly_fee">
                  <a-input-number v-model="form.monthly_fee" :min="0" :precision="2" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col :span="8">
                <a-form-item label="宽带速率" field="broadband_rate">
                  <a-input v-model="form.broadband_rate" placeholder="如 1000M" />
                </a-form-item>
              </a-col>
              <a-col :span="8">
                <a-form-item label="上行速率" field="broadband_up_rate">
                  <a-input v-model="form.broadband_up_rate" placeholder="如 20M" />
                </a-form-item>
              </a-col>
              <a-col :span="8">
                <a-form-item label="合约期" field="contract_period">
                  <a-input v-model="form.contract_period" placeholder="如 12个月" />
                </a-form-item>
              </a-col>
              <a-col :span="8">
                <a-form-item label="安装方式" field="delivery_method">
                  <a-input v-model="form.delivery_method" placeholder="如 上门安装" />
                </a-form-item>
              </a-col>
              <a-col :span="8">
                <a-form-item label="安装费（元）" field="broadband_install_cost">
                  <a-input-number v-model="form.broadband_install_cost" :min="0" :precision="2" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col :span="24">
                <a-form-item
                  label="附加说明"
                  field="broadband_extra"
                  extra="宽带可选，如「送IPTV」「含光猫」"
                >
                  <a-input v-model="form.broadband_extra" :max-length="100" placeholder="如 送IPTV + 光猫" />
                </a-form-item>
              </a-col>
              <template v-if="form.is_converged === 1">
                <a-col :span="8">
                  <a-form-item label="通用流量" field="data_general">
                    <a-input v-model="form.data_general" placeholder="如 150G" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item label="定向流量" field="data_directional">
                    <a-input v-model="form.data_directional" placeholder="如 30G" />
                  </a-form-item>
                </a-col>
                <a-col :span="8">
                  <a-form-item
                    label="通话"
                    field="voice_minutes"
                    extra="有免费通话填「100分钟」；按量计费填「0.1元/分钟」"
                  >
                    <a-input v-model="form.voice_minutes" placeholder="100分钟 / 0.1元/分钟" />
                  </a-form-item>
                </a-col>
              </template>
            </a-row>

            <a-row v-else :gutter="16">
              <a-col :span="8">
                <a-form-item label="月租（元）" field="monthly_fee">
                  <a-input-number v-model="form.monthly_fee" :min="0" :precision="2" style="width: 100%" />
                </a-form-item>
              </a-col>
              <a-col :span="8">
                <a-form-item label="通用流量" field="data_general">
                  <a-input v-model="form.data_general" placeholder="如 192G" />
                </a-form-item>
              </a-col>
              <a-col :span="8">
                <a-form-item label="定向流量" field="data_directional">
                  <a-input v-model="form.data_directional" placeholder="如 30G" />
                </a-form-item>
              </a-col>
              <a-col :span="8">
                <a-form-item
                  label="通话"
                  field="voice_minutes"
                  extra="有免费通话填「100分钟」；无免费通话按量计费填「0.1元/分钟」；留空显示 —"
                >
                  <a-input v-model="form.voice_minutes" placeholder="100分钟 / 0.1元/分钟" />
                </a-form-item>
              </a-col>
              <a-col :span="8">
                <a-form-item label="合约期" field="contract_period">
                  <a-input v-model="form.contract_period" placeholder="如 6个月" />
                </a-form-item>
              </a-col>
              <a-col :span="8">
                <a-form-item label="配送方式" field="delivery_method">
                  <a-input v-model="form.delivery_method" placeholder="如 京东" />
                </a-form-item>
              </a-col>
            </a-row>

            <a-divider orientation="left">销售价格</a-divider>
            <a-row :gutter="16">
              <a-col :span="8">
                <a-form-item
                  label="商品价格（元）"
                  field="sale_price"
                  extra="0 = 免费申领；大于 0 时需先支付才推送上游"
                >
                  <a-input-number v-model="form.sale_price" :min="0" :precision="2" style="width: 100%" />
                </a-form-item>
              </a-col>
            </a-row>

            <template v-if="perm.has('product.commission_view')">
            <a-divider orientation="left">佣金结算</a-divider>
            <a-row :gutter="16">
              <a-col :span="12">
                <a-form-item label="结算模式" field="rebate_type">
                  <a-select v-model="form.rebate_type" allow-clear placeholder="本地产品可不填">
                    <a-option :value="1">月返</a-option>
                    <a-option :value="2">秒返</a-option>
                  </a-select>
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item label="佣金（元）" field="upstream_commission" extra="导入时为上游快照，可按实际结算调整">
                  <a-input-number v-model="form.upstream_commission" :min="0" :precision="2" style="width: 100%" placeholder="如 125.00" />
                </a-form-item>
              </a-col>
            </a-row>
            <a-form-item label="结算规则说明" field="settlement_note">
              <a-input v-model="form.settlement_note" :max-length="255" show-word-limit />
            </a-form-item>
            </template>

          </a-form>
        </a-tab-pane>

        <!-- ========== 开放 API（所有产品类型均可配置） ========== -->
        <a-tab-pane key="openapi" title="开放 API">
          <a-form :model="form" layout="vertical" class="form-block">
            <a-alert class="mb12" type="info">
              开启后下游同行可通过开放 API 拉取该产品并下单；仅对勾选的产品开放，未开启的产品不会暴露。
            </a-alert>
            <a-divider orientation="left">开放设置</a-divider>
            <a-row :gutter="16">
              <a-col :span="8">
                <a-form-item label="开放给同行 API" field="openapi_enabled" extra="开启后下游可通过 Open API 拉取并下单">
                  <a-switch v-model="form.openapi_enabled" :checked-value="1" :unchecked-value="0" />
                  <span class="switch-hint">{{ form.openapi_enabled === 1 ? '已开放' : '未开放' }}</span>
                </a-form-item>
              </a-col>
              <a-col v-if="perm.has('product.api_pricing_view')" :span="8">
                <a-form-item label="API 价格（元）" field="openapi_price" extra="平台向同行渠道扣款的结算价；留空回退商品价格">
                  <a-input-number v-model="form.openapi_price" :min="0" :precision="2" style="width: 100%" placeholder="留空回退商品价格" />
                </a-form-item>
              </a-col>
              <a-col v-if="perm.has('product.api_pricing_view')" :span="8">
                <a-form-item label="API 佣金（元）" field="openapi_commission" extra="同行渠道佣金的默认值；可按开放 API 应用单独覆盖">
                  <a-input-number v-model="form.openapi_commission" :min="0" :precision="2" style="width: 100%" placeholder="留空回退佣金" />
                </a-form-item>
              </a-col>
            </a-row>
          </a-form>
        </a-tab-pane>

        <!-- ========== Tab3 办理要求 ========== -->
        <a-tab-pane v-if="!isDeviceForm" key="require" title="办理要求">
          <a-form :model="form" layout="vertical" class="form-block">
            <a-divider orientation="left">办理年龄</a-divider>
            <a-row :gutter="16">
              <a-col :span="12">
                <a-form-item label="下单年龄下限" field="age_min">
                  <a-input-number v-model="form.age_min" :min="16" :max="80" style="width: 100%" placeholder="如 18" />
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item label="下单年龄上限" field="age_max">
                  <a-input-number v-model="form.age_max" :min="16" :max="85" style="width: 100%" placeholder="如 70" />
                </a-form-item>
              </a-col>
            </a-row>

            <a-divider orientation="left">下单验证方式</a-divider>
            <a-form-item field="verify_mode" extra="开启后 C 端下单需先完成对应验证；选择「短信验证码」即启用短信校验，无需额外开关">
              <a-radio-group v-model="form.verify_mode" type="button">
                <a-radio :value="0">无需验证</a-radio>
                <a-radio :value="1">短信验证码</a-radio>
                <a-radio :value="2">三要素核验</a-radio>
                <a-radio :value="3">两者都要</a-radio>
              </a-radio-group>
            </a-form-item>

            <a-divider orientation="left">办理材料</a-divider>
            <a-alert class="mb16" type="info">
              「三照」与「自定义照片」是<strong>两个独立开关</strong>：
              只开自定义照片时，用户下单<strong>只上传那一张</strong>；
              两者都开才算「四照」。
            </a-alert>

            <!--
              材料开关：卡片式一行三项，每项带一句说明
              原来用 a-form-item 竖排，右侧大片空白且看不出开关含义
            -->
            <div class="mat-switches">
              <label v-if="!isBbForm" class="mat-switch" :class="{ 'is-on': form.need_select_number === 1 }">
                <div class="ms-main">
                  <div class="ms-title">需要选号</div>
                  <div class="ms-desc">C 端下单时可选手机号</div>
                </div>
                <a-switch v-model="form.need_select_number" :checked-value="1" :unchecked-value="0" size="small" />
              </label>
              <label class="mat-switch" :class="{ 'is-on': form.need_idcard_photos === 1 }">
                <div class="ms-main">
                  <div class="ms-title">{{ isBbForm ? '身份证明照片' : '三照' }}</div>
                  <div class="ms-desc">
                    {{ isBbForm ? '身份证人像面 + 国徽面' : '人像面 / 国徽面 / 自拍半身照' }}
                  </div>
                </div>
                <a-switch v-model="form.need_idcard_photos" :checked-value="1" :unchecked-value="0" size="small" />
              </label>
              <!--
                自定义照片：与三照是两个独立开关
                只开这个 → 用户下单只传这一张（不是「第四张」的意思）
                两个都开 → 业务上叫「四照」，但仍是三照 + 自定义照片
              -->
              <label class="mat-switch" :class="{ 'is-on': form.need_photo4 === 1 }">
                <div class="ms-main">
                  <div class="ms-title">自定义照片</div>
                  <div class="ms-desc">
                    上游要求的补充材料，如公安码截图
                  </div>
                </div>
                <a-switch v-model="form.need_photo4" :checked-value="1" :unchecked-value="0" size="small" />
              </label>
            </div>

            <a-row v-if="form.need_photo4 === 1" :gutter="16">
              <a-col :span="12">
                <a-form-item
                  label="自定义照片标题"
                  field="photo4_title"
                  extra="C 端下单页显示的上传项名称，如「公安码截图」"
                >
                  <a-input v-model="form.photo4_title" placeholder="如 公安码截图" />
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item
                  label="自定义照片说明"
                  field="photo4_prompt"
                  extra="C 端上传项下方的补充提示，可不填"
                >
                  <a-input v-model="form.photo4_prompt" placeholder="如 请上传完整清晰的公安码截图" />
                </a-form-item>
              </a-col>
            </a-row>

            <!--
              自定义照片示例图：每个产品可配自己的（不同上游要的证明材料不一样）
              三照示例图是系统统一配置，见「系统设置 → 基础信息 → 材料示例图」
            -->
            <a-row v-if="form.need_photo4 === 1" :gutter="16">
              <a-col :span="24">
                <a-form-item
                  label="自定义照片示例图"
                  field="photo4_demo"
                  extra="留空则使用系统默认示例图（系统设置 → 材料示例图）；产品独有材料建议单独上传"
                >
                  <div class="img-uploader">
                    <a-upload :custom-request="(o: any) => uploadDemo('photo4_demo', o)" :show-file-list="false" accept="image/*">
                      <template #upload-button>
                        <div class="demo-box">
                          <img v-if="form.photo4_demo" :src="form.photo4_demo" alt="" />
                          <div v-else class="demo-add">
                            <icon-plus />
                            <span>上传示例图</span>
                          </div>
                        </div>
                      </template>
                    </a-upload>
                    <a-button v-if="form.photo4_demo" size="mini" type="text" status="danger" @click="form.photo4_demo = ''">
                      移除
                    </a-button>
                  </div>
                </a-form-item>
              </a-col>
            </a-row>

            <!--
              选号编码
              部分上游的「选号接口」与「提单接口」用的是不同产品编码，
              留空则沿用上面的「上游产品编码」。
            -->
            <a-form-item
              v-if="form.need_select_number === 1 && !isBbForm"
              label="选号接口产品编码"
              field="select_number_code"
              extra="选号接口用的编码；留空则沿用「上游产品编码」。仅部分上游需要单独填"
            >
              <a-input
                v-model="form.select_number_code"
                :max-length="50"
                placeholder="留空表示与上游产品编码相同"
                allow-clear
                style="max-width: 320px"
              />
            </a-form-item>

            <a-divider orientation="left">配送范围</a-divider>
            <a-form-item
              label="配置方式"
              field="region_mode"
              extra="新商品默认按禁发地区配置；只发少数地区的上游商品可切换为按可发地区"
            >
              <a-radio-group v-model="form.region_mode" type="button">
                <a-radio :value="2">按禁发地区</a-radio>
                <a-radio :value="1">按可发地区</a-radio>
              </a-radio-group>
            </a-form-item>
            <a-form-item
              field="service_regions"
              :extra="form.region_mode === 2
                ? '勾选表示禁发；全部不选 = 全国可发；勾省 = 全省禁发；展开勾市 = 只禁发这些市'
                : '勾选表示可发；全部不选 = 全国可发；勾省 = 全省可发；展开勾市 = 只发这些市'"
              class="region-form-item"
            >
              <RegionTreeSelect
                v-model="form.service_regions"
                :mode="form.region_mode === 2 ? 'exclude' : 'allow'"
              />
            </a-form-item>
            <a-form-item
              field="forbidden_regions"
              label="上游禁发原文（仅参考）"
              extra="上游返回的原始文字，仅用于内部排查；不参与 C 端展示和下单校验。生效范围请在上方配送范围配置。"
            >
              <a-input
                v-model="form.forbidden_regions"
                :max-length="255"
                placeholder="例如：北京,云南,西藏,新疆"
                allow-clear
              />
            </a-form-item>
          </a-form>
        </a-tab-pane>

        <!-- ========== Tab4 详情图文（只保留详情正文） ========== -->
        <a-tab-pane key="detail" title="详情图文">
          <a-form :model="form" layout="vertical" class="form-block">
            <a-form-item label="详情正文" field="detail_content"
              extra="C 端详情页正文，可插入图片、表格等富文本内容">
              <RichEditor v-model="form.detail_content" :height="editorFillHeight" />
            </a-form-item>
            <a-form-item label="进入详情弹窗提示" field="popup_content"
              extra="客户进入该产品详情页时自动弹出；留空不显示。支持富文本与图片">
              <RichEditor v-model="form.popup_content" :height="280" />
            </a-form-item>
          </a-form>
        </a-tab-pane>

        <!-- ========== Tab5 图文预览（模板兜底，不生成图片） ========== -->
        <a-tab-pane v-if="!isDeviceForm" key="display" title="图文预览">
          <div class="display-preview">
            <a-alert class="mb12" type="info">
              模板用于快捷生成素材：点击「使用此主图 / 使用此详情图」会生成图片并替换产品素材，之后 C 端与分享海报直接展示图片。
            </a-alert>

            <div class="preview-switch">
              <a-radio-group v-model="previewKind" type="button">
                <a-radio value="cover">主图模板</a-radio>
                <a-radio value="detail">详情模板</a-radio>
              </a-radio-group>
              <span class="preview-hint">
                {{ previewKind === 'cover'
                  ? (form.cover_img ? '使用后将覆盖当前产品封面' : '生成后作为产品封面')
                  : (richContentExists(form.detail_content) ? '使用后将覆盖当前详情正文' : '生成后替换详情正文') }}
              </span>
              <div class="preview-actions">
                <a-button type="primary" :loading="materialBusy === 'cover'" @click="useTemplateCover">
                  使用此主图
                </a-button>
                <a-button :loading="materialBusy === 'detail'" @click="useTemplateDetail">
                  使用此详情图
                </a-button>
              </div>
            </div>

            <div class="preview-stage">
              <div v-if="previewKind === 'cover'" class="preview-cover">
                <ProductCoverPoster :product="form" />
              </div>
              <div v-else class="preview-detail">
                <ProductDetailTemplate :product="form" />
              </div>
            </div>

            <a-form :model="form" layout="vertical" class="preview-form">
              <a-form-item
                label="原套餐 / 套餐外"
                field="tariff_original"
                extra="原套餐与套餐外说明合并展示在详情图资费介绍上方，可留空"
              >
                <a-input
                  v-model="form.tariff_original"
                  :max-length="200"
                  placeholder="如 原套餐39元5G通用，套餐外语音0.1元/分钟"
                />
              </a-form-item>
              <a-form-item
                label="资费说明"
                field="tariff_text"
                extra="仅详情模板使用，按换行分段；优惠后读产品资费摘要，首充要求读首充说明"
              >
                <a-textarea
                  v-model="form.tariff_text"
                  :max-length="2000"
                  show-word-limit
                  :auto-size="{ minRows: 4, maxRows: 10 }"
                  placeholder="例如：&#10;激活后72小时内充值200元，否则不发货&#10;首月按天折算"
                />
              </a-form-item>
              <a-form-item
                label="综上所述"
                field="tariff_summary"
                extra="展示在资费说明下方，可留空"
              >
                <a-textarea
                  v-model="form.tariff_summary"
                  :max-length="1000"
                  show-word-limit
                  :auto-size="{ minRows: 3, maxRows: 8 }"
                  placeholder="如 综上，本套餐适合大流量用户，合约期内保持正常在网即可享受优惠"
                />
              </a-form-item>
              <a-form-item
                label="温馨提示补充"
                field="tariff_extra_tips"
                extra="补充在详情图温馨提示最后，按换行分段，可留空"
              >
                <a-textarea
                  v-model="form.tariff_extra_tips"
                  :max-length="1000"
                  show-word-limit
                  :auto-size="{ minRows: 3, maxRows: 8 }"
                  placeholder="如 激活后请保持正常在网&#10;到期后按运营商政策续约"
                />
              </a-form-item>
            </a-form>
          </div>
        </a-tab-pane>

      </a-tabs>

      <!-- 离屏渲染模板并由按钮生成图片；不参与页面布局 -->
      <div
        v-if="materialKind"
        ref="materialCaptureRef"
        class="material-capture"
        :class="`is-${materialKind}`"
        aria-hidden="true"
      >
        <ProductCoverPoster v-if="materialKind === 'cover'" :product="form" />
        <ProductDetailTemplate v-else :product="form" />
      </div>

      <!-- 用 drawer 原生 footer：内容区自动让出底部空间，不会遮挡编辑器 -->
      <template #footer>
        <a-space>
          <a-button @click="editVisible = false">取消</a-button>
          <a-button type="primary" :loading="saving" @click="submit">保存</a-button>
        </a-space>
      </template>
    </a-drawer>

    <!-- 上游导入弹窗 -->
    <a-modal v-model:visible="importVisible" width="1120px" title="从上游导入产品" unmount-on-close>
      <a-row class="mb8" :gutter="12" align="center">
        <a-col :span="6">
          <a-select v-model="importChannelId" style="width: 100%" placeholder="选择渠道">
            <a-option v-for="c in importChannels" :key="c.id" :value="c.id">{{ c.name }}（{{ c.code }}）</a-option>
          </a-select>
        </a-col>
        <a-col :span="9">
          <a-input
            v-model="importKeyword"
            placeholder="搜索产品名称 / 上游产品编码"
            allow-clear
            @press-enter="searchImport"
          />
        </a-col>
        <a-col :span="4">
          <a-select v-model="importOperator" style="width: 100%" placeholder="运营商" allow-clear @change="searchImport">
            <a-option value="">全部运营商</a-option>
            <a-option value="mobile">移动</a-option>
            <a-option value="unicom">联通</a-option>
            <a-option value="telecom">电信</a-option>
            <a-option value="broadcast">广电</a-option>
          </a-select>
        </a-col>
        <a-col :span="5">
          <a-button type="primary" :disabled="!importChannelId" :loading="importLoading" @click="searchImport">
            查询在售产品
          </a-button>
          <span v-if="importChannelId" class="hint import-total">共 {{ importPagination.total }} 个</span>
        </a-col>
      </a-row>
      <a-alert v-if="!importChannels.length" type="warning">
        当前没有支持「产品拉取」的渠道账户，请先在「对接渠道」配置支持商品列表的适配器
      </a-alert>
      <a-alert v-else-if="importLoading" type="info">
        正在拉取上游在售商品，卡业联盟首次拉全量可能需要几秒，请稍候…
      </a-alert>

      <div v-if="importTask" class="import-task" :class="`is-${importTask.status}`">
        <div class="import-task-main">
          <div class="import-task-title">
            <b>全量导入</b>
            <a-tag :color="importTaskTagColor" size="small">{{ importTask.status_text }}</a-tag>
            <span class="hint">
              已扫描 {{ importTask.scanned }}<template v-if="importTask.total_upstream"> / {{ importTask.total_upstream }}</template>
              · 成功 {{ importTask.imported }}
              · 跳过 {{ importTask.skipped }}
              · 失败 {{ importTask.failed }}
            </span>
          </div>
          <a-progress
            v-if="importTaskActive || importTask.status === 2"
            :percent="importTask.progress"
            :show-text="false"
            :color="importTaskProgressColor"
            class="import-task-progress"
          />
          <div v-if="importTask.message" class="import-task-msg">{{ importTask.message }}</div>
          <div v-if="importTask.last_error" class="import-task-error">{{ importTask.last_error }}</div>
        </div>
        <a-space class="import-task-actions" :size="6">
          <a-button
            v-if="importTaskActive"
            size="mini"
            status="danger"
            :loading="importTaskActing"
            @click="cancelFullImport"
          >取消任务</a-button>
          <a-button
            v-if="importTask.status === 3 || importTask.status === 4"
            size="mini"
            type="primary"
            :loading="importTaskActing"
            @click="retryFullImport"
          >继续导入</a-button>
          <a-button v-if="!importTaskActive" size="mini" type="text" @click="hideImportTask">隐藏</a-button>
        </a-space>
      </div>

      <a-row class="import-bar" align="center">
        <a-col :span="15">
          <a-space wrap :size="12">
            <span class="hint">已选 <b>{{ importSelected.length }}</b> 个</span>
            <span class="hint">导入后状态</span>
            <a-radio-group v-model="importStatus" type="button" size="small">
              <a-radio :value="0">草稿</a-radio>
              <a-radio :value="1">直接上架</a-radio>
              <a-radio :value="2">直接下架</a-radio>
            </a-radio-group>
            <a-checkbox v-model="importTransferImages">转存图片</a-checkbox>
            <span class="hint">{{ importTransferImages ? '图片会下载到本系统存储' : '直接使用上游图片 URL，不转存' }}</span>
          </a-space>
        </a-col>
        <a-col :span="9" class="toolbar-right">
          <a-space wrap>
            <a-button v-if="importSelected.length" size="small" @click="clearImportSelection">清空选择</a-button>
            <a-tooltip content="导入该渠道全部在售产品，已导入的会自动跳过">
              <a-button
                size="small"
                :disabled="!importChannelId || importTaskActive"
                :loading="importTaskCreating"
                @click="confirmFullImport"
              >
                全量导入
              </a-button>
            </a-tooltip>
            <a-button
              type="primary"
              size="small"
              :disabled="!importSelected.length || importTaskActive"
              :loading="batchImporting"
              @click="doBatchImport"
            >
              批量导入
            </a-button>
          </a-space>
        </a-col>
      </a-row>

      <a-table
        :data="importList"
        :loading="importLoading"
        row-key="channel_product_code"
        :pagination="importPagination"
        :bordered="false"
        :scroll="{ x: 1020 }"
        @page-change="loadImport"
      >
        <template #columns>
          <a-table-column :width="46" align="center">
            <template #title>
              <a-checkbox
                :model-value="importAllChecked"
                :indeterminate="importSomeChecked && !importAllChecked"
                :disabled="!importSelectable.length"
                @change="toggleImportAll"
              />
            </template>
            <template #cell="{ record }">
              <a-checkbox
                :model-value="isImportSelected(record.channel_product_code)"
                :disabled="!!record.imported"
                @change="(v) => toggleImportOne(record.channel_product_code, v)"
              />
            </template>
          </a-table-column>
          <a-table-column title="主图" :width="76" align="center">
            <template #cell="{ record }">
              <div class="imp-cover">
                <img v-if="record.cover_img" :src="record.cover_img" alt="" />
                <icon-image v-else />
              </div>
            </template>
          </a-table-column>
          <a-table-column title="产品">
            <template #cell="{ record }">
              <div class="imp-title">
                {{ record.title }}
                <a-tag v-if="record.imported" size="small" color="gray">已导入</a-tag>
              </div>
              <div class="imp-sub">{{ record.subtitle || '—' }}</div>
              <div class="imp-tags">
                <a-tag v-if="record.operator" size="small" :color="opColor(record.operator)">{{ opLabel(record.operator) }}</a-tag>
                <span v-if="record.monthly_fee" class="imp-meta">{{ Number(record.broadband_payment_model) === 1 ? '年费' : '月租' }} ¥{{ moneyText(record.monthly_fee) }}</span>
                <span v-if="record.data_general" class="imp-meta">{{ record.data_general }}</span>
                <span v-if="record.voice_minutes" class="imp-meta">{{ record.voice_minutes }}</span>
                <span v-if="record.contract_period" class="imp-meta">{{ record.contract_period }}</span>
                <span v-if="record.location_desc" class="imp-meta">{{ record.location_desc }}归属</span>
              </div>
            </template>
          </a-table-column>
          <a-table-column v-if="perm.has('product.commission_view')" title="佣金" :width="80">
            <template #cell="{ record }">{{ record.upstream_commission == null ? '-' : '¥' + moneyText(record.upstream_commission) }}</template>
          </a-table-column>
          <a-table-column v-if="perm.has('product.commission_view')" title="结算" :width="70">
            <template #cell="{ record }">{{ rebateLabel(record.rebate_type) }}</template>
          </a-table-column>
          <a-table-column title="材料" :width="110">
            <template #cell="{ record }">
              <a-space wrap size="mini">
                <a-tag v-if="record.need_select_number === 1" size="small">选号</a-tag>
                <a-tag v-if="record.need_idcard_photos === 1" size="small" color="orange">三照</a-tag>
                <a-tag v-if="record.need_photo4 === 1" size="small" color="purple">
                  {{ record.need_idcard_photos === 1 ? '四照' : '自定义照' }}
                </a-tag>
                <span
                  v-if="record.need_select_number !== 1 && record.need_idcard_photos !== 1 && record.need_photo4 !== 1"
                  class="cell-sub"
                >无需材料</span>
              </a-space>
            </template>
          </a-table-column>
          <a-table-column title="操作" :width="90" align="center">
            <template #cell="{ record }">
              <a-button v-if="record.imported" size="mini" disabled>已导入</a-button>
              <a-button
                v-else
                size="mini"
                type="primary"
                :disabled="importTaskActive"
                :loading="importingCode === record.channel_product_code"
                @click="doImport(record)"
              >导入</a-button>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-modal>

    <!-- ============ 推广：链接 + 海报（同页，渠道选一次） ============ -->
    <a-modal
      v-model:visible="shareVisible"
      :title="`推广产品：${shareProduct?.title || ''}`"
      :width="900"
      :footer="false"
      unmount-on-close
    >
      <SharePoster
        v-if="shareCfg && shareProduct"
        :template="currentTpl"
        :product-img="sharePosterImage"
        :base-link="shareProductLink"
        :channels="shareChannels"
        :show-channel="true"
        :templates="productTemplates"
        :allow-tpl-manage="true"
        :ai-product="shareProduct"
        @edit-template="(t: any) => openTplEditor(t)"
        @delete-template="(t: any) => confirmDeleteTpl(t)"
      />
      <a-spin v-else style="width: 100%; padding: 40px 0" />
    </a-modal>

    <!-- 产品海报模板编辑器 -->
    <a-modal
      v-model:visible="tplEditorVisible"
      :title="editingTpl ? '编辑海报模板' : '新建海报模板'"
      :width="920"
      :footer="false"
      unmount-on-close
    >
      <TemplateEditor
        v-if="tplEditorVisible"
        :type="2"
        :template="editingTpl"
        :initial-bg="shareCfg?.poster.product_bg"
        :preview-image="sharePosterImage"
        @saved="onTplSaved"
        @cancel="tplEditorVisible = false"
      />
    </a-modal>

    <ProductSortDrawer v-model:visible="sortVisible" @updated="load" />
  </div>
</template>

<script lang="ts" setup>
  import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
  import { useRoute } from 'vue-router';
  import SharePoster from '@/components/share-poster/index.vue';
  import SavedViews from '@/components/saved-views/index.vue';
  import TemplateEditor from '@/components/share-poster/template-editor.vue';
  import { getShareConfig, getShareProduct, getPosterTemplates, deletePosterTemplate, ShareConfig, PosterTemplate } from '@/api/share';
  import { moneyShort } from '@/utils';
  import { Message, Modal } from '@arco-design/web-vue';
  import { writeClipboard } from '@/utils/clipboard';
  import { getToken } from '@/utils/auth';
  import usePermission from '@/hooks/permission';
  import {
    getProductList, getProductDetail, saveProduct, deleteProduct, setProductStatus, cloneProduct, setProductTop,
    moveProductSort, batchProductStatus, batchProductSort, batchDeleteProducts,
    getImportList, importProducts, startImportAll, getImportTask, cancelImportTask, retryImportTask,
    getChannels, ChannelRow, ProductRow, ProductSpecRow, ImportDraft, ImportTask,
  } from '@/api/channel';
  import RegionTreeSelect from './RegionTreeSelect.vue';
  import ProductSortDrawer from './ProductSortDrawer.vue';
  import ProductDetail from '@/components/product-detail/index.vue';
  import ProductCoverPoster from '@/components/product-display/ProductCoverPoster.vue';
  import ProductDetailTemplate from '@/components/product-display/ProductDetailTemplate.vue';
  import { serviceRegionsText, loadRegions } from '@/utils/region';
  import { getFollowFlowOptions, FollowFlowOption } from '@/api/follow';

  const perm = usePermission();
  const route = useRoute();
  const canBatch = computed(() => perm.hasAny(['product.write', 'product.del']));

  const list = ref<ProductRow[]>([]);
  const cloningId = ref(0);
  const togglingTopId = ref(0);
  const sortVisible = ref(false);
  const channels = ref<ChannelRow[]>([]);
  const followFlows = ref<FollowFlowOption[]>([]);
  const followFlowOptions = computed(() =>
    followFlows.value.map((f) => ({ label: `${f.name}（v${f.current_version}）`, value: f.id }))
  );
  /** 上游渠道账户下拉（只列启用的） */
  const channelOptions = computed(() =>
    channels.value
      .filter((c) => c.status === 1)
      .map((c) => ({ label: `${c.name}（${c.adapter_name || c.code}）`, value: c.id }))
  );

  /**
   * 筛选用的渠道列表：**包含已停用账户**
   *
   * channelOptions 只列启用中的（导入时只能选启用的），
   * 但筛选要看全部——否则账户停用后，它名下的历史产品就筛不出来了。
   * 停用的加「已停用」后缀以示区分。
   */
  const channelFilterOptions = computed(() =>
    channels.value.map((c) => ({
      label: `${c.name}（${c.adapter_name || c.code}）${c.status === 1 ? '' : ' · 已停用'}`,
      value: c.id,
    }))
  );

  /** 切换渠道：清空上游编码（换了渠道编码必然不同）；清空则表示转纯本地 */
  const onChannelChange = () => {
    form.value.channel_product_code = '';
  };
  const loading = ref(true);
  const loadError = ref('');

  // ===== 卡片多选（仅当前页） =====
  const selectedIds = ref<number[]>([]);
  const selectedSet = computed(() => new Set(selectedIds.value));
  const allSelected = computed(
    () => list.value.length > 0 && selectedIds.value.length === list.value.length
  );
  const someSelected = computed(
    () => selectedIds.value.length > 0 && selectedIds.value.length < list.value.length
  );
  const isSelected = (id: number) => selectedSet.value.has(id);
  const toggleSelect = (id: number, value: boolean | (string | number | boolean)[]) => {
    const checked = Array.isArray(value) ? value.length > 0 : !!value;
    if (checked) {
      if (!selectedSet.value.has(id)) selectedIds.value = [...selectedIds.value, id];
    } else {
      selectedIds.value = selectedIds.value.filter((x) => x !== id);
    }
  };
  const toggleSelectAll = (value: boolean | (string | number | boolean)[]) => {
    const checked = Array.isArray(value) ? value.length > 0 : !!value;
    selectedIds.value = checked ? list.value.map((p) => p.id) : [];
  };
  const tableSize = ref<'mini' | 'small' | 'medium' | 'large'>('medium');
  /** 模板已写 ¥，这里只输出缩写后的数字（佣金/售价可能上万） */
  const moneyText = (v: any) => moneyShort(v, { prefix: '' });

  const queryForm = reactive<Record<string, any>>({
    // 定位类
    keyword: '',
    productCode: '',
    status: 1,
    channelId: undefined,
    // 产品属性
    productType: undefined,
    operator: undefined,
    rebateType: undefined,
    verifyMode: undefined,
    needPhoto: undefined,
    needPhoto4: undefined,
    // 办理要求
    needSelect: undefined,
    location: '',
    province: undefined,
    age: undefined,
    // 价格与佣金
    feeMin: undefined,
    feeMax: undefined,
    commissionMin: undefined,
    commissionMax: undefined,
    priceMin: undefined,
    priceMax: undefined,
    // 来源与时间
    sourceType: undefined,
    openapiEnabled: undefined,
    createdRange: [],
    // 状态组合
    hasTakeDown: undefined,
  });

  const productTypeTabs = [
    { value: '', label: '全部产品' },
    { value: 'sim', label: '号卡产品' },
    { value: 'broadband', label: '宽带产品' },
    { value: 'device', label: '设备产品' },
  ];

  const currentProductType = computed(() => String(queryForm.productType ?? ''));

  const switchProductType = (type: string) => {
    if (currentProductType.value === type) return;
    queryForm.productType = type || undefined;
    pagination.current = 1;
    load();
  };

  /** 省份下拉（用于「可发省份」筛选） */
  const PROVINCES = [
    '北京市', '天津市', '河北省', '山西省', '内蒙古自治区', '辽宁省', '吉林省', '黑龙江省',
    '上海市', '江苏省', '浙江省', '安徽省', '福建省', '江西省', '山东省', '河南省',
    '湖北省', '湖南省', '广东省', '广西壮族自治区', '海南省', '重庆市', '四川省', '贵州省',
    '云南省', '西藏自治区', '陕西省', '甘肃省', '青海省', '宁夏回族自治区', '新疆维吾尔自治区',
  ];

  const queryItems = computed(() => [
    // ---- 定位类（primary：常驻按钮行）----
    {
      field: 'keyword', label: '关键词', type: 'input' as const,
      placeholder: '标题 / 描述 / 标签', primary: true,
    },
    { field: 'productCode', label: '上游编码', type: 'input' as const, placeholder: '上游产品编码' },
    {
      field: 'status', label: '上架状态', type: 'select' as const, primary: true,
      options: [{ label: '草稿', value: 0 }, { label: '上架', value: 1 }, { label: '下架', value: 2 }],
    },
    {
      field: 'channelId', label: '渠道账户', type: 'select' as const,
      options: channelFilterOptions.value,
    },

    // ---- 产品属性 ----
    {
      field: 'operator', label: '运营商', type: 'select' as const, primary: true,
      options: [
        { label: '移动', value: 'mobile' }, { label: '联通', value: 'unicom' },
        { label: '电信', value: 'telecom' }, { label: '广电', value: 'broadcast' },
      ],
    },
    {
      field: 'rebateType', label: '结算模式', type: 'select' as const,
      options: [{ label: '月返', value: 1 }, { label: '秒返', value: 2 }],
    },
    {
      field: 'verifyMode', label: '验证方式', type: 'select' as const,
      options: [
        { label: '无需验证', value: 0 }, { label: '短信验证码', value: 1 },
        { label: '三要素核验', value: 2 }, { label: '两者都要', value: 3 },
      ],
    },
    {
      field: 'needPhoto', label: '三照要求', type: 'select' as const,
      options: [{ label: '需要三照', value: 1 }, { label: '无需三照', value: 0 }],
    },
    {
      field: 'needPhoto4', label: '自定义照片', type: 'select' as const,
      options: [{ label: '需要', value: 1 }, { label: '不需要', value: 0 }],
    },

    // ---- 办理要求 ----
    {
      field: 'needSelect', label: '选号要求', type: 'select' as const,
      options: [{ label: '需要选号', value: 1 }, { label: '无需选号', value: 0 }],
    },
    // 号码归属地：手机号号段属地（如 成都/吉林/河南），不是能发到哪
    { field: 'location', label: '号码归属地', type: 'input' as const, placeholder: '号码归属地' },
    // 可发省份：能发货到哪些地区（含全国可发）；与上面的「号码归属地」是两个概念
    {
      field: 'province', label: '可发省份', type: 'select' as const,
      options: PROVINCES.map((p) => ({ label: p, value: p })),
    },
    { field: 'age', label: '客户年龄', type: 'input' as const, placeholder: '客户年龄' },

    // ---- 价格与佣金 ----
    { field: 'feeMin', label: '月租/年费下限', type: 'input' as const, placeholder: '月租/年费下限' },
    { field: 'feeMax', label: '月租/年费上限', type: 'input' as const, placeholder: '月租/年费上限' },
    { field: 'commissionMin', label: '佣金下限', type: 'input' as const, placeholder: '佣金下限' },
    { field: 'commissionMax', label: '佣金上限', type: 'input' as const, placeholder: '佣金上限' },
    { field: 'priceMin', label: '售价下限', type: 'input' as const, placeholder: '售价下限' },
    { field: 'priceMax', label: '售价上限', type: 'input' as const, placeholder: '售价上限' },

    // ---- 来源与时间 ----
    {
      field: 'sourceType', label: '来源', type: 'select' as const,
      options: [{ label: '本地创建', value: 1 }, { label: '上游导入', value: 2 }],
    },
    {
      field: 'openapiEnabled', label: '开放 API', type: 'select' as const,
      options: [{ label: '已开放', value: 1 }, { label: '未开放', value: 0 }],
    },
    { field: 'createdRange', label: '创建时间', type: 'range' as const },

    // ---- 状态组合 ----
    {
      field: 'hasTakeDown', label: '定时下架', type: 'select' as const,
      options: [{ label: '已设置', value: '1' }, { label: '未设置', value: '0' }],
    },
  ].filter((it) => {
    if (!perm.has('product.commission_view') && (it.field.startsWith('commission') || it.field === 'rebateType')) return false;
    if (!perm.has('product.upstream_info_view') && ['productCode', 'channelId', 'sourceType'].includes(it.field)) return false;
    return true;
  }));
  /**
   * 卡片网格列数：必须与下方 `.product-grid` 的媒体查询断点保持一致
   * 每页固定显示 3 行，pageSize = 列数 × 3（4 列 12 个 / 6 列 18 个）
   */
  const gridColumnsForWidth = (width: number): number => {
    if (width >= 2100) return 6;
    if (width >= 1500) return 4;
    if (width >= 1100) return 3;
    if (width >= 760) return 2;
    return 1;
  };
  const gridColumns = ref(gridColumnsForWidth(typeof window === 'undefined' ? 1500 : window.innerWidth));
  const pagination = reactive({
    total: 0,
    current: 1,
    pageSize: gridColumns.value * 3,
    showTotal: true,
    showJumper: true,
    showPageSize: false,
  });

  const editVisible = ref(false);
  const formTab = ref('basic');
  const previewKind = ref<'cover' | 'detail'>('cover');
  const materialKind = ref<'' | 'cover' | 'detail'>('');
  const materialBusy = ref<'' | 'cover' | 'detail'>('');
  const materialCaptureRef = ref<HTMLElement | null>(null);
  const saving = ref(false);
  const form = ref<Record<string, any>>({});

  /** 详情弹窗（只读；与订单页共用 components/product-detail） */
  const detailVisible = ref(false);
  const detailData = ref<Record<string, any> | null>(null);

  /** 当前编辑的是否为宽带（决定套餐参数/办理材料的字段语义） */
  const isBbForm = computed(() => form.value.product_type === 'broadband');
  const isDeviceForm = computed(() => form.value.product_type === 'device');
  const specGridColumns = computed(() => {
    const cols = ['150px', '1.6fr'];
    if (perm.has('product.upstream_info_view')) cols.push('1.1fr');
    if (Number(form.value.service_mode) !== 0) cols.push('1.4fr');
    if (perm.has('product.commission_view')) cols.push('110px');
    cols.push('100px', '54px', '62px');
    return cols.join(' ');
  });

  // 详情模板的四个输入统一序列化到 tariff_desc(JSON)，预览实时更新
  watch(
    () => [form.value?.tariff_original, form.value?.tariff_text, form.value?.tariff_summary, form.value?.tariff_extra_tips],
    () => {
      if (!form.value) return;
      form.value.tariff_desc = buildTariffDesc();
    },
  );

  const onProductTypeChange = () => {
    if (!isDeviceForm.value) return;
    if (!['basic', 'detail'].includes(formTab.value)) formTab.value = 'basic';
  };

  const importVisible = ref(false);
  const importChannelId = ref<number>();
  const importList = ref<ImportDraft[]>([]);
  const importLoading = ref(false);
  const importKeyword = ref('');
  const importOperator = ref('');
  const importingCode = ref('');
  const batchImporting = ref(false);
  const importStatus = ref(1);
  const importTransferImages = ref(false);
  const importSelected = ref<string[]>([]);
  const importTask = ref<ImportTask | null>(null);
  const importTaskCreating = ref(false);
  const importTaskActing = ref(false);
  const importPagination = reactive({ total: 0, current: 1, pageSize: 10, showTotal: true });
  let importTaskTimer: ReturnType<typeof setTimeout> | null = null;
  let importTaskPollingToken = 0;

  /** 当前页可勾选（已导入的禁用） */
  const importSelectable = computed(() => importList.value.filter((r) => !r.imported));
  const importAllChecked = computed(() =>
    importSelectable.value.length > 0
    && importSelectable.value.every((r) => importSelected.value.includes(r.channel_product_code))
  );
  const importSomeChecked = computed(() =>
    importSelectable.value.some((r) => importSelected.value.includes(r.channel_product_code))
  );
  const isImportSelected = (code: string) => importSelected.value.includes(code);
  const toggleImportOne = (code: string, checked: any) => {
    const on = checked === true;
    const set = new Set(importSelected.value);
    if (on) set.add(code);
    else set.delete(code);
    importSelected.value = [...set];
  };
  const toggleImportAll = (checked: any) => {
    const on = checked === true;
    const set = new Set(importSelected.value);
    importSelectable.value.forEach((r) => {
      if (on) set.add(r.channel_product_code);
      else set.delete(r.channel_product_code);
    });
    importSelected.value = [...set];
  };
  const clearImportSelection = () => { importSelected.value = []; };
  const importStatusLabel = (v: number) => ({ 0: '草稿', 1: '上架', 2: '下架' } as Record<number, string>)[v] ?? '草稿';

  const importTaskActive = computed(() =>
    !!importTask.value && [0, 1].includes(Number(importTask.value.status))
  );
  const importTaskTagColor = computed(() => {
    const map: Record<number, string> = { 0: 'orange', 1: 'blue', 2: 'green', 3: 'red', 4: 'gray' };
    return map[Number(importTask.value?.status ?? 0)] ?? 'gray';
  });
  const importTaskProgressColor = computed(() => {
    const status = Number(importTask.value?.status ?? 0);
    if (status === 2) return 'rgb(var(--green-6))';
    if (status === 3) return 'rgb(var(--red-6))';
    return 'rgb(var(--arcoblue-6))';
  });

  const stopImportTaskPolling = () => {
    importTaskPollingToken += 1;
    if (importTaskTimer !== null) {
      clearTimeout(importTaskTimer);
      importTaskTimer = null;
    }
  };

  const refreshAfterImportTask = () => {
    if (importVisible.value) loadImport(importPagination.current);
    load();
  };

  const onImportTaskSettled = (task: ImportTask) => {
    const status = Number(task.status);
    if (status === 2) {
      const failText = Number(task.failed) > 0 ? `，失败 ${task.failed} 个` : '';
      Message.success(`全量导入完成：成功 ${task.imported} 个，跳过 ${task.skipped} 个${failText}`);
      refreshAfterImportTask();
    } else if (status === 3) {
      Message.error(task.message || '全量导入失败');
      refreshAfterImportTask();
    } else if (status === 4) {
      refreshAfterImportTask();
    }
  };

  const startImportTaskPolling = () => {
    stopImportTaskPolling();
    if (!importTask.value || !importTaskActive.value) return;
    const taskId = Number(importTask.value.id);
    const token = importTaskPollingToken;
    const tick = async () => {
      if (token !== importTaskPollingToken) return;
      try {
        const res = await getImportTask({ id: taskId });
        if (token !== importTaskPollingToken) return;
        const t = res.data.task;
        if (t) {
          const wasActive = importTaskActive.value;
          importTask.value = t;
          if (importTaskActive.value) {
            importTaskTimer = setTimeout(tick, 2000);
            return;
          }
          if (wasActive) onImportTaskSettled(t);
          return;
        }
      } catch {
        /* 网络抖动继续轮询 */
      }
      if (token === importTaskPollingToken) {
        importTaskTimer = setTimeout(tick, 3000);
      }
    };
    importTaskTimer = setTimeout(tick, 1500);
  };

  const loadActiveImportTask = async () => {
    stopImportTaskPolling();
    importTask.value = null;
    const channelId = importChannelId.value;
    if (!channelId) return;
    try {
      const res = await getImportTask({ channelId });
      if (channelId !== importChannelId.value) return;
      const task = res.data.task;
      if (!task) return;
      importTask.value = task;
      if (importTaskActive.value) startImportTaskPolling();
    } catch {
      /* 静默 */
    }
  };

  const hideImportTask = () => {
    stopImportTaskPolling();
    importTask.value = null;
  };

  const startFullImport = async () => {
    if (!importChannelId.value) return;
    importTaskCreating.value = true;
    try {
      const res = await startImportAll({
        channelId: importChannelId.value,
        status: importStatus.value,
        transferImages: importTransferImages.value,
      });
      importTask.value = res.data.task;
      Message.success('全量导入任务已开始');
      startImportTaskPolling();
    } catch {
      /* interceptor 提示 */
    } finally {
      importTaskCreating.value = false;
    }
  };

  const confirmFullImport = () => {
    if (!importChannelId.value || importTaskActive.value) return;
    const channel = importChannels.value.find((c) => c.id === importChannelId.value);
    Modal.confirm({
      title: '确认全量导入',
      content: `将导入「${channel?.name || '当前渠道'}」的全部在售产品，不受当前搜索和运营商筛选影响；已导入的产品会自动跳过。任务在后台执行，可关闭弹窗稍后查看进度。`,
      okText: '开始导入',
      cancelText: '取消',
      onOk: () => startFullImport(),
    });
  };

  const cancelFullImport = () => {
    if (!importTask.value || !importTaskActive.value) return;
    const taskId = importTask.value.id;
    Modal.confirm({
      title: '取消全量导入',
      content: '已导入的产品会保留，剩余未处理的产品不会继续导入。',
      okText: '确定取消',
      cancelText: '再想想',
      onOk: async () => {
        importTaskActing.value = true;
        try {
          const res = await cancelImportTask(taskId);
          stopImportTaskPolling();
          importTask.value = res.data.task;
          Message.success('已取消全量导入');
          refreshAfterImportTask();
        } catch {
          /* interceptor 提示 */
        } finally {
          importTaskActing.value = false;
        }
      },
    });
  };

  const retryFullImport = async () => {
    if (!importTask.value || ![3, 4].includes(Number(importTask.value.status))) return;
    importTaskActing.value = true;
    try {
      const res = await retryImportTask(importTask.value.id);
      importTask.value = res.data.task;
      Message.success('已重新开始全量导入');
      startImportTaskPolling();
    } catch {
      /* interceptor 提示 */
    } finally {
      importTaskActing.value = false;
    }
  };

  watch(importChannelId, () => {
    clearImportSelection();
    // 不同上游的产品范围不同，切渠道时重置筛选，避免带着上一次条件看起来像“没有商品”
    importKeyword.value = '';
    importOperator.value = '';
    hideImportTask();
    if (importVisible.value) loadActiveImportTask();
  });

  /**
   * 可发地区可读文本
   *
   * service_regions 的 key 是省 6 位码、值是市 6 位码数组，
   * 需要翻成名称展示（转换逻辑见 utils/region.ts，与 C 端同源）。
   */
  const regionText = (record: any): string => serviceRegionsText(record.service_regions, Number(record.region_mode) === 2 ? 2 : 1);

  const opLabel = (v: string) => ({ mobile: '移动', unicom: '联通', telecom: '电信', broadcast: '广电' } as Record<string, string>)[v] ?? v;
  const opColor = (v: string) => ({ mobile: 'blue', unicom: 'red', telecom: 'green', broadcast: 'purple' } as Record<string, string>)[v] ?? 'gray';
  const isDeviceRow = (p: Record<string, any>) => p.product_type === 'device';
  const rebateLabel = (v: number | null) => (v === 1 ? '月返' : v === 2 ? '秒返' : '-');
  const statusLabel = (v: number) => ({ 0: '草稿', 1: '上架', 2: '下架' } as Record<number, string>)[v] ?? v;
  const statusColor = (v: number) => ({ 0: 'gray', 1: 'green', 2: 'orange' } as Record<number, string>)[v] ?? 'gray';

  const verifyModeText = (v: number | string) =>
    ({ 0: '无需验证', 1: '短信验证', 2: '三要素', 3: '短信+三要素' } as Record<number, string>)[Number(v)] ?? '无需验证';

  /**
   * 卡片上的验证文案
   *
   * 0 无需验证 / 1 短信验证 / 2 实名核验（三要素）/ 3 双重验证（短信+三要素）
   * 与详情弹窗的措辞不同：卡片要短，且「实名核验」比「三要素」更好懂
   */
  const verifyLabel = (v: number | string) =>
    ({ 0: '无需验证', 1: '短信验证', 2: '实名核验', 3: '双重验证' } as Record<number, string>)[Number(v)] ??
    '无需验证';

  /**
   * 照片需求（四种组合）
   *
   * 三照（need_idcard_photos）与自定义照片（need_photo4）是**两个独立开关**：
   *   都不开         → 无需照片
   *   只开自定义     → 用户只传那一张，共 1 张
   *   只开三照       → 人像/国徽/手持，共 3 张
   *   两个都开       → 4 张
   */
  const photoText = (p: Record<string, any>) => {
    const idcard = Number(p.need_idcard_photos) === 1;
    const custom = Number(p.need_photo4) === 1;
    if (idcard && custom) return '四张照片';
    if (idcard) return '三张照片';
    if (custom) return '一张照片';
    return '无需照片';
  };

  const load = async () => {
    loading.value = true;
    loadError.value = '';
    selectedIds.value = [];
    try {
      // 创建时间区间：[start, end]
      const created = Array.isArray(queryForm.createdRange) && queryForm.createdRange.length === 2
        ? queryForm.createdRange
        : ['', ''];

      const res = await getProductList({
        page: pagination.current,
        pageSize: pagination.pageSize,
        keyword: queryForm.keyword || undefined,
        productCode: perm.has('product.upstream_info_view') ? (queryForm.productCode || undefined) : undefined,
        status: queryForm.status,
        product_type: queryForm.productType,
        operator: queryForm.operator,
        rebateType: perm.has('product.commission_view') ? queryForm.rebateType : undefined,
        needPhoto: queryForm.needPhoto,
        needSelect: queryForm.needSelect,
        sourceType: perm.has('product.upstream_info_view') ? queryForm.sourceType : undefined,
        feeMin: queryForm.feeMin || undefined,
        feeMax: queryForm.feeMax || undefined,
        commissionMin: perm.has('product.commission_view') ? (queryForm.commissionMin || undefined) : undefined,
        commissionMax: perm.has('product.commission_view') ? (queryForm.commissionMax || undefined) : undefined,
        // ---- 本轮新增 ----
        channel_id: perm.has('product.upstream_info_view') ? (queryForm.channelId ?? undefined) : undefined,
        verifyMode: queryForm.verifyMode,
        needPhoto4: queryForm.needPhoto4,
        location: queryForm.location || undefined,
        province: queryForm.province || undefined,
        age: queryForm.age || undefined,
        priceMin: queryForm.priceMin || undefined,
        priceMax: queryForm.priceMax || undefined,
        createdStart: created[0] || undefined,
        createdEnd: created[1] || undefined,
        hasTakeDown: queryForm.hasTakeDown ?? undefined,
        openapiEnabled: queryForm.openapiEnabled ?? undefined,
      });
      list.value = res.data.list ?? [];
      pagination.total = res.data.total ?? 0;
    } catch (e: any) {
      loadError.value = e?.message || '加载失败，请稍后重试';
      list.value = [];
      pagination.total = 0;
    } finally {
      loading.value = false;
    }
  };

  const onPage = (page: number) => {
    pagination.current = page;
    load();
  };
  const onSearch = () => {
    pagination.current = 1;
    load();
  };
  const resetQueryForm = () => {
    Object.assign(queryForm, {
      keyword: '', productCode: '', status: 1, channelId: undefined,
      productType: undefined, operator: undefined, rebateType: undefined,
      verifyMode: undefined, needPhoto: undefined, needPhoto4: undefined,
      needSelect: undefined, location: '', province: undefined, age: undefined,
      feeMin: undefined, feeMax: undefined, commissionMin: undefined, commissionMax: undefined,
      priceMin: undefined, priceMax: undefined,
      sourceType: undefined, createdRange: [],
      openapiEnabled: undefined,
      hasTakeDown: undefined,
    });
  };
  const resetQuery = () => {
    resetQueryForm();
    pagination.current = 1;
    load();
  };
  const applySavedView = (query: Record<string, any>) => {
    resetQueryForm();
    Object.assign(queryForm, query || {});
    pagination.current = 1;
    load();
  };

  const blankForm = () => ({
    product_type: 'sim', title: '', subtitle: '', operator: null, supported_operators: [] as string[], cover_img: '', location_desc: '',
    forbidden_regions: '',
    selling_points: [] as string[], sort: 0, hide_in_shop: 0,
    monthly_fee: null, data_general: '', data_directional: '', voice_minutes: '',
    is_converged: 0, broadband_payment_model: 0, broadband_rate: '', broadband_up_rate: '', broadband_extra: '',
    broadband_install_cost: null as number | null,
    contract_period: '', age_min: null, age_max: null,
    rebate_type: null, settlement_note: '', channel_note: '',
    need_select_number: 0, select_number_code: '', need_idcard_photos: 0, need_photo4: 0,
    channel_id: null, channel_product_code: '', follow_flow_id: null,
    service_mode: 0, redirect_url: '',
    photo4_title: '', photo4_prompt: '', photo4_demo: '',
    service_regions: null as Record<string, string[]> | null,
    region_mode: 2,
    activation_desc: '', first_charge_desc: '', delivery_desc: '', delivery_method: '', detail_content: '', tariff_desc: '', popup_content: '',
    tariff_original: '', tariff_text: '', tariff_summary: '', tariff_extra_tips: '',
    status: 0,
    openapi_enabled: 0,
    openapi_price: null as number | null,
    openapi_commission: null as number | null,
    take_down_time: '',
    specs: [] as Array<ProductSpecRow & { _key?: string }>,
  });

  /**
   * 富文本高度：跟随窗口
   *
   * 抽屉是全屏高度的，编辑器要「撑满」只能按视口算：
   * 减去 tab 头(54) + 表单项标题/说明(约 60) + 抽屉上下留白(约 90) 。
   * 窗口 resize 时重算，避免缩放后编辑器高度不跟着变。
   */
  const editorFillHeight = ref(420);
  const calcEditorHeight = () => {
    editorFillHeight.value = Math.max(260, window.innerHeight - 300);
  };

  /** 富文本 → 纯文本（用于把历史 HTML 灌进普通输入框） */
  const stripHtml = (html: unknown): string => {
    const raw = String(html ?? '').trim();
    if (raw === '') return '';
    if (!/[<>]/.test(raw)) return raw; // 本来就是纯文本
    const div = document.createElement('div');
    div.innerHTML = raw;
    return (div.textContent ?? '').trim();
  };

  /** 富文本是否有实际内容（纯文本或图片/表格/视频） */
  const richContentExists = (html: unknown): boolean => {
    const raw = String(html ?? '');
    return stripHtml(raw) !== '' || /<(img|video|table|iframe)\b/i.test(raw);
  };

  /** 接口的 decimal 字段是字符串，InputNumber 必须收到 number 才能回显 */
  const formNum = (v: unknown): number | null => {
    if (v === null || v === undefined || v === '') return null;
    const n = Number(v);
    return Number.isFinite(n) ? n : null;
  };

  let specKeySeed = 0;
  const nextSpecKey = () => `sp_${Date.now()}_${++specKeySeed}`;
  type SpecFormRow = ProductSpecRow & { _key?: string };

  const normalizeSpecRows = (raw: unknown): SpecFormRow[] => {
    if (!Array.isArray(raw)) return [];
    return raw.map((item) => {
      const s = (item || {}) as Record<string, unknown>;
      return {
        id: formNum(s.id) ?? undefined,
        spec_name: String(s.spec_name ?? ''),
        spec_desc: String(s.spec_desc ?? ''),
        upstream_code: String(s.upstream_code ?? ''),
        redirect_url: String(s.redirect_url ?? ''),
        commission: formNum(s.commission),
        status: formNum(s.status) === 0 ? 0 : 1,
        sort: formNum(s.sort) ?? 0,
        _key: nextSpecKey(),
      };
    });
  };

  const addSpec = () => {
    if (!Array.isArray(form.value.specs)) form.value.specs = [];
    const nextSort = (form.value.specs.length + 1) * 10;
    form.value.specs.push({
      spec_name: '',
      spec_desc: '',
      upstream_code: '',
      redirect_url: '',
      commission: null,
      status: 1,
      sort: nextSort,
      _key: nextSpecKey(),
    });
  };

  const removeSpec = (index: number) => {
    if (!Array.isArray(form.value.specs)) return;
    form.value.specs.splice(index, 1);
  };

  const splitLines = (value: unknown): string[] =>
    String(value ?? '')
      .replace(/\r\n?/g, '\n')
      .split('\n')
      .map((v) => v.trim())
      .filter(Boolean);

  const parseTariffForm = (raw: unknown) => {
    const text = String(raw ?? '').trim();
    if (text.startsWith('{')) {
      try {
        const d = JSON.parse(text) as Record<string, unknown>;
        return {
          original_plan: String(d.original_plan ?? ''),
          lines: Array.isArray(d.lines) ? splitLines(d.lines.join('\n')).join('\n') : String(d.lines ?? ''),
          summary: String(d.summary ?? ''),
          extra_tips: Array.isArray(d.extra_tips) ? splitLines(d.extra_tips.join('\n')).join('\n') : String(d.extra_tips ?? ''),
        };
      } catch {
        /* 兼容历史纯文本 */
      }
    }
    return { original_plan: '', lines: text, summary: '', extra_tips: '' };
  };

  const buildTariffDesc = (): string => {
    const data = {
      original_plan: String(form.value.tariff_original ?? '').trim(),
      lines: splitLines(form.value.tariff_text),
      summary: String(form.value.tariff_summary ?? '').trim(),
      extra_tips: splitLines(form.value.tariff_extra_tips),
    };
    if (data.original_plan === '' && data.lines.length === 0 && data.summary === '' && data.extra_tips.length === 0) {
      return '';
    }
    return JSON.stringify(data);
  };

  const openEdit = async (row?: ProductRow) => {
    // 流程可能在产品页打开后被创建/发布，进入编辑时重新拉取
    try {
      const flowRes = await getFollowFlowOptions();
      followFlows.value = flowRes.data.list ?? [];
    } catch {
      /* 静默 */
    }
    if (row) {
      const res = await getProductDetail(row.id);
      const d = res.data;
      const rebateType = formNum(d.rebate_type);
      const channelId = formNum(d.channel_id);
      form.value = {
        ...blankForm(),
        ...d,
        selling_points: Array.isArray(d.selling_points) ? d.selling_points : [],
        supported_operators: Array.isArray(d.supported_operators) ? d.supported_operators : [],
        service_regions: d.service_regions && typeof d.service_regions === 'object' ? d.service_regions : null,
        specs: normalizeSpecRows(d.specs),
        region_mode: formNum(d.region_mode) === 1 ? 1 : 2,
        // 所有数字字段统一归一化；只给 InputNumber 传 number
        sort: formNum(d.sort) ?? 0,
        monthly_fee: formNum(d.monthly_fee),
        sale_price: formNum(d.sale_price),
        upstream_commission: formNum(d.upstream_commission),
        age_min: formNum(d.age_min),
        age_max: formNum(d.age_max),
        rebate_type: rebateType && rebateType > 0 ? rebateType : null,
        verify_mode: formNum(d.verify_mode) ?? 0,
        is_converged: formNum(d.is_converged) === 1 ? 1 : 0,
        broadband_payment_model: formNum(d.broadband_payment_model) === 1 ? 1 : 0,
        broadband_rate: String(d.broadband_rate ?? ''),
        broadband_up_rate: String(d.broadband_up_rate ?? ''),
        broadband_extra: String(d.broadband_extra ?? ''),
        broadband_install_cost: formNum(d.broadband_install_cost),
        status: formNum(d.status) ?? 0,
        hide_in_shop: formNum(d.hide_in_shop) === 1 ? 1 : 0,
        openapi_enabled: formNum(d.openapi_enabled) === 1 ? 1 : 0,
        openapi_price: formNum(d.openapi_price),
        openapi_commission: formNum(d.openapi_commission),
        channel_id: channelId && channelId > 0 ? channelId : null,
        follow_flow_id: formNum(d.follow_flow_id),
        service_mode: [0, 1, 2].includes(Number(formNum(d.service_mode) ?? 0)) ? Number(formNum(d.service_mode) ?? 0) : 0,
        redirect_url: String(d.redirect_url ?? ''),
        need_select_number: formNum(d.need_select_number) === 1 ? 1 : 0,
        need_idcard_photos: formNum(d.need_idcard_photos) === 1 ? 1 : 0,
        need_photo4: formNum(d.need_photo4) === 1 ? 1 : 0,
        take_down_time: d.take_down_time ?? '',
        // 首充说明已改为纯文本输入；历史数据可能存的是富文本，这里剥掉标签
        first_charge_desc: stripHtml(d.first_charge_desc),
        tariff_desc: String(d.tariff_desc ?? ''),
        ...(() => {
          const t = parseTariffForm(d.tariff_desc);
          return {
            tariff_original: t.original_plan,
            tariff_text: t.lines,
            tariff_summary: t.summary,
            tariff_extra_tips: t.extra_tips,
          };
        })(),
      };
    } else {
      form.value = blankForm();
    }
    editVisible.value = true;
  };

  const submit = async () => {
    // 定时下架必须在未来，否则一保存就会被 product:offline 立刻下架
    const td = String(form.value.take_down_time || '').trim();
    if (td !== '' && new Date(td.replace(/-/g, '/')).getTime() <= Date.now()) {
      Message.error('定时下架时间必须晚于当前时间');
      formTab.value = 'basic';
      return;
    }
    if (isDeviceForm.value && !(form.value.supported_operators ?? []).length) {
      Message.error('设备商品至少选择一个支持运营商');
      formTab.value = 'basic';
      return;
    }
    const serviceMode = Number(form.value.service_mode ?? 0);
    if (![0, 1, 2].includes(serviceMode)) {
      Message.error('请选择正确的办理方式');
      formTab.value = 'basic';
      return;
    }
    const redirectUrl = String(form.value.redirect_url ?? '').trim();
    if (serviceMode !== 0 && !redirectUrl) {
      Message.error('跳转办理必须填写跳转链接');
      formTab.value = 'basic';
      return;
    }
    if (redirectUrl) {
      let valid = false;
      try {
        const parsed = new URL(redirectUrl.replace(/\{(order_no|order_id|spec_id)\}/g, '1'));
        valid = parsed.protocol === 'http:' || parsed.protocol === 'https:';
      } catch {
        valid = false;
      }
      if (!valid) {
        Message.error('跳转链接必须是 http:// 或 https:// 开头的有效地址');
        formTab.value = 'basic';
        return;
      }
    }

    if (!isDeviceForm.value) {
      const specs = (Array.isArray(form.value.specs) ? form.value.specs : []).map((sp: SpecFormRow, idx: number) => ({
        ...sp,
        spec_name: String(sp.spec_name ?? '').trim(),
        spec_desc: String(sp.spec_desc ?? '').trim(),
        upstream_code: String(sp.upstream_code ?? '').trim(),
        redirect_url: serviceMode === 0 ? '' : String(sp.redirect_url ?? '').trim(),
        commission: formNum(sp.commission),
        status: Number(sp.status) === 0 ? 0 : 1,
        sort: formNum(sp.sort) ?? (idx + 1) * 10,
      }));
      const seen = new Set<string>();
      for (const sp of specs) {
        if (!sp.spec_name) {
          Message.error('请填写规格名称');
          formTab.value = 'package';
          return;
        }
        if (seen.has(sp.spec_name)) {
          Message.error(`规格名称不能重复：${sp.spec_name}`);
          formTab.value = 'package';
          return;
        }
        seen.add(sp.spec_name);
      }
      form.value.specs = specs;
    } else {
      form.value.specs = [];
    }

    saving.value = true;
    try {
      form.value.tariff_desc = buildTariffDesc();
      await saveProduct(form.value);
      Message.success('保存成功');
      editVisible.value = false;
      await load();
    } catch {
      /* interceptor 提示 */
    } finally {
      saving.value = false;
    }
  };

  const toggle = async (row: ProductRow, status: number) => {
    await setProductStatus(row.id, status);
    Message.success(status === 1 ? '已上架' : '已下架');
    await load();
  };

  /**
   * 卡片左上角开关：直接切换上下架
   *
   * 单独一个方法是因为开关要 loading 态（防止连点重复请求），
   * 且失败时要把开关拨回原位（不能只靠 load 刷新，视觉上会闪烁）。
   */
  const togglingId = ref(0);
  const toggleStatus = async (row: ProductRow, on: boolean) => {
    const target = on ? 1 : 2;
    if (row.status === target) return;
    togglingId.value = row.id;
    try {
      await setProductStatus(row.id, target);
      Message.success(target === 1 ? '已上架' : '已下架');
      await load();
    } catch {
      /* interceptor 已提示，load 会让开关回到真实状态 */
      await load();
    } finally {
      togglingId.value = 0;
    }
  };

  const confirmRemove = (row: ProductRow) => {
    Modal.confirm({
      title: '删除产品',
      content: `确认删除「${row.title}」？有订单的产品不可删除，建议改为下架。`,
      okButtonProps: { status: 'danger' },
      onOk: () => remove(row),
    });
  };

  const rateText = (v: number | null | undefined) =>
    v === null || v === undefined ? '—' : `${Number(v).toFixed(1)}%`;

  const cloneOne = async (row: ProductRow) => {
    if (cloningId.value) return;
    cloningId.value = row.id;
    try {
      const res = await cloneProduct(row.id);
      // 克隆结果是草稿：自动切到草稿筛选并回到第一页，保证新商品立即可见
      queryForm.status = 0;
      pagination.current = 1;
      await load();
      Message.success(`已克隆为草稿，已切换到草稿列表：${res.data.title}`);
    } catch (e: any) {
      Message.error(e?.message || '克隆失败');
    } finally {
      cloningId.value = 0;
    }
  };

  /** 置顶/取消置顶：置顶后后台和 C 端都排在最前 */
  const toggleTop = async (row: ProductRow) => {
    if (togglingTopId.value) return;
    const next = Number(row.is_top) === 1 ? 0 : 1;
    togglingTopId.value = row.id;
    try {
      if (next === 1) {
        await moveProductSort(row.id, 'top');
      } else {
        await setProductTop(row.id, 0);
      }
      Message.success(next === 1 ? '已置顶，C端将优先展示' : '已取消置顶');
      await load();
    } catch (e: any) {
      Message.error(e?.message || '设置置顶失败');
    } finally {
      togglingTopId.value = 0;
    }
  };
  /**
   * 打开产品详情
   *
   * 必须拉一次详情接口：列表接口只挑常用列（不含 upstream_raw、详情图、
   * 说明文案等），而详情弹窗要展示 products 表全部字段。
   */
  const detailLoading = ref(false);
  const openDetail = async (row: ProductRow) => {
    detailVisible.value = true;
    detailLoading.value = true;
    // 先用列表行占位，避免弹窗空白
    detailData.value = { ...row, regionText: regionText(row) };
    try {
      const res = await getProductDetail(row.id);
      const d = res.data;
      detailData.value = {
        ...d,
        // 派生字段列表接口有、详情接口没有，补回来
        typeText: d.product_type === 'broadband' ? '宽带' : d.product_type === 'device' ? '设备' : '号卡',
        statusText: { 0: '草稿', 1: '上架', 2: '下架' }[Number(d.status)] ?? '',
        rebateText: { 1: '月返', 2: '秒返' }[Number(d.rebate_type)] ?? '',
        sourceText: Number(d.source_type) === 2 ? '上游导入' : '本地创建',
        channelName: row.channelName ?? '',
        regionText: regionText(d),
      };
    } catch {
      /* 接口失败就保留列表行数据，弹窗仍可看基础信息 */
    } finally {
      detailLoading.value = false;
    }
  };

  /** 年龄段文本（宽带产品也有年龄限制） */
  const ageText = (p: Record<string, any>) => {
    const a = p.age_min;
    const b = p.age_max;
    if (a === null && b === null) return '不限';
    if (a !== null && b !== null) return `${a}-${b} 岁`;
    return a !== null ? `${a} 岁以上` : `${b} 岁以下`;
  };

  const remove = async (row: ProductRow) => {
    try {
      await deleteProduct(row.id);
      Message.success('已删除');
      await load();
    } catch {
      /* 提示 */
    }
  };

  // ===== 批量操作 =====
  const batchSetStatus = (status: 1 | 2, label: string) => {
    const ids = [...selectedIds.value];
    if (!ids.length) return;
    Modal.confirm({
      title: `批量${label}`,
      content: `确认${label}选中的 ${ids.length} 个产品？`,
      onOk: async () => {
        try {
          const res = await batchProductStatus(ids, status);
          Message.success(`已${label} ${res.data.count} 个产品`);
          await load();
        } catch {
          /* 拦截器已提示 */
        }
      },
    });
  };

  const batchSetSort = (
    action: 'top' | 'untop' | 'first' | 'last',
    label: string
  ) => {
    const ids = [...selectedIds.value];
    if (!ids.length) return;
    Modal.confirm({
      title: `批量${label}`,
      content: `确认对选中的 ${ids.length} 个产品执行「${label}」？`,
      onOk: async () => {
        try {
          await batchProductSort(ids, action);
          Message.success(`已${label}`);
          await load();
        } catch {
          /* 拦截器已提示 */
        }
      },
    });
  };

  const onBatchAction = (value: string | number | Record<string, any> | undefined) => {
    const action = String(value ?? '');
    if (action === 'online') batchSetStatus(1, '上架');
    if (action === 'offline') batchSetStatus(2, '下架');
    if (action === 'sort_top') batchSetSort('top', '置顶');
    if (action === 'sort_untop') batchSetSort('untop', '取消置顶');
    if (action === 'sort_first') batchSetSort('first', '移到最前');
    if (action === 'sort_last') batchSetSort('last', '移到最后');
    if (action === 'delete') batchDelete();
  };

  const batchDelete = () => {
    const ids = [...selectedIds.value];
    if (!ids.length) return;
    Modal.confirm({
      title: '批量删除',
      content: `确认删除选中的 ${ids.length} 个产品？有订单引用的产品会自动跳过，删除后不可恢复。`,
      okButtonProps: { status: 'danger' },
      onOk: async () => {
        try {
          const res = await batchDeleteProducts(ids);
          const { deleted, skipped } = res.data;
          if (deleted > 0) Message.success(`已删除 ${deleted} 个产品`);
          if (skipped?.length) {
            const names = skipped.slice(0, 3).map((s) => s.title || `#${s.id}`).join('、');
            Message.warning(
              `${skipped.length} 个产品未删除（${names}${skipped.length > 3 ? ' 等' : ''}）：有订单引用，请改为下架`
            );
          }
          await load();
        } catch {
          /* 拦截器已提示 */
        }
      },
    });
  };

  // ===== 图片上传 =====
  const uploadImage = async (file: File, scene = 'products'): Promise<string> => {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('scene', scene);
    const token = getToken();
    const resp = await fetch('/admin/upload/image', {
      method: 'POST',
      headers: { Authorization: `Bearer ${token}` },
      body: fd,
    });
    const json = await resp.json();
    if (json.code !== 0) throw new Error(json.msg || '上传失败');
    return json.data.url as string;
  };

  const uploadCover = (opt: any) => {
    const file = opt.fileItem?.file as File;
    if (!file) return { abort: () => undefined };
    uploadImage(file)
      .then((url) => {
        form.value.cover_img = url;
        Message.success('封面上传成功');
        opt.onSuccess?.({});
      })
      .catch((e: Error) => {
        Message.error(e.message);
        opt.onError?.(e);
      });
    return { abort: () => undefined };
  };

  // ===== 图文预览 → 生成并落库 =====
  const captureMaterialFile = async (kind: 'cover' | 'detail'): Promise<File> => {
    await nextTick();
    await new Promise<void>((resolve) => {
      requestAnimationFrame(() => requestAnimationFrame(() => resolve()));
    });
    const wrap = materialCaptureRef.value;
    if (!wrap) throw new Error('模板尚未渲染完成');
    const width = kind === 'cover' ? 1000 : 750;
    const height = kind === 'cover' ? 1000 : Math.ceil(wrap.getBoundingClientRect().height);
    if (height < 10) throw new Error('模板高度异常');
    const { default: html2canvas } = await import('html2canvas');
    const canvas = await html2canvas(wrap, {
      width,
      height,
      // 详情图按 2 倍分辨率输出（1500px 宽），避免在手机/高分屏上放大发虚
      scale: kind === 'detail' ? 2 : 1,
      useCORS: true,
      backgroundColor: null,
      logging: false,
    });
    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/png'));
    if (!blob) throw new Error('图片生成失败');
    return new File([blob], `product-${kind}-${Date.now()}.png`, { type: 'image/png' });
  };

  const useTemplateCover = async () => {
    if (materialBusy.value) return;
    materialBusy.value = 'cover';
    materialKind.value = 'cover';
    try {
      const file = await captureMaterialFile('cover');
      const url = await uploadImage(file);
      if (form.value.id) {
        await saveProduct({ id: form.value.id, cover_img: url });
        form.value.cover_img = url;
        Message.success('主图已生成并替换');
        await load();
      } else {
        form.value.cover_img = url;
        Message.info('主图已生成，保存产品后生效');
      }
    } catch (e: any) {
      Message.error(e?.message || '主图生成失败');
    } finally {
      materialKind.value = '';
      materialBusy.value = '';
    }
  };

  const generateTemplateDetail = async () => {
    materialBusy.value = 'detail';
    materialKind.value = 'detail';
    try {
      const file = await captureMaterialFile('detail');
      const url = await uploadImage(file);
      const html = `<p><img src="${url}" alt=""></p>`;
      if (form.value.id) {
        await saveProduct({ id: form.value.id, detail_content: html });
        form.value.detail_content = html;
        Message.success('详情图已生成并替换');
        await load();
      } else {
        form.value.detail_content = html;
        Message.info('详情图已生成，保存产品后生效');
      }
    } catch (e: any) {
      Message.error(e?.message || '详情图生成失败');
    } finally {
      materialKind.value = '';
      materialBusy.value = '';
    }
  };

  const useTemplateDetail = async () => {
    if (materialBusy.value) return;
    if (richContentExists(form.value.detail_content)) {
      Modal.confirm({
        title: '替换详情图文？',
        content: '生成的详情图会覆盖当前详情正文，原有内容不可恢复。',
        okText: '生成并替换',
        onOk: generateTemplateDetail,
      });
      return;
    }
    await generateTemplateDetail();
  };

  /** 材料示例图上传（目前只有自定义照片用；三照示例图是系统统一配置） */
  const uploadDemo = (field: string, opt: any) => {
    const file = opt.fileItem?.file as File;
    if (!file) return { abort: () => undefined };
    uploadImage(file)
      .then((url) => {
        form.value[field] = url;
        Message.success('示例图上传成功');
        opt.onSuccess?.({});
      })
      .catch((e: Error) => {
        Message.error(e.message);
        opt.onError?.(e);
      });
    return { abort: () => undefined };
  };



  const loadChannels = async () => {
    if (!perm.has('channel.view') && !perm.has('product.import')) return;
    if (channels.value.length) return;
    try {
      const res = await getChannels();
      channels.value = res.data.list ?? [];
    } catch {
      /* 静默 */
    }
  };

  /** 导入弹窗只列「支持产品拉取」的启用账户 */
  const importChannels = computed(() =>
    channels.value.filter((c) => c.status === 1 && !!c.capabilities?.catalog)
  );

  const openImport = async () => {
    importVisible.value = true;
    importSelected.value = [];
    importKeyword.value = '';
    importOperator.value = '';
    importStatus.value = 1;
    importTransferImages.value = false;
    await loadChannels();
    if (importChannels.value.length === 1) {
      importChannelId.value = importChannels.value[0].id;
    }
    await loadActiveImportTask();
  };

  const searchImport = () => {
    if (!importChannelId.value) return;
    clearImportSelection();
    loadImport(1);
  };

  const loadImport = async (page = 1) => {
    if (!importChannelId.value) return;
    importLoading.value = true;
    importPagination.current = page;
    try {
      const res = await getImportList({
        channelId: importChannelId.value,
        page,
        pageSize: importPagination.pageSize,
        keyword: importKeyword.value.trim(),
        operator: importOperator.value,
      });
      importList.value = res.data.list ?? [];
      importPagination.total = res.data.total ?? 0;
    } catch {
      /* interceptor 提示（上游失败） */
    } finally {
      importLoading.value = false;
    }
  };

  const doImport = async (row: ImportDraft) => {
    if (!importChannelId.value) return;
    importingCode.value = row.channel_product_code;
    try {
      const res = await importProducts(importChannelId.value, [row.channel_product_code], importStatus.value, importTransferImages.value);
      const r = res.data;
      if (r.count > 0) {
        Message.success(`已导入：${row.title}（${importStatusLabel(importStatus.value)}）`);
        row.imported = true;
        importSelected.value = importSelected.value.filter((c) => c !== row.channel_product_code);
        await load();
      } else {
        Message.warning(r.skipped[0]?.reason || '导入失败');
      }
    } catch {
      /* 提示 */
    } finally {
      importingCode.value = '';
    }
  };

  /** 批量导入（勾选可能跨页，后端会跳过已导入/不存在的） */
  const doBatchImport = async () => {
    if (!importChannelId.value || !importSelected.value.length) return;
    batchImporting.value = true;
    try {
      const res = await importProducts(importChannelId.value, importSelected.value, importStatus.value, importTransferImages.value);
      const r = res.data;
      if (r.count > 0) {
        let msg = `已导入 ${r.count} 个产品（${importStatusLabel(importStatus.value)}）`;
        if (r.skipped.length) msg += `，跳过 ${r.skipped.length} 个`;
        Message.success(msg);
        if (r.skipped.length) {
          const reasons = r.skipped.slice(0, 3).map((x) => `${x.code}：${x.reason}`).join('；');
          Message.info({ content: reasons, duration: 6000 });
        }
        importSelected.value = [];
        await loadImport(importPagination.current);
        await load();
      } else {
        Message.warning(r.skipped[0]?.reason || '没有可导入的产品');
      }
    } catch {
      /* 提示 */
    } finally {
      batchImporting.value = false;
    }
  };

  /** 复制文本（product 页原本没有该工具） */
  const copyText = async (text: string, label = '内容') => {
    if (await writeClipboard(text)) Message.success(`${label}已复制`);
    else Message.warning('复制失败，请手动复制');
  };

  /* ---------------- 推广（链接 + 海报） ---------------- */
  const shareVisible = ref(false);
  const shareProduct = ref<any>(null);
  const shareCfg = ref<ShareConfig | null>(null);

  const shareChannels = computed(() => shareCfg.value?.channels ?? []);

  /**
   * 产品推广链接（店铺路径，不带查询参数）
   * 渠道参数由 SharePoster 组件按当前选中渠道拼到 /c/{channel} 路径，
   * 这样渠道只需在组件里选一次，链接与二维码同步变化。
   */
  const shareProductLink = computed(() => {
    if (!shareProduct.value) return '';
    const base = shareCfg.value?.base || location.origin;
    const code = shareCfg.value?.owner_code;
    return code ? `${base}/site/s/${code}/product/${shareProduct.value.id}` : '';
  });

  /**
   * 主图走同源代理，避免云存储未配 CORS 时 Canvas 绘制失败。
   * 模板主图由后台「图文预览 → 使用此主图」生成后已保存为封面。
   */
  const sharePosterImage = computed(() =>
    shareProduct.value?.cover_img
      ? `/h5/share/productImage?id=${shareProduct.value.id}&v=2`
      : '',
  );

  /* ---------------- 产品海报模板 ---------------- */
  const productTemplates = ref<PosterTemplate[]>([]);
  const currentTpl = ref<PosterTemplate | null>(null);
  const tplEditorVisible = ref(false);
  const editingTpl = ref<PosterTemplate | null>(null);

  const loadProductTemplates = async () => {
    try {
      const r = await getPosterTemplates(2);
      productTemplates.value = r.list;
      currentTpl.value = r.list.find((t) => t.is_default) ?? r.list[0] ?? null;
    } catch {
      /* 忽略 */
    }
  };

  const openTplEditor = (tpl?: PosterTemplate | null) => {
    editingTpl.value = tpl && !tpl.is_system ? tpl : null;
    tplEditorVisible.value = true;
  };

  const onTplSaved = async (id: number) => {
    tplEditorVisible.value = false;
    await loadProductTemplates();
    // 新建或编辑后精准选中刚保存的那一套（列表顺序不保证它在第 2 位）
    currentTpl.value = productTemplates.value.find((t) => t.id === id) ?? currentTpl.value;
  };

  /** 删除海报模板（系统默认模板 id=0，不可删） */
  const confirmDeleteTpl = (tpl: PosterTemplate) => {
    if (!tpl || tpl.is_system) return;
    Modal.confirm({
      title: '删除海报模板',
      content: `确认删除「${tpl.name}」？删除后不可恢复；若这是默认模板，会自动把剩余第一套设为默认。`,
      okText: '删除',
      cancelText: '取消',
      okButtonProps: { status: 'danger' },
      onOk: async () => {
        await deletePosterTemplate(tpl.id);
        Message.success('已删除');
        await loadProductTemplates();
        // 删的是当前选中项 → 回落到系统默认（列表第一项）
        if (currentTpl.value?.id === tpl.id) {
          currentTpl.value = productTemplates.value[0] ?? null;
        }
      },
    });
  };

  const openShare = async (p: any) => {
    shareVisible.value = true;
    shareProduct.value = null;
    try {
      const [prod, cfg] = await Promise.all([
        getShareProduct(p.id),
        getShareConfig(),
      ]);
      shareProduct.value = prod;
      shareCfg.value = cfg;
      if (!productTemplates.value.length) await loadProductTemplates();
    } catch (e: any) {
      Message.error(e?.message || '推广信息加载失败');
      shareVisible.value = false;
    }
  };

  let resizeRaf = 0;
  /** 屏幕宽度变化导致网格列数变化时，同步每页数量为「列数 × 3」，保证始终满 3 行 */
  const syncGridPageSize = () => {
    const nextCols = gridColumnsForWidth(window.innerWidth);
    if (nextCols === gridColumns.value) return;
    gridColumns.value = nextCols;
    const nextPageSize = nextCols * 3;
    if (pagination.pageSize === nextPageSize) return;
    pagination.pageSize = nextPageSize;
    pagination.current = 1;
    load();
  };
  const onWindowResize = () => {
    calcEditorHeight();
    if (resizeRaf) cancelAnimationFrame(resizeRaf);
    resizeRaf = requestAnimationFrame(syncGridPageSize);
  };

  onMounted(async () => {
    // 富文本高度按视口算一次，并在窗口缩放时重算
    calcEditorHeight();
    syncGridPageSize();
    window.addEventListener('resize', onWindowResize);

    // 全局搜索深链：/products/list?keyword=...
    if (route.query.keyword) queryForm.keyword = String(route.query.keyword);
    // 区划数据先加载：列表的地区文本、编辑抽屉的树都依赖它
    await loadRegions();
    await load();
    await loadChannels();
    try {
      const flowRes = await getFollowFlowOptions();
      followFlows.value = flowRes.data.list ?? [];
    } catch {
      /* 没有流程配置权限时静默 */
    }
  });

  watch(
    () => route.query.keyword,
    (v) => {
      if (!v) return;
      queryForm.keyword = String(v);
      pagination.current = 1;
      load();
    }
  );

  onBeforeUnmount(() => {
    window.removeEventListener('resize', onWindowResize);
    if (resizeRaf) cancelAnimationFrame(resizeRaf);
    stopImportTaskPolling();
  });
</script>

<script lang="ts">
  export default { name: 'ProductList' };
</script>

<style scoped lang="less">

  .product-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
  }

  .type-tabs {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px;
  }

  .type-tab {
    height: 32px;
    padding: 0 14px;
    border: 0;
    border-radius: 6px;
    background: transparent;
    color: var(--color-text-2);
    font-size: 13px;
    cursor: pointer;
    transition: background 0.15s, color 0.15s;

    &:hover {
      background: var(--color-fill-2);
    }

    &.active {
      background: rgba(var(--arcoblue-6), 0.1);
      color: rgb(var(--arcoblue-6));
      font-weight: 600;
    }
  }

  .toolbar-actions {
    margin-left: auto;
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

  // 按钮组间距
  :deep(.arco-table-td) .arco-space {
    flex-wrap: nowrap;
    gap: 6px !important;
  }

  .op-btn {
    padding: 0 6px;
    font-size: 13px;
    color: rgb(var(--arcoblue-6));

    &:hover {
      color: rgb(var(--arcoblue-7));
      background: rgb(var(--arcoblue-1));
    }
  }
  .op-primary { font-weight: 500; }
  .op-danger { color: rgb(var(--red-6)); }
  .nowrap { white-space: nowrap; }
  .note-ellipsis {
    display: block;
    overflow: hidden;
    max-width: 140px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  :deep(.arco-table-td) {
    vertical-align: middle;
    word-break: keep-all;
  }
  .action-icon {
    display: flex;
    align-items: center;
    margin-left: 12px;
    color: var(--color-text-2);
    cursor: pointer;

    &:hover { color: rgb(var(--arcoblue-6)); }
  }
  .cover-placeholder {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 42px;
    height: 42px;
    color: var(--color-text-4);
    font-size: 18px;
    background: var(--color-fill-1);
    border-radius: 4px;
  }
  .nowrap { white-space: nowrap; }
  .note-ellipsis {
    display: block;
    overflow: hidden;
    max-width: 140px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }
  .price { color: rgb(var(--red-6)); font-weight: 500; }
  .prod-title { font-weight: 500; color: var(--color-text-1); }
  .prod-sub { font-size: 12px; color: var(--color-text-3); }

  /* ===== 上游导入弹窗 ===== */
  .import-task {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    margin-top: 12px;
    padding: 10px 12px;
    border: 1px solid #e5e7eb;
    border-radius: 8px;
    background: var(--color-fill-1);

    &.is-2 { border-color: #b7ebc9; }
    &.is-3 { border-color: #fdcdc5; }
  }

  .import-task-main {
    flex: 1;
    min-width: 0;
  }

  .import-task-title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    color: var(--color-text-1);
    font-size: 13px;
  }

  .import-task-progress {
    margin: 8px 0 2px;
  }

  .import-task-msg,
  .import-task-error {
    margin-top: 4px;
    overflow: hidden;
    font-size: 12px;
    line-height: 18px;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .import-task-msg { color: var(--color-text-2); }
  .import-task-error { color: rgb(var(--red-6)); }

  .import-task-actions {
    flex: 0 0 auto;
  }

  .import-bar {
    margin: 12px 0;
    padding: 10px 12px;
    background: var(--color-fill-1);
    border-radius: 8px;
  }

  .toolbar-right {
    display: flex;
    align-items: center;
    justify-content: flex-end;
  }

  .hint {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .import-total {
    margin-left: 10px;
    white-space: nowrap;
  }

  .imp-cover {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 52px;
    height: 52px;
    overflow: hidden;
    color: var(--color-text-4);
    background: var(--color-fill-1);
    border-radius: 6px;

    img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }
  }

  .imp-title {
    display: flex;
    align-items: center;
    gap: 6px;
    color: var(--color-text-1);
    font-weight: 500;
    line-height: 20px;
  }

  .imp-sub {
    overflow: hidden;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .imp-tags {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-top: 4px;
  }

  .imp-meta {
    color: var(--color-text-3);
    font-size: 12px;
    white-space: nowrap;
  }

  // ===== 产品表单 =====
  .field-hint {
    margin-left: 12px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .form-block {
    padding: 4px 2px 70px;
  }

  /* 编辑器类 Tab：底部无需预留 70px，编辑器自身已按视口算高度 */
  .form-block.is-fill {
    padding-bottom: 8px;
  }

  /**
   * 材料开关卡片
   *
   * 原来三个开关用 a-form-item 竖排，每个只占 1/3 列宽、下方大片空白，
   * 也看不出开关具体管什么。改成横排卡片：标题 + 一句说明 + 右侧开关。
   */
  .mat-switches {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 12px;
    margin-bottom: 20px;
  }

  .mat-switch {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 14px;
    background: var(--color-fill-1);
    border: 1px solid transparent;
    border-radius: 8px;
    cursor: pointer;
    transition: border-color 0.2s, background 0.2s;

    &:hover { border-color: var(--color-border-2); }

    // 开启态：淡蓝底 + 边框，让「已启用」一眼可见
    &.is-on {
      background: rgba(var(--arcoblue-1), 0.6);
      border-color: rgb(var(--arcoblue-3));
    }
  }

  .ms-main { min-width: 0; }

  .ms-title {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
    line-height: 20px;
  }

  .ms-desc {
    margin-top: 2px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 17px;
  }

  // 可发地区：树占满整个表单项宽度
  .region-form-item {
    :deep(.arco-form-item-wrapper-col),
    :deep(.arco-form-item-content-wrapper),
    :deep(.arco-form-item-content) {
      width: 100%;
    }
  }


  // ===== 图片上传 =====
  .img-uploader {
    display: flex;
    align-items: flex-end;
    gap: 8px;
  }

  .demo-box {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 148px;
    height: 100px;
    overflow: hidden;
    background: var(--color-fill-1);
    border: 1px dashed var(--color-border-2);
    border-radius: 6px;

    img {
      width: 100%;
      height: 100%;
      object-fit: contain;
    }
  }

  .demo-add {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .cover-box {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 96px;
    height: 96px;
    overflow: hidden;
    background: var(--color-fill-1);
    border: 1px dashed var(--color-border-2);
    border-radius: 6px;
    cursor: pointer;
    transition: border-color 0.2s;

    &:hover { border-color: rgb(var(--arcoblue-5)); }

    img { width: 100%; height: 100%; object-fit: cover; }
  }

  .cover-add {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  // ===== 产品卡片网格 =====
  /**
   * 卡片网格
   *
   * 330px 起：1600 屏约 4 列、1280 屏约 3 列，避免单卡过宽导致内部大片空白。
   * minmax(min(330px, 100%), 1fr) 中的 min(...) 是防溢出关键：
   *   容器比 330px 还窄时（窄屏/侧栏展开），轨道会取 100% 而不是固定 330px，
   *   否则卡片会横向超出容器、右侧「删除」按钮被裁掉。
   */
  /**
   * 卡片网格
   *
   * 列宽 400px 起步（标题不截断 + 第三层一行放得下的下限），
   * 卡片自身 max-width 520px 封顶 —— 否则只剩 1 列时卡片会被拉满整屏（曾接近 900px）。
   *
   * ⚠️ 上限必须写在 .product-card 上，不能写成 minmax(400px, 520px)：
   *    auto-fill 在轨道上限确定时按**上限**算列数，
   *    963px 容器会得出 floor(977/534)=1 列，而不是 2 列。
   */
  .product-grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 14px;
  }

  /* 列数只走 1/2/3/4/6，刻意跳过 5 列，保证卡片宽度不尴尬 */
  @media (min-width: 760px) {
    .product-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }

  @media (min-width: 1100px) {
    .product-grid {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }
  }

  @media (min-width: 1500px) {
    .product-grid {
      grid-template-columns: repeat(4, minmax(0, 1fr));
    }
  }

  @media (min-width: 2100px) {
    .product-grid {
      grid-template-columns: repeat(6, minmax(0, 1fr));
    }
  }

  /**
   * 产品卡片：严格三层
   *   ① 头部：封面 | 标题+运营商+状态 / 资费描述 / 结算·材料·验证
   *   ② 中部：对接渠道 · 上游编码 · 渠道备注 / 卖点标签
   *   ③ 底部：佣金 · 售价（左） | 详情 · 编辑 · 上下架（右）
   */
  .product-card {
    position: relative;
    display: flex;
    flex-direction: column;
    width: 100%;
    background: var(--color-bg-2);
    border: 1px solid var(--color-border-1);
    border-radius: 8px;
    transition: box-shadow 0.2s, border-color 0.2s;

    &:hover {
      border-color: rgb(var(--arcoblue-5));
      box-shadow: 0 2px 12px rgba(22, 93, 255, 0.08);
    }

    /* 整卡可点开详情 */
    &.is-clickable {
      cursor: pointer;
    }

    &.is-selected {
      border-color: rgb(var(--arcoblue-6));
      box-shadow: 0 0 0 1px rgba(22, 93, 255, 0.22), 0 2px 12px rgba(22, 93, 255, 0.1);
    }
  }

  /* 卡片多选框：左上角，带白底避免压在封面上看不清 */
  .card-select {
    position: absolute;
    top: 9px;
    left: 9px;
    z-index: 3;
    display: flex;
    align-items: center;

    /* 只隐藏圆形 hover 背景，不能隐藏整个 hover 容器（勾选图标就在它里面） */
    :deep(.arco-checkbox-icon-hover) {
      background: transparent;

      &::before {
        display: none;
      }
    }

    :deep(.arco-checkbox) {
      padding: 0;
    }

    :deep(.arco-checkbox-icon) {
      width: 16px;
      height: 16px;
      border: 1.5px solid #86909c !important;
      border-radius: 4px;
      background: #fff;
      box-shadow: 0 0 0 3px rgba(255, 255, 255, 0.92), 0 1px 4px rgba(0, 0, 0, 0.2);
    }

    :deep(.arco-checkbox-checked .arco-checkbox-icon) {
      border-color: rgb(var(--primary-6)) !important;
      background: rgb(var(--primary-6));
    }
  }

  .batch-danger {
    color: rgb(var(--red-6));
  }

  .sel-count {
    color: var(--color-text-2);
    font-size: 12px;
  }

  /* ---------- 第一层：头部 ---------- */
  .card-head {
    display: flex;
    gap: 12px;
    padding: 14px 14px 12px;
  }

  /* 上下架开关：卡片右上角，与标题行垂直居中（标题行高 20px + 头部 padding 14px） */
  .card-status-switch {
    position: absolute;
    top: 16px;
    right: 14px;
    z-index: 2;
  }

  /* 置顶按钮：上下架开关左侧 */
  .card-top-btn {
    position: absolute;
    top: 14px;
    right: 46px;
    z-index: 2;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 22px;
    height: 22px;
    padding: 0;
    color: var(--color-text-3);
    font-size: 15px;
    line-height: 1;
    background: transparent;
    border: none;
    border-radius: 4px;
    cursor: pointer;
    transition: color 0.2s, background 0.2s;

    &:hover {
      color: rgb(var(--arcoblue-6));
      background: var(--color-fill-1);
    }

    &.is-top {
      color: rgb(var(--orange-6));
      background: rgba(var(--orange-6), 0.1);
    }

    &:disabled {
      cursor: wait;
      opacity: 0.6;
    }
  }

  .card-cover {
    position: relative;
    flex-shrink: 0;
    width: 84px;
    height: 84px;
    overflow: hidden;
    background: var(--color-fill-1);
    border-radius: 6px;

    img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }
  }

  .cover-empty {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    height: 100%;
    color: var(--color-text-4);
    font-size: 24px;
  }

  .card-id {
    position: absolute;
    right: 4px;
    bottom: 4px;
    padding: 0 5px;
    color: #fff;
    font-size: 11px;
    line-height: 16px;
    background: rgba(0, 0, 0, 0.55);
    border-radius: 3px;
  }
  .card-sort {
    position: absolute;
    left: 4px;
    bottom: 4px;
    padding: 0 5px;
    color: #fff;
    font-size: 11px;
    line-height: 16px;
    background: rgba(0, 0, 0, 0.45);
    border-radius: 3px;
    white-space: nowrap;
  }

  .card-head-main {
    flex: 1;
    min-width: 0;
  }

  /* 第一行：标题 + 运营商 + 状态 */
  .head-line1 {
    display: flex;
    align-items: center;
    gap: 5px;
    /* 右侧留出置顶按钮 + 上下架开关的位置，避免标题被遮挡 */
    padding-right: 72px;
    min-width: 0;
  }

  .head-tag {
    flex-shrink: 0;
  }

  .card-title {
    flex: 0 1 auto;
    min-width: 0;
    overflow: hidden;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 14px;
    line-height: 20px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  /* 第二行：资费描述 */
  .head-line2 {
    margin-top: 5px;
    overflow: hidden;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  /* 卖点：中性浅灰胶囊，弱化视觉权重，避免与标题/佣金抢注意力 */
  .selling-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 6px;
    margin-top: 6px;
  }

  .selling-tag {
    display: inline-flex;
    align-items: center;
    max-width: 100%;
    padding: 0 6px;
    overflow: hidden;
    color: rgb(var(--arcoblue-6));
    font-size: 12px;
    font-weight: 400;
    line-height: 18px;
    white-space: nowrap;
    text-overflow: ellipsis;
    background: rgba(var(--arcoblue-6), 0.07);
    border: none;
    border-radius: 3px;
  }

  /* 要求项行：结算 / 选号 / 照片 / 验证（原在头部第三行） */
  .req-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 12px;
  }

  .req-item {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 18px;

    /* 无需处理的项目弱化，避免三项都是重色（text-3 在某些主题下过淡，用 text-2） */
    &.is-none {
      color: var(--color-text-3);
      opacity: 0.85;
    }
  }

  /* 图标包一层 span：Arco 图标组件不保证转发外部 class，用容器控制颜色字号 */
  .req-icon {
    display: inline-flex;
    align-items: center;
    color: var(--color-text-3);
    font-size: 13px;

    svg {
      display: block;
    }
  }

  /* 支付方式用颜色区分：免费=绿、付费=橙，扫一眼就能分辨 */
  .req-item.is-free {
    color: rgb(var(--green-6));

    .req-icon {
      color: rgb(var(--green-6));
    }
  }

  .req-item.is-paid {
    color: rgb(var(--orange-6));

    .req-icon {
      color: rgb(var(--orange-6));
    }
  }

  /* 商品级累计表现：弱化展示，不抢标题/佣金 */
  .prod-metrics {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 10px;
    margin-top: 6px;
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 17px;
  }

  .prod-metrics b {
    color: var(--color-text-2);
    font-weight: 500;
  }

  .prod-metrics b.is-warn {
    color: rgb(var(--red-6));
  }

  /* ---------- 第二层：对接信息 + 卖点 ---------- */
  .card-mid {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 10px 14px;
    border-top: 1px dashed var(--color-border-1);
  }

  .mid-row {
    display: flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
    font-size: 12px;
    line-height: 18px;
  }

  /* 标签与渠道名贴紧，避免冒号后面出现多余空隙 */
  .mid-origin {
    display: inline-flex;
    flex: 0 1 auto;
    align-items: baseline;
    min-width: 0;
  }

  .mid-dim {
    flex: 0 0 auto;
    color: var(--color-text-3);
  }

  /* 渠道名可能很长：允许收缩省略，编码按钮始终完整显示 */
  .mid-channel {
    flex: 0 1 auto;
    min-width: 0;
    overflow: hidden;
    color: var(--color-text-2);
    font-weight: 500;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  /* 编码：灰色底的小按钮 + 复制图标；保持中性色，不使用蓝色 */
  .mid-code {
    display: inline-flex;
    flex: 0 0 auto;
    align-items: center;
    gap: 4px;
    max-width: 170px;
    padding: 1px 6px;
    overflow: hidden;
    color: var(--color-text-2);
    font-family: 'SF Mono', Menlo, Consolas, monospace;
    font-size: 11px;
    line-height: 16px;
    white-space: nowrap;
    cursor: pointer;
    appearance: none;
    background: var(--color-fill-1);
    border: 1px solid var(--color-border-1);
    border-radius: 4px;
    transition: color 0.15s, background 0.15s, border-color 0.15s;

    > span {
      overflow: hidden;
      text-overflow: ellipsis;
    }

    :deep(.arco-icon) {
      flex: 0 0 auto;
      color: var(--color-text-3);
      font-size: 12px;
      transition: color 0.15s;
    }

    &:hover {
      color: var(--color-text-1);
      background: var(--color-fill-2);
      border-color: var(--color-border-2);

      :deep(.arco-icon) {
        color: var(--color-text-2);
      }
    }

    &:active {
      transform: translateY(1px);
    }
  }

  /**
   * 渠道备注：按内容宽度显示，不撑满整行
   *
   * flex 0 1 auto = 不主动扩张、空间不足时才收缩（省略）；
   * max-width 兜住超长备注，避免把渠道名挤掉。
   */
  .mid-note {
    flex: 0 1 auto;
    min-width: 0;
    max-width: 46%;
    overflow: hidden;
    color: var(--color-text-3);
    white-space: nowrap;
    text-overflow: ellipsis;
  }



  .mid-timer {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    color: rgb(var(--orange-6));
    font-size: 12px;
    line-height: 18px;
  }

  /* ---------- 第三层：金额 + 操作 ---------- */
  /**
   * 第三层：金额（左）+ 操作（右）
   *
   * 金额不写「佣金/售价」标签 —— ¥符号与颜色已能区分（红=佣金、橙=售价、
   * 绿=免费），加标签会把横向空间挤爆，导致「佣/金」竖排。
   * 全部 nowrap，宁可让卡片稍宽也不让文字换行。
   */
  .card-foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    /* 同一行卡片被拉伸等高时，底栏吸底对齐，空白落在中部而不是底栏下方 */
    margin-top: auto;
    padding: 9px 14px;
    border-top: 1px solid var(--color-border-1);
  }

  /* 卡片变窄时金额与按钮可换行，避免右侧按钮被裁 */
  .foot-money {
    display: flex;
    flex: 1 1 auto;
    align-items: baseline;
    gap: 10px;
    min-width: 0;
    white-space: nowrap;
  }

  /* 月返/秒返 + 金额：同一行组合，类型小字着色，金额保持红色主视觉 */
  .money-commission {
    display: inline-flex;
    align-items: baseline;
    gap: 4px;
    color: rgb(var(--red-6));
    line-height: 20px;
    white-space: nowrap;
  }

  .commission-type {
    font-size: 11px;
    font-weight: 600;
    line-height: 18px;

    &.is-monthly {
      color: rgb(var(--arcoblue-6));
    }

    &.is-seconds {
      color: rgb(var(--magenta-6));
    }
  }

  .commission-amount {
    color: rgb(var(--red-6));
    font-size: 16px;
    font-weight: 700;
  }

  .money-free {
    color: rgb(var(--green-6));
    font-weight: 600;
    font-size: 13px;
    white-space: nowrap;
  }

  /* 操作按钮：统一 26px 高；放不下时整组右对齐换行 */
  .foot-actions {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    gap: 5px;
    margin-left: auto;

    .op-btn {
      flex: 0 0 auto;
    }
  }

  .card-pager {
    display: flex;
    justify-content: flex-end;
    margin-top: 16px;
  }

  /* 图文预览：模板兜底，不生成图片 */
  .display-preview {
    padding-bottom: 20px;
  }

  .preview-switch {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    margin-bottom: 14px;
  }

  .preview-hint {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .preview-actions {
    display: flex;
    gap: 8px;
    margin-left: auto;
  }

  /* 模板生成图片的离屏容器 */
  .material-capture {
    position: fixed;
    top: 0;
    left: -12000px;
    pointer-events: none;
    z-index: -1;
  }

  .material-capture.is-cover {
    width: 1000px;
    height: 1000px;
  }

  .material-capture.is-detail {
    width: 750px;
  }

  .material-capture :deep(.pc-poster),
  .material-capture :deep(.pdt-wrap) {
    border-radius: 0;
  }

  /* html2canvas 对大范围阴影渲染不稳定，生成图片时去掉，避免灰块 */
  .material-capture :deep(*) {
    box-shadow: none !important;
    text-shadow: none !important;
  }

  .preview-stage {
    display: flex;
    justify-content: center;
    padding: 18px;
    border-radius: 10px;
    background: #f3f5f9;
  }

  .preview-cover {
    width: 360px;
    max-width: 100%;
  }

  .preview-detail {
    width: 375px;
    max-width: 100%;
    max-height: 680px;
    overflow-y: auto;
    scrollbar-gutter: stable;
    border-radius: 16px;
    background: #eef1f5;
  }

  .preview-form {
    margin-top: 16px;
  }

  .switch-hint { margin-left: 8px; font-size: 12px; color: var(--color-text-3); }

  /* 套餐规格编辑 */
  .spec-add-btn {
    width: auto;
  }

  .spec-editor-wrap {
    overflow-x: auto;
    margin-bottom: 8px;
    border: 1px solid var(--color-border-2);
    border-radius: 8px;
  }

  .spec-row {
    display: grid;
    grid-template-columns: 150px 1.6fr 1.1fr 110px 100px 54px 62px;
    gap: 8px;
    align-items: center;
    min-width: 820px;
    padding: 8px 10px;
    border-bottom: 1px solid var(--color-border-1);
  }

  .spec-editor-wrap.has-redirect .spec-row {
    min-width: 1080px;
  }

  .spec-row:last-child {
    border-bottom: 0;
  }

  .spec-head-row {
    padding-top: 7px;
    padding-bottom: 7px;
    background: var(--color-fill-1);
    color: var(--color-text-2);
    font-size: 12px;
    font-weight: 500;
  }

  .spec-row :deep(.arco-input-wrapper),
  .spec-row :deep(.arco-input-number) {
    width: 100%;
  }

  /* 固定尺寸控件不能被 Grid 拉伸（否则开关会变成超宽胶囊） */
  .spec-row :deep(.arco-switch) {
    justify-self: center;
    width: 40px;
    min-width: 40px;
  }

  .spec-row :deep(.arco-btn) {
    justify-self: center;
    width: auto;
  }

  .spec-head-row > span:nth-last-child(-n + 2) {
    text-align: center;
  }
</style>
