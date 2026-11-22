import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

const DASHBOARD: AppRouteRecordRaw = {
  path: '/dashboard',
  name: 'dashboard',
  component: DEFAULT_LAYOUT,
  redirect: '/dashboard/index',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.dashboard',
    requiresAuth: true,
    icon: 'icon-dashboard',
    order: 0,
    permission: 'dashboard.view',
  },
  children: [
    {
      path: 'index',
      name: 'Workplace',
      component: () => import('@/views/dashboard/workplace/index.vue'),
      meta: {
        activeMenu: 'dashboard',
        ignoreCache: true,
        locale: 'menu.dashboard',
        requiresAuth: true,
        permission: 'dashboard.view',
        hideInMenu: true,
      },
    },
  ],
};

export default DASHBOARD;
