import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

/** 开放 API（销售渠道下游对接） */
const OPENAPI: AppRouteRecordRaw = {
  path: '/openapi',
  name: 'openapi',
  component: DEFAULT_LAYOUT,
  redirect: '/openapi/index',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.openapi',
    requiresAuth: true,
    icon: 'icon-code',
    order: 4.5,
    permission: 'openapi.view',
  },
  children: [
    {
      path: 'index',
      name: 'OpenApiCenter',
      component: () => import('@/views/openapi/index.vue'),
      meta: {
        activeMenu: 'openapi',
        ignoreCache: true,
        locale: 'menu.openapi',
        requiresAuth: true,
        permission: 'openapi.view',
        hideInMenu: true,
      },
    },
  ],
};

export default OPENAPI;
