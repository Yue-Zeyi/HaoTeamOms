import { DEFAULT_LAYOUT } from '../base';
import { AppRouteRecordRaw } from '../types';

const CHANNEL: AppRouteRecordRaw = {
  path: '/channels',
  name: 'channels',
  component: DEFAULT_LAYOUT,
  redirect: '/channels/list',
  meta: {
    hideChildrenInMenu: true,
    locale: 'menu.channels',
    requiresAuth: true,
    icon: 'icon-share-alt',
    order: 5,
    permission: 'channel.view',
  },
  children: [
    {
      path: 'list',
      name: 'ChannelList',
      component: () => import('@/views/channel/list/index.vue'),
      meta: {
        activeMenu: 'channels',
        ignoreCache: true,
        locale: 'menu.channels',
        requiresAuth: true,
        permission: 'channel.view',
        hideInMenu: true,
      },
    },
  ],
};

export default CHANNEL;
