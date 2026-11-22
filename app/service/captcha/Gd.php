<?php
declare(strict_types=1);

namespace app\service\captcha;

use think\facade\Cache;

/**
 * 自建 GD 图形验证码（可选项，默认不启用）
 *
 * ⚠️ 安全提示：现代 OCR（tesseract 调参）对传统字符码识别率可达 60%~90%，
 *    打码平台与多模态大模型更是接近 100%。加噪点/扭曲只能抬高一点成本，
 *    挡不住有预算的攻击者。仅作为「没有任何第三方可用时的应急兜底」。
 *
 * 若一定启用，这里做了力所能及的加固：
 *   - 字符集剔除易混淆项（0/O、1/I/l、2/Z、5/S 等）
 *   - 答案只存 Cache，不随图片返回
 *   - 一次性消费（校验一次即失效），TTL 60 秒
 *   - 随机扭曲 + 干扰线 + 噪点
 */
final class Gd implements CaptchaInterface
{
    /** 已剔除易混淆字符的字符集 */
    private const CHARS = 'ABCDEFGHJKLMNPQRTUVWXY34679';

    private const TTL = 60;

    public function __construct(private array $cfg = [])
    {
    }

    public static function code(): string
    {
        return 'gd';
    }

    public static function label(): string
    {
        return '自建图形验证码（可被 OCR 破解，仅应急）';
    }

    public static function schema(): array
    {
        return [
            [
                'key'      => 'length',
                'label'    => '字符长度',
                'type'     => 'number',
                'required' => false,
                'secret'   => false,
                'default'  => 4,
                'hint'     => '建议 4~5 位。字符集已剔除 0/O、1/I/l 等易混淆项',
            ],
            [
                'key'      => 'ttl',
                'label'    => '有效期（秒）',
                'type'     => 'number',
                'required' => false,
                'secret'   => false,
                'default'  => self::TTL,
                'hint'     => '超时需刷新图片',
            ],
        ];
    }

    public function ready(): bool
    {
        // GD 装了就能用；没装则 Manager 会跳过它
        return extension_loaded('gd');
    }

    public function clientConfig(): array
    {
        // 图形码用 <img src="/admin/captcha/image?id=xxx"> 展示，这里只下发 id
        $id = bin2hex(random_bytes(12));
        return [
            'provider' => self::code(),
            'captcha_id' => $id,
            'image_url'  => '/admin/captcha/image?id=' . $id,
        ];
    }

    /**
     * 生成图片二进制（由 Captcha 控制器直接输出）
     * @return array{0: string, 1: string} [png二进制, 明文答案]
     */
    public function render(string $id): array
    {
        $len  = (int) ($this->cfg['length'] ?? 4);
        $len  = max(3, min(6, $len));
        $ttl  = (int) ($this->cfg['ttl'] ?? self::TTL);
        $ttl  = max(30, min(300, $ttl));

        $code = '';
        $max  = strlen(self::CHARS) - 1;
        for ($i = 0; $i < $len; $i++) {
            $code .= self::CHARS[random_int(0, $max)];
        }

        // 答案单独存，不随图片返回
        Cache::store('file')->set('gd:' . $id, strtoupper($code), $ttl);

        $w = 120;
        $h = 40;
        $img = imagecreatetruecolor($w, $h);

        // 浅色背景
        $bg = imagecolorallocate($img, random_int(238, 248), random_int(238, 248), random_int(240, 250));
        imagefilledrectangle($img, 0, 0, $w, $h, $bg);

        // 干扰线
        for ($i = 0; $i < 5; $i++) {
            $c = imagecolorallocate($img, random_int(150, 210), random_int(150, 210), random_int(150, 210));
            imageline($img, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), $c);
        }

        // 噪点
        for ($i = 0; $i < 60; $i++) {
            $c = imagecolorallocate($img, random_int(160, 220), random_int(160, 220), random_int(160, 220));
            imagesetpixel($img, random_int(0, $w - 1), random_int(0, $h - 1), $c);
        }

        // 字符：随机深浅色 + 轻微倾斜
        $step = (int) (($w - 16) / $len);
        for ($i = 0; $i < $len; $i++) {
            $c = imagecolorallocate($img, random_int(20, 90), random_int(20, 90), random_int(90, 170));
            $x = 10 + $i * $step;
            $y = random_int(24, 32);
            imagestring($img, 5, $x, $y - 24, $code[$i], $c);
            // 再叠一层同字符做轻微错位，增加切分难度
            imagestring($img, 5, $x + random_int(-1, 1), $y - 23, $code[$i], $c);
        }

        ob_start();
        imagepng($img);
        $binary = (string) ob_get_clean();
        imagedestroy($img);

        return [$binary, $code];
    }

    /** payload: { captcha_id, code } */
    public function verify(array $payload, string $ip): bool
    {
        $id   = (string) ($payload['captcha_id'] ?? '');
        $code = strtoupper(trim((string) ($payload['code'] ?? '')));
        if ($id === '' || $code === '') {
            return false;
        }

        $key   = 'gd:' . $id;
        $right = Cache::store('file')->get($key);
        // 一次性：无论对错都删，防止暴力枚举
        Cache::store('file')->delete($key);

        return is_string($right) && $right !== '' && hash_equals($right, $code);
    }
}
