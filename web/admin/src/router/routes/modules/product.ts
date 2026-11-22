import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

const PRODUCT: AppRouteRecordRaw = {
  path: '/products',
  name: 'products',
  component: DEFAULT_LAYOUT,
  redirect: '/products/list',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.products',
    requiresAuth: true,
    icon: 'icon-gift',
    order: 2,
    permission: 'product.view',
  },
  children: [
    {
      path: 'list',
      name: 'ProductList',
      component: () => import('@/views/product/list/index.vue'),
      meta: {
        activeMenu: 'products',
        ignoreCache: true,
        locale: 'menu.products',
        requiresAuth: true,
        permission: 'product.view',
        hideInMenu: true,
      },
    },
  ],
};

export default PRODUCT;
