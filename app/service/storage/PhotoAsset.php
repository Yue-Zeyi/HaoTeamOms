<?php
declare(strict_types=1);

namespace app\service\storage;

use app\service\http\HttpClient;
use app\service\http\ChannelHttpException;
use RuntimeException;

/**
 * 订单照片资源（三种形态）
 *
 * 背景：不同上游要的照片形式不同
 *   - 传 URL      → 卡业联盟 / 敢探号 / 号易
 *   - 传 Base64   → 172
 *   - 传文件      → 极团（multipart 随提单）
 *   - 先传文件    → 广梦云（先上传到上游静态资源，再传 fileUrl）
 *
 * 适配器只声明要哪种（ChannelInterface::photoMode()），
 * 由本类统一提供对应形态，避免每个适配器各写一套转换（172 就是这么写坏的）。
 */
final class PhotoAsset
{
    private ?string $cachedBinary = null;

    /**
     * @param string $stored 数据库里存的地址（/storage/xxx 相对路径 或 https://cdn/xxx）
     * @param string $mime   图片 MIME
     */
    public function __construct(
        private string $stored,
        private string $mime = 'image/jpeg',
    ) {
    }

    /** 从数据库存的地址构造（自动推断 MIME） */
    public static function fromStored(?string $stored): ?self
    {
        $stored = trim((string) $stored);
        if ($stored === '') return null;
        return new self($stored, self::guessMime($stored));
    }

    /** 公网 URL */
    public function url(): string
    {
        return Manager::resolveUrl($this->stored);
    }

    /**
     * 原始二进制
     *
     * 策略（已与需求方确认）：
     *   1. 本地文件优先 —— 快，且覆盖全部存量文件
     *   2. HTTP 下载兜底 —— 云端文件、以及切换驱动前的老文件都适用
     * 这样不需要「文件在哪个驱动」的映射表，URL 就是唯一事实来源。
     */
    public function binary(): string
    {
        if ($this->cachedBinary !== null) {
            return $this->cachedBinary;
        }

        // 1. 本地磁盘（相对路径时 key = 去掉 /storage/ 前缀）
        $key = self::toKey($this->stored);
        if ($key !== null) {
            $local = public_path() . 'storage/' . $key;
            if (is_file($local)) {
                return $this->cachedBinary = (string) file_get_contents($local);
            }
        }

        // 2. 按 URL 下载
        $url = $this->url();
        if ($url === '') {
            throw new RuntimeException('照片地址为空');
        }
        try {
            $res = HttpClient::get($url, 20);
        } catch (ChannelHttpException $e) {
            throw new RuntimeException('照片下载失败: ' . $e->getMessage());
        }
        if ($res['http_code'] !== 200 || $res['body'] === '') {
            throw new RuntimeException("照片下载失败 http={$res['http_code']}");
        }
        return $this->cachedBinary = $res['body'];
    }

    /** Base64（带 data:image/xxx;base64, 前缀，172 这类上游要求） */
    public function base64(): string
    {
        // 已经是 data: 开头的直接返回（兼容从上游回传的场景）
        if (str_starts_with($this->stored, 'data:image')) {
            return $this->stored;
        }
        return 'data:' . $this->mime . ';base64,' . base64_encode($this->binary());
    }

    public function mime(): string
    {
        return $this->mime;
    }

    public function size(): int
    {
        return strlen($this->binary());
    }

    /** multipart 上传需要的文件名（带正确扩展名，部分上游会校验） */
    public function filename(): string
    {
        $ext = self::extOf($this->mime);
        return substr(hash('sha256', $this->stored), 0, 16) . '.' . $ext;
    }

    /** 原始存储值（排查用） */
    public function stored(): string
    {
        return $this->stored;
    }

    /* ---------------- 内部 ---------------- */

    /** /storage/a/b.jpg → a/b.jpg；已是绝对 URL 返回 null */
    private static function toKey(string $stored): ?string
    {
        if (str_starts_with($stored, '/storage/')) {
            return substr($stored, strlen('/storage/'));
        }
        return null;
    }

    private static function guessMime(string $stored): string
    {
        if (str_starts_with($stored, 'data:image')) {
            if (preg_match('#^data:(image/[a-z]+);#i', $stored, $m)) {
                return strtolower($m[1]) === 'image/jpg' ? 'image/jpeg' : strtolower($m[1]);
            }
            return 'image/jpeg';
        }
        $ext = strtolower(pathinfo(parse_url($stored, PHP_URL_PATH) ?? $stored, PATHINFO_EXTENSION));
        return match ($ext) {
            'png'         => 'image/png',
            'webp'        => 'image/webp',
            'gif'         => 'image/gif',
            'bmp'         => 'image/bmp',
            'jpg', 'jpeg' => 'image/jpeg',
            default       => 'image/jpeg',
        };
    }

    private static function extOf(string $mime): string
    {
        return match (strtolower($mime)) {
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
            'image/bmp'  => 'bmp',
            default      => 'jpg',
        };
    }
}
