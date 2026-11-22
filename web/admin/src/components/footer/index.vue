<template>
  <a-layout-footer class="footer">{{ footerText }}</a-layout-footer>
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
    height: 40px;
    color: var(--color-text-2);
    text-align: center;
  }
</style>
