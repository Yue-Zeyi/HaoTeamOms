import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

const RISK: AppRouteRecordRaw = {
  path: '/risk',
  name: 'risk',
  component: DEFAULT_LAYOUT,
  redirect: '/risk/blacklist',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.risk',
    requiresAuth: true,
    icon: 'icon-safe',
    order: 7,
    permission: 'risk.view',
    permissionAny: ['risk.view', 'risk.hits'],
  },
  children: [
    {
      path: 'blacklist',
      name: 'Blacklist',
      component: () => import('@/views/risk/blacklist/index.vue'),
      meta: {
        activeMenu: 'risk',
        ignoreCache: true,
        locale: 'menu.risk',
        requiresAuth: true,
        permission: 'risk.view',
        hideInMenu: true,
      },
    },
    {
      path: 'hits',
      name: 'RiskHits',
      component: () => import('@/views/risk/hits/index.vue'),
      meta: {
        activeMenu: 'risk',
        ignoreCache: true,
        locale: 'menu.risk.hits',
        requiresAuth: true,
        permission: 'risk.hits',
        hideInMenu: true,
      },
    },
  ],
};

export default RISK;
