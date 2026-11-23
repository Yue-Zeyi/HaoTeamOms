<?php
declare(strict_types=1);

namespace app\service;

use app\service\risk\RuleEngine;
use think\facade\Db;

/**
 * 风控服务：黑名单 + 下单频率限制
 *
 * 黑名单在 blacklists 表；频率规则走 risk\RuleEngine（settings.order_limit_rules）。
 *
 * 返回结构从旧的 {pass, reason} 扩展为 {pass, action, reason, rule, hit_id}：
 *   action = ''       未命中
 *          'reject'   直接拒绝
 *          'captcha'  要求人机验证
 *          'sms'      要求短信验证
 *          'log'      只记录，放行
 *
 * 旧调用方只读 pass/reason，仍然兼容。
 */
class RiskService
{
    /** 黑名单类型 */
    public const TYPE_PHONE  = 1;
    public const TYPE_IDCARD = 2;
    public const TYPE_IP     = 3;

    /** 动作：拒绝 */
    public const ACTION_REJECT  = 'reject';
    /** 动作：人机验证 */
    public const ACTION_CAPTCHA = 'captcha';
    /** 动作：短信验证 */
    public const ACTION_SMS     = 'sms';
    /** 动作：仅记录 */
    public const ACTION_LOG     = 'log';

    /**
     * 下单前综合校验
     *
     * @param array $ctx 下单上下文，键与 orders 列同名（product_id 用于组合维度）
     * @return array{pass:bool, action:string, reason:string, rule?:string, hit_id?:int}
     */
    public static function checkOrder(array $ctx): array
    {
        $phone  = trim((string) ($ctx['receiver_phone'] ?? ''));
        $idcard = (string) ($ctx['receiver_idcard_hash'] ?? '');
        $ip     = trim((string) ($ctx['create_ip'] ?? ''));

        // 一、黑名单（命中即拒，没有商量余地）
        $hit = self::blacklistHit($phone, $idcard, $ip);
        if ($hit !== null) {
            self::auditBlacklist($hit, $ctx);
            return [
                'pass'   => false,
                'action' => self::ACTION_REJECT,
                'reason' => '您的信息受限，无法办理，如有疑问请联系客服',
                'rule'   => '黑名单·' . $hit,
            ];
        }

        // 二、频率规则
        $result = RuleEngine::check($ctx);
        if (!$result['hit']) {
            return ['pass' => true, 'action' => '', 'reason' => ''];
        }

        // 命中即落记录（所有动作都记，便于统计）
        $hitId = RuleEngine::recordHit($result, $ctx);

        // log 动作：放行
        if ($result['action'] === self::ACTION_LOG) {
            return [
                'pass'   => true,
                'action' => self::ACTION_LOG,
                'reason' => '',
                'rule'   => $result['rule']->name ?? '',
                'hit_id' => $hitId,
            ];
        }

        return [
            'pass'   => false,
            'action' => $result['action'],
            'reason' => $result['reason'],
            'rule'   => $result['rule']->name ?? '',
            'hit_id' => $hitId,
        ];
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
        if ($idcard !== '' && Db::name('blacklists')->where('type', self::TYPE_IDCARD)
            ->where('value', $idcard)->where('status', 1)->find()) {
            return 'idcard';
        }
        if ($ip !== '' && Db::name('blacklists')->where('type', self::TYPE_IP)
            ->where('value', $ip)->where('status', 1)->find()) {
            return 'ip';
        }
        return null;
    }

    /** 黑名单命中写审计日志（只记一次，避免刷日志） */
    private static function auditBlacklist(string $type, array $ctx): void
    {
        AuditLog::system(
            'risk.blacklist',
            '下单命中黑名单',
            [
                'type'  => $type,
                'phone' => self::maskPhone((string) ($ctx['receiver_phone'] ?? '')),
                'ip'    => (string) ($ctx['create_ip'] ?? ''),
            ],
            ['ip' => (string) ($ctx['create_ip'] ?? ''), 'level' => 2]
        );
    }

    private static function maskPhone(string $p): string
    {
        return strlen($p) >= 7 ? substr($p, 0, 3) . '****' . substr($p, -4) : $p;
    }
}
