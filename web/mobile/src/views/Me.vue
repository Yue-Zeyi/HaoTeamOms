<template>
  <div class="page me-page">
    <!-- 资料卡 -->
    <div class="profile">
      <div class="p-row">
        <div class="avatar">{{ avatarText }}</div>
        <div class="p-main">
          <p class="p-name">
            {{ user.name || '未命名' }}
            <span v-if="user.isSuper" class="p-role">超级管理员</span>
          </p>
          <p class="p-sub">@{{ user.username || '—' }} · {{ permText }}</p>
        </div>
      </div>
      <div class="p-foot">
        <span class="pf-item">
          <van-icon name="clock-o" />
          最近登录 {{ lastLoginText }}
        </span>
        <span v-if="user.lastLoginIp" class="pf-item">
          <van-icon name="location-o" />
          {{ user.lastLoginIp }}
        </span>
      </div>
    </div>

    <!-- 我的店铺 -->
    <div class="card">
      <div class="card-title">
        <span>我的店铺</span>
        <span class="extra link" @click="copyShop">复制链接</span>
      </div>
      <p class="shop-link mono">{{ shopLink || '正在获取店铺码…' }}</p>
      <div class="shop-btns">
        <van-button size="small" type="primary" plain block @click="openShop">打开店铺</van-button>
        <van-button size="small" plain block @click="openShopSettings">店铺设置</van-button>
      </div>
    </div>

    <!-- 账号与安全 -->
    <div class="card">
      <div class="card-title"><span>账号与安全</span></div>
      <van-cell-group :border="false" class="plain-cells">
        <van-cell title="修改密码" is-link @click="openPwd" />
        <van-cell title="最近登录" :value="lastLoginFull" />
        <van-cell title="登录 IP" :value="user.lastLoginIp || '—'" />
      </van-cell-group>
    </div>

    <!-- 应用 -->
    <div class="card">
      <div class="card-title"><span>应用</span></div>
      <van-cell-group :border="false" class="plain-cells">
        <van-cell title="电脑版后台" label="功能更完整，适合批量处理" is-link @click="toDesktop" />
        <van-cell title="客户端版本" :value="version" />
      </van-cell-group>
    </div>

    <div class="me-actions">
      <van-button block round type="danger" plain @click="onLogout">退出登录</van-button>
    </div>
    <p class="me-tip">HaoTeam OMS 移动端 · 仅包含常用业务功能</p>

    <!-- 修改密码 -->
    <van-popup v-model:show="pwdVisible" position="bottom" round>
      <div class="sheet">
        <div class="sheet-head">
          <span class="sh-title">修改密码</span>
          <van-icon name="cross" class="sh-close" @click="pwdVisible = false" />
        </div>
        <div class="sheet-body">
          <van-form @submit="savePwd">
            <van-field
              v-model="pwd.old"
              type="password"
              label="原密码"
              placeholder="当前登录密码"
              :rules="[{ required: true, message: '请输入原密码' }]"
            />
            <van-field
              v-model="pwd.next"
              type="password"
              label="新密码"
              placeholder="至少 8 位，需含字母和数字"
              :rules="[{ validator: pwdRule, message: '至少 8 位且同时包含字母和数字' }]"
            />
            <van-field
              v-model="pwd.confirm"
              type="password"
              label="确认新密码"
              placeholder="再输入一次新密码"
              :rules="[{ validator: confirmRule, message: '两次输入的新密码不一致' }]"
            />
            <p class="sheet-hint">修改成功后需要重新登录。</p>
            <div class="sheet-actions">
              <van-button block round type="primary" native-type="submit" :loading="pwdSaving">确认修改</van-button>
            </div>
          </van-form>
        </div>
      </div>
    </van-popup>

    <!-- 店铺设置 -->
    <van-popup v-model:show="shopVisible" position="bottom" round :style="{ maxHeight: '86%' }">
      <div class="sheet shop-sheet">
        <div class="sheet-head">
          <span class="sh-title">店铺设置</span>
          <van-icon name="cross" class="sh-close" @click="shopVisible = false" />
        </div>
        <div class="sheet-body">
          <van-loading v-if="shopLoading" class="loading" size="24" vertical>加载中…</van-loading>
          <template v-else>
            <p class="sheet-hint top">
              不填则跟随主系统；顾客打开你的店铺链接时看到的就是这里的内容。
            </p>
            <van-form @submit="saveShop">
              <van-field v-model="shopForm.site_name" label="店铺名称" :placeholder="ph('site_name')" />
              <van-field v-model="shopForm.site_contact" label="客服方式" :placeholder="ph('site_contact')" />
              <van-field v-model="shopForm.h5_slogan" label="首页标语" :placeholder="ph('h5_slogan')" />
              <van-field v-model="shopForm.h5_notice" label="店铺公告" type="textarea" rows="2" autosize :placeholder="ph('h5_notice')" />
              <van-field v-model="shopForm.h5_footer" label="页脚文案" type="textarea" rows="2" autosize :placeholder="ph('h5_footer')" />
              <p class="sheet-hint">店铺 Logo、客服二维码请在电脑版后台设置。</p>
              <div class="sheet-actions">
                <van-button block round type="primary" native-type="submit" :loading="shopSaving">保存</van-button>
              </div>
            </van-form>
          </template>
        </div>
      </div>
    </van-popup>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { showConfirmDialog, showSuccessToast, showToast } from 'vant';
