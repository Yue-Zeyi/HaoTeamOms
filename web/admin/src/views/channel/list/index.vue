<template>
  <div class="container">
    <Breadcrumb :items="['menu.channels']" />

    <!-- 统计卡 -->
    <a-row :gutter="16" class="stat-row">
      <a-col :xs="12" :sm="8" :md="4" v-for="s in statCards" :key="s.label">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-body">
            <div class="stat-icon" :style="{ background: s.bg, color: s.color }">
              <component :is="s.icon" />
            </div>
            <div class="stat-meta">
              <div class="stat-value" :style="{ color: s.color }">{{ s.value }}</div>
              <div class="stat-label">{{ s.label }}</div>
            </div>
          </div>
        </a-card>
      </a-col>
    </a-row>

    <a-card class="general-card" :bordered="false">
      <QueryFilter :model="query" :items="queryItems" @search="load" @reset="resetQuery" />
      <a-divider style="margin: 4px 0 12px 0" />

      <a-row class="toolbar" align="center">
        <a-col :span="12">
          <a-button v-if="perm.has('channel.write')" type="primary" @click="openEdit()">
            <template #icon><icon-plus /></template>
            新增渠道账户
          </a-button>
        </a-col>
        <a-col :span="12" class="toolbar-right">
          <span class="hint">共 {{ filteredList.length }} 个渠道账户</span>
          <a-tooltip content="接入说明">
            <div class="action-icon" @click="helpVisible = true"><icon-info-circle :size="18" /></div>
          </a-tooltip>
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
        :data="filteredList"
        :loading="loading"
        row-key="id"
        :pagination="false"
        :bordered="false"
        :scroll="{ x: 1605 }"
      >
        <template #columns>
          <!-- 1. 账户（名称） -->
          <a-table-column title="账户名称" :width="150">
            <template #cell="{ record }">
              <div class="cell-title">{{ record.name }}</div>
              <div class="cell-sub">#{{ record.id }}</div>
            </template>
          </a-table-column>

          <!-- 2. 商品同步（渠道级开关 / 手动同步下架） -->
          <a-table-column title="商品同步" :width="190" align="center">
            <template #cell="{ record }">
              <div v-if="record.has_catalog" class="sync-cell">
                <div class="sync-line">
                  <span class="sync-label">自动上架</span>
                  <a-tooltip :content="!record.credentials_ready ? '请先补全渠道凭证' : (record.auto_publish === 1 ? (record.status === 1 ? '已开启：定时拉取上游在售商品，本地没有的自动导入并上架' : '已开启但渠道已停用，启用后生效') : (record.status === 1 ? '关闭中：定时任务仅做下架对账，不自动导入/上架新商品' : '渠道已停用，启用后生效'))">
                    <a-switch
                      :model-value="record.auto_publish === 1"
                      :loading="syncSaving === record.id"
                      :disabled="!perm.has('channel.write') || !record.credentials_ready"
                      size="small"
                      @change="(v: any) => toggleSyncSwitch(record, 'auto_publish', v)"
                    />
                  </a-tooltip>
                </div>
                <div class="sync-line">
                  <span class="sync-label">恢复上架</span>
                  <a-tooltip :content="!record.credentials_ready ? '请先补全渠道凭证' : (record.auto_publish === 1 ? '已开启：上游重新在售后自动恢复系统自动下架的商品（人工下架不恢复）' : '需先开启自动上架')">
                    <a-switch
                      :model-value="record.auto_restore === 1"
                      :loading="syncSaving === record.id"
                      :disabled="!perm.has('channel.write') || !record.credentials_ready || record.auto_publish !== 1"
                      size="small"
                      @change="(v: any) => toggleSyncSwitch(record, 'auto_restore', v)"
                    />
                  </a-tooltip>
                </div>
                <div class="sync-stats" :title="syncStatsTitle(record)">
                  <span>总 {{ record.product_count }}</span>
                  <span class="sync-dot">·</span>
                  <span class="is-on">上架 {{ record.on_sale_count ?? 0 }}</span>
                  <span class="sync-dot">·</span>
                  <span class="is-off">下架 {{ record.off_sale_count ?? 0 }}</span>
                  <template v-if="(record.draft_count ?? 0) > 0">
                    <span class="sync-dot">·</span>
                    <span>草稿 {{ record.draft_count }}</span>
                  </template>
                </div>
                <div v-if="record.last_sync_task && (isSyncActive(record.last_sync_task) || Number(record.last_sync_task.status) === 3)" class="sync-actions">
                  <span
                    class="sync-last"
                    :class="{ 'is-error': Number(record.last_sync_task.status) === 3 }"
                    :title="syncLastTitle(record.last_sync_task)"
                  >{{ syncLastLabel(record.last_sync_task) }}</span>
                </div>
              </div>
              <a-tooltip v-else content="该适配器没有上游商品列表接口，无法自动同步或同步下架">
                <span class="cell-dim">不支持</span>
              </a-tooltip>
            </template>
          </a-table-column>

          <!-- 3. 上游适配器 -->
          <a-table-column title="上游" :width="100" align="center">
            <template #cell="{ record }">
              <a-tag :color="adapterColor(record.code)">{{ record.adapter_name }}</a-tag>
              <a-tooltip v-if="capList(record).length" :content="capList(record).join(' / ')">
                <div class="cell-sub cap-count">{{ capList(record).length }} 项能力</div>
              </a-tooltip>
            </template>
          </a-table-column>

          <!-- 3. 凭证状态 -->
          <a-table-column title="凭证" :width="100" align="center">
            <template #cell="{ record }">
              <a-tag :color="record.credentials_ready ? 'green' : 'red'">
                {{ record.credentials_ready ? '已配置' : '待补全' }}
              </a-tag>
              <div class="cell-sub">{{ readyCount(record) }}/{{ (record.schema || []).length }} 项</div>
            </template>
          </a-table-column>

          <!-- 4. 回调地址 -->
          <a-table-column title="回调地址" :width="300">
            <template #cell="{ record }">
              <template v-if="record.callback_url">
                <div class="cb-cell">
                  <span class="cb-kind">订单</span>
                  <span class="mono cb-url" :title="fullCallback(record.callback_url)">
                    …/{{ (record.callback_token || '').slice(0, 6) }}…/order
                  </span>
                  <a-button size="mini" type="text" @click="copyCallback(record)">复制</a-button>
                </div>
                <div v-if="record.product_callback_url" class="cb-cell">
                  <span class="cb-kind is-product">产品</span>
                  <span class="mono cb-url" :title="fullCallback(record.product_callback_url)">
                    …/{{ (record.callback_token || '').slice(0, 6) }}…/product
                  </span>
                  <a-button size="mini" type="text" @click="copyProductCallback(record)">复制</a-button>
                </div>
              </template>
              <span v-else-if="record.callback_locked" class="cell-warn">需渠道编辑权限</span>
              <span v-else-if="record.callback_token" class="cell-warn">无订单回调</span>
              <span v-else class="cell-warn">待生成</span>
            </template>
          </a-table-column>

          <!-- 5. 产品数 -->
          <a-table-column title="产品数" :width="80" align="center">
            <template #cell="{ record }">
              <span class="cell-num">{{ record.product_count }}</span>
            </template>
          </a-table-column>

          <!-- 6. 订单数 -->
          <a-table-column title="订单数" :width="80" align="center">
            <template #cell="{ record }">
              <span class="cell-num">{{ record.order_count }}</span>
            </template>
          </a-table-column>

          <!-- 7. 近7天调用 -->
          <a-table-column title="近7天调用" :width="100" align="center">
            <template #cell="{ record }">
              <span v-if="record.calls_7d" class="cell-num">{{ record.calls_7d }}</span>
              <span v-else class="cell-dim">-</span>
            </template>
          </a-table-column>

          <!-- 8. 最近调用时间 -->
          <a-table-column title="最近调用" :width="155" align="center">
            <template #cell="{ record }">
              <span v-if="record.last_call_at" class="nowrap">{{ record.last_call_at }}</span>
              <span v-else class="cell-dim">暂无</span>
            </template>
          </a-table-column>

          <!-- 9. 状态（开关） -->
          <a-table-column title="启用" :width="80" align="center">
            <template #cell="{ record }">
              <a-switch
                v-if="perm.has('channel.write')"
                :model-value="record.status === 1"
                :loading="statusChanging === record.id"
                size="small"
                @change="(v: any) => toggleStatus(record, v)"
              />
              <a-tag v-else :color="record.status === 1 ? 'green' : 'gray'" size="small">
                {{ record.status === 1 ? '启用' : '停用' }}
              </a-tag>
            </template>
          </a-table-column>

          <!-- 10. 操作 -->
          <a-table-column title="操作" :width="260" fixed="right" align="center">
            <template #cell="{ record }">
              <a-space :size="6">
                <a-button
                  v-if="perm.has('channel.test')"
                  size="mini"
                  class="op-btn op-green"
                  :loading="testingId === record.id"
                  @click="test(record)"
                >测试</a-button>
                <a-button v-if="perm.has('channel.write')" size="mini" class="op-btn" @click="openEdit(record)">编辑</a-button>
                <a-button
                  v-if="perm.has('product.sync') && record.has_catalog"
                  size="mini"
                  class="op-btn op-green sync-offline-btn"
                  :loading="syncingId === record.id"
                  :disabled="record.status !== 1 || !record.credentials_ready"
                  :title="record.status !== 1 ? '请先启用渠道账户' : (!record.credentials_ready ? '请先补全渠道凭证' : (isSyncActive(record.last_sync_task) ? '查看进行中的同步任务进度' : '拉取上游在售商品，下架本地不在在售列表中的商品'))"
                  @click="openOfflineSync(record)"
                >
                  {{ isSyncActive(record.last_sync_task) ? '同步中' : '同步下架' }}
                </a-button>
                <a-popconfirm v-if="perm.has('channel.del')" content="确认删除该渠道账户？" @ok="remove(record)">
                  <a-button size="mini" class="op-btn op-danger-btn">删除</a-button>
                </a-popconfirm>
              </a-space>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-card>

    <a-modal v-model:visible="helpVisible" :width="820" :footer="false">
      <template #title>对接渠道接入说明</template>

      <div class="help-intro">
        一个「渠道账户」对应上游的一个账户。同一个上游可以开多个账户，各自使用各自的凭证和回调地址，互不影响。
      </div>

      <div class="help-section-title">接入步骤</div>
      <div class="help-steps">
        <div class="help-step">
          <span class="help-step-no">1</span>
          <div>
            <div class="help-step-title">选择上游适配器并填账户名</div>
            <div class="help-step-desc">适配器决定对接哪家上游；账户名只用于后台区分，同一适配器下不能重名。</div>
          </div>
        </div>
        <div class="help-step">
          <span class="help-step-no">2</span>
          <div>
            <div class="help-step-title">把系统生成的回调地址提交给上游</div>
            <div class="help-step-desc">
              保存账户后系统自动生成回调地址（含商品上下架回调，若该上游支持）。
              回调地址必须公网可访问，并带上完整的 <span class="mono">http(s)://</span> 域名。
            </div>
          </div>
        </div>
        <div class="help-step">
          <span class="help-step-no">3</span>
          <div>
            <div class="help-step-title">上游审核通过后填写对接凭证</div>
            <div class="help-step-desc">
              不同上游需要的参数不同（如 api_key、appId、secret、userId、推广码等），
              编辑弹窗会按当前适配器的 schema 自动列出必填项和说明。
            </div>
          </div>
        </div>
        <div class="help-step">
          <span class="help-step-no">4</span>
          <div>
            <div class="help-step-title">用「测试」验证连通性</div>
            <div class="help-step-desc">
              部分上游没有商品列表接口，测试按钮只能提示无法通过商品接口测试，这不代表凭证错误；
              以真实下单/查单结果为准。
            </div>
          </div>
        </div>
        <div class="help-step">
          <span class="help-step-no">5</span>
          <div>
            <div class="help-step-title">多账户与 IP 白名单</div>
            <div class="help-step-desc">
              同一上游开多个账户时，每个账户都要单独填凭证、单独把回调地址提交给上游。
              部分上游要求先把服务器 IP 加入白名单（如号易、号氪云），否则接口和凭证菜单都不可用。
            </div>
          </div>
        </div>
      </div>

      <div class="help-section-title">当前支持的适配器</div>
      <div class="help-adapters">
        <div v-for="a in adapters" :key="a.code" class="help-adapter">
          <div class="help-adapter-head">
            <a-tag color="arcoblue">{{ a.name }}</a-tag>
            <span class="mono cell-sub">{{ a.code }}</span>
          </div>
          <div class="help-adapter-desc">{{ a.description || '—' }}</div>
          <div class="help-adapter-meta">
            <span class="help-adapter-label">凭证</span>
            {{ credentialLabels(a) }}
          </div>
          <div class="help-adapter-meta">
            <span class="help-adapter-label">能力</span>
            {{ capabilityText(a) }}
          </div>
        </div>
        <a-empty v-if="!adapters.length" description="暂时没有可用适配器" />
      </div>

      <a-alert type="info" class="mt16">
        回调地址按账户生成，不要多个账户共用一个地址；否则回调无法区分是哪个账户的订单。
      </a-alert>
    </a-modal>

    <!-- 新增 / 编辑弹窗 -->
    <a-modal
      v-model:visible="editVisible"
      :title="form.id ? `编辑账户 ${form.name}` : '新增渠道账户'"
      :mask-closable="false"
      :esc-to-close="false"
      @before-ok="submit"
      :width="620"
    >
      <a-form :model="form" layout="vertical">
        <a-form-item label="上游适配器" required field="code" :extra="adapterDesc">
          <a-select
            v-model="form.code"
            :options="adapterOptions"
            placeholder="选择上游"
            :disabled="!!form.id"
            @change="onAdapterChange"
          />
        </a-form-item>
        <a-form-item label="账户名称" required field="name" extra="区分同上游的不同账户，如「卡业联盟-主账户」">
          <a-input v-model="form.name" placeholder="如：卡业联盟-主账户" :max-length="50" show-word-limit />
        </a-form-item>

        <template v-if="currentSchema.length">
          <a-divider orientation="left">对接凭证</a-divider>
          <a-form-item
            v-for="f in currentSchema"
            :key="f.key"
            :label="f.label"
            :required="!!f.required"
            :extra="credentialHelp(f)"
          >
            <a-select
              v-if="f.type === 'select'"
              v-model="form.credentials[f.key]"
              :options="f.options || []"
              allow-clear
            />
            <a-textarea
              v-else-if="f.type === 'textarea'"
              v-model="form.credentials[f.key]"
              :auto-size="{ minRows: 2, maxRows: 4 }"
              :placeholder="credentialPlaceholder(f)"
            />
            <a-input-number
              v-else-if="f.type === 'number'"
              v-model="form.credentials[f.key]"
              style="width: 100%"
            />
            <a-input-password
              v-else-if="f.type === 'password'"
              v-model="form.credentials[f.key]"
              :placeholder="credentialPlaceholder(f)"
              allow-clear
            />
            <a-input
              v-else
              v-model="form.credentials[f.key]"
              :placeholder="credentialPlaceholder(f)"
              allow-clear
            />
          </a-form-item>
        </template>

        <a-form-item v-if="form.id" label="订单回调地址（已生成，提交给上游）">
          <div class="cb-cell">
            <a-input :model-value="form.callback_url || '—'" readonly class="mono" />
            <a-button size="small" @click="copyText(form.callback_url ? fullCallback(form.callback_url) : '')">复制</a-button>
            <a-button size="small" status="warning" @click="rotateCallback(form)">轮换</a-button>
          </div>
        </a-form-item>
        <a-form-item v-if="form.id && form.product_callback_url" label="商品上下架回调地址（提交给上游）">
          <div class="cb-cell">
            <a-input :model-value="form.product_callback_url" readonly class="mono" />
            <a-button size="small" @click="copyText(fullCallback(form.product_callback_url))">复制</a-button>
          </div>
        </a-form-item>
        <a-form-item v-else label="回调地址">
          <div class="cb-hint">
            <icon-info-circle />
            <span>保存后自动生成本账户专属回调地址，无需手填；生成后请复制提交给上游</span>
          </div>
        </a-form-item>

        <a-form-item v-if="currentAdapter" label="商品自动同步">
          <div v-if="!currentAdapterHasCatalog" class="sync-hint">
            <icon-info-circle />
            <span>该适配器没有上游商品列表接口，不支持商品自动同步与同步下架</span>
          </div>
          <div v-else class="sync-form-block">
            <div class="sync-form-row">
              <a-switch
                v-model="form.auto_publish"
                :disabled="!perm.has('channel.write')"
                @change="onFormAutoPublishChange"
              />
              <div>
                <div class="sync-form-title">自动上架</div>
                <div class="cell-sub">每天定时拉取上游在售商品，本地没有的自动导入并上架；关闭时只做下架对账</div>
              </div>
            </div>
            <div class="sync-form-row">
              <a-switch
                v-model="form.auto_restore"
                :disabled="!perm.has('channel.write') || !form.auto_publish"
              />
              <div>
                <div class="sync-form-title">是否恢复上架</div>
                <div class="cell-sub">上游重新在售后，自动恢复之前被系统自动下架的商品；人工下架的商品不会恢复</div>
              </div>
            </div>
            <div class="cell-sub sync-form-tip">自动下架对账始终执行，不受以上开关影响。</div>
          </div>
        </a-form-item>

        <a-form-item label="状态" field="status">
          <a-radio-group v-model="form.status">
            <a-radio :value="1">启用</a-radio>
            <a-radio :value="0">停用</a-radio>
          </a-radio-group>
        </a-form-item>
      </a-form>
    </a-modal>

    <!-- 同步下架进度弹窗 -->
    <a-modal
      v-model:visible="syncModalVisible"
      :title="syncModalTitle"
      :width="640"
      :footer="false"
      :mask-closable="false"
    >
      <template v-if="syncTask">
        <a-alert type="info" class="mb12">
          <template v-if="syncIsOfflineMode">
            将从上游拉取当前在售商品列表，并下架本地不在在售列表中的上架商品。不会自动导入或上架商品；上游返回空列表或扫描不完整时会中止，不会下架任何商品。
          </template>
          <template v-else>
            按该渠道「自动上架 / 恢复上架」开关同步上游商品目录：自动导入并上架在售新商品，按恢复开关恢复系统自动下架的商品，并下架上游已不在售的本地商品；上游返回空列表或扫描不完整时自动中止，不会下架任何商品。
          </template>
        </a-alert>
        <div class="sync-modal-head">
          <a-tag :color="syncTaskTagColor(syncTask.status)">{{ syncTask.status_text }}</a-tag>
          <span class="cell-sub">{{ syncTask.trigger_text }} · 任务 #{{ syncTask.id }}</span>
        </div>
        <a-progress
          :percent="syncTask.progress"
          :show-text="false"
          :color="syncTaskProgressColor(syncTask.status)"
        />
        <div class="sync-modal-stats">
          <span>已扫描 {{ syncTask.scanned }}<template v-if="syncTask.total_upstream"> / {{ syncTask.total_upstream }}</template></span>
          <span v-if="!syncIsOfflineMode">导入上架 {{ syncTask.imported }}</span>
          <span v-if="!syncIsOfflineMode">恢复上架 {{ syncTask.restored }}</span>
          <span>下架 {{ syncTask.offlined }}</span>
          <span>跳过 {{ syncTask.skipped }}</span>
          <span v-if="syncTask.failed">失败 {{ syncTask.failed }}</span>
        </div>
        <div v-if="syncTask.message" class="sync-modal-msg">{{ syncTask.message }}</div>
        <div v-if="syncTask.last_error" class="sync-modal-error">{{ syncTask.last_error }}</div>
        <div v-if="!syncIsOfflineMode && syncTask.result?.imported?.length" class="sync-modal-list">
          <div class="sync-modal-list-title">导入上架商品（{{ syncTask.imported }}）</div>
          <div class="sync-modal-list-body">
            <div v-for="item in syncTask.result.imported" :key="'i' + item.id" class="sync-modal-list-row">
              <span class="cell-mono">{{ item.code }}</span>
              <span class="sync-modal-item-title">{{ item.title }}</span>
            </div>
          </div>
        </div>
        <div v-if="!syncIsOfflineMode && syncTask.result?.restored?.length" class="sync-modal-list">
          <div class="sync-modal-list-title">恢复上架商品（{{ syncTask.restored }}）</div>
          <div class="sync-modal-list-body">
            <div v-for="item in syncTask.result.restored" :key="'r' + item.id" class="sync-modal-list-row">
              <span class="cell-mono">{{ item.code }}</span>
              <span class="sync-modal-item-title">{{ item.title }}</span>
            </div>
          </div>
        </div>
        <div v-if="syncTask.result?.offlined?.length" class="sync-modal-list">
          <div class="sync-modal-list-title">已下架商品（{{ syncTask.offlined }}）</div>
          <div class="sync-modal-list-body">
            <div v-for="item in syncTask.result.offlined" :key="'o' + item.id" class="sync-modal-list-row">
              <span class="cell-mono">{{ item.code }}</span>
              <span class="sync-modal-item-title">{{ item.title }}</span>
            </div>
          </div>
        </div>
        <div class="sync-modal-footer">
          <a-button
            v-if="isSyncActive(syncTask)"
            status="danger"
            :loading="syncCanceling"
            @click="cancelSyncTask"
          >取消任务</a-button>
          <a-button type="primary" @click="syncModalVisible = false">关闭</a-button>
        </div>
      </template>
      <a-empty v-else description="暂无同步任务" />
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue';
  import { useRoute } from 'vue-router';
  import { Message, Modal } from '@arco-design/web-vue';
  import usePermission from '@/hooks/permission';
  import {
    IconApps, IconCheckCircle, IconCloseCircle, IconExclamationCircle,
    IconFile, IconStorage,
  } from '@arco-design/web-vue/es/icon';
  import {
    getChannels, saveChannel, deleteChannel, testChannel, setChannelStatus,
    rotateChannelToken, saveChannelSyncConfig, startChannelOfflineSync,
    getChannelSyncTask, cancelChannelSyncTask,
    ChannelRow, ChannelAdapter, CredentialField, ProductSyncTask,
  } from '@/api/channel';

  const perm = usePermission();
  const route = useRoute();

  const list = ref<ChannelRow[]>([]);
  const stats = ref<Record<string, number>>({});
  const loading = ref(true);
  const loadError = ref('');
  const testingId = ref(0);
  const statusChanging = ref(0);
  const editVisible = ref(false);
  const helpVisible = ref(false);
  const adapters = ref<ChannelAdapter[]>([]);
  const siteBase = ref('');
  const domain = () => siteBase.value || window.location.origin;
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const form = ref<any>({ status: 1, code: undefined, credentials: {}, auto_publish: false, auto_restore: false });

  // 商品同步：渠道级开关 + 手动同步下架
  const syncSaving = ref(0);
  const syncingId = ref(0);
  const syncModalVisible = ref(false);
  const syncModalChannel = ref<ChannelRow | null>(null);
  const syncTask = ref<ProductSyncTask | null>(null);
  const syncCanceling = ref(false);
  let syncPollTimer: ReturnType<typeof setTimeout> | null = null;

  // 筛选
  const query = reactive<Record<string, any>>({
    keyword: '',
    adapter: undefined,
    status: undefined,
  });

  const adapterOptions = computed(() =>
    adapters.value.map((a) => ({ label: a.name, value: a.code }))
  );

  const queryItems = computed(() => [
    { field: 'keyword', label: '账户/编码', type: 'input' as const, placeholder: '账户名称 / 渠道编码' },
    { field: 'adapter', label: '上游适配器', type: 'select' as const, options: adapterOptions.value },
    {
      field: 'status',
      label: '状态',
      type: 'select' as const,
      options: [{ label: '启用', value: 1 }, { label: '停用', value: 0 }],
    },
  ]);

  const resetQuery = () => {
    query.keyword = '';
    query.adapter = undefined;
    query.status = undefined;
    load();
  };

  const currentAdapter = computed(() =>
    adapters.value.find((a) => a.code === form.value.code)
  );
  const currentSchema = computed<CredentialField[]>(() => currentAdapter.value?.credentials ?? []);
  const adapterDesc = computed(() => currentAdapter.value?.description ?? '');
  const currentAdapterHasCatalog = computed(() => !!currentAdapter.value?.capabilities?.catalog);

  /** 接入说明弹窗：凭证/能力摘要 */
  const capabilityLabels: Record<string, string> = {
    catalog: '商品拉取',
    numbers: '选号',
    submit: '提单',
    callback_order: '订单回调',
    callback_product: '商品回调',
    query: '查单',
    photos_resend: '补传照片',
    product_sync: '商品同步',
  };
  const credentialLabels = (a: ChannelAdapter) =>
    (a.credentials ?? [])
      .map((c) => c.label + (c.required ? '（必填）' : ''))
      .join('、') || '—';
  const capabilityText = (a: ChannelAdapter) =>
    Object.entries(a.capabilities ?? {})
      .filter(([k, v]) => v === true && capabilityLabels[k])
      .map(([k]) => capabilityLabels[k])
      .join(' / ') || '—';

  /** 前端筛选（数据量小，无需走接口） */
  const filteredList = computed(() => {
    const kw = String(query.keyword || '').trim().toLowerCase();
    return list.value.filter((r) => {
      if (kw && !(r.name.toLowerCase().includes(kw) || r.code.toLowerCase().includes(kw))) {
        return false;
      }
      if (query.adapter && r.code !== query.adapter) {
        return false;
      }
      if (query.status !== undefined && query.status !== null && query.status !== '' && r.status !== query.status) {
        return false;
      }
      return true;
    });
  });

  const statCards = computed(() => [
    { label: '渠道账户', value: stats.value.total ?? 0, icon: IconApps, bg: 'rgba(var(--arcoblue-6), .1)', color: 'rgb(var(--arcoblue-6))' },
    { label: '已启用', value: stats.value.enabled ?? 0, icon: IconCheckCircle, bg: 'rgba(var(--green-6), .1)', color: 'rgb(var(--green-6))' },
    { label: '已停用', value: stats.value.disabled ?? 0, icon: IconCloseCircle, bg: 'var(--color-fill-2)', color: 'var(--color-text-2)' },
    { label: '凭证待补全', value: stats.value.not_ready ?? 0, icon: IconExclamationCircle, bg: 'rgba(var(--orange-6), .1)', color: 'rgb(var(--orange-6))' },
    { label: '关联产品', value: stats.value.products ?? 0, icon: IconFile, bg: 'rgba(var(--purple-6), .1)', color: 'rgb(var(--purple-6))' },
    { label: '关联订单', value: stats.value.orders ?? 0, icon: IconStorage, bg: 'rgba(var(--cyan-6), .1)', color: 'rgb(var(--cyan-6))' },
  ]);

  // 新增适配器时务必在这里登记颜色，避免落到 gray 与已有渠道撞色
  const ADAPTER_COLORS: Record<string, string> = {
    kaye: 'arcoblue',
    guangmeng: 'purple',
    haoyi: 'green',
    gantanhao: 'orange',
    haoka172: 'cyan',
    jituan: 'magenta',
    yunhaoka: 'gold',
    tianhaocheng: 'pinkpurple',
    haokeyun: 'red',
    haoteam: 'lime',
    haomazhijia: 'blue',
  };
  const adapterColor = (code: string) => ADAPTER_COLORS[code] ?? 'gray';

  /** 能力徽标（只列核心能力，SKU 等子能力不单独展示） */
  const CAP_LABELS: Array<[string, string]> = [
    ['catalog', '商品'], ['numbers', '选号'], ['submit', '下单'],
    ['callback_order', '回调'], ['query', '查单'], ['photos_resend', '补照'],
  ];
  const capList = (record: ChannelRow): string[] =>
    CAP_LABELS.filter(([key]) => !!record.capabilities?.[key]).map(([, label]) => label);

  const fullCallback = (url: string) => `${domain()}${url}`;

  /** 已填写的凭证项数 */
  const readyCount = (record: ChannelRow) => {
    const schema = record.schema || [];
    if (!schema.length) return 0;
    let n = 0;
    schema.forEach((f) => {
      if ((record.credentials_masked?.[f.key] ?? '') !== '') n += 1;
    });
    return n;
  };

  const credentialHelp = (f: CredentialField) => {
    if (form.value.id && f.secret) {
      return '留空表示不修改已保存的值';
    }
    return f.hint || '';
  };

  const credentialPlaceholder = (f: CredentialField) => {
    if (f.type === 'password' && form.value.id && form.value.credentials?.[`${f.key}_set`]) {
      return '已配置，留空表示不修改';
    }
    if (f.required) {
      return `请输入${f.label}`;
    }
    return f.hint ? '' : `选填${f.label}`;
  };

  const copyText = async (text: string) => {
    if (!text) return;
    try {
      await navigator.clipboard.writeText(text);
      Message.success('已复制');
    } catch {
      const ta = document.createElement('textarea');
      ta.value = text;
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
      Message.success('已复制');
    }
  };
  const copyCallback = (row: ChannelRow) => {
    if (row.callback_url) copyText(fullCallback(row.callback_url));
  };
  const copyProductCallback = (row: ChannelRow) => {
    if (row.product_callback_url) copyText(fullCallback(row.product_callback_url));
  };
  const rotateCallback = (row: Pick<ChannelRow, 'id'>) => {
    Modal.confirm({
      title: '轮换回调 token',
      content: '旧回调地址会立即失效，需要到上游重新配置新地址。确定继续？',
      okText: '确定轮换',
      cancelText: '取消',
      onOk: async () => {
        const res = await rotateChannelToken(row.id);
        Message.success(res.data?.msg || '回调地址已轮换');
        await load();
      },
    });
  };

  const onAdapterChange = () => {
    const creds: Record<string, any> = {};
    currentSchema.value.forEach((f) => {
      creds[f.key] = f.default ?? '';
    });
    (form.value as any).credentials = creds;
    if (!currentAdapterHasCatalog.value) {
      form.value.auto_publish = false;
      form.value.auto_restore = false;
    }
  };

  const onFormAutoPublishChange = (v: any) => {
    if (!v) form.value.auto_restore = false;
  };

  const load = async () => {
    loading.value = true;
    loadError.value = '';
    try {
      const res = await getChannels();
      list.value = res.data.list ?? [];
      adapters.value = res.data.adapters ?? [];
      stats.value = (res.data as any).stats ?? {};
    } catch (e: any) {
      loadError.value = e?.message || '加载失败，请稍后重试';
      list.value = [];
    } finally {
      loading.value = false;
    }
  };

  const openEdit = (row?: ChannelRow) => {
    if (row) {
      const creds: Record<string, any> = {};
      (row.schema || []).forEach((f) => {
        creds[f.key] = f.secret ? '' : (row.credentials_masked?.[f.key] ?? '');
        if (f.secret && row.credentials_masked?.[`${f.key}_set`]) {
          creds[`${f.key}_set`] = true;
        }
      });
      form.value = {
        ...row,
        credentials: creds,
        auto_publish: row.auto_publish === 1,
        auto_restore: row.auto_restore === 1,
      };
    } else {
      const first = adapters.value[0];
      const creds: Record<string, any> = {};
      (first?.credentials ?? []).forEach((f) => { creds[f.key] = f.default ?? ''; });
      form.value = {
        status: 1, code: first?.code, name: '',
        credentials: creds,
        auto_publish: false,
        auto_restore: false,
      };
    }
    editVisible.value = true;
  };

  const submit = async () => {
    if (!form.value.code) {
      Message.error('请选择上游适配器');
      return false;
    }
    if (!form.value.name) {
      Message.error('请填写账户名称');
      return false;
    }
    for (const f of currentSchema.value) {
      if (!f.required) continue;
      const v = form.value.credentials?.[f.key];
      const alreadySet = form.value.id && form.value.credentials?.[`${f.key}_set`];
      if ((v === undefined || v === null || v === '') && !alreadySet) {
        Message.error(`请填写${f.label}`);
        return false;
      }
    }
    try {
      const creds: Record<string, any> = {};
      Object.entries(form.value.credentials || {}).forEach(([k, v]) => {
        if (!k.endsWith('_set')) creds[k] = v;
      });
      const res = await saveChannel({ ...form.value, credentials: creds });
      Message.success('保存成功');
      editVisible.value = false;
      await load();
      if (!form.value.id && res.data?.callback_url) {
        const extra = res.data.product_callback_url
          ? `；商品回调：${fullCallback(res.data.product_callback_url)}` : '';
        Message.info({ content: `回调地址已生成：${fullCallback(res.data.callback_url)}${extra}`, duration: 8000 });
      }
      return true;
    } catch {
      return false;
    }
  };

  /** 列表内开关直接启用/停用 */
  const toggleStatus = async (row: ChannelRow, on: any) => {
    const next = on ? 1 : 0;
    statusChanging.value = row.id;
    try {
      await setChannelStatus(row.id, next);
      Message.success(next === 1 ? '已启用' : '已停用');
      await load();
    } catch {
      /* interceptor 已提示 */
    } finally {
      statusChanging.value = 0;
    }
  };

  // ----- 商品同步 -----
  const isSyncActive = (task?: ProductSyncTask | null) =>
    !!task && [0, 1].includes(Number(task.status));
  const syncTaskTagColor = (status: number) =>
    ({ 0: 'arcoblue', 1: 'arcoblue', 2: 'green', 3: 'red', 4: 'gray' } as Record<number, string>)[status] ?? 'gray';
  const syncTaskProgressColor = (status: number) => {
    if (status === 2) return 'rgb(var(--green-6))';
    if (status === 3) return 'rgb(var(--red-6))';
    if (status === 4) return 'var(--color-text-3)';
    return 'rgb(var(--arcoblue-6))';
  };
  const syncLastLabel = (task: ProductSyncTask) => {
    if (isSyncActive(task)) return `同步中 ${task.progress}%`;
    if (Number(task.status) === 2) {
      const parts: string[] = [];
      if (task.imported > 0) parts.push(`导入 ${task.imported}`);
      if (task.restored > 0) parts.push(`恢复 ${task.restored}`);
      if (task.offlined > 0) parts.push(`下架 ${task.offlined}`);
      if (parts.length) return parts.join(' · ');
      return task.mode === 'offline' ? '无可下架' : '无变化';
    }
    if (Number(task.status) === 3) return '失败';
    return '已取消';
  };
  const syncLastTitle = (task: ProductSyncTask) =>
    `${task.status_text} · ${task.trigger_text} · ${task.message || task.last_error || ''}`;
  const syncStatsTitle = (record: ChannelRow) => {
    const task = record.last_sync_task;
    const base = `本地产品：总 ${record.product_count}，上架 ${record.on_sale_count ?? 0}，下架 ${record.off_sale_count ?? 0}${(record.draft_count ?? 0) > 0 ? `，草稿 ${record.draft_count}` : ''}`;
    return task ? `${base}\n最近同步（${task.trigger_text}）：${task.status_text}${task.message ? '，' + task.message : ''}` : base;
  };
  const syncIsOfflineMode = computed(() => (syncTask.value?.mode ?? 'offline') === 'offline');
  const syncModalTitle = computed(() => {
    const name = syncModalChannel.value?.name ? ` · ${syncModalChannel.value.name}` : '';
    return syncIsOfflineMode.value ? `同步下架${name}` : `商品同步${name}`;
  });

  const toggleSyncSwitch = async (row: ChannelRow, field: 'auto_publish' | 'auto_restore', on: any) => {
    if (!perm.has('channel.write')) return;
    let nextPublish = field === 'auto_publish' ? (on ? 1 : 0) : (row.auto_publish === 1 ? 1 : 0);
    let nextRestore = field === 'auto_restore' ? (on ? 1 : 0) : (row.auto_restore === 1 ? 1 : 0);
    if (field === 'auto_restore' && nextPublish !== 1) {
      Message.warning('请先开启自动上架');
      return;
    }
    if (nextPublish !== 1) nextRestore = 0;
    syncSaving.value = row.id;
    try {
      await saveChannelSyncConfig(row.id, nextPublish === 1, nextRestore === 1);
      if (field === 'auto_publish') {
        Message.success(nextPublish === 1
          ? (nextRestore === 1 ? '已开启自动上架与恢复上架' : '已开启自动上架')
          : '已关闭自动上架');
      } else {
        Message.success(nextRestore === 1 ? '已开启恢复上架' : '已关闭恢复上架');
      }
      await load();
    } catch {
      /* interceptor 已提示 */
    } finally {
      syncSaving.value = 0;
    }
  };

  const stopSyncPolling = () => {
    if (syncPollTimer !== null) {
      clearTimeout(syncPollTimer);
      syncPollTimer = null;
    }
  };

  const startSyncPolling = () => {
    stopSyncPolling();
    const taskId = syncTask.value?.id;
    if (!taskId) return;
    const tick = async () => {
      if (!syncModalVisible.value || !syncTask.value || syncTask.value.id !== taskId) return;
      try {
        const res = await getChannelSyncTask({ id: taskId });
        const t = res.data.task;
        if (t) {
          syncTask.value = t;
          const row = list.value.find((r) => r.id === t.channel_id);
          if (row) row.last_sync_task = t;
        }
        if (syncTask.value && isSyncActive(syncTask.value)) {
          syncPollTimer = setTimeout(tick, 2000);
        } else {
          await load();
        }
      } catch {
        syncPollTimer = setTimeout(tick, 4000);
      }
    };
    syncPollTimer = setTimeout(tick, 800);
  };

  const openSyncModal = (row: ChannelRow, task: ProductSyncTask) => {
    syncModalChannel.value = row;
    syncTask.value = { ...task };
    syncModalVisible.value = true;
    stopSyncPolling();
    if (isSyncActive(task)) startSyncPolling();
  };

  const openOfflineSync = (row: ChannelRow) => {
    if (row.status !== 1) {
      Message.warning('请先启用渠道账户');
      return;
    }
    if (!row.credentials_ready) {
      Message.warning('请先补全渠道凭证');
      return;
    }
    if (isSyncActive(row.last_sync_task) && row.last_sync_task) {
      openSyncModal(row, row.last_sync_task);
      return;
    }
    Modal.confirm({
      title: `同步下架 · ${row.name}`,
      content: '将从上游拉取当前在售商品列表，并下架本地不在在售列表中的上架商品。不会自动导入或上架商品；上游返回空列表或扫描不完整时会中止，不会下架任何商品。',
      okText: '开始同步',
      cancelText: '取消',
      onOk: async () => {
        syncingId.value = row.id;
        try {
          const res = await startChannelOfflineSync(row.id);
          const task = res.data.task;
          row.last_sync_task = task;
          Message.success('同步下架任务已开始');
          openSyncModal(row, task);
          return true;
        } catch {
          return false;
        } finally {
          syncingId.value = 0;
        }
      },
    });
  };

  const cancelSyncTask = () => {
    if (!syncTask.value || !isSyncActive(syncTask.value)) return;
    const taskId = syncTask.value.id;
    Modal.confirm({
      title: '取消同步任务',
      content: '取消后任务会停止，且不会执行任何下架操作。确定取消？',
      okText: '确定取消',
      cancelText: '继续等待',
      onOk: async () => {
        syncCanceling.value = true;
        try {
          const res = await cancelChannelSyncTask(taskId);
          const t = res.data.task;
          syncTask.value = t;
          const row = list.value.find((r) => r.id === t.channel_id);
          if (row) row.last_sync_task = t;
          stopSyncPolling();
          Message.success('已取消同步任务');
        } catch {
          /* interceptor 已提示 */
        } finally {
          syncCanceling.value = false;
        }
      },
    });
  };

  watch(syncModalVisible, (visible) => {
    if (!visible) stopSyncPolling();
  });

  const test = async (row: ChannelRow) => {
    testingId.value = row.id;
    try {
      const res = await testChannel(row.id);
      if (res.data.ok) Message.success(res.data.msg);
      else Message.error(res.data.msg);
    } finally {
      testingId.value = 0;
    }
  };

  const remove = async (row: ChannelRow) => {
    try {
      await deleteChannel(row.id);
      Message.success('已删除');
      await load();
    } catch {
      /* interceptor 已提示 */
    }
  };

  const loadSiteBase = async () => {
    try {
      const r = await fetch('/admin/setting/brand');
      const j = await r.json();
      if (j?.data?.site_url) siteBase.value = String(j.data.site_url).replace(/\/+$/, '');
    } catch {
      /* 忽略，回退当前域名 */
    }
  };

  onMounted(async () => {
    // 全局搜索深链：/channels/list?keyword=...
    if (route.query.keyword) query.keyword = String(route.query.keyword);
    await Promise.all([load(), loadSiteBase()]);
  });

  watch(
    () => route.query.keyword,
    (v) => {
      query.keyword = v ? String(v) : '';
    }
  );
