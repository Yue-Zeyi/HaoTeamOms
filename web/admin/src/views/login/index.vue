<template>
  <div class="login-page">
    <LoginForm />
  </div>
</template>

<script lang="ts" setup>
  import LoginForm from './components/login-form.vue';
</script>

<style lang="less" scoped>
  /**
   * 登录页：单卡片居中，极简
   *
   * 早先是「左 550px 深色 banner + 右表单」，banner 里塞了 4 条卖点文案。
   * 后台登录页是内部人员高频入口，文案没价值，纯占空间；
   * 改为单卡片后视觉更干净，移动端也不用做响应式改造。
   */
  .login-page {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 100vh;
    padding: 24px 16px;
    background: var(--color-fill-2);
    // 极淡的径向光晕，避免纯色背景显得空
    background-image: radial-gradient(
      120% 80% at 50% 0%,
      rgba(var(--arcoblue-6), 0.06) 0%,
      transparent 60%
    );
  }
</style>
