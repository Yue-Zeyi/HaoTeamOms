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
     * 路由可访问判定：优先 meta.permissionAny（任一满足），否则看 meta.permission
     */
    accessRouter(route: RouteLocationNormalized | RouteRecordRaw) {
      if (!route.meta?.requiresAuth) return true;

      const anyPerms = (route.meta as any)?.permissionAny as string[] | undefined;
      if (anyPerms?.length) return hasAny(anyPerms);

      const needPerm = (route.meta as any)?.permission as string | undefined;
      return needPerm ? has(needPerm) : true;
    },

    /** 找到第一个有权限的路由（登录后重定向用） */
    findFirstPermissionRoute(_routers: any) {
      const cloneRouters = [..._routers];
      while (cloneRouters.length) {
        const firstElement = cloneRouters.shift();
        const anyPerms = firstElement?.meta?.permissionAny as string[] | undefined;
        const needPerm = firstElement?.meta?.permission as string | undefined;
        const allowed = anyPerms?.length ? hasAny(anyPerms) : !!needPerm && has(needPerm);
        if (allowed) return { name: firstElement.name };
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
