<?php
declare(strict_types=1);

namespace app\service\notify;

use app\service\Rbac;
use think\facade\Db;

/**
 * 收件人解析
 *
 * ⚠️ 本类是数据隔离的关键，改之前务必读懂：
 *
 * 订单类事件必须按 DataScope 分流——没有 order.view.all 的用户
 * 只能收到「自己推广的订单」通知，否则推广员 A 会看到 B 的业绩。
 *
 * 系统类事件（渠道故障）只给有 notify.admin 的人，避免普通推广员
 * 收到与自己无关的技术告警。
 */
final class RecipientResolver
{
    /**
     * 解析某事件的所有收件人
     *
     * @param string   $event   事件 code
     * @param ?string  $refType 关联对象类型 order/product/channel/''（报表）
     * @param ?int     $ownerId 归属用户（订单为 promo_user_id）
     * @return array<int, array{admin:array, sub:array}>  adminId => [用户行, 有效订阅]
     */
    public static function resolve(string $event, ?string $refType = null, ?int $ownerId = null): array
    {
        $out = [];

        // 只查启用的账号
        $admins = Db::name('admins')->where('status', 1)->select()->toArray();
        if ($admins === []) {
            return $out;
        }

        $isOrderEvent = $refType === 'order';
        $isSystemEvent = str_starts_with($event, 'system.');
        $isRefundRequest = $event === 'order.refund_request';
        $isGlobalReport = $event === 'report.daily';

        foreach ($admins as $admin) {
            $adminId = (int) $admin['id'];
            $isSuper = (int) ($admin['is_super'] ?? 0) === 1;

            // ---- 数据隔离（最关键的一段）----
            if ($isOrderEvent && !$isSuper) {
                if ($isRefundRequest) {
                    // 退款申请只通知有审核权限的人；审核人不需要是推广人/拥有全量订单权限
                    if (!Rbac::can($adminId, 'order.refund')) {
                        continue;
                    }
                } elseif (!Rbac::can($adminId, 'order.view.all') && (int) $ownerId !== $adminId) {
                    // 普通订单事件：没有全量权限，且这单不是他推广的 → 跳过
                    continue;
                }
            }
            if ($isSystemEvent && !$isSuper && !Rbac::can($adminId, 'notify.admin')) {
                continue;
            }
            if ($isGlobalReport && !$isSuper
                && !Rbac::can($adminId, 'dashboard.view.all')
                && !Rbac::can($adminId, 'notify.admin')) {
                continue;
            }

            // ---- 订阅判断 ----
            $sub = Subscription::forUser($admin, $event);
            if (!$sub['enabled'] || $sub['channels'] === []) {
                continue;
            }

            $out[$adminId] = ['admin' => $admin, 'sub' => $sub];
        }

        return $out;
    }

    /**
     * 收件人可用的投递目标（把 channels 展开成具体目标）
     *
     * @return array<int, array{channel:string, target_id:string, target:string, admin_id:?int}>
     */
    public static function targetsOf(array $admin, array $sub): array
    {
        $out = [];

        foreach ($sub['channels'] as $ch) {
            if ($ch === 'site') {
                $out[] = [
                    'channel'   => 'site',
                    'target_id' => (string) $admin['id'],
                    'target'    => '站内信',
                    'admin_id'  => (int) $admin['id'],
                ];
                continue;
            }

            if ($ch === 'mail') {
                // 邮件发给「这个收件人自己的邮箱」——不是全局固定收件人
                $mail = trim((string) ($admin['notify_email'] ?? ''));
                if ($mail === '' || !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                    continue;   // 没配邮箱就跳过这个通道
                }
                if (!Manager::channel('mail')?->ready()) {
                    continue;   // SMTP 未配好也跳过
                }
                $out[] = [
                    'channel'   => 'mail',
                    'target_id' => 'mail_' . (int) $admin['id'],
                    'target'    => self::maskMail($mail),
                    'admin_id'  => (int) $admin['id'],
                    'to'        => [$mail],
                ];
                continue;
            }

            if ($ch === 'wecom_app') {
                $userid = trim((string) ($admin['wecom_userid'] ?? ''));
                if ($userid === '' || (int) ($admin['wecom_status'] ?? 0) === 2) {
                    continue;   // 未绑定/已失效
                }
                if (!Manager::channel('wecom_app')?->ready()) {
                    continue;
                }
                $out[] = [
                    'channel'      => 'wecom_app',
                    'target_id'    => 'wecom_' . (int) $admin['id'],
                    'target'       => '企微:' . self::maskSecret($userid),
                    'admin_id'     => (int) $admin['id'],
                    'wecom_userid' => $userid,
                ];
                continue;
            }

            // 全局共享 webhook
            $shared = Manager::webhookById($ch);
            if ($shared !== null) {
                $out[] = [
                    'channel'   => 'webhook',
                    'target_id' => $shared['id'],
                    'target'    => self::maskUrl($shared['url']),
                    'admin_id'  => null,   // 共享目标：整条通知只推一次
                ];
                continue;
            }

            // 个人 webhook
            $pw = Subscription::personalWebhookById($admin, $ch);
            if ($pw !== null) {
                $out[] = [
                    'channel'   => 'webhook',
                    'target_id' => $pw['id'],
                    'target'    => self::maskUrl($pw['url']),
                    'admin_id'  => (int) $admin['id'],
                ];
            }
        }

        return $out;
    }

    /** URL 脱敏：保留域名与前 6 位路径，隐藏 key */
    public static function maskUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }
        $parts = parse_url($url);
        $host = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        $query = $parts['query'] ?? '';

        // query 里的 key/token/access_token 一律打码
        if ($query !== '') {
            parse_str($query, $q);
            foreach ($q as $k => $v) {
                if (in_array(strtolower($k), ['key', 'token', 'access_token', 'secret'], true)) {
                    $q[$k] = self::maskSecret((string) $v);
                }
            }
            // http_build_query 会把 * 编码成 %2A，掩码看起来像乱码；
            // 手动拼接保持 * 原样（这里只需要展示，不需要严格编码）
            $pairs = [];
            foreach ($q as $k => $v) {
                $pairs[] = rawurlencode((string) $k) . '=' . (is_array($v)
                    ? rawurlencode(implode(',', array_map('strval', $v)))
                    : str_replace('%2A', '*', rawurlencode((string) $v)));
            }
            $query = implode('&', $pairs);
        }
        return $host . $path . ($query !== '' ? '?' . $query : '');
    }

    /** 密钥脱敏：前 4 + *** + 后 4 */
    public static function maskSecret(string $s): string
    {
        $len = strlen($s);
        if ($len === 0) {
            return '';
        }
        if ($len <= 8) {
            return str_repeat('*', $len);
        }
        return substr($s, 0, 4) . str_repeat('*', max(3, $len - 8)) . substr($s, -4);
    }

    /** 邮箱脱敏：a***@example.com */
    public static function maskMail(string $mail): string
    {
        $at = strpos($mail, '@');
        if ($at === false || $at < 1) {
            return $mail;
        }
        return substr($mail, 0, 1) . '***' . substr($mail, $at);
    }
}
