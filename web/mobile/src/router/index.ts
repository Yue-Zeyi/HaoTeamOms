import { createRouter, createWebHistory, type RouteLocationNormalized, type RouteRecordRaw } from 'vue-router';
import { readToken } from '@/utils/token';
import { useUserStore } from '@/store/user';

const routes: RouteRecordRaw[] = [
  { path: '/login', name: 'login', component: () => import('@/views/Login.vue'), meta: { public: true } },
  {
    path: '/', name: 'workbench', component: () => import('@/views/Workbench.vue'),
    meta: { tab: 'workbench', permissionAny: ['dashboard.view', 'order.view', 'follow.view'] },
  },
  { path: '/orders', name: 'orders', component: () => import('@/views/OrderList.vue'), meta: { tab: 'orders', permission: 'order.view' } },
  // 详情统一用弹窗：深链进来时跳到列表并按 open 参数打开
  { path: '/orders/:id', redirect: (to) => ({ path: '/orders', query: { open: String(to.params.id) } }) },
  { path: '/follow', name: 'follow', component: () => import('@/views/Follow.vue'), meta: { tab: 'follow', permission: 'follow.view' } },
  { path: '/products', name: 'products', component: () => import('@/views/ProductList.vue'), meta: { tab: 'products', permission: 'product.view' } },
  { path: '/me', name: 'me', component: () => import('@/views/Me.vue'), meta: { tab: 'me' } },
  { path: '/:pathMatch(.*)*', redirect: '/' },
];

const router = createRouter({
  // base 必须与 vite base 一致（/m/），否则刷新 404
  history: createWebHistory('/m/'),
  routes,
  scrollBehavior: () => ({ top: 0 }),
});

router.beforeEach(async (to) => {
  const token = readToken();
  if (to.meta.public) {
    if (token && to.name === 'login') return { path: '/' };
    return true;
  }
  if (!token) {
    return { name: 'login', query: { redirect: to.fullPath } };
  }

  const user = useUserStore();
  if (!user.ready) {
    try {
      await user.fetchInfo();
    } catch {
      return { name: 'login', query: { redirect: to.fullPath } };
    }
  }
  if (!routeAllowed(to, user)) {
    const fallback = ['/', '/orders', '/follow', '/products', '/me']
      .map((path) => router.resolve(path).route)
      .find((route) => routeAllowed(route, user));
    const target = fallback?.fullPath || '/me';
    if (target !== to.path) return { path: target, replace: true };
  }
  return true;
});

/** 路由权限：permissionAny 任一满足，否则校验 permission；无声明则放行 */
function routeAllowed(to: RouteLocationNormalized, user: ReturnType<typeof useUserStore>): boolean {
  const anyPerms = (to.meta as any)?.permissionAny as string[] | undefined;
  if (anyPerms?.length) return anyPerms.some((p) => user.has(p));
  const needPerm = (to.meta as any)?.permission as string | undefined;
  return !needPerm || user.has(needPerm);
}

export default router;
