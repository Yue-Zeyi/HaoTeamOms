<template>
  <div class="container export-page">
    <Breadcrumb :items="['menu.export']" />

    <!-- 概览 KPI -->
    <div class="stat-grid">
      <div class="stat-card">
        <div class="stat-icon ic-blue"><icon-export /></div>
        <div class="stat-info">
          <div class="stat-label">累计导出任务</div>
          <div class="stat-value">{{ stats.tasks }}<span>个</span></div>
          <div class="stat-sub">本月新增 {{ stats.month_tasks }} 个</div>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon ic-green"><icon-file /></div>
        <div class="stat-info">
          <div class="stat-label">已完成任务</div>
          <div class="stat-value">{{ stats.completed }}<span>个</span></div>
          <div class="stat-sub">处理中 {{ stats.running }} · 失败 {{ stats.failed }}</div>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon ic-orange"><icon-list /></div>
        <div class="stat-info">
          <div class="stat-label">累计导出行数</div>
          <div class="stat-value">{{ formatNumber(stats.rows) }}<span>行</span></div>
          <div class="stat-sub">按已完成任务统计</div>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon ic-purple"><icon-cloud-download /></div>
        <div class="stat-info">
          <div class="stat-label">导出文件占用</div>
          <div class="stat-value">{{ formatSize(stats.bytes) }}</div>
          <div class="stat-sub">明细与汇总文件合计</div>
        </div>
      </div>
    </div>

    <a-card class="general-card main-card" :bordered="false">
      <a-tabs v-model:active-key="activeTab" class="export-tabs">
        <template #extra>
          <a-space :size="8">
            <a-tag v-if="meta && !meta.can_pii_full" color="orange">仅支持脱敏导出</a-tag>
            <a-tag v-if="meta && meta.can_order_all === false" color="gray">仅可导出自己推广的订单</a-tag>
          </a-space>
        </template>
        <a-tab-pane key="create" title="新建导出">
          <a-alert v-if="metaError" type="error" class="mb16">
            {{ metaError }}
            <a-button size="mini" type="text" @click="loadMeta">重新加载</a-button>
          </a-alert>

          <a-spin :loading="metaLoading" style="width: 100%">
            <div v-if="meta" class="builder-wrap">
              <!-- 导出范围 -->
              <section class="panel">
                <div class="panel-head">
                  <div class="panel-title">
                    <span class="panel-icon"><icon-clock-circle /></span>
                    <div class="panel-title-text">
                      <b>导出范围</b>
                      <small>选择时间字段、统计周期与归属账号</small>
                    </div>
                  </div>
                </div>

                <div class="time-row">
                  <div class="field-item">
                    <label class="field-label">时间字段</label>
                    <a-select v-model="timeField" placeholder="选择时间字段">
                      <a-option v-for="item in meta.time_fields" :key="item.value" :value="item.value">
                        {{ item.label }}
                      </a-option>
                    </a-select>
                  </div>
                  <div class="field-item">
                    <label class="field-label">时间快捷选择</label>
                    <a-radio-group v-model="preset" type="button" class="preset-group">
                      <a-radio v-for="item in meta.presets" :key="item.value" :value="item.value">
                        {{ item.label }}
                      </a-radio>
                    </a-radio-group>
                  </div>
                  <div class="field-item time-range-col">
                    <label class="field-label">{{ preset === 'custom' ? '自定义日期范围' : '当前时间范围' }}</label>
                    <a-range-picker
                      v-if="preset === 'custom'"
                      v-model="dateRange"
                      value-format="YYYY-MM-DD"
                      :allow-clear="true"
                      style="width: 100%"
                      :placeholder="['开始日期', '结束日期']"
                    />
                    <div v-else class="range-inline">
                      <icon-clock-circle />
                      <span>{{ rangePreview }}</span>
                    </div>
                  </div>
                </div>

                <div class="soft-divider"></div>

                <div class="form-grid five">
                  <div v-if="meta.can_view_admin" class="field-item">
                    <label class="field-label">推广账户 / 员工</label>
                    <a-select
                      v-model="filters.promoUserId"
                      allow-clear
                      filterable
                      placeholder="全部推广账户"
                    >
                      <a-option v-for="o in adminOptions" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div v-if="meta.can_view_sales" class="field-item">
                    <label class="field-label">销售渠道</label>
                    <a-select
                      v-model="filters.promoChannelId"
                      allow-clear
                      filterable
                      placeholder="全部销售渠道"
                    >
                      <a-option v-for="o in salesOptions" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div v-if="meta.can_view_channel && meta.can_view_upstream" class="field-item">
                    <label class="field-label">上游渠道账户</label>
                    <a-select
                      v-model="filters.channelId"
                      allow-clear
                      filterable
                      placeholder="全部上游渠道"
                    >
                      <a-option v-for="o in channelOptions" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div v-if="meta.can_view_admin" class="field-item">
                    <label class="field-label">服务人</label>
                    <a-select
                      v-model="filters.serviceAdminId"
                      allow-clear
                      filterable
                      placeholder="全部服务人"
                    >
                      <a-option v-for="o in adminOptions" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div v-if="meta.can_view_openapi" class="field-item">
                    <label class="field-label">开放 API</label>
                    <a-select
                      v-model="filters.openApiClientId"
                      allow-clear
                      filterable
                      placeholder="全部开放 API"
                    >
                      <a-option v-for="o in (meta.options.openApiClients || [])" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                </div>
              </section>

              <!-- 筛选条件 -->
              <section class="panel">
                <div class="panel-head">
                  <div class="panel-title">
                    <span class="panel-icon"><icon-search /></span>
                    <div class="panel-title-text">
                      <b>筛选条件</b>
                      <small>订单状态、产品渠道与客户信息，条件之间为「且」关系</small>
                    </div>
                  </div>
                  <a-button type="text" size="small" class="collapse-btn" @click="showAdvanced = !showAdvanced">
                    {{ showAdvanced ? '收起高级筛选' : '展开高级筛选' }}
                    <icon-up v-if="showAdvanced" style="margin-left: 4px" />
                    <icon-down v-else style="margin-left: 4px" />
                  </a-button>
                </div>

                <div class="form-grid four">
                  <div class="field-item">
                    <label class="field-label">主状态</label>
                    <a-select v-model="filters.status" allow-clear placeholder="主状态">
                      <a-option v-for="o in meta.options.statuses" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div class="field-item">
                    <label class="field-label">推送状态</label>
                    <a-select v-model="filters.pushStatus" allow-clear placeholder="推送状态">
                      <a-option v-for="o in meta.options.pushStatuses" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div v-if="meta.can_view_finance" class="field-item">
                    <label class="field-label">支付状态</label>
                    <a-select v-model="filters.payStatus" allow-clear placeholder="支付状态">
                      <a-option v-for="o in meta.options.payStatuses" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div v-if="meta.can_view_finance" class="field-item">
                    <label class="field-label">支付口径</label>
                    <a-select v-model="filters.payKind" allow-clear placeholder="支付口径">
                      <a-option v-for="o in meta.options.payKinds" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div v-if="meta.can_view_finance" class="field-item">
                    <label class="field-label">财务状态</label>
                    <a-select v-model="filters.financialStatus" allow-clear placeholder="财务状态">
                      <a-option v-for="o in meta.options.financialStatuses" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div class="field-item">
                    <label class="field-label">发货状态</label>
                    <a-select v-model="filters.shipStatus" allow-clear placeholder="发货状态">
                      <a-option v-for="o in meta.options.shipStatuses" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div class="field-item">
                    <label class="field-label">激活状态</label>
                    <a-select v-model="filters.activeStatus" allow-clear placeholder="激活状态">
                      <a-option v-for="o in meta.options.activeStatuses" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div v-if="meta.can_view_finance" class="field-item">
                    <label class="field-label">充值状态</label>
                    <a-select v-model="filters.chargeStatus" allow-clear placeholder="充值状态">
                      <a-option v-for="o in meta.options.chargeStatuses" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div class="field-item">
                    <label class="field-label">异常原因</label>
                    <a-select v-model="filters.hasReject" allow-clear placeholder="异常原因">
                      <a-option v-for="o in meta.options.hasRejects" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div class="field-item">
                    <label class="field-label">归档状态</label>
                    <a-select v-model="filters.archived" placeholder="归档状态">
                      <a-option v-for="o in meta.options.archived" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div class="field-item">
                    <label class="field-label">客户匹配</label>
                    <a-select v-model="filters.customerMatchStatus" allow-clear placeholder="客户匹配状态">
                      <a-option v-for="o in meta.options.customerMatchStatuses" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                    </a-select>
                  </div>
                  <div class="field-item">
                    <label class="field-label">来源类型</label>
                    <a-select v-model="filters.orderSource" allow-clear placeholder="来源类型">
                      <a-option value="h5">C 端订单</a-option>
                      <a-option value="api">API 订单</a-option>
                    </a-select>
                  </div>
                  <div class="field-item">
                    <label class="field-label">API 订单号</label>
                    <a-input v-model="filters.apiOrderId" allow-clear placeholder="下游订单号或片段" />
                  </div>
                </div>

                <div v-show="showAdvanced" class="advanced-area">
                  <div class="soft-divider"></div>
                  <div class="form-grid four">
                    <div class="field-item">
                      <label class="field-label">产品类型</label>
                      <a-select v-model="filters.productType" allow-clear placeholder="产品类型">
                        <a-option v-for="o in meta.options.productTypes" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                      </a-select>
                    </div>
                    <div class="field-item">
                      <label class="field-label">运营商</label>
                      <a-select v-model="filters.operator" allow-clear placeholder="运营商">
                        <a-option v-for="o in meta.options.operators" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                      </a-select>
                    </div>
                    <div v-if="meta.can_view_product" class="field-item">
                      <label class="field-label">产品</label>
                      <a-select
                        v-model="filters.productId"
                        allow-clear
                        filterable
                        placeholder="全部产品"
                      >
                        <a-option v-for="o in productOptions" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                      </a-select>
                    </div>
                    <div v-if="meta.can_view_finance" class="field-item">
                      <label class="field-label">支付方式</label>
                      <a-select v-model="filters.payMethod" allow-clear placeholder="支付方式">
                        <a-option v-for="o in meta.options.payMethods" :key="o.value" :value="o.value">{{ o.label }}</a-option>
                      </a-select>
                    </div>
                    <div class="field-item">
                      <label class="field-label">订单号</label>
                      <a-input v-model="filters.orderNo" allow-clear placeholder="完整订单号或片段" />
                    </div>
                    <div v-if="meta.can_view_upstream" class="field-item">
                      <label class="field-label">上游单号</label>
                      <a-input v-model="filters.channelOrderNo" allow-clear placeholder="上游单号" />
                    </div>
                    <div class="field-item">
                      <label class="field-label">客户姓名</label>
                      <a-input v-model="filters.receiverName" allow-clear placeholder="客户姓名" />
                    </div>
                    <div class="field-item">
                      <label class="field-label">手机号</label>
                      <a-input v-model="filters.receiverPhone" allow-clear placeholder="完整手机号" />
                    </div>
                    <div class="field-item">
                      <label class="field-label">身份证号</label>
                      <a-input v-model="filters.receiverIdcard" allow-clear placeholder="完整 18 位身份证号" />
                    </div>
                    <div class="field-item">
                      <label class="field-label">选号 / 号码</label>
                      <a-input v-model="filters.selectNumber" allow-clear placeholder="选号号码" />
                    </div>
                    <div class="field-item">
                      <label class="field-label">ICCID</label>
                      <a-input v-model="filters.iccid" allow-clear placeholder="完整 ICCID 或片段" />
                    </div>
                    <div class="field-item">
                      <label class="field-label">物流单号</label>
                      <a-input v-model="filters.expressNo" allow-clear placeholder="物流单号" />
                    </div>
                    <div class="field-item">
                      <label class="field-label">收货地址关键词</label>
                      <a-input v-model="filters.addressKeyword" allow-clear placeholder="省 / 市 / 区 / 详址" />
                    </div>
                    <div v-if="meta.can_view_upstream" class="field-item">
                      <label class="field-label">上游产品编码</label>
                      <a-input v-model="filters.channelProductCode" allow-clear placeholder="上游产品编码" />
                    </div>
                    <div v-if="meta.can_view_upstream" class="field-item">
                      <label class="field-label">渠道备注</label>
                      <a-input v-model="filters.channelNote" allow-clear placeholder="渠道备注关键词" />
                    </div>
                    <div class="field-item">
                      <label class="field-label">来源标识</label>
                      <a-input v-model="filters.source" allow-clear placeholder="来源标识" />
                    </div>
                    <div v-if="meta.can_view_finance" class="field-item">
                      <label class="field-label">支付平台交易号</label>
                      <a-input v-model="filters.payTxnId" allow-clear placeholder="交易号" />
                    </div>
                    <div class="field-item">
                      <label class="field-label">内部备注关键词</label>
                      <a-input v-model="filters.noteKeyword" allow-clear placeholder="内部备注" />
                    </div>
                    <div class="field-item">
                      <label class="field-label">下单 IP</label>
                      <a-input v-model="filters.createIp" allow-clear placeholder="下单 IP" />
                    </div>
                  </div>
                </div>
              </section>

              <!-- 导出字段 -->
              <section class="panel fields-panel">
                <div class="panel-head">
                  <div class="panel-title">
                    <span class="panel-icon"><icon-list /></span>
                    <div class="panel-title-text">
                      <b>导出字段</b>
                      <small>已选 {{ columns.length }} / {{ meta.columns.length }} 列，可按业务需要自由增减</small>
                    </div>
                  </div>
                  <a-space :size="4">
                    <a-button size="small" type="text" @click="selectAllColumns">全选</a-button>
                    <a-button size="small" type="text" @click="clearColumns">清空</a-button>
                    <a-button size="small" type="text" @click="resetColumns">恢复默认</a-button>
                  </a-space>
                </div>

                <div class="column-groups-grid">
                  <div v-for="group in columnGroups" :key="group.name" class="column-group">
                    <div class="column-group-head">
                      <a-checkbox
                        :model-value="isGroupChecked(group.columns)"
                        :indeterminate="isGroupIndeterminate(group.columns)"
                        @change="(v) => toggleGroup(group.columns, !!v)"
                      >
                        <span class="column-group-name">{{ group.name }}</span>
                      </a-checkbox>
                      <span class="column-group-count">{{ selectedInGroup(group.columns) }} / {{ group.columns.length }}</span>
                    </div>
                    <div class="column-list">
                      <a-checkbox
                        v-for="col in group.columns"
                        :key="col.key"
                        :model-value="columns.includes(col.key)"
                        @change="(v) => toggleColumn(col.key, !!v)"
                      >
                        {{ col.label }}
                      </a-checkbox>
                    </div>
                  </div>
                </div>
              </section>

              <!-- 导出设置（底部） -->
              <section class="panel setting-panel">
                <div class="panel-head">
                  <div class="panel-title">
                    <span class="panel-icon"><icon-settings /></span>
                    <div class="panel-title-text">
                      <b>导出设置</b>
                      <small>设置导出格式、汇总方式与敏感信息处理</small>
                    </div>
                  </div>
                  <a-tag color="arcoblue">{{ format.toUpperCase() }}</a-tag>
                </div>

                <div class="setting-grid">
                  <div class="setting-col">
                    <div class="setting-block">
                      <label class="field-label">导出格式</label>
                      <a-radio-group v-model="format" type="button" class="format-group">
                        <a-radio v-for="item in meta.formats" :key="item.value" :value="item.value">
                          {{ item.label }}
                        </a-radio>
                      </a-radio-group>
                      <div class="side-hint">
                        {{ format === 'xlsx'
                          ? 'Excel 工作簿；汇总写入同一文件的「汇总」Sheet'
                          : '通用 CSV 文本；汇总会额外生成独立文件' }}
                      </div>
                    </div>
                    <div class="setting-block" style="margin-bottom: 0">
                      <label class="field-label">汇总维度</label>
                      <a-select v-model="summaryDim">
                        <a-option v-for="item in meta.summary_dims" :key="item.value" :value="item.value">
                          {{ item.label }}
                        </a-option>
                      </a-select>
                    </div>
                  </div>

                  <div class="setting-col">
                    <div class="switch-row">
                      <div>
                        <div class="switch-title">导出明文客户信息</div>
                        <div class="side-hint" style="margin-top: 2px">
                          姓名 / 手机号 / 详细地址明文输出
                        </div>
                      </div>
                      <a-switch
                        :model-value="plainExport && meta.can_pii_full"
                        :disabled="!meta.can_pii_full"
                        @change="onPlainChange"
                      />
                    </div>
                    <div v-if="!meta.can_pii_full" class="perm-note">
                      <icon-lock />
                      当前账号仅支持脱敏导出，如需明文请联系管理员开通「导出明文客户信息」权限
                    </div>
                    <div v-else class="perm-note perm-note-ok">
                      <icon-info-circle />
                      身份证明文还需具备「查看身份证明文」权限
                      <a-tag v-if="meta.can_reveal_idcard" size="small" color="green">已具备</a-tag>
                      <a-tag v-else size="small" color="orange">身份证仍脱敏</a-tag>
                    </div>
                    <div class="mask-grid">
                      <div><span>姓名</span><code>张*</code></div>
                      <div><span>手机号</span><code>138****0003</code></div>
                      <div><span>身份证</span><code>1101**********0011</code></div>
                      <div><span>详址</span><code>保留省市区</code></div>
                    </div>
                  </div>

                  <div class="setting-col">
                    <div class="summary-box">
                      <div class="summary-head">导出预览</div>
                      <div class="preview-grid">
                        <div class="preview-cell">
                          <span>时间字段</span><b>{{ timeFieldLabel }} · {{ presetLabel }}</b>
                        </div>
                        <div class="preview-cell">
                          <span>时间范围</span><b>{{ rangePreview }}</b>
                        </div>
                        <div class="preview-cell">
                          <span>筛选条件</span><b>{{ activeFilterCount }} 项</b>
                        </div>
                        <div class="preview-cell">
                          <span>导出字段</span><b>{{ columns.length }} 列</b>
                        </div>
                        <div class="preview-cell">
                          <span>汇总方式</span><b>{{ summaryDimLabel }}</b>
                        </div>
                        <div class="preview-cell">
                          <span>敏感信息</span>
                          <b :class="{ 'is-plain': plainExport && meta.can_pii_full }">
                            {{ plainExport && meta.can_pii_full ? '明文导出' : '脱敏导出' }}
                          </b>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>

                <div class="setting-footer">
                  <div class="setting-footer-left">
                    <div class="column-footer-info">
                      <span>已选 <b>{{ columns.length }}</b> 列</span>
                      <span>{{ activeFilterCount }} 项筛选</span>
                      <span>{{ format.toUpperCase() }}</span>
                      <span :class="{ 'is-plain': plainExport && meta.can_pii_full }">
                        {{ plainExport && meta.can_pii_full ? '明文导出' : '脱敏导出' }}
                      </span>
                    </div>
                    <div class="footer-note">
                      <icon-info-circle />
                      全部导出均在后台异步生成，不会自动下载；提交后请到「导出记录」下载文件。
                    </div>
                  </div>
                  <div class="setting-footer-actions">
                    <a-button
                      v-if="perm.has('export.create')"
                      type="primary"
                      size="large"
                      :loading="creating"
                      :disabled="!columns.length"
                      @click="submitCreate"
                    >
                      <template #icon><icon-download /></template>
                      开始导出
                    </a-button>
                    <a-alert v-else type="warning">当前账号没有创建导出任务的权限</a-alert>
                  </div>
                </div>
              </section>
            </div>
          </a-spin>
        </a-tab-pane>

        <a-tab-pane key="history" title="导出记录">
          <QueryFilter
            :model="historyQuery"
            :items="historyItems"
            @search="() => loadHistory(1)"
            @reset="resetHistoryQuery"
          />
          <a-divider style="margin: 4px 0 12px 0" />
          <a-row class="history-toolbar" align="center">
            <a-col :span="16">
              <span class="history-title">我的导出记录</span>
              <span class="history-sub">历史记录永久保留，仅本人可见并可下载</span>
            </a-col>
            <a-col :span="8" class="toolbar-right">
              <a-tooltip content="刷新">
                <div class="action-icon" @click="loadHistory(historyPage)"><icon-refresh :size="18" /></div>
              </a-tooltip>
            </a-col>
          </a-row>

          <a-table
            :data="historyList"
            :loading="historyLoading"
            :pagination="historyPagination"
            row-key="id"
            :bordered="false"
            :scroll="{ x: 1100 }"
            @page-change="(page: number) => loadHistory(page)"
          >
            <template #empty>
              <div class="history-empty">
                <div class="empty-icon"><icon-file /></div>
                <div class="empty-title">还没有导出记录</div>
                <div class="empty-sub">创建导出任务后，生成的明细和汇总文件会保存在这里</div>
                <a-button v-if="perm.has('export.create')" type="primary" @click="switchTab('create')">
                  新建导出
                </a-button>
              </div>
            </template>
            <template #columns>
              <a-table-column title="创建时间" :width="170">
                <template #cell="{ record }">
                  <span class="cell-main cell-nowrap">{{ record.created_at }}</span>
                </template>
              </a-table-column>
              <a-table-column title="导出内容" :width="200">
                <template #cell="{ record }">
                  <div class="cell-main">
                    {{ record.object_label }} · {{ record.time_field_label }}
                    <span class="fmt-badge">{{ (record.format || 'csv').toUpperCase() }}</span>
                  </div>
                  <div class="cell-sub">{{ record.range_text }}</div>
                </template>
              </a-table-column>
              <a-table-column title="筛选条件" :width="90" align="center">
                <template #cell="{ record }">
                  <span class="cell-main">{{ filterCount(record) }} 项</span>
                  <div v-if="record.summary_dim !== 'none'" class="cell-sub">{{ record.summary_dim_label }}</div>
                </template>
              </a-table-column>
              <a-table-column title="字段" :width="70" align="center">
                <template #cell="{ record }">
                  <span class="cell-main">{{ record.columns_count }}</span>
                </template>
              </a-table-column>
              <a-table-column title="脱敏" :width="80" align="center">
                <template #cell="{ record }">
                  <a-tag v-if="record.masked === 1" size="small" color="arcoblue">脱敏</a-tag>
                  <a-tag v-else size="small" color="red">明文</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="状态" :width="100" align="center">
                <template #cell="{ record }">
                  <a-tooltip v-if="record.status === 3" :content="record.error_msg || '导出失败'">
                    <a-tag size="small" color="red">失败</a-tag>
                  </a-tooltip>
                  <a-tag v-else size="small" :color="statusColor(record.status)">
                    {{ record.status_text }}
                  </a-tag>
                </template>
              </a-table-column>
              <a-table-column title="行数" :width="80" align="right">
                <template #cell="{ record }">
                  <span class="cell-mono">{{ formatNumber(record.total_rows) }}</span>
                </template>
              </a-table-column>
              <a-table-column title="大小" :width="90" align="right">
                <template #cell="{ record }">
                  <span class="cell-sub">{{ formatSize(record.file_size) }}</span>
                </template>
              </a-table-column>
              <a-table-column title="操作" :width="230" fixed="right" align="center">
                <template #cell="{ record }">
                  <a-space :size="4">
                    <a-button
                      v-if="record.status === 2"
                      size="small"
                      type="text"
                      :loading="downloadingKey === `${record.id}:detail`"
                      @click="downloadTask(record, 'detail')"
                    >
                      下载明细
                    </a-button>
                    <a-button
                      v-if="record.status === 2 && record.has_summary"
                      size="small"
                      type="text"
                      :loading="downloadingKey === `${record.id}:summary`"
                      @click="downloadTask(record, 'summary')"
                    >
                      下载汇总
                    </a-button>
                    <a-button
                      v-if="record.status === 3 && perm.has('export.create')"
                      size="small"
                      type="text"
                      @click="retryTask(record)"
                    >
                      重试
                    </a-button>
                    <a-button
                      v-if="record.status !== 1 && perm.has('export.create')"
                      size="small"
                      type="text"
                      status="danger"
                      @click="confirmDelete(record)"
                    >
                      删除
                    </a-button>
                    <span v-if="record.status === 1" class="cell-sub">生成中…</span>
                  </a-space>
                </template>
              </a-table-column>
            </template>
          </a-table>
        </a-tab-pane>
      </a-tabs>
    </a-card>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import usePermission from '@/hooks/permission';
  import { getToken } from '@/utils/auth';
  import {
    createExportTask,
    deleteExportTask,
    getExportMeta,
    getExportTaskDetail,
    getExportTasks,
    retryExportTask,
    ExportColumn,
    ExportMeta,
    ExportOption,
    ExportStats,
    ExportTask,
  } from '@/api/export';
  import { getAdminList, getSalesAll } from '@/api/admin';
  import { getChannels, getProductList } from '@/api/channel';

  const perm = usePermission();

  const activeTab = ref('create');
  const meta = ref<ExportMeta | null>(null);
  const metaLoading = ref(false);
  const metaError = ref('');

  const stats = ref<ExportStats>({
    tasks: 0,
    completed: 0,
    running: 0,
    failed: 0,
    rows: 0,
    bytes: 0,
    month_tasks: 0,
  });

  const timeField = ref('created_at');
  const preset = ref('month');
  const dateRange = ref<string[]>([]);
  const columns = ref<string[]>([]);
  const summaryDim = ref('none');
  const format = ref('xlsx');
  const plainExport = ref(false);
  const creating = ref(false);
  const showAdvanced = ref(false);

  const defaultFilters = {
    promoUserId: undefined as number | undefined,
    promoChannelId: undefined as number | undefined,
    channelId: undefined as number | undefined,
    serviceAdminId: undefined as number | undefined,
    openApiClientId: undefined as number | undefined,
    archived: '0' as string | undefined,
    orderSource: undefined as string | undefined,
    apiOrderId: '',
    status: undefined as number | undefined,
    pushStatus: undefined as number | undefined,
    payStatus: undefined as number | undefined,
    payKind: undefined as string | undefined,
    payMethod: undefined as string | undefined,
    financialStatus: undefined as number | undefined,
    shipStatus: undefined as number | undefined,
    activeStatus: undefined as number | undefined,
    chargeStatus: undefined as number | undefined,
    hasReject: undefined as string | undefined,
    customerMatchStatus: undefined as string | undefined,
    productType: undefined as string | undefined,
    operator: undefined as string | undefined,
    productId: undefined as number | undefined,
    channelProductCode: '',
    channelNote: '',
    orderNo: '',
    channelOrderNo: '',
    receiverName: '',
    receiverPhone: '',
    receiverIdcard: '',
    selectNumber: '',
    iccid: '',
    expressNo: '',
    addressKeyword: '',
    source: '',
    payTxnId: '',
    noteKeyword: '',
    createIp: '',
  };
  const filters = reactive({ ...defaultFilters });

  const adminOptions = ref<ExportOption[]>([]);
  const salesOptions = ref<ExportOption[]>([]);
  const channelOptions = ref<ExportOption[]>([]);
  const productOptions = ref<ExportOption[]>([]);
  const optionsLoaded = ref(false);

  const columnGroups = computed(() => {
    const map = new Map<string, ExportColumn[]>();
    (meta.value?.columns ?? []).forEach((col) => {
      if (!map.has(col.group)) map.set(col.group, []);
      map.get(col.group)!.push(col);
    });
    return Array.from(map.entries()).map(([name, cols]) => ({ name, columns: cols }));
  });

  const timeFieldLabel = computed(() =>
    meta.value?.time_fields.find((x) => x.value === timeField.value)?.label ?? timeField.value
  );
  const presetLabel = computed(() =>
    meta.value?.presets.find((x) => x.value === preset.value)?.label ?? preset.value
  );
  const summaryDimLabel = computed(() =>
    meta.value?.summary_dims.find((x) => x.value === summaryDim.value)?.label ?? summaryDim.value
  );

  const pad2 = (n: number) => String(n).padStart(2, '0');
  const fmtDate = (d: Date) => `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;

  const calcPresetRange = (p: string): [string, string] | null => {
    if (p === 'custom') return null;
    const now = new Date();
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    if (p === 'today') {
      return [fmtDate(today), fmtDate(today)];
    }
    if (p === 'yesterday') {
      const y = new Date(today);
      y.setDate(today.getDate() - 1);
      return [fmtDate(y), fmtDate(y)];
    }
    if (p === 'week') {
      const offset = today.getDay() === 0 ? 6 : today.getDay() - 1;
      const start = new Date(today);
      start.setDate(today.getDate() - offset);
      const end = new Date(start);
      end.setDate(start.getDate() + 6);
      return [fmtDate(start), fmtDate(end)];
    }
    if (p === 'month') {
      const start = new Date(today.getFullYear(), today.getMonth(), 1);
      const end = new Date(today.getFullYear(), today.getMonth() + 1, 0);
      return [fmtDate(start), fmtDate(end)];
    }
    if (p === 'last_month') {
      const start = new Date(today.getFullYear(), today.getMonth() - 1, 1);
      const end = new Date(today.getFullYear(), today.getMonth(), 0);
      return [fmtDate(start), fmtDate(end)];
    }
    if (p === 'prev_last_month') {
      const start = new Date(today.getFullYear(), today.getMonth() - 2, 1);
      const end = new Date(today.getFullYear(), today.getMonth() - 1, 0);
      return [fmtDate(start), fmtDate(end)];
    }
    if (p === 'last30') {
      const start = new Date(today);
      start.setDate(today.getDate() - 29);
      return [fmtDate(start), fmtDate(today)];
    }
    return null;
  };

  const rangePreview = computed(() => {
    if (preset.value === 'custom') {
      if (dateRange.value?.length === 2) return `${dateRange.value[0]} ~ ${dateRange.value[1]}`;
      return '请选择日期范围';
    }
    const r = calcPresetRange(preset.value);
    return r ? `${r[0]} ~ ${r[1]}` : '—';
  });

  const buildFilterPayload = (): Record<string, any> => {
    const out: Record<string, any> = {};
    Object.keys(filters).forEach((key) => {
      const raw = (filters as any)[key];
      if (raw === undefined || raw === null) return;
      if (typeof raw === 'string') {
        const v = raw.trim();
        if (v === '') return;
        out[key] = v;
      } else {
        out[key] = raw;
      }
    });
    return out;
  };

  const meaningfulFilterPayload = () => {
    const p = buildFilterPayload();
    if (p.archived === '0') delete p.archived;
    return p;
  };

  const activeFilterCount = computed(() => Object.keys(meaningfulFilterPayload()).length);

  const loadMeta = async () => {
    metaLoading.value = true;
    metaError.value = '';
    try {
      const res = await getExportMeta();
      meta.value = res.data;
      if (!columns.value.length) {
        columns.value = [...(res.data.default_columns ?? [])];
      }
      if (!res.data.can_pii_full) {
        plainExport.value = false;
      }
    } catch (e: any) {
      metaError.value = e?.message || '加载导出配置失败';
    } finally {
      metaLoading.value = false;
    }
  };

  const loadOptions = async () => {
    if (!meta.value || optionsLoaded.value) return;
    optionsLoaded.value = true;
    const jobs: Promise<void>[] = [];

    if (meta.value.can_view_admin) {
      jobs.push((async () => {
        const all: any[] = [];
        try {
          for (let page = 1; page <= 10; page += 1) {
            const res = await getAdminList({ page, pageSize: 100 });
            const list = res.data?.list ?? [];
            all.push(...list);
            if (all.length >= Number(res.data?.total ?? 0) || list.length < 100) break;
          }
          adminOptions.value = all.map((a: any) => ({
            value: a.id,
            label: a.name ? `${a.name}（${a.username}）` : a.username,
          }));
        } catch {
          /* 忽略选项加载失败 */
        }
      })());
    }

    if (meta.value.can_view_sales) {
      jobs.push((async () => {
        try {
          const res = await getSalesAll();
          salesOptions.value = (res.data?.list ?? []).map((s: any) => ({
            value: s.id,
            label: s.label || s.name,
          }));
        } catch {
          /* 忽略 */
        }
      })());
    }

    if (meta.value.can_view_channel) {
      jobs.push((async () => {
        try {
          const res = await getChannels();
          channelOptions.value = (res.data?.list ?? []).map((c: any) => ({
            value: c.id,
            label: c.name,
          }));
        } catch {
          /* 忽略 */
        }
      })());
    }

    if (meta.value.can_view_product) {
      jobs.push((async () => {
        const all: any[] = [];
        try {
          for (let page = 1; page <= 100; page += 1) {
            // 后端 Product::list 单页上限 50：按实际返回条数判断是否还有下一页
            const res = await getProductList({ page, pageSize: 50 });
            const list = res.data?.list ?? [];
            all.push(...list);
            if (all.length >= Number(res.data?.total ?? 0) || list.length < 50) break;
          }
          productOptions.value = all.map((p: any) => ({
            value: p.id,
            label: `${p.title} #${p.id}`,
          }));
        } catch {
          /* 忽略 */
        }
      })());
    }

    await Promise.all(jobs);
  };

  const switchTab = (key: string) => {
    activeTab.value = key;
    if (key === 'history') {
      loadHistory(historyPage.value, true);
    }
  };

  const selectedInGroup = (cols: ExportColumn[]) => cols.filter((c) => columns.value.includes(c.key)).length;
  const isGroupChecked = (cols: ExportColumn[]) =>
    cols.length > 0 && cols.every((c) => columns.value.includes(c.key));
  const isGroupIndeterminate = (cols: ExportColumn[]) => {
    const n = selectedInGroup(cols);
    return n > 0 && n < cols.length;
  };
  const toggleGroup = (cols: ExportColumn[], checked: boolean) => {
    const keys = cols.map((c) => c.key);
    if (checked) {
      columns.value = Array.from(new Set([...columns.value, ...keys]));
    } else {
      columns.value = columns.value.filter((k) => !keys.includes(k));
    }
  };
  const toggleColumn = (key: string, checked: boolean) => {
    if (checked) {
      if (!columns.value.includes(key)) columns.value = [...columns.value, key];
    } else {
      columns.value = columns.value.filter((k) => k !== key);
    }
  };
  const selectAllColumns = () => {
    columns.value = (meta.value?.columns ?? []).map((c) => c.key);
  };
  const clearColumns = () => {
    columns.value = [];
  };
  const resetColumns = () => {
    columns.value = [...(meta.value?.default_columns ?? [])];
  };
  const onPlainChange = (v: any) => {
    plainExport.value = !!v;
  };

  const submitCreate = async () => {
    if (!meta.value) return;
    if (!columns.value.length) {
      Message.warning('请至少选择一列导出字段');
      return;
    }
    if (preset.value === 'custom' && dateRange.value?.length !== 2) {
      Message.warning('请选择自定义日期范围');
      return;
    }
    const payload: Record<string, any> = {
      filters: buildFilterPayload(),
      time_field: timeField.value,
      preset: preset.value,
      columns: [...columns.value],
      summary_dim: summaryDim.value,
      masked: meta.value.can_pii_full && plainExport.value ? 0 : 1,
      format: format.value,
    };
    if (preset.value === 'custom') {
      payload.start_at = dateRange.value[0];
      payload.end_at = dateRange.value[1];
    }
    creating.value = true;
    try {
      const res = await createExportTask(payload as any);
      const task = res.data;
      if (task?.id) {
        trackedIds.add(task.id);
        historyQuery.status = undefined;
        activeTab.value = 'history';
        await loadHistory(1);
        Message.success('导出任务已提交，正在后台生成，完成后请在「导出记录」下载');
        ensurePolling();
      }
    } catch {
      /* interceptor 已提示 */
    } finally {
      creating.value = false;
    }
  };

  // ---------- 导出记录 ----------
  const historyQuery = reactive({
    status: undefined as number | undefined,
  });
  const historyStatusOptions = [
    { label: '排队中', value: 0 },
    { label: '处理中', value: 1 },
    { label: '已完成', value: 2 },
    { label: '失败', value: 3 },
  ];
  const historyItems = computed(() => [
    {
      field: 'status',
      label: '任务状态',
      type: 'select' as const,
      options: historyStatusOptions,
    },
  ]);
  const historyList = ref<ExportTask[]>([]);
  const historyTotal = ref(0);
  const historyPage = ref(1);
  const historyLoading = ref(false);
  const downloadingKey = ref('');
  const historyPagination = computed(() => ({
    current: historyPage.value,
    pageSize: 20,
    total: historyTotal.value,
    showTotal: true,
    showPageSize: false,
  }));

  const statusSnapshot = new Map<number, number>();
  const trackedIds = new Set<number>();

  const resetHistoryQuery = () => {
    historyQuery.status = undefined;
    loadHistory(1);
  };

  const loadHistory = async (page = 1, silent = false) => {
    historyPage.value = page;
    if (!silent) historyLoading.value = true;
    try {
      const params: Record<string, any> = { page, pageSize: 20 };
      if (historyQuery.status !== undefined && historyQuery.status !== null) {
        params.status = historyQuery.status;
      }
      const res = await getExportTasks(params as any);
      const list = res.data?.list ?? [];
      historyList.value = list;
      historyTotal.value = Number(res.data?.total ?? 0);
      if (res.data?.stats) {
        stats.value = res.data.stats;
      }

      const handleTrackedStatus = (t: ExportTask) => {
        if (t.status === 2) {
          trackedIds.delete(t.id);
          Message.success(`导出任务已完成（${formatNumber(t.total_rows)} 行），请到「导出记录」下载`);
        } else if (t.status === 3) {
          trackedIds.delete(t.id);
          Message.error(`导出失败：${t.error_msg || '未知错误'}`);
        }
      };
      const seenIds = new Set<number>();
      for (const t of list) {
        seenIds.add(t.id);
        const prev = statusSnapshot.get(t.id);
        statusSnapshot.set(t.id, t.status);
        if (trackedIds.has(t.id)) {
          handleTrackedStatus(t);
        } else if (t.status === 3 && prev !== undefined && prev !== 3) {
          Message.error(`导出失败：${t.error_msg || '未知错误'}`);
        }
      }
      // 跟踪中的任务可能不在当前分页（用户翻页/切换筛选），按 ID 单独查询状态
      const trackedMissing = [...trackedIds].filter((id) => !seenIds.has(id));
      if (trackedMissing.length) {
        await Promise.allSettled(trackedMissing.map(async (id) => {
          try {
            const res = await getExportTaskDetail(id);
            if (res.data) handleTrackedStatus(res.data);
          } catch (e: any) {
            // 任务已被删除或不属于当前账号，移出跟踪避免无限轮询
            if (e?.code === 404 || e?.code === 403) trackedIds.delete(id);
          }
        }));
      }
      ensurePolling();
    } catch {
      if (!silent) historyList.value = [];
    } finally {
      if (!silent) historyLoading.value = false;
    }
  };

  let pollTimer: any = null;
  const hasPending = () =>
    historyList.value.some((t) => t.status === 0 || t.status === 1) || trackedIds.size > 0;

  const stopPolling = () => {
    if (pollTimer) {
      clearInterval(pollTimer);
      pollTimer = null;
    }
  };

  const ensurePolling = () => {
    if (hasPending()) {
      if (!pollTimer) {
        pollTimer = setInterval(() => {
          if (!hasPending()) {
            stopPolling();
            return;
          }
          loadHistory(historyPage.value, true);
        }, 2500);
      }
    } else {
      stopPolling();
    }
  };

  const downloadTask = async (task: ExportTask, type: 'detail' | 'summary' = 'detail') => {
    const key = `${task.id}:${type}`;
    if (downloadingKey.value === key) return;
    downloadingKey.value = key;
    try {
      const resp = await fetch(`/admin/export/download?id=${task.id}&type=${type}`, {
        headers: { Authorization: `Bearer ${getToken()}` },
      });
      const ct = resp.headers.get('content-type') || '';
      if (ct.includes('application/json')) {
        const json = await resp.json().catch(() => null);
        throw new Error(json?.msg || '下载失败');
      }
      if (!resp.ok) throw new Error('下载失败');
      const blob = await resp.blob();
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = type === 'summary'
        ? (task.summary_file_name || `orders_summary_${task.id}.csv`)
        : (task.file_name || `orders_${task.id}.csv`);
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
    } catch (e: any) {
      Message.error(e?.message || '下载失败');
    } finally {
      downloadingKey.value = '';
    }
  };

  const retryTask = async (task: ExportTask) => {
    try {
      await retryExportTask(task.id);
      trackedIds.add(task.id);
      Message.success('已重新排队');
      await loadHistory(historyPage.value);
      ensurePolling();
    } catch {
      /* interceptor 已提示 */
    }
  };

  const confirmDelete = (task: ExportTask) => {
    Modal.confirm({
      title: '删除导出记录',
      content: '删除后对应的导出文件也会一并删除，且无法恢复。确认删除？',
      okText: '确认删除',
      cancelText: '取消',
      onOk: async () => {
        try {
          await deleteExportTask(task.id);
          statusSnapshot.delete(task.id);
          trackedIds.delete(task.id);
          Message.success('已删除');
          await loadHistory(historyPage.value);
        } catch {
          /* interceptor 已提示 */
        }
      },
    });
  };

  const statusColor = (s: number) =>
    ({ 0: 'gray', 1: 'arcoblue', 2: 'green', 3: 'red' } as Record<number, string>)[s] ?? 'gray';

  const filterCount = (task: ExportTask) => {
    const fs = task.filters || {};
    const keys = Object.keys(fs).filter((k) => !(k === 'archived' && fs[k] === '0'));
    return keys.length;
  };

  const formatNumber = (n: number) => {
    const v = Number(n || 0);
    return v.toLocaleString('zh-CN');
  };

  const formatSize = (bytes: number) => {
    const n = Number(bytes || 0);
    if (n <= 0) return '0 B';
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
    if (n < 1024 * 1024 * 1024) return `${(n / 1024 / 1024).toFixed(2)} MB`;
    return `${(n / 1024 / 1024 / 1024).toFixed(2)} GB`;
  };

  onMounted(async () => {
    await loadMeta();
    if (meta.value) {
      await Promise.all([loadOptions(), loadHistory(1, true)]);
      ensurePolling();
    }
  });

  onBeforeUnmount(() => {
    stopPolling();
  });
