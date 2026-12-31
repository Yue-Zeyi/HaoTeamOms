<?php
declare(strict_types=1);

namespace app\service;

/**
 * 敏感字段可见性统一裁剪
 *
 * 权限只做“能不能看字段”，前端隐藏仅用于界面展示；
 * 所有管理端接口输出、统计与导出都必须调用这里，避免直接调接口绕过。
 */
class FieldPermission
{
    /** 商品佣金及相关结算规则字段 */
    private const PRODUCT_COMMISSION_KEYS = [
        'upstream_commission', 'commission', 'rebate_type', 'rebateText', 'rebate_type_text',
        'settlement_note', 'settlementNote',
    ];

    /** 开放 API 价格/佣金字段 */
    private const PRODUCT_API_PRICING_KEYS = [
        'openapi_price', 'openapi_commission', 'api_price', 'api_commission',
        'override_price', 'override_commission', 'effective_price', 'effective_commission',
    ];

    /** 上游对接信息字段 */
    private const UPSTREAM_KEYS = [
        'channelName', 'channel_name',
        'channelProductCode', 'channel_product_code', 'channelNote', 'channel_note',
        'channel_order_no', 'channelOrderNo',
        'upstream_status_text', 'upstreamStatusText',
        'select_number_code', 'upstream_raw', 'upstreamRaw',
        'spec_upstream_code', 'product_code',
    ];

    /** 订单佣金/返佣字段（含聚合统计） */
    private const ORDER_COMMISSION_KEYS = [
        'commission', 'commission_total', 'month_commission', 'total_commission',
        'avg_commission', 'commission_rank', 'commissionRate', 'commission_rate',
        'comm', 'comm_total', 'rebate_type', 'rebate_type_text', 'rebateText', 'rebateLabel',
        'settlement_note', 'settlementNote', 'order_commission', 'todayCommission', 'yestCommission',
    ];

    /** 订单财务金额/支付/充值/结算字段 */
    private const ORDER_FINANCE_KEYS = [
        'pay_status', 'payText', 'pay_status_text', 'payStatus',
        'pay_amount', 'pay_amount_today', 'pay_amount_total', 'pay_method', 'payMethodText',
        'pay_transaction_id', 'pay_time', 'charge_status', 'chargeText', 'chargeStatus',
        'recharge_amount', 'financial_status',
        'financialText', 'financial_reason', 'financial_status_text',
        'refund_amount', 'balance_refunded', 'sale_price', 'avg_amount',
        'order_amount', 'amount', 'todayPay', 'yestPay', 'payRate',
    ];

    public static function canProductCommission(int $adminId): bool
    {
        return Rbac::can($adminId, 'product.commission_view');
    }

    public static function canApiPricing(int $adminId): bool
    {
        return Rbac::can($adminId, 'product.api_pricing_view');
    }

    public static function canUpstreamInfo(int $adminId): bool
    {
        return Rbac::can($adminId, 'product.upstream_info_view');
    }

    public static function canOrderCommission(int $adminId): bool
    {
        return Rbac::can($adminId, 'order.commission_view');
    }

    public static function canOrderFinance(int $adminId): bool
    {
        return Rbac::can($adminId, 'order.finance_view');
    }

    /** 裁剪商品/规格/导入数据结构（递归处理 specs 等嵌套） */
    public static function sanitizeProductPayload(array &$data, int $adminId): void
    {
        if (!self::canProductCommission($adminId)) {
            self::stripRecursive($data, self::PRODUCT_COMMISSION_KEYS);
            // 商品规格里的上游编码属于上游信息，不归佣金；但在规格对象里有一处 commission
            self::stripRecursive($data, ['commission']);
        }
        if (!self::canApiPricing($adminId)) {
            self::stripRecursive($data, self::PRODUCT_API_PRICING_KEYS);
        }
        if (!self::canUpstreamInfo($adminId)) {
            self::stripRecursive($data, self::UPSTREAM_KEYS);
            // 商品页连渠道 ID 一并隐藏（订单页保留 channel_id 用于判断上游操作能力）
            self::stripRecursive($data, ['channel_id', 'channelId']);
            // 规格里的上游编码
            self::stripRecursive($data, ['upstream_code']);
        }
    }

    /** 裁剪订单、订单快照、统计聚合结构（递归） */
    public static function sanitizeOrderPayload(array &$data, int $adminId): void
    {
        if (!self::canOrderCommission($adminId)) {
            self::stripRecursive($data, self::ORDER_COMMISSION_KEYS);
        }
        if (!self::canOrderFinance($adminId)) {
            self::stripRecursive($data, self::ORDER_FINANCE_KEYS);
        }
        if (!self::canUpstreamInfo($adminId)) {
            self::stripRecursive($data, self::UPSTREAM_KEYS);
        }
    }

    /** 只裁剪上游信息（如订单详情里的渠道信息） */
    public static function sanitizeUpstreamPayload(array &$data, int $adminId): void
    {
        if (!self::canUpstreamInfo($adminId)) {
            self::stripRecursive($data, self::UPSTREAM_KEYS);
        }
    }

    /** 只裁剪开放 API 定价字段 */
    public static function sanitizeApiPricingPayload(array &$data, int $adminId): void
    {
        if (!self::canApiPricing($adminId)) {
            self::stripRecursive($data, self::PRODUCT_API_PRICING_KEYS);
        }
    }

    /** 删除数组/嵌套数组中指定字段（原地修改） */
    public static function stripRecursive(array &$data, array $keys): void
    {
        foreach ($data as $k => &$v) {
            if (is_string($k) && in_array($k, $keys, true)) {
                unset($data[$k]);
                continue;
            }
            if (is_array($v)) {
                self::stripRecursive($v, $keys);
            }
        }
        unset($v);
    }
}
