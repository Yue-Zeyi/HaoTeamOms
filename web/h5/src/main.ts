import { createApp } from 'vue';
import { createRouter, createWebHistory } from 'vue-router';
import Vant from 'vant';
import App from './App.vue';
import { routes, installShopGuard } from './router';
import { installVisitTracker } from './utils/visit';
import 'vant/lib/index.css';
import './style.css';

// C 端站点信息从后端 settings 动态取（品牌可配置原则）
import { fetchSiteConfig } from './api';

const router = createRouter({
  // 产物在 /site/ 下托管，前端路由全部在其内
  history: createWebHistory('/site/'),
  routes,
  // 新页面回到顶部；浏览器返回时恢复之前的滚动位置
  scrollBehavior(_to, _from, savedPosition) {
    if (savedPosition) return savedPosition;
    return { top: 0 };
  },
});

// 页面访问统计：必须在 app.use(router) 之前注册，才能捕获初始路由
installVisitTracker(router);
installShopGuard(router);

// 懒加载 chunk 失败兜底：重建部署后旧页面自动强刷一次
router.onError((error, to) => {
  const msg = String((error as Error)?.message ?? '');
  if (
    !/Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module/i.test(
      msg
    )
  ) {
    return;
  }
  const key = 'h5-chunk-reloaded';
  const target = to?.fullPath ?? '/';
  if (sessionStorage.getItem(key) === target) {
    sessionStorage.removeItem(key);
    return;
  }
  sessionStorage.setItem(key, target);
  window.location.href = '/site' + (target === '/' ? '/' : target);
});

const app = createApp(App);
app.use(router);
app.use(Vant);
app.mount('#app');

/**
 * 把站点配置应用到浏览器：标题 + favicon
 * 后台「系统设置 → 基础信息」改完即时生效，游客刷新即可看到新标题/图标。
 * favicon 用 site_logo；换图后靠 ?v= 时间戳绕过浏览器缓存。
 */
function applySiteBrand(cfg: Record<string, any>) {
  // 页面自己设置过标题（商品详情/查询/支付等）时不要覆盖，避免异步配置请求把标题改回站点名
  const placeholder = !document.title || document.title === 'HaoTeam OMS';
  if (cfg?.site_name && placeholder) document.title = String(cfg.site_name);

  const logo = String(cfg?.site_logo || '/storage/brand/logo.png');
  const href = `${logo}${logo.includes('?') ? '&' : '?'}v=${Date.now()}`;
  let link = document.querySelector<HTMLLinkElement>('link[rel~="icon"]');
  if (!link) {
    link = document.createElement('link');
    link.rel = 'icon';
    document.head.appendChild(link);
  }
  link.href = href;
  link.removeAttribute('type');
}

// 标题等站点配置异步刷新（后台改完即时生效）
// 从路径取店铺标识码 /site/s/{shop}，带店铺信息时优先用该用户的配置
const bootPromo = (location.pathname.match(/^\/site\/s\/([^/]+)/)?.[1] ?? '').toLowerCase();
fetchSiteConfig(bootPromo || undefined).then((cfg) => {
  if (cfg) {
    applySiteBrand(cfg);
    window.__SITE_CONFIG__ = cfg;
  }
});
