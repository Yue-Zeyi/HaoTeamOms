<?php
declare(strict_types=1);

namespace app\media\controller;

use app\service\MediaGate;
use think\Request;
use think\Response;

/**
 * 材料照片输出（签名校验后读取本地文件）
 *
 * 路径：GET /media/photo?p=<base64url(path)>&e=<exp>&sig=<签名>
 * 由 MediaGate 签名；无签名或签名过期一律 403。
 * 该端点免登录（上游渠道需要从公网拉取），安全性完全依赖签名。
 */
class Photo
{
    public function index(Request $request): Response
    {
        $path = MediaGate::verify(
            (string) $request->get('p', ''),
            (int) $request->get('e', 0),
            (string) $request->get('sig', '')
        );
        if ($path === null) {
            return $this->deny(403, '链接无效或已过期');
        }

        $base = realpath(public_path());
        $abs  = realpath(public_path() . ltrim($path, '/'));
        // 必须以 public 目录为根，防止 ../ 逃逸
        if ($base === false || $abs === false || !str_starts_with($abs, $base . DIRECTORY_SEPARATOR)) {
            return $this->deny(403, '非法路径');
        }
        if (!is_file($abs)) {
            return $this->deny(404, '文件不存在');
        }

        $mime = match (strtolower(pathinfo($abs, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png'         => 'image/png',
            'webp'        => 'image/webp',
            'gif'         => 'image/gif',
            default       => 'application/octet-stream',
        };

        $body = (string) file_get_contents($abs);
        return response($body, 200, [
            'Content-Type'           => $mime,
            'Content-Length'         => (string) strlen($body),
            // 只在浏览器/客户端本地缓存，链路中间不缓存敏感影像
            'Cache-Control'          => 'private, max-age=1800',
            'Referrer-Policy'        => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition'    => 'inline; filename="' . basename($abs) . '"',
        ]);
    }

    private function deny(int $code, string $msg): Response
    {
        return response($msg, $code, [
            'Content-Type'    => 'text/plain; charset=utf-8',
            'Cache-Control'   => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