</script>

<script lang="ts">
  export default { name: 'ChannelList' };
</script>

<style scoped lang="less">
  // ===== 统计卡 =====
  .stat-row {
    margin-bottom: 16px;
  }

  .stat-card {
    :deep(.arco-card-body) {
      padding: 16px !important;
    }
  }

  .stat-body {
    display: flex;
    align-items: center;
    gap: 12px;
  }

  .stat-icon {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    width: 40px;
    height: 40px;
    font-size: 19px;
    border-radius: 10px;
  }

  .stat-meta {
    min-width: 0;
  }

  .stat-value {
    font-weight: 600;
    font-size: 22px;
    line-height: 28px;
    letter-spacing: -0.3px;
  }

  .stat-label {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    white-space: nowrap;
  }

  // ===== 工具栏 =====
  .toolbar {
    margin-bottom: 16px;
  }

  .toolbar-right {
    display: flex;
    align-items: center;
    justify-content: flex-end;
  }

  .hint {
    margin-right: 12px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .action-icon {
    display: flex;
    padding: 4px;
    cursor: pointer;

    &:hover {
      color: rgb(var(--arcoblue-6));
    }
  }

  .ml4 {
    margin-left: 4px;
  }

  .ml12 {
    margin-left: 12px;
  }

  // ===== 单元格 =====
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

  .cell-unit {
    color: var(--color-text-3);
    font-size: 11px;
    font-weight: normal;
  }

  .cell-num {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 14px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  }

  .cell-id {
    color: var(--color-text-3);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11px;
  }

  .cell-warn {
    color: rgb(var(--orange-6));
    font-size: 12px;
  }

  .cell-dim {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 12px;
  }

  .nowrap {
    white-space: nowrap;
  }

  // 凭证
  .cred-status {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 4px;
  }

  .cred-count {
    color: var(--color-text-3);
    font-size: 11px;
  }

  .cred-row {
    display: flex;
    gap: 8px;
    align-items: baseline;
    line-height: 19px;
  }

  .cred-label {
    flex-shrink: 0;
    width: 100px;
    color: var(--color-text-3);
    font-size: 12px;
    white-space: nowrap;
  }

  .cred-val {
    min-width: 0;
    overflow: hidden;
    color: var(--color-text-2);
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .cred-more {
    margin-top: 2px;
    font-size: 12px;
  }

  // 回调地址
  .cb-cell {
    display: flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
  }

  .cap-count {
    margin-top: 4px;
    cursor: help;
  }

  .cb-kind {
    flex-shrink: 0;
    padding: 0 5px;
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 16px;
    background: var(--color-fill-2);
    border-radius: 3px;

    &.is-product {
      color: rgb(var(--orange-6));
      background: rgba(var(--orange-6), 0.1);
    }
  }

  .cb-url {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    color: var(--color-text-2);
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .cb-hint {
    display: flex;
    align-items: flex-start;
    gap: 6px;
    padding: 8px 12px;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.6;
    background: var(--color-fill-1);
    border-radius: 4px;
  }

  // 操作按钮（彩色胶囊）
  .op-btn {
    height: 26px;
    padding: 0 8px;
    color: rgb(var(--arcoblue-6)) !important;
    font-size: 13px;
    line-height: 26px;
    background: rgba(var(--arcoblue-6), 0.09) !important;
    border: none !important;
    border-radius: 4px;

    &:hover {
      background: rgba(var(--arcoblue-6), 0.16) !important;
    }
  }

  .op-green {
    color: rgb(var(--green-6)) !important;
    background: rgba(var(--green-6), 0.09) !important;

    &:hover {
      background: rgba(var(--green-6), 0.16) !important;
    }
  }

  .op-danger-btn {
    color: rgb(var(--red-6)) !important;
    background: rgba(var(--red-6), 0.09) !important;

    &:hover {
      background: rgba(var(--red-6), 0.16) !important;
    }
  }

  // 接入说明弹窗
  .help-intro {
    padding: 10px 12px;
    margin-bottom: 16px;
    color: var(--color-text-2);
    font-size: 13px;
    line-height: 1.7;
    background: var(--color-fill-1);
    border-radius: 6px;
  }

  .help-section-title {
    margin: 18px 0 10px;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 14px;
  }

  .help-steps {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  .help-step {
    display: flex;
    gap: 10px;
    align-items: flex-start;
  }

  .help-step-no {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 22px;
    height: 22px;
    flex: 0 0 22px;
    margin-top: 1px;
    color: #fff;
    font-weight: 600;
    font-size: 12px;
    background: rgb(var(--arcoblue-6));
    border-radius: 50%;
  }

  .help-step-title {
    color: var(--color-text-1);
    font-weight: 500;
    font-size: 13px;
  }

  .help-step-desc {
    margin-top: 2px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 1.7;
  }

  .help-adapters {
    display: flex;
    flex-direction: column;
    gap: 8px;
    max-height: 300px;
    overflow-y: auto;
    padding-right: 4px;
  }

  .help-adapters > * {
    flex: 0 0 auto;
  }

  .help-adapter {
    padding: 10px 12px;
    background: var(--color-fill-1);
    border-radius: 6px;
  }

  .help-adapter-head {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .help-adapter-desc {
    margin-top: 4px;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.6;
  }

  .help-adapter-meta {
    margin-top: 4px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 1.6;
  }

  .help-adapter-label {
    display: inline-block;
    min-width: 32px;
    margin-right: 6px;
    color: var(--color-text-2);
  }

  .mt16 {
    margin-top: 16px;
  }

  // ===== 商品同步 =====
  .sync-cell {
    display: flex;
    flex-direction: column;
    gap: 4px;
    align-items: center;
  }

  .sync-line {
    display: flex;
    align-items: center;
    justify-content: space-between;
    width: 100%;
    max-width: 150px;
    gap: 8px;
  }

  .sync-label {
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 20px;
    white-space: nowrap;
  }

  .sync-actions {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    margin-top: 2px;
    flex-wrap: wrap;
  }

  .sync-offline-btn {
    padding: 0 8px;
  }

  .sync-last {
    display: inline-block;
    max-width: 170px;
    overflow: hidden;
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 18px;
    white-space: nowrap;
    text-overflow: ellipsis;
    cursor: help;

    &.is-error {
      color: rgb(var(--red-6));
    }
  }

  .sync-stats {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;
    gap: 2px 4px;
    padding: 0 2px;
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 17px;
    white-space: nowrap;
    cursor: help;

    .is-on {
      color: rgb(var(--green-6));
    }

    .is-off {
      color: rgb(var(--orange-6));
    }
  }

  .sync-dot {
    color: var(--color-text-4);
  }

  .sync-hint {
    display: flex;
    align-items: center;
    gap: 6px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 1.6;
  }

  .sync-form-block {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 10px 12px;
    background: var(--color-fill-1);
    border-radius: 6px;
  }

  .sync-form-row {
    display: flex;
    align-items: flex-start;
    gap: 10px;

    > :first-child {
      flex: 0 0 auto;
      margin-top: 2px;
    }
  }

  .sync-form-title {
    color: var(--color-text-1);
    font-size: 13px;
    font-weight: 500;
    line-height: 20px;
  }

  .sync-form-tip {
    padding-top: 2px;
  }

  .sync-modal-head {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 10px;
  }

  .sync-modal-stats {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 10px;
    color: var(--color-text-2);
    font-size: 12px;
  }

  .sync-modal-msg {
    margin-top: 8px;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.6;
  }

  .sync-modal-error {
    margin-top: 6px;
    color: rgb(var(--red-6));
    font-size: 12px;
    line-height: 1.6;
    word-break: break-all;
  }

  .sync-modal-list {
    margin-top: 12px;
    border: 1px solid var(--color-border-2);
    border-radius: 6px;
    overflow: hidden;
  }

  .sync-modal-list-title {
    padding: 8px 12px;
    color: var(--color-text-1);
    font-size: 12px;
    font-weight: 500;
    background: var(--color-fill-1);
  }

  .sync-modal-list-body {
    max-height: 120px;
    overflow-y: auto;
    padding: 4px 12px;
  }

  .sync-modal-list-row {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 5px 0;
    font-size: 12px;
    border-bottom: 1px solid var(--color-border-1);

    &:last-child {
      border-bottom: none;
    }
  }

  .sync-modal-item-title {
    color: var(--color-text-2);
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .sync-modal-footer {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 16px;
  }
</style>
