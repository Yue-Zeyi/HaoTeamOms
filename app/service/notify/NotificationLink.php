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
}
