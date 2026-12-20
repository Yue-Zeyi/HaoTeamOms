<?php
declare(strict_types=1);

namespace app\service\openapi;

use RuntimeException;
use think\facade\Db;

/**
 * 销售渠道 API 预充值余额：扣款 / 退款 / 人工充值调整 / 流水
 */
final class BalanceService
{
    /**
     * 下单扣款（订单创建事务内调用或独立事务）
     * @return array{ok:bool,msg:string,balance?:float}
     */
    public static function deduct(int $channelId, int $orderId, string $orderNo, float $amount): array
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return ['ok' => true, 'msg' => '无需扣款'];
        }
        Db::startTrans();
        try {
            $channel = Db::name('open_api_clients')->where('id', $channelId)->lock(true)->find();
            if (!$channel) {
                Db::rollback();
                return ['ok' => false, 'msg' => '销售渠道不存在'];
            }
            $before = round((float) $channel['api_balance'], 2);
            if ($before + 0.0001 < $amount) {
                Db::rollback();
                return ['ok' => false, 'msg' => 'API 余额不足，请先联系平台充值'];
            }
            $after = round($before - $amount, 2);
            Db::name('open_api_clients')->where('id', $channelId)->update([
                'api_balance' => $after,
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);
            Db::name('open_api_balance_logs')->insert([
                'client_id'      => $channelId,
                'type'           => 'order_deduct',
                'order_id'       => $orderId,
                'order_no'       => $orderNo,
                'amount'         => -$amount,
                'balance_before' => $before,
                'balance_after'  => $after,
                'operator_id'    => null,
                'operator_name'  => 'openapi',
                'remark'         => '开放 API 下单扣款',
                'created_at'     => date('Y-m-d H:i:s'),
            ]);
            Db::commit();
            return ['ok' => true, 'msg' => '扣款成功', 'balance' => $after];
        } catch (\Throwable $e) {
            Db::rollback();
            return ['ok' => false, 'msg' => '扣款失败：' . $e->getMessage()];
        }
    }

    /** 订单失败/退款时退回余额（幂等） */
    public static function refundOrder(int $orderId, string $reason = '订单失败退回'): bool
    {
        Db::startTrans();
        try {
            $order = Db::name('orders')->where('id', $orderId)->lock(true)->find();
            if (!$order
                || (string) ($order['order_source'] ?? '') !== 'api'
                || (string) ($order['pay_method'] ?? '') !== 'balance'
                || (int) ($order['balance_refunded'] ?? 0) === 1) {
                Db::rollback();
                return false;
            }
            $amount = round((float) ($order['pay_amount'] ?? 0), 2);
            if ($amount <= 0) {
                Db::name('orders')->where('id', $orderId)->update(['balance_refunded' => 1]);
                Db::commit();
                return false;
            }
            $channelId = (int) ($order['open_api_client_id'] ?? 0);
            if ($channelId <= 0) {
                Db::rollback();
                return false;
            }
            $channel = Db::name('open_api_clients')->where('id', $channelId)->lock(true)->find();
            if (!$channel) {
                Db::rollback();
                return false;
            }
            $before = round((float) $channel['api_balance'], 2);
            $after = round($before + $amount, 2);
            Db::name('open_api_clients')->where('id', $channelId)->update([
                'api_balance' => $after,
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);
            Db::name('orders')->where('id', $orderId)->update([
                'balance_refunded' => 1,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            Db::name('open_api_balance_logs')->insert([
                'client_id'      => $channelId,
                'type'           => 'order_refund',
                'order_id'       => $orderId,
                'order_no'       => (string) $order['order_no'],
                'amount'         => $amount,
                'balance_before' => $before,
                'balance_after'  => $after,
                'operator_id'    => null,
                'operator_name'  => 'system',
                'remark'         => mb_substr($reason, 0, 255),
                'created_at'     => date('Y-m-d H:i:s'),
            ]);
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            throw new RuntimeException('余额退回失败：' . $e->getMessage());
        }
    }

    /** 后台充值 / 人工调整 */
    public static function adjust(
        int $channelId,
        float $amount,
        string $type,
        string $operatorName,
        ?int $operatorId,
        string $remark
    ): array {
        $amount = round($amount, 2);
        if ($type !== 'recharge' && $type !== 'manual_adjust') {
            return ['ok' => false, 'msg' => '调整类型不正确'];
        }
        if (abs($amount) < 0.01) {
            return ['ok' => false, 'msg' => '金额不能为 0'];
        }
        Db::startTrans();
        try {
            $channel = Db::name('open_api_clients')->where('id', $channelId)->lock(true)->find();
            if (!$channel) {
                Db::rollback();
                return ['ok' => false, 'msg' => '销售渠道不存在'];
            }
            $before = round((float) $channel['api_balance'], 2);
            $after = round($before + $amount, 2);
            if ($after < 0) {
                Db::rollback();
                return ['ok' => false, 'msg' => '调整后余额不能小于 0'];
            }
            Db::name('open_api_clients')->where('id', $channelId)->update([
                'api_balance' => $after,
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);
            Db::name('open_api_balance_logs')->insert([
                'client_id'      => $channelId,
                'type'           => $type,
                'order_id'       => null,
                'order_no'       => null,
                'amount'         => $amount,
                'balance_before' => $before,
                'balance_after'  => $after,
                'operator_id'    => $operatorId,
                'operator_name'  => mb_substr($operatorName, 0, 50),
                'remark'         => mb_substr($remark, 0, 255),
                'created_at'     => date('Y-m-d H:i:s'),
            ]);
            Db::commit();
            return ['ok' => true, 'msg' => '余额已更新', 'balance' => $after];
        } catch (\Throwable $e) {
            Db::rollback();
            return ['ok' => false, 'msg' => '余额调整失败：' . $e->getMessage()];
        }
    }
}
