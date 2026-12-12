<template>
  <div class="app">
    <div v-if="loading" class="full-state">
      <van-loading size="28" vertical>正在加载客户信息…</van-loading>
    </div>

    <div v-else-if="error" class="full-state">
      <van-icon name="warning-o" size="42" color="#ff7d00" />
      <div class="state-title">无法打开客户助手</div>
      <div class="state-desc">{{ error }}</div>
      <van-button type="primary" size="small" round @click="retry">重试</van-button>
    </div>

    <template v-else>
      <header class="hero">
        <div class="hero-bg"></div>
        <div class="hero-body">
          <div class="avatar-wrap">
            <van-image v-if="customer?.avatar" :src="customer.avatar" round width="48" height="48" />
            <div v-else class="avatar-text">{{ (customer?.name || '客').slice(0, 1) }}</div>
          </div>
          <div class="hero-meta">
            <div class="hero-name">{{ customer?.name || '未命名客户' }}</div>
            <div class="hero-sub">
              {{ customer?.primary_phone || '未登记手机号' }}
              <span v-if="customer?.age"> · {{ customer.age }} 岁</span>
              <span v-if="serviceName"> · 服务人 {{ serviceName }}</span>
              <span v-if="data?.customer_uid"> · {{ data.customer_uid }}</span>
              <span v-if="data?.added_days != null"> · 添加 {{ data.added_days }} 天</span>
            </div>
          </div>
          <van-tag v-if="customer?.status !== 1" type="danger" plain>已停用</van-tag>
        </div>
        <div class="hero-stats">
          <div class="hs-item">
            <b>{{ data?.customer?.order_count ?? 0 }}</b>
            <span>订单</span>
          </div>
          <div class="hs-item">
            <b>¥{{ money(data?.customer?.order_amount) }}</b>
            <span>累计消费</span>
          </div>
          <div v-if="can.commission" class="hs-item">
            <b>¥{{ money(data?.customer?.order_commission) }}</b>
            <span>预估佣金</span>
          </div>
        </div>
      </header>

      <van-tabs v-model:active="tab" sticky offset-top="0" class="main-tabs">
        <!-- ============ 客户 ============ -->
        <van-tab title="客户">
          <div class="page">
            <section class="card">
              <div class="card-title">
                <span>客户资料</span>
                <van-tag plain type="primary">{{ sourceText(customer?.source_type) }}</van-tag>
              </div>
              <van-cell title="手机号" :value="customer?.primary_phone || '—'" />
              <van-cell title="年龄 / 性别" :value="ageGender" />
              <van-cell title="服务人" :value="serviceName || '—'" />
              <van-cell title="添加时间" :value="shortTime(customer?.wecom_added_at)" />
              <van-cell v-if="customer?.remark" title="备注" :label="customer.remark" />
            </section>

            <section class="card">
              <div class="card-title"><span>标签</span></div>
              <div class="tag-list">
                <van-tag
                  v-for="t in manualTags"
                  :key="t"
                  closeable
                  size="medium"
                  type="primary"
                  plain
                  @close="removeTag(t)"
                >{{ t }}</van-tag>
                <van-tag v-for="t in wecomTags" :key="t" size="medium" type="success" plain>{{ t }}</van-tag>
                <span v-if="!manualTags.length && !wecomTags.length" class="muted">暂无标签</span>
              </div>
              <div v-if="can.tags" class="inline-add">
                <van-field v-model="tagInput" placeholder="新增标签" maxlength="20" />
                <van-button size="small" type="primary" plain @click="addTag">添加</van-button>
              </div>
            </section>

            <section v-if="data?.follow" class="card">
              <div class="card-title">
                <span>当前跟进</span>
                <van-tag :type="followTagType(data.follow.status)">{{ followStatus(data.follow.status) }}</van-tag>
              </div>
              <div class="follow-node">{{ data.follow.node_title }}</div>
              <div class="muted">
                订单 {{ data.follow.order_no }} · 截止 {{ shortTime(data.follow.due_at || data.follow.next_at) }}
              </div>
              <div v-if="can.follow" class="follow-actions">
                <van-button size="small" type="primary" @click="doComplete">完成</van-button>
                <van-button size="small" plain @click="deferVisible = true">延后</van-button>
              </div>
            </section>

            <section class="card">
              <div class="card-title"><span>关联订单</span><span class="muted">{{ orderTotal }} 单</span></div>
              <div class="order-filters">
                <van-button
                  v-for="f in orderFilters"
                  :key="String(f.value)"
                  size="mini"
                  :type="orderStatus === f.value ? 'primary' : 'default'"
                  :plain="orderStatus !== f.value"
                  @click="selectOrderStatus(f.value)"
                >{{ f.label }}</van-button>
              </div>
              <div v-if="orderLoading" class="list-loading"><van-loading size="18" /></div>
              <div v-else-if="orders.length" class="order-list">
                <div v-for="o in orders" :key="o.id" class="order-item">
                  <div class="oi-main">
                    <div class="oi-title">{{ o.product_title || '订单 ' + o.order_no }}</div>
                    <div class="oi-sub copyable" @click="copyText(o.order_no)">{{ o.order_no }} · {{ shortTime(o.created_at) }}</div>
                  </div>
                  <div class="oi-right">
                    <div class="oi-money">¥{{ money(o.pay_amount) }}</div>
                    <van-tag size="small" :type="orderTagType(o.status)">{{ o.status_text }}</van-tag>
                  </div>
                </div>
                <van-button
                  v-if="orders.length < orderTotal"
                  block
                  plain
                  size="small"
                  class="more-btn"
                  :loading="orderMoreLoading"
                  @click="loadMoreOrders"
                >加载更多</van-button>
              </div>
              <van-empty v-else image="search" description="暂无关联订单" />
            </section>

            <section class="card">
              <div class="card-title"><span>备注记录</span></div>
              <div v-if="can.note" class="note-add">
                <van-field
                  v-model="noteInput"
                  type="textarea"
                  rows="2"
                  maxlength="500"
                  placeholder="记录沟通情况…"
                  show-word-limit
                />
                <van-button size="small" type="primary" @click="submitNote">添加备注</van-button>
              </div>
              <div v-if="notes.length" class="note-list">
                <div v-for="n in notes" :key="n.id" class="note-item">
                  <div class="note-meta">{{ n.admin_name || '系统' }} · {{ shortTime(n.created_at) }}</div>
                  <div class="note-text">{{ n.content }}</div>
                </div>
              </div>
              <van-empty v-else image="search" description="暂无备注" />
            </section>
          </div>
        </van-tab>

        <!-- ============ 推荐 ============ -->
        <van-tab title="推荐">
          <div class="page">
            <div class="search-bar">
              <van-search v-model="keyword" placeholder="搜索产品名称" @search="loadProducts" />
            </div>
            <div class="filter-row">
              <van-button
                v-for="op in operators"
                :key="op.value"
                size="mini"
                :type="operator === op.value ? 'primary' : 'default'"
                :plain="operator !== op.value"
                @click="operator = op.value; loadProducts()"
              >{{ op.label }}</van-button>
              <van-button
                v-if="commissionView"
                size="mini"
                :type="productSort === 'commission' ? 'primary' : 'default'"
                :plain="productSort !== 'commission'"
                @click="productSort = productSort === 'commission' ? '' : 'commission'; loadProducts()"
              >佣金优先</van-button>
            </div>
            <div v-if="productsLoading" class="list-loading"><van-loading size="20" /></div>
            <div v-else-if="products.length" class="product-list">
              <div v-for="p in products" :key="p.id" class="product-card">
                <div class="pc-cover">
                  <van-image :src="p.cover_img || '/storage/brand/logo.png'" width="74" height="74" radius="8" fit="cover" />
                </div>
                <div class="pc-body">
                  <div class="pc-title">{{ p.title }}</div>
                  <div class="pc-sub">{{ p.subtitle }}</div>
                  <div class="pc-meta">
                    <span v-if="p.monthly_fee">¥{{ p.monthly_fee }}/月</span>
                    <span v-if="p.data_general">{{ p.data_general }}</span>
                    <span v-if="p.contract_period">{{ p.contract_period }}</span>
                  </div>
                  <div class="pc-bottom">
                    <span v-if="commissionView && p.upstream_commission" class="commission">
                      佣金 ¥{{ p.upstream_commission }} · {{ p.rebate_type === 2 ? '秒返' : '月返' }}
                    </span>
                    <span v-else class="muted">{{ p.sale_price > 0 ? '售价 ¥' + p.sale_price : '免费申领' }}</span>
                    <van-button v-if="can.link" size="mini" type="primary" @click="openProductCard(p)">发卡片</van-button>
                  </div>
                </div>
              </div>
            </div>
            <van-empty v-else image="search" description="暂无推荐产品" />
          </div>
        </van-tab>

        <!-- ============ 工具 ============ -->
        <van-tab title="工具">
          <div class="page">
            <section class="card">
              <div class="card-title"><span>快捷链接</span></div>
              <van-cell
                v-if="quickLinks.shop"
                title="复制店铺链接"
                icon="shop-o"
                is-link
                @click="copyText(quickLinks.shop)"
              />
              <van-cell
                v-if="quickLinks.query"
                title="复制查单链接"
                icon="search"
                is-link
                @click="copyText(quickLinks.query)"
              />
              <van-cell
                v-if="quickLinks.photo"
                title="复制照片补传链接"
                icon="photograph"
                is-link
                @click="copyText(quickLinks.photo)"
              />
              <div v-if="!quickLinks.shop" class="muted">暂无可发送的链接</div>
            </section>

            <section class="card">
              <div class="card-title"><span>专属下单链接</span></div>
              <div class="muted">客户打开链接下单，订单会自动关联到该客户。</div>
              <van-button
                v-if="can.link"
                class="block-btn"
                type="primary"
                :loading="linkLoading"
                @click="generateLink"
              >生成专属链接</van-button>
            </section>

            <section class="card">
              <div class="card-title"><span>转交客户</span></div>
              <div class="muted">转交后客户档案归新服务人，历史订单归属不变。</div>
              <div v-if="can.transfer" class="transfer-row">
                <van-field
                  v-model="transferLabel"
                  readonly
                  is-link
                  placeholder="选择新服务人"
                  @click="openTransfer"
                />
              </div>
              <van-empty v-else image="search" description="没有转交权限" />
            </section>

            <section class="card">
              <div class="card-title"><span>快捷操作</span></div>
              <van-cell title="客户手机号" :value="customer?.primary_phone || '—'" is-link @click="copyText(customer?.primary_phone)" />
              <van-cell title="复制客户姓名" :value="customer?.name || '—'" is-link @click="copyText(customer?.name)" />
              <van-cell title="刷新客户资料" is-link @click="refreshContext" />
            </section>
          </div>
        </van-tab>
      </van-tabs>

      <!-- 延迟跟进 -->
      <van-popup v-model:show="deferVisible" position="bottom" round>
        <div class="popup-body">
          <div class="popup-title">延后跟进</div>
          <div class="defer-list">
            <van-button block plain @click="doDefer(1)">1 小时后</van-button>
            <van-button block plain @click="doDefer(4)">4 小时后</van-button>
            <van-button block plain @click="doDefer(24)">明天同一时间</van-button>
            <van-button block plain @click="doDefer(72)">3 天后</van-button>
          </div>
        </div>
      </van-popup>

      <!-- 转交 -->
      <van-popup v-model:show="transferVisible" position="bottom" round>
        <div class="popup-body">
          <div class="popup-title">选择新服务人</div>
          <van-radio-group v-model="transferTarget">
            <van-cell-group>
              <van-cell
                v-for="a in admins"
                :key="a.id"
                :title="a.label"
                clickable
                @click="transferTarget = a.id"
              >
                <template #right-icon><van-radio :name="a.id" /></template>
              </van-cell>
            </van-cell-group>
          </van-radio-group>
          <van-button class="block-btn" type="primary" :loading="transferLoading" @click="submitTransfer">确认转交</van-button>
        </div>
      </van-popup>

      <!-- 产品卡片 -->
      <van-popup v-model:show="cardVisible" position="bottom" round>
        <div class="popup-body card-popup">
          <div class="popup-title">{{ cardInfo?.product?.title || '产品卡片' }}</div>
          <van-image v-if="posterData" :src="posterData" width="250" height="333" class="poster-img" />
          <div v-if="posterData" class="muted center">长按海报图片保存，发送给客户即可</div>
          <van-image v-if="qrData" :src="qrData" width="180" height="180" class="qr-img" />
          <div class="muted center">客户扫码打开产品详情，下单自动关联当前客户</div>
          <div class="link-row">
            <van-field :model-value="cardInfo?.link?.url || ''" readonly />
            <van-button size="small" type="primary" @click="copyText(cardInfo?.link?.url)">复制链接</van-button>
          </div>
        </div>
      </van-popup>

      <!-- 专属链接 -->
      <van-popup v-model:show="linkVisible" position="bottom" round>
        <div class="popup-body">
          <div class="popup-title">客户专属链接</div>
          <van-field :model-value="linkInfo?.url || ''" readonly />
          <div class="muted">有效期至 {{ linkInfo?.expires_at || '—' }}</div>
          <div class="popup-actions">
            <van-button plain @click="linkVisible = false">关闭</van-button>
            <van-button type="primary" @click="copyText(linkInfo?.url)">复制链接</van-button>
          </div>
        </div>
      </van-popup>
    </template>
  </div>
