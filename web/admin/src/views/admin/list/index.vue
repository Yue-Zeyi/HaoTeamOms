<template>
  <div class="container">
    <Breadcrumb :items="['menu.admin']" />

    <!-- 运营概览 -->
    <a-row :gutter="16" class="stat-row">
      <a-col :xs="12" :sm="8" :md="6" v-for="s in statCards" :key="s.label">
        <a-card class="stat-card" :bordered="false">
          <div class="stat-body">
            <div class="stat-icon" :style="{ background: s.bg, color: s.color }">
              <component :is="s.icon" />
            </div>
            <div class="stat-meta">
              <div class="stat-value" :style="{ color: s.valueColor || undefined }">{{ s.value }}</div>
              <div class="stat-label">{{ s.label }}</div>
            </div>
          </div>
        </a-card>
      </a-col>
    </a-row>

    <a-card class="general-card" :bordered="false">
      <QueryFilter :model="queryForm" :items="queryItems" @search="onSearch" @reset="resetQuery" />
      <a-divider style="margin: 4px 0 12px 0" />

      <a-row class="toolbar" align="center">
        <a-col :span="12">
          <a-space>
            <a-button v-if="perm.has('admin.write')" type="primary" @click="openCreate">
              <template #icon><icon-plus /></template>
              新增账户
            </a-button>
          </a-space>
        </a-col>
        <a-col :span="12" class="toolbar-right">
          <span class="hint">按账户直接分配权限，超管拥有全部权限</span>
          <a-tooltip content="刷新">
            <div class="action-icon ml12" @click="load"><icon-refresh :size="18" /></div>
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
        :pagination="{ total, current: page, pageSize, showTotal: true }"
        :bordered="false"
        row-key="id"
        :scroll="{ x: 1280 }"
        @page-change="onPageChange"
      >
        <template #columns>
          <a-table-column title="账户" :width="130" fixed="left">
            <template #cell="{ record }">
              <div class="user-cell">
                <span class="avatar">{{ (record.name || record.username).slice(0, 1) }}</span>
                <div class="user-info">
                  <div class="cell-title">{{ record.name || '—' }}</div>
                  <div class="cell-sub">@{{ record.username }}</div>
                </div>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="身份" :width="80">
            <template #cell="{ record }">
              <a-tag v-if="record.is_super" color="orange" size="small">超级管理员</a-tag>
              <a-tag v-else color="gray" size="small">普通账户</a-tag>
            </template>
          </a-table-column>

          <a-table-column title="企业微信" :width="110">
            <template #cell="{ record }">
              <div v-if="record.wecom_userid" class="wecom-cell">
                <div class="cell-title">{{ record.wecom_name || record.wecom_userid }}</div>
                <div class="cell-sub">
                  <a-tag v-if="record.wecom_status === 2" color="red" size="small">已失效</a-tag>
                  <a-tag v-else color="green" size="small">已绑定</a-tag>
                </div>
              </div>
              <span v-else class="cell-sub">未绑定</span>
            </template>
          </a-table-column>

          <a-table-column title="店铺链接" :width="130">
            <template #cell="{ record }">
              <div v-if="record.shop_code" class="shop-cell">
                <span class="code-chip">{{ record.shop_code }}</span>
                <button class="copy-mini" @click="copyShopLink(record)">
                  <icon-copy /> 复制
                </button>
                <button class="copy-mini poster-mini" @click="openShopPoster(record)">
                  海报
                </button>
              </div>
              <span v-else class="cell-sub">—</span>
            </template>
          </a-table-column>

          <a-table-column title="权限" :width="140">
            <template #cell="{ record }">
              <div v-if="record.is_super" class="perm-all">全部权限（{{ permTotal }} 项）</div>
              <div v-else-if="record.perm_count === 0" class="perm-none">未分配权限</div>
              <div v-else class="perm-wrap">
                <a-tag v-for="p in permTags(record)" :key="p.code" size="small" :color="p.high ? 'red' : 'arcoblue'">
                  {{ p.label }}
                </a-tag>
                <a-link v-if="record.perm_count > 2" @click="showPerms(record)">+{{ record.perm_count - 2 }}</a-link>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="运营数据" :width="145">
            <template #cell="{ record }">
              <div class="ops-cell">
                <div class="ops-line">
                  <span class="ops-label">累计</span>
                  <b class="ops-num">{{ record.order_count }}</b><span class="ops-unit">单</span>
                  <span v-if="perm.has('order.commission_view')" class="ops-price">¥{{ numText(record.commission_total) }}</span>
                </div>
                <div class="ops-line">
                  <span class="ops-label">本月</span>
                  <b class="ops-num">{{ record.month_orders }}</b><span class="ops-unit">单</span>
                  <span v-if="perm.has('order.commission_view')" class="ops-price">¥{{ numText(record.month_commission) }}</span>
                </div>
                <div class="ops-sub">客户 {{ record.customer_count }} · 渠道 {{ record.channel_count }}</div>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="工作进度" :width="135">
            <template #cell="{ record }">
              <div class="work-progress">
                <div class="wp-main"><b>{{ record.follow_pending }}</b> 待跟进 · <b>{{ record.follow_done }}</b> 已完成</div>
                <div class="wp-sub">
                  共 {{ record.follow_total }} 个任务
                  <span v-if="record.follow_overdue" class="wp-overdue">· 逾期 {{ record.follow_overdue }}</span>
                </div>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="状态" :width="60" align="center">
            <template #cell="{ record }">
              <a-switch
                v-if="perm.has('admin.write')"
                :model-value="record.status === 1"
                :disabled="record.id === myId"
                size="small"
                @change="(v: string | number | boolean) => toggleStatus(record, Boolean(v))"
              />
              <a-tag v-else :color="record.status === 1 ? 'green' : 'gray'" size="small">
                {{ record.status === 1 ? '启用' : '停用' }}
              </a-tag>
            </template>
          </a-table-column>

          <a-table-column title="最后登录" :width="150">
            <template #cell="{ record }">
              <div v-if="record.last_login_at">
                <div class="cell-title">{{ shortTime(record.last_login_at) }}</div>
                <div class="cell-sub">{{ record.last_login_ip || '—' }}</div>
              </div>
              <span v-else class="cell-sub">从未登录</span>
              <div v-if="record.locked" class="lock-row">
                <a-tag color="red" size="small">锁定 {{ record.lock_minutes }} 分钟</a-tag>
                <a-link v-if="perm.has('admin.write')" @click="unlockUser(record)">解锁</a-link>
              </div>
            </template>
          </a-table-column>

          <a-table-column title="操作" :width="200" fixed="right" align="center">
            <template #cell="{ record }">
              <a-space :size="6">
                <button class="op-btn op-green" @click="openPerformance(record)">业绩</button>
                <button v-if="perm.has('admin.write')" class="op-btn" @click="openEdit(record)">编辑</button>
                <button v-if="perm.has('admin.write')" class="op-btn op-gray" @click="openReset(record)">改密</button>
                <button
                  v-if="perm.has('admin.write')"
                  class="op-btn op-danger-btn"
                  :disabled="record.id === myId || record.order_count > 0"
                  :title="record.order_count > 0 ? '该账户有历史订单，只能禁用' : ''"
                  @click="removeUser(record)"
                >
                  删除
                </button>
              </a-space>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </a-card>

    <!-- ============ 新建/编辑抽屉 ============ -->
    <a-drawer v-model:visible="drawerVisible" :width="1040" :title="form.id ? '编辑账户' : '新增账户'" :mask-closable="false" :esc-to-close="false" unmount-on-close @cancel="drawerVisible = false">
      <a-spin :loading="detailLoading" style="width: 100%">
        <a-tabs v-model:active-key="formTab" type="line" size="large" class="account-tabs">
        <a-tab-pane key="basic" title="账号信息">
        <a-form :model="form" layout="vertical">
          <section class="form-section">
            <a-row :gutter="16">
              <a-col :span="12">
                <a-form-item label="登录名" field="username" :extra="form.id ? '登录名不可修改' : '字母开头，3-30 位字母/数字/下划线'">
                  <a-input v-model="form.username" :disabled="!!form.id" placeholder="如 zhangsan" />
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item label="显示名" field="name" required>
                  <a-input v-model="form.name" placeholder="如 张三" />
                </a-form-item>
              </a-col>
            </a-row>
            <a-form-item :label="form.id ? '重置密码（留空表示不修改）' : '初始密码'" field="password" extra="至少 8 位，需包含字母和数字">
              <a-input-password v-model="form.password" :placeholder="form.id ? '不修改请留空' : '如 abc12345'" allow-clear />
            </a-form-item>
            <a-form-item
              label="店铺标识码"
              field="shop_code"
              :extra="form.id
                ? `推广链接 https://你的域名/site/s/${form.shop_code || '...'}　修改后旧链接立即失效`
                : '留空自动生成 10 位随机码；2-16 位小写字母/数字/_/-'"
            >
              <a-input v-model="form.shop_code" placeholder="留空自动生成，如 7ej6neyxs6" :max-length="16" allow-clear>
                <template v-if="form.shop_code" #prefix>/s/</template>
              </a-input>
            </a-form-item>
            <a-row :gutter="16">
              <a-col :span="12">
                <a-form-item label="超级管理员" field="is_super">
                  <a-switch v-model="form.is_super" :disabled="isEditingSelf" />
                  <span class="switch-hint">{{ form.is_super ? '拥有全部权限，无需配置' : '按下方勾选的权限点授权' }}</span>
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item label="状态" field="status">
                  <a-switch v-model="form.status" :disabled="isEditingSelf" :checked-value="1" :unchecked-value="0" />
                  <span class="switch-hint">{{ form.status === 1 ? '启用中' : '已禁用' }}</span>
                </a-form-item>
              </a-col>
            </a-row>
            <a-form-item label="企业微信绑定">
              <div v-if="form.wecom_userid" class="wecom-bound">
                <span>{{ form.wecom_name || form.wecom_userid }}</span>
                <span class="cell-sub">{{ form.wecom_userid }}</span>
                <a-tag v-if="form.wecom_status === 2" color="red" size="small">已失效</a-tag>
                <a-tag v-else color="green" size="small">已绑定</a-tag>
                <a-button v-if="form.id" size="mini" @click="openWecomBind">重新扫码绑定</a-button>
              </div>
              <template v-else>
                <span class="cell-sub">未绑定。</span>
                <a-button v-if="form.id" size="mini" class="ml8" @click="openWecomBind">扫码绑定</a-button>
                <span class="cell-sub ml8">或到「系统设置 → 企业微信 → 同步成员」绑定</span>
              </template>
            </a-form-item>
          </section>
        </a-form>
        </a-tab-pane>

        <a-tab-pane key="shop" title="店铺装修">
        <a-form :model="form" layout="vertical">
          <!-- 店铺装修：C 端展示信息，按 /site/s/{店铺标识码} 生效 -->
          <section class="form-section">
            <div class="tab-hint">店铺装修留空则使用主系统配置</div>
            <a-row :gutter="16">
              <a-col :span="12">
                <a-form-item label="店铺名称" field="shop_site_name">
                  <a-input
                    v-model="form.shop_config.site_name"
                    :placeholder="`主系统：${baseline.site_name || '未配置'}`"
                    :max-length="50"
                    allow-clear
                  />
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item label="店铺标语" field="shop_slogan">
                  <a-input
                    v-model="form.shop_config.h5_slogan"
                    :placeholder="`主系统：${baseline.h5_slogan || '未配置'}`"
                    :max-length="80"
                    allow-clear
                  />
                </a-form-item>
              </a-col>
            </a-row>
            <a-form-item label="客服联系方式" field="shop_contact">
              <a-input
                v-model="form.shop_config.site_contact"
                :placeholder="`主系统：${baseline.site_contact || '未配置'}`"
                :max-length="100"
                allow-clear
              />
            </a-form-item>
            <a-row :gutter="16">
              <a-col :span="12">
                <a-form-item label="客服二维码" field="shop_service_qr">
                  <div class="qr-upload">
                    <a-upload :custom-request="uploadShopQr" :show-file-list="false" accept="image/*">
                      <template #upload-button>
                        <div class="qr-box">
                          <img v-if="form.shop_config.site_service_qr" :src="form.shop_config.site_service_qr" alt="qr" />
                          <div v-else class="qr-add"><icon-plus /><span>上传</span></div>
                        </div>
                      </template>
                    </a-upload>
                    <div class="qr-hint">
                      <span v-if="form.shop_config.site_service_qr">
                        <a-link status="danger" @click="form.shop_config.site_service_qr = ''">移除</a-link>
                      </span>
                      <span v-else-if="baseline.site_service_qr" class="qr-baseline">当前用主系统二维码</span>
                      <span v-else class="qr-baseline">主系统也未配置</span>
                    </div>
                  </div>
                </a-form-item>
              </a-col>
              <a-col :span="12">
                <a-form-item label="店铺 Logo" field="shop_logo">
                  <div class="qr-upload">
                    <a-upload :custom-request="uploadShopLogo" :show-file-list="false" accept="image/*">
                      <template #upload-button>
                        <div class="qr-box">
                          <img v-if="form.shop_config.site_logo" :src="form.shop_config.site_logo" alt="logo" />
                          <div v-else class="qr-add"><icon-plus /><span>上传</span></div>
                        </div>
                      </template>
                    </a-upload>
                    <div class="qr-hint">
                      <span v-if="form.shop_config.site_logo">
                        <a-link status="danger" @click="form.shop_config.site_logo = ''">移除</a-link>
                      </span>
                      <span v-else-if="baseline.site_logo" class="qr-baseline">当前用主系统 Logo</span>
                      <span v-else class="qr-baseline">主系统也未配置</span>
                    </div>
                  </div>
                </a-form-item>
              </a-col>
            </a-row>
            <a-form-item label="店铺公告" field="shop_notice" extra="显示在 C 端首页顶部">
              <a-textarea
                v-model="form.shop_config.h5_notice"
                :auto-size="{ minRows: 2, maxRows: 4 }"
                :placeholder="baseline.h5_notice ? `主系统：${baseline.h5_notice}` : '留空则使用主系统公告'"
                :max-length="200"
              />
            </a-form-item>
            <a-form-item label="页脚文案" field="shop_footer">
              <a-input
                v-model="form.shop_config.h5_footer"
                :placeholder="`主系统：${baseline.h5_footer || '未配置'}`"
                :max-length="100"
                allow-clear
              />
            </a-form-item>
          </section>
        </a-form>
        </a-tab-pane>

        <a-tab-pane v-if="!form.is_super" key="permissions" title="功能权限">
          <section class="form-section">
            <header class="perm-head perm-toolbar">
              <div class="perm-actions">
                <span class="perm-count">已选 {{ functionSelectedCount }} / {{ functionTotal }} 项</span>
                <a-link @click="selectGroupSection(functionalGroups, true)">全选</a-link>
                <a-link @click="clearGroupSection(functionalGroups)">清空</a-link>
              </div>
            </header>

            <div v-for="(items, group) in functionalGroups" :key="group" class="perm-group">
              <div class="perm-group-head">
                <a-checkbox
                  :model-value="itemsChecked(items)"
                  :indeterminate="itemsIndeterminate(items)"
                  @change="(v: any) => toggleItems(items, Boolean(v))"
                >
                  {{ group }}
                </a-checkbox>
                <span class="perm-group-count">{{ itemsSelected(items) }}/{{ items.length }}</span>
              </div>
              <div class="perm-items">
                <a-checkbox
                  v-for="it in items"
                  :key="it.code"
                  :model-value="form.permissions.includes(it.code)"
                  @change="(v: any) => togglePerm(it.code, Boolean(v))"
                >
                  {{ it.label }}
                  <a-tag v-if="it.high" color="red" size="small" class="high-tag">高危</a-tag>
                </a-checkbox>
              </div>
            </div>
          </section>
        </a-tab-pane>

        <a-tab-pane v-if="!form.is_super && fieldTotal > 0" key="fields" title="敏感字段可见权限">
          <section class="form-section">
            <header class="perm-head perm-toolbar">
              <div class="perm-actions">
                <span class="perm-count">已选 {{ fieldSelectedCount }} / {{ fieldTotal }} 项</span>
                <a-link @click="selectGroupSection(fieldGroups, true)">全选</a-link>
                <a-link @click="clearGroupSection(fieldGroups)">清空</a-link>
              </div>
            </header>
            <a-alert class="mb12" type="info">
              控制佣金、财务金额、开放 API 定价与上游对接信息的可见性；取消勾选后界面隐藏，同时接口不返回、不允许筛选/排序/导出。新账户默认不勾选。
            </a-alert>

            <div v-for="(items, group) in fieldGroups" :key="group" class="perm-group">
              <div class="perm-group-head">
                <a-checkbox
                  :model-value="itemsChecked(items)"
                  :indeterminate="itemsIndeterminate(items)"
                  @change="(v: any) => toggleItems(items, Boolean(v))"
                >
                  {{ group }}
                </a-checkbox>
                <span class="perm-group-count">{{ itemsSelected(items) }}/{{ items.length }}</span>
              </div>
              <div class="perm-items">
                <a-checkbox
                  v-for="it in items"
                  :key="it.code"
                  :model-value="form.permissions.includes(it.code)"
                  @change="(v: any) => togglePerm(it.code, Boolean(v))"
                >
                  {{ it.label }}
                  <a-tag v-if="it.high" color="red" size="small" class="high-tag">敏感</a-tag>
                </a-checkbox>
              </div>
            </div>
          </section>
        </a-tab-pane>
        </a-tabs>
      </a-spin>

      <template #footer>
        <a-space>
          <a-button @click="drawerVisible = false">取消</a-button>
          <a-button type="primary" :loading="saving" @click="submit">保存</a-button>
        </a-space>
      </template>
    </a-drawer>

    <!-- ============ 权限详情弹窗 ============ -->
    <a-modal v-model:visible="permModalVisible" title="权限明细" :footer="false" :width="560">
      <div v-for="(items, group) in groupedOf(permModalUser)" :key="group" class="modal-perm-group">
        <div class="modal-group-title">{{ group }}</div>
        <div class="perm-wrap">
          <a-tag v-for="it in items" :key="it.code" size="small" :color="it.high ? 'red' : 'arcoblue'">{{ it.label }}</a-tag>
        </div>
      </div>
    </a-modal>

    <!-- ============ 店铺海报 ============ -->
    <a-modal
      v-model:visible="shopPosterVisible"
      :title="`店铺推广：${shopPosterOwner}`"
      :width="880"
      :footer="false"
      unmount-on-close
    >
      <SharePoster
        v-if="shopPosterCfg"
        :bg-url="shopPosterCfg.poster.shop_bg"
        :qr-box="shopPosterCfg.poster.shop_qr"
        :base-link="shopPosterLink"
        :channels="shopPosterCfg.channels"
        :show-channel="true"
        :ai-shop-name="`${shopPosterOwner || '店铺'}的号卡小店`"
      />
      <a-spin v-else style="width: 100%; padding: 40px 0" />
    </a-modal>

    <!-- ============ 账户业绩分析 ============ -->
    <AdminPerformanceDrawer
      v-model:visible="performanceVisible"
      :admin-id="performanceId"
      :account-name="performanceName"
    />

    <!-- ============ 企微扫码绑定 ============ -->
    <a-modal v-model:visible="wecomBindVisible" title="企业微信扫码绑定" :footer="false" :width="400">
      <div class="wecom-bind-box">
        <a-spin :loading="wecomBindLoading" style="width: 100%">
          <template v-if="wecomBindQr">
            <img :src="wecomBindQr" class="wecom-bind-qr" alt="企微绑定二维码" />
            <div class="cell-sub">请使用该员工的企业微信扫码确认绑定</div>
            <div class="wecom-bind-link">{{ wecomBindUrl }}</div>
            <a-button size="small" @click="copyWecomBindUrl">复制链接</a-button>
          </template>
          <a-empty v-else description="二维码生成失败" />
        </a-spin>
      </div>
    </a-modal>

    <!-- ============ 重置密码弹窗 ============ -->
    <a-modal v-model:visible="resetVisible" title="重置密码" :on-before-ok="doReset" :ok-loading="resetting">
      <a-form :model="resetFormModel" layout="vertical">
        <a-form-item label="新密码" extra="至少 8 位，需包含字母和数字。重置后该账户需重新登录">
          <a-input-password v-model="resetPwd" placeholder="请输入新密码" />
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue';
  import { Message, Modal } from '@arco-design/web-vue';
  import axios from 'axios';
  import QRCode from 'qrcode';
  import usePermission from '@/hooks/permission';
  import { writeClipboard } from '@/utils/clipboard';
  import {
    IconPlus, IconRefresh, IconCopy,
    IconUserGroup, IconThunderbolt, IconShareAlt, IconBarChart,
  } from '@arco-design/web-vue/es/icon';
  import {
    getAdminList, getAdminDetail, saveAdmin, toggleAdminStatus, resetAdminPassword, deleteAdmin, unlockAdmin,
    AdminUser, PermGroups,
  } from '@/api/admin';
  import { useUserStore } from '@/store';
  import SharePoster from '@/components/share-poster/index.vue';
  import AdminPerformanceDrawer from '@/components/admin-performance-drawer/index.vue';
  import { getShareConfig, ShareConfig } from '@/api/share';
  import { moneyShort, numShort } from '@/utils';
  import { getToken } from '@/utils/auth';

  const userStore = useUserStore();
  const myId = computed(() => Number((userStore as any).accountId ?? 0));

  /* ---------------- 列表 ---------------- */
  const perm = usePermission();

  const loading = ref(false);
  const loadError = ref('');
  const list = ref<AdminUser[]>([]);
  const total = ref(0);
  const page = ref(1);
  const pageSize = ref(20);

  const shortTime = (v: string) => (v || '').slice(0, 16);

  /** 顶部运营概览 */
  const stats = ref({ users: 0, enabled: 0, month_orders: 0, month_commission: 0 });
  const statCards = computed(() => [
    { label: '账户总数', value: stats.value.users, icon: IconUserGroup, bg: 'rgba(var(--arcoblue-6), .1)', color: 'rgb(var(--arcoblue-6))', valueColor: '' },
    { label: '已启用', value: stats.value.enabled, icon: IconThunderbolt, bg: 'rgba(var(--green-6), .1)', color: 'rgb(var(--green-6))', valueColor: '' },
    { label: '本月推广订单', value: stats.value.month_orders, icon: IconShareAlt, bg: 'rgba(var(--purple-6), .1)', color: 'rgb(var(--purple-6))', valueColor: '' },
    ...(perm.has('order.commission_view') ? [
      { label: '本月推广佣金', value: `¥${money(stats.value.month_commission)}`, icon: IconBarChart, bg: 'rgba(var(--red-6), .1)', color: 'rgb(var(--red-6))', valueColor: 'rgb(var(--red-6))' },
    ] : []),
  ]);

  /** 主系统基线（作为占位提示，告诉运营不填会用什么） */
  const baseline = ref<Record<string, string>>({});

  // 金额/计数缩写统一走 utils：≥1w 显示 11.01w，≥1亿显示 1.23亿
  const money = (v: any) => moneyShort(v, { prefix: '' });
  const numText = (v: any) => numShort(v);

  const queryForm = reactive<Record<string, any>>({
    keyword: '',
    shopCode: '',
    status: undefined as number | undefined,
  });
  const queryItems = [
    { field: 'keyword', label: '关键词', type: 'input' as const, placeholder: '登录名/显示名', primary: true },
    { field: 'shopCode', label: '店铺标识码', type: 'input' as const, placeholder: '店铺标识码', primary: true },
    {
      field: 'status', label: '启用状态', type: 'select' as const, primary: true,
      options: [{ label: '启用中', value: 1 }, { label: '已禁用', value: 0 }],
    },
  ];

  const onSearch = () => {
    page.value = 1;
    load();
  };

  const resetQuery = () => {
    queryForm.keyword = '';
    queryForm.shopCode = '';
    queryForm.status = undefined;
    page.value = 1;
    load();
  };
  const onPageChange = (p: number) => {
    page.value = p;
    load();
  };

  /* ---------------- 权限字典 ---------------- */
  const groups = ref<PermGroups>({});
  const permTotal = computed(() => Object.values(groups.value).reduce((s, g) => s + g.length, 0));
  const splitGroups = (wantField: boolean): Record<string, PermGroups[string]> => {
    const out: Record<string, PermGroups[string]> = {};
    Object.entries(groups.value).forEach(([group, items]) => {
      const filtered = items.filter((it) => Boolean(it.field) === wantField);
      if (filtered.length) out[group] = filtered;
    });
    return out;
  };
  const functionalGroups = computed(() => splitGroups(false));
  const fieldGroups = computed(() => splitGroups(true));
  const functionTotal = computed(() => Object.values(functionalGroups.value).reduce((s, g) => s + g.length, 0));
  const fieldTotal = computed(() => Object.values(fieldGroups.value).reduce((s, g) => s + g.length, 0));
  const functionSelectedCount = computed(() =>
    Object.values(functionalGroups.value).flat().filter((it) => form.permissions.includes(it.code)).length);
  const fieldSelectedCount = computed(() =>
    Object.values(fieldGroups.value).flat().filter((it) => form.permissions.includes(it.code)).length);
  const codeMeta = computed(() => {
    const map: Record<string, { label: string; high: boolean; group: string }> = {};
    Object.entries(groups.value).forEach(([g, items]) => {
      items.forEach((it) => {
        map[it.code] = { label: it.label, high: it.high, group: g };
      });
    });
    return map;
  });

  /** 列表行内展示的前 3 个权限标签 */
  const permTags = (row: AdminUser) =>
    row.permissions.slice(0, 2).map((code) => ({
      code,
      label: codeMeta.value[code]?.label ?? code,
      high: codeMeta.value[code]?.high ?? false,
    }));

  /* ---------------- 权限明细弹窗 ---------------- */
  const permModalVisible = ref(false);
  const permModalUser = ref<AdminUser | null>(null);
  const showPerms = (row: AdminUser) => {
    permModalUser.value = row;
    permModalVisible.value = true;
  };
  const groupedOf = (row: AdminUser | null) => {
    if (!row) return {} as Record<string, Array<{ code: string; label: string; high: boolean }>>;
    const out: Record<string, Array<{ code: string; label: string; high: boolean }>> = {};
    row.permissions.forEach((code) => {
      const meta = codeMeta.value[code];
      if (!meta) return;
      out[meta.group] = out[meta.group] ?? [];
      out[meta.group].push({ code, label: meta.label, high: meta.high });
    });
    return out;
  };

  /* ---------------- 加载 ---------------- */
  const load = async () => {
    loading.value = true;
    loadError.value = '';
    try {
      const res = await getAdminList({
        keyword: queryForm.keyword || undefined,
        shopCode: queryForm.shopCode || undefined,
        status: queryForm.status === undefined || queryForm.status === null ? undefined : queryForm.status,
        page: page.value,
        pageSize: pageSize.value,
      });
      list.value = res.data.list;
      total.value = res.data.total;
      groups.value = res.data.groups;
      if (res.data.stats) stats.value = res.data.stats;
    } catch (e: any) {
      loadError.value = e?.message || '加载失败，请稍后重试';
      list.value = [];
      total.value = 0;
    } finally {
      loading.value = false;
    }
  };

  /* ---------------- 新建/编辑 ---------------- */
  const drawerVisible = ref(false);
  const formTab = ref('basic');
  const detailLoading = ref(false);
  const shopConfigFailed = ref(false);
  const saving = ref(false);
  interface AdminForm {
    id: number;
    username: string;
    name: string;
    password: string;
    is_super: boolean;
    status: number;
    shop_code: string;
    shop_config: Record<string, string>;
    permissions: string[];
    wecom_userid: string;
    wecom_name: string;
    wecom_status: number;
  }

  const form = reactive<AdminForm>({
    id: 0,
    username: '',
    name: '',
    password: '',
    is_super: false,
    status: 1,
    shop_code: '',
    shop_config: {},
    permissions: [],
    wecom_userid: '',
    wecom_name: '',
    wecom_status: 0,
  });

  const wecomBindVisible = ref(false);
  const wecomBindLoading = ref(false);
  const wecomBindUrl = ref('');
  const wecomBindQr = ref('');

  const isEditingSelf = computed(() => form.id > 0 && form.id === myId.value);
  watch(() => form.is_super, (superFlag) => {
    if (superFlag && ['permissions', 'fields'].includes(formTab.value)) {
      formTab.value = 'basic';
    }
  });

  const resetForm = () => {
    form.id = 0;
    form.username = '';
    form.name = '';
    form.password = '';
    form.is_super = false;
    form.status = 1;
    form.shop_code = '';
    form.shop_config = {};
    form.permissions = [];
    form.wecom_userid = '';
    form.wecom_name = '';
    form.wecom_status = 0;
  };

  const openCreate = () => {
    resetForm();
    formTab.value = 'basic';
    drawerVisible.value = true;
  };

  let shopLoadSeq = 0;
  const openEdit = async (row: AdminUser) => {
    resetForm();
    formTab.value = 'basic';
    detailLoading.value = true;
    drawerVisible.value = true;
    // 列表已有全部字段，直接回填避免多一次请求
    form.id = row.id;
    form.username = row.username;
    form.name = row.name;
    form.password = '';
    form.is_super = row.is_super;
    form.status = row.status;
    form.shop_code = row.shop_code ?? '';
    form.shop_config = {};
    shopConfigFailed.value = false;
    form.permissions = [...row.permissions];
    form.wecom_userid = row.wecom_userid ?? '';
    form.wecom_name = row.wecom_name ?? '';
    form.wecom_status = row.wecom_status ?? 0;
    // 拉取详情拿 shop_config 与主系统基线；加载完成前禁止保存，避免提交空配置
    const seq = ++shopLoadSeq;
    try {
      await loadShopConfig(row.id, seq);
    } finally {
      if (seq === shopLoadSeq) detailLoading.value = false;
    }
  };

  /* ---------------- 店铺海报 ---------------- */
  const performanceVisible = ref(false);
  const performanceId = ref(0);
  const performanceName = ref('');
  const openPerformance = (record: AdminUser) => {
    performanceId.value = record.id;
    performanceName.value = record.name || record.username;
    performanceVisible.value = true;
  };

  const shopPosterVisible = ref(false);
  const shopPosterCfg = ref<ShareConfig | null>(null);
  const shopPosterOwner = ref('');
  const shopPosterLink = ref('');

  const openShopPoster = async (record: AdminUser) => {
    shopPosterVisible.value = true;
    shopPosterOwner.value = record.name || record.username;
    shopPosterCfg.value = null;
    try {
      const cfg = await getShareConfig(record.id);
      shopPosterCfg.value = cfg;
      shopPosterLink.value = cfg.shop_link;
    } catch (e: any) {
      Message.error(e?.message || '海报配置加载失败');
      shopPosterVisible.value = false;
    }
  };

  /** 加载该账户的店铺装修配置 + 主系统基线 */
  const loadShopConfig = async (id: number, seq = 0) => {
    try {
      const res = await getAdminDetail(id);
      if (seq && (seq !== shopLoadSeq || form.id !== id)) return;
      const d = res.data as any;
      form.shop_config = { ...(d.shop_config ?? {}) };
      baseline.value = d.shop_baseline ?? {};
      shopConfigFailed.value = false;
    } catch {
      // 加载失败时禁止保存，避免把空 shop_config 写回覆盖原有店铺装修
      if (!seq || (seq === shopLoadSeq && form.id === id)) {
        shopConfigFailed.value = true;
      }
    }
  };

  /** 店铺素材上传（复用 /admin/upload/image） */
  const doUpload = async (file: File): Promise<string> => {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('scene', 'shop');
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

  const makeShopUploader = (field: string) => (opt: any) => {
    const file = opt.fileItem?.file as File;
    if (!file) return { abort: () => undefined };
    doUpload(file)
      .then((url) => {
        form.shop_config[field] = url;
        opt.onSuccess?.({});
      })
      .catch((e: Error) => {
        Message.error(e.message);
        opt.onError?.(e);
      });
    return { abort: () => undefined };
  };

  const uploadShopQr = makeShopUploader('site_service_qr');
  const uploadShopLogo = makeShopUploader('site_logo');

  /* ---------------- 权限勾选 ---------------- */
  const togglePerm = (code: string, checked: boolean) => {
    const set = new Set(form.permissions);
    if (checked) set.add(code);
    else set.delete(code);
    form.permissions = Array.from(set);
  };
  const itemsSelected = (items: PermGroups[string]) =>
    items.filter((it) => form.permissions.includes(it.code)).length;
  const itemsChecked = (items: PermGroups[string]) =>
    items.length > 0 && items.every((it) => form.permissions.includes(it.code));
  const itemsIndeterminate = (items: PermGroups[string]) => {
    const n = itemsSelected(items);
    return n > 0 && n < items.length;
  };
  const toggleItems = (items: PermGroups[string], checked: boolean) => {
    const set = new Set(form.permissions);
    items.forEach((it) => (checked ? set.add(it.code) : set.delete(it.code)));
    form.permissions = Array.from(set);
  };
  const selectGroupSection = (section: Record<string, PermGroups[string]>, checked: boolean) => {
    const codes = Object.values(section).flat().map((it) => it.code);
    const set = new Set(form.permissions);
    codes.forEach((c) => (checked ? set.add(c) : set.delete(c)));
    form.permissions = Array.from(set);
  };
  const clearGroupSection = (section: Record<string, PermGroups[string]>) => {
    const codes = new Set(Object.values(section).flat().map((it) => it.code));
    form.permissions = form.permissions.filter((c) => !codes.has(c));
  };

  /* ---------------- 提交 ---------------- */
  const submit = async () => {
    if (detailLoading.value) {
      Message.warning('配置加载中，请稍候再保存');
      return;
    }
    if (form.id && shopConfigFailed.value) {
      Message.warning('店铺配置加载失败，请关闭后重试，避免覆盖原有配置');
      return;
    }
    if (!form.name.trim()) {
      Message.warning('请填写显示名');
      return;
    }
    if (!form.id && !/^[a-zA-Z][a-zA-Z0-9_]{2,29}$/.test(form.username)) {
      Message.warning('登录名需字母开头，3-30 位字母/数字/下划线');
      return;
    }
    if (!form.is_super && form.permissions.length === 0) {
      Message.warning('请至少勾选一项权限，或设为超级管理员');
      return;
    }
    saving.value = true;
    try {
      await saveAdmin({
        id: form.id,
        username: form.username,
        name: form.name,
        password: form.password,
        is_super: form.is_super ? 1 : 0,
        status: form.status,
        shop_code: form.shop_code || undefined,
        shop_config: form.shop_config,
        permissions: form.permissions,
      });
      Message.success(form.id ? '已保存' : '账户已创建');
      drawerVisible.value = false;
      load();
    } catch (e: any) {
      Message.error(e?.response?.data?.msg || e?.message || '保存失败');
    } finally {
      saving.value = false;
    }
  };

  /* ---------------- 店铺链接 ---------------- */
  /** 站点域名（后台配置的 site_url，非 localhost） */
  const siteBase = ref('');
  const loadSiteBase = async () => {
    try {
      const r = await fetch('/admin/setting/brand');
      const j = await r.json();
      if (j?.data?.site_url) siteBase.value = String(j.data.site_url).replace(/\/$/, '');
    } catch {
      /* 忽略 */
    }
  };

  const shopUrl = (record: AdminUser) =>
    `${siteBase.value || location.origin}/site/s/${record.shop_code}`;

  const copyShopLink = async (record: AdminUser) => {
    const url = shopUrl(record);
    if (await writeClipboard(url)) Message.success(`已复制：${url}`);
    else Message.warning('复制失败，请手动复制');
  };

  const openWecomBind = async () => {
    if (!form.id) return;
    wecomBindVisible.value = true;
    wecomBindLoading.value = true;
    wecomBindQr.value = '';
    wecomBindUrl.value = '';
    try {
      const res: any = await axios.post('/admin/wecom/bindTicket', { admin_id: form.id });
      wecomBindUrl.value = res?.data?.url || '';
      wecomBindQr.value = await QRCode.toDataURL(wecomBindUrl.value, { width: 320, margin: 1 });
    } catch (e: any) {
      Message.error(e?.msg || e?.message || '生成绑定二维码失败');
    } finally {
      wecomBindLoading.value = false;
    }
  };

  const copyWecomBindUrl = async () => {
    if (!wecomBindUrl.value) return;
    if (await writeClipboard(wecomBindUrl.value)) Message.success('已复制绑定链接');
    else Message.warning('复制失败，请手动选择链接');
  };

  /* ---------------- 状态 / 重置密码 / 删除 ---------------- */
  const toggleStatus = async (row: AdminUser, on: boolean) => {
    try {
      await toggleAdminStatus(row.id, on ? 1 : 0);
      row.status = on ? 1 : 0;
      Message.success(on ? '已启用' : '已禁用，其登录状态已失效');
    } catch (e: any) {
      Message.error(e?.response?.data?.msg || e?.message || '操作失败');
    }
  };

  /** 解除登录失败锁定（不影响账号启用状态与密码） */
  const unlockUser = async (row: AdminUser) => {
    try {
      await unlockAdmin(row.id);
      row.locked = false;
      row.lock_remain = 0;
      row.lock_minutes = 0;
      Message.success('已解除登录锁定');
    } catch (e: any) {
      Message.error(e?.response?.data?.msg || e?.message || '解锁失败');
    }
  };

  const resetVisible = ref(false);
  const resetPwd = ref('');
  const resetFormModel = reactive({ password: '' });
  const resetting = ref(false);
  const resetTarget = ref<AdminUser | null>(null);
  const openReset = (row: AdminUser) => {
    resetTarget.value = row;
    resetPwd.value = '';
    resetVisible.value = true;
  };
  const doReset = async (): Promise<boolean> => {
    if (!resetTarget.value) return false;
    if (!/^(?=.*[A-Za-z])(?=.*\d).{8,}$/.test(resetPwd.value)) {
      Message.warning('密码至少 8 位，需包含字母和数字');
      return false;
    }
    resetting.value = true;
    try {
      await resetAdminPassword(resetTarget.value.id, resetPwd.value);
      Message.success('密码已重置，该账户需重新登录');
      resetVisible.value = false;
      return true;
    } catch (e: any) {
      Message.error(e?.response?.data?.msg || e?.message || '重置失败');
      return false;
    } finally {
      resetting.value = false;
    }
  };

  const removeUser = (row: AdminUser) => {
    Modal.warning({
      title: '删除账户',
      content: `确认删除「${row.name}（${row.username}）」？删除后不可恢复，建议优先使用「禁用」。`,
      hideCancel: false,
      okText: '确认删除',
      cancelText: '取消',
      onOk: async () => {
        try {
          await deleteAdmin(row.id);
          Message.success('已删除');
          load();
        } catch (e: any) {
          Message.error(e?.response?.data?.msg || e?.message || '删除失败');
        }
      },
    });
  };

  onMounted(() => {
    load();
    loadSiteBase();
  });
</script>

<script lang="ts">
  export default { name: 'AdminUser' };
</script>

<style scoped lang="less">
  .user-cell {
    display: flex;
    align-items: center;
    gap: 10px;
  }

  .avatar {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    width: 32px;
    height: 32px;
    color: rgb(var(--arcoblue-6));
    font-weight: 600;
    font-size: 14px;
    background: rgba(var(--arcoblue-6), 0.1);
    border-radius: 8px;
  }

  .user-info {
    min-width: 0;
  }

  .cell-title {
    color: var(--color-text-1);
    font-size: 13px;
    line-height: 19px;
    white-space: nowrap;
  }

  .cell-sub {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 17px;
    white-space: nowrap;
  }

  .lock-row {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-top: 4px;
  }

  // ===== 顶部统计卡（与风控/渠道页一致）=====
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
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 21px;
    line-height: 27px;
    letter-spacing: -0.3px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  .stat-label {
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 18px;
    white-space: nowrap;
  }

  // ===== 运营数据列 =====
  .ops-cell {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  .ops-line {
    display: flex;
    align-items: baseline;
    gap: 3px;
    white-space: nowrap;
  }

  .ops-label {
    color: var(--color-text-3);
    font-size: 11px;
  }

  .ops-num {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
  }

  .ops-unit {
    color: var(--color-text-3);
    font-size: 11px;
  }

  .ops-sep {
    margin: 0 2px;
    color: var(--color-fill-3);
  }

  .ops-price {
    color: rgb(var(--red-6));
    font-weight: 500;
    font-size: 12px;
    font-variant-numeric: tabular-nums;
  }

  .ops-sub {
    color: var(--color-text-3);
    font-size: 11px;
    line-height: 16px;
    white-space: nowrap;
  }

  // 店铺装修：二维码/Logo 上传
  .qr-upload {
    display: flex;
    align-items: flex-start;
    gap: 10px;
  }

  .qr-box {
    width: 84px;
    height: 84px;
    overflow: hidden;
    background: var(--color-fill-1);
    border: 1px dashed var(--color-border-2);
    border-radius: 6px;
    display: flex;
    align-items: center;
    justify-content: center;

    img { width: 100%; height: 100%; object-fit: contain; }
  }

  .qr-add {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 3px;
    color: var(--color-text-3);
    font-size: 11px;
  }

  .qr-hint {
    padding-top: 4px;
    font-size: 11.5px;
  }

  .qr-baseline {
    color: var(--color-text-3);
  }

  .shop-cell {
    display: flex;
    align-items: center;
    gap: 4px;
    white-space: nowrap;
  }

  .poster-mini {
    color: rgb(var(--orange-6)) !important;
    background: rgba(var(--orange-6), 0.09) !important;

    &:hover {
      background: rgba(var(--orange-6), 0.16) !important;
    }
  }

  /* 标识码不能被压成竖排：不收缩 + 不换行 */
  .code-chip {
    flex-shrink: 0;
    padding: 1px 6px;
    color: var(--color-text-2);
    font-size: 12px;
    font-family: Menlo, Consolas, monospace;
    white-space: nowrap;
    background: var(--color-fill-2);
    border-radius: 4px;
  }

  .copy-mini {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    height: 22px;
    padding: 0 7px;
    color: rgb(var(--arcoblue-6));
    font-size: 11.5px;
    background: rgba(var(--arcoblue-6), 0.09);
    border: none;
    border-radius: 4px;
    cursor: pointer;

    &:hover {
      background: rgba(var(--arcoblue-6), 0.16);
    }
  }

  .perm-wrap {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    align-items: center;

    :deep(.arco-tag) {
      display: inline-block;
      max-width: 100%;
      overflow: hidden;
      text-overflow: ellipsis;
      vertical-align: middle;
      white-space: nowrap;
    }
  }

  .perm-all {
    color: rgb(var(--orange-6));
    font-size: 12.5px;
  }

  .perm-none {
    color: var(--color-text-3);
    font-size: 12.5px;
  }

  .work-progress {
    line-height: 18px;

    b { color: var(--color-text-1); font-size: 13px; }
  }

  .wp-main {
    color: var(--color-text-2);
    font-size: 12px;
    white-space: nowrap;
  }

  .wp-sub {
    margin-top: 2px;
    color: var(--color-text-3);
    font-size: 11px;
    white-space: nowrap;
  }

  .wp-overdue {
    color: rgb(var(--red-6));
  }

  .action-icon {
    display: flex;
    margin-left: 12px;
    color: var(--color-text-2);
    cursor: pointer;

    &:hover {
      color: rgb(var(--primary-6));
    }
  }

  .op-btn {
    height: 26px;
    padding: 0 10px;
    white-space: nowrap;
    color: rgb(var(--arcoblue-6)) !important;
    font-size: 13px;
    line-height: 26px;
    background: rgba(var(--arcoblue-6), 0.09) !important;
    border: none !important;
    border-radius: 4px;
    cursor: pointer;

    &:hover {
      background: rgba(var(--arcoblue-6), 0.16) !important;
    }
  }

  .op-green {
    color: rgb(var(--green-6)) !important;
    background: rgba(var(--green-6), 0.09) !important;

    &:hover {
      color: rgb(var(--green-7)) !important;
      background: rgba(var(--green-6), 0.16) !important;
    }
  }

  .op-gray {
    color: rgb(var(--gray-9)) !important;
    background: var(--color-fill-2) !important;

    &:hover {
      background: var(--color-fill-3) !important;
    }
  }

  .op-danger-btn {
    color: rgb(var(--red-6)) !important;
    background: rgba(var(--red-6), 0.09) !important;

    &:hover {
      background: rgba(var(--red-6), 0.16) !important;
    }

    &:disabled {
      color: var(--color-text-4) !important;
      background: var(--color-fill-2) !important;
      cursor: not-allowed;
    }
  }

  .toolbar {
    margin-bottom: 16px;
  }

  .toolbar-right {
    display: flex;
    align-items: center;
    justify-content: end;
  }

  .hint {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .ml12 {
    margin-left: 12px;
  }

  // 抽屉内分区
  .account-tabs :deep(.arco-tabs-nav-tab-list > .arco-tabs-tab:first-of-type),
  .account-tabs :deep(.arco-tabs-nav-type-line.arco-tabs-nav-horizontal > .arco-tabs-tab:first-of-type) {
    margin-left: 0;
  }

  .account-tabs :deep(.arco-tabs-nav-type-line .arco-tabs-tab) {
    padding-top: 10px;
    padding-bottom: 10px;
  }

  .account-tabs :deep(.arco-tabs-content) {
    padding-top: 16px;
  }

  .account-tabs .form-section {
    padding-bottom: 4px;
    margin-bottom: 0;
    border-bottom: none;
  }

  .tab-hint {
    margin-bottom: 16px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .perm-toolbar {
    justify-content: flex-end;
  }

  .section-title {
    margin: 0 0 12px;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 14px;
  }

  .switch-hint {
    margin-left: 8px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .perm-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 10px;

    .section-title {
      margin: 0;
    }
  }

  .perm-actions {
    display: flex;
    align-items: center;
    gap: 12px;
  }

  .perm-count {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .perm-group {
    padding: 10px 0;
    border-bottom: 1px dashed var(--color-border-1);

    &:last-child {
      border-bottom: none;
    }
  }

  .perm-group-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 6px;
  }

  .perm-group-count {
    color: var(--color-text-3);
    font-size: 12px;
  }

  .perm-items {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 6px 12px;
    padding-left: 24px;
  }

  .high-tag {
    margin-left: 4px;
  }

  .modal-perm-group {
    padding: 8px 0;
    border-bottom: 1px dashed var(--color-border-1);

    &:last-child {
      border-bottom: none;
    }
  }

  .modal-group-title {
    margin-bottom: 6px;
    color: var(--color-text-2);
    font-weight: 500;
    font-size: 13px;
  }

  .wecom-bound {
    display: flex;
    align-items: center;
    gap: 8px;
    line-height: 22px;
  }

  .ml8 { margin-left: 8px; }

  .wecom-bind-box {
    text-align: center;
  }

  .wecom-bind-qr {
    width: 240px;
    height: 240px;
    margin: 4px auto 10px;
    display: block;
  }

  .wecom-bind-link {
    margin: 10px 0;
    padding: 8px;
    background: var(--color-fill-2);
    border-radius: 4px;
    word-break: break-all;
    font-size: 12px;
    color: var(--color-text-2);
  }
</style>
