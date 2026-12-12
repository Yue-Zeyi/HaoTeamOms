<?php
declare(strict_types=1);

namespace app\service\notify;

/**
 * 站内通知点击后的跳转地址
 *
 * 统一在这里生成，前端只负责 router.push(link)，避免每种事件都在前端写 if。
 */
final class NotificationLink
{
    public static function for(string $event, ?string $refType, ?int $refId, string $orderNo = ''): string
    {
        // 客服跟进：直接进工作台并定位订单
        if (str_starts_with($event, 'follow.')) {
            $query = 'tab=workbench';
            if ((int) $refId > 0) {
                $query .= '&order_id=' . (int) $refId;
            }
            return '/follow/index?' . $query;
        }

        // 新退款申请：进退款审核列表
        if ($event === 'order.refund_request') {
            return '/orders/refunds';
        }

        // 订单类事件：按订单号定位订单列表
        if ($refType === 'order' && $orderNo !== '') {
            return '/orders/list?orderNo=' . rawurlencode($orderNo);
        }

        // 渠道故障：进渠道管理
        if ($event === 'system.channel_down') {
            return '/channels/list';
        }

        // 经营日报：进数据概览
        if ($event === 'report.daily') {
            return '/dashboard/index';
        }

        // 兜底：通知日志
        return '/logs/index?tab=notify';
    }

    /**
     * 把后台 SPA 路由拼成可从企业微信/邮件打开的绝对地址
     *
     * site_url 可能配成根域名，也可能配成 C 端入口 .../site；
     * 后台固定挂在 /manage/，所以先把 .../site 去掉再拼。
     */
    public static function adminUrl(string $siteBase, string $path): string
    {
        $root = self::rootOf($siteBase);
        if ($root === '') {
            return '';
        }
        $path = '/' . ltrim($path, '/');
        if ($path === '/manage') {
            return $root . '/manage';
        }
        if (str_starts_with($path, '/manage/')) {
            return $root . $path;
        }
        return $root . '/manage' . $path;
    }

    /**
     * 企业微信应用消息深链
     *
     * 先经过 deepLink 入口：企微内自动 OAuth 登录，普通浏览器回后台目标页。
     */
    public static function wecomDeepLink(string $siteBase, string $path): string
    {
        $root = self::rootOf($siteBase);
        if ($root === '') {
            return '';
        }
        $path = '/' . ltrim($path, '/');
        if ($path !== '/manage' && !str_starts_with($path, '/manage/')) {
            $path = '/manage' . $path;
        }
        return $root . '/admin/wecom/deepLink?redirect=' . rawurlencode($path);
    }

    private static function rootOf(string $siteBase): string
    {
        $base = rtrim(trim($siteBase), '/');
        if ($base === '') {
            return '';
        }
        $root = preg_replace('#/site$#i', '', $base);
        return rtrim($root !== null && $root !== '' ? $root : $base, '/');
    }
}
