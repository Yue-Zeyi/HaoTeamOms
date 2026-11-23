<?php
declare(strict_types=1);

namespace app\service\storage;

use RuntimeException;

/**
 * 本地磁盘存储（默认驱动）
 *
 * 行为与改造前完全一致：文件落到 public/storage/{key}，返回 /storage/{key}。
 * 这样存量数据的相对路径格式不变，切换驱动后老 URL 仍然有效。
 */
final class Local implements StorageInterface
{
    public function __construct(private array $cfg = [])
    {
    }

    public static function code(): string
    {
        return 'local';
    }

    public static function label(): string
    {
        return '本地磁盘（public/storage）';
    }

    public static function schema(): array
    {
        return [];
    }

    public function ready(): bool
    {
        return true;
    }

    public function put(string $key, string $binary, string $mime): string
    {
        $key = ltrim($key, '/');
        $file = public_path() . 'storage/' . $key;
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            throw new RuntimeException('创建存储目录失败: ' . $dir);
        }
        if (file_put_contents($file, $binary) === false) {
            throw new RuntimeException('图片写入失败: ' . $key);
        }
        return '/storage/' . $key;
    }

    public function get(string $key): ?string
    {
        $file = public_path() . 'storage/' . ltrim($key, '/');
        return is_file($file) ? (string) file_get_contents($file) : null;
    }

    public function delete(string $key): void
    {
        $file = public_path() . 'storage/' . ltrim($key, '/');
        if (is_file($file)) {
            @unlink($file);
        }
    }

    public function exists(string $key): bool
    {
        return is_file(public_path() . 'storage/' . ltrim($key, '/'));
    }

    /**
     * 公开访问 URL
     *
     * 本地驱动返回**相对路径**（/storage/{key}），与改造前的行为完全一致，
     * 所以存量数据不需要任何迁移。前端同源加载，上游取图时由调用方拼站点域名。
     */
    public function url(string $key): string
    {
        return '/storage/' . ltrim($key, '/');
    }

    public function test(): array
    {
        $probe = 'storage-probe/' . bin2hex(random_bytes(6)) . '.txt';
        try {
            $this->put($probe, 'ok', 'text/plain');
            $ok = $this->get($probe) === 'ok';
            $this->delete($probe);
            return $ok
                ? ['ok' => true, 'msg' => '本地存储可写']
                : ['ok' => false, 'msg' => '写入后读取失败'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
    }
}
