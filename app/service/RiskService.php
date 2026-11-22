<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;

/**
 * 风控服务：黑名单 + 下单频率限制
 * 规则来源：blacklists 表 + settings.order_limit_rules（后台可配）
 */
class RiskService
{
    /** 黑名单类型 */
    public const TYPE_PHONE  = 1;
    public const TYPE_IDCARD = 2;
    public const TYPE_IP     = 3;

    /**
     * 下单前综合校验
     *
     * @return array{pass: bool, reason: string}
     */
    public static function checkOrder(string $phone, string $idcard, string $ip): array
    {
        // 一、黑名单（命中即拒）
        $hit = self::blacklistHit($phone, $idcard, $ip);
        if ($hit !== null) {
            return ['pass' => false, 'reason' => '您的信息受限，无法办理，如有疑问请联系客服'];
        }

        // 二、频率限制
        $rules = self::limitRules();
        if (($rules['enabled'] ?? true) && !empty($rules)) {
            $idcardHash = Crypto::idcardHash($idcard);

            $checks = [
                ['phone_per_day', '今天下单次数已达上限，请明日再试',
                    fn () => Db::name('orders')->where('receiver_phone', $phone)->whereTime('created_at', 'today')->count()],
                ['idcard_per_day', '该证件今日下单次数已达上限',
                    fn () => Db::name('orders')->where('receiver_idcard_hash', $idcardHash)->whereTime('created_at', 'today')->count()],
                ['ip_per_hour', '操作过于频繁，请稍后再试',
                    fn () => Db::name('orders')->where('create_ip', $ip)->whereTime('created_at', 'hour')->count()],
                ['ip_per_day', '操作过于频繁，请明日再试',
                    fn () => Db::name('orders')->where('create_ip', $ip)->whereTime('created_at', 'today')->count()],
            ];
            foreach ($checks as [$ruleKey, $reason, $countFn]) {
                $max = (int) ($rules[$ruleKey] ?? 0);
                if ($max > 0 && $countFn() >= $max) {
                    return ['pass' => false, 'reason' => $reason];
                }
            }
        }
        return ['pass' => true, 'reason' => ''];
    }

    /**
     * 黑名单命中：返回命中的类型名，未命中返回 null
     * 注意：每次查询必须新建 Db::name() 实例——TP8 的 Query 对象有状态，
     * 复用同一个实例会让 where 条件跨次累积，导致后两次查询永不命中。
     */
    public static function blacklistHit(string $phone, string $idcard, string $ip): ?string
    {
        if (Db::name('blacklists')->where('type', self::TYPE_PHONE)
            ->where('value', $phone)->where('status', 1)->find()) {
            return 'phone';
        }
        if (Db::name('blacklists')->where('type', self::TYPE_IDCARD)
            ->where('value', Crypto::idcardHash($idcard))->where('status', 1)->find()) {
            return 'idcard';
        }
        if ($ip !== '' && Db::name('blacklists')->where('type', self::TYPE_IP)
            ->where('value', $ip)->where('status', 1)->find()) {
            return 'ip';
        }
        return null;
    }

    /** 频率规则（settings），异常时返回空数组跳过限制 */
    private static function limitRules(): array
    {
        $raw = Db::name('settings')->where('s_key', 'order_limit_rules')->value('s_value');
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        return json_decode($raw, true) ?: [];
    }
}
