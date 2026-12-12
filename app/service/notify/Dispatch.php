<?php
declare(strict_types=1);

namespace app\service\notify;

use think\facade\Db;
use think\facade\Log;

/**
 * 通知分发器
 *
 * 两种触发方式：
 *   1. materialize() 落库后立即尝试发送（不影响主流程：见 dispatchAsync）
 *   2. notify:dispatch 命令扫待发/待重试（兜底，每分钟）
 *
 * 为什么不在回调里同步发：上游回调对超时敏感，webhook 慢会拖垮回调，
 * 导致上游重试、订单状态混乱。所以用 register_shutdown_function +
 * fastcgi_finish_request()，先把响应刷给客户端再发送。
 */
final class Dispatch
{
    /** 指数退避间隔（秒）：第 N 次失败后多久重试 */
    private const BACKOFF = [60, 300, 1800, 7200];

    /** 最大尝试次数 */
    public const MAX_ATTEMPTS = 5;

    /** 同通道两次请求的最小间隔（秒）：企业微信/钉钉限流 20 条/分钟 */
    private const THROTTLE = 3;

    /** 同通道最近发送时间（本次进程内） */
    private static array $lastSentAt = [];

    /**
     * 创建投递记录（同一个 target_id 只建一行，天然去重共享群）
     */
    public static function materialize(int $notificationId, Push $push, array $targets): void
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($targets as $t) {
            $rows[] = [
                'notification_id' => $notificationId,
                'admin_id'        => $t['admin_id'] ?? null,
                'channel'         => $t['channel'],
                'target_id'       => $t['target_id'],
                'target'          => mb_substr((string) ($t['target'] ?? ''), 0, 500),
                'status'          => 0,
                'attempts'        => 0,
                'is_read'         => 0,
                'created_at'      => $now,
            ];
        }
        if ($rows !== []) {
            Db::name('notification_deliveries')->insertAll($rows);
        }

        // 站内信不需要网络请求：直接置为已送达
        Db::name('notification_deliveries')
            ->where('notification_id', $notificationId)
            ->where('channel', 'site')
            ->update(['status' => 1, 'sent_at' => $now]);

        $hasNetworkChannel = false;
        foreach ($targets as $t) {
            if (($t['channel'] ?? '') !== 'site') {
                $hasNetworkChannel = true;
                break;
            }
        }

        if (!$hasNetworkChannel) {
            Db::name('notifications')->where('id', $notificationId)->update(['dispatch' => 2]);
            return;
        }

