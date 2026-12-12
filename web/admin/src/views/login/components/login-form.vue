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
        <div class="other-login">
          <span class="other-login-label">其它登录方式</span>
          <a-tooltip content="企业微信登录（仅限已绑定员工）" position="top">
            <button type="button" class="wecom-icon-btn" aria-label="企业微信登录" @click="wecomLogin">
              <img :src="wecomLogo" alt="企业微信" />
            </button>
          </a-tooltip>
        </div>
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
  import wecomLogo from '@/assets/images/wecom.svg?url';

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
          accountId: d.id ? String(d.id) : undefined,
          isSuper: Boolean(d.is_super),
          permissions: Array.isArray(d.permissions) ? d.permissions : [],
          infoLoaded: true,
        });
        // 管理端 router base 已是 /manage/，后端回传的 /manage/xxx 必须去掉前缀，
        // 否则会拼成 /manage/manage/xxx
        let target = String(d.redirect || '/manage/');
        if (target.startsWith('/manage/')) target = target.slice('/manage'.length) || '/';
        else if (target === '/manage') target = '/';
        await router.replace(target.startsWith('/') ? target : '/');
      } catch (e: any) {
        errorText.value = e?.msg || e?.message || '企业微信登录失败，请重新登录';
        await router.replace({ name: 'login' });
      }
    }
  });

  /** 跳转企业微信授权（整页跳转，不在 SPA 内路由） */
  const wecomLogin = () => {
    const raw = router.currentRoute.value.query.redirect;
    let redirect = typeof raw === 'string' && raw.startsWith('/') ? raw : '/manage/';
    // 守卫保存的是 SPA 路径（/orders/list?...），企微回调只接受 /manage 下的地址
    if (!/^\/manage(\/|$)/.test(redirect)) {
      redirect = `/manage${redirect.startsWith('/') ? '' : '/'}${redirect}`;
    }
    // 企微客户端内自动 OAuth；普通浏览器展示企微官方扫码登录页
    const inWeCom = /wxwork/i.test(navigator.userAgent);
    const entry = inWeCom ? '/admin/wecom/oauth' : '/admin/wecom/qrLogin';
    window.location.href = `${entry}?redirect=${encodeURIComponent(redirect)}`;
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

  /**
   * 登录一次（含人机验证）
   *
   * PoW challenge / Ticket 都是一次性的：密码输错后，旧的 challenge 也被消费，
   * 下一次点击如果继续用同一份配置，会一直「人机验证失败」直到刷新页面。
   * 所以每次失败后都重新取题，并在 428 时自动用新题重试一次。
   *
   * @param retried 是否已经自动重试过，防止死循环
   */
  const attemptLogin = async (retried = false): Promise<boolean> => {
    if (!captcha.value) await refreshCaptcha();

    let captchaToken = '';
    try {
      captchaToken = await solveCaptcha(
        captcha.value ?? { enabled: false, provider: 'none' },
        gdCode.value,
      );
    } catch (e: any) {
      // challenge 过期/已被消费：重新取题；PoW 无感，可自动再试一次
      await refreshCaptcha();
      if (!retried && captcha.value?.provider === 'pow') {
        return attemptLogin(true);
      }
      errorText.value = e?.message || '人机验证失败，请重试';
      return false;
    }

    try {
      await userStore.login({
        username: form.username,
        password: form.password,
        captcha_token: captchaToken,
        remember: Boolean(policy.value?.remember_enabled && rememberLogin.value),
      });
      return true;
    } catch (e: any) {
      const data = e?.data ?? {};
      remainFail.value = Number(data.remain_fail ?? 0);

      // 无论失败原因是什么，本次验证票据都已消费，必须换新题
      if (captcha.value?.enabled) await refreshCaptcha();

      // 428 = 密码正确但验证票据缺失/失效；PoW 无感，自动用新题再试一次
      if (e?.code === 428) {
        if (!retried && captcha.value?.provider === 'pow') {
          return attemptLogin(true);
        }
        errorText.value = '安全验证已刷新，请再次点击登录';
        return false;
      }

      errorText.value = e?.code === 429
        ? (e?.message || '登录过于频繁，请稍后再试')
        : (e?.message || '账号或密码错误');
      return false;
    }
  };

  const onSubmit = async ({ errors }: { errors: Record<string, ValidatedError> | undefined }) => {
    if (errors) return;
    errorText.value = '';
    setLoading(true);

    try {
      const ok = await attemptLogin();
      if (!ok) return;

      // 记住账号（只存用户名）
      if (remember.value) {
        localStorage.setItem(REMEMBER_KEY, form.username);
      } else {
        localStorage.removeItem(REMEMBER_KEY);
      }

      /**
       * 登录后跳转
       *
       * 路由守卫现在回填的是 fullPath（含 query），也可能来自旧逻辑的路由 name。
       * 两种情况都要兼容；若带 /manage/ 前缀先去掉，避免 router base 重复。
       */
      const raw = router.currentRoute.value.query.redirect;
      let redirectTarget = typeof raw === 'string' ? raw : '';
      if (redirectTarget === '/manage' || redirectTarget.startsWith('/manage/')) {
        redirectTarget = redirectTarget.slice('/manage'.length) || '/';
      }
      if (redirectTarget && router.hasRoute(redirectTarget.split('?')[0])) {
        router.push({ name: redirectTarget.split('?')[0] });
      } else if (redirectTarget.startsWith('/')) {
        router.push(redirectTarget);
      } else {
        router.push({ name: DEFAULT_ROUTE_NAME });
      }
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

  .other-login {
    display: flex;
    align-items: center;
    justify-content: flex-start;
    gap: 12px;
    margin-top: 16px;
  }

  .other-login-label {
    color: var(--color-text-3);
    font-size: 13px;
    line-height: 20px;
  }

  .wecom-icon-btn {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    padding: 3px;
    cursor: pointer;
    background: #fff;
    border: 1px solid var(--color-border-2);
    border-radius: 8px;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;

    img {
      display: block;
      width: 30px;
      height: 30px;
      object-fit: contain;
    }

    &:hover {
      border-color: rgb(var(--arcoblue-4));
      box-shadow: 0 2px 8px rgba(22, 93, 255, 0.12);
    }
  }

  .captcha-host {
    width: 0;
    height: 0;
    overflow: hidden;
  }

</style>
