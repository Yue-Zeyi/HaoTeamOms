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

  /** 企微「客户联系」能力是否可用（客户管理菜单/入口的总开关） */
  const hasWecomCustomer = (): boolean => !!userStore.wecomCustomerEnabled;

  /** 路由是否满足企微客户管理前置条件 */
  const wecomCustomerAllowed = (route: RouteLocationNormalized | RouteRecordRaw) => {
    return !(route.meta as any)?.requiresWecomCustomer || hasWecomCustomer();
  };

  return {
    has,
    hasAny,
    hasWecomCustomer,
    /**
     * 路由可访问判定：优先 meta.permissionAny（任一满足），否则看 meta.permission
     * 企微客户管理还要求客户联系能力可用
     */
    accessRouter(route: RouteLocationNormalized | RouteRecordRaw) {
      if (!route.meta?.requiresAuth) return true;
      if (!wecomCustomerAllowed(route)) return false;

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
        const allowed =
          !!firstElement &&
          wecomCustomerAllowed(firstElement) &&
          (anyPerms?.length ? hasAny(anyPerms) : !!needPerm && has(needPerm));
        const children = firstElement?.children ?? [];
        // 父级只是 layout + redirect：必须落到真正有权限的子页，否则会反复跳到无权限子页
        if (allowed && children.length === 0) return { name: firstElement.name };
        if (children.length) cloneRouters.push(...children);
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