        // 有网络通道：先标记待发，交给异步/定时
        self::dispatchAsync($notificationId);
    }

    /**
     * 异步发送（响应发出后执行）
     *
     * fastcgi_finish_request 只在 PHP-FPM 下存在；CLI 或其它 SAPIs
     * 退化为普通同步执行（此时已经在 shutdown 阶段，仍不影响响应）。
     */
    public static function dispatchAsync(int $notificationId): void
    {
        register_shutdown_function(function () use ($notificationId) {
            if (function_exists('fastcgi_finish_request')) {
                try {
                    fastcgi_finish_request();
                } catch (\Throwable) {
                }
            }
            try {
                self::runOne($notificationId);
            } catch (\Throwable $e) {
                Log::error('[notify] 异步分发失败 #' . $notificationId . ': ' . $e->getMessage());
            }
        });
    }

    /**
     * 发送单条通知的所有待发投递
     *
     * @return array{sent:int, failed:int}
     */
    public static function runOne(int $notificationId): array
    {
        $notification = Db::name('notifications')->where('id', $notificationId)->find();
        if (!$notification) {
            return ['sent' => 0, 'failed' => 0];
        }

        $push = new Push(
            (string) $notification['event'],
            (string) $notification['title'],
            (string) ($notification['content'] ?? ''),
            (int) $notification['level'],
            $notification['order_no'],
            json_decode((string) ($notification['payload'] ?? '{}'), true) ?: [],
        );

        // 标记发送中，避免定时任务与异步同时处理同一条
        Db::name('notifications')->where('id', $notificationId)->update(['dispatch' => 1]);

        $deliveries = Db::name('notification_deliveries')
            ->where('notification_id', $notificationId)
            ->where('status', 0)
            ->where('channel', '<>', 'site')
            ->select()->toArray();

        $sent = 0;
        $failed = 0;
        foreach ($deliveries as $d) {
            $result = self::deliver($d, $push);
            if ($result['ok']) {
                $sent++;
            } else {
                $failed++;
            }
        }

        self::refreshDispatchState($notificationId);

        return ['sent' => $sent, 'failed' => $failed];
    }

    /** 真正投递一条 */
    private static function deliver(array $delivery, Push $push): array
    {
        $channelCode = (string) $delivery['channel'];
        $notifier = Manager::channel($channelCode);
        if ($notifier === null) {
            self::markFailed($delivery, ['ok' => false, 'error' => '未知通道'], 0);
            return ['ok' => false];
        }

        $target = self::buildTarget($delivery);
        if ($target === null) {
            self::markFailed($delivery, ['ok' => false, 'error' => '目标已失效'], 0);
            return ['ok' => false];
        }

        self::throttle($channelCode);
        $res = $notifier->send($push, $target);
        self::$lastSentAt[$channelCode] = microtime(true);

        if (!empty($res['ok'])) {
            Db::name('notification_deliveries')->where('id', $delivery['id'])->update([
                'status'    => 1,
                'attempts'  => (int) $delivery['attempts'] + 1,
                'http_code' => $res['http_code'] ?? null,
                'response'  => mb_substr((string) ($res['response'] ?? ''), 0, 500),
                'error_msg' => null,
                'sent_at'   => date('Y-m-d H:i:s'),
                'next_retry_at' => null,
            ]);
            return ['ok' => true];
        }

        self::markFailed($delivery, $res, (int) $delivery['attempts'] + 1);
        return ['ok' => false];
    }

    /** 记录失败并计算下次重试时间 */
    private static function markFailed(array $delivery, array $res, int $attempts): void
    {
        if ($attempts <= 0) {
            $attempts = (int) $delivery['attempts'] + 1;
        }
        $nextRetry = null;
        if ($attempts < self::MAX_ATTEMPTS) {
            $delay = self::BACKOFF[$attempts - 1] ?? self::BACKOFF[count(self::BACKOFF) - 1];
            $nextRetry = date('Y-m-d H:i:s', time() + (int) $delay);
        }

        Db::name('notification_deliveries')->where('id', $delivery['id'])->update([
            'status'        => 2,
            'attempts'      => $attempts,
            'http_code'     => $res['http_code'] ?? null,
            'response'      => mb_substr((string) ($res['response'] ?? ''), 0, 500),
            'error_msg'     => mb_substr((string) ($res['error'] ?? '发送失败'), 0, 255),
            'next_retry_at' => $nextRetry,
        ]);
    }

    /** 把目标配置还原成通道需要的结构 */
    private static function buildTarget(array $delivery): ?array
    {
        $channel = (string) $delivery['channel'];
        $targetId = (string) ($delivery['target_id'] ?? '');

        if ($channel === 'webhook') {
            // 先找全局共享
            $w = Manager::webhookById($targetId);
            if ($w !== null) {
                return $w['enabled'] ? $w : null;
            }
            // 再找个人（需要 admin_id）
            if (!empty($delivery['admin_id'])) {
                $admin = Db::name('admins')->where('id', (int) $delivery['admin_id'])->find();
                if ($admin) {
                    $pw = Subscription::personalWebhookById($admin, $targetId);
                    return ($pw !== null && $pw['enabled']) ? $pw : null;
                }
            }
            return null;
        }

        if ($channel === 'mail') {
            // 收件人是每个用户自己的邮箱（admins.notify_email）
            if (empty($delivery['admin_id'])) {
                return null;
            }
            $admin = Db::name('admins')->where('id', (int) $delivery['admin_id'])->find();
            $mail = trim((string) ($admin['notify_email'] ?? ''));
            if ($mail === '' || !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                return null;
            }
            return ['to' => [$mail]];
        }

        if ($channel === 'wecom_app') {
            if (empty($delivery['admin_id'])) {
                return null;
            }
            $admin = Db::name('admins')->where('id', (int) $delivery['admin_id'])->find();
            if (!$admin) {
                return null;
            }
            $userid = trim((string) ($admin['wecom_userid'] ?? ''));
            if ($userid === '' || (int) ($admin['wecom_status'] ?? 0) === 2) {
                return null;
            }
            $notification = Db::name('notifications')->where('id', (int) $delivery['notification_id'])->find();
            if (!$notification) {
                return null;
            }
            $base = \app\service\wecom\Config::siteBase();
            if ($base === '') {
                return null;
            }
            $path = NotificationLink::for(
                (string) $notification['event'],
                $notification['ref_type'] ?? null,
                isset($notification['ref_id']) ? (int) $notification['ref_id'] : null,
                (string) ($notification['order_no'] ?? ''),
            );
            return [
                'admin_id'     => (int) $admin['id'],
                'wecom_userid' => $userid,
                'link'         => NotificationLink::wecomDeepLink($base, $path),
            ];
        }

        if ($channel === 'site') {
            return ['admin_id' => (int) ($delivery['admin_id'] ?? 0)];
        }

        return null;
    }

    /** 同通道限速（企业微信/钉钉 20 条/分钟） */
    private static function throttle(string $channel): void
    {
        $last = self::$lastSentAt[$channel] ?? 0;
        if ($last > 0) {
            $elapsed = microtime(true) - $last;
            if ($elapsed < self::THROTTLE) {
                usleep((int) ((self::THROTTLE - $elapsed) * 1_000_000));
            }
        }
    }

    /** 汇总该通知的投递结果到 dispatch 字段 */
    public static function refreshDispatchState(int $notificationId): void
    {
        $rows = Db::name('notification_deliveries')
            ->where('notification_id', $notificationId)
            ->field('status, COUNT(*) AS c')
            ->group('status')
            ->select()->toArray();

        $stat = [0 => 0, 1 => 0, 2 => 0];
        foreach ($rows as $r) {
            $stat[(int) $r['status']] = (int) $r['c'];
        }

        $total = array_sum($stat);
        if ($total === 0) {
            $dispatch = 5;
        } elseif ($stat[0] > 0) {
            $dispatch = 0;                      // 还有待发/待重试
        } elseif ($stat[2] === 0) {
            $dispatch = 2;                      // 全部成功
        } elseif ($stat[1] === 0) {
            $dispatch = 4;                      // 全部失败
        } else {
            $dispatch = 3;                      // 部分失败
        }

        Db::name('notifications')->where('id', $notificationId)->update(['dispatch' => $dispatch]);
    }

    /**
     * 扫描待发 + 待重试（定时任务用）
     *
     * @return array{notifications:int, retries:int, failed:int}
     */
    public static function runPending(int $limit = 50): array
    {
        $now = date('Y-m-d H:i:s');

        // 1. 从未发过的（超过 2 分钟，说明异步没跑成功）
        $pending = Db::name('notifications')
            ->where('dispatch', 0)
            ->where('created_at', '<=', date('Y-m-d H:i:s', time() - 120))
            ->order('id', 'asc')
            ->limit($limit)
            ->column('id');

        $sentCount = 0;
        $failedCount = 0;
        foreach ($pending as $nid) {
            $r = self::runOne((int) $nid);
            $sentCount += $r['sent'];
            $failedCount += $r['failed'];
        }

        // 2. 到重试时间的失败投递
        $retries = Db::name('notification_deliveries')
            ->where('status', 2)
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', $now)
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->order('id', 'asc')
            ->limit($limit)
            ->select()->toArray();

        $retried = 0;
        $touched = [];
        foreach ($retries as $d) {
            $nid = (int) $d['notification_id'];
            $notification = Db::name('notifications')->where('id', $nid)->find();
            if (!$notification) {
                continue;
            }
            $push = new Push(
                (string) $notification['event'],
                (string) $notification['title'],
                (string) ($notification['content'] ?? ''),
                (int) $notification['level'],
                $notification['order_no'],
                json_decode((string) ($notification['payload'] ?? '{}'), true) ?: [],
            );
            $res = self::deliver($d, $push);
            $retried++;
            if ($res['ok']) {
                $sentCount++;
            } else {
                $failedCount++;
            }
            $touched[$nid] = true;
        }

        foreach (array_keys($touched) as $nid) {
            self::refreshDispatchState((int) $nid);
        }

        return [
            'notifications' => count($pending),
            'retries'       => $retried,
            'failed'        => $failedCount,
        ];
    }

    /** 手动重发（后台操作） */
    public static function retryDelivery(int $deliveryId): array
    {
        $d = Db::name('notification_deliveries')->where('id', $deliveryId)->find();
        if (!$d) {
            return ['ok' => false, 'msg' => '投递记录不存在'];
        }
        if ((string) $d['channel'] === 'site') {
            return ['ok' => false, 'msg' => '站内信无需重发'];
        }

        // 重置为可重试
        Db::name('notification_deliveries')->where('id', $deliveryId)->update([
            'status'        => 0,
            'next_retry_at' => null,
        ]);

        $r = self::runOne((int) $d['notification_id']);
        return ['ok' => $r['failed'] === 0, 'msg' => $r['failed'] === 0 ? '重发成功' : '重发失败，请查看错误信息'];
    }
}