</template>

<script setup lang="ts">
  import { computed, onMounted, ref, watch } from 'vue';
  import QRCode from 'qrcode';
  import { showConfirmDialog, showToast } from 'vant';
  import {
    exchange, getToken, setToken, clearToken, oauthUrl,
    getContext, getProducts, getOrders, getJsConfig, getAdmins,
    saveTags, addNote, transferCustomer, completeRun, deferRun,
    createLink, createProductCard,
  } from './api';

  const loading = ref(true);
  const error = ref('');
  const external = ref('');
  const data = ref<any>(null);
  const tab = ref(0);

  const customer = computed(() => data.value?.customer || null);
  const can = computed(() => data.value?.can || {});
  const notes = computed(() => data.value?.notes || []);
  const serviceName = computed(() => data.value?.service_admin?.name || '');
  const quickLinks = computed(() => data.value?.quick_links || {});

  const orderList = ref<any[]>([]);
  const orderTotal = ref(0);
  const orderStatus = ref<number | undefined>();
  const orderLoading = ref(false);
  const orderMoreLoading = ref(false);
  const orderPage = ref(1);
  const orders = computed(() => orderList.value);
  const orderFilters = [
    { label: '全部', value: undefined as number | undefined },
    { label: '待处理', value: 1 },
    { label: '已提交', value: 2 },
    { label: '已完成', value: 3 },
    { label: '失败', value: 4 },
    { label: '异常', value: 5 },
  ];
  const manualTags = computed(() => (data.value?.tags || []).filter((t: any) => t.tag_type === 'manual').map((t: any) => t.tag));
  const wecomTags = computed(() => (data.value?.tags || []).filter((t: any) => t.tag_type !== 'manual').map((t: any) => t.tag));

  const tagInput = ref('');
  const noteInput = ref('');

  const products = ref<any[]>([]);
  const productsLoading = ref(false);
  const commissionView = ref(false);
  const keyword = ref('');
  const operator = ref('');
  const productSort = ref('');
  const operators = [
    { label: '全部', value: '' },
    { label: '移动', value: 'mobile' },
    { label: '联通', value: 'unicom' },
    { label: '电信', value: 'telecom' },
    { label: '广电', value: 'broadcast' },
  ];

  const admins = ref<any[]>([]);
  const transferVisible = ref(false);
  const transferTarget = ref<number>();
  const transferLabel = ref('');
  const transferLoading = ref(false);

  const linkVisible = ref(false);
  const linkInfo = ref<any>(null);
  const linkLoading = ref(false);

  const cardVisible = ref(false);
  const cardInfo = ref<any>(null);
  const qrData = ref('');
  const posterData = ref('');

  const deferVisible = ref(false);

  const money = (v: any) => Number(v || 0).toFixed(2);
  const shortTime = (v: any) => (v ? String(v).slice(5, 16) : '—');
  const sourceText = (v: string) => ({ contact_way: '活码添加', manual: '手工/导入', import: '通讯录同步', order: '订单匹配' } as Record<string, string>)[v] || '客户';
  const ageGender = computed(() => {
    const c = customer.value || {};
    const sex = { 1: '男', 2: '女' }[c.gender as number] || '';
    return [c.age ? c.age + ' 岁' : '', sex].filter(Boolean).join(' / ') || '—';
  });
  const followStatus = (v: number) => ({ 0: '待处理', 1: '处理中', 2: '已延后' } as Record<number, string>)[v] || '—';
  const followTagType = (v: number) => (v === 2 ? 'warning' : v === 1 ? 'primary' : 'default');
  const orderTagType = (v: number) => ({ 1: 'primary', 2: 'primary', 3: 'success', 4: 'danger', 5: 'warning' } as Record<number, string>)[v] || 'default';

  async function boot() {
    loading.value = true;
    error.value = '';
    const q = new URLSearchParams(location.search);
    if (q.get('wecom_error')) {
      error.value = q.get('wecom_error') || '企业微信授权失败';
      loading.value = false;
      return;
    }
    try {
      if (q.get('wecom_token')) {
        const res = await exchange(q.get('wecom_token') as string);
        setToken(res.token);
        q.delete('wecom_token');
        const qs = q.toString();
        history.replaceState(null, '', location.pathname + (qs ? '?' + qs : ''));
      }
      if (!getToken()) {
        if (!/wxwork/i.test(navigator.userAgent)) {
          error.value = '客户助手需要在企业微信中打开，请从聊天工具栏进入。';
          loading.value = false;
          return;
        }
        location.href = oauthUrl();
        return;
      }
      external.value = await resolveExternal();
      if (!external.value) {
        error.value = '未获取到当前客户，请从企业微信聊天工具栏重新打开。';
        loading.value = false;
        return;
      }
      await loadContext();
    } catch (e: any) {
      if (e?.code === 401 && getToken()) return; // 拦截器正在跳转 OAuth
      error.value = e?.message || '加载失败';
      loading.value = false;
    }
  }

  async function resolveExternal(): Promise<string> {
    const q = new URLSearchParams(location.search);
    const fromQuery = (q.get('external_userid') || '').trim();
    // 规范做法：JS-SDK getCurExternalContact 才是当前会话客户；
    // URL 参数只作为 JS-SDK 不可用时的兜底，后端仍会校验员工-客户关系。
    try {
      const byWx = await getExternalByJsSdk();
      if (byWx) return byWx;
    } catch {
      /* fallback */
    }
    return fromQuery;
  }

  async function loadContext() {
    loading.value = true;
    error.value = '';
    try {
      const res = await getContext(external.value);
      if (!res?.found) {
        error.value = res?.message || '客户档案不存在';
        loading.value = false;
        return;
      }
      data.value = res;
      orderList.value = res.orders || [];
      orderTotal.value = Number(res.order_total ?? orderList.value.length);
      orderStatus.value = undefined;
      orderPage.value = 1;
      loading.value = false;
      if (tab.value === 1) loadProducts();
    } catch (e: any) {
      if (e?.code === 401) return;
      error.value = e?.message || '客户信息加载失败';
      loading.value = false;
    }
  }

  async function refreshContext() {
    showToast('正在刷新…');
    await loadContext();
  }

  async function loadProducts() {
    if (!external.value) return;
    productsLoading.value = true;
    try {
      const res = await getProducts(external.value, keyword.value, operator.value, productSort.value);
      products.value = res?.list || [];
      commissionView.value = !!res?.commission_view;
    } catch (e: any) {
      showToast(e?.message || '产品加载失败');
    } finally {
      productsLoading.value = false;
    }
  }

  async function selectOrderStatus(status: number | undefined) {
    orderStatus.value = status;
    orderPage.value = 1;
    orderLoading.value = true;
    try {
      const res = await getOrders(external.value, status, 1);
      orderList.value = res?.list || [];
      orderTotal.value = Number(res?.total ?? orderList.value.length);
    } catch (e: any) {
      showToast(e?.message || '订单加载失败');
    } finally {
      orderLoading.value = false;
    }
  }

  async function loadMoreOrders() {
    if (orderMoreLoading.value) return;
    orderMoreLoading.value = true;
    try {
      const next = orderPage.value + 1;
      const res = await getOrders(external.value, orderStatus.value, next);
      orderPage.value = next;
      orderList.value = [...orderList.value, ...(res?.list || [])];
      orderTotal.value = Number(res?.total ?? orderTotal.value);
    } catch (e: any) {
      showToast(e?.message || '加载失败');
    } finally {
      orderMoreLoading.value = false;
    }
  }

  async function addTag() {
    const tag = tagInput.value.trim();
    if (!tag) return;
    if ([...manualTags.value, ...wecomTags.value].includes(tag)) {
      showToast('标签已存在');
      return;
    }
    try {
      await saveTags(external.value, [...manualTags.value, tag]);
      tagInput.value = '';
      await loadContext();
      showToast('已添加');
    } catch (e: any) {
      showToast(e?.message || '添加失败');
    }
  }

  async function removeTag(tag: string) {
    try {
      await saveTags(external.value, manualTags.value.filter((t: string) => t !== tag));
      await loadContext();
    } catch (e: any) {
      showToast(e?.message || '删除失败');
    }
  }

  async function submitNote() {
    if (!noteInput.value.trim()) {
      showToast('请填写备注');
      return;
    }
    try {
      await addNote(external.value, noteInput.value.trim());
      noteInput.value = '';
      await loadContext();
      showToast('备注已添加');
    } catch (e: any) {
      showToast(e?.message || '备注失败');
    }
  }

  async function doComplete() {
    const runId = data.value?.follow?.id;
    if (!runId) return;
    try {
      await showConfirmDialog({ title: '完成跟进', message: '确认完成当前跟进节点？' });
      await completeRun(external.value, runId);
      showToast('已完成');
      await loadContext();
    } catch (e: any) {
      if (e === 'cancel') return;
      showToast(e?.message || '操作失败');
    }
  }

  async function doDefer(hours: number) {
    const runId = data.value?.follow?.id;
    if (!runId) return;
    const t = new Date(Date.now() + hours * 3600 * 1000);
    const pad = (n: number) => String(n).padStart(2, '0');
    const nextAt = `${t.getFullYear()}-${pad(t.getMonth() + 1)}-${pad(t.getDate())} ${pad(t.getHours())}:${pad(t.getMinutes())}:00`;
    try {
      await deferRun(external.value, runId, nextAt);
      deferVisible.value = false;
      showToast('已延后');
      await loadContext();
    } catch (e: any) {
      showToast(e?.message || '操作失败');
    }
  }

  async function openTransfer() {
    transferLabel.value = serviceName.value || '';
    transferVisible.value = true;
    if (!admins.value.length) {
      try {
        admins.value = await getAdmins();
      } catch (e: any) {
        showToast(e?.message || '员工列表加载失败');
      }
    }
  }

  async function submitTransfer() {
    if (!transferTarget.value) {
      showToast('请选择新服务人');
      return;
    }
    transferLoading.value = true;
    try {
      await transferCustomer(external.value, transferTarget.value);
      transferVisible.value = false;
      const a = admins.value.find((x) => x.id === transferTarget.value);
      transferLabel.value = a?.label || '';
      showToast('已转交');
      await loadContext();
    } catch (e: any) {
      showToast(e?.message || '转交失败');
    } finally {
      transferLoading.value = false;
    }
  }

  async function generateLink() {
    linkLoading.value = true;
    try {
      linkInfo.value = await createLink(external.value);
      linkVisible.value = true;
    } catch (e: any) {
      showToast(e?.message || '生成失败');
    } finally {
      linkLoading.value = false;
    }
  }

  async function openProductCard(p: any) {
    try {
      const res = await createProductCard(external.value, p.id);
      cardInfo.value = res;
      qrData.value = await QRCode.toDataURL(res.link.url, { width: 440, margin: 1 });
      posterData.value = '';
      cardVisible.value = true;
      try {
        posterData.value = await buildPoster(res.product, qrData.value);
      } catch {
        // 封面图跨域导致画布被污染时，仍保留二维码与链接
      }
    } catch (e: any) {
      showToast(e?.message || '生成卡片失败');
    }
  }

  /** 生成 750×1000 产品海报（长按保存后手动发给客户） */
  async function buildPoster(product: any, qr: string): Promise<string> {
    const canvas = document.createElement('canvas');
    canvas.width = 750;
    canvas.height = 1000;
    const ctx = canvas.getContext('2d');
    if (!ctx) return '';
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, 750, 1000);
    // 顶部色块
    const grad = ctx.createLinearGradient(0, 0, 750, 360);
    grad.addColorStop(0, '#165dff');
    grad.addColorStop(1, '#5b8dff');
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, 750, 360);

    if (product?.cover_img) {
      try {
        const img = await loadImage(product.cover_img);
        const ratio = Math.max(750 / img.width, 360 / img.height);
        const w = img.width * ratio;
        const h = img.height * ratio;
        ctx.drawImage(img, (750 - w) / 2, (360 - h) / 2, w, h);
      } catch {
        /* 封面跨域/损坏时保留色块 */
      }
    }

    ctx.fillStyle = '#1d2129';
    ctx.font = 'bold 34px sans-serif';
    drawWrap(ctx, product?.title || '号卡办理', 52, 430, 646, 46, 2);
    ctx.fillStyle = '#86909c';
    ctx.font = '22px sans-serif';
    drawWrap(ctx, product?.subtitle || '', 52, 540, 646, 34, 2);

    if (product?.monthly_fee) {
      ctx.fillStyle = '#f53f3f';
      ctx.font = 'bold 46px sans-serif';
      ctx.fillText(`¥${product.monthly_fee}`, 52, 660);
      ctx.fillStyle = '#86909c';
      ctx.font = '20px sans-serif';
      ctx.fillText('/月', 52 + ctx.measureText(`¥${product.monthly_fee}`).width + 6, 660);
    }
    if (product?.data_general) {
      ctx.fillStyle = '#4e5969';
      ctx.font = '24px sans-serif';
      ctx.fillText(String(product.data_general), 52, 710);
    }

    ctx.fillStyle = '#f2f3f5';
    ctx.fillRect(52, 760, 646, 1);
    ctx.fillStyle = '#1d2129';
    ctx.font = 'bold 24px sans-serif';
    ctx.fillText('扫码办理', 52, 860);
    ctx.fillStyle = '#86909c';
    ctx.font = '18px sans-serif';
    ctx.fillText('下单自动关联服务人', 52, 895);
    ctx.fillText('长按识别二维码', 52, 925);

    try {
      const qrImg = await loadImage(qr);
      ctx.drawImage(qrImg, 500, 780, 198, 198);
    } catch {
      /* ignore */
    }

    return canvas.toDataURL('image/jpeg', 0.92);
  }

  function loadImage(src: string): Promise<HTMLImageElement> {
    return new Promise((resolve, reject) => {
      const img = new Image();
      img.crossOrigin = 'anonymous';
      img.onload = () => resolve(img);
      img.onerror = () => reject(new Error('图片加载失败'));
      img.src = src;
    });
  }

  function drawWrap(ctx: CanvasRenderingContext2D, text: string, x: number, y: number, maxWidth: number, lineHeight: number, maxLines: number) {
    let line = '';
    let lines = 0;
    for (const ch of String(text)) {
      const test = line + ch;
      if (ctx.measureText(test).width > maxWidth && line !== '') {
        ctx.fillText(line, x, y + lines * lineHeight);
        lines++;
        line = ch;
        if (lines >= maxLines) break;
      } else {
        line = test;
      }
    }
    if (lines < maxLines && line !== '') ctx.fillText(line, x, y + lines * lineHeight);
  }

  async function copyText(text: any) {
    const v = text === null || text === undefined ? '' : String(text);
    if (!v) {
      showToast('没有可复制的内容');
      return;
    }
    try {
      await navigator.clipboard.writeText(v);
      showToast('已复制');
      return;
    } catch {
      /* 非安全上下文降级 */
    }
    const ta = document.createElement('textarea');
    ta.value = v;
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    try {
      document.execCommand('copy');
      showToast('已复制');
    } catch {
      showToast('复制失败，请长按选择');
    }
    document.body.removeChild(ta);
  }

  function retry() {
    if (error.value.includes('授权') || error.value.includes('绑定')) {
      clearToken();
      location.href = oauthUrl();
      return;
    }
    boot();
  }

  watch(tab, (v) => {
    if (v === 1 && !products.value.length) loadProducts();
  });

  /* ---------------- 企业微信 JS-SDK ---------------- */
  async function loadWx(): Promise<any> {
    if ((window as any).wx) return (window as any).wx;
    await new Promise<void>((resolve, reject) => {
      const s = document.createElement('script');
      s.src = 'https://res.wx.qq.com/open/js/jweixin-1.6.0.js';
      s.onload = () => resolve();
      s.onerror = () => reject(new Error('企业微信 JS-SDK 加载失败'));
      document.head.appendChild(s);
    });
    return (window as any).wx;
  }

  async function getExternalByJsSdk(): Promise<string> {
    const cfg = await getJsConfig(location.href.split('#')[0]);
    const wx = await loadWx();
    await new Promise<void>((resolve, reject) => {
      wx.config({
        beta: true,
        debug: false,
        appId: cfg.corpId,
        timestamp: cfg.timestamp,
        nonceStr: cfg.nonceStr,
        signature: cfg.signature,
        jsApiList: cfg.jsApiList || ['getCurExternalContact'],
      });
      wx.ready(() => resolve());
      wx.error((err: any) => reject(new Error(err?.errMsg || 'JS-SDK 配置失败')));
    });
    await new Promise<void>((resolve) => {
      if (!wx.agentConfig) return resolve();
      wx.agentConfig({
        corpid: cfg.corpId,
        agentid: Number(cfg.agentId),
        timestamp: cfg.timestamp,
        nonceStr: cfg.nonceStr,
        signature: cfg.signature,
        jsApiList: cfg.jsApiList || ['getCurExternalContact'],
        success: () => resolve(),
        fail: () => resolve(),
      });
    });
    return await new Promise<string>((resolve) => {
      wx.invoke('getCurExternalContact', {}, (res: any) => {
        resolve(String(res?.userId || res?.userid || res?.external_userid || ''));
      });
    });
  }

  onMounted(boot);
