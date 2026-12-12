<?php
declare(strict_types=1);

namespace app\service\notify;

/**
 * 订单事件 → 通知事件 映射
 *
 * order_events 的时间线粒度是细的（对了详情页 Timeline），
 * 但通知要按「需要人做什么」归并，所以在这里做一层转换。
 *
 * 映射原则：
 *   - 只映射「运营需要知道」的事件
 *   - 同一件事的多个中间状态归并（如推送失败/订单失败/订单异常 → order.problem）
 *   - 人工操作（manual/photo_resend）一律不通知：操作人自己知道
 */
final class EventMap
{
    /** addEvent 的 type → 通知事件（null = 不通知） */
    public const ORDER_TYPE_MAP = [
        'h5_create'       => 'order.created', // 默认关闭的「新订单」事件，可单独订阅企微/群机器人
        'pay_success'     => null,          // 支付成功不单独通知
        'push'            => null,          // 成功不通知；失败由 push_fail 单独处理
        'push_fail'       => 'order.problem',
        'refund'          => null,          // 后台人工操作
        'refund_fail'     => null,
        'photo_resend'    => null,
        'manual'          => null,
        'callback'        => null,          // 按状态判断，见 byStatus()
        'reconcile'       => null,
        'callback_reject' => null,          // 归入渠道健康告警
    ];

    /**
     * addEvent 的 $type → 通知事件
     *
     * @param string $type   addEvent 的 type
     * @param string $title  事件标题（用于区分推送成功/失败）
     */
    public static function byType(string $type, string $title = ''): ?string
    {
        // push 类型要区分成功失败：标题里含「失败」才算问题
        if ($type === 'push') {
            return str_contains($title, '失败') ? 'order.problem' : null;
        }
        return self::ORDER_TYPE_MAP[$type] ?? null;
    }

    /**
     * 按订单最终状态推导（callback / reconcile 用）
     *
     * 3 已完成不在这里通知——它由「已激活」触发，重复。
     */
    public static function byStatus(?int $status): ?string
    {
        return match ($status) {
            4, 5 => 'order.problem',
            default => null,
        };
    }

    /** 订单失败/异常的状态码 */
    public static function isProblemStatus(?int $status): bool
    {
        return in_array((int) $status, [4, 5], true);
    }
}
