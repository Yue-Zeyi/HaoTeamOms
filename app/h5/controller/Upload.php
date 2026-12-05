<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\OrderPhotoService;
use RuntimeException;
use think\facade\Cache;
use think\Request;

/**
 * C 端下单材料上传：落临时目录，返回 32 位 token；下单提交时转正
 */
class Upload extends BaseController
{
    /** POST /h5/upload/image  multipart: file */
    public function image(Request $request)
    {
        // 同 IP 每小时最多 60 张，防止匿名批量占用磁盘
        $key = 'h5_upload:' . md5((string) $request->ip()) . ':' . intdiv(time(), 3600);
        $used = (int) Cache::get($key, 0);
        if ($used >= 60) {
            return json_fail(429, '上传过于频繁，请稍后再试');
        }
        Cache::set($key, $used + 1, 3600);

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
