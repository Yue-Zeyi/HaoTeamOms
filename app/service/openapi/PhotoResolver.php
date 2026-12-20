<?php
declare(strict_types=1);

namespace app\service\openapi;

use app\service\http\ChannelHttpException;
use app\service\http\HttpClient;
use app\service\http\UrlGuard;
use app\service\ImageStore;
use app\service\OrderPhotoService;
use RuntimeException;

/**
 * 开放 API 材料照片：下游传公网 URL
 *
 * 按 API 渠道配置：
 *   direct   直接保存原 URL（不下载；仍校验 URL 合法且非内网）
 *   transfer 下载校验图片并转存到我方存储
 */
final class PhotoResolver
{
    public const KEYS = ['idcard_front', 'idcard_back', 'idcard_hand', 'photo4'];
    public const MAX_BYTES = 8 * 1024 * 1024;

    /**
     * @param array $product 产品行
     * @param array $urls    key => url
     * @param string $mode   direct / transfer
     * @return array<string, array{file:string,token:string,size:int}>
     */
    public static function resolveForCreate(array $product, array $urls, string $mode = 'transfer'): array
    {
        $required = OrderPhotoService::requiredKeysForProduct($product);
        $clean = [];
        foreach ($urls as $key => $url) {
            $key = (string) $key;
            if (!in_array($key, self::KEYS, true)) {
                continue;
            }
            $url = trim((string) $url);
            if ($url !== '') {
                $clean[$key] = $url;
            }
        }
        foreach ($required as $key) {
            if (!isset($clean[$key])) {
                throw new RuntimeException('缺少材料照片：' . (OrderPhotoService::LABELS[$key] ?? $key));
            }
        }
        if ($clean === []) {
            return [];
        }
        $out = [];
        foreach ($clean as $key => $url) {
            $out[$key] = self::resolveOne($url, $mode);
        }
        return $out;
    }

    /** 补传：只解析本次提供的照片（合并与必传校验交给 OrderPhotoService） */
    public static function resolveForResend(array $urls, string $mode = 'transfer'): array
    {
        $out = [];
        foreach ($urls as $key => $url) {
            $key = (string) $key;
            if (!in_array($key, self::KEYS, true)) {
                continue;
            }
            $url = trim((string) $url);
            if ($url === '') {
                continue;
            }
            $out[$key] = self::resolveOne($url, $mode);
        }
        return $out;
    }

    public static function resolveOne(string $url, string $mode): array
    {
        if (strlen($url) > 1000) {
            throw new RuntimeException('照片 URL 过长');
        }
        try {
            UrlGuard::assert($url);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('照片 URL 不合法：' . $e->getMessage());
        }
        if ($mode === 'direct') {
            return ['file' => $url, 'token' => '', 'size' => 0];
        }

        try {
            $res = HttpClient::get($url, 20);
        } catch (ChannelHttpException $e) {
            throw new RuntimeException('照片下载失败：' . $e->getMessage());
        }
        if ((int) $res['http_code'] !== 200 || $res['body'] === '') {
            throw new RuntimeException('照片下载失败，HTTP ' . (int) $res['http_code']);
        }
        if (strlen($res['body']) > self::MAX_BYTES) {
            throw new RuntimeException('照片超过 8MB 限制');
        }
        $contentType = strtolower(trim(explode(';', (string) $res['content_type'])[0]));
        if ($contentType !== '' && !str_starts_with($contentType, 'image/')) {
            // Content-Type 可能配置错误，仍以二进制魔数兜底
            $contentType = '';
        }
        if (!self::looksLikeImage($res['body'])) {
            throw new RuntimeException('URL 内容不是有效图片');
        }
        try {
            $saved = ImageStore::saveFromBinary($res['body'], $contentType ?: 'image/jpeg', 'photos');
        } catch (\Throwable $e) {
            throw new RuntimeException('照片保存失败：' . $e->getMessage());
        }
        return [
            'file'  => $saved['path'],
            'token' => bin2hex(random_bytes(16)),
            'size'  => (int) $saved['size'],
        ];
    }

    private static function looksLikeImage(string $binary): bool
    {
        $head = substr($binary, 0, 12);
        return str_starts_with($head, "\xFF\xD8\xFF")
            || str_starts_with($head, "\x89PNG")
            || (substr($head, 0, 4) === 'RIFF' && substr($binary, 8, 4) === 'WEBP')
            || str_starts_with($head, 'GIF8');
    }
}