</script>

<style scoped>
  .app {
    min-height: 100vh;
    padding-bottom: 20px;
  }

  .full-state {
    min-height: 88vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 12px;
    padding: 32px;
    text-align: center;
  }

  .state-title {
    font-size: 17px;
    font-weight: 600;
  }

  .state-desc {
    color: var(--wecom-text-3);
    line-height: 1.7;
    font-size: 13px;
  }

  .hero {
    position: relative;
    padding: 22px 18px 16px;
    color: #fff;
    overflow: hidden;
  }

  .hero-bg {
    position: absolute;
    inset: 0;
    background: linear-gradient(115deg, #165dff, #3c7bff 58%, #5b8dff);
  }

  .hero-body {
    position: relative;
    display: flex;
    align-items: center;
    gap: 12px;
  }

  .avatar-wrap {
    flex: 0 0 auto;
  }

  .avatar-text {
    width: 48px;
    height: 48px;
    border-radius: 50%;
    background: rgba(255, 255, 255, 0.22);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
    font-weight: 600;
  }

  .hero-meta {
    min-width: 0;
    flex: 1;
  }

  .hero-name {
    font-size: 18px;
    font-weight: 600;
    line-height: 1.3;
  }

  .hero-sub {
    margin-top: 4px;
    font-size: 12px;
    opacity: 0.86;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .hero-stats {
    position: relative;
    display: flex;
    margin-top: 18px;
    padding-top: 14px;
    border-top: 1px solid rgba(255, 255, 255, 0.22);
  }

  .hs-item {
    flex: 1;
    text-align: center;
  }

  .hs-item b {
    display: block;
    font-size: 19px;
    font-weight: 600;
    letter-spacing: -0.3px;
  }

  .hs-item span {
    font-size: 11px;
    opacity: 0.82;
  }

  .main-tabs {
    --van-tabs-nav-background: #fff;
  }

  .page {
    padding: 12px;
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  .card {
    background: #fff;
    border-radius: 10px;
    padding: 14px;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.03);
  }

  .card-title {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 8px;
    font-size: 14px;
    font-weight: 600;
  }

  .card :deep(.van-cell) {
    padding-left: 0;
    padding-right: 0;
  }

  .copyable {
    cursor: pointer;
  }

  .muted {
    color: var(--wecom-text-3);
    font-size: 12px;
    line-height: 1.6;
  }

  .tag-list {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    padding: 2px 0 8px;
  }

  .inline-add {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 4px;
  }

  .inline-add :deep(.van-field) {
    flex: 1;
    background: #f7f8fa;
    border-radius: 6px;
    padding: 6px 10px;
  }

  .follow-node {
    font-size: 14px;
    font-weight: 500;
    margin-bottom: 4px;
  }

  .follow-actions {
    display: flex;
    gap: 10px;
    margin-top: 12px;
  }

  .order-filters {
    display: flex;
    gap: 6px;
    overflow-x: auto;
    padding: 2px 0 8px;
  }

  .more-btn {
    margin-top: 10px;
  }

  .order-list {
    display: flex;
    flex-direction: column;
  }

  .order-item {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    padding: 10px 0;
    border-top: 1px solid #f0f1f3;
  }

  .order-item:first-child {
    border-top: none;
  }

  .oi-main {
    min-width: 0;
  }

  .oi-title {
    font-size: 13px;
    line-height: 20px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .oi-sub {
    margin-top: 2px;
    color: var(--wecom-text-3);
    font-size: 11px;
  }

  .oi-right {
    flex: 0 0 auto;
    text-align: right;
  }

  .oi-money {
    font-size: 14px;
    font-weight: 600;
    color: #f53f3f;
  }

  .note-add {
    margin-bottom: 10px;
  }

  .note-add :deep(.van-field) {
    background: #f7f8fa;
    border-radius: 6px;
    margin-bottom: 8px;
  }

  .note-item {
    padding: 10px 0;
    border-top: 1px solid #f0f1f3;
  }

  .note-item:first-child {
    border-top: none;
  }

  .note-meta {
    color: var(--wecom-text-3);
    font-size: 11px;
  }

  .note-text {
    margin-top: 4px;
    font-size: 13px;
    line-height: 1.6;
    white-space: pre-wrap;
    word-break: break-word;
  }

  .search-bar :deep(.van-search) {
    padding: 0;
    background: transparent;
  }

  .filter-row {
    display: flex;
    gap: 8px;
    overflow-x: auto;
    padding: 2px 0 4px;
  }

  .list-loading {
    padding: 30px;
    text-align: center;
  }

  .product-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }

  .product-card {
    display: flex;
    gap: 12px;
    background: #fff;
    border-radius: 10px;
    padding: 12px;
  }

  .pc-cover {
    flex: 0 0 auto;
  }

  .pc-body {
    flex: 1;
    min-width: 0;
  }

  .pc-title {
    font-size: 14px;
    font-weight: 600;
    line-height: 1.35;
  }

  .pc-sub {
    margin-top: 3px;
    color: var(--wecom-text-3);
    font-size: 11px;
    line-height: 1.5;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
  }

  .pc-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 6px;
    font-size: 11px;
    color: #4e5969;
  }

  .pc-bottom {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-top: 8px;
  }

  .commission {
    color: #f53f3f;
    font-size: 12px;
    font-weight: 500;
  }

  .block-btn {
    width: 100%;
    margin-top: 12px;
  }

  .transfer-row {
    margin-top: 10px;
  }

  .transfer-row :deep(.van-field) {
    background: #f7f8fa;
    border-radius: 6px;
  }

  .popup-body {
    padding: 20px 18px calc(20px + env(safe-area-inset-bottom));
  }

  .popup-title {
    font-size: 16px;
    font-weight: 600;
    margin-bottom: 14px;
  }

  .defer-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }

  .card-popup {
    text-align: center;
  }

  .qr-img {
    margin: 4px auto 10px;
    display: block;
  }

  .poster-img {
    margin: 4px auto 10px;
    display: block;
    border-radius: 8px;
  }

  .center {
    text-align: center;
  }

  .link-row {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 12px;
  }

  .link-row :deep(.van-field) {
    flex: 1;
    background: #f7f8fa;
    border-radius: 6px;
  }

  .popup-actions {
    display: flex;
    gap: 10px;
    margin-top: 16px;
  }

  .popup-actions .van-button {
    flex: 1;
  }
</style>
