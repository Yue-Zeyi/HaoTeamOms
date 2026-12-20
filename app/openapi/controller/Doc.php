<?php
declare(strict_types=1);

namespace app\openapi\controller;

use app\BaseController;
use app\service\SettingService;
use think\Request;
use think\Response;

/**
 * 对外 API 文档（访问密码保护）
 */
class Doc extends BaseController
{
    private const COOKIE = 'openapi_doc_auth';

    public function index(Request $request)
    {
        $password = (string) SettingService::get('openapi_doc_password', 'HaoTeam2026');
        if ($password === '') {
            $password = 'HaoTeam2026';
        }
        $token = hash_hmac('sha256', 'openapi-doc-v1', $password);

        if (strtoupper($request->method()) === 'POST') {
            $input = trim((string) $request->post('password', ''));
            if ($input !== '' && hash_equals($password, $input)) {
                setcookie(self::COOKIE, $token, [
                    'expires' => time() + 7 * 86400,
                    'path' => '/',
                    'httponly' => true,
                    'samesite' => 'Lax',
                    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                ]);
                return redirect('/openapi/doc')->code(302);
            }
            return response($this->loginHtml('访问密码不正确'), 200, ['Content-Type' => 'text/html; charset=utf-8']);
        }

        $cookie = (string) ($_COOKIE[self::COOKIE] ?? '');
        if ($cookie === '' || !hash_equals($token, $cookie)) {
            return response($this->loginHtml(), 200, ['Content-Type' => 'text/html; charset=utf-8']);
        }
        $file = root_path() . 'app' . DIRECTORY_SEPARATOR . 'openapi' . DIRECTORY_SEPARATOR . 'view' . DIRECTORY_SEPARATOR . 'api-doc.html';
        $siteName = self::siteName();
        $siteLogo = self::siteLogo();
        if (is_file($file)) {
            $html = (string) file_get_contents($file);
            $html = strtr($html, [
                '{{SITE_NAME}}' => htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'),
                '{{SITE_LOGO}}' => htmlspecialchars($siteLogo, ENT_QUOTES, 'UTF-8'),
            ]);
        } else {
            $html = '<h1>API 文档尚未生成</h1>';
        }
        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** 当前系统名称（settings.site_name，空则回退默认值） */
    private static function siteName(): string
    {
        $name = trim((string) SettingService::get('site_name', ''));
        return $name !== '' ? $name : 'HaoTeam OMS';
    }

    /** 当前系统 Logo（settings.site_logo，相对路径保持同源） */
    private static function siteLogo(): string
    {
        $logo = trim((string) SettingService::get('site_logo', ''));
        if ($logo === '') {
            return '/storage/brand/logo.png';
        }
        if (str_starts_with($logo, '/') || preg_match('#^https?://#i', $logo)) {
            return $logo;
        }
        return \app\service\ImageStore::url($logo);
    }

    public function logout(Request $request)
    {
        setcookie(self::COOKIE, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        return redirect('/openapi/doc')->code(302);
    }

    private function loginHtml(string $error = ''): string
    {
        $err = $error !== ''
            ? '<div class="err">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>'
            : '';
        $siteName = htmlspecialchars(self::siteName(), ENT_QUOTES, 'UTF-8');
        $siteLogo = htmlspecialchars(self::siteLogo(), ENT_QUOTES, 'UTF-8');
        return <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>开放 API 接入文档 · {$siteName}</title>
<link rel="icon" href="{$siteLogo}">
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:#f2f3f5;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;color:#1d2129;-webkit-font-smoothing:antialiased}
.box{width:400px;max-width:100%;padding:32px;background:#fff;border:1px solid #e5e6eb;border-radius:14px;box-shadow:0 12px 32px -16px rgba(29,33,41,.22)}
.brand{display:flex;align-items:center;gap:10px;margin-bottom:24px}
.brand img{width:32px;height:32px;object-fit:contain;display:block}
.brand-text{display:flex;align-items:baseline;gap:8px;font-size:15px;font-weight:600;color:#1d2129}
.brand-text span{font-size:12px;font-weight:400;color:#86909c}
h1{margin:0 0 8px;font-size:20px;font-weight:600;letter-spacing:-.01em}
p{margin:0 0 22px;font-size:13px;line-height:1.7;color:#86909c}
label{display:block;margin-bottom:7px;font-size:12.5px;color:#4e5969}
input{width:100%;height:38px;padding:0 12px;font-size:14px;color:#1d2129;background:#fff;border:1px solid #e5e6eb;border-radius:8px;outline:none;transition:border-color .15s,box-shadow .15s}
input:focus{border-color:#165dff;box-shadow:0 0 0 3px rgba(22,93,255,.12)}
button{margin-top:16px;width:100%;height:38px;border:0;border-radius:8px;background:#165dff;color:#fff;font-size:14px;font-weight:500;cursor:pointer;transition:background .15s}
button:hover{background:#4080ff}
.err{margin-bottom:16px;padding:9px 11px;font-size:12px;line-height:1.5;color:#cb2634;background:#ffece8;border:1px solid #fdcdc5;border-radius:8px}
</style>
</head>
<body>
<form class="box" method="post" action="/openapi/doc">
  <div class="brand">
    <img src="{$siteLogo}" alt="{$siteName}">
    <div class="brand-text">{$siteName} <span>开放 API 文档</span></div>
  </div>
  <h1>开发者文档访问</h1>
  <p>本文档仅向对接方开放，请输入平台提供的访问密码。</p>
  {$err}
  <label for="password">访问密码</label>
  <input id="password" name="password" type="password" placeholder="请输入访问密码" autocomplete="current-password" autofocus>
  <button type="submit">进入文档</button>
</form>
</body>
</html>
HTML;
    }
}