</script>

<style scoped lang="less">
  .container {
    padding: 0 20px 20px 20px;
  }

  /* ---------- KPI 概览 ---------- */
  .stat-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 16px;
  }

  .stat-card {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
    padding: 14px 16px;
    background: #fff;
    border: 1px solid var(--color-border-1);
    border-radius: 10px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  }

  .stat-icon {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    width: 44px;
    height: 44px;
    font-size: 20px;
    border-radius: 12px;
  }

  .stat-icon.ic-blue {
    color: #3b6ff6;
    background: rgba(59, 111, 246, 0.1);
  }

  .stat-icon.ic-green {
    color: #16a34a;
    background: rgba(22, 163, 74, 0.1);
  }

  .stat-icon.ic-orange {
    color: #ea8a1a;
    background: rgba(234, 138, 26, 0.1);
  }

  .stat-icon.ic-purple {
    color: #7c5cf0;
    background: rgba(124, 92, 240, 0.1);
  }

  .stat-info {
    min-width: 0;
  }

  .stat-label {
    font-size: 12px;
    line-height: 17px;
    color: var(--color-text-3);
  }

  .stat-value {
    margin-top: 1px;
    font-size: 22px;
    font-weight: 600;
    line-height: 28px;
    color: var(--color-text-1);
    letter-spacing: -0.2px;
  }

  .stat-value span {
    margin-left: 4px;
    font-size: 12px;
    font-weight: 400;
    color: var(--color-text-3);
    letter-spacing: 0;
  }

  .stat-sub {
    margin-top: 1px;
    overflow: hidden;
    font-size: 12px;
    line-height: 17px;
    color: var(--color-text-3);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  /* ---------- 主卡片与 Tab ---------- */
  /* 卡片内边距沿用全局 20px；Tabs 自带 16px 内容上边距，不再额外叠加 nav 下边距 */
  .export-tabs :deep(.arco-tabs-nav-type-line.arco-tabs-nav-horizontal > .arco-tabs-tab:first-of-type),
  .export-tabs :deep(.arco-tabs-nav-tab-list > .arco-tabs-tab:first-of-type) {
    margin-left: 0;
  }

  /* ---------- 布局 ---------- */
  .panel {
    padding: 16px;
    margin-bottom: 16px;
    background: #fff;
    border: 1px solid var(--color-border-1);
    border-radius: 10px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  }

  .setting-panel {
    margin-bottom: 0;
  }

  .panel-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;
  }

  .panel-title {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
  }

  .panel-icon {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    width: 32px;
    height: 32px;
    font-size: 16px;
    color: rgb(var(--arcoblue-6));
    background: rgba(var(--arcoblue-6), 0.09);
    border-radius: 8px;
  }

  .panel-title-text {
    min-width: 0;
  }

  .panel-title-text b {
    display: block;
    font-size: 14px;
    font-weight: 600;
    line-height: 20px;
    color: var(--color-text-1);
  }

  .panel-title-text small {
    display: block;
    margin-top: 1px;
    font-size: 12px;
    line-height: 17px;
    color: var(--color-text-3);
  }

  .collapse-btn {
    flex: 0 0 auto;
    color: rgb(var(--arcoblue-6));
  }

  /* ---------- 表单 ---------- */
  .time-row {
    display: grid;
    grid-template-columns: 200px auto minmax(240px, 1fr);
    gap: 12px 14px;
    align-items: start;
  }

  .form-grid {
    display: grid;
    gap: 12px 14px;
  }

  .form-grid.four {
    grid-template-columns: repeat(4, minmax(0, 1fr));
  }

  .form-grid.five {
    grid-template-columns: repeat(5, minmax(0, 1fr));
  }

  .field-item {
    display: flex;
    flex-direction: column;
    min-width: 0;
  }

  .field-label {
    margin-bottom: 5px;
    font-size: 12px;
    line-height: 18px;
    color: var(--color-text-3);
  }

  .preset-group {
    display: flex;
    flex-wrap: wrap;
  }

  .range-inline {
    display: flex;
    align-items: center;
    gap: 6px;
    height: 32px;
    padding: 0 12px;
    overflow: hidden;
    font-size: 13px;
    color: var(--color-text-2);
    white-space: nowrap;
    text-overflow: ellipsis;
    background: var(--color-fill-2);
    border-radius: 6px;
  }

  .soft-divider {
    height: 1px;
    margin: 14px 0;
    background: var(--color-border-1);
  }

  .advanced-area {
    margin-top: 2px;
  }

  /* ---------- 导出设置 ---------- */
  .setting-grid {
    display: grid;
    grid-template-columns: 1.05fr 1.15fr 1fr;
    gap: 18px;
    align-items: stretch;
  }

  .setting-col {
    display: flex;
    flex-direction: column;
    min-width: 0;
  }

  .setting-col + .setting-col {
    padding-left: 18px;
    border-left: 1px solid var(--color-border-1);
  }

  .setting-block {
    margin-bottom: 14px;
  }

  .format-group {
    display: flex;
    width: 100%;
  }

  .format-group :deep(.arco-radio-group-button) {
    display: flex;
    width: 100%;
  }

  .format-group :deep(.arco-radio-button) {
    flex: 1;
    text-align: center;
  }

  .switch-row {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
  }

  .switch-title {
    font-size: 13px;
    font-weight: 500;
    line-height: 20px;
    color: var(--color-text-1);
  }

  .side-hint {
    margin-top: 5px;
    font-size: 12px;
    line-height: 18px;
    color: var(--color-text-3);
  }

  .perm-note {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px;
    padding: 7px 9px;
    margin-top: 8px;
    font-size: 12px;
    line-height: 17px;
    color: rgb(var(--orange-6));
    background: rgba(var(--orange-6), 0.07);
    border-radius: 6px;
  }

  .perm-note-ok {
    color: var(--color-text-3);
    background: var(--color-fill-1);
  }

  .mask-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 6px 10px;
    padding: 8px 10px;
    margin-top: 10px;
    font-size: 12px;
    background: var(--color-fill-1);
    border-radius: 6px;
  }

  .mask-grid > div {
    display: flex;
    flex-direction: column;
    gap: 1px;
    min-width: 0;
  }

  .mask-grid span {
    color: var(--color-text-3);
  }

  .mask-grid code {
    overflow: hidden;
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 11px;
    color: var(--color-text-1);
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .summary-box {
    flex: 1;
    box-sizing: border-box;
    padding: 12px;
    background: linear-gradient(180deg, #f6f9ff, #fafcff);
    border: 1px solid #e8efff;
    border-radius: 8px;
  }

  .summary-head {
    margin-bottom: 8px;
    font-size: 12px;
    font-weight: 500;
    color: #5a6b88;
  }

  .preview-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px 12px;
  }

  .preview-cell {
    display: flex;
    flex-direction: column;
    gap: 1px;
    min-width: 0;
  }

  .preview-cell span {
    font-size: 11px;
    line-height: 16px;
    color: var(--color-text-3);
  }

  .preview-cell b {
    font-size: 12px;
    font-weight: 500;
    line-height: 17px;
    color: var(--color-text-1);
    word-break: break-word;
  }

  .preview-cell b.is-plain {
    color: rgb(var(--red-6));
  }

  .setting-footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding-top: 14px;
    margin-top: 16px;
    border-top: 1px solid var(--color-border-1);
  }

  .setting-footer-left {
    display: flex;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
  }

  .setting-footer-actions {
    flex: 0 0 auto;
  }

  .column-footer-info {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    color: var(--color-text-3);
  }

  .column-footer-info > span {
    padding: 2px 8px;
    white-space: nowrap;
    background: var(--color-fill-1);
    border-radius: 4px;
  }

  .column-footer-info b {
    font-weight: 600;
    color: var(--color-text-1);
  }

  .column-footer-info .is-plain {
    color: rgb(var(--red-6));
    background: rgba(var(--red-6), 0.08);
  }

  .footer-note {
    display: flex;
    align-items: center;
    gap: 4px;
    font-size: 12px;
    line-height: 17px;
    color: var(--color-text-3);
  }

  /* ---------- 字段选择 ---------- */
  .column-groups-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
  }

  .column-group {
    min-width: 0;
    padding: 10px 12px;
    background: #fafbfd;
    border: 1px solid #f0f2f6;
    border-radius: 8px;
  }

  .column-group:last-child:nth-child(odd) {
    grid-column: 1 / -1;
  }

  .column-group-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 8px;
  }

  .column-group-name {
    font-size: 13px;
    font-weight: 500;
    color: var(--color-text-1);
  }

  .column-group-count {
    font-size: 12px;
    color: var(--color-text-3);
  }

  .column-list {
    display: flex;
    flex-wrap: wrap;
    gap: 7px 16px;
    padding-left: 24px;
  }

  /* ---------- 历史记录 ---------- */
  .history-toolbar {
    margin-bottom: 12px;
  }

  .history-title {
    font-size: 14px;
    font-weight: 500;
    color: var(--color-text-1);
  }

  .history-sub {
    margin-left: 10px;
    font-size: 12px;
    color: var(--color-text-3);
  }

  .toolbar-right {
    display: flex;
    align-items: center;
    justify-content: flex-end;
  }

  .action-icon {
    display: flex;
    align-items: center;
    color: var(--color-text-2);
    cursor: pointer;
  }

  .action-icon:hover {
    color: rgb(var(--arcoblue-6));
  }

  .history-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    padding: 32px 16px;
  }

  .empty-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 48px;
    height: 48px;
    margin-bottom: 10px;
    font-size: 22px;
    color: var(--color-text-3);
    background: var(--color-fill-2);
    border-radius: 14px;
  }

  .empty-title {
    font-size: 14px;
    font-weight: 500;
    color: var(--color-text-1);
  }

  .empty-sub {
    margin: 4px 0 14px;
    font-size: 12px;
    color: var(--color-text-3);
  }

  .cell-main {
    font-size: 13px;
    line-height: 20px;
    color: var(--color-text-1);
  }

  .cell-sub {
    margin-top: 2px;
    font-size: 12px;
    line-height: 17px;
    color: var(--color-text-3);
  }

  .cell-mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    white-space: nowrap;
  }

  .cell-nowrap {
    white-space: nowrap;
  }

  .fmt-badge {
    display: inline-block;
    padding: 0 5px;
    margin-left: 4px;
    font-size: 10px;
    font-weight: 500;
    line-height: 16px;
    color: #3b6ff6;
    vertical-align: middle;
    background: rgba(59, 111, 246, 0.1);
    border-radius: 3px;
  }

  :deep(.arco-table-td) {
    vertical-align: middle;
  }

  /* ---------- 响应式 ---------- */
  @media (max-width: 1200px) {
    .stat-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .time-row {
      grid-template-columns: 200px minmax(0, 1fr);
    }

    .time-range-col {
      grid-column: 1 / -1;
    }

    .form-grid.four,
    .form-grid.five {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }

    .setting-grid {
      grid-template-columns: 1fr 1fr;
    }

    .setting-col:last-child {
      grid-column: 1 / -1;
      padding-top: 14px;
      padding-left: 0;
      border-top: 1px solid var(--color-border-1);
      border-left: 0;
    }
  }

  @media (max-width: 992px) {
    .form-grid.four,
    .form-grid.five {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .setting-grid {
      grid-template-columns: 1fr;
    }

    .setting-col + .setting-col,
    .setting-col:last-child {
      padding-top: 14px;
      padding-left: 0;
      border-top: 1px solid var(--color-border-1);
      border-left: 0;
    }

    .column-groups-grid {
      grid-template-columns: 1fr;
    }

    .column-group:last-child:nth-child(odd) {
      grid-column: auto;
    }
  }

  @media (max-width: 768px) {
    .container {
      padding: 0 12px 12px 12px;
    }

    .stat-grid {
      grid-template-columns: 1fr;
    }

    .time-row {
      grid-template-columns: 1fr;
    }

    .time-range-col {
      grid-column: auto;
    }

    .form-grid.four,
    .form-grid.five {
      grid-template-columns: 1fr;
    }

    .setting-footer {
      align-items: stretch;
      flex-direction: column;
    }

    .setting-footer-actions :deep(.arco-btn) {
      width: 100%;
    }

    .history-sub {
      display: none;
    }
  }
</style>
