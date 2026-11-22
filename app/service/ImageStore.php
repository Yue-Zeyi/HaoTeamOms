<?php
declare(strict_types=1);

namespace app\service;

use app\service\http\ChannelHttpException;
use app\service\http\HttpClient;

/**
 * 图片存储服务
 * - 产品图：从上游 URL 转存到 public/storage/products/（公开静态目录）
 * - C 端材料照片：见订单模块（临时目录 + /p/{token} 外链，另实现）
 */
class ImageStore
{
    /** 允许的图片 MIME → 扩展名 */
    private const MIME_EXT = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    private const MAX_BYTES = 10 * 1024 * 1024; // 10MB

    /**
     * 从 URL 下载图片转存到本地，返回可公开访问的相对路径（/storage/products/20261120/ab12....jpg）
     * 下载失败抛出异常，由调用方决定是否回退使用原始 URL
     */
    public static function saveFromUrl(string $url, string $scene = 'products'): string
    {
        if (!preg_match('#^https?://#i', $url)) {
            throw new \InvalidArgumentException('非法图片URL');
        }
        [$body, $contentType] = self::fetch($url);
        return self::store($body, $contentType, $scene);
    }

    /**
     * 保存上传的原始内容（C 端材料照片用，先入临时目录）
     *
     * @param string $scene products 临时照片用 photos_tmp
     * @return array{path: string, mime: string, size: int} path 为 public 下相对路径
     */
    public static function saveFromBinary(string $binary, string $contentType, string $scene): array
    {
        $path = self::store($binary, $contentType, $scene);
        return ['path' => $path, 'mime' => $contentType, 'size' => strlen($binary)];
    }

    /** @return array{0: string, 1: string} [二进制, Content-Type] */
    private static function fetch(string $url): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new ChannelHttpException('curl init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
        ]);
        $caInfo = (string) \think\facade\Env::get('http.cainfo', '');
        if ($caInfo !== '' && is_file($caInfo)) {
            curl_setopt($ch, CURLOPT_CAINFO, $caInfo);
        }
        $body = curl_exec($ch);
        if ($body === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new ChannelHttpException("图片下载失败: {$error}");
        }
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        if ($code !== 200 || $body === '' || strlen($body) > self::MAX_BYTES) {
            throw new ChannelHttpException("图片下载异常 http={$code} size=" . strlen($body));
        }
        return [$body, strtok($type, ';') ?: ''];
    }

    /** 落盘：产品图 public/storage/products/{yyyymmdd}/{随机}.{ext}；照片（photos_tmp/photos）public/storage/{scene}/{随机}.{ext} */
    private static function store(string $binary, string $contentType, string $scene): string
    {
        $ext = self::MIME_EXT[strtolower($contentType)] ?? null;
        if ($ext === null) {
            // Content-Type 不可靠时按二进制魔数识别
            $ext = self::sniff($binary);
        }
        if ($ext === null) {
            throw new ChannelHttpException('不支持的图片类型: ' . $contentType);
        }

        // 照片场景平铺存储（token 即文件名）；products/editor 用日期目录
        $flat = in_array($scene, ['photos_tmp', 'photos'], true);
        $dir = public_path() . 'storage/' . $scene . ($flat ? '' : '/' . date('Ymd'));
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            throw new ChannelHttpException('创建存储目录失败');
        }
        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        if (file_put_contents($dir . '/' . $filename, $binary) === false) {
            throw new ChannelHttpException('图片写入失败');
        }
        return '/storage/' . $scene . ($flat ? '' : '/' . date('Ymd')) . '/' . $filename;
    }

    private static function sniff(string $binary): ?string
    {
        $head = substr($binary, 0, 12);
        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return 'jpg';
        }
        if (str_starts_with($head, "\x89PNG")) {
            return 'png';
        }
        if (substr($head, 0, 4) === 'RIFF' && substr($binary, 8, 4) === 'WEBP') {
            return 'webp';
        }
        if (str_starts_with($head, 'GIF8')) {
            return 'gif';
        }
        return null;
    }
}
