<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\ImageStore;
use think\facade\Cache;
use think\Request;

/**
 * 管理端图片上传（产品封面 / 详情图 / 富文本插图）
 */
class Upload extends BaseController
{
    private const ALLOW_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    private const MAX_BYTES = 10 * 1024 * 1024; // 10MB

    /**
     * POST /admin/upload/image  multipart: file, scene(products|editor)
     * @return  {url: '/storage/products/.../xxx.png', size, mime}
     */
    public function image(Request $request)
    {
        if ($deny = $this->overQuota($request, 1)) {
            return $deny;
        }
        $file = $request->file('file');
        if (!$file || !$file->isValid()) {
            return json_fail(422, '请选择图片文件');
        }

        $ext = strtolower($file->getOriginalExtension());
        if (!in_array($ext, self::ALLOW_EXT, true)) {
            return json_fail(422, '仅支持 JPG / PNG / WebP / GIF');
        }
        if ($file->getSize() > self::MAX_BYTES) {
            return json_fail(422, '图片不能超过 10MB');
        }

        $binary = (string) file_get_contents($file->getPathname());
        if (!self::isImageBinary($binary)) {
            return json_fail(422, '文件不是有效图片');
        }

        $scene = (string) $request->post('scene', 'products');
        if (!in_array($scene, ['products', 'editor', 'shop'], true)) {
            $scene = 'products';
        }

        try {
            $saved = ImageStore::saveFromBinary(
                $binary,
                'image/' . ($ext === 'jpeg' ? 'jpg' : $ext),
                $scene,
            );
        } catch (\Throwable $e) {
            return json_fail(500, '图片保存失败: ' . $e->getMessage());
        }

        return json_ok([
            'url'  => $saved['path'],
            'size' => $saved['size'],
            'mime' => $saved['mime'],
        ]);
    }

    /**
     * POST /admin/upload/batch  批量上传（详情图）
     */
    public function batch(Request $request)
    {
        $files = $request->file('files');
        if (!$files) {
            return json_fail(422, '请选择图片文件');
        }
        $files = is_array($files) ? $files : [$files];
        if (count($files) > 20) {
            return json_fail(422, '单次最多上传 20 张图片');
        }
        if ($deny = $this->overQuota($request, count($files))) {
            return $deny;
        }

        $urls = [];
        $errors = [];
        foreach ($files as $f) {
            if (!$f || !$f->isValid()) {
                $errors[] = '文件无效';
                continue;
            }
            $ext = strtolower($f->getOriginalExtension());
            if (!in_array($ext, self::ALLOW_EXT, true)) {
                $errors[] = $f->getOriginalName() . ': 类型不支持';
                continue;
            }
            if ($f->getSize() > self::MAX_BYTES) {
                $errors[] = $f->getOriginalName() . ': 超过 10MB';
                continue;
            }
            $binary = (string) file_get_contents($f->getPathname());
            if (!self::isImageBinary($binary)) {
                $errors[] = $f->getOriginalName() . ': 非有效图片';
                continue;
            }
            try {
                $saved = ImageStore::saveFromBinary($binary, 'image/' . ($ext === 'jpeg' ? 'jpg' : $ext), 'products');
                $urls[] = $saved['path'];
            } catch (\Throwable $e) {
                $errors[] = $f->getOriginalName() . ': 保存失败';
            }
        }

        return json_ok(['urls' => $urls, 'errors' => $errors]);
    }

    /** 简单上传配额：单账号每小时最多 100 张，防止把后台当图床 */
    private function overQuota(Request $request, int $count)
    {
        $key = 'admin_upload:' . (int) $request->adminId . ':' . intdiv(time(), 3600);
        $used = (int) Cache::get($key, 0);
        if ($used + $count > 100) {
            return json_fail(429, '上传过于频繁，请稍后再试');
        }
        Cache::set($key, $used + $count, 3600);
        return null;
    }

    private static function isImageBinary(string $binary): bool
    {
        if ($binary === '') {
            return false;
        }
        $head = substr($binary, 0, 12);
        return str_starts_with($head, "\xFF\xD8\xFF")        // JPEG
            || str_starts_with($head, "\x89PNG")              // PNG
            || (substr($head, 0, 4) === 'RIFF' && substr($binary, 8, 4) === 'WEBP')
            || str_starts_with($head, 'GIF8');                // GIF
    }
}
