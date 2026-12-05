<?php
declare(strict_types=1);

namespace app\service\captcha;

use think\facade\Cache;

/**
 * PoW 无感验证（本地实现，零第三方依赖）
 *
 * 原理：
 *   1. 后端下发 challenge = { salt, difficulty, exp }
 *   2. 浏览器把 salt 拼上递增 nonce 反复 SHA-256，直到哈希前缀有 difficulty 个 '0'
 *   3. 把 { challenge, nonce } 提交给后端，后端重算一次哈希校验
 *
 * 用户感知：完全无感（后台跑几十毫秒），且无需任何第三方服务。
 *
 * 能挡什么：脚本批量请求（每次都要真算，且一次性）
 * 挡不住什么：有肉鸡/打码平台的定向攻击（算力对攻击者也免费）
 *   → 所以它定位为「默认兜底」，有预算时换极验/阿里云/腾讯云。
 */
final class Pow implements CaptchaInterface
{
    /** 挑战有效期（秒） */
    private const TTL = 120;

    /** 默认难度：4 个前导零 ≈ 平均 6.5 万次哈希，普通手机约 50~150ms */
    private const DEFAULT_DIFFICULTY = 4;

    public static function code(): string
    {
        return 'pow';
    }

    public static function label(): string
    {
        return 'PoW 无感验证（本地，零依赖）';
    }

    public static function schema(): array
    {
        return [
            [
                'key'      => 'difficulty',
                'label'    => '计算难度',
                'type'     => 'number',
                'required' => false,
                'secret'   => false,
                'default'  => self::DEFAULT_DIFFICULTY,
                'hint'     => '前导零个数。3≈毫秒级(弱)，4≈50-150ms(推荐)，5≈1-3秒(仅高风险场景)',
            ],
        ];
    }

    public function __construct(private array $cfg = [])
    {
    }

    public function ready(): bool
    {
        // 无需任何密钥，永远可用
        return true;
    }

    /**
     * 下发题目：salt + difficulty + 签名后的 challenge
     * 前端拿到后开始算，算完随表单回传
     */
    public function clientConfig(): array
    {
        $difficulty = (int) ($this->cfg['difficulty'] ?? self::DEFAULT_DIFFICULTY);
        $difficulty = max(2, min(6, $difficulty)); // 防配置成 8 导致用户算到超时

        $salt = bin2hex(random_bytes(16));
        $exp  = time() + self::TTL;

        // challenge 用 HMAC 签过，前端无法伪造难度或延长有效期
        $challenge = $this->sign($salt, $difficulty, $exp);

        // 记住这次下发的题目（防止同一 challenge 反复提交）
        Cache::store('file')->set('pow:' . $challenge, 1, self::TTL);

        return [
            'provider'   => self::code(),
            'challenge'  => $challenge,
            'salt'       => $salt,
            'difficulty' => $difficulty,
            'expires_in' => self::TTL,
        ];
    }

    /**
     * 校验：重算哈希 + 校验签名/有效期 + 一次性消费
     * payload: { challenge, nonce }
     */
    public function verify(array $payload, string $ip): bool
    {
        $challenge = (string) ($payload['challenge'] ?? '');
        $nonce     = $payload['nonce'] ?? null;

        if ($challenge === '' || !is_numeric($nonce)) {
            return false;
        }
        $nonce = (string) (int) $nonce;

        // 一次性：取出后立即删除，重放无效
        $key = 'pow:' . $challenge;
        if (!Cache::store('file')->get($key)) {
            return false;
        }
        Cache::store('file')->delete($key);

        // 解开签名拿到 salt/difficulty/exp
        $parts = explode('.', $challenge);
        if (count($parts) !== 4) {
            return false;
        }
        [$salt, $difficulty, $exp, $sig] = $parts;

        if (!hash_equals($this->sign($salt, (int) $difficulty, (int) $exp), $challenge)) {
            return false;
        }
        if ((int) $exp < time()) {
            return false;
        }

        // 重算：hash(salt + nonce) 的前 difficulty 位必须是 '0'
        $hash = hash('sha256', $salt . $nonce);
        return str_starts_with($hash, str_repeat('0', max(2, min(6, (int) $difficulty))));
    }

    private function sign(string $salt, int $difficulty, int $exp): string
    {
        $raw  = "{$salt}.{$difficulty}.{$exp}";
        $sig  = substr(hash_hmac('sha256', $raw, self::secret()), 0, 16);
        return "{$raw}.{$sig}";
    }

    /** 签名密钥：由 JWT KEY 派生，避免共用原始密钥 */
    private static function secret(): string
    {
        $key = (string) \think\facade\Env::get('jwt.key', '');
        if ($key === '') {
            throw new \RuntimeException('JWT 密钥未配置，无法生成人机验证');
        }
        return hash_hmac('sha256', 'pow-v1', $key);
    }
}
