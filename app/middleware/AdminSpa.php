<?php
declare(strict_types=1);

namespace app\middleware;

use think\Request;
use think\Response;

/**
 * 前端 SPA 托管：
 * - /manage/*        管理端（Vue Router history fallback → public/manage/index.html）
 * - /site/*          C 端静态资源（真实文件放行）
 * - / 与 C 端路由    C 端（→ public/site/index.html；public/index.html 为其拷贝）
 * - /admin /h5 /callback /storage 为后端 API 与存储，不在此处理
 */
class AdminSpa
{
    public function handle(Request $request, \Closure $next): Response
    {
        $path = trim($request->pathinfo(), '/');

        // 管理端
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

        // 根路径与 C 端前端路由（排除 API/存储前缀）
        $reserved = ['admin', 'h5', 'callback', 'storage', 'site', 'manage', 'install', 'favicon.ico', 'robots.txt', 'index.php'];
        if ($path === '' || !in_array(explode('/', $path)[0], $reserved, true)) {
            return $this->serveHtml('site/index.html');
        }

        return $next($request);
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
