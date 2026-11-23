<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\ImageStore;
use think\Request;

/**
 * C 端照片上传：落临时目录，返回 32 位 token；下单提交时转正
 */
class Upload extends BaseController
{
    private const ALLOW_EXT = ['jpg', 'jpeg', 'png', 'webp'];
    private const MAX_BYTES = 8 * 1024 * 1024; // 8MB

    /** POST /h5/upload/image  multipart: file */
    public function image(Request $request)
    {
        $file = $request->file('file');
        if (!$file || !$file->isValid()) {
            return json_fail(422, '请选择照片文件');
        }
        $ext = strtolower($file->getOriginalExtension());
        if (!in_array($ext, self::ALLOW_EXT, true)) {
            return json_fail(422, '仅支持 JPG/PNG/WebP 图片');
        }
        if ($file->getSize() > self::MAX_BYTES) {
            return json_fail(422, '照片不能超过 8MB');
        }

        $binary = (string) file_get_contents($file->getPathname());
        // 按魔数二次校验真实类型（防伪装扩展名）
        if (!self::isImageBinary($binary)) {
            return json_fail(422, '文件不是有效图片');
        }

        try {
            $saved = ImageStore::saveFromBinary($binary, 'image/' . ($ext === 'jpeg' ? 'jpg' : $ext), 'photos_tmp');
        } catch (\Throwable $e) {
            return json_fail(500, '照片保存失败，请重试');
        }

        // token = 文件名去扩展名（32 位随机十六进制）
        $token = pathinfo(basename($saved['path']), PATHINFO_FILENAME);
        /**
         * preview 必须用 resolveUrl 解析，不能硬编码 /storage/photos_tmp/
         *
         * 存储驱动可能是云端（OSS/COS/Kodo），此时 path 是完整 URL，
         * 拼 /storage/ 前缀会 404，C 端上传后立刻变成破图。
         */
        return json_ok([
            'token'    => $token,
            'preview'  => \app\service\storage\Manager::resolveUrl($saved['path']),
            'path'     => $saved['path'],   // 原始存储地址，下单时回传，避免跨驱动找不到临时文件
            'size'     => $saved['size'],
        ]);
    }

    private static function isImageBinary(string $binary): bool
    {
        $head = substr($binary, 0, 12);
        return str_starts_with($head, "\xFF\xD8\xFF")
            || str_starts_with($head, "\x89PNG")
            || (substr($head, 0, 4) === 'RIFF' && substr($binary, 8, 4) === 'WEBP');
    }
}
