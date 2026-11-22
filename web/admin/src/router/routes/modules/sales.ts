import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

/** 销售渠道（我方推广来源，与「渠道管理」上游供应商区分） */
const SALES: AppRouteRecordRaw = {
  path: '/sales',
  name: 'sales',
  component: DEFAULT_LAYOUT,
  redirect: '/sales/list',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.sales',
    requiresAuth: true,
    icon: 'icon-link',
    order: 4,
    permission: 'sales.view',
  },
  children: [
    {
      path: 'list',
      name: 'SalesList',
      component: () => import('@/views/sales/list/index.vue'),
      meta: {
        activeMenu: 'sales',
        ignoreCache: true,
        locale: 'menu.sales',
        requiresAuth: true,
        permission: 'sales.view',
        hideInMenu: true,
      },
    },
  ],
};

export default SALES;
