<template>
  <div class="login-card">
    <!-- 标题：图标在左、系统名在右，同一行（参考同业后台登录页） -->
    <div class="login-head">
      <img v-if="brandStore.displayLogo" :src="brandStore.displayLogo" alt="" class="login-logo" />
      <h2 class="login-title">{{ brandStore.displayName }}</h2>
    </div>

    <!-- 表单 -->
    <a-form ref="formRef" :model="form" class="login-form" layout="vertical" @submit="onSubmit">
      <a-form-item
        field="username"
        :rules="[{ required: true, message: '请输入账号' }]"
        :validate-trigger="['change', 'blur']"
        hide-label
      >
        <a-input v-model="form.username" placeholder="请输入账号" size="large" allow-clear>
          <template #prefix><icon-user /></template>
        </a-input>
      </a-form-item>

      <a-form-item
        field="password"
        :rules="[{ required: true, message: '请输入密码' }]"
        :validate-trigger="['change', 'blur']"
        hide-label
      >
        <a-input-password v-model="form.password" placeholder="请输入密码" size="large" allow-clear>
          <template #prefix><icon-lock /></template>
        </a-input-password>
      </a-form-item>

      <!-- GD 图形码：仅在 provider=gd 时出现 -->
      <a-form-item v-if="captcha?.provider === 'gd'" hide-label>
        <div class="gd-row">
          <a-input v-model="gdCode" placeholder="图形验证码" size="large" allow-clear />
          <img
            v-if="captcha.image_url"
            :src="captcha.image_url"
            class="gd-img"
            alt="验证码"
            title="点击刷新"
            @click="refreshCaptcha"
          />
        </div>
      </a-form-item>

      <!-- 记住账号（左） + 免登录（右） + 剩余次数 -->
      <div class="form-row">
        <div class="form-left">
          <a-checkbox v-model="remember">记住账号</a-checkbox>
        </div>
        <div class="form-right">
          <a-checkbox v-if="policy?.remember_enabled" v-model="rememberLogin">
            {{ policy.remember_days }} 天免登录
          </a-checkbox>
          <em v-if="remainFail > 0" class="remain">还可尝试 {{ remainFail }} 次</em>
        </div>
      </div>

      <!-- 错误提示（内联，不用 toast） -->
      <div v-if="errorText" class="err-line">
        <icon-exclamation-circle />
        <span>{{ errorText }}</span>
      </div>

      <a-button
        type="primary"
        html-type="submit"
        size="large"
        long
        :loading="loading"
        class="submit-btn"
      >
        登 录
      </a-button>

      <template v-if="wecomEnabled">
        <a-divider class="wecom-divider">或</a-divider>
        <a-button size="large" long class="wecom-login-btn" @click="wecomLogin">
          企业微信登录
        </a-button>
        <div class="wecom-login-hint">仅限已在后台绑定企业微信的员工</div>
      </template>
    </a-form>

    <!-- 阿里云验证码需要挂载点；其它厂商用弹窗，不依赖此节点 -->
    <div id="aliyun-captcha-host" class="captcha-host"></div>
  </div>
</template>

