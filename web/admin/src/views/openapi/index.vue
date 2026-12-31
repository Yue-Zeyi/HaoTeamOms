<template>
  <div class="container">
    <Breadcrumb :items="['menu.openapi']" />

    <div class="stat-grid">
      <div class="stat-card">
        <div class="stat-label">开放 API 应用</div>
        <div class="stat-value">{{ stats.api_enabled }}<span>/ {{ stats.clients }}</span></div>
        <div class="stat-sub">已启用 / 全部应用</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">API 余额合计</div>
        <div class="stat-value">¥{{ money(stats.total_balance) }}</div>
        <div class="stat-sub">预充值余额</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">回调队列</div>
        <div class="stat-value">{{ stats.pending_callbacks }}<span>待发</span></div>
        <div class="stat-sub">失败 {{ stats.failed_callbacks }} 条</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">今日调用</div>
        <div class="stat-value">{{ stats.calls_today }}<span>次</span></div>
        <div class="stat-sub">今日回调 {{ stats.callbacks_today }} 次</div>
      </div>
    </div>

    <a-card class="general-card" :bordered="false">
      <a-tabs v-model:active-key="activeTab" lazy-load class="openapi-tabs">
        <a-tab-pane key="channels" title="开放 API 应用">
          <QueryFilter :model="channelQuery" :items="channelItems" @search="loadChannels" @reset="resetChannelQuery" />
          <a-divider style="margin: 4px 0 12px 0" />
          <a-row class="toolbar" align="center">
            <a-col :span="14">
              <a-space :size="10">
                <a-button v-if="perm.has('openapi.manage')" type="primary" @click="openCreateClient">
                  <template #icon><icon-plus /></template>
                  新增开放 API
                </a-button>
                <span class="hint">开放 API 应用独立管理，下游同行通过应用凭证对接；创建应用时会自动生成一条销售渠道用于订单归因与统计。</span>
              </a-space>
            </a-col>
            <a-col :span="10" class="toolbar-right">
              <a-button size="small" @click="loadChannels"><template #icon><icon-refresh /></template>刷新</a-button>
            </a-col>
          </a-row>
          <a-table :data="filteredChannels" :loading="loading" :pagination="false" :bordered="false" row-key="id" :scroll="{ x: 1080 }">
            <template #columns>
              <a-table-column title="开放 API 应用" :width="190" fixed="left">
                <template #cell="{ record }">
                  <div class="ch-name">{{ record.name }}</div>
                  <div class="ch-sub">
                    <span class="code-chip" :title="record.api_key">{{ record.api_key }}</span>
                  </div>
                  <div v-if="record.sales_channel_code" class="cell-sub">归因渠道：{{ record.sales_channel_code }}</div>
                </template>
              </a-table-column>
              <a-table-column title="API 状态" :width="90" align="center">
                <template #cell="{ record }">
                  <a-tag :color="record.api_enabled === 1 ? 'green' : 'gray'" size="small">
                    {{ record.api_enabled === 1 ? '已开启' : '未开启' }}
                  </a-tag>
                </template>
              </a-table-column>
              <a-table-column title="余额" :width="100" align="right">
                <template #cell="{ record }">
                  <span class="price">¥{{ record.api_balance }}</span>
                </template>
              </a-table-column>
              <a-table-column title="权限范围" :width="150">
                <template #cell="{ record }">
                  <a-space :size="4" wrap>
                    <a-tag v-for="s in record.scopes.slice(0, 2)" :key="s" size="small" color="arcoblue">{{ scopeLabel(s) }}</a-tag>
                    <a-tooltip v-if="record.scopes.length > 2" :content="record.scopes.map(scopeLabel).join(' / ')">
                      <a-tag size="small">+{{ record.scopes.length - 2 }}</a-tag>
                    </a-tooltip>
                  </a-space>
                </template>
              </a-table-column>
              <a-table-column title="回调配置" :width="110">
                <template #cell="{ record }">
                  <div class="cell-sub">订单：{{ record.order_callback_url ? '已配置' : '未配置' }}</div>
                  <div class="cell-sub">商品：{{ record.product_callback_url ? '已配置' : '未配置' }}</div>
                </template>
              </a-table-column>
              <a-table-column title="照片模式" :width="96" align="center">
                <template #cell="{ record }">
                  <a-tag size="small" :color="record.photo_mode === 'direct' ? 'orange' : 'cyan'">
                    {{ record.photo_mode === 'direct' ? '直存URL' : '下载转存' }}
                  </a-tag>
                </template>
              </a-table-column>
              <a-table-column title="最近调用" :width="130">
                <template #cell="{ record }">
                  <span class="cell-sub">{{ record.api_last_used_at || '—' }}</span>
                </template>
              </a-table-column>
              <a-table-column title="操作" :width="200" fixed="right" align="center">
                <template #cell="{ record }">
                  <a-space :size="6">
                    <a-button size="small" @click="openAnalytics(record)">分析</a-button>
                    <a-button v-if="perm.has('openapi.manage')" size="small" type="primary" @click="openChannelDrawer(record)">配置</a-button>
                    <a-dropdown trigger="click" @select="(v: any) => onClientMore(v, record)">
                      <a-button size="small">更多<icon-down style="margin-left: 2px" /></a-button>
                      <template #content>
                        <a-doption v-if="perm.has('openapi.balance')" value="balance">余额充值 / 调整</a-doption>
                        <a-doption v-if="perm.has('openapi.manage') && perm.has('product.api_pricing_view')" value="pricing">产品定价</a-doption>
                        <a-doption value="logs">余额流水</a-doption>
                        <a-doption v-if="perm.has('openapi.manage')" value="delete" divided>删除应用</a-doption>
                      </template>
                    </a-dropdown>
                  </a-space>
                </template>
              </a-table-column>
            </template>
          </a-table>
        </a-tab-pane>

        <a-tab-pane key="logs" title="调用日志">
          <QueryFilter :model="logQuery" :items="logItems" @search="() => loadLogs(1)" @reset="resetLogQuery" />
          <a-divider style="margin: 4px 0 12px 0" />
          <a-table :data="logs" :loading="logsLoading" :pagination="logPagination" :bordered="false" row-key="id" :scroll="{ x: 1080 }" @page-change="(p: number) => loadLogs(p)">
            <template #columns>
              <a-table-column title="时间" :width="160">
                <template #cell="{ record }"><span class="cell-mono">{{ record.created_at }}</span></template>
              </a-table-column>
              <a-table-column title="开放 API 应用" :width="140">
                <template #cell="{ record }"><span class="cell-main">{{ record.client_name }}</span></template>
              </a-table-column>
              <a-table-column title="方向" :width="90" align="center">
                <template #cell="{ record }">
                  <a-tag size="small" :color="record.direction === 2 ? 'purple' : 'arcoblue'">{{ record.direction_text }}</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="接口 / 事件" :width="230">
                <template #cell="{ record }"><span class="cell-mono">{{ record.endpoint }}</span></template>
              </a-table-column>
              <a-table-column title="HTTP" :width="80" align="center">
                <template #cell="{ record }"><span class="cell-mono">{{ record.http_code || '—' }}</span></template>
              </a-table-column>
              <a-table-column title="耗时" :width="80" align="right">
                <template #cell="{ record }"><span class="cell-sub">{{ record.cost_ms != null ? record.cost_ms + 'ms' : '—' }}</span></template>
              </a-table-column>
              <a-table-column title="来源 IP" :width="130">
                <template #cell="{ record }"><span class="cell-sub">{{ record.ip || '—' }}</span></template>
              </a-table-column>
              <a-table-column title="结果" :width="80" align="center">
                <template #cell="{ record }">
                  <a-tag size="small" :color="record.status === 1 ? 'green' : 'red'">{{ record.status === 1 ? '成功' : '失败' }}</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="操作" :width="90" align="center" fixed="right">
                <template #cell="{ record }">
                  <a-button size="small" type="text" @click="openLogDetail(record)">详情</a-button>
                </template>
              </a-table-column>
            </template>
          </a-table>
        </a-tab-pane>

        <a-tab-pane key="callbacks" title="回调记录">
          <QueryFilter :model="callbackQuery" :items="callbackItems" @search="() => loadCallbacks(1)" @reset="resetCallbackQuery" />
          <a-divider style="margin: 4px 0 12px 0" />
          <a-table :data="callbacks" :loading="callbacksLoading" :pagination="callbackPagination" :bordered="false" row-key="id" :scroll="{ x: 1120 }" @page-change="(p: number) => loadCallbacks(p)">
            <template #columns>
              <a-table-column title="入队时间" :width="160">
                <template #cell="{ record }"><span class="cell-mono">{{ record.created_at }}</span></template>
              </a-table-column>
              <a-table-column title="开放 API 应用" :width="140">
                <template #cell="{ record }"><span class="cell-main">{{ record.client_name }}</span></template>
              </a-table-column>
              <a-table-column title="事件" :width="180">
                <template #cell="{ record }">
                  <div class="cell-main">{{ record.event_code }}</div>
                  <div class="cell-sub">{{ record.event_type === 'product' ? '商品回调' : '订单回调' }}</div>
                </template>
              </a-table-column>
              <a-table-column title="业务对象" :width="190">
                <template #cell="{ record }">
                  <div class="cell-mono">{{ record.api_order_id || ('# ' + record.biz_id) }}</div>
                </template>
              </a-table-column>
              <a-table-column title="状态" :width="90" align="center">
                <template #cell="{ record }">
                  <a-tag size="small" :color="callbackColor(record.status)">{{ record.status_text }}</a-tag>
                </template>
              </a-table-column>
              <a-table-column title="尝试" :width="70" align="center">
                <template #cell="{ record }"><span class="cell-mono">{{ record.attempts }}</span></template>
              </a-table-column>
              <a-table-column title="HTTP" :width="70" align="center">
                <template #cell="{ record }"><span class="cell-mono">{{ record.last_http_code || '—' }}</span></template>
              </a-table-column>
              <a-table-column title="最近错误" :width="220">
                <template #cell="{ record }">
                  <a-tooltip v-if="record.last_error" :content="record.last_error"><span class="ellipsis">{{ record.last_error }}</span></a-tooltip>
                  <span v-else class="cell-sub">—</span>
                </template>
              </a-table-column>
              <a-table-column title="操作" :width="140" align="center" fixed="right">
                <template #cell="{ record }">
                  <a-space :size="4">
                    <a-button size="small" type="text" @click="openCallbackDetail(record)">查看</a-button>
                    <a-button v-if="perm.has('openapi.manage')" size="small" type="text" @click="resendCallback(record)">重发</a-button>
                  </a-space>
                </template>
              </a-table-column>
            </template>
          </a-table>
        </a-tab-pane>

        <a-tab-pane key="docs" title="接口文档">
          <div class="doc-panel">
            <div class="doc-block">
              <div class="doc-title">对外 API 文档地址</div>
              <div class="doc-row">
                <a-input :model-value="docConfig.doc_url" readonly />
                <a-button type="primary" @click="copyText(docConfig.doc_url, '文档地址')">复制链接</a-button>
                <a-button @click="openDoc">打开文档</a-button>
              </div>
              <div class="side-hint">文档页面带访问密码保护，下游技术输入密码后可查看完整接口说明、签名示例与回调格式。每个开放 API 应用有独立凭证、权限、余额与专属价格。</div>
            </div>
            <div class="doc-block">
              <div class="doc-title">文档访问密码</div>
              <div class="doc-row">
                <a-input v-model="docPassword" placeholder="6-64 位访问密码" :disabled="!perm.has('openapi.manage')" />
                <a-button v-if="perm.has('openapi.manage')" type="primary" :loading="savingDoc" @click="submitDocPassword">保存密码</a-button>
                <a-button v-if="perm.has('openapi.manage')" @click="copyText(docConfig.password, '访问密码')">复制当前密码</a-button>
              </div>
              <div v-if="perm.has('openapi.manage')" class="side-hint">当前密码：<code>{{ docConfig.password }}</code></div>
              <div v-else class="side-hint">文档访问密码仅开放 API 管理权限可查看</div>
            </div>
            <div class="doc-block">
              <div class="doc-title">对接要点</div>
              <ul class="doc-list">
                <li>所有请求使用 <code>POST</code> JSON，请求头携带 <code>X-App-Key / X-Timestamp / X-Nonce / X-Signature</code>，HMAC-SHA256 签名。</li>
                <li>产品列表和详情合并为一个接口；提交订单与材料照片合并，照片传公网 URL。</li>
                <li>订单创建后立即返回，平台异步推送上游；状态变化通过订单回调通知，商品上下架通过商品回调通知。</li>
                <li>订单回调应答返回 <code>OK</code> 或 <code>{"code":0}</code> 视为成功，失败自动指数退避重试。</li>
              </ul>
            </div>
          </div>
        </a-tab-pane>
      </a-tabs>
    </a-card>

    <!-- 开放 API 配置抽屉 -->
    <a-drawer v-model:visible="drawerVisible" :width="620" :title="editChannel ? ('开放 API 配置 · ' + editChannel.name) : '新增开放 API'" unmount-on-close :mask-closable="false" @cancel="drawerVisible = false">
      <template #footer>
        <a-space>
          <a-button @click="drawerVisible = false">取消</a-button>
          <a-button type="primary" :loading="savingChannel" @click="submitChannel">保存配置</a-button>
        </a-space>
      </template>
      <a-form :model="clientForm" layout="vertical">
        <a-alert v-if="newSecret" type="warning" class="mb16">
          <div><b>新的 AppSecret（只显示一次，请立即保存）：</b></div>
          <div class="secret-line"><code>{{ newSecret }}</code><a-button size="mini" type="text" @click="copyText(newSecret, 'AppSecret')">复制</a-button></div>
          <div v-if="newKey" class="secret-line"><code>{{ newKey }}</code><a-button size="mini" type="text" @click="copyText(newKey, 'AppKey')">复制</a-button></div>
        </a-alert>
        <a-form-item label="应用名称" required class="name-form-item">
          <div class="name-field">
            <a-input v-model="clientForm.name" placeholder="如：同行A / XX号卡平台" :max-length="50" show-word-limit />
            <div v-if="editChannel?.sales_channel_code" class="link-channel">
              归因销售渠道：<code>{{ editChannel.sales_channel_code }}</code>
              <span>创建应用时自动生成，用于订单归因与统计</span>
            </div>
          </div>
        </a-form-item>
        <a-form-item label="启用 API">
          <a-switch v-model="clientForm.api_enabled" :checked-value="1" :unchecked-value="0" />
          <span class="switch-hint">{{ clientForm.api_enabled === 1 ? '已开启' : '未开启' }}</span>
        </a-form-item>
        <a-form-item label="接口权限范围">
          <a-checkbox-group v-model="clientForm.scopes">
            <a-checkbox v-for="s in scopeOptions" :key="s.value" :value="s.value">{{ s.label }}</a-checkbox>
          </a-checkbox-group>
        </a-form-item>
        <a-row :gutter="12">
          <a-col :span="12">
            <a-form-item label="每分钟限频（次/分钟）">
              <a-input-number v-model="clientForm.rate_limit" :min="1" :max="10000" style="width: 100%" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item label="照片处理模式">
              <a-radio-group v-model="clientForm.photo_mode" type="button">
                <a-radio value="transfer">下载转存</a-radio>
                <a-radio value="direct">直存 URL</a-radio>
              </a-radio-group>
            </a-form-item>
          </a-col>
        </a-row>
        <div class="side-hint mb12">
          <div>每分钟限频：单个应用每分钟最多可调用的接口次数（所有 <code>/openapi/v1/*</code> 接口合计，按自然分钟统计），超出返回 HTTP 429，下一分钟自动恢复。</div>
          <div style="margin-top: 4px">直存 URL：下游图片需长期公网可访问；下载转存：平台下载并保存，适合临时链接。</div>
        </div>
        <a-form-item label="订单回调地址">
          <a-input v-model="clientForm.order_callback_url" placeholder="https://partner.example.com/callback/order" allow-clear />
        </a-form-item>
        <a-form-item label="商品上下架回调地址">
          <a-input v-model="clientForm.product_callback_url" placeholder="https://partner.example.com/callback/product" allow-clear />
        </a-form-item>
        <a-form-item label="IP 白名单（可选，每行一个或逗号分隔，支持 CIDR）">
          <a-textarea v-model="clientForm.allowed_ips" :auto-size="{ minRows: 2, maxRows: 4 }" placeholder="留空不限制" />
        </a-form-item>
        <a-form-item label="备注">
          <a-input v-model="clientForm.remark" placeholder="内部备注" :max-length="255" />
        </a-form-item>
        <a-divider orientation="left">API 凭证</a-divider>
        <div v-if="!editChannel" class="cred-empty">
          <icon-lock />
          <span>保存后自动生成 AppKey / AppSecret；新密钥只在创建成功时显示一次，请及时复制保存。</span>
        </div>
        <div v-else class="cred-card">
          <div class="cred-item">
            <div class="cred-label">AppKey</div>
            <div class="cred-value">
              <code>{{ clientForm.api_key || editChannel.api_key }}</code>
              <a-button size="mini" type="text" @click="copyText(clientForm.api_key || editChannel.api_key || '', 'AppKey')">复制</a-button>
            </div>
          </div>
          <div class="cred-item">
            <div class="cred-label">AppSecret</div>
            <div class="cred-value">
              <span class="cred-muted">{{ editChannel.api_secret_set ? '已生成，出于安全不显示明文；重置后可查看新密钥' : '尚未生成' }}</span>
              <a-button v-if="perm.has('openapi.manage')" size="mini" status="warning" @click="confirmRotateKey">重置密钥</a-button>
            </div>
          </div>
        </div>
      </a-form>
    </a-drawer>

    <!-- 余额充值/调整 -->
    <a-modal v-model:visible="balanceVisible" :title="'余额充值 / 调整 · ' + (balanceChannel?.name || '')" :ok-loading="savingBalance" :ok-button-props="{ disabled: !balanceForm.amount || Math.abs(Number(balanceForm.amount)) < 0.01 }" @ok="submitBalance" ok-text="确认调整">
      <a-form v-if="balanceChannel" :model="balanceForm" layout="vertical">
        <a-alert class="mb12">当前余额：<b>¥{{ balanceChannel.api_balance }}</b>，订单失败或退款会自动退回应用余额。</a-alert>
        <a-form-item label="操作类型">
          <a-radio-group v-model="balanceForm.type" type="button">
            <a-radio value="recharge">平台充值</a-radio>
            <a-radio value="manual_adjust">人工调整</a-radio>
          </a-radio-group>
        </a-form-item>
        <a-form-item :label="balanceForm.type === 'recharge' ? '充值金额（元）' : '调整金额（正数增加，负数扣减）'">
          <a-input-number v-model="balanceForm.amount" :precision="2" :step="100" style="width: 100%" placeholder="请输入金额" />
        </a-form-item>
        <a-form-item label="备注">
          <a-input v-model="balanceForm.remark" placeholder="如：2026-12 预充值 / 线下转账" :max-length="200" show-word-limit />
        </a-form-item>
      </a-form>
    </a-modal>

    <!-- 开放 API 应用专属定价 -->
    <a-drawer v-model:visible="pricingVisible" :width="860" :title="'应用专属 API 价格 · ' + (pricingChannel?.name || '')" unmount-on-close>
      <template #footer>
        <a-space>
          <a-button @click="pricingVisible = false">取消</a-button>
          <a-button type="primary" :loading="savingPricing" @click="submitPricing">保存定价</a-button>
        </a-space>
      </template>
      <a-alert class="mb12">不填则使用产品级统一 API 价格/佣金；填写后仅对当前开放 API 应用生效。</a-alert>
      <a-spin :loading="pricingLoading" style="width: 100%">
        <a-table :data="pricingRows" :pagination="false" :bordered="false" row-key="product_id" size="small" :scroll="{ x: 780 }">
          <template #columns>
            <a-table-column title="产品" :width="220">
              <template #cell="{ record }">
                <div class="cell-main">{{ record.title }}</div>
                <div class="cell-sub">#{{ record.product_id }} · {{ record.status_text }}</div>
              </template>
            </a-table-column>
            <a-table-column title="产品级价格 / 佣金" :width="150" align="center">
              <template #cell="{ record }">
                <div class="cell-sub">价格：{{ record.openapi_price ?? '未设置' }}</div>
                <div class="cell-sub">佣金：{{ record.openapi_commission ?? '未设置' }}</div>
              </template>
            </a-table-column>
            <a-table-column title="专属 API 价格" :width="140">
              <template #cell="{ record }">
                <a-input-number v-model="record._price" :min="0" :precision="2" :placeholder="'默认 ' + record.effective_price" style="width: 100%" />
              </template>
            </a-table-column>
            <a-table-column title="专属 API 佣金" :width="140">
              <template #cell="{ record }">
                <a-input-number v-model="record._commission" :min="0" :precision="2" :placeholder="'默认 ' + record.effective_commission" style="width: 100%" />
              </template>
            </a-table-column>
            <a-table-column title="当前生效" :width="130">
              <template #cell="{ record }">
                <div class="cell-sub">价格：{{ effectivePrice(record) }}</div>
                <div class="cell-sub">佣金：{{ effectiveCommission(record) }}</div>
              </template>
            </a-table-column>
          </template>
        </a-table>
      </a-spin>
    </a-drawer>

    <!-- 余额流水 -->
    <a-drawer v-model:visible="logsVisible" :width="760" :title="'余额流水 · ' + (logsChannel?.name || '')" :footer="false" unmount-on-close>
      <a-table :data="balanceLogs" :loading="balanceLogsLoading" :pagination="false" :bordered="false" row-key="id" size="small" :scroll="{ x: 680 }">
        <template #columns>
          <a-table-column title="时间" :width="150"><template #cell="{ record }"><span class="cell-mono">{{ record.created_at }}</span></template></a-table-column>
          <a-table-column title="类型" :width="90"><template #cell="{ record }"><a-tag size="small">{{ record.type_text }}</a-tag></template></a-table-column>
          <a-table-column title="金额" :width="90" align="right"><template #cell="{ record }"><span :class="Number(record.amount) >= 0 ? 'amt-plus' : 'amt-minus'">{{ Number(record.amount) >= 0 ? '+' : '' }}{{ money(record.amount) }}</span></template></a-table-column>
          <a-table-column title="变动前" :width="90" align="right"><template #cell="{ record }"><span class="cell-sub">{{ record.balance_before }}</span></template></a-table-column>
          <a-table-column title="变动后" :width="90" align="right"><template #cell="{ record }"><span class="cell-main">{{ record.balance_after }}</span></template></a-table-column>
          <a-table-column title="订单号 / 备注" :width="200">
            <template #cell="{ record }">
              <div class="cell-sub">{{ record.order_no || record.remark || '—' }}</div>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-drawer>

    <!-- 开放 API 应用数据分析 -->
    <OpenApiAnalyticsDrawer
      v-model:visible="analyticsVisible"
      :client-id="analyticsId"
      :client-name="analyticsName"
    />

    <!-- 通用 JSON 详情 -->
    <a-modal v-model:visible="detailVisible" :title="detailTitle" :footer="false" :width="760">
      <template v-if="detailRecord">
        <a-descriptions v-if="detailRecord.created_at" :column="2" size="small" bordered class="mb12">
          <a-descriptions-item label="时间">{{ detailRecord.created_at }}</a-descriptions-item>
          <a-descriptions-item label="开放 API 应用">{{ detailRecord.client_name || '—' }}</a-descriptions-item>
          <a-descriptions-item label="接口 / 事件">{{ detailRecord.endpoint || detailRecord.event_code }}</a-descriptions-item>
          <a-descriptions-item label="HTTP">{{ detailRecord.http_code || detailRecord.last_http_code || '—' }}</a-descriptions-item>
          <a-descriptions-item v-if="detailRecord.error_msg || detailRecord.last_error" label="错误" :span="2">{{ detailRecord.error_msg || detailRecord.last_error }}</a-descriptions-item>
        </a-descriptions>
        <div class="json-label">请求 / 内容</div>
        <pre class="json-box">{{ pretty(detailRecord.request_body || detailRecord.payload) }}</pre>
        <template v-if="detailRecord.response_body">
          <div class="json-label">响应</div>
          <pre class="json-box">{{ pretty(detailRecord.response_body) }}</pre>
        </template>
      </template>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import usePermission from '@/hooks/permission';
  import { writeClipboard } from '@/utils/clipboard';
  import OpenApiAnalyticsDrawer from '@/components/openapi-analytics-drawer/index.vue';
  import {
    adjustOpenApiBalance,
    deleteOpenApiClient,
    getOpenApiBalanceLogs,
    getOpenApiCallbacks,
    getOpenApiClientProducts,
    getOpenApiClients,
    getOpenApiDocConfig,
    getOpenApiLogs,
    OpenApiClient,
    OpenApiScopeOption,
    OpenApiStats,
    resendOpenApiCallback,
    rotateOpenApiKey,
    saveOpenApiClient,
    saveOpenApiClientPricing,
    saveOpenApiDocPassword,
  } from '@/api/openapi';

  const perm = usePermission();
  const activeTab = ref('channels');

  /* ---------- 开放 API 应用分析 ---------- */
  const analyticsVisible = ref(false);
  const analyticsId = ref(0);
  const analyticsName = ref('');
  const openAnalytics = (row: OpenApiClient) => {
    analyticsId.value = row.id;
    analyticsName.value = row.name;
    analyticsVisible.value = true;
  };

  const stats = ref<OpenApiStats>({
    clients: 0, api_enabled: 0, total_balance: 0, pending_callbacks: 0,
    failed_callbacks: 0, calls_today: 0, callbacks_today: 0,
  });
  const clients = ref<OpenApiClient[]>([]);
  const scopeOptions = ref<OpenApiScopeOption[]>([]);
  const loading = ref(false);

  const money = (v: any) => Number(v || 0).toFixed(2);
  const scopeLabel = (s: string) => scopeOptions.value.find((x) => x.value === s)?.label ?? s;

  const channelQuery = reactive({ keyword: '', api_status: '' as string | undefined });
  const channelItems = computed(() => [
    { field: 'keyword', label: '应用名称', type: 'input' as const, placeholder: '应用名称 / AppKey' },
    {
      field: 'api_status', label: 'API 状态', type: 'select' as const, placeholder: 'API 状态',
      options: [{ label: '已启用', value: '1' }, { label: '未启用', value: '0' }],
    },
  ]);
  const filteredChannels = computed(() => {
    const kw = channelQuery.keyword.trim().toLowerCase();
    const st = channelQuery.api_status;
    return clients.value.filter((c) => {
      if (st !== undefined && st !== '' && String(c.api_enabled) !== String(st)) return false;
      if (kw && !(c.name.toLowerCase().includes(kw) || (c.api_key || '').toLowerCase().includes(kw))) return false;
      return true;
    });
  });
  const resetChannelQuery = () => {
    channelQuery.keyword = '';
    channelQuery.api_status = '';
    loadChannels();
  };

  const loadChannels = async () => {
    loading.value = true;
    try {
      const res = await getOpenApiClients();
      clients.value = res.data.list ?? [];
      stats.value = res.data.stats;
      scopeOptions.value = res.data.scopes ?? [];
    } catch { /* interceptor */ } finally { loading.value = false; }
  };

  /* ---------- 应用配置 ---------- */
  const drawerVisible = ref(false);
  const editChannel = ref<OpenApiClient | null>(null);
  const savingChannel = ref(false);
  const newSecret = ref('');
  const newKey = ref('');
  const clientForm = reactive({
    name: '',
    api_enabled: 1,
    scopes: [] as string[],
    rate_limit: 120,
    photo_mode: 'transfer' as 'transfer' | 'direct',
    order_callback_url: '',
    product_callback_url: '',
    allowed_ips: '',
    remark: '',
    api_key: '',
  });

  const resetClientForm = () => {
    clientForm.name = '';
    clientForm.api_enabled = 1;
    clientForm.scopes = scopeOptions.value.map((s) => s.value);
    clientForm.rate_limit = 120;
    clientForm.photo_mode = 'transfer';
    clientForm.order_callback_url = '';
    clientForm.product_callback_url = '';
    clientForm.allowed_ips = '';
    clientForm.remark = '';
    clientForm.api_key = '';
  };

  const openCreateClient = () => {
    editChannel.value = null;
    newSecret.value = '';
    newKey.value = '';
    resetClientForm();
    drawerVisible.value = true;
  };

  const openChannelDrawer = (row: OpenApiClient) => {
    editChannel.value = row;
    newSecret.value = '';
    newKey.value = '';
    clientForm.name = row.name;
    clientForm.api_enabled = row.api_enabled;
    clientForm.scopes = [...(row.scopes || [])];
    clientForm.rate_limit = row.rate_limit || 120;
    clientForm.photo_mode = row.photo_mode === 'direct' ? 'direct' : 'transfer';
    clientForm.order_callback_url = row.order_callback_url || '';
    clientForm.product_callback_url = row.product_callback_url || '';
    clientForm.allowed_ips = row.allowed_ips || '';
    clientForm.remark = row.remark || '';
    clientForm.api_key = row.api_key || '';
    drawerVisible.value = true;
  };

  const submitChannel = async () => {
    if (!clientForm.name.trim()) {
      Message.warning('请填写应用名称');
      return;
    }
    if (clientForm.api_enabled === 1 && !clientForm.scopes.length) {
      Message.warning('开启 API 时至少选择一个接口权限');
      return;
    }
    savingChannel.value = true;
    try {
      const res = await saveOpenApiClient({
        client_id: editChannel.value?.id || 0,
        name: clientForm.name.trim(),
        api_enabled: clientForm.api_enabled,
        scopes: clientForm.scopes,
        rate_limit: clientForm.rate_limit,
        photo_mode: clientForm.photo_mode,
        order_callback_url: clientForm.order_callback_url,
        product_callback_url: clientForm.product_callback_url,
        allowed_ips: clientForm.allowed_ips,
        remark: clientForm.remark,
      });
      const client = res.data.client;
      const created = !editChannel.value;
      editChannel.value = client;
      clientForm.name = client.name;
      clientForm.api_key = client.api_key;
      if (res.data.new_secret) {
        newSecret.value = res.data.new_secret;
        newKey.value = client.api_key;
      }
      Message.success(created ? '开放 API 应用已创建' : '已保存');
      loadChannels();
    } catch { /* interceptor */ } finally { savingChannel.value = false; }
  };

  const confirmRotateKey = () => {
    if (!editChannel.value) return;
    Modal.confirm({
      title: '重置 API 密钥',
      content: '重置后旧 AppKey / AppSecret 立即失效，下游需要更新为新密钥。确认重置？',
      okText: '确认重置',
      cancelText: '取消',
      onOk: async () => {
        try {
          const res = await rotateOpenApiKey(editChannel.value!.id);
          editChannel.value = res.data.client;
          clientForm.api_key = res.data.api_key;
          newSecret.value = res.data.api_secret;
          newKey.value = res.data.api_key;
          Message.success('密钥已重置');
          loadChannels();
        } catch { /* interceptor */ }
      },
    });
  };

  const onClientMore = (value: string | number | Record<string, any>, row: OpenApiClient) => {
    const v = String(value);
    if (v === 'balance') openBalanceModal(row);
    else if (v === 'pricing') openPricingDrawer(row);
    else if (v === 'logs') openBalanceLogs(row);
    else if (v === 'delete') confirmDeleteClient(row);
  };

  const confirmDeleteClient = (row: OpenApiClient) => {
    Modal.confirm({
      title: '删除开放 API 应用',
      content: `确认删除「${row.name}」？已有订单的应用禁止删除，只能停用。`,
      okText: '确认删除',
      okButtonProps: { status: 'danger' },
      onOk: async () => {
        try {
          await deleteOpenApiClient(row.id);
          Message.success('已删除');
          loadChannels();
        } catch { /* interceptor */ }
      },
    });
  };

  /* ---------- 余额充值 ---------- */
  const balanceVisible = ref(false);
  const balanceChannel = ref<OpenApiClient | null>(null);
  const savingBalance = ref(false);
  const balanceForm = reactive({ type: 'recharge', amount: undefined as number | undefined, remark: '' });

  const openBalanceModal = (row: OpenApiClient) => {
    balanceChannel.value = row;
    balanceForm.type = 'recharge';
    balanceForm.amount = undefined;
    balanceForm.remark = '';
    balanceVisible.value = true;
  };
  const submitBalance = async () => {
    if (!balanceChannel.value) return;
    if (!balanceForm.amount || Math.abs(Number(balanceForm.amount)) < 0.01) {
      Message.warning('请输入金额');
      return;
    }
    if (balanceForm.type === 'recharge' && Number(balanceForm.amount) <= 0) {
      Message.warning('充值金额必须大于 0');
      return;
    }
    savingBalance.value = true;
    try {
      await adjustOpenApiBalance({
        client_id: balanceChannel.value.id,
        amount: Number(balanceForm.amount),
        type: balanceForm.type,
        remark: balanceForm.remark,
      });
      Message.success('余额已更新');
      balanceVisible.value = false;
      loadChannels();
    } catch { /* interceptor */ } finally { savingBalance.value = false; }
  };

  /* ---------- 产品定价 ---------- */
  const pricingVisible = ref(false);
  const pricingChannel = ref<OpenApiClient | null>(null);
  const pricingLoading = ref(false);
  const savingPricing = ref(false);
  const pricingRows = ref<any[]>([]);

  const openPricingDrawer = async (row: OpenApiClient) => {
    pricingChannel.value = row;
    pricingVisible.value = true;
    pricingLoading.value = true;
    pricingRows.value = [];
    try {
      const res = await getOpenApiClientProducts(row.id);
      pricingRows.value = (res.data.list ?? []).map((r: any) => ({
        ...r,
        _price: r.override_price ?? undefined,
        _commission: r.override_commission ?? undefined,
      }));
    } catch { /* interceptor */ } finally { pricingLoading.value = false; }
  };
  const effectivePrice = (r: any) =>
    r._price !== undefined && r._price !== null ? Number(r._price).toFixed(2) : Number(r.effective_price || 0).toFixed(2);
  const effectiveCommission = (r: any) =>
    r._commission !== undefined && r._commission !== null ? Number(r._commission).toFixed(2) : Number(r.effective_commission || 0).toFixed(2);

  const submitPricing = async () => {
    if (!pricingChannel.value) return;
    savingPricing.value = true;
    try {
      const items = pricingRows.value.map((r) => ({
        product_id: r.product_id,
        api_price: r._price === undefined || r._price === null ? null : r._price,
        api_commission: r._commission === undefined || r._commission === null ? null : r._commission,
      }));
      await saveOpenApiClientPricing({ client_id: pricingChannel.value.id, items });
      Message.success('应用专属定价已保存');
      pricingVisible.value = false;
    } catch { /* interceptor */ } finally { savingPricing.value = false; }
  };

  /* ---------- 余额流水 ---------- */
  const logsVisible = ref(false);
  const logsChannel = ref<OpenApiClient | null>(null);
  const balanceLogs = ref<any[]>([]);
  const balanceLogsLoading = ref(false);
  const openBalanceLogs = async (row: OpenApiClient) => {
    logsChannel.value = row;
    logsVisible.value = true;
    balanceLogsLoading.value = true;
    try {
      const res = await getOpenApiBalanceLogs({ client_id: row.id, page: 1, pageSize: 100 });
      balanceLogs.value = res.data.list ?? [];
    } catch { balanceLogs.value = []; } finally { balanceLogsLoading.value = false; }
  };

  /* ---------- 调用日志 ---------- */
  const logs = ref<any[]>([]);
  const logsLoading = ref(false);
  const logPage = ref(1);
  const logTotal = ref(0);
  const logQuery = reactive({
    client_id: undefined as number | undefined,
    direction: undefined as number | undefined,
    status: '' as string | undefined,
    keyword: '',
  });
  const logItems = computed(() => [
    { field: 'keyword', label: '接口路径', type: 'input' as const, placeholder: '接口 / 事件' },
    { field: 'client_id', label: '开放 API 应用', type: 'select' as const, placeholder: '全部应用', options: clients.value.map((c) => ({ label: c.name, value: c.id })) },
    {
      field: 'direction', label: '方向', type: 'select' as const, placeholder: '全部方向',
      options: [{ label: '入站请求', value: 1 }, { label: '出站回调', value: 2 }],
    },
    {
      field: 'status', label: '结果', type: 'select' as const, placeholder: '全部结果',
      options: [{ label: '成功', value: '1' }, { label: '失败', value: '0' }],
    },
  ]);
  const logPagination = computed(() => ({ current: logPage.value, pageSize: 20, total: logTotal.value, showTotal: true, showPageSize: false }));
  const resetLogQuery = () => {
    logQuery.keyword = '';
    logQuery.client_id = undefined;
    logQuery.direction = undefined;
    logQuery.status = '';
    loadLogs(1);
  };
  const loadLogs = async (page = 1) => {
    logPage.value = page;
    logsLoading.value = true;
    try {
      const params: Record<string, any> = { page, pageSize: 20 };
      if (logQuery.client_id) params.client_id = logQuery.client_id;
      if (logQuery.direction) params.direction = logQuery.direction;
      if (logQuery.status !== undefined && logQuery.status !== '') params.status = logQuery.status;
      if (logQuery.keyword.trim()) params.keyword = logQuery.keyword.trim();
      const res = await getOpenApiLogs(params);
      logs.value = res.data.list ?? [];
      logTotal.value = res.data.total ?? 0;
    } catch { logs.value = []; } finally { logsLoading.value = false; }
  };

  /* ---------- 回调记录 ---------- */
  const callbacks = ref<any[]>([]);
  const callbacksLoading = ref(false);
  const callbackPage = ref(1);
  const callbackTotal = ref(0);
  const callbackQuery = reactive({
    client_id: undefined as number | undefined,
    status: '' as string | undefined,
  });
  const callbackItems = computed(() => [
    { field: 'client_id', label: '开放 API 应用', type: 'select' as const, placeholder: '全部应用', options: clients.value.map((c) => ({ label: c.name, value: c.id })) },
    {
      field: 'status', label: '发送状态', type: 'select' as const, placeholder: '全部状态',
      options: [{ label: '待发送', value: '0' }, { label: '成功', value: '1' }, { label: '失败', value: '2' }],
    },
  ]);
  const callbackPagination = computed(() => ({ current: callbackPage.value, pageSize: 20, total: callbackTotal.value, showTotal: true, showPageSize: false }));
  const callbackColor = (s: number) => ({ 0: 'arcoblue', 1: 'green', 2: 'red' } as Record<number, string>)[s] ?? 'gray';
  const resetCallbackQuery = () => {
    callbackQuery.client_id = undefined;
    callbackQuery.status = '';
    loadCallbacks(1);
  };
  const loadCallbacks = async (page = 1) => {
    callbackPage.value = page;
    callbacksLoading.value = true;
    try {
      const params: Record<string, any> = { page, pageSize: 20 };
      if (callbackQuery.client_id) params.client_id = callbackQuery.client_id;
      if (callbackQuery.status !== undefined && callbackQuery.status !== '') params.status = callbackQuery.status;
      const res = await getOpenApiCallbacks(params);
      callbacks.value = res.data.list ?? [];
      callbackTotal.value = res.data.total ?? 0;
    } catch { callbacks.value = []; } finally { callbacksLoading.value = false; }
  };
  const resendCallback = (row: any) => {
    Modal.confirm({
      title: '重发回调',
      content: '将该回调重新加入发送队列并立即尝试发送？',
      okText: '重发',
      onOk: async () => {
        try {
          await resendOpenApiCallback(row.id);
          Message.success('已重新加入发送队列');
          loadCallbacks(callbackPage.value);
        } catch { /* interceptor */ }
      },
    });
  };

  /* ---------- 详情弹窗 ---------- */
  const detailVisible = ref(false);
  const detailTitle = ref('');
  const detailRecord = ref<any>(null);
  const openLogDetail = (row: any) => {
    detailTitle.value = '调用日志详情';
    detailRecord.value = row;
    detailVisible.value = true;
  };
  const openCallbackDetail = (row: any) => {
    detailTitle.value = '回调详情';
    detailRecord.value = row;
    detailVisible.value = true;
  };
  const pretty = (v: any) => {
    if (!v) return '—';
    try { return JSON.stringify(typeof v === 'string' ? JSON.parse(v) : v, null, 2); } catch { return String(v); }
  };

  /* ---------- 文档 ---------- */
  const docConfig = reactive({ doc_url: '', password: '' });
  const docPassword = ref('');
  const savingDoc = ref(false);
  const loadDocConfig = async () => {
    try {
      const res = await getOpenApiDocConfig();
      docConfig.doc_url = res.data.doc_url;
      docConfig.password = res.data.password;
      docPassword.value = res.data.password;
    } catch { /* ignore */ }
  };
  const submitDocPassword = async () => {
    if (docPassword.value.trim().length < 6) {
      Message.warning('文档访问密码至少 6 位');
      return;
    }
    savingDoc.value = true;
    try {
      await saveOpenApiDocPassword(docPassword.value.trim());
      docConfig.password = docPassword.value.trim();
      Message.success('文档访问密码已更新');
    } catch { /* interceptor */ } finally { savingDoc.value = false; }
  };
  const openDoc = () => {
    if (docConfig.doc_url) window.open(docConfig.doc_url, '_blank');
  };
  const copyText = async (text: string, label: string) => {
    if (!text) { Message.warning(`没有可复制的${label}`); return; }
    const ok = await writeClipboard(text);
    if (ok) Message.success(`已复制${label}`); else Message.warning('复制失败，请手动复制');
  };

  onMounted(async () => {
    await loadChannels();
    loadDocConfig();
    loadLogs(1);
    loadCallbacks(1);
  });
