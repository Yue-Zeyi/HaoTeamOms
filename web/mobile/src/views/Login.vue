<template>
  <div class="login">
    <!-- 品牌区：亮蓝渐变头图，卡片压在圆角上 -->
    <div class="login-hero">
      <span class="hb hb1"></span>
      <span class="hb hb2"></span>
      <div class="brand">
        <div class="logo-box">
          <img v-if="!logoBroken" :src="logoUrl" alt="" @error="logoBroken = true" />
          <van-icon v-else name="shop-o" size="26" color="#165DFF" />
        </div>
        <h1>HaoTeam OMS</h1>
        <p>号卡极团 · 移动工作台</p>
      </div>
    </div>

    <div class="login-inner">
      <!-- 登录卡片 -->
      <van-form class="login-card" @submit="onSubmit">
        <div class="card-head">
          <h2>欢迎回来</h2>
          <p>登录后继续处理订单与跟进任务</p>
        </div>

        <van-field
          v-model="form.username"
          name="username"
          left-icon="user-o"
          placeholder="登录账号"
          autocomplete="username"
          clearable
          :border="false"
          class="lf"
          :rules="[{ required: true, message: '请输入账号' }]"
        />
        <van-field
          v-model="form.password"
          name="password"
          :type="pwdVisible ? 'text' : 'password'"
          left-icon="lock"
          placeholder="登录密码"
          autocomplete="current-password"
          :border="false"
          class="lf"
          :right-icon="pwdVisible ? 'eye-o' : 'closed-eye'"
          @click-right-icon="pwdVisible = !pwdVisible"
          :rules="[{ required: true, message: '请输入密码' }]"
        />

        <div class="login-row">
          <van-checkbox v-model="form.remember" shape="square" icon-size="16px">{{ rememberText }}</van-checkbox>
          <span class="help">忘记密码请联系管理员</span>
        </div>

        <div v-if="error" class="login-error">
          <van-icon name="warning-o" />
          <span>{{ error }}</span>
        </div>

        <van-button
          class="login-btn"
          block
          round
          type="primary"
          native-type="submit"
          :loading="loading"
          loading-text="登录中…"
        >
          登 录
        </van-button>
      </van-form>

      <div class="login-foot">
        <p><van-icon name="shield-o" /> 账号触发人机验证时，请先在电脑端登录一次</p>
        <p class="copy">© {{ year }} HaoTeam OMS</p>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { reactive, ref, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { login, loginPolicy } from '@/api';
import { setToken } from '@/utils/token';
import { useUserStore } from '@/store/user';

const router = useRouter();
const route = useRoute();
const user = useUserStore();

const form = reactive({ username: '', password: '', remember: true });
const logoUrl = '/m/logo.png';
const logoBroken = ref(false);
const pwdVisible = ref(false);
const loading = ref(false);
const error = ref('');
const rememberText = ref('7 天免登录');
const year = new Date().getFullYear();

onMounted(async () => {
  try {
    const p = await loginPolicy();
    if (p.remember_enabled === false) {
      form.remember = false;
      rememberText.value = '本设备保持登录';
    } else {
      rememberText.value = `${p.remember_days || 7} 天免登录`;
      form.remember = Boolean(p.remember_default);
    }
  } catch {
    /* 策略读取失败不影响登录 */
  }
});

async function onSubmit() {
  if (loading.value) return;
  loading.value = true;
  error.value = '';
  try {
    const res = await login({
      username: form.username.trim(),
      password: form.password,
      remember: form.remember,
    });
    setToken(res.token, form.remember);
    await user.fetchInfo().catch(() => null);
    const redirect = typeof route.query.redirect === 'string' ? route.query.redirect : '/';
    router.replace(redirect || '/');
  } catch (e: any) {
    error.value = e?.message || '登录失败，请重试';
  } finally {
    loading.value = false;
  }
}
</script>

<style scoped>
.login {
  position: relative;
  display: flex;
  flex-direction: column;
  min-height: 100vh;
  min-height: 100dvh;
  overflow-x: hidden;
  overflow-y: auto;
  background: #f5f8ff;
}

/* 顶部品牌区：亮蓝渐变，底部大圆角，登录卡压上去 */
.login-hero {
  position: relative;
  flex: none;
  padding: 56px 20px 52px;
  overflow: hidden;
  background: linear-gradient(158deg, #3a66f5 0%, #5b8cff 60%, #7fa9ff 100%);
  border-radius: 0 0 28px 28px;
}
.hb { position: absolute; border-radius: 50%; pointer-events: none; }
.hb1 {
  top: -90px; right: -70px; width: 240px; height: 240px;
  background: radial-gradient(circle, rgba(255, 255, 255, 0.22), rgba(255, 255, 255, 0) 70%);
}
.hb2 {
  left: -90px; bottom: -120px; width: 270px; height: 270px;
  background: radial-gradient(circle, rgba(120, 190, 255, 0.4), rgba(120, 190, 255, 0) 70%);
}

.login-inner {
  position: relative;
  z-index: 1;
  display: flex;
  flex: 1;
  flex-direction: column;
  width: 100%;
  max-width: 420px;
  margin: -30px auto 0;
  padding: 0 20px calc(24px + env(safe-area-inset-bottom));
}

.brand { position: relative; margin-bottom: 0; text-align: center; }
.logo-box {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 64px;
  height: 64px;
  padding: 8px;
  margin: 0 auto 12px;
  background: #fff;
  border-radius: 18px;
  box-shadow: 0 10px 24px rgba(10, 38, 110, 0.22);
}
.logo-box img { width: 100%; height: 100%; object-fit: contain; }
.brand h1 {
  margin: 0;
  font-size: 23px;
  font-weight: 600;
  letter-spacing: 0.4px;
  color: #fff;
}
.brand p { margin: 5px 0 0; font-size: 12.5px; letter-spacing: 0.4px; color: rgba(255, 255, 255, 0.85); }

.login-card {
  flex: none;
  padding: 22px 18px 18px;
  background: #fff;
  border-radius: 20px;
  box-shadow: 0 16px 40px rgba(24, 64, 160, 0.14);
}
.card-head h2 { margin: 0; font-size: 18px; font-weight: 600; }
.card-head p { margin: 4px 0 0; font-size: 12.5px; color: var(--ink-3); }

.lf {
  margin-top: 14px;
  padding: 13px 14px !important;
  background: #f5f7fa;
  border-radius: 12px;
  transition: background 0.15s, box-shadow 0.15s;
}
/* 聚焦时提亮 + 品牌色描边，避免灰底输入框毫无反馈 */
.lf:focus-within {
  background: #fff;
  box-shadow: 0 0 0 2px rgba(22, 93, 255, 0.18);
}
.lf :deep(.van-field__left-icon) { margin-right: 8px; color: var(--ink-3); }
.lf :deep(.van-field__right-icon) { color: var(--ink-3); }
.lf :deep(.van-field__control) { font-size: 14.5px; }

/* 浏览器自动填充会把输入框刷成浅蓝紫，这里压回灰底 */
.lf :deep(input:-webkit-autofill),
.lf :deep(input:-webkit-autofill:hover),
.lf :deep(input:-webkit-autofill:focus) {
  -webkit-text-fill-color: var(--ink-1);
  -webkit-box-shadow: 0 0 0 1000px #f5f7fa inset;
  box-shadow: 0 0 0 1000px #f5f7fa inset;
  caret-color: var(--ink-1);
  transition: background-color 9999s ease-out;
}
.lf:focus-within :deep(input:-webkit-autofill) {
  -webkit-box-shadow: 0 0 0 1000px #fff inset;
  box-shadow: 0 0 0 1000px #fff inset;
}

.login-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-top: 14px;
  font-size: 12.5px;
  color: var(--ink-2);
}
.login-row .help { font-size: 12px; color: var(--ink-3); }

.login-error {
  display: flex;
  align-items: flex-start;
  gap: 5px;
  margin-top: 12px;
  padding: 8px 12px;
  background: rgba(245, 63, 63, 0.08);
  border-radius: 10px;
  font-size: 12.5px;
  line-height: 18px;
  color: var(--danger);
}
.login-error .van-icon { margin-top: 2px; }

.login-btn {
  height: 46px;
  margin-top: 18px;
  font-size: 16px;
  font-weight: 600;
  letter-spacing: 4px;
  box-shadow: 0 8px 20px rgba(22, 93, 255, 0.32);
}

.login-foot { margin-top: auto; padding-top: 24px; text-align: center; }
.login-foot p {
  margin: 0;
  font-size: 11.5px;
  line-height: 18px;
  color: var(--ink-3);
}
.login-foot p .van-icon { vertical-align: -1px; margin-right: 3px; }
.login-foot .copy { margin-top: 6px; color: #b3b9c4; }
</style>
