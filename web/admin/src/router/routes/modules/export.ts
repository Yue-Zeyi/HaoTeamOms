import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

/**
 * 数据导出中心（一级菜单）
 * 所有导出入口统一收口到这里；父级 redirect + 子级 hideInMenu。
 */
const EXPORT: AppRouteRecordRaw = {
  path: '/export',
  name: 'export',
  component: DEFAULT_LAYOUT,
  redirect: '/export/index',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.export',
    requiresAuth: true,
    icon: 'icon-download',
    order: 7.5,
    permission: 'export.view',
  },
  children: [
    {
      path: 'index',
      name: 'ExportCenter',
      component: () => import('@/views/export/index.vue'),
      meta: {
        activeMenu: 'export',
        ignoreCache: true,
        locale: 'menu.export',
        requiresAuth: true,
        permission: 'export.view',
        hideInMenu: true,
      },
    },
  ],
};

export default EXPORT;
