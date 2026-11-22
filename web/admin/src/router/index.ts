import { createRouter, createWebHistory } from 'vue-router';
import NProgress from 'nprogress'; // progress bar
import 'nprogress/nprogress.css';

import { appRoutes } from './routes';
import { REDIRECT_MAIN, NOT_FOUND_ROUTE } from './routes/base';
import createRouteGuard from './guard';

const router = createRouter({
  // 与 vite base 保持一致（SPA 托管在 /manage/ 下）
  history: createWebHistory('/manage/'),
  routes: [
    {
      path: '/',
      redirect: '/dashboard',
    },
    {
      path: '/login',
      name: 'login',
      component: () => import('@/views/login/index.vue'),
      meta: {
        requiresAuth: false,
      },
    },
    ...appRoutes,
    REDIRECT_MAIN,
    NOT_FOUND_ROUTE,
  ],
  scrollBehavior() {
    return { top: 0 };
  },
});

createRouteGuard(router);

/**
 * 懒加载 chunk 失败兜底（部署/重建后的旧页面自愈）：
 * 旧 SPA 内存中的页面 chunk hash 在新构建后可能已不存在，动态 import 失败导致导航空白。
 * 检测到此类失败时强制整页刷新拿最新 index.html；sessionStorage 防止无限循环。
 */
router.onError((error, to) => {
  const msg = String((error as Error)?.message ?? '');
  const isChunkFail =
    /Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module/i.test(
      msg
    );
  if (!isChunkFail) return;
  const key = 'spa-chunk-reloaded';
  const target = to?.fullPath ?? '/';
  if (sessionStorage.getItem(key) === target) {
    sessionStorage.removeItem(key);
    return; // 已重刷过仍失败：真异常，不再循环
  }
  sessionStorage.setItem(key, target);
  window.location.href = '/manage' + (target === '/' ? '/' : target);
});

export default router;
