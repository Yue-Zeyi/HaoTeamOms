<?php
declare(strict_types=1);

namespace app\middleware;

use think\facade\Cache;
use think\facade\Db;
use think\Request;
use think\Response;

/**
 * 前端 SPA 托管：
 * - /manage/*        管理端（Vue Router history fallback → public/manage/index.html）
 * - /site/*          C 端静态资源（真实文件放行）
 * - / 与 C 端路由    C 端（→ public/site/index.html；public/index.html 为其拷贝）
 * - /media/*         材料照片签名输出（免登录，校验签名后读本地文件）
 * - /m/*            移动端管理端（Vite SPA，history fallback → public/m/index.html）
 * - /admin /h5 /callback /storage 为后端 API 与存储，不在此处理
 * - /robots.txt /sitemap.xml 动态生成（不落静态文件，避免店铺/商品信息过期）
 */
class AdminSpa
{
    public function handle(Request $request, \Closure $next): Response
    {
        $path = trim($request->pathinfo(), '/');

        // SEO：动态 robots / sitemap（必须放在静态回落之前）
        if ($path === 'robots.txt') {
            return $this->robots($request);
        }
        if ($path === 'sitemap.xml') {
            return $this->sitemap($request);
        }

        // 管理端
        if ($path === 'm' || str_starts_with($path, 'm/')) {
            $file = public_path() . '/' . $path;
            if ($path !== 'm' && is_file($file)) {
                return $next($request); // 静态资源
            }
            if ((bool) pathinfo($path, PATHINFO_EXTENSION)) {
                return json_fail(404, '资源不存在');
            }
            return $this->serveHtml('m/index.html');
        }

        if ($path === 'manage' || str_starts_with($path, 'manage/')) {
            $file = public_path() . '/' . $path;
            if ($path !== 'manage' && is_file($file)) {
                return $next($request); // 静态资源
            }
            // 带资源扩展名的缺失文件（旧 hash JS/CSS 404）返回 404，避免被伪装成 HTML
            if ((bool) pathinfo($path, PATHINFO_EXTENSION)) {
                return json_fail(404, '资源不存在');
            }
            return $this->serveHtml('manage/index.html');
        }

        // 企业微信聊天侧边栏（独立 Vant 应用，挂在 /wecom/）
        if ($path === 'wecom' || str_starts_with($path, 'wecom/')) {
            $file = public_path() . '/' . $path;
            if ($path !== 'wecom' && is_file($file)) {
                return $next($request);
            }
            if ((bool) pathinfo($path, PATHINFO_EXTENSION)) {
                return json_fail(404, '资源不存在');
            }
            return $this->serveHtml('wecom/index.html');
        }

        // C 端：/site/* 是 H5 的 history 路由前缀（/site/photo/{token}、/site/result/...）
        // 真实静态文件放行；带扩展名的缺失资源 404；其余回落到 site/index.html。
        if ($path === 'site') {
            // 无斜杠时统一到 /site/，避免 Vue Router base 与目录首页行为不一致
            return redirect('/site/')->code(302);
        }
        if (str_starts_with($path, 'site/')) {
            if (is_file(public_path() . '/' . $path)) {
                return $next($request);
            }
            if ((bool) pathinfo($path, PATHINFO_EXTENSION)) {
                return json_fail(404, '资源不存在');
            }
            return $this->serveHtml('site/index.html');
        }

        // 安装向导（public/install/index.php）：直接放行给 Web 服务器
        if ($path === 'install' || str_starts_with($path, 'install/')) {
            // 无斜杠时重定向到带斜杠，确保 index.php 被识别为目录默认页
            if ($path === 'install') {
                return redirect('/install/')->code(302);
            }
            return $next($request);
        }

        // 根目录真实文件直接放行（企微可信域名验证文件 WW_verify_*.txt、其它站点校验文件）
        if ($path !== '' && is_file(public_path() . '/' . $path)) {
            return $next($request);
        }

        // 根路径与 C 端前端路由（排除 API/存储前缀）
        $reserved = ['admin', 'h5', 'callback', 'storage', 'site', 'manage', 'wecom', 'install', 'media', 'm', 'openapi', 'favicon.ico', 'robots.txt', 'index.php'];
        if ($path === '' || !in_array(explode('/', $path)[0], $reserved, true)) {
            return $this->serveHtml('site/index.html');
        }

        return $next($request);
    }

