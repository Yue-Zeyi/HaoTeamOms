<?php
declare(strict_types=1);

namespace app\service;

use RuntimeException;

/** 外链跳转地址校验：仅允许 http/https，禁止 javascript/data 等伪协议 */
class RedirectUrl
{
    public const MAX_LENGTH = 1000;

    public static function normalize(mixed $value, string $label = '跳转链接'): ?string
    {
        $url = trim((string) ($value ?? ''));
        if ($url === '') {
            return null;
        }
        if (mb_strlen($url) > self::MAX_LENGTH) {
            throw new RuntimeException($label . '不能超过 ' . self::MAX_LENGTH . ' 个字符');
        }
        // 禁止换行/控制字符
        if (preg_match('/[\x00-\x1F\x7F]/', $url)) {
            throw new RuntimeException($label . '格式不正确');
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new RuntimeException($label . '格式不正确，请填写完整 http:// 或 https:// 地址');
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException($label . '仅支持 http:// 或 https:// 地址');
        }
        return $url;
    }

    public static function validateForMode(int $mode, ?string $url): void
    {
        if (in_array($mode, [1, 2], true) && trim((string) $url) === '') {
            throw new RuntimeException('办理方式为跳转外链时，必须填写跳转链接');
        }
    }
}
