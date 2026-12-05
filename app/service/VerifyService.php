<?php
declare(strict_types=1);

namespace app\service;

use app\service\apizes\ApiZesClient;
use RuntimeException;
use think\facade\Db;

/**
 * 下单前置验证：短信验证码 / 三要素核验
 *
 * 产品 verify_mode:
 *   0 无需验证 | 1 短信验证码 | 2 三要素核验 | 3 两者都要
 *
 * 流程：
 *   1) C 端调 sendSms    → 生成 code，落 verify_records(type=1)，调 ApiZes 发短信
 *   2) C 端调 checkThree → 调 ApiZes 核验，通过则落 verify_records(type=2, result=1)，返回 verify_token
 *   3) 提交订单          → 校验 code / verify_token 有效并标记 used_at
 *
 * token 用 HMAC 签发，无需额外存储：base64(phone|expire|hmac)
 */
class VerifyService
{
    public const MODE_NONE  = 0;
    public const MODE_SMS   = 1;
    public const MODE_THREE = 2;
    public const MODE_BOTH  = 3;

    private const TYPE_SMS   = 1;
    private const TYPE_THREE = 2;

    public const MODE_LABELS = [
        0 => '无需验证',
        1 => '短信验证码',
        2 => '三要素核验',
        3 => '短信+三要素',
    ];

    /** 短信验证码 TTL（秒） */
    public static function smsTtl(): int
    {
        $sec = (int) (SettingService::get('sms_config', [])['expire_seconds'] ?? 300);
        return $sec > 0 ? $sec : 300;
    }

    public static function codeLength(): int
    {
        $len = (int) (SettingService::get('sms_config', [])['code_length'] ?? 6);
        return $len >= 4 && $len <= 8 ? $len : 6;
    }

    /**
     * 冷却时长：第 1 次 60s，第 2 次 120s，第 3 次起 300s
     * 目的：同号被反复请求时逐步拉长间隔，压慢「慢速刷」的节奏
     */
    public static function cooldownFor(int $sentCount): int
    {
        if ($sentCount <= 1) return 60;
        if ($sentCount === 2) return 120;
        return 300;
    }

    public static function dailyLimit(): int
    {
        $n = (int) (SettingService::get('sms_config', [])['daily_limit'] ?? 5);
        return $n > 0 ? $n : 5;
    }

