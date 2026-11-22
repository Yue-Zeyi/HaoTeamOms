import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

/**
 * 用户管理（一级菜单）
 * permission 决定菜单是否可见 + 路由是否可进（超管 bypass）
 */
const ADMIN_USER: AppRouteRecordRaw = {
  path: '/users',
  name: 'users',
  component: DEFAULT_LAYOUT,
  redirect: '/users/list',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.users',
    requiresAuth: true,
    icon: 'icon-user-group',
    order: 1,
    permission: 'admin.view',
  },
  children: [
    {
      path: 'list',
      name: 'AdminUserList',
      component: () => import('@/views/admin/list/index.vue'),
      meta: {
        activeMenu: 'users',
        ignoreCache: true,
        locale: 'menu.users',
        requiresAuth: true,
        permission: 'admin.view',
        hideInMenu: true,
      },
    },
  ],
};

export default ADMIN_USER;
