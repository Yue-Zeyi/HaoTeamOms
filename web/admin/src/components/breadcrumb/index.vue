<template>
  <a-breadcrumb class="container-breadcrumb">
    <a-breadcrumb-item>
      <icon-apps />
    </a-breadcrumb-item>
    <a-breadcrumb-item v-for="(item, idx) in resolved" :key="item.label">
      <span v-if="idx === resolved.length - 1" class="current">{{ item.label }}</span>
      <a-link v-else @click="go(item)">{{ item.label }}</a-link>
    </a-breadcrumb-item>
  </a-breadcrumb>
</template>

<script lang="ts" setup>
  import { computed } from 'vue';
  import { useRouter } from 'vue-router';
  import { useI18n } from 'vue-i18n';

  /**
   * 面包屑
   * items 传菜单 locale key（如 'menu.orders'），或用 { label, path } 自定义
   * 只显示当前页面归属的一级菜单，避免「订单管理 / 订单列表」这种重复层级
   */
  type CrumbItem = string | { label: string; path?: string };

  const props = defineProps<{
    items: CrumbItem[];
  }>();

  const router = useRouter();
  const { t } = useI18n();

  const resolved = computed(() =>
    props.items.map((it) => {
      if (typeof it === 'string') {
        return { label: t(it), path: undefined as string | undefined };
      }
      return { label: it.label, path: it.path };
    })
  );

  const go = (item: { label: string; path?: string }) => {
    if (item.path) router.push(item.path);
  };
</script>

<style scoped lang="less">
  .container-breadcrumb {
    margin: 16px 0;
    font-size: 14px;

    :deep(.arco-breadcrumb-item) {
      color: rgb(var(--gray-6));
    }

    .current {
      color: rgb(var(--gray-9));
      font-weight: 500;
    }
  }
</style>
