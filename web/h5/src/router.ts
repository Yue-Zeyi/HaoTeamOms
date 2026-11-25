import type { RouteRecordRaw } from 'vue-router';

export const routes: RouteRecordRaw[] = [
  { path: '/', name: 'home', component: () => import('./views/ProductList.vue') },
  { path: '/product/:id', name: 'detail', component: () => import('./views/ProductDetail.vue') },
  { path: '/order/:id', name: 'order', component: () => import('./views/OrderCreate.vue') },
  { path: '/guide', name: 'guide', component: () => import('./views/OrderGuide.vue') },
  { path: '/query', name: 'query', component: () => import('./views/OrderQuery.vue') },
  { path: '/pay/:orderNo', name: 'pay', component: () => import('./views/OrderPay.vue') },
  { path: '/result/:orderNo', name: 'result', component: () => import('./views/OrderResult.vue') },
  { path: '/photo/:token', name: 'orderPhoto', component: () => import('./views/OrderPhoto.vue') },
];
