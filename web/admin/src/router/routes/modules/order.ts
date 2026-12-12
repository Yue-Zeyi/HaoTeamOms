import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

/**
 * 订单管理（一级菜单）
 * 关键：父路由必须 redirect 到子路由 —— 菜单点击用父级 name 导航，
 * 若子路由用空 path，按名匹配只命中父级（layout），子页面永不挂载 → 内容区空白。
 */
const ORDER: AppRouteRecordRaw = {
  path: '/orders',
  name: 'orders',
  component: DEFAULT_LAYOUT,
  redirect: '/orders/list',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.orders',
    requiresAuth: true,
    icon: 'icon-list',
    order: 3,
    permission: 'order.view',
    permissionAny: ['order.view', 'order.refund'],
  },
  children: [
    {
      path: 'list',
      name: 'OrderList',
      component: () => import('@/views/order/list/index.vue'),
      meta: {
        activeMenu: 'orders',
        ignoreCache: true,
        locale: 'menu.orders',
        requiresAuth: true,
        permission: 'order.view',
        hideInMenu: true,
      },
    },
    {
      path: 'refunds',
      name: 'RefundList',
      component: () => import('@/views/order/refund/index.vue'),
      meta: {
        activeMenu: 'orders',
        ignoreCache: true,
        locale: 'menu.orders',
        requiresAuth: true,
        permission: 'order.refund',
        hideInMenu: true,
      },
    },
  ],
};

export default ORDER;
