<template>
  <a-layout-footer class="footer">
    <span>{{ footerText }}</span>
    <!-- 备案号：点击跳转工信部备案系统；未配置则不渲染 -->
    <a
      v-if="brandStore.displayIcp"
      class="icp"
      href="https://beian.miit.gov.cn/"
      target="_blank"
      rel="noopener noreferrer"
    >
      {{ brandStore.displayIcp }}
    </a>
  </a-layout-footer>
</template>

<script lang="ts" setup>
  import { computed, onMounted } from 'vue';
  import { useBrandStore } from '@/store/modules/brand';

  const brandStore = useBrandStore();

  // 页脚文案：后台「基础信息 → 系统名称」优先，未配置时用默认
  const footerText = computed(() => brandStore.footerText);

  onMounted(() => brandStore.load());
</script>

<style lang="less" scoped>
  .footer {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 12px;
    height: 40px;
    color: var(--color-text-2);
    text-align: center;
  }

  .icp {
    color: var(--color-text-3);
    font-size: 12px;
    text-decoration: none;

    &:hover {
      color: rgb(var(--arcoblue-6));
      text-decoration: underline;
    }
  }
</style>
