<?php
declare(strict_types=1);

namespace app\service;

use app\service\http\ChannelHttpException;
use app\service\http\HttpClient;
use app\service\storage\Manager as StorageManager;

/**
 * 图片存储服务
 *
 * 落盘位置由 settings.storage_config 决定（local / 阿里云 OSS / 腾讯云 COS / 七牛 Kodo），
 * 上层只关心「拿到一个可访问的 URL」，不关心存到哪。
 *
 * 关键约定：
 *   - 本地驱动返回相对路径 /storage/{key}（与改造前一致，存量数据无需迁移）
 *   - 云端驱动返回完整 URL https://cdn/{key}
 *   - 切换驱动时不删 public/storage，老 URL 永久有效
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

    /**
     * 下载图片
     *
     * v2：改走 Guzzle（HttpClient::get），统一超时与 CA 配置。
     * 与原实现的差异：不再手动 follow redirect —— Guzzle 默认跟 3 次。
     *
     * @return array{0: string, 1: string} [二进制, Content-Type]
     */
    private static function fetch(string $url): array
    {
        try {
            $res = HttpClient::get($url, 20);
        } catch (ChannelHttpException $e) {
            throw new ChannelHttpException('图片下载失败: ' . $e->getMessage());
        }

        $body = $res['body'];
        if ($res['http_code'] !== 200 || $body === '') {
            throw new ChannelHttpException("图片下载异常 http={$res['http_code']} size=" . strlen($body));
        }
        if (strlen($body) > self::MAX_BYTES) {
            throw new ChannelHttpException('图片超过 10MB 限制');
        }

        return [$body, strtok($res['content_type'], ';') ?: ''];
    }

    /**
     * 落盘：交给 StorageManager 决定去哪
     *
     * key 规则保持不变（与改造前一致，所以本地驱动产出的 URL 和存量数据完全同构）：
     *   products/editor → {scene}/{Ymd}/{random}.{ext}
     *   photos_tmp/photos → {scene}/{random}.{ext}（平铺，token 即文件名）
     */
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

        $flat = in_array($scene, ['photos_tmp', 'photos'], true);
        $key = $scene . ($flat ? '' : '/' . date('Ymd')) . '/' . bin2hex(random_bytes(16)) . '.' . $ext;

        return StorageManager::put($key, $binary, 'image/' . $ext);
    }

    /**
     * 把库里存的地址转成可直接使用的 URL
     *
     * 兼容三种情况：绝对 URL（云端/上游原图）、/storage 相对路径（本地存量）、空值。
     * 所有「把图片地址输出给前端或上游」的地方都应该过这个函数。
     */
    public static function url(?string $stored): string
    {
        return StorageManager::resolveUrl($stored);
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
