<?php
declare(strict_types=1);

namespace app\service\storage;

use app\service\http\HttpFactory;
use RuntimeException;

/**
 * 腾讯云 COS（手写 TC3-HMAC-SHA256 签名）
 *
 * 与验证码适配器（Tencent.php）同一套签名算法，差异在于：
 *   - service = "cos"
 *   - 请求目标是 {bucket}.cos.{region}.myqcloud.com
 *   - 上传要带 Content-MD5（可选但建议）
 */
final class TencentCos implements StorageInterface
{
    public function __construct(private array $cfg = [])
    {
    }

    public static function code(): string
    {
        return 'tencent';
    }

    public static function label(): string
    {
        return '腾讯云 COS';
    }

    public static function schema(): array
    {
        return [
            ['key' => 'secret_id', 'label' => 'SecretId', 'type' => 'text',
             'required' => true, 'secret' => false, 'hint' => '建议用子账号密钥，仅授权该 Bucket'],
            ['key' => 'secret_key', 'label' => 'SecretKey', 'type' => 'password',
             'required' => true, 'secret' => true, 'hint' => '禁止使用主账号密钥'],
            ['key' => 'bucket', 'label' => 'Bucket', 'type' => 'text',
             'required' => true, 'secret' => false, 'hint' => '格式：名称-APPID，如 ownka-1250000000'],
            ['key' => 'region', 'label' => 'Region', 'type' => 'text',
             'required' => true, 'secret' => false, 'default' => 'ap-guangzhou',
             'hint' => '如 ap-guangzhou / ap-shanghai'],
            ['key' => 'cdn_domain', 'label' => '访问域名 / CDN', 'type' => 'text',
             'required' => false, 'secret' => false, 'hint' => '如 https://cdn.example.com；不填用默认域名'],
            ['key' => 'prefix', 'label' => '路径前缀', 'type' => 'text',
             'required' => false, 'secret' => false, 'default' => 'ownka/'],
        ];
    }

    public function ready(): bool
    {
        return ($this->cfg['secret_id'] ?? '') !== ''
            && ($this->cfg['secret_key'] ?? '') !== ''
            && ($this->cfg['bucket'] ?? '') !== '';
    }

    public function put(string $key, string $binary, string $mime): string
    {
        $this->request('PUT', $this->fullKey($key), $binary, $mime);
        return $this->url($key);
    }

    public function get(string $key): ?string
    {
        try {
            return $this->request('GET', $this->fullKey($key));
        } catch (\Throwable) {
            return null;
        }
    }

    public function delete(string $key): void
    {
        try {
            $this->request('DELETE', $this->fullKey($key));
        } catch (\Throwable) {
            // 忽略
        }
    }

    public function exists(string $key): bool
    {
        try {
            $resp = HttpFactory::client()->head($this->objectUrl($this->fullKey($key)), ['timeout' => 8]);
            return $resp->getStatusCode() === 200;
        } catch (\Throwable) {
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
                ? ['ok' => true, 'msg' => 'COS 连接正常，读写均已验证']
                : ['ok' => false, 'msg' => '上传成功但读取失败，请检查 Bucket 读权限'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
    }

    /* ---------------- 内部 ---------------- */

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
        return $this->objectUrl($path);
    }

    private function endpoint(): string
    {
        return $this->cfg['bucket'] . '.cos.' . $this->cfg['region'] . '.myqcloud.com';
    }

    private function objectUrl(string $fullKey): string
    {
        return 'https://' . $this->endpoint() . '/' . $fullKey;
    }

    private function request(string $method, string $fullKey, string $body = '', string $mime = ''): string
    {
        $host = $this->endpoint();
        $now = time();
        $timestamp = (string) $now;
        $date = gmdate('Y-m-d', $now);

        $payloadHash = hash('sha256', $body);

        // CanonicalURI 对 key 逐段编码
        $canonicalUri = '/' . implode('/', array_map('rawurlencode', explode('/', $fullKey)));

        $canonicalHeaders = "content-type:{$mime}\nhost:{$host}\n";
        if ($mime === '') {
            $canonicalHeaders = "host:{$host}\n";
        }
        $signedHeaders = $mime === '' ? 'host' : 'content-type;host';

        $canonicalRequest = implode("\n", [
            $method,
            $canonicalUri,
            '',
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $scope = "{$date}/cos/tc3_request";
        $stringToSign = implode("\n", [
            'TC3-HMAC-SHA256',
            $timestamp,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $date, 'TC3' . $this->cfg['secret_key'], true);
        $kService = hash_hmac('sha256', 'cos', $kDate, true);
        $kSigning = hash_hmac('sha256', 'tc3_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authorization = 'TC3-HMAC-SHA256 '
            . "Credential={$this->cfg['secret_id']}/{$scope}, "
            . "SignedHeaders={$signedHeaders}, "
            . "Signature={$signature}";

        $headers = [
            'Host'          => $host,
            'Authorization' => $authorization,
            'x-tc-timestamp' => $timestamp,
        ];
        if ($mime !== '') {
            $headers['Content-Type'] = $mime;
        }

        $resp = HttpFactory::client()->request($method, $this->objectUrl($fullKey), [
            'timeout' => 30,
            'headers' => $headers,
            'body'    => $body,
        ]);

        $status = $resp->getStatusCode();
        $text = (string) $resp->getBody();
        if ($status >= 300) {
            throw new RuntimeException("COS {$method} 失败 http={$status} " . mb_substr($text, 0, 300));
        }
        return $text;
    }
}
