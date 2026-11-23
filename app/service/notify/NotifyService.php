<?php
declare(strict_types=1);

namespace app\service\notify;

use think\facade\Db;
use think\facade\Log;

/**
 * 通知服务（事件入口）
 *
 * 职责：事件 → 变量提取 → 渲染模板 → 解析收件人 → 落库 → 触发分发
 *
 * 设计要点：
 *   1. 幂等：60 秒内同 event + 同 ref 只生成一条通知（防回调重放）
 *   2. 不阻塞：落库后交给 Dispatch，由它决定同步发还是 shutdown 后台发
 *   3. 全量容错：任何异常都只记日志，绝不影响订单主流程
 */
final class NotifyService
{
    /**
     * 订单事件统一入口
     *
     * @param array  $order  订单行（至少含 id/order_no/product_id/promo_user_id 等）
     * @param string $event  通知事件 code
     * @param array  $extra  额外变量（如 problem 说明、物流信息）
     */
    public static function orderEvent(array $order, string $event, array $extra = []): void
    {
        if (!Event::exists($event) || !Manager::enabled()) {
            return;
        }

        $orderId = (int) ($order['id'] ?? 0);
        if ($orderId <= 0) {
            return;
        }

        // 幂等：60 秒内同事件同订单只发一次
        if (self::recentlyNotified($event, 'order', $orderId)) {
            return;
        }

        $vars = self::orderVars($order, $extra);
        $push = Template::render($event, $vars);

        self::record($event, $push, 'order', $orderId, $order, $vars);
    }

    /** 产品事件 */
    public static function productEvent(array $product, string $event, array $extra = []): void
    {
        if (!Event::exists($event) || !Manager::enabled()) {
            return;
        }
        $pid = (int) ($product['id'] ?? 0);
        if ($pid <= 0) {
            return;
        }
        if (self::recentlyNotified($event, 'product', $pid)) {
            return;
        }

        $vars = [
            'product_name'         => (string) ($product['title'] ?? ''),
            'channel_product_code' => (string) ($product['channel_product_code'] ?? ''),
            'channel_name'         => self::channelName((int) ($product['channel_id'] ?? 0)),
            'local_status'         => match ((int) ($product['status'] ?? 0)) {
                1 => '已上架', 2 => '已下架', default => '草稿'
            },
        ];
        $vars = array_merge($vars, $extra);

        $push = Template::render($event, $vars);
        self::record($event, $push, 'product', $pid, [], $vars);
    }

    /** 渠道故障事件 */
    public static function channelDown(int $channelId, array $health): void
    {
        if (!Event::exists('system.channel_down') || !Manager::enabled()) {
            return;
        }
        $channel = Db::name('channels')->where('id', $channelId)->find();
        $name = $channel ? (string) $channel['name'] : "渠道 #{$channelId}";

        // statusOf() 返回驼峰键，模板占位是下划线，这里显式映射（曾因键名不匹配显示为「-」）
        $vars = [
            'channel_name'  => $name,
            'fail_streak'   => (int) ($health['fail_streak'] ?? 0),
            'last_error'    => (string) ($health['lastError'] ?? $health['last_error'] ?? ''),
            'first_fail_at' => (string) ($health['firstFailAt'] ?? $health['first_fail_at'] ?? ''),
        ];
        $push = Template::render('system.channel_down', $vars);
        self::record('system.channel_down', $push, 'channel', $channelId, [], $vars);
    }

    /** 日报（由 notify:report 命令调用） */
    public static function dailyReport(array $stats, string $date): void
    {
        if (!Event::exists('report.daily') || !Manager::enabled()) {
            return;
        }
        $vars = array_merge($stats, ['date' => $date]);
        $push = Template::render('report.daily', $vars);
        self::record('report.daily', $push, '', null, [], $vars);
    }