    /**
     * 发送短信验证码
     * @return array{ok:bool, ttl:int, msg:string}
     */
    public static function sendSms(string $mobile, string $ip): array
    {
        if (!preg_match('/^1[3-9]\d{9}$/', $mobile)) {
            throw new RuntimeException('手机号格式不正确');
        }

        // 每日上限
        $today = date('Y-m-d 00:00:00');
        $sent = Db::name('verify_records')
            ->where('type', self::TYPE_SMS)
            ->where('mobile', $mobile)
            ->where('created_at', '>=', $today)
            ->count();
        if ($sent >= self::dailyLimit()) {
            throw new RuntimeException('该手机号今日验证码次数已达上限');
        }

        // 冷却：首次 60 秒，同号当日第 N 次后递增（60/120/300），防慢速刷
        $last = Db::name('verify_records')
            ->where('type', self::TYPE_SMS)
            ->where('mobile', $mobile)
            ->order('id', 'desc')
            ->value('created_at');
        $cool = self::cooldownFor($sent);
        if ($last && strtotime((string) $last) > time() - $cool) {
            $wait = $cool - (time() - strtotime((string) $last));
            throw new RuntimeException("发送过于频繁，请 {$wait} 秒后再试");
        }

        // 同 IP 每日上限（防换手机号绕过）
        $ipDaily = (int) (SettingService::get('sms_config', [])['ip_daily_limit'] ?? 20);
        $ipSent = Db::name('verify_records')
            ->where('type', self::TYPE_SMS)
            ->where('ip', $ip)
            ->where('created_at', '>=', $today)
            ->count();
        if ($ipDaily > 0 && $ipSent >= $ipDaily) {
            throw new RuntimeException('当前网络今日验证码次数已达上限');
        }

        // 全局熔断：当日总量超限停止发送（防被打爆短信费）
        $totalLimit = (int) (SettingService::get('sms_config', [])['daily_total_limit'] ?? 500);
        if ($totalLimit > 0) {
            $todayTotal = (int) Db::name('verify_records')
                ->where('type', self::TYPE_SMS)
                ->where('created_at', '>=', $today)
                ->count();
            if ($todayTotal >= $totalLimit) {
                \think\facade\Log::error('[sms] 全局日发送量已达上限 ' . $totalLimit . '，已停止发送');
                throw new RuntimeException('系统今日短信发送量已达上限，请明日再试');
            }
        }

        $len  = self::codeLength();
        $code = str_pad((string) random_int(0, (int) str_repeat('9', $len)), $len, '0', STR_PAD_LEFT);
        $ttl  = self::smsTtl();

        $bizId = '';
        try {
            $client = SettingService::apiZes('verify', 0, 'h5');
            $res    = $client->sendSms($mobile, $code);
            $bizId  = $res['bizId'];
            if (!$res['ok']) {
                throw new RuntimeException('短信发送失败：' . json_encode($res['raw'], JSON_UNESCAPED_UNICODE));
            }
        } catch (RuntimeException $e) {
            // 记录失败，便于后台排查
            Db::name('verify_records')->insert([
                'type' => self::TYPE_SMS, 'mobile' => $mobile, 'target' => '', 'code' => $code,
                'result' => 0, 'cost' => ApiZesClient::pointsOf('send_sms'), 'biz_id' => '', 'ip' => $ip,
                'raw' => json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE),
                'expire_at' => date('Y-m-d H:i:s', time() + $ttl),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            throw $e;
        }

        Db::name('verify_records')->insert([
            'type' => self::TYPE_SMS, 'mobile' => $mobile, 'target' => '', 'code' => $code,
            'result' => 1, 'cost' => ApiZesClient::pointsOf('send_sms'), 'biz_id' => $bizId, 'ip' => $ip,
            'raw' => json_encode(['ok' => true], JSON_UNESCAPED_UNICODE),
            'expire_at' => date('Y-m-d H:i:s', time() + $ttl),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return ['ok' => true, 'ttl' => $ttl, 'msg' => '验证码已发送'];
    }

    /**
     * 校验短信验证码（不消费，提交订单时统一消费）
     */
    public static function checkSms(string $mobile, string $code): bool
    {
        if ($code === '') {
            return false;
        }
        $row = Db::name('verify_records')
            ->where('type', self::TYPE_SMS)
            ->where('mobile', $mobile)
            ->whereNull('used_at')
            ->where('expire_at', '>', date('Y-m-d H:i:s'))
            ->order('id', 'desc')
            ->find();
        return $row !== null && hash_equals((string) $row['code'], $code);
    }

    /** 消费验证码（下单成功后调用） */
    public static function consumeSms(string $mobile): void
    {
        Db::name('verify_records')
            ->where('type', self::TYPE_SMS)
            ->where('mobile', $mobile)
            ->whereNull('used_at')
            ->update(['used_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * 只消费匹配的那条验证码
     *
     * 查单验证和下单验证共用 type=1 记录；如果查单也调用 consumeSms()，
     * 会把用户刚申请的下单验证码一起作废。这里按手机号 + code 精确定位。
     */
    public static function consumeSmsCode(string $mobile, string $code): void
    {
        $id = Db::name('verify_records')
            ->where('type', self::TYPE_SMS)
            ->where('mobile', $mobile)
            ->where('code', $code)
            ->whereNull('used_at')
            ->order('id', 'desc')
            ->value('id');
        if ($id) {
            Db::name('verify_records')->where('id', (int) $id)->update(['used_at' => date('Y-m-d H:i:s')]);
        }
    }

    /**
     * 三要素核验
     * @return array{passed:bool, token:string, msg:string}
     */
    public static function checkThree(string $realName, string $idCard, string $mobile, string $ip, int $productId = 0): array
    {
        if ($realName === '' || $idCard === '' || $mobile === '') {
            throw new RuntimeException('姓名 / 身份证 / 手机号 不能为空');
        }
        // 没有密钥时不要调用付费接口：否则扣了积分却无法签发有效凭证
        self::tokenKey();

        $client = SettingService::apiZes('verify', 0, 'h5');
        $res    = $client->realThree($realName, $idCard, $mobile);
        $passed = $res['passed'];

        Db::name('verify_records')->insert([
            'type' => self::TYPE_THREE, 'mobile' => $mobile,
            'target' => $realName . '|' . substr_replace($idCard, str_repeat('*', 12), 3, 12),
            'code' => null, 'result' => $passed ? 1 : 0, 'cost' => ApiZesClient::pointsOf('real_three'), 'biz_id' => '',
            'ip' => $ip,
            'raw' => json_encode($res['raw'], JSON_UNESCAPED_UNICODE),
            'expire_at' => date('Y-m-d H:i:s', time() + 1800),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        if (!$passed) {
            return ['passed' => false, 'token' => '', 'msg' => '三要素核验未通过，请核对姓名、身份证与手机号'];
        }
        return ['passed' => true, 'token' => self::signToken($mobile, $idCard, $productId), 'msg' => '核验通过'];
    }

    /** 三要素凭证绑定手机号、完整身份证哈希、产品 ID，30 分钟有效 */
    public static function signToken(string $mobile, string $idCard, int $productId = 0): string
    {
        $exp = time() + 1800;
        $idHash = hash_hmac('sha256', strtoupper($idCard), self::tokenKey());
        $body = $mobile . '|' . $idHash . '|' . $productId . '|' . $exp;
        $sig  = hash_hmac('sha256', $body, self::tokenKey());
        return base64_encode($body . '|' . $sig);
    }

    /** 校验三要素凭证 */
    public static function verifyToken(string $token, string $mobile, string $idCard, int $productId = 0): bool
    {
        $raw = base64_decode($token, true);
        if ($raw === false) {
            return false;
        }
        $parts = explode('|', $raw);
        if (count($parts) !== 5) {
            return false;
        }
        [$tMobile, $idHash, $tProductId, $exp, $sig] = $parts;
        if ((int) $exp < time()) {
            return false;
        }
        $expect = hash_hmac('sha256', $tMobile . '|' . $idHash . '|' . $tProductId . '|' . $exp, self::tokenKey());
        if (!hash_equals($expect, $sig)) {
            return false;
        }
        if ($tMobile !== $mobile || (int) $tProductId !== $productId) {
            return false;
        }
        return hash_equals($idHash, hash_hmac('sha256', strtoupper($idCard), self::tokenKey()));
    }

    private static function tokenKey(): string
    {
        $cfg = (array) SettingService::get('apizes_config', []);
        $key = trim((string) ($cfg['secret_key'] ?? ''));
        if ($key === '') {
            throw new RuntimeException('三要素核验密钥未配置，请先在「接口服务」配置 ApiZes');
        }
        return $key;
    }
}