import { get, post } from '@/api/request';
import { useUserStore } from '@/store/user';
import { clearToken } from '@/utils/token';
import { copyText } from '@/utils/clipboard';

const router = useRouter();
const user = useUserStore();
const version = computed(() => __APP_VERSION__ || '—');

const avatarText = computed(() => (user.name || user.username || 'U').slice(0, 1).toUpperCase());
const permText = computed(() =>
  user.isSuper ? '全部权限' : `${user.permissions.length} 项权限`,
);
const shopLink = computed(() => (user.shopCode ? `${location.origin}/site/s/${user.shopCode}` : ''));

const lastLoginText = computed(() => {
  const v = user.lastLoginAt;
  if (!v) return '—';
  return v.slice(5, 16);
});
const lastLoginFull = computed(() => user.lastLoginAt || '—');

/* ---------- 店铺 ---------- */
function openShop() {
  if (!shopLink.value) {
    showToast('店铺码获取失败，请稍后重试');
    return;
  }
  window.open(shopLink.value, '_blank');
}
async function copyShop() {
  if (!shopLink.value) {
    showToast('店铺码获取失败，请稍后重试');
    return;
  }
  await copyText(shopLink.value, '店铺链接已复制');
}

const shopVisible = ref(false);
const shopLoading = ref(false);
const shopSaving = ref(false);
const shopRaw = ref<Record<string, any>>({});
const shopBaseline = ref<Record<string, any>>({});
const shopForm = reactive({ site_name: '', site_contact: '', h5_slogan: '', h5_notice: '', h5_footer: '' });

function ph(key: string) {
  const v = shopBaseline.value?.[key];
  return v ? `主系统：${v}` : '不填跟随主系统';
}

async function openShopSettings() {
  shopVisible.value = true;
  if (shopLoading.value) return;
  shopLoading.value = true;
  try {
    const d: any = await get('/admin/admin/myShop');
    shopRaw.value = d?.shop_config && typeof d.shop_config === 'object' ? d.shop_config : {};
    shopBaseline.value = d?.shop_baseline && typeof d.shop_baseline === 'object' ? d.shop_baseline : {};
    if (d?.shop_code) user.shopCode = String(d.shop_code);
    shopForm.site_name = String(shopRaw.value.site_name || '');
    shopForm.site_contact = String(shopRaw.value.site_contact || '');
    shopForm.h5_slogan = String(shopRaw.value.h5_slogan || '');
    shopForm.h5_notice = String(shopRaw.value.h5_notice || '');
    shopForm.h5_footer = String(shopRaw.value.h5_footer || '');
  } catch {
    showToast('店铺设置加载失败');
  } finally {
    shopLoading.value = false;
  }
}

async function saveShop() {
  if (shopSaving.value) return;
  shopSaving.value = true;
  try {
    // 图片项原样带回，避免只改文字时把已配置的 Logo / 二维码清掉
    const payload = {
      site_name: shopForm.site_name,
      site_contact: shopForm.site_contact,
      h5_slogan: shopForm.h5_slogan,
      h5_notice: shopForm.h5_notice,
      h5_footer: shopForm.h5_footer,
      site_logo: shopRaw.value.site_logo || '',
      site_service_qr: shopRaw.value.site_service_qr || '',
    };
    await post('/admin/admin/saveMyShop', { shop_config: payload });
    showSuccessToast('已保存');
    shopVisible.value = false;
  } catch (e: any) {
    showToast(e?.message || '保存失败');
  } finally {
    shopSaving.value = false;
  }
}

/* ---------- 修改密码 ---------- */
const pwdVisible = ref(false);
const pwdSaving = ref(false);
const pwd = reactive({ old: '', next: '', confirm: '' });

