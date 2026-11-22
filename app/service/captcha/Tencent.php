<?php
declare(strict_types=1);

namespace app\service\captcha;

/**
 * 腾讯云验证码
 *
 * 前端：加载 TencentCaptcha SDK，用 CaptchaAppId 初始化
 * 后端：DescribeCaptchaResult（TC3-HMAC-SHA256 签名）
 *
 * TC3 签名要点（易错）：
 *   1. 待签串 = HTTPMethod\nCanonicalURI\nCanonicalQueryString\nCanonicalHeaders\nSignedHeaders\nHashedRequestPayload
 *   2. 签名密钥链：HMAC(SecretKey, date) → HMAC(.., service) → HMAC(.., 'tc3_request')
 *   3. Authorization = TC3-HMAC-SHA256 Credential={id}/{date}/{service}/tc3_request, SignedHeaders=..., Signature=...
 *   4. 时间戳用 UTC 日期，必须与 Timestamp 头一致
 */
final class Tencent implements CaptchaInterface
{
    private const ENDPOINT = 'captcha.tencentcloudapi.com';
    private const SERVICE  = 'captcha';
    private const VERSION  = '2019-07-22';
    private const REGION   = 'ap-guangzhou';

    public function __construct(private array $cfg = [])
    {
    }

    public static function code(): string
    {
        return 'tencent';
    }

    public static function label(): string
    {
        return '腾讯云验证码';
    }

    public static function schema(): array
    {
        return [
            [
                'key'      => 'captcha_app_id',
                'label'    => 'CaptchaAppId',
                'type'     => 'text',
                'required' => true,
                'secret'   => false,
                'hint'     => '控制台验证码场景的 AppId，可公开给前端',
            ],
            [
                'key'      => 'app_secret_key',
                'label'    => 'AppSecretKey',
                'type'     => 'password',
                'required' => true,
                'secret'   => true,
                'hint'     => '仅服务端使用，切勿泄露到前端',
            ],
            [
                'key'      => 'secret_id',
                'label'    => '云 API SecretId',
                'type'     => 'text',
                'required' => true,
                'secret'   => false,
                'hint'     => '账号 API 密钥，用于调用 DescribeCaptchaResult',
            ],
            [
                'key'      => 'secret_key',
                'label'    => '云 API SecretKey',
                'type'     => 'password',
                'required' => true,
                'secret'   => true,
                'hint'     => '账号 API 密钥（不是 AppSecretKey）',
            ],
        ];
    }

    public function ready(): bool
    {
        return ($this->cfg['captcha_app_id'] ?? '') !== ''
            && ($this->cfg['app_secret_key'] ?? '') !== ''
            && ($this->cfg['secret_id'] ?? '') !== ''
            && ($this->cfg['secret_key'] ?? '') !== '';
    }

    public function clientConfig(): array
    {
        return [
            'provider'       => self::code(),
            'captcha_app_id' => (string) ($this->cfg['captcha_app_id'] ?? ''),
        ];
    }

    /**
     * payload: { ticket, randstr }
     * 前端回调固定给这两个字段
     */
    public function verify(array $payload, string $ip): bool
    {
        $ticket  = (string) ($payload['ticket'] ?? '');
        $randstr = (string) ($payload['randstr'] ?? '');
        if ($ticket === '' || $randstr === '') {
            return false;
        }

        $action  = 'DescribeCaptchaResult';
        $payloadJson = json_encode([
            'CaptchaType'  => 9,               // 9 = 固定为「验证码」通用类型
            'Ticket'       => $ticket,
            'UserIp'       => $ip !== '' ? $ip : '127.0.0.1',
            'Randstr'      => $randstr,
            'CaptchaAppId' => (int) $this->cfg['captcha_app_id'],
            'AppSecretKey' => (string) $this->cfg['app_secret_key'],
        ], JSON_UNESCAPED_UNICODE);

        [$httpCode, $body] = $this->request($action, (string) $payloadJson);
        if ($httpCode === 0 || $httpCode >= 500) {
            \think\facade\Log::warning('[captcha:tencent] 校验接口异常，容灾放行 http=' . $httpCode);
            return true;
        }

        $json = CaptchaHttp::json($body);
        // CaptchaCode: 1=验证通过，其它为失败
        return (int) ($json['Response']['CaptchaCode'] ?? 0) === 1;
    }

    /** 发 TC3-HMAC-SHA256 签名请求 */
    private function request(string $action, string $payload): array
    {
        // 腾讯云需要 SecretId/SecretKey（与 AppSecretKey 不同）
        $secretId  = (string) ($this->cfg['secret_id'] ?? '');
        $secretKey = (string) ($this->cfg['secret_key'] ?? '');

        $host    = self::ENDPOINT;
        $now     = time();
        $date    = gmdate('Y-m-d', $now);
        $ts      = (string) $now;
        $ct      = 'application/json; charset=utf-8';
        $hashed  = hash('sha256', $payload);

        $canonicalHeaders = "content-type:{$ct}\nhost:{$host}\nx-tc-action:" . strtolower($action) . "\n";
        $signedHeaders    = 'content-type;host;x-tc-action';

        $canonicalRequest = implode("\n", [
            'POST',
            '/',
            '',
            $canonicalHeaders,
            $signedHeaders,
            $hashed,
        ]);

        $credentialScope = "{$date}/" . self::SERVICE . '/tc3_request';
        $stringToSign = implode("\n", [
            'TC3-HMAC-SHA256',
            $ts,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate    = hash_hmac('sha256', $date, 'TC3' . $secretKey, true);
        $kService = hash_hmac('sha256', self::SERVICE, $kDate, true);
        $kSigning = hash_hmac('sha256', 'tc3_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authorization = 'TC3-HMAC-SHA256 '
            . "Credential={$secretId}/{$credentialScope}, "
            . "SignedHeaders={$signedHeaders}, "
            . "Signature={$signature}";

        $ch = curl_init("https://{$host}/");
        if ($ch === false) return [0, ''];
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER     => [
                "Authorization: {$authorization}",
                "Content-Type: {$ct}",
                "Host: {$host}",
                "X-TC-Action: {$action}",
                'X-TC-Timestamp: ' . $ts,
                'X-TC-Version: ' . self::VERSION,
                'X-TC-Region: ' . self::REGION,
            ],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, $body === false ? '' : (string) $body];
    }
}