</script>

<style scoped lang="less">
  .container { padding: 0 20px 20px 20px; }

  /* 第一个 Tab 与筛选区、操作按钮左边界对齐（Arco 默认给每个 Tab 左右 16px 外边距） */
  .openapi-tabs :deep(.arco-tabs-nav-type-line.arco-tabs-nav-horizontal > .arco-tabs-tab:first-of-type),
  .openapi-tabs :deep(.arco-tabs-nav-tab-list > .arco-tabs-tab:first-of-type) {
    margin-left: 0;
  }

  .stat-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 16px;
  }
  .stat-card {
    padding: 14px 16px;
    background: #fff;
    border: 1px solid var(--color-border-1);
    border-radius: 10px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  }
  .stat-label { font-size: 12px; color: var(--color-text-3); }
  .stat-value { margin-top: 2px; font-size: 22px; font-weight: 600; line-height: 28px; color: var(--color-text-1); }
  .stat-value span { margin-left: 4px; font-size: 12px; font-weight: 400; color: var(--color-text-3); }
  .stat-sub { margin-top: 2px; font-size: 12px; color: var(--color-text-3); }

  .toolbar { margin-bottom: 12px; }
  .toolbar-right { display: flex; justify-content: flex-end; align-items: center; }
  .hint { font-size: 12px; color: var(--color-text-3); }

  .ch-name { font-size: 13px; font-weight: 500; color: var(--color-text-1); }
  .ch-sub { margin-top: 2px; }
  .code-chip { display: inline-block; max-width: 100%; padding: 0 6px; overflow: hidden; font-size: 11px; line-height: 18px; color: var(--color-text-2); text-overflow: ellipsis; white-space: nowrap; vertical-align: bottom; background: var(--color-fill-2); border-radius: 4px; }
  .cell-main { font-size: 13px; line-height: 20px; color: var(--color-text-1); }
  .cell-sub { margin-top: 2px; font-size: 12px; line-height: 17px; color: var(--color-text-3); }
  .cell-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; white-space: nowrap; }
  .price { color: rgb(var(--red-6)); font-weight: 500; white-space: nowrap; }
  .ellipsis { display: inline-block; max-width: 200px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: bottom; }

  .switch-hint { margin-left: 8px; font-size: 12px; color: var(--color-text-3); }
  .side-hint { font-size: 12px; line-height: 18px; color: var(--color-text-3); }
  .secret-line { display: flex; align-items: center; gap: 6px; margin-top: 6px; }
  .secret-line code { flex: 1; min-width: 0; padding: 4px 8px; background: #fff; border-radius: 4px; word-break: break-all; }
  .name-field { width: 100%; }
  :deep(.name-form-item .arco-form-item-content) { display: block; }
  .link-channel { display: block; width: 100%; margin-top: 6px; font-size: 12px; line-height: 18px; color: var(--color-text-3); }
  .link-channel code { margin: 0 4px; padding: 1px 5px; background: var(--color-fill-2); border-radius: 4px; color: var(--color-text-1); }
  .link-channel span { color: var(--color-text-3); }
  .cred-empty { display: flex; align-items: center; gap: 6px; padding: 10px 12px; font-size: 12px; line-height: 18px; color: var(--color-text-3); background: var(--color-fill-1); border-radius: 8px; }
  .cred-empty :deep(.arco-icon) { display: block; flex: 0 0 auto; }
  .cred-card { display: grid; gap: 1px; overflow: hidden; background: var(--color-border-1); border: 1px solid var(--color-border-1); border-radius: 8px; }
  .cred-item { display: flex; align-items: center; gap: 12px; padding: 9px 12px; background: #fff; }
  .cred-label { flex: 0 0 76px; font-size: 12px; color: var(--color-text-3); }
  .cred-value { display: flex; flex: 1; align-items: center; justify-content: space-between; gap: 8px; min-width: 0; }
  .cred-value code { overflow: hidden; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; color: var(--color-text-1); text-overflow: ellipsis; white-space: nowrap; }
  .cred-muted { font-size: 12px; color: var(--color-text-3); }
  .drawer-footer { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }

  .doc-panel { display: grid; gap: 16px; }
  .doc-block { padding: 16px; background: #fafbfd; border: 1px solid var(--color-border-1); border-radius: 10px; }
  .doc-title { margin-bottom: 10px; font-size: 14px; font-weight: 500; color: var(--color-text-1); }
  .doc-row { display: flex; gap: 8px; margin-bottom: 8px; }
  .doc-list { margin: 0; padding-left: 18px; font-size: 13px; line-height: 24px; color: var(--color-text-2); }
  .doc-list code { padding: 1px 5px; background: var(--color-fill-2); border-radius: 4px; }

  .amt-plus { color: rgb(var(--green-6)); font-weight: 500; }
  .amt-minus { color: rgb(var(--red-6)); font-weight: 500; }
  .json-label { margin: 8px 0 4px; font-size: 12px; color: var(--color-text-3); }
  .json-box { max-height: 280px; padding: 12px; margin: 0; overflow: auto; font-size: 12px; line-height: 18px; background: #f5f7fb; border-radius: 6px; white-space: pre-wrap; word-break: break-all; }

  @media (max-width: 1100px) {
    .stat-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  }
  @media (max-width: 768px) {
    .container { padding: 0 12px 12px 12px; }
    .stat-grid { grid-template-columns: 1fr; }
    .doc-row { flex-wrap: wrap; }
  }
</style>
