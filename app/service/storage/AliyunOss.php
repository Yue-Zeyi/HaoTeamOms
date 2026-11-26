<?php
declare(strict_types=1);

namespace app\service\storage;

use OSS\Core\OssException;
use OSS\OssClient;
use RuntimeException;

/**
 * 阿里云 OSS（官方 SDK：aliyuncs/oss-sdk-php）
 *
 * 为什么改用官方 SDK：
 *   V4 签名的 CanonicalRequest 构造细节很多（URI 编码、header 规范化、
 *   签名密钥派生链），手写实现容易在边界情况出错且难以自证正确。
 *   SDK 由官方维护，签名与请求构造都经过验证，稳定性远高于手写。
 */
final class AliyunOss implements StorageInterface
{
    private ?OssClient $client = null;

    public function __construct(private array $cfg = [])
    {
    }

    public static function code(): string
    {
        return 'aliyun';
    }

    public static function label(): string
    {
        return '阿里云 OSS';
    }

    public static function schema(): array
    {
        return [
            ['key' => 'access_key_id', 'label' => 'AccessKey ID', 'type' => 'text',
             'required' => true, 'secret' => false,
             'hint' => '建议使用 RAM 子账号，仅授权该 Bucket 的读写'],
            ['key' => 'access_key_secret', 'label' => 'AccessKey Secret', 'type' => 'password',
             'required' => true, 'secret' => true, 'hint' => '禁止使用主账号 AccessKey'],
            ['key' => 'bucket', 'label' => 'Bucket', 'type' => 'text',
             'required' => true, 'secret' => false, 'hint' => '存储空间名称（不含 .oss-xxx.aliyuncs.com）'],
            ['key' => 'region', 'label' => 'Region', 'type' => 'text',
             'required' => true, 'secret' => false, 'default' => 'cn-hangzhou',
             'hint' => '如 cn-hangzhou / cn-shanghai'],
            ['key' => 'endpoint', 'label' => 'Endpoint', 'type' => 'text',
             'required' => false, 'secret' => false, 'default' => 'oss-cn-hangzhou.aliyuncs.com',
             'hint' => '不填则用 oss-{region}.aliyuncs.com'],
            ['key' => 'cdn_domain', 'label' => '访问域名 / CDN', 'type' => 'text',
             'required' => false, 'secret' => false,
             'hint' => '如 https://cdn.example.com；不填则用 Bucket 公网域名'],
            ['key' => 'prefix', 'label' => '路径前缀', 'type' => 'text',
             'required' => false, 'secret' => false, 'default' => 'haoteamoms/',
             'hint' => '所有文件会存放在该前缀下，便于与其他业务隔离'],
        ];
    }

    public function ready(): bool
    {
        return ($this->cfg['access_key_id'] ?? '') !== ''
            && ($this->cfg['access_key_secret'] ?? '') !== ''
            && ($this->cfg['bucket'] ?? '') !== '';
    }

    public function put(string $key, string $binary, string $mime): string
    {
        try {
            $this->client()->putObject(
                (string) $this->cfg['bucket'],
                $this->fullKey($key),
                $binary,
                [OssClient::OSS_HEADERS => ['Content-Type' => $mime]]
            );
        } catch (OssException $e) {
            throw new RuntimeException('OSS 上传失败: ' . $this->explain($e));
        }
        return $this->url($key);
    }

    public function get(string $key): ?string
    {
        try {
            return (string) $this->client()->getObject((string) $this->cfg['bucket'], $this->fullKey($key));
        } catch (OssException) {
            return null;
        }
    }

    public function delete(string $key): void
    {
        try {
            $this->client()->deleteObject((string) $this->cfg['bucket'], $this->fullKey($key));
        } catch (OssException) {
            // 删除失败不影响主流程
        }
    }

    public function exists(string $key): bool
    {
        try {
            return (bool) $this->client()->doesObjectExist((string) $this->cfg['bucket'], $this->fullKey($key));
        } catch (OssException) {
            return false;
        }
    }

    public function test(): array
    {
        $probe = 'storage-probe/' . bin2hex(random_bytes(6)) . '.txt';
        try {
            $this->put($probe, 'ok', 'text/plain');
            $ok = $this->get($probe) === 'ok';
            $this->delete($probe);
            return $ok
                ? ['ok' => true, 'msg' => 'OSS 连接正常，读写均通过']
                : ['ok' => false, 'msg' => '上传成功但读取失败，请检查 Bucket 读权限（需公共读）'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
    }

    /* ---------------- 内部 ---------------- */

    private function client(): OssClient
    {
        if ($this->client !== null) {
            return $this->client;
        }
        try {
            return $this->client = new OssClient(
                (string) ($this->cfg['access_key_id'] ?? ''),
                (string) ($this->cfg['access_key_secret'] ?? ''),
                $this->endpoint()
            );
        } catch (OssException $e) {
            throw new RuntimeException('OSS 客户端初始化失败: ' . $e->getMessage());
        }
    }

    private function endpoint(): string
    {
        $ep = trim((string) ($this->cfg['endpoint'] ?? ''));
        if ($ep === '') {
            $ep = 'oss-' . ($this->cfg['region'] ?? 'cn-hangzhou') . '.aliyuncs.com';
        }
        // SDK 要求 endpoint 不带协议头
        return preg_replace('#^https?://#i', '', $ep) ?? $ep;
    }

    private function fullKey(string $key): string
    {
        $prefix = trim((string) ($this->cfg['prefix'] ?? ''), '/');
        $key = ltrim($key, '/');
        return $prefix === '' ? $key : $prefix . '/' . $key;
    }

    public function url(string $key): string
    {
        $cdn = rtrim((string) ($this->cfg['cdn_domain'] ?? ''), '/');
        $path = $this->fullKey($key);
        if ($cdn !== '') {
            return $cdn . '/' . $path;
        }
        return 'https://' . $this->cfg['bucket'] . '.' . $this->endpoint() . '/' . $this->encodePath($path);
    }

    /** 路径逐段编码（保留 '/'），用于拼公网 URL */
    private function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** 把 OSS 的异常信息翻成可操作的中文提示 */
    private function explain(OssException $e): string
    {
        $msg = $e->getMessage();
        $code = (string) $e->getErrorCode();
        $hint = match ($code) {
            'AccessDenied' => '请检查：1) AccessKey 是否属于该账号 2) RAM 子账号是否授权 oss:PutObject '
                . '3) Bucket 与 Endpoint 是否匹配 4) Bucket 是否开启了公共读',
            'InvalidAccessKeyId' => 'AccessKey ID 不存在或已禁用',
            'SignatureDoesNotMatch' => 'AccessKey Secret 错误',
            'NoSuchBucket' => 'Bucket 不存在，或 Endpoint 的 region 与 Bucket 不一致',
            default => $code !== '' ? "错误码 {$code}" : '',
        };
        return $hint !== '' ? "{$hint} | {$msg}" : $msg;
    }
}
