<template>
  <a-breadcrumb class="container-breadcrumb">
    <a-breadcrumb-item>
      <icon-apps />
    </a-breadcrumb-item>
    <a-breadcrumb-item v-for="(item, idx) in resolved" :key="item.label">
      <span v-if="idx === resolved.length - 1" class="current">{{ item.label }}</span>
      <!-- 有落点才渲染成链接：没有 path 时用普通文本，避免「蓝色但点不动」 -->
      <a-link v-else-if="item.path" @click="go(item)">{{ item.label }}</a-link>
      <span v-else class="crumb-plain">{{ item.label }}</span>
    </a-breadcrumb-item>
  </a-breadcrumb>
</template>

<script lang="ts" setup>
  import { computed } from 'vue';
  import { useRouter } from 'vue-router';
  import { useI18n } from 'vue-i18n';
  import usePermission from '@/hooks/permission';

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
  const perm = usePermission();

  /**
   * locale key → 一级菜单落点路径
   *
   * 页面传进来的是 locale key（如 'menu.risk'），本身没有 path。
   * 这里去路由表按 meta.locale 找到对应的一级路由，取其 redirect 作为落点：
   *   面包屑「风控管理」→ /risk/blacklist（该菜单的第一个子页）
   *
   * 不在每个页面手写 path：9 个页面各维护一份，加子路由时容易漏。
   * 一级路由的 redirect 本来就是「进这个菜单去哪」，语义完全一致。
   *
   * 之前这里直接返回 undefined，导致所有页面的一级面包屑都是「蓝色但点不动」——
   * 因为多数页面自己就是一级菜单的默认页，没人注意到这个失效。
   */
  const fallbackPath = (localeKey: string): string | undefined => {
    const routes = router.getRoutes();

    // 1. 一级路由的 redirect
    const parent = routes.find(
      (r) =>
        r.meta?.locale === localeKey &&
        typeof (r as any).redirect === 'string' &&
        (r as any).redirect !== ''
    );
    if (parent) {
      const target = (parent as any).redirect as string;
      const resolved = router.resolve(target);
      if (perm.accessRouter(resolved as any)) return target;
    }

    // 2. 兜底：该 locale 下第一个有权限的叶子路由
    const leaf = routes.find(
      (r) =>
        r.meta?.locale === localeKey &&
        !!r.name &&
        !(r as any).redirect &&
        perm.accessRouter(r as any)
    );
    return leaf?.path;
  };

  const resolved = computed(() =>
    props.items.map((it) => {
      if (typeof it === 'string') {
        return { label: t(it), path: fallbackPath(it) };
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

    .crumb-plain {
      color: rgb(var(--gray-6));
      cursor: default;
    }
  }
</style>
