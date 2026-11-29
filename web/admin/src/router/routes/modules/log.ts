import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

const LOG: AppRouteRecordRaw = {
  path: '/logs',
  name: 'logs',
  component: DEFAULT_LAYOUT,
  redirect: '/logs/index',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.log',
    requiresAuth: true,
    icon: 'icon-file',
    order: 6,
    permission: 'log.view',
    permissionAny: ['log.view', 'notify.view'],
  },
  children: [
    {
      path: 'index',
      name: 'SystemLog',
      component: () => import('@/views/log/index.vue'),
      meta: {
        activeMenu: 'logs',
        ignoreCache: true,
        locale: 'menu.log',
        requiresAuth: true,
        permission: 'log.view',
    permissionAny: ['log.view', 'notify.view'],
        hideInMenu: true,
      },
    },
    {
      // 兼容旧链接 /manage/logs/channel
      path: 'channel',
      name: 'ChannelLog',
      component: () => import('@/views/log/index.vue'),
      meta: {
        activeMenu: 'logs',
        ignoreCache: true,
        locale: 'menu.log',
        requiresAuth: true,
        permission: 'log.view',
    permissionAny: ['log.view', 'notify.view'],
        hideInMenu: true,
      },
    },
  ],
};

export default LOG;