function openPwd() {
  pwd.old = '';
  pwd.next = '';
  pwd.confirm = '';
  pwdVisible.value = true;
}
function pwdRule(v: string) {
  return v.length >= 8 && /[A-Za-z]/.test(v) && /\d/.test(v);
}
function confirmRule(v: string) {
  return v === pwd.next;
}
async function savePwd() {
  if (pwdSaving.value) return;
  pwdSaving.value = true;
  try {
    await post('/admin/login/changePassword', {
      old_password: pwd.old,
      new_password: pwd.next,
      confirm_password: pwd.confirm,
    });
    pwdVisible.value = false;
    showToast('密码已修改，请重新登录');
    setTimeout(() => {
      clearToken();
      user.reset();
      router.replace('/login');
    }, 800);
  } catch (e: any) {
    showToast(e?.message || '修改失败');
  } finally {
    pwdSaving.value = false;
  }
}

/* ---------- 其他 ---------- */
function toDesktop() {
  window.location.href = '/manage/';
}

async function onLogout() {
  try {
    await showConfirmDialog({ title: '退出登录', message: '退出后需要重新输入账号密码。' });
  } catch {
    return;
  }
  clearToken();
  user.reset();
  router.replace('/login');
}

onMounted(() => {
  user.fetchShop();
});
</script>

<style scoped>
.me-page { padding-bottom: calc(var(--gap) + env(safe-area-inset-bottom)); }

/* 资料卡：与登录页/工作台同一套亮蓝 */
.profile {
  padding: var(--card-pad);
  margin-bottom: var(--gap);
  background: linear-gradient(135deg, #3a66f5 0%, #5b8cff 58%, #7fa9ff 100%);
  border-radius: var(--radius);
  color: #fff;
  box-shadow: 0 10px 24px rgba(24, 64, 160, 0.18);
}
.p-row { display: flex; align-items: center; gap: 12px; }
.avatar {
  flex: none;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 52px;
  height: 52px;
  background: rgba(255, 255, 255, 0.22);
  border: 1px solid rgba(255, 255, 255, 0.4);
  border-radius: 50%;
  font-size: 22px;
  font-weight: 600;
}
.p-main { min-width: 0; }
.p-name { display: flex; align-items: center; gap: 6px; margin: 0; font-size: 17px; font-weight: 600; }
.p-role {
  padding: 0 6px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.92);
  color: #165dff;
  font-size: 11px;
  font-weight: 600;
  line-height: 18px;
}
.p-sub { margin: 4px 0 0; font-size: 12px; color: rgba(255, 255, 255, 0.82); }

.p-foot {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 14px;
  margin-top: 14px;
  padding-top: 10px;
  border-top: 1px solid rgba(255, 255, 255, 0.2);
  font-size: 11.5px;
  color: rgba(255, 255, 255, 0.85);
}
.pf-item { display: inline-flex; align-items: center; gap: 3px; }

/* 店铺卡 */
.shop-link {
  margin: 0 0 10px;
  overflow: hidden;
  font-size: 12.5px;
  line-height: 18px;
  color: var(--ink-2);
  white-space: nowrap;
  text-overflow: ellipsis;
}
.shop-btns { display: flex; gap: 10px; }
.shop-btns .van-button { flex: 1; }

/* 列表卡：去掉 cell 自带的白底与分隔线，融进卡片 */
.plain-cells { background: transparent; }
.plain-cells :deep(.van-cell) { padding: 10px 0; font-size: 14px; }
.plain-cells :deep(.van-cell::after) { left: 0; right: 0; }
.plain-cells :deep(.van-cell:last-child::after) { display: none; }
.plain-cells :deep(.van-cell__value) { color: var(--ink-3); font-size: 13px; }
.plain-cells :deep(.van-cell__label) { font-size: 12px; color: var(--ink-3); }

.me-actions { margin-top: 4px; }
.me-tip { margin: 14px 0 0; font-size: 11.5px; color: var(--ink-3); text-align: center; }

/* 弹层 */
.sheet { display: flex; flex-direction: column; height: 100%; background: var(--bg); }
.shop-sheet { height: auto; max-height: 86vh; }
.sheet-head {
  flex: none;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 14px var(--card-pad);
  background: #fff;
  border-bottom: 1px solid var(--line-light);
}
.sh-title { font-size: 16px; font-weight: 600; }
.sh-close { padding: 4px; font-size: 16px; color: var(--ink-3); }
.sheet-body { flex: 1; overflow-y: auto; padding: var(--gap); -webkit-overflow-scrolling: touch; }
.sheet :deep(.van-form) { padding: var(--gap); background: #fff; border-radius: var(--radius); }
.sheet :deep(.van-cell) { padding-left: 0; padding-right: 0; }
.sheet-hint { margin: 10px 0 0; font-size: 12px; line-height: 18px; color: var(--ink-3); }
.sheet-hint.top { margin: 0 0 10px; padding: 8px 12px; background: #fff; border-radius: 8px; }
.sheet-actions { padding: 18px 0 6px; }
.loading { padding-top: 60px; }
</style>
