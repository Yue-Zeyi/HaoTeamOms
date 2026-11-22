<?php
declare(strict_types=1);

namespace app\service\captcha;

/**
 * 极验行为验证 v4（Geetest）
 *
 * 官方流程：
 *   1. 前端加载 gt4.js，用 captcha_id 初始化，用户完成滑块/点选
 *   2. 前端拿到 { lot_number, captcha_output, pass_token, gen_time }
 *   3. 后端用 captcha_key 对 lot_number 做 HMAC-SHA256 得到 sign_token
 *   4. POST gcaptcha4.geetest.com/validate?captcha_id=xxx
 *      参数：lot_number / captcha_output / pass_token / gen_time / captcha_id / sign_token
 *   5. 返回 { status:'success', result:'success'|'fail', reason }
 *
 * 容灾：官方明确建议「接口异常时放行」，避免第三方故障拖垮登录。
 *       这里只在网络层失败（连不上/5xx）时放行，业务判定 fail 仍然拦截。
 */
final class Geetest implements CaptchaInterface
{
    private const ENDPOINT = 'https://gcaptcha4.geetest.com/validate';

    public function __construct(private array $cfg = [])
    {
    }

    public static function code(): string
    {
        return 'geetest';
    }

    public static function label(): string
    {
        return '极验行为验证 v4';
    }

    public static function schema(): array
    {
        return [
            [
                'key'      => 'captcha_id',
                'label'    => 'CAPTCHA ID',
                'type'     => 'text',
                'required' => true,
                'secret'   => false,
                'hint'     => '极验后台「验证管理」里的公钥，可公开给前端',
            ],
            [
                'key'      => 'captcha_key',
                'label'    => 'CAPTCHA KEY',
                'type'     => 'password',
                'required' => true,
                'secret'   => true,
                'hint'     => '极验后台的私钥，仅服务端使用',
            ],
        ];
    }

    public function ready(): bool
    {
        return ($this->cfg['captcha_id'] ?? '') !== '' && ($this->cfg['captcha_key'] ?? '') !== '';
    }

    public function clientConfig(): array
    {
        // 字段名刻意用 gt_captcha_id：GD 适配器也用 captcha_id 表示图片票据 id，
        // 两者同名字段会让前端无法区分（同一个 CaptchaConfig 结构）
        return [
            'provider'      => self::code(),
            'gt_captcha_id' => (string) ($this->cfg['captcha_id'] ?? ''),
        ];
    }

    public function verify(array $payload, string $ip): bool
    {
        $lotNumber     = (string) ($payload['lot_number'] ?? '');
        $captchaOutput = (string) ($payload['captcha_output'] ?? '');
        $passToken     = (string) ($payload['pass_token'] ?? '');
        $genTime       = (string) ($payload['gen_time'] ?? '');

        if ($lotNumber === '' || $captchaOutput === '' || $passToken === '' || $genTime === '') {
            return false;
        }

        $captchaId = (string) ($this->cfg['captcha_id'] ?? '');
        $captchaKey = (string) ($this->cfg['captcha_key'] ?? '');

        // 签名：以 lot_number 为消息、captcha_key 为密钥做 HMAC-SHA256
        $signToken = hash_hmac('sha256', $lotNumber, $captchaKey);

        $url = self::ENDPOINT . '?captcha_id=' . rawurlencode($captchaId);
        [$httpCode, $body] = CaptchaHttp::postForm($url, [
            'lot_number'     => $lotNumber,
            'captcha_output' => $captchaOutput,
            'pass_token'     => $passToken,
            'gen_time'       => $genTime,
            'captcha_id'     => $captchaId,
            'sign_token'     => $signToken,
        ]);

        // 网络层失败 → 容灾放行（官方建议），但记日志便于排查
        if ($httpCode === 0 || $httpCode >= 500) {
            \think\facade\Log::warning('[captcha:geetest] 校验接口异常，容灾放行 http=' . $httpCode);
            return true;
        }

        $json = CaptchaHttp::json($body);
        return ($json['status'] ?? '') === 'success' && ($json['result'] ?? '') === 'success';
    }
}
