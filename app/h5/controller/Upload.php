<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\OrderPhotoService;
use RuntimeException;
use think\Request;

/**
 * C 端下单材料上传：落临时目录，返回 32 位 token；下单提交时转正
 */
class Upload extends BaseController
{
    /** POST /h5/upload/image  multipart: file */
    public function image(Request $request)
    {
        $file = $request->file('file');
        if (!$file) {
            return json_fail(422, '请选择照片文件');
        }
        try {
            return json_ok(OrderPhotoService::storeUploadedFile($file));
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        } catch (\Throwable $e) {
            return json_fail(500, '照片保存失败，请重试');
        }
    }
}
