import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import { readToken } from '@/utils/token';
import { useUserStore } from '@/store/user';

const routes: RouteRecordRaw[] = [
  { path: '/login', name: 'login', component: () => import('@/views/Login.vue'), meta: { public: true } },
  { path: '/', name: 'workbench', component: () => import('@/views/Workbench.vue'), meta: { tab: 'workbench' } },
  { path: '/orders', name: 'orders', component: () => import('@/views/OrderList.vue'), meta: { tab: 'orders' } },
  // 详情统一用弹窗：深链进来时跳到列表并按 open 参数打开
  { path: '/orders/:id', redirect: (to) => ({ path: '/orders', query: { open: String(to.params.id) } }) },
  { path: '/follow', name: 'follow', component: () => import('@/views/Follow.vue'), meta: { tab: 'follow' } },
  { path: '/products', name: 'products', component: () => import('@/views/ProductList.vue'), meta: { tab: 'products' } },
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
  return true;
});

export default router;