    /**
     * 落库 + 触发分发
     *
     * @param ?int $refId
     */
    private static function record(
        string $event,
        Push $push,
        ?string $refType,
        ?int $refId,
        array $order,
        array $vars
    ): void {
        try {
            // 先解析收件人：一个都没有就不必落库，避免垃圾记录
            $ownerId = isset($order['promo_user_id']) ? (int) $order['promo_user_id'] : null;
            $recipients = RecipientResolver::resolve($event, $refType, $ownerId);
            if ($recipients === []) {
                return;
            }

            $notificationId = (int) Db::name('notifications')->insertGetId([
                'event'      => $event,
                'title'      => mb_substr($push->title, 0, 200),
                'content'    => $push->content,
                'payload'    => json_encode($vars, JSON_UNESCAPED_UNICODE),
                'ref_type'   => $refType ?: null,
                'ref_id'     => $refId,
                'order_no'   => $push->orderNo,
                'owner_id'   => $ownerId,
                'level'      => $push->level,
                'dispatch'   => 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            if ($notificationId <= 0) {
                return;
            }

            // 展开投递目标（同 target_id 去重：共享群只推一次）
            $targets = [];
            foreach ($recipients as $row) {
                foreach (RecipientResolver::targetsOf($row['admin'], $row['sub']) as $t) {
                    $key = $t['channel'] . '|' . $t['target_id'];
                    $targets[$key] ??= $t;
                }
            }
            if ($targets === []) {
                Db::name('notifications')->where('id', $notificationId)->update(['dispatch' => 5]);
                return;
            }

            Dispatch::materialize($notificationId, $push, array_values($targets));
        } catch (\Throwable $e) {
            Log::error('[notify] 记录通知失败: ' . $e->getMessage());
        }
    }

    /** 60 秒内是否已通知过（防回调重放） */
    private static function recentlyNotified(string $event, string $refType, int $refId): bool
    {
        $since = date('Y-m-d H:i:s', time() - 60);
        return (bool) Db::name('notifications')
            ->where('event', $event)
            ->where('ref_type', $refType)
            ->where('ref_id', $refId)
            ->where('created_at', '>=', $since)
            ->find();
    }

    /** 订单模板变量 */
    private static function orderVars(array $order, array $extra): array
    {
        $snapshot = [];
        if (!empty($order['product_snapshot'])) {
            $decoded = is_array($order['product_snapshot'])
                ? $order['product_snapshot']
                : json_decode((string) $order['product_snapshot'], true);
            $snapshot = is_array($decoded) ? $decoded : [];
        }

        $rebate = match ((int) ($order['rebate_type'] ?? 1)) {
            2 => '日返', 3 => '月返', default => '一次性'
        };

        $promoter = '';
        $userName = (string) ($order['promo_user_name'] ?? '');
        $channelName = (string) ($order['promo_channel_name'] ?? '');
        if ($userName !== '' || $channelName !== '') {
            $promoter = trim($userName . ($channelName !== '' ? ' · ' . $channelName : ''));
        } else {
            $promoter = '直接下单';
        }

        $region = trim(
            (string) ($order['receiver_province'] ?? '')
            . (string) ($order['receiver_city'] ?? '')
            . (string) ($order['receiver_district'] ?? '')
        );

        return array_merge([
            'order_no'       => (string) ($order['order_no'] ?? ''),
            'product_name'   => (string) ($snapshot['title'] ?? $order['product_name'] ?? ''),
            'receiver_name'  => (string) ($order['receiver_name'] ?? ''),
            'receiver_phone' => (string) ($order['receiver_phone'] ?? ''),
            'region'         => $region !== '' ? $region : '-',
            'pay_amount'     => number_format((float) ($order['pay_amount'] ?? 0), 2, '.', ''),
            'commission'     => number_format((float) ($order['commission'] ?? 0), 2, '.', ''),
            'rebate_type'    => $rebate,
            'promoter'       => $promoter,
            'select_number'  => (string) ($order['select_number'] ?? ''),
            'express_company' => (string) ($order['express_company'] ?? ''),
            'express_no'     => (string) ($order['express_no'] ?? ''),
            'problem'        => '',
        ], $extra);
    }

    private static function channelName(int $channelId): string
    {
        if ($channelId <= 0) {
            return '本地';
        }
        $name = Db::name('channels')->where('id', $channelId)->value('name');
        return $name !== null ? (string) $name : "渠道 #{$channelId}";
    }
}
