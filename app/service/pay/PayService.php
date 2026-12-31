<?php
declare(strict_types=1);

namespace app\service\pay;

use app\service\OrderAccess;
use app\service\SettingService;
use RuntimeException;
use think\facade\Db;

/**
 * 支付调度
 *
 * 对外只有两种支付方式：`alipay`（支付宝）、`wxpay`（微信）。
 * 每种方式由后台 pay_config.routes 绑定到「通道 + 场景」，
 * 未绑定时按已启用通道 + 运行环境自动挑选。
 *
 * 约定：
 *   - 订单表自带 pay_* 字段，不另建支付表（1 订单 1 支付）
 *   - 支付成功后调 OrderService::pushToChannel() 推上游
 *   - 回调金额必须与 orders.pay_amount 严格相等
 *   - `pay_transaction_id` = 支付平台交易号（支付宝 trade_no / 微信 transaction_id / 易支付 trade_no）
 *   - **不存"商户单号"**：out_trade_no 就是我方 order_no，单独存一份属冗余
 */
class PayService
{
    /** 通道（服务商）标签 */
    public const PROVIDER_LABELS = [
        'alipay' => '支付宝官方',
        'wxpay'  => '微信支付官方',
        'epay'   => '易支付',
    ];

    /** 兼容旧名（订单列表等调用） */
    public const CHANNEL_LABELS = self::PROVIDER_LABELS;

    public const STATUS_LABELS = [
        0 => '待支付',
        1 => '已支付',
        2 => '已退款',
        3 => '支付失败',
    ];

    /** 支付方式（对外）标签 */
    public const METHOD_LABELS = [
        'alipay'  => '支付宝',
        'wxpay'   => '微信支付',
        'free'    => '免费',
        'balance' => 'API 余额',
    ];

    /**
     * 构造通道客户端
     * @param string $provider 通道：alipay / wxpay / epay
     */
    public static function make(string $provider): PayInterface
    {
        $cfg = SettingService::payConfig();
        if (!in_array($provider, ['alipay', 'wxpay', 'epay'], true)) {
            throw new RuntimeException('未知支付通道');
        }
        $c = (array) ($cfg[$provider] ?? []);
        if (empty($c['enabled'])) {
            throw new RuntimeException(self::PROVIDER_LABELS[$provider] . ' 未启用');
        }
        return match ($provider) {
            'epay'   => new EpayClient($c),
            'alipay' => new AlipayClient($c),
            'wxpay'  => new WxpayClient($c),
        };
    }

    /** C 端可选支付方式（最多两个：支付宝 / 微信） */
    public static function availableMethods(string $env = 'mobile'): array
    {
        return PayCapabilities::availableMethods(SettingService::payConfig(), $env);
    }

    /**
     * 解析某支付方式本次要用的实现
     * @return array{provider:string, scene:string, code:string}
     */
    public static function resolveRoute(string $payMethod, string $env): array
    {
        return PayCapabilities::resolve(SettingService::payConfig(), $payMethod, $env);
    }