<script lang="ts" setup>
  import { onMounted, reactive, ref } from 'vue';
  import { useRouter } from 'vue-router';
  import axios from 'axios';
  import type { ValidatedError } from '@arco-design/web-vue/es/form/interface';
  import { useBrandStore } from '@/store/modules/brand';
  import { useUserStore } from '@/store';
  import useLoading from '@/hooks/loading';
  import { getCaptchaConfig, solveCaptcha, CaptchaConfig } from '@/utils/captcha';
  import { getLoginPolicy, LoginPolicy } from '@/api/user';
  import { setToken } from '@/utils/auth';
  import { DEFAULT_ROUTE_NAME } from '@/router/constants';

  const router = useRouter();
  const brandStore = useBrandStore();
  const userStore = useUserStore();
  const { loading, setLoading } = useLoading();

  const formRef = ref();
  const form = reactive({ username: '', password: '' });
  const gdCode = ref('');

  /** 记住账号：只存用户名，**绝不存密码** */
  const REMEMBER_KEY = 'login_remember_username';
  const remember = ref(false);
  const rememberLogin = ref(false);
  const policy = ref<LoginPolicy | null>(null);

  /** 人机验证配置：进页面就取，避免提交时才发现需要验证 */
  const captcha = ref<CaptchaConfig | null>(null);
  /** 后端返回的剩余可尝试次数 */
  const remainFail = ref(0);
  const errorText = ref('');
  /** 企业微信登录可用性（后台启用且凭证完整） */
  const wecomEnabled = ref(false);

  onMounted(async () => {
    brandStore.load();

    // 回填上次记住的账号
    const saved = localStorage.getItem(REMEMBER_KEY);
    if (saved) {
      form.username = saved;
      remember.value = true;
    }

    try {
      policy.value = (await getLoginPolicy()).data;
      rememberLogin.value = !!policy.value.remember_enabled && policy.value.remember_default;
    } catch {
      policy.value = null;
    }

    try {
      captcha.value = await getCaptchaConfig();
    } catch {
      // 取不到配置就按「无需验证」处理（后端仍会兜底校验）
      captcha.value = { enabled: false, provider: 'none' };
    }

    // 企业微信登录入口
    try {
      const r: any = await axios.get('/admin/wecom/status');
      const st = r?.data ?? {};
      wecomEnabled.value = !!(st.enabled && st.oauth_enabled && st.ready);
    } catch {
      wecomEnabled.value = false;
    }

    const query = router.currentRoute.value.query;
    if (typeof query.wecom_error === 'string' && query.wecom_error) {
      errorText.value = query.wecom_error;
    }

    // 企微 OAuth 回跳：用一次性凭证换 JWT（exchange 只能用一次）
    if (typeof query.wecom_token === 'string' && query.wecom_token) {
      try {
        const r: any = await axios.post('/admin/wecom/exchange', { token: query.wecom_token });
        const d = r?.data ?? {};
        setToken(d.token, false);
        userStore.setInfo({
          name: d.name,
          isSuper: Boolean(d.is_super),
          permissions: Array.isArray(d.permissions) ? d.permissions : [],
          infoLoaded: true,
        });
        await router.replace(d.redirect || '/manage/');
      } catch (e: any) {
        errorText.value = e?.msg || e?.message || '企业微信登录失败，请重新登录';
        await router.replace({ name: 'login' });
      }
    }
  });

  /** 跳转企业微信授权（整页跳转，不在 SPA 内路由） */
  const wecomLogin = () => {
    const raw = router.currentRoute.value.query.redirect;
    const redirect = typeof raw === 'string' && raw.startsWith('/') ? raw : '/manage/';
    window.location.href = `/admin/wecom/oauth?redirect=${encodeURIComponent(redirect)}`;
  };

  /** 刷新 GD 图片（点图 / 失败后调用） */
  const refreshCaptcha = async () => {
    try {
      captcha.value = await getCaptchaConfig();
      gdCode.value = '';
    } catch {
      /* 忽略 */
    }
  };

  const onSubmit = async ({ errors }: { errors: Record<string, ValidatedError> | undefined }) => {
    if (errors) return;
    errorText.value = '';
    setLoading(true);

    try {
      // 1. 人机验证拿 token（PoW 无感，用户不会察觉）
      let captchaToken = '';
      try {
        captchaToken = await solveCaptcha(captcha.value!, gdCode.value);
      } catch (e: any) {
        errorText.value = e?.message || '人机验证失败，请重试';
        if (captcha.value?.provider === 'gd') await refreshCaptcha();
        return;
      }

      // 2. 登录
      await userStore.login({
        username: form.username,
        password: form.password,
        captcha_token: captchaToken,
        remember: Boolean(policy.value?.remember_enabled && rememberLogin.value),
      });

      // 记住账号（只存用户名）
      if (remember.value) {
        localStorage.setItem(REMEMBER_KEY, form.username);
      } else {
        localStorage.removeItem(REMEMBER_KEY);
      }

      /**
       * 登录后跳转
       *
       * ⚠️ 路由守卫回填的 redirect 是**路由 name**（如 `Workplace`），
       * 而不是 path。直接 router.push('Workplace') 会被当成路径解析成
       * /manage/Workplace → 404。所以必须用 { name } 形式。
       */
      const raw = router.currentRoute.value.query.redirect;
      const redirectName = typeof raw === 'string' ? raw : '';
      if (redirectName && router.hasRoute(redirectName)) {
        router.push({ name: redirectName });
      } else if (redirectName.startsWith('/')) {
        router.push(redirectName);
      } else {
        router.push({ name: DEFAULT_ROUTE_NAME });
      }
    } catch (e: any) {
      const data = e?.data ?? {};
      remainFail.value = Number(data.remain_fail ?? 0);

      if (e?.code === 428 || data.need_captcha) {
        errorText.value = '登录失败次数过多，请先完成人机验证';
        await refreshCaptcha();
      } else if (e?.code === 429) {
        errorText.value = e?.message || '登录过于频繁，请稍后再试';
      } else {
        errorText.value = e?.message || '账号或密码错误';
      }

      if (captcha.value?.provider === 'gd') await refreshCaptcha();
    } finally {
      setLoading(false);
    }
  };
</script>

<style lang="less" scoped>
  /**
   * 表单卡片
   *
   * 外层 login/index.vue 负责双栏布局与卡片外壳，这里只管表单本身，
   * 不再自带背景 / 圆角 / 阴影（否则会嵌成「卡片里的卡片」）。
   */
  .login-card {
    width: 100%;
    max-width: 340px;
    padding: 8px 8px 4px;
  }

  .login-head {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    margin-bottom: 26px;
  }

  .login-logo {
    width: 30px;
    height: 30px;
    object-fit: contain;
  }

  .login-title {
    margin: 0;
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 20px;
    line-height: 28px;
  }

  .login-form {
    margin-bottom: 8px;
  }

  .form-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 6px 12px;
    margin: -4px 0 14px;
  }

  .form-left,
  .form-right {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
  }

  .form-right {
    margin-left: auto;
  }

  .remain {
    color: var(--color-text-3);
    font-style: normal;
    font-size: 12px;
  }

  .gd-row {
    display: flex;
    gap: 10px;
    width: 100%;
  }

  .gd-img {
    flex: 0 0 auto;
    width: 120px;
    height: 36px;
    cursor: pointer;
    border: 1px solid var(--color-border-2);
    border-radius: 4px;
    object-fit: cover;
  }

  .err-line {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: -6px 0 12px;
    color: rgb(var(--red-6));
    font-size: 12.5px;
    line-height: 18px;
  }

  .submit-btn {
    height: 42px;
    margin-top: 4px;
    font-size: 15px;
    border-radius: 6px;
  }

  .wecom-divider {
    margin: 18px 0 14px;
    color: var(--color-text-3);
    font-size: 12px;
  }

  .wecom-login-btn {
    height: 40px;
    color: rgb(var(--green-6));
    border-color: rgb(var(--green-3));
    border-radius: 6px;
    background: rgba(var(--green-6), 0.06);
  }

  .wecom-login-hint {
    margin-top: 8px;
    color: var(--color-text-3);
    font-size: 12px;
    text-align: center;
  }

  .captcha-host {
    width: 0;
    height: 0;
    overflow: hidden;
  }

</style>
