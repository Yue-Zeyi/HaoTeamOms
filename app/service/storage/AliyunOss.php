<?php
declare(strict_types=1);

namespace app\service\storage;

use app\service\http\HttpFactory;
use RuntimeException;

/**
 * 阿里云 OSS（手写 V4 签名，不引官方 SDK）
 *
 * 签名要点（易错项已逐条标注）：
 *   1. CanonicalRequest =
 *        HTTPMethod\n
 *        CanonicalURI\n            ← 必须对 key 做一次 urlencode（斜杠保留）
 *        CanonicalQueryString\n
 *        CanonicalHeaders\n        ← 小写键名 + ":value\n"，按字典序
 *        SignedHeaders\n
 *        HashedPayload             ← hex(sha256(body))
 *   2. StringToSign =
 *        OSS4-HMAC-SHA256\n
 *        timestamp\n              ← ISO8601 UTC，如 20261123T101010Z
 *        scope\n                  ← {date}/{region}/oss/aliyun_v4_request
 *        hex(sha256(CanonicalRequest))
 *   3. SigningKey 链：
 *        HMAC("aliyun_v4" + AccessKeySecret, date)
 *        → HMAC(.., region)
 *        → HMAC(.., "oss")
 *        → HMAC(.., "aliyun_v4_request")
 *   4. Authorization =
 *        OSS4-HMAC-SHA256 Credential={AK}/{scope},Signature={hex}
 */
final class AliyunOss implements StorageInterface
{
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
             'required' => true, 'secret' => false, 'hint' => '存储空间名称'],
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
             'required' => false, 'secret' => false, 'default' => 'ownka/',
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
        $fullKey = $this->fullKey($key);
        $this->request('PUT', $fullKey, $binary, $mime);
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
            // 删除失败不影响主流程
        }
    }

    public function exists(string $key): bool
    {
        try {
            $resp = HttpFactory::client()->head($this->objectUrl($this->fullKey($key)), [
                'timeout' => 8,
            ]);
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
                ? ['ok' => true, 'msg' => 'OSS 连接正常，读写均已验证']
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

    /** 对外访问 URL：优先 CDN 域名 */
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
        $ep = trim((string) ($this->cfg['endpoint'] ?? ''));
        if ($ep === '') {
            $ep = 'oss-' . ($this->cfg['region'] ?? 'cn-hangzhou') . '.aliyuncs.com';
        }
        return $ep;
    }

    /** Bucket 公网访问地址（虚拟主机风格） */
    /**
     * 实际请求 URL
     *
     * key 必须逐段 rawurlencode（保留 '/'）：OSS 对象名允许中文/空格，
     * 但 HTTP 请求行里必须编码。签名用的 CanonicalURI 也是编码后的值，
     * 两者保持一致才不会 SignatureDoesNotMatch。
     */
    private function objectUrl(string $fullKey): string
    {
        $encoded = implode('/', array_map('rawurlencode', explode('/', $fullKey)));
        return 'https://' . $this->cfg['bucket'] . '.' . $this->endpoint() . '/' . $encoded;
    }

    /**
     * 发起签名请求
     * @return string 响应体
     */
    private function request(string $method, string $fullKey, string $body = '', string $mime = ''): string
    {
        $host = $this->cfg['bucket'] . '.' . $this->endpoint();
        $now = time();
        $date = gmdate('Ymd', $now);
        $timestamp = gmdate('Ymd\THis\Z', $now);
        $region = (string) ($this->cfg['region'] ?? 'cn-hangzhou');

        // CanonicalURI：key 必须编码一次，但保留 '/'
        $canonicalUri = '/' . implode('/', array_map('rawurlencode', explode('/', $fullKey)));

        $payloadHash = hash('sha256', $body);

        $headers = [
            'host'                 => $host,
            'x-oss-content-sha256' => $payloadHash,
            'x-oss-date'           => $timestamp,
        ];
        if ($mime !== '') {
            $headers['content-type'] = $mime;
        }

        // CanonicalHeaders：键名下划线转连字符后小写，按字典序
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= $k . ':' . trim((string) $v) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));

        $canonicalRequest = implode("\n", [
            $method,
            $canonicalUri,
            '',              // CanonicalQueryString（本实现无 query 参数）
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $scope = "{$date}/{$region}/oss/aliyun_v4_request";
        $stringToSign = implode("\n", [
            'OSS4-HMAC-SHA256',
            $timestamp,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $signingKey = $this->signingKey((string) $this->cfg['access_key_secret'], $date, $region);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        // 注意：Authorization 里 Credential 与 Signature 用逗号分隔，且格式固定
        $authorization = "OSS4-HMAC-SHA256 Credential={$this->cfg['access_key_id']}/{$scope},Signature={$signature}";

        $reqHeaders = [
            'Host'                 => $host,
            'x-oss-content-sha256' => $payloadHash,
            'x-oss-date'           => $timestamp,
            'Authorization'        => $authorization,
        ];
        if ($mime !== '') {
            $reqHeaders['Content-Type'] = $mime;
        }

        $resp = HttpFactory::client()->request($method, $this->objectUrl($fullKey), [
            'timeout' => 30,
            'headers' => $reqHeaders,
            'body'    => $body,
        ]);

        $status = $resp->getStatusCode();
        $text = (string) $resp->getBody();
        if ($status >= 300) {
            throw new RuntimeException("OSS {$method} 失败 http={$status} " . mb_substr($text, 0, 300));
        }
        return $text;
    }

    private function signingKey(string $secret, string $date, string $region): string
    {
        $k = hash_hmac('sha256', $date, 'aliyun_v4' . $secret, true);
        $k = hash_hmac('sha256', $region, $k, true);
        $k = hash_hmac('sha256', 'oss', $k, true);
        return hash_hmac('sha256', 'aliyun_v4_request', $k, true);
    }
}
