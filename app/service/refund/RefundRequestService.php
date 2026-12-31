<?php
declare(strict_types=1);

namespace app\service\refund;

use app\service\OrderService;
use app\service\pay\PayService;
use think\facade\Db;
use think\facade\Log;

/**
 * C 端退款申请
 *
 * 只做「申请 → 审核」流程；真正退款仍由 PayService 调支付宝/微信/易支付。
 * 一笔订单只允许一条申请记录（UNIQUE(order_id)），拒绝后不允许再次申请。
 */
class RefundRequestService
{
    public const STATUS_PENDING    = 1;
    public const STATUS_PROCESSING = 2;
    public const STATUS_REFUNDED   = 3;
    public const STATUS_REJECTED   = 4;
    public const STATUS_FAILED     = 5;

    public const STATUS_LABELS = [
        self::STATUS_PENDING    => '待审核',
        self::STATUS_PROCESSING => '退款中',
        self::STATUS_REFUNDED   => '已退款',
        self::STATUS_REJECTED   => '已拒绝',
        self::STATUS_FAILED     => '退款失败',
    ];

    /** 客户可选原因；code 固定，前端只传 code */
    public const REASON_LABELS = [
        'not_wanted'      => '不想要了',
        'info_error'      => '信息填写错误',
        'long_wait'       => '长时间未发货',
        'audit_failed'    => '运营商审核不通过',
        'duplicate'       => '重复下单',
        'agreed'          => '客服协商一致',
        'other'           => '其他',
    ];

