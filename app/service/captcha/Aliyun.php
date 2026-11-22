<?php
declare(strict_types=1);

namespace app\service\captcha;

/**
 * 阿里云验证码 2.0（手写 OpenAPI 签名，不引入官方 SDK）
 *
 * 接口：VerifyIntelligentCaptcha（RPC 风格，POST 到 https://{endpoint}/）
 * 必传：CaptchaVerifyParam（前端原样转，禁止修改）+ SceneId
 * 返回：VerifyResult=true 通过
 *
 * RPC 签名算法（阿里云签名 v3 的简化版，RPC 风格）：
 *   1. 公共参数：AccessKeyId / Action / Format / RegionId / SignatureMethod
 *      / SignatureNonce / SignatureVersion / Timestamp / Version
 *   2. 业务参数与公共参数一起按 key 字典序排列
 *   3. 待签串 = 'POST&%2F&' + percentEncode(规范化查询串)
 *   4. Signature = Base64(HMAC-SHA1(AccessKeySecret + '&', 待签串))
 *   5. percentEncode：rawurlencode 后把 + → %20、* → %2A、%7E → ~
 *
 * 注意：CaptchaVerifyParam 是含 { } " 的 JSON 串，签名前必须按上面的规则编码，
 *      直接 rawurlencode 会因 * ~ 处理不一致导致 SignatureDoesNotMatch。
 */
final class Aliyun implements CaptchaInterface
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
        return '阿里云验证码 2.0';
    }

    public static function schema(): array
    {
        return [
            [
                'key'      => 'access_key_id',
                'label'    => 'AccessKey ID',
                'type'     => 'text',
                'required' => true,
                'secret'   => false,
                'hint'     => '建议用 RAM 子账号，授予 AliyunYundunAFSFullAccess',
            ],
            [
                'key'      => 'access_key_secret',
                'label'    => 'AccessKey Secret',
                'type'     => 'password',
                'required' => true,
                'secret'   => true,
                'hint'     => '禁止使用主账号 AccessKey',
            ],
            [
                'key'      => 'scene_id',
                'label'    => '场景 ID（SceneId）',
                'type'     => 'text',
                'required' => true,
                'secret'   => false,
                'hint'     => '验证码控制台创建的场景 ID，用于防前端篡改场景',
            ],
            [
                'key'      => 'prefix',
                'label'    => '前端前缀（prefix）',
                'type'     => 'text',
                'required' => true,
                'secret'   => false,
                'hint'     => '控制台「身份标」前缀，前端初始化用',
            ],
            [
                'key'      => 'endpoint',
                'label'    => '接入地址',
                'type'     => 'text',
                'required' => false,
                'secret'   => false,
                'default'  => 'captcha.cn-shanghai.aliyuncs.com',
                'hint'     => '中国内地默认上海节点；其他地域见官方文档',
            ],
        ];
    }

    public function ready(): bool
    {
        return ($this->cfg['access_key_id'] ?? '') !== ''
            && ($this->cfg['access_key_secret'] ?? '') !== ''
            && ($this->cfg['scene_id'] ?? '') !== '';
    }

    public function clientConfig(): array
    {
        return [
            'provider' => self::code(),
            'prefix'   => (string) ($this->cfg['prefix'] ?? ''),
            'scene_id' => (string) ($this->cfg['scene_id'] ?? ''),
        ];
    }

    /**
     * payload.captcha_verify_param = 前端回调里原样拿到的 CaptchaVerifyParam
     */
    public function verify(array $payload, string $ip): bool
    {
        $param = (string) ($payload['captcha_verify_param'] ?? '');
        if ($param === '') {
            return false;
        }

        $endpoint = (string) ($this->cfg['endpoint'] ?? 'captcha.cn-shanghai.aliyuncs.com');

        $params = [
            // 公共参数
            'AccessKeyId'      => (string) $this->cfg['access_key_id'],
            'Action'           => 'VerifyIntelligentCaptcha',
            'Format'           => 'JSON',
            'RegionId'         => 'cn-shanghai',
            'SignatureMethod'  => 'HMAC-SHA1',
            'SignatureNonce'   => bin2hex(random_bytes(16)),
            'SignatureVersion' => '1.0',
            'Timestamp'        => gmdate('Y-m-d\TH:i:s\Z'),
            'Version'          => '2023-03-05',
            // 业务参数
            'CaptchaVerifyParam' => $param,
            'SceneId'            => (string) $this->cfg['scene_id'],
        ];

        $params['Signature'] = $this->sign($params, (string) $this->cfg['access_key_secret']);

        [$httpCode, $body] = CaptchaHttp::postForm("https://{$endpoint}/", $params);
        if ($httpCode === 0 || $httpCode >= 500) {
            // 与阿里云官方容灾建议一致：仅调用异常放行
            \think\facade\Log::warning('[captcha:aliyun] 校验接口异常，容灾放行 http=' . $httpCode);
            return true;
        }

        $json = CaptchaHttp::json($body);

        // ResultObject.VerifyResult 才是最终结论
        $result = $json['ResultObject']['VerifyResult'] ?? null;
        if ($result === true) {
            return true;
        }

        // T002 = QPS 限流自动放行（官方语义），避免限流把正常用户挡在门外
        $code = (string) ($json['ResultObject']['VerifyCode'] ?? '');
        if ($code === 'T002') {
            \think\facade\Log::notice('[captcha:aliyun] T002 限流自动放行');
            return true;
        }

        return false;
    }

    /** 计算 RPC 签名 */
    private function sign(array $params, string $secret): string
    {
        ksort($params, SORT_STRING);

        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = $this->percentEncode((string) $k) . '=' . $this->percentEncode((string) $v);
        }
        $canonical = implode('&', $pairs);

        $stringToSign = 'POST&' . $this->percentEncode('/') . '&' . $this->percentEncode($canonical);
        return base64_encode(hash_hmac('sha1', $stringToSign, $secret . '&', true));
    }

    /** 阿里云要求的编码：rawurlencode 之后再修正 3 个字符 */
    private function percentEncode(string $s): string
    {
        return str_replace(['+', '*', '%7E'], ['%20', '%2A', '~'], rawurlencode($s));
    }
}
