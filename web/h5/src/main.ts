import { createApp } from 'vue';
import { createRouter, createWebHistory } from 'vue-router';
import Vant from 'vant';
import App from './App.vue';
import { routes } from './router';
import 'vant/lib/index.css';
import './style.css';

// C 端站点信息从后端 settings 动态取（品牌可配置原则）
import { fetchSiteConfig } from './api';

const router = createRouter({
  // 产物在 /site/ 下托管，前端路由全部在其内
  history: createWebHistory('/site/'),
  routes,
});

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

// 标题等站点配置异步刷新（后台改完即时生效）
// 从 URL 取店铺标识码 ?u=，带店铺信息时优先用该用户的配置
const bootPromo = new URLSearchParams(location.search).get('u') ?? '';
fetchSiteConfig(bootPromo || undefined).then((cfg) => {
  if (cfg?.site_name) {
    document.title = String(cfg.site_name);
    window.__SITE_CONFIG__ = cfg;
  }
});
