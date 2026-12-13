import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

/**
 * 客户管理（企业微信外部联系人）
 *
 * 依赖企微「客户联系」能力：未开启时菜单隐藏、路由不可访问。
 * 父级必须 redirect 到子级真实 path，子级 hideInMenu + activeMenu，
 * 否则菜单点击只命中 layout，内容区空白。
 */
const CUSTOMER: AppRouteRecordRaw = {
  path: '/customers',
  name: 'customers',
  component: DEFAULT_LAYOUT,
  redirect: '/customers/list',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.customers',
    requiresAuth: true,
    icon: 'icon-user-group',
    order: 3.6,
    permission: 'customer.view',
    requiresWecomCustomer: true,
  },
  children: [
    {
      path: 'list',
      name: 'CustomerList',
      component: () => import('@/views/customer/list/index.vue'),
      meta: {
        activeMenu: 'customers',
        ignoreCache: true,
        locale: 'menu.customers',
        requiresAuth: true,
        permission: 'customer.view',
        requiresWecomCustomer: true,
        hideInMenu: true,
      },
    },
  ],
};

export default CUSTOMER;
