<template>
  <div class="login-card">
    <!-- 品牌 -->
    <div class="brand">
      <img v-if="brandStore.displayLogo" :src="brandStore.displayLogo" alt="" class="brand-logo" />
      <div class="brand-name">{{ brandStore.displayName }}</div>
    </div>

    <!-- 表单 -->
    <a-form ref="formRef" :model="form" class="login-form" layout="vertical" @submit="onSubmit">
      <a-form-item
        field="username"
        :rules="[{ required: true, message: '请输入账号' }]"
        :validate-trigger="['change', 'blur']"
        hide-label
      >
        <a-input v-model="form.username" placeholder="账号" size="large" allow-clear>
          <template #prefix><icon-user /></template>
        </a-input>
      </a-form-item>

      <a-form-item
        field="password"
        :rules="[{ required: true, message: '请输入密码' }]"
        :validate-trigger="['change', 'blur']"
        hide-label
      >
        <a-input-password v-model="form.password" placeholder="密码" size="large" allow-clear>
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

      <!-- 错误提示（内联，不用 toast） -->
      <div v-if="errorText" class="err-line">
        <icon-exclamation-circle />
        <span>{{ errorText }}</span>
        <em v-if="remainFail > 0">还可尝试 {{ remainFail }} 次</em>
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
    </a-form>

    <!-- 阿里云验证码需要挂载点；其它厂商用弹窗，不依赖此节点 -->
    <div id="aliyun-captcha-host" class="captcha-host"></div>

    <div class="copyright">{{ copyright }}</div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue';
  import { useRouter } from 'vue-router';
  import type { ValidatedError } from '@arco-design/web-vue/es/form/interface';
  import { useBrandStore } from '@/store/modules/brand';
  import { useUserStore } from '@/store';
  import useLoading from '@/hooks/loading';
  import { getCaptchaConfig, solveCaptcha, CaptchaConfig } from '@/utils/captcha';

  const router = useRouter();
  const brandStore = useBrandStore();
  const userStore = useUserStore();
  const { loading, setLoading } = useLoading();

  const formRef = ref();
  const form = reactive({ username: '', password: '' });
  const gdCode = ref('');

  /** 人机验证配置：进页面就取，避免提交时才发现需要验证 */
  const captcha = ref<CaptchaConfig | null>(null);
  /** 后端返回的剩余可尝试次数 */
  const remainFail = ref(0);
  const errorText = ref('');

  const copyright = computed(() => {
    const y = new Date().getFullYear();
    return `© ${y} ${brandStore.displayName}`;
  });

  onMounted(async () => {
    brandStore.load();
    try {
      captcha.value = await getCaptchaConfig();
    } catch {
      // 取不到配置就按「无需验证」处理（后端仍会兜底校验）
      captcha.value = { enabled: false, provider: 'none' };
    }
  });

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
      });

      const redirect = (router.currentRoute.value.query.redirect || '/dashboard/index') as string;
      router.push(redirect);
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
  .login-card {
    width: 360px;
    padding: 36px 32px 24px;
    background: var(--color-bg-2);
    border-radius: 12px;
    box-shadow: 0 4px 24px rgba(0, 0, 0, 0.06);
  }

  .brand {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10px;
    margin-bottom: 28px;
  }

  .brand-logo {
    width: 52px;
    height: 52px;
    object-fit: contain;
  }

  .brand-name {
    color: var(--color-text-1);
    font-weight: 600;
    font-size: 19px;
    letter-spacing: 0.2px;
  }

  .login-form {
    margin-bottom: 8px;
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

    em {
      color: var(--color-text-3);
      font-style: normal;
      font-size: 12px;
    }
  }

  .submit-btn {
    height: 42px;
    margin-top: 4px;
    font-size: 15px;
    border-radius: 6px;
  }

  .captcha-host {
    width: 0;
    height: 0;
    overflow: hidden;
  }

  .copyright {
    margin-top: 20px;
    color: var(--color-text-3);
    font-size: 12px;
    text-align: center;
  }
</style>
