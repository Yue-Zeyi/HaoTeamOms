import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

/**
 * 订单跟进：工作台 / 节点库 / 流程配置统一在一个入口
 * 放在「订单管理」之后（order 3.5）
 */
const FOLLOW: AppRouteRecordRaw = {
  path: '/follow',
  name: 'FollowService',
  component: DEFAULT_LAYOUT,
  redirect: '/follow/index',
  meta: {
    locale: 'menu.follow.service',
    requiresAuth: true,
    icon: 'icon-user-group',
    order: 3.5,
    permissionAny: ['follow.view', 'follow.node', 'follow.flow'],
    hideChildrenInMenu: true,
  },
  children: [
    {
      path: 'index',
      name: 'FollowServicePage',
      component: () => import('@/views/follow/service/index.vue'),
      meta: {
        locale: 'menu.follow.service',
        requiresAuth: true,
        permissionAny: ['follow.view', 'follow.node', 'follow.flow'],
        hideInMenu: true,
        activeMenu: 'FollowService',
        ignoreCache: true,
        keepQueryState: true,
      },
    },
  ],
};

export default FOLLOW;
