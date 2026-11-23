<?php
declare(strict_types=1);

namespace app\service\storage;

use app\service\http\HttpFactory;
use RuntimeException;

/**
 * 腾讯云 COS
 *
 * ⚠️ 签名算法踩坑记录（重要）：
 *   COS **对象操作**（PUT/GET/DELETE Object）用的是 **XML 签名**：
 *     q-sign-algorithm=sha1&q-ak=...&q-sign-time=...&q-key-time=...
 *     &q-header-list=...&q-url-param-list=...&q-signature=...
 *   而 TC3-HMAC-SHA256 是**云 API**（如验证码 DescribeCaptchaResult）的签名，
 *   两者完全不同。早期误用 TC3 调 COS 会稳定返回 403 AccessDenied。
 *
 * 签名字符串构造（本实现只做无 query 的对象操作，所以 UrlParamList 为空）：
 *   SignKey       = HMAC-SHA1(SecretKey, KeyTime)
 *   HttpString    = "put\n/{key}\n\n{headers}\n"        ← 方法小写；路径不编码
 *   StringToSign  = "sha1\n{KeyTime}\nSHA1(HttpString)\n"
 *   Signature     = HMAC-SHA1(SignKey, StringToSign)
 *
 * 参与签名的头只需 host（外加内容相关头，带上更安全）：
 *   host / content-type / content-md5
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
             'hint' => '如 ap-guangzhou / ap-shanghai（需与 Bucket 所在地域一致）'],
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
            // 忽略：删除失败不应影响主流程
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
                : ['ok' => false, 'msg' => '上传成功但读取失败，请检查 Bucket 读权限或是否私有读'];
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
        return $cdn !== '' ? $cdn . '/' . $path : $this->objectUrl($path);
    }

    private function endpoint(): string
    {
        return $this->cfg['bucket'] . '.cos.' . $this->cfg['region'] . '.myqcloud.com';
    }

    private function objectUrl(string $fullKey): string
    {
        // 路径里的每段都做 URL 编码，但保留 '/'
        $encoded = implode('/', array_map('rawurlencode', explode('/', $fullKey)));
        return 'https://' . $this->endpoint() . '/' . $encoded;
    }

    /**
     * 发起 COS 对象操作请求（XML 签名）
     *
     * @return string 响应体（HEAD 返回空）
     */
    private function request(string $method, string $fullKey, string $body = '', string $mime = ''): string
    {
        $host = $this->endpoint();
        $now = time();
        // KeyTime 有效期：前后各留余量，本实现用 now-60 ~ now+3600
        $keyTime = ($now - 60) . ';' . ($now + 3600);

        $contentMd5 = $body !== '' ? base64_encode(md5($body, true)) : '';

        // ---- 参与签名的头：host 必带，内容相关的带上更稳 ----
        $signHeaders = ['host' => $host];
        if ($mime !== '') {
            $signHeaders['content-type'] = $mime;
        }
        if ($contentMd5 !== '') {
            $signHeaders['content-md5'] = $contentMd5;
        }
        ksort($signHeaders);
        $headerList = implode(';', array_keys($signHeaders));

        $headerString = '';
        foreach ($signHeaders as $k => $v) {
            // key 先 urlencode 再转小写，value 也 urlencode
            $headerString .= rawurlencode(strtolower($k)) . '=' . rawurlencode((string) $v) . '&';
        }

        /**
         * HttpString：method 小写，URI 用**未 URL 编码的原始路径**。
         *
         * 这点容易写错：请求 URL 里的 key 必须 rawurlencode（见 objectUrl），
         * 但签名用的 HttpString 里必须是原始路径（官方示例就是 /exampleobject(腾讯云)）。
         * 如果这里也编码，签名与请求不匹配 → SignatureDoesNotMatch。
         */
        $httpString = strtolower($method) . "\n"
            . '/' . $fullKey . "\n"
            . "\n"                     // UrlParamList：本实现无 query
            . $headerString . "\n";

        $stringToSign = "sha1\n" . $keyTime . "\n" . sha1($httpString) . "\n";

        $signKey = hash_hmac('sha1', $keyTime, (string) $this->cfg['secret_key']);
        $signature = hash_hmac('sha1', $stringToSign, $signKey);

        $authorization = 'q-sign-algorithm=sha1'
            . '&q-ak=' . (string) $this->cfg['secret_id']
            . '&q-sign-time=' . $keyTime
            . '&q-key-time=' . $keyTime
            . '&q-header-list=' . $headerList
            . '&q-url-param-list='
            . '&q-signature=' . $signature;

        $headers = ['Host' => $host, 'Authorization' => $authorization];
        if ($mime !== '') {
            $headers['Content-Type'] = $mime;
        }
        if ($contentMd5 !== '') {
            $headers['Content-MD5'] = $contentMd5;
        }

        try {
            $resp = HttpFactory::client()->request($method, $this->objectUrl($fullKey), [
                'timeout' => 30,
                'headers' => $headers,
                'body'    => $body,
            ]);
        } catch (\GuzzleHttp\Exception\GuzzleException $e) {
            throw new RuntimeException("COS {$method} 请求失败: " . $e->getMessage());
        }

        $status = $resp->getStatusCode();
        $text = (string) $resp->getBody();
        if ($status >= 300) {
            throw new RuntimeException("COS {$method} 失败 http={$status} " . $this->explainError($text, $status));
        }
        return $text;
    }

    /** 把 COS 的 XML 错误翻成可操作的中文提示 */
    private function explainError(string $xml, int $status): string
    {
        $code = '';
        if (preg_match('#<Code>(.*?)</Code>#i', $xml, $m)) {
            $code = $m[1];
        }
        $hint = match (true) {
            $code === 'AccessDenied' && $status === 403 =>
                'AccessDenied：请检查 1) SecretId/SecretKey 是否属于该 Bucket 的账号 '
                . '2) 子账号是否已授权 cos:PutObject 3) Bucket 与 Region 是否匹配 4) 签名时间是否与本机时钟一致',
            $code === 'SignatureDoesNotMatch' =>
                'SignatureDoesNotMatch：签名不匹配，通常是 SecretKey 错误或同步了错误的地域',
            $code === 'NoSuchBucket' =>
                'NoSuchBucket：Bucket 名称或 Region 填错（Bucket 需含 -APPID 后缀）',
            $code === 'InvalidAccessKeyId' =>
                'InvalidAccessKeyId：SecretId 不存在或已被禁用',
            default => $code !== '' ? "错误码 {$code}" : mb_substr($xml, 0, 200),
        };
        return $hint . ' | 原始响应: ' . mb_substr($xml, 0, 200);
    }
}