    public static function latestByOrder(int $orderId): ?array
    {
        try {
            $row = Db::name('refund_requests')->where('order_id', $orderId)->find();
            return $row ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<int, array> order_id => request */
    public static function mapByOrderIds(array $orderIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if ($ids === []) {
            return [];
        }
        try {
            $rows = Db::name('refund_requests')->whereIn('order_id', $ids)->select()->toArray();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['order_id']] = $row;
        }
        return $out;
    }

    /** 该订单是否已经发生过退款（含后台部分退款），用于阻止 C 端再次自助退款 */
    public static function hasPriorRefund(int $orderId): bool
    {
        try {
            return Db::name('order_events')
                ->where('order_id', $orderId)
                ->where('type', 'refund')
                ->count() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<int, true> */
    public static function orderIdsWithPriorRefund(array $orderIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if ($ids === []) {
            return [];
        }
        try {
            $rows = Db::name('order_events')
                ->whereIn('order_id', $ids)
                ->where('type', 'refund')
                ->group('order_id')
                ->column('order_id');
        } catch (\Throwable) {
            return [];
        }
        return array_fill_keys(array_map('intval', $rows), true);
    }

    /**
     * 是否允许客户发起申请
     * @return array{ok:bool, msg:string}
     */
    public static function canApply(array $order, bool $hasPriorRefund = false): array
    {
        if ((int) ($order['pay_status'] ?? 0) !== 1) {
            return ['ok' => false, 'msg' => '当前订单不可申请退款'];
        }
        if ((float) ($order['pay_amount'] ?? 0) <= 0) {
            return ['ok' => false, 'msg' => '免费订单无需退款'];
        }
        if ($hasPriorRefund) {
            return ['ok' => false, 'msg' => '该订单已有退款记录，请联系客服处理'];
        }
        if (self::latestByOrder((int) ($order['id'] ?? 0))) {
            return ['ok' => false, 'msg' => '该订单已提交过退款申请'];
        }
        return ['ok' => true, 'msg' => ''];
    }

    /** 给 C 端订单行附加退款展示信息 */
    public static function viewForOrder(array $order, ?array $request, bool $hasPriorRefund = false): array
    {
        // 支付状态已退款是资金事实，优先级高于申请状态
        // （可能出现申请被拒后后台又线下/直接退款的情况）
        if ((int) ($order['pay_status'] ?? 0) === 2) {
            return [
                'status' => 'refunded', 'statusText' => '已退款', 'amount' => (float) ($order['pay_amount'] ?? 0),
                'reasonText' => $request ? self::reasonText($request) : '',
                'rejectReason' => '',
                'appliedAt' => (string) ($request['created_at'] ?? ''),
                'reviewedAt' => (string) ($request['reviewed_at'] ?? ''),
                'refundedAt' => (string) ($request['refunded_at'] ?? ''),
                'canApply' => false, 'applyHint' => '',
            ];
        }
        if ($request) {
            $status = (int) $request['status'];
            return [
                'status'       => self::statusKey($status),
                'statusText'   => self::STATUS_LABELS[$status] ?? '',
                'amount'       => (float) $request['amount'],
                'reasonText'   => self::reasonText($request),
                'rejectReason' => (string) ($request['reject_reason'] ?? ''),
                'appliedAt'    => (string) ($request['created_at'] ?? ''),
                'reviewedAt'   => (string) ($request['reviewed_at'] ?? ''),
                'refundedAt'   => (string) ($request['refunded_at'] ?? ''),
                'canApply'     => false,
                'applyHint'    => '',
            ];
        }
        $can = self::canApply($order, $hasPriorRefund);
        return [
            'status' => '', 'statusText' => '', 'amount' => (float) ($order['pay_amount'] ?? 0),
            'reasonText' => '', 'rejectReason' => '', 'appliedAt' => '', 'reviewedAt' => '', 'refundedAt' => '',
            'canApply' => $can['ok'],
            'applyHint' => $can['msg'],
        ];
    }

    /**
     * 客户提交申请
     * @return array{ok:bool, msg:string, request?:array}
     */
    public static function apply(array $order, string $reasonCode, string $reasonText, string $ip): array
    {
        $reasonCode = trim($reasonCode);
        if (!isset(self::REASON_LABELS[$reasonCode])) {
            return ['ok' => false, 'msg' => '请选择退款原因'];
        }
        $reasonText = trim($reasonText);
        if ($reasonCode === 'other' && $reasonText === '') {
            return ['ok' => false, 'msg' => '请填写退款说明'];
        }
        $reasonText = mb_substr($reasonText, 0, 500);

        $can = self::canApply($order, self::hasPriorRefund((int) $order['id']));
        if (!$can['ok']) {
            return ['ok' => false, 'msg' => $can['msg']];
        }
        $amount = round((float) $order['pay_amount'], 2);
        if ($amount <= 0) {
            return ['ok' => false, 'msg' => '免费订单无需退款'];
        }

        try {
            Db::startTrans();
            $id = (int) Db::name('refund_requests')->insertGetId([
                'order_id'    => (int) $order['id'],
                'order_no'    => (string) $order['order_no'],
                'amount'      => $amount,
                'reason_code' => $reasonCode,
                'reason_text' => $reasonText,
                'status'      => self::STATUS_PENDING,
                'apply_ip'    => mb_substr($ip, 0, 45),
                'created_at'  => date('Y-m-d H:i:s'),
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);
            OrderService::addEvent((int) $order['id'], 'refund_request', '客户申请退款：' . self::REASON_LABELS[$reasonCode], [
                'amount'      => $amount,
                'reason_code' => $reasonCode,
                'reason_text' => $reasonText,
            ], 'h5');
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('[refund_apply] order#' . ($order['id'] ?? 0) . ': ' . $e->getMessage());
            return ['ok' => false, 'msg' => '该订单已提交过退款申请，请勿重复提交'];
        }

        $request = self::latestByOrder((int) $order['id']);

        // 站内信/邮件/webhook：通知有退款审核权限的人（异常不影响申请结果）
        try {
            \app\service\notify\NotifyService::orderEvent($order, 'order.refund_request', [
                'refund_amount' => number_format($amount, 2, '.', ''),
                'refund_reason' => $request ? self::reasonText($request) : self::REASON_LABELS[$reasonCode],
            ]);
        } catch (\Throwable $e) {
            Log::error('[refund_apply] notify failed order#' . ($order['id'] ?? 0) . ': ' . $e->getMessage());
        }

        return ['ok' => true, 'msg' => '退款申请已提交，请等待审核', 'request' => $request];
    }

    /**
     * 审核通过并原路退款
     * @return array{ok:bool, msg:string}
     */
    public static function approve(int $requestId, int $adminId, string $adminName): array
    {
        Db::startTrans();
        try {
            $req = Db::name('refund_requests')->where('id', $requestId)->lock(true)->find();
            if (!$req) {
                throw new \RuntimeException('退款申请不存在');
            }
            $status = (int) $req['status'];
            // 进程中断或通道处理中留下的 PROCESSING 超过 10 分钟允许重新审核（固定退款单号，上游侧幂等）
            $staleProcessing = $status === self::STATUS_PROCESSING
                && strtotime((string) ($req['updated_at'] ?? '')) <= time() - 600;
            if (!in_array($status, [self::STATUS_PENDING, self::STATUS_FAILED], true) && !$staleProcessing) {
                throw new \RuntimeException('当前状态不可审核：' . (self::STATUS_LABELS[$status] ?? $status));
            }

            $order = Db::name('orders')->where('id', (int) $req['order_id'])->find();
            if (!$order) {
                throw new \RuntimeException('订单不存在');
            }
            if ((int) $order['pay_status'] !== 1) {
                throw new \RuntimeException('订单当前不是「已支付」，无法退款');
            }
            if ((float) $order['pay_amount'] <= 0) {
                throw new \RuntimeException('免费订单无需退款');
            }
            if (abs((float) $order['pay_amount'] - (float) $req['amount']) > 0.001) {
                throw new \RuntimeException('订单支付金额与申请金额不一致，请核对后重新发起');
            }
            if (self::hasPriorRefund((int) $order['id'])) {
                throw new \RuntimeException('该订单已有退款记录，无法重复退款');
            }

            $refundNo = (string) ($req['refund_no'] ?? '');
            if ($refundNo === '') {
                $refundNo = 'RQ' . (string) $order['order_no'];
            }
            Db::name('refund_requests')->where('id', $requestId)->update([
                'status'            => self::STATUS_PROCESSING,
                'review_admin_id'   => $adminId,
                'review_admin_name' => mb_substr($adminName, 0, 50),
                'reviewed_at'       => date('Y-m-d H:i:s'),
                'refund_no'         => $refundNo,
                'gateway_msg'       => null,
                'updated_at'        => date('Y-m-d H:i:s'),
            ]);
            Db::commit();
        } catch (\RuntimeException $e) {
            Db::rollback();
            return ['ok' => false, 'msg' => $e->getMessage()];
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('[refund_approve] request#' . $requestId . ': ' . $e->getMessage());
            return ['ok' => false, 'msg' => '审核失败：' . $e->getMessage()];
        }

        $reason = '客户申请退款：' . self::reasonText($req);
        try {
            $res = PayService::refund((int) $order['id'], (float) $req['amount'], $reason, $adminName, $refundNo);
        } catch (\Throwable $e) {
            Log::error('[refund_approve] gateway exception #' . $requestId . ': ' . $e->getMessage());
            try {
                Db::name('refund_requests')->where('id', $requestId)->update([
                    'status' => self::STATUS_FAILED,
                    'gateway_msg' => mb_substr('退款请求异常：' . $e->getMessage(), 0, 500),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable) {
            }
            return ['ok' => false, 'msg' => '退款请求异常：' . $e->getMessage()];
        }

        if (!empty($res['ok'])) {
            try {
                // 再次确认支付状态：退款成功必须体现为「已退款」
                Db::name('orders')->where('id', (int) $order['id'])->where('pay_status', 1)->update([
                    'pay_status' => 2,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                Db::name('refund_requests')->where('id', $requestId)->update([
                    'status'                => self::STATUS_REFUNDED,
                    'refunded_at'           => date('Y-m-d H:i:s'),
                    'gateway'               => (string) ($res['provider'] ?? ''),
                    'gateway_msg'           => mb_substr((string) ($res['msg'] ?? '退款成功'), 0, 500),
                    'refund_transaction_id' => (string) ($res['refund_id'] ?? ''),
                    'updated_at'            => date('Y-m-d H:i:s'),
                ]);
            } catch (\Throwable $e) {
                // 钱已经退了，不能因状态更新失败让管理员误以为没退
                Log::error('[refund_approve] refunded but update failed #' . $requestId . ': ' . $e->getMessage());
                return ['ok' => true, 'msg' => '退款已成功，但申请状态更新失败，请刷新后核对'];
            }
            return ['ok' => true, 'msg' => (string) ($res['msg'] ?? '退款成功')];
        }

        // 并发抢占/通道处理中：之前已把申请置为 PROCESSING，这里必须原子回退为待审核，
        // 否则申请会永久卡在「退款中」且审核/拒绝接口都无法再操作
        if (!empty($res['retryable'])) {
            try {
                Db::name('refund_requests')->where('id', $requestId)
                    ->where('status', self::STATUS_PROCESSING)
                    ->update([
                        'status'      => self::STATUS_PENDING,
                        'gateway_msg' => mb_substr((string) ($res['msg'] ?? '该订单正在退款处理中，请刷新后核对'), 0, 500),
                        'updated_at'  => date('Y-m-d H:i:s'),
                    ]);
            } catch (\Throwable $e) {
                Log::error('[refund_approve] revert processing failed #' . $requestId . ': ' . $e->getMessage());
            }
            return ['ok' => false, 'msg' => (string) ($res['msg'] ?? '该订单正在退款处理中，请刷新后核对')];
        }

        try {
            Db::name('refund_requests')->where('id', $requestId)->update([
                'status'      => self::STATUS_FAILED,
                'gateway'     => (string) ($res['provider'] ?? ''),
                'gateway_msg' => mb_substr((string) ($res['msg'] ?? '退款失败'), 0, 500),
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::error('[refund_approve] failed but update failed #' . $requestId . ': ' . $e->getMessage());
        }
        return ['ok' => false, 'msg' => (string) ($res['msg'] ?? '退款失败')];
    }

    /**
     * 审核拒绝
     * @return array{ok:bool, msg:string}
     */
    public static function reject(int $requestId, string $reason, string $adminNote, int $adminId, string $adminName): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            return ['ok' => false, 'msg' => '请填写拒绝原因'];
        }
        Db::startTrans();
        try {
            $req = Db::name('refund_requests')->where('id', $requestId)->lock(true)->find();
            if (!$req) {
                throw new \RuntimeException('退款申请不存在');
            }
            $status = (int) $req['status'];
            if (!in_array($status, [self::STATUS_PENDING, self::STATUS_FAILED], true)) {
                throw new \RuntimeException('当前状态不可拒绝：' . (self::STATUS_LABELS[$status] ?? $status));
            }
            Db::name('refund_requests')->where('id', $requestId)->update([
                'status'            => self::STATUS_REJECTED,
                'reject_reason'     => mb_substr($reason, 0, 255),
                'admin_note'        => $adminNote === '' ? null : mb_substr($adminNote, 0, 500),
                'review_admin_id'   => $adminId,
                'review_admin_name' => mb_substr($adminName, 0, 50),
                'reviewed_at'       => date('Y-m-d H:i:s'),
                'updated_at'        => date('Y-m-d H:i:s'),
            ]);
            Db::commit();
        } catch (\RuntimeException $e) {
            Db::rollback();
            return ['ok' => false, 'msg' => $e->getMessage()];
        } catch (\Throwable $e) {
            Db::rollback();
            Log::error('[refund_reject] request#' . $requestId . ': ' . $e->getMessage());
            return ['ok' => false, 'msg' => '拒绝失败：' . $e->getMessage()];
        }
        OrderService::addEvent((int) $req['order_id'], 'refund_review', '退款申请已拒绝：' . $reason, [
            'amount' => (float) $req['amount'],
            'reason' => $reason,
        ], $adminName);

        return ['ok' => true, 'msg' => '已拒绝退款申请'];
    }

    /** 后台直接退款成功后，把该订单的待处理申请同步为已退款 */
    public static function markRefundedByOrder(
        int $orderId,
        string $refundNo,
        string $gatewayMsg,
        string $transactionId,
        int $adminId,
        string $adminName
    ): void {
        try {
            $row = Db::name('refund_requests')->where('order_id', $orderId)
                ->whereIn('status', [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_FAILED])
                ->find();
            if (!$row) {
                return;
            }
            Db::name('refund_requests')->where('id', (int) $row['id'])->update([
                'status'                => self::STATUS_REFUNDED,
                'review_admin_id'       => $adminId,
                'review_admin_name'     => mb_substr($adminName, 0, 50),
                'reviewed_at'           => date('Y-m-d H:i:s'),
                'refunded_at'           => date('Y-m-d H:i:s'),
                'refund_no'             => $refundNo !== '' ? $refundNo : (string) ($row['refund_no'] ?? ''),
                'gateway_msg'           => mb_substr($gatewayMsg, 0, 500),
                'refund_transaction_id' => mb_substr($transactionId, 0, 64),
                'updated_at'            => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::error('[refund_sync] order#' . $orderId . ': ' . $e->getMessage());
        }
    }

    public static function decorate(?array $row): array
    {
        if (!$row) {
            return [];
        }
        $status = (int) $row['status'];
        $row['statusText'] = self::STATUS_LABELS[$status] ?? '';
        $row['reasonLabel'] = self::REASON_LABELS[(string) ($row['reason_code'] ?? '')] ?? '其他';
        return $row;
    }

    private static function reasonText(array $row): string
    {
        $code = (string) ($row['reason_code'] ?? '');
        $label = self::REASON_LABELS[$code] ?? '其他';
        $text = trim((string) ($row['reason_text'] ?? ''));
        return $text === '' ? $label : $label . '：' . $text;
    }

    private static function statusKey(int $status): string
    {
        return [
            self::STATUS_PENDING    => 'pending',
            self::STATUS_PROCESSING => 'processing',
            self::STATUS_REFUNDED   => 'refunded',
            self::STATUS_REJECTED   => 'rejected',
            self::STATUS_FAILED     => 'failed',
        ][$status] ?? 'pending';
    }
}
