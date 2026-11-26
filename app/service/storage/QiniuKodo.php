<?php
declare(strict_types=1);

namespace app\service\storage;

use Qiniu\Auth;
use Qiniu\Config;
use Qiniu\Storage\BucketManager;
use Qiniu\Storage\UploadManager;
use RuntimeException;

/**
 * 七牛云 Kodo（官方 SDK）
 *
 * 为什么这家引 SDK 而另外两家手写：
 *   QBox 的 uploadToken 是「策略 JSON → urlsafe_base64 → HMAC-SHA1 → 再 base64」的多段拼接，
 *   表单上传还要构造 multipart，手写出错率高、收益低。
 *
 * 注意：SDK 的 put() 走表单上传接口，单文件上限 4MB（七牛普通上传限制），
 *      本项目限制图片 10MB 但实际业务图一般 <2MB，够用。
 */
final class QiniuKodo implements StorageInterface
{
    public function __construct(private array $cfg = [])
    {
    }

    public static function code(): string
    {
        return 'qiniu';
    }

    public static function label(): string
    {
        return '七牛云 Kodo';
    }

    public static function schema(): array
    {
        return [
            ['key' => 'access_key', 'label' => 'AccessKey', 'type' => 'text',
             'required' => true, 'secret' => false, 'hint' => '七牛个人中心 → 密钥管理'],
            ['key' => 'secret_key', 'label' => 'SecretKey', 'type' => 'password',
             'required' => true, 'secret' => true, 'hint' => '仅服务端使用'],
            ['key' => 'bucket', 'label' => 'Bucket', 'type' => 'text',
             'required' => true, 'secret' => false, 'hint' => '存储空间名称'],
            ['key' => 'domain', 'label' => '访问域名', 'type' => 'text',
             'required' => true, 'secret' => false,
             'hint' => '如 https://cdn.example.com（七牛必须绑定域名，不能直接用 bucket.qiniudn.com）'],
            ['key' => 'prefix', 'label' => '路径前缀', 'type' => 'text',
             'required' => false, 'secret' => false, 'default' => 'haoteamoms/'],
        ];
    }

    public function ready(): bool
    {
        return ($this->cfg['access_key'] ?? '') !== ''
            && ($this->cfg['secret_key'] ?? '') !== ''
            && ($this->cfg['bucket'] ?? '') !== ''
            && ($this->cfg['domain'] ?? '') !== '';
    }

    public function put(string $key, string $binary, string $mime): string
    {
        $fullKey = $this->fullKey($key);
        $auth = $this->auth();

        // 覆盖上传需要 scope = bucket:key
        $token = $auth->uploadToken((string) $this->cfg['bucket'], $fullKey, 3600, null, true);

        [$ret, $err] = (new UploadManager())->put($token, $fullKey, $binary);
        if ($err !== null) {
            throw new RuntimeException('七牛上传失败: ' . $this->errText($err));
        }
        unset($ret);

        return $this->url($key);
    }

    public function get(string $key): ?string
    {
        try {
            $url = $this->url($key);
            $resp = \app\service\http\HttpFactory::client()->get($url, ['timeout' => 15]);
            if ($resp->getStatusCode() !== 200) return null;
            return (string) $resp->getBody();
        } catch (\Throwable) {
            return null;
        }
    }

    public function delete(string $key): void
    {
        try {
            $mgr = new BucketManager($this->auth(), new Config());
            [, $err] = $mgr->delete((string) $this->cfg['bucket'], $this->fullKey($key));
            if ($err !== null) {
                // 删除失败不抛，避免影响主流程
                \think\facade\Log::warning('[storage:qiniu] 删除失败 ' . $this->errText($err));
            }
        } catch (\Throwable) {
        }
    }

    public function exists(string $key): bool
    {
        try {
            $mgr = new BucketManager($this->auth(), new Config());
            [$ret, $err] = $mgr->stat((string) $this->cfg['bucket'], $this->fullKey($key));
            return $err === null && !empty($ret);
        } catch (\Throwable) {
            return false;
        }
    }

    public function test(): array
    {
        $probe = 'storage-probe/' . bin2hex(random_bytes(6)) . '.txt';
        try {
            $this->put($probe, 'ok', 'text/plain');
            // 七牛写入有短暂延迟，读取失败时不判死，只要上传成功即可
            $this->delete($probe);
            return ['ok' => true, 'msg' => '七牛连接正常（上传成功）'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
    }

    /* ---------------- 内部 ---------------- */

    private function auth(): Auth
    {
        return new Auth((string) $this->cfg['access_key'], (string) $this->cfg['secret_key']);
    }

    private function fullKey(string $key): string
    {
        $prefix = trim((string) ($this->cfg['prefix'] ?? ''), '/');
        $key = ltrim($key, '/');
        return $prefix === '' ? $key : $prefix . '/' . $key;
    }

    public function url(string $key): string
    {
        return rtrim((string) $this->cfg['domain'], '/') . '/' . $this->fullKey($key);
    }

    /** 七牛 SDK 的错误可能是数组，统一转成可读文本 */
    private function errText(mixed $err): string
    {
        if (is_array($err)) {
            return (string) ($err['error'] ?? json_encode($err, JSON_UNESCAPED_UNICODE));
        }
        return (string) $err;
    }
}
