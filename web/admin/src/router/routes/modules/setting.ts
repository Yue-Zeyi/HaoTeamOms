import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

const SETTING: AppRouteRecordRaw = {
  path: '/setting',
  name: 'setting',
  component: DEFAULT_LAYOUT,
  redirect: '/setting/index',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.settings',
    requiresAuth: true,
    icon: 'icon-settings',
    order: 8,
    permission: 'setting.view',
    permissionAny: [
      'setting.view', 'setting.write', 'setting.site', 'setting.api', 'setting.pay',
      'setting.risk', 'setting.security', 'setting.storage', 'setting.cleanup',
      'setting.wechat', 'setting.wecom', 'wecom.sync',
      'notify.admin', 'system.info', 'system.update',
    ],
  },
  children: [
    {
      path: 'index',
      name: 'SystemSetting',
      component: () => import('@/views/setting/index.vue'),
      meta: {
        activeMenu: 'setting',
        ignoreCache: true,
        locale: 'menu.settings',
        requiresAuth: true,
        permission: 'setting.view',
    permissionAny: [
      'setting.view', 'setting.write', 'setting.site', 'setting.api', 'setting.pay',
      'setting.risk', 'setting.security', 'setting.storage', 'setting.cleanup',
      'setting.wechat', 'setting.wecom', 'wecom.sync',
      'notify.admin', 'system.info', 'system.update',
    ],
        hideInMenu: true,
      },
    },
  ],
};

export default SETTING;