    /**
     * 为订单发起支付
     *
     * @param string $payMethod 对外支付方式：alipay / wxpay
     * @return array 通道返回的统一结构（含 pay_type）+ channel/scene/provider
     */
    public static function create(int $orderId, string $payMethod, string $clientIp, array $extra = []): array
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new RuntimeException('订单不存在');
        }
        if ((int) $order['pay_status'] !== 0) {
            $payStatus = (int) $order['pay_status'];
            throw new RuntimeException($payStatus === 1
                ? '订单已支付，无需重复支付'
                : ($payStatus === 3 ? '支付失败，请重新下单' : '订单已退款，不能再次支付'));
        }
        if (in_array((int) $order['status'], [4], true)) {
            throw new RuntimeException('订单已终止，不能支付');
        }
        if (OrderAccess::isPayExpired($order)) {
            throw new RuntimeException('支付已超时，请重新下单');
        }
        $amount = (float) $order['pay_amount'];
        if ($amount <= 0) {
            throw new RuntimeException('该订单无需支付');
        }
        if (!in_array($payMethod, ['alipay', 'wxpay'], true)) {
            throw new RuntimeException('不支持的支付方式');
        }

        $env = (string) ($extra['env'] ?? 'mobile');
        $route = self::resolveRoute($payMethod, $env);
        $provider = $route['provider'];
        $scene = $route['scene'];

        // 易支付用 type 区分支付宝/微信（同一通道服务两个入口）
        if ($provider === 'epay') {
            $epayCfg = (array) (SettingService::payConfig()['epay'] ?? []);
            $epayCfg['type'] = $payMethod;
            $client = new EpayClient($epayCfg);
        } else {
            $client = self::make($provider);
        }

        // 易支付：method=web + device，由上游按设备返回 pay_type（jump/qrcode/jsapi/html）
        $sceneExtra = $extra;
        if ($provider === 'epay') {
            $sceneExtra['device'] = match ($env) {
                'pc'     => 'pc',
                'wechat' => 'wechat',
                default  => 'mobile',
            };
        } elseif ($env !== '') {
            $sceneExtra['device'] = $env === 'pc' ? 'pc' : 'mobile';
        }

        $result = $client->create([
            'order_no' => (string) $order['order_no'],
            'amount'   => $amount,
            'subject'  => '号卡办理 ' . $order['order_no'],
            'ip'       => $clientIp,
        ], $scene, $sceneExtra);

        Db::name('orders')->where('id', $orderId)->update([
            'pay_method' => $payMethod,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // 条码支付同步成功：直接标记已支付
        if (!empty($result['paid'])) {
            self::markPaid(
                (string) $order['order_no'],
                $payMethod,
                $amount,
                (string) ($result['transaction_id'] ?? ''),
                $result['raw'] ?? [],
                $provider,
            );
        }

        return $result + [
            'method'   => $payMethod,
            'channel'  => $provider,
            'scene'    => $scene,
            'provider' => self::PROVIDER_LABELS[$provider] ?? $provider,
        ];
    }

    /**
     * 标记已支付（幂等）→ 支付成功后再推上游
     */
    public static function markPaid(
        string $orderNo,
        string $payMethod,
        float $amount,
        string $transactionId,
        array $raw = [],
        string $provider = ''
    ): array {
        $order = Db::name('orders')->where('order_no', $orderNo)->find();
        if (!$order) {
            return ['ok' => false, 'msg' => '订单不存在', 'pushed' => false];
        }
        if ((int) $order['pay_status'] === 1) {
            return ['ok' => true, 'msg' => '已处理', 'pushed' => false];
        }
        if ((int) round((float) $order['pay_amount'] * 100) !== (int) round($amount * 100)) {
            return ['ok' => false, 'msg' => '支付金额与订单不一致', 'pushed' => false];
        }

        // 已全额退款的订单又收到支付：不能再改状态，但要留下凭证供人工退款
        if ((int) $order['pay_status'] === 2) {
            \app\service\OrderService::addEvent((int) $order['id'], 'pay_duplicate', '退款订单收到重复支付，请人工处理', [
                'method' => self::METHOD_LABELS[$payMethod] ?? $payMethod,
                'amount' => $amount,
                'transaction_id' => $transactionId,
            ], 'pay');
            return ['ok' => true, 'msg' => '订单已退款，重复支付需人工处理', 'pushed' => false];
        }

        $now = date('Y-m-d H:i:s');
        $affected = Db::name('orders')
            ->where('id', (int) $order['id'])
            ->whereIn('pay_status', [0, 3])
            ->update([
                'pay_status'         => 1,
                'pay_time'           => $now,
                'pay_method'         => $payMethod,
                // 支付平台交易号（out_trade_no 就是我方的 order_no，无需再存一份）
                'pay_transaction_id' => $transactionId,
                'updated_at'         => $now,
            ]);
        if ($affected === 0) {
            return ['ok' => true, 'msg' => '已处理', 'pushed' => false];
        }

        // 支付后重算客户消费统计（下单时未支付只计了订单数，金额为 0）
        if (!empty($order['customer_id'])) {
            try {
                \app\service\customer\CustomerService::refreshStats((int) $order['customer_id']);
                \app\service\customer\CustomerService::syncAutoTags((int) $order['customer_id']);
            } catch (\Throwable) {
                // 客户统计失败不影响支付主流程
            }
        }

        \app\service\OrderService::addEvent((int) $order['id'], 'pay_success', '支付成功', [
            'method'         => self::METHOD_LABELS[$payMethod] ?? $payMethod,
            'provider'       => self::PROVIDER_LABELS[$provider] ?? $provider,
            'amount'         => $amount,
            'transaction_id' => $transactionId,
            'raw'            => $raw,
        ], 'pay');

        // 订单已终止（置为订单失败）后收到晚到支付：
        // 必须保留支付记录，但不能推上游，交由后台人工退款
        $statusNow = (int) Db::name('orders')->where('id', (int) $order['id'])->value('status');
        if ($statusNow === 4) {
            \app\service\OrderService::addEvent((int) $order['id'], 'pay_late', '订单已终止后收到支付，请人工退款', [
                'method' => self::METHOD_LABELS[$payMethod] ?? $payMethod,
                'amount' => $amount,
                'transaction_id' => $transactionId,
            ], 'pay');
            return ['ok' => true, 'msg' => '订单已终止，请人工退款', 'pushed' => false];
        }

        // 支付成功 → 推上游
        $pushed = false;
        try {
            $baseUrl = (string) SettingService::get('site_url', '');
            $res = \app\service\OrderService::pushToChannel((int) $order['id'], $baseUrl, 'pay');
            $pushed = (bool) ($res['ok'] ?? false);
        } catch (\Throwable $e) {
            Db::name('orders')->where('id', (int) $order['id'])->update([
                'status' => 5, 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            \app\service\OrderService::addEvent((int) $order['id'], 'push_fail', '支付后推送上游失败', [
                'error' => $e->getMessage(),
            ], 'pay');
        }

        return ['ok' => true, 'msg' => 'ok', 'pushed' => $pushed];
    }

    /**
     * 主动查询支付状态
     *
     * 只做「平台明确已支付且金额一致 → 补记支付」，不会因为平台未支付/已关闭
     * 去修改本地订单状态。补记复用 markPaid()，因此仍然幂等并会触发上游推送。
     *
     * @return array{
     *   supported:bool, paid:bool, status:string, statusText:string,
     *   amount:float, transaction_id:string, msg:string, raw:array,
     *   updated:bool, provider:string, provider_code:string,
     *   local_pay_status:int, local_pay_status_text:string
     * }
     */
    public static function queryStatus(int $orderId): array
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new RuntimeException('订单不存在');
        }

        $localStatus = (int) ($order['pay_status'] ?? 0);
        $base = [
            'supported' => false,
            'paid' => false,
            'status' => 'unknown',
            'statusText' => '未知',
            'amount' => 0.0,
            'transaction_id' => '',
            'msg' => '',
            'raw' => [],
            'updated' => false,
            'provider' => '',
            'provider_code' => '',
            'local_pay_status' => $localStatus,
            'local_pay_status_text' => self::STATUS_LABELS[$localStatus] ?? '未知',
        ];

        $payMethod = (string) ($order['pay_method'] ?? '');
        if ($localStatus === 2) {
            return array_merge($base, [
                'supported' => true,
                'status' => 'refunded',
                'statusText' => '已退款',
                'amount' => (float) ($order['pay_amount'] ?? 0),
                'transaction_id' => (string) ($order['pay_transaction_id'] ?? ''),
                'msg' => '订单已退款，无需查单',
            ]);
        }
        if (!in_array($payMethod, ['alipay', 'wxpay'], true)) {
            return array_merge($base, [
                'msg' => $payMethod === '' ? '订单尚未发起支付，无法确定支付通道' : '当前订单没有可查单的支付方式',
            ]);
        }

        $cfg = SettingService::payConfig();
        $provider = PayCapabilities::gatewayOf($cfg, $payMethod);
        if ($provider === '') {
            return array_merge($base, ['msg' => '该支付方式未配置可用支付通道']);
        }

        try {
            if ($provider === 'epay') {
                $epayCfg = (array) ($cfg['epay'] ?? []);
                $client = new EpayClient($epayCfg);
            } else {
                $client = self::make($provider);
            }
            $res = $client->query([
                'order_no' => (string) $order['order_no'],
                'amount' => (float) ($order['pay_amount'] ?? 0),
                'transaction_id' => (string) ($order['pay_transaction_id'] ?? ''),
            ]);
        } catch (\Throwable $e) {
            return array_merge($base, [
                'supported' => true,
                'provider' => self::PROVIDER_LABELS[$provider] ?? $provider,
                'provider_code' => $provider,
                'msg' => '查单失败：' . $e->getMessage(),
            ]);
        }

        $status = (string) ($res['status'] ?? 'unknown');
        $statusText = match ($status) {
            'paid' => '已支付',
            'unpaid' => '未支付',
            'closed' => '已关闭',
            'refunded' => '已退款',
            'failed' => '支付失败',
            default => '未知',
        };
        $result = array_merge($base, [
            'supported' => (bool) ($res['supported'] ?? false),
            'paid' => (bool) ($res['paid'] ?? false),
            'status' => $status,
            'statusText' => $statusText,
            'amount' => (float) ($res['amount'] ?? 0),
            'transaction_id' => (string) ($res['transaction_id'] ?? ''),
            'msg' => (string) ($res['msg'] ?? ''),
            'raw' => (array) ($res['raw'] ?? []),
            'provider' => self::PROVIDER_LABELS[$provider] ?? $provider,
            'provider_code' => $provider,
        ]);
        if (!$result['supported'] || !$result['paid']) {
            return $result;
        }

        // 平台已支付：金额必须一致才允许补记，防止串单/篡改
        $paidAmount = (float) $result['amount'];
        $orderAmount = (float) ($order['pay_amount'] ?? 0);
        if ($orderAmount <= 0 || abs($paidAmount - $orderAmount) > 0.01) {
            $result['msg'] = '支付平台金额 ¥' . number_format($paidAmount, 2, '.', '')
                . ' 与订单金额 ¥' . number_format($orderAmount, 2, '.', '') . ' 不一致，未更新订单';
            return $result;
        }
        if ($localStatus === 1) {
            $result['msg'] = $result['msg'] !== '' ? $result['msg'] : '支付平台已支付，本地订单已是已支付状态';
            return $result;
        }

        $paid = self::markPaid(
            (string) $order['order_no'],
            $payMethod,
            $paidAmount,
            $result['transaction_id'],
            $result['raw'],
            $provider,
        );
        $freshStatus = (int) Db::name('orders')->where('id', $orderId)->value('pay_status');
        $result['updated'] = (bool) ($paid['ok'] ?? false) && $freshStatus === 1 && $localStatus !== 1;
        $result['local_pay_status'] = $freshStatus;
        $result['local_pay_status_text'] = self::STATUS_LABELS[$freshStatus] ?? '未知';
        $result['msg'] = $result['updated']
            ? '支付平台已支付，订单已补记为已支付'
            : (string) ($paid['msg'] ?? '补记支付失败');
        return $result;
    }

    /**
     * 发起退款
     *
     * @param string|null $refundNo 外部指定退款单号（客户退款申请重试时复用，避免重复退款）
     * @return array{ok:bool, msg:string, refund_no?:string, refund_id?:string, provider?:string}
     */
    public static function refund(
        int $orderId,
        float $amount,
        string $reason,
        string $operator,
        ?string $refundNo = null
    ): array {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            return ['ok' => false, 'msg' => '订单不存在'];
        }
        if ((int) $order['pay_status'] !== 1) {
            return ['ok' => false, 'msg' => '只有「已支付」的订单可以退款'];
        }
        $paid = (float) $order['pay_amount'];
        if ($paid <= 0) {
            return ['ok' => false, 'msg' => '免费订单无需退款'];
        }
        if ($amount <= 0 || (int) round($amount * 100) !== (int) round($paid * 100)) {
            return ['ok' => false, 'msg' => '仅支持全额退款，退款金额必须等于实付金额 ' . number_format($paid, 2)];
        }

        // 已发生成功退款的订单不允许再次退款（C 端申请/后台直退共用同一口径）
        if (\app\service\refund\RefundRequestService::hasPriorRefund((int) $order['id'])) {
            return ['ok' => false, 'msg' => '该订单已有退款记录，不能重复退款'];
        }

        // 僵尸锁自愈：若上次退款途中进程中断，锁会停在「退款处理中」。
        // 超过 10 分钟视为失效并释放，避免订单永久无法重试（退款单号固定，上游侧天然幂等）。
        Db::name('orders')
            ->where('id', $orderId)
            ->where('refund_state', 1)
            ->where('updated_at', '<', date('Y-m-d H:i:s', time() - 600))
            ->update(['refund_state' => 0]);

        // 并发退款抢占：用条件更新把订单从「未退」原子切到「退款处理中」，
        // 并发请求只有第一个能成功（affected=1），后续请求直接拒绝，避免同一单被退两次。
        $claimed = Db::name('orders')
            ->where('id', $orderId)
            ->where('pay_status', 1)
            ->where('refund_state', 0)
            ->update(['refund_state' => 1, 'updated_at' => date('Y-m-d H:i:s')]);
        if ($claimed !== 1) {
            return ['ok' => false, 'retryable' => true, 'msg' => '该订单正在退款处理中或已退款，请刷新后查看'];
        }

        $payMethod = (string) $order['pay_method'];
        // 开放 API 预充值余额订单：先同步退回销售渠道余额，成功后再标记订单已退款
        if ($payMethod === 'balance') {
            try {
                $refunded = \app\service\openapi\BalanceService::refundOrder($orderId, '订单退款退回');
                $flag = (int) Db::name('orders')->where('id', $orderId)->value('balance_refunded');
                if (!$refunded && $flag !== 1) {
                    self::releaseRefundClaim($orderId);
                    return ['ok' => false, 'msg' => '余额退回失败，请稍后重试', 'refund_no' => $refundNo ?: 'R' . $order['order_no'], 'provider' => 'balance'];
                }
            } catch (\Throwable $e) {
                self::releaseRefundClaim($orderId);
                return ['ok' => false, 'msg' => '余额退回失败：' . $e->getMessage(), 'refund_no' => $refundNo ?: 'R' . $order['order_no'], 'provider' => 'balance'];
            }
            Db::name('orders')->where('id', $orderId)->update([
                'updated_at'   => date('Y-m-d H:i:s'),
                'refund_state' => 2,
                'pay_status'   => 2,
            ]);
            \app\service\OrderService::addEvent($orderId, 'refund', '余额订单退款成功', [
                'amount' => $amount,
                'reason' => $reason,
                'channel' => 'balance',
            ], $operator);
            return [
                'ok' => true,
                'msg' => '退款成功（已退回销售渠道余额）',
                'refund_no' => $refundNo ?: 'R' . $order['order_no'],
                'provider' => 'balance',
            ];
        }
        $cfg = SettingService::payConfig();
        try {
            $route = PayCapabilities::resolve($cfg, $payMethod, 'pc');
        } catch (RuntimeException $e) {
            self::releaseRefundClaim($orderId);
            return ['ok' => false, 'msg' => '找不到可用的退款通道：' . $e->getMessage()];
        }

        try {
            if ($route['provider'] === 'epay') {
                $epayCfg = (array) ($cfg['epay'] ?? []);
                $epayCfg['enabled'] = true;
                $epayCfg['type'] = $payMethod;
                $client = new EpayClient($epayCfg);
            } else {
                $client = self::make($route['provider']);
            }
        } catch (RuntimeException $e) {
            self::releaseRefundClaim($orderId);
            return ['ok' => false, 'msg' => $e->getMessage()];
        }

        $refundNo = $refundNo ?: 'R' . $order['order_no'];
        try {
            $res = $client->refund([
                'order_no'       => (string) $order['order_no'],
                'amount'         => $amount,
                'total'          => $paid,
                'transaction_id' => (string) ($order['pay_transaction_id'] ?? ''),
                'reason'         => $reason,
                'refund_no'      => $refundNo,
            ]);
        } catch (\Throwable $e) {
            self::releaseRefundClaim($orderId);
            return ['ok' => false, 'msg' => '退款失败：' . $e->getMessage(), 'refund_no' => $refundNo, 'provider' => $route['provider']];
        }

        if (!$res['ok']) {
            if (($res['status'] ?? '') === 'processing') {
                // 通道已受理但结果未定：保留退款锁，等待人工/定时查询确认，不能释放后重复发起
                Db::name('orders')->where('id', $orderId)->update(['updated_at' => date('Y-m-d H:i:s')]);
                \app\service\OrderService::addEvent($orderId, 'refund_processing', '退款处理中', [
                    'amount' => $amount, 'reason' => $reason, 'msg' => $res['msg'] ?? '', 'refund_no' => $refundNo,
                ], $operator);
                return [
                    'ok' => false,
                    'retryable' => true,
                    'msg' => (string) ($res['msg'] ?? '退款处理中，请稍后查询结果'),
                    'refund_no' => $refundNo,
                    'provider' => $route['provider'],
                ];
            }
            self::releaseRefundClaim($orderId);
            \app\service\OrderService::addEvent($orderId, 'refund_fail', '退款失败', [
                'amount' => $amount, 'reason' => $reason, 'msg' => $res['msg'] ?? '', 'raw' => $res['raw'] ?? [],
            ], $operator);
            return [
                'ok' => false,
                'msg' => (string) ($res['msg'] ?? '退款失败'),
                'refund_no' => $refundNo,
                'provider' => $route['provider'],
            ];
        }

        // 全额退款 → 标记已退款；部分退款保持已支付
        $isFull = (int) round($amount * 100) === (int) round($paid * 100);
        $update = ['updated_at' => date('Y-m-d H:i:s'), 'refund_state' => 2];
        if ($isFull) {
            $update['pay_status'] = 2;
        }
        Db::name('orders')->where('id', $orderId)->update($update);

        \app\service\OrderService::addEvent($orderId, 'refund', $isFull ? '全额退款成功' : '部分退款成功', [
            'amount'    => $amount,
            'refund_no' => $refundNo,
            'provider'  => $route['provider'],
            'reason'    => $reason,
            'refund_id' => $res['refund_id'] ?? '',
        ], $operator);

        return [
            'ok' => true,
            'msg' => (string) ($res['msg'] ?? '退款成功'),
            'refund_no' => $refundNo,
            'refund_id' => (string) ($res['refund_id'] ?? ''),
            'provider' => $route['provider'],
        ];
    }

    /**
     * 释放退款抢占（退款失败时把 refund_state 从 1 退回 0，允许人工或通道恢复后重试）
     *
     * 只释放仍是「退款处理中」的订单，避免把并发期间已被其它流程改成终态的记录覆盖掉。
     */
    private static function releaseRefundClaim(int $orderId): void
    {
        try {
            Db::name('orders')
                ->where('id', $orderId)
                ->where('refund_state', 1)
                ->update(['refund_state' => 0, 'updated_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable) {
            // 释放失败不阻断主流程：退款本身已失败，记录保留为「退款中」便于排查
        }
    }

    /** 支付方式展示名 */
    public static function methodLabel(?string $method): string
    {
        return self::METHOD_LABELS[(string) $method] ?? '';
    }
}