    /**
     * robots.txt：只开放 C 端店铺页，屏蔽后台 / API / 支付 / 结果 / 补照片
     */
    private function robots(Request $request): Response
    {
        $site = $this->siteUrl($request);
        $lines = [
            'User-agent: *',
            'Allow: /site/',
            'Disallow: /manage/',
            'Disallow: /wecom/',
            'Disallow: /admin/',
            'Disallow: /h5/',
            'Disallow: /callback/',
            'Disallow: /openapi/',
            'Disallow: /install/',
            'Disallow: /site/query',
            'Disallow: /site/pay/',
            'Disallow: /site/result/',
            'Disallow: /site/photo/',
            'Disallow: /storage/',
            '',
            'Sitemap: ' . $site . '/sitemap.xml',
        ];
        return response(implode("\n", $lines) . "\n", 200)->header([
            'Content-Type'  => 'text/plain; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /**
     * sitemap.xml：启用店铺的首页 + 在售商品详情页
     * 同一商品在不同店铺下各自收录（店铺即独立门面）；渠道链接不入 sitemap。
     */
    private function sitemap(Request $request): Response
    {
        $site = $this->siteUrl($request);
        $cacheKey = 'seo:sitemap:' . md5($site);
        $xml = Cache::get($cacheKey);
        if (!is_string($xml) || $xml === '') {
            $shops = Db::name('admins')
                ->where('status', 1)
                ->where('shop_code', '<>', '')
                ->order('id', 'asc')
                ->limit(500)
                ->column('shop_code');
            $products = Db::name('products')
                ->where('status', 1)
                ->where('hide_in_shop', 0)
                ->field('id, updated_at')
                ->order('id', 'desc')
                ->limit(2000)
                ->select()
                ->toArray();

            $urls = [];
            foreach ($shops as $code) {
                $base = $site . '/site/s/' . rawurlencode((string) $code);
                $urls[] = ['loc' => $base, 'lastmod' => null, 'changefreq' => 'daily', 'priority' => '0.8'];
                foreach ($products as $product) {
                    $urls[] = [
                        'loc'        => $base . '/product/' . (int) $product['id'],
                        'lastmod'    => $this->isoTime((string) ($product['updated_at'] ?? '')),
                        'changefreq' => 'weekly',
                        'priority'   => '0.7',
                    ];
                    if (count($urls) >= 20000) {
                        break 2;
                    }
                }
            }

            $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
            $out .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
            foreach ($urls as $url) {
                $out .= '  <url><loc>' . $this->xmlEscape($url['loc']) . '</loc>';
                if ($url['lastmod'] !== null) {
                    $out .= '<lastmod>' . $url['lastmod'] . '</lastmod>';
                }
                $out .= '<changefreq>' . $url['changefreq'] . '</changefreq>';
                $out .= '<priority>' . $url['priority'] . '</priority></url>' . "\n";
            }
            $out .= '</urlset>' . "\n";

            $xml = $out;
            Cache::set($cacheKey, $xml, 600);
        }

        return response($xml, 200)->header([
            'Content-Type'  => 'application/xml; charset=utf-8',
            'Cache-Control' => 'public, max-age=600',
        ]);
    }

    private function siteUrl(Request $request): string
    {
        $url = rtrim((string) \app\service\SettingService::get('site_url', ''), '/');
        return $url !== '' ? $url : rtrim((string) $request->domain(), '/');
    }

    private function isoTime(string $datetime): ?string
    {
        if ($datetime === '') {
            return null;
        }
        $ts = strtotime($datetime);
        return $ts !== false ? date('Y-m-d\TH:i:sP', $ts) : null;
    }

    private function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function serveHtml(string $relative): Response
    {
        $file = public_path() . $relative;
        if (is_file($file)) {
            // index.html 必须禁缓存：内容引用带 hash 的构建产物，缓存旧版会导致 SPA 内导航 404 空白
            return response((string) file_get_contents($file), 200)
                ->header([
                    'Content-Type'  => 'text/html',
                    'Cache-Control' => 'no-cache, no-store, must-revalidate',
                    'Pragma'        => 'no-cache',
                    'Expires'       => '0',
                    // 不限制脚本来源（Vite 产物需要），但禁止被嵌套、禁止 object/base 注入
                    'Content-Security-Policy' => "frame-ancestors 'self'; object-src 'none'; base-uri 'self'",
                ]);
        }
        return json_fail(404, '前端资源未构建，请先执行前端构建');
    }
}
