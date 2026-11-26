<?php
declare(strict_types=1);

namespace app\service\storage;

use app\service\http\HttpFactory;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Qcloud\Cos\Signature;
use RuntimeException;

/**
 * 腾讯云 COS（混合方案：签名用官方 SDK，传输用项目 Guzzle）
 *
 * 为什么不直接用 SDK 的 Client：
 *   SDK 内部固定 `new HttpClient([...])`，不暴露 verify 选项；在系统 CA 不完整的
 *   环境（如 macOS 自带 PHP）会报 cURL error 60，且无法通过反射替换（父类持有旧引用）。
 *
 * 为什么不全部手写：
 *   COS 的对象操作用 XML 签名（q-sign-algorithm=sha1），与云 API 的 TC3 是两套体系。
 *   手写极易漏签头——实测漏签 content-length 就会稳定 SignatureDoesNotMatch，
 *   因为 Guzzle 会自动发这个头。
 *
 * 混合方案：
 *   1. 用官方 `Qcloud\Cos\Signature` 对 PSR-7 Request 签名（算法绝对正确）
 *   2. 用项目自己的 `HttpFactory::client()` 发请求（统一 CA、连接复用、超时可控）
 */
final class TencentCos implements StorageInterface
{
    private ?Signature $signer = null;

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
             'required' => true, 'secret' => false, 'hint' => '格式：名称-APPID，如 haoteamoms-1250000000'],
            ['key' => 'region', 'label' => 'Region', 'type' => 'text',
             'required' => true, 'secret' => false, 'default' => 'ap-guangzhou',
             'hint' => '如 ap-guangzhou / ap-shanghai（需与 Bucket 所在地域一致）'],
            ['key' => 'cdn_domain', 'label' => '访问域名 / CDN', 'type' => 'text',
             'required' => false, 'secret' => false, 'hint' => '如 https://cdn.example.com；不填用默认域名'],
            ['key' => 'prefix', 'label' => '路径前缀', 'type' => 'text',
             'required' => false, 'secret' => false, 'default' => 'haoteamoms/'],
        ];
    }

    public function ready(): bool
    {
        return ($this->cfg['secret_id'] ?? '') !== ''
            && ($this->cfg['secret_key'] ?? '') !== ''
            && ($this->cfg['bucket'] ?? '') !== ''
            && ($this->cfg['region'] ?? '') !== '';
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
            // 删除失败不影响主流程
        }
    }

    public function exists(string $key): bool
    {
        try {
            $this->request('HEAD', $this->fullKey($key));
            return true;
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
                ? ['ok' => true, 'msg' => 'COS 连接正常，读写均通过']
                : ['ok' => false, 'msg' => '上传成功但读取失败：Bucket 可能为私有读，请改为公共读'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
    }

    /* ---------------- 内部 ---------------- */

    /**
     * 发起 COS 对象操作
     *
     * 关键：交给 SDK 的 PSR-7 Request 必须与真实发出的请求**逐头一致**
     * （Host / Content-Type / Content-Length / Content-MD5），
     * 否则 SDK 签的是 A 请求、实际发的是 B 请求 → SignatureDoesNotMatch。
     */
    private function request(string $method, string $fullKey, string $body = '', string $mime = ''): string
    {
        $host = $this->host();
        // GET/DELETE/HEAD 无 body，不参与签名
        $hasBody = in_array($method, ['PUT', 'POST'], true);

        $headers = ['Host' => $host];
        if ($hasBody) {
            $headers['Content-Type']   = $mime !== '' ? $mime : 'application/octet-stream';
            $headers['Content-Length'] = (string) strlen($body);
            if ($body !== '') {
                $headers['Content-MD5'] = base64_encode(md5($body, true));
            }
        }

        $uri = 'https://' . $host . '/' . $this->encodePath($fullKey);

        // 用官方 SDK 签名（PSR-7 Request 与真实请求同构）
        $psr = new PsrRequest($method, $uri, $headers, $hasBody ? $body : null);
        $signed = $this->signer()->signRequest($psr);
        $headers['Authorization'] = $signed->getHeaderLine('Authorization');

        try {
            $resp = HttpFactory::client()->request($method, $uri, [
                'timeout' => 30,
                'headers' => $headers,
                'body'    => $hasBody ? $body : null,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException("COS {$method} 请求失败: " . $e->getMessage());
        }

        $status = $resp->getStatusCode();
        $text = (string) $resp->getBody();
        if ($status >= 300) {
            throw new RuntimeException("COS {$method} 失败 http={$status} " . $this->explain($text));
        }
        return $text;
    }

    private function signer(): Signature
    {
        return $this->signer ??= new Signature(
            (string) ($this->cfg['secret_id'] ?? ''),
            (string) ($this->cfg['secret_key'] ?? ''),
            [
                'region'   => (string) ($this->cfg['region'] ?? ''),
                // SDK 内部会 date_default_timezone_set，必须给合法时区
                'timezone' => 'Asia/Shanghai',
                // host 参与签名（COS 要求）
                'signHost' => true,
            ]
        );
    }

    private function host(): string
    {
        return $this->cfg['bucket'] . '.cos.' . $this->cfg['region'] . '.myqcloud.com';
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
        return 'https://' . $this->host() . '/' . $this->encodePath($path);
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** 把 COS 的 XML 错误翻成可操作的中文提示 */
    private function explain(string $xml): string
    {
        $code = '';
        if (preg_match('#<Code>(.*?)</Code>#i', $xml, $m)) {
            $code = $m[1];
        }
        $hint = match ($code) {
            'AccessDenied' => '请检查：1) SecretId/SecretKey 是否属于该 Bucket 账号 '
                . '2) 子账号是否授权 cos:PutObject 3) Bucket 与 Region 是否匹配',
            'SignatureDoesNotMatch' => 'SecretKey 错误',
            'InvalidAccessKeyId' => 'SecretId 不存在或已禁用',
            'NoSuchBucket' => 'Bucket 不存在，或 Region 与 Bucket 所在地域不一致',
            'RequestTimeTooSkewed' => '服务器时钟偏差过大，请校准系统时间',
            default => $code !== '' ? "错误码 {$code}" : '',
        };
        return ($hint !== '' ? $hint . ' | ' : '') . mb_substr($xml, 0, 200);
    }
}
