import type { RouteRecordRaw } from 'vue-router';

export const routes: RouteRecordRaw[] = [
  { path: '/', name: 'home', component: () => import('./views/ProductList.vue') },
  { path: '/product/:id', name: 'detail', component: () => import('./views/ProductDetail.vue') },
  { path: '/order/:id', name: 'order', component: () => import('./views/OrderCreate.vue') },
  { path: '/query', name: 'query', component: () => import('./views/OrderQuery.vue') },
  // 旧版办理须知页已改为 NoticePopup，旧链接回首页
  { path: '/guide', redirect: '/' },
  { path: '/pay/:orderNo', name: 'pay', component: () => import('./views/OrderPay.vue') },
  { path: '/result/:orderNo', name: 'result', component: () => import('./views/OrderResult.vue') },
  { path: '/photo/:token', name: 'orderPhoto', component: () => import('./views/OrderPhoto.vue') },
  // 兜底：错误链接不能白屏
  { path: '/:pathMatch(.*)*', name: 'notFound', component: () => import('./views/NotFound.vue') },
];
