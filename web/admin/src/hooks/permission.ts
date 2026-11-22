import { RouteLocationNormalized, RouteRecordRaw } from 'vue-router';
import { useUserStore } from '@/store';

/**
 * 权限判定
 *
 * 权限模型：按用户直接绑定权限点（如 order.refund），无角色表。
 * 超级管理员（isSuper）拥有全部权限。
 *
 * 使用：
 *   const perm = usePermission();
 *   perm.has('order.refund')                       // 单点
 *   perm.hasAny(['sales.write', 'sales.del'])      // 任一点
 *   perm.accessRouter(to)                          // 路由守卫用（读 meta.permission）
 */
export default function usePermission() {
  const userStore = useUserStore();

  /** 是否有某权限点 */
  const has = (permission?: string): boolean => {
    if (!permission) return true;
    if (userStore.isSuper) return true;
    return (userStore.permissions ?? []).includes(permission);
  };

  /** 是否有任一权限点 */
  const hasAny = (permissions: string[] = []): boolean => {
    if (!permissions.length) return true;
    if (userStore.isSuper) return true;
    const own = userStore.permissions ?? [];
    return permissions.some((p) => own.includes(p));
  };

  return {
    has,
    hasAny,
    /**
     * 路由可访问判定
     * 优先看 meta.permission（权限点），回退到旧 meta.roles（兼容历史配置）
     */
    accessRouter(route: RouteLocationNormalized | RouteRecordRaw) {
      if (!route.meta?.requiresAuth) return true;

      const needPerm = (route.meta as any)?.permission as string | undefined;
      if (needPerm) return has(needPerm);

      const roles = route.meta?.roles as string[] | undefined;
      if (!roles || roles.includes('*')) return true;
      return roles.includes(userStore.role);
    },

    /** 找到第一个有权限的路由（登录后重定向用） */
    findFirstPermissionRoute(_routers: any, role = 'admin') {
      const cloneRouters = [..._routers];
      while (cloneRouters.length) {
        const firstElement = cloneRouters.shift();
        const needPerm = firstElement?.meta?.permission as string | undefined;
        const roles = firstElement?.meta?.roles as string[] | undefined;
        const ok = needPerm
          ? has(needPerm)
          : roles?.find((el: string) => el.includes('*') || el.includes(role));
        if (ok) return { name: firstElement.name };
        if (firstElement?.children) cloneRouters.push(...firstElement.children);
      }
      return null;
    },
  };
}

/** 全局权限判定（非 setup 环境，如工具函数里） */
export function can(permission: string): boolean {
  const userStore = useUserStore();
  if (userStore.isSuper) return true;
  return (userStore.permissions ?? []).includes(permission);
}
