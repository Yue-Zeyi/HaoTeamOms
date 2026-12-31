import type { RouteRecordRaw } from 'vue-router';
import { verifyEntry } from './api';
import { promoOf, saveShopNav } from './utils/promo';

const ProductList = () => import('./views/ProductList.vue');
const ProductDetail = () => import('./views/ProductDetail.vue');
const OrderCreate = () => import('./views/OrderCreate.vue');
const EntryGate = () => import('./views/EntryGate.vue');

export const routes: RouteRecordRaw[] = [
  // 店铺入口：/site/s/{shop} 与 /site/s/{shop}/c/{channel}
  { path: '/s/:shop', name: 'home', component: ProductList, meta: { requiresShop: true } },
  { path: '/s/:shop/c/:channel', name: 'homeChannel', component: ProductList, meta: { requiresShop: true } },
  { path: '/s/:shop/product/:id', name: 'detail', component: ProductDetail, meta: { requiresShop: true } },
  { path: '/s/:shop/c/:channel/product/:id', name: 'detailChannel', component: ProductDetail, meta: { requiresShop: true } },
  { path: '/s/:shop/order/:id', name: 'order', component: OrderCreate, meta: { requiresShop: true } },
  { path: '/s/:shop/c/:channel/order/:id', name: 'orderChannel', component: OrderCreate, meta: { requiresShop: true } },

  // 无店铺入口：只显示提示页，不加载商品
  { path: '/', name: 'gate', component: EntryGate },
  { path: '/product/:id', name: 'legacyDetail', component: EntryGate },
  { path: '/order/:id', name: 'legacyOrder', component: EntryGate },
  { path: '/guide', redirect: '/' },

  // 独立业务通道：查单 / 支付 / 结果 / 客户照片
  { path: '/query', name: 'query', component: () => import('./views/OrderQuery.vue') },
  { path: '/service', name: 'service', component: () => import('./views/Service.vue') },
  { path: '/pay/:orderNo', name: 'pay', component: () => import('./views/OrderPay.vue') },
  { path: '/result/:orderNo', name: 'result', component: () => import('./views/OrderResult.vue') },
  { path: '/photo/:token', name: 'orderPhoto', component: () => import('./views/OrderPhoto.vue') },

  { path: '/:pathMatch(.*)*', name: 'notFound', component: () => import('./views/NotFound.vue') },
];

/** 店铺入口守卫：路径里的 shop 先验证并建立 HttpOnly 会话，然后才挂载页面 */
export function installShopGuard(router: any): void {
  let verifiedKey = '';
  router.beforeEach(async (to: any) => {
    if (!to.meta?.requiresShop) return true;
    const promo = promoOf(to.params);
    if (!promo.user) return { name: 'gate' };
    const wct = typeof to.query?.wct === 'string' ? to.query.wct : '';
    const key = `${promo.user}|${promo.channel}`;
    // 不带 wct 的二次导航直接复用已验证状态；带 wct 的专属链接必须重新验证以绑定客户
    if (!wct && verifiedKey === key) return true;
    try {
      const res = await verifyEntry(promo.user, promo.channel, wct);
      const confirmed = promoOf({ shop: res.data?.shop, channel: res.data?.channel });
      verifiedKey = `${confirmed.user}|${confirmed.channel}`;
      saveShopNav(confirmed);
      // 渠道无效/已停用：后端会忽略它，前端同步回到无渠道路径，避免假渠道继续被转发
      if (promo.channel !== confirmed.channel) {
        const plainName = ({ homeChannel: 'home', detailChannel: 'detail', orderChannel: 'order' } as Record<string, string>)[String(to.name)];
        if (plainName) {
          const { channel: _ignored, ...params } = to.params;
          return { name: plainName, params, replace: true };
        }
      }
      // 专属链接 token 只用于建立客户 Cookie，验完立即从地址栏去掉，避免被转发/截图泄露
      if (wct) {
        const query = { ...(to.query || {}) };
        delete query.wct;
        return { name: to.name, params: to.params, query, replace: true };
      }
      return true;
    } catch {
      verifiedKey = '';
      return { name: 'gate' };
    }
  });
}
