<?php
declare(strict_types=1);

namespace app\service\export;

use app\service\Crypto;
use app\service\FieldPermission;
use app\service\OrderService;
use app\service\ProductType;
use app\service\Rbac;
use app\service\pay\PayService;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use think\facade\Log;

/**
 * 订单数据导出：筛选 / 列白名单 / 脱敏 / 流式 CSV / 汇总
 *
 * 导出任务落 export_tasks，由后台异步执行（请求结束后触发 + 每分钟定时兜底）。
 * 历史记录永久保留；文件在 runtime/export 下，只允许任务创建者通过鉴权接口下载。
 */
class OrderExportService
{
    /** 支持的时间字段（不包含完成时间，发货时间为 completed_at） */
    public const TIME_FIELDS = [
        'created_at'   => '下单时间',
        'pay_time'     => '支付时间',
        'completed_at' => '发货时间',
        'updated_at'   => '更新时间',
    ];

    public const PRESETS = [
        'today'          => '今天',
        'yesterday'      => '昨天',
        'week'           => '本周',
        'month'          => '本月',
        'last_month'     => '上月',
        'prev_last_month' => '上上月',
        'last30'         => '近 30 天',
        'custom'         => '自定义',
    ];

    public const FORMATS = [
        'csv'  => 'CSV',
        'xlsx' => 'XLSX',
    ];

    public const SUMMARY_DIMS = [
        'none'          => '不汇总',
        'promo_user'    => '按推广账户',
        'promo_channel' => '按销售渠道',
        'channel'       => '按上游渠道账户',
        'service_admin' => '按服务人',
        'product'       => '按产品',
        'status'        => '按主状态',
        'date'          => '按日期',
    ];

    /** 列白名单：key => [label, group, default] */
    public const COLUMNS = [
        'order_no'            => ['label' => '订单号', 'group' => '订单信息', 'default' => true],
        'api_order_id'        => ['label' => 'API 订单号', 'group' => '订单信息', 'default' => false],
        'order_id'            => ['label' => '订单 ID', 'group' => '订单信息', 'default' => false],
        'order_source_text'   => ['label' => '订单来源', 'group' => '订单信息', 'default' => false],
        'channel_order_no'    => ['label' => '上游单号', 'group' => '订单信息', 'default' => true],
        'status_text'         => ['label' => '主状态', 'group' => '订单信息', 'default' => true],
        'push_status_text'    => ['label' => '推送状态', 'group' => '订单信息', 'default' => true],
        'push_count'          => ['label' => '推送次数', 'group' => '订单信息', 'default' => false],
        'upstream_status_text' => ['label' => '上游状态', 'group' => '订单信息', 'default' => true],
        'reject_reason'       => ['label' => '异常原因', 'group' => '订单信息', 'default' => true],
        'archived_text'       => ['label' => '归档状态', 'group' => '订单信息', 'default' => false],
        'archived_at'         => ['label' => '归档时间', 'group' => '订单信息', 'default' => false],
        'archive_reason'      => ['label' => '归档原因', 'group' => '订单信息', 'default' => false],
        'created_at'          => ['label' => '下单时间', 'group' => '时间信息', 'default' => true],
        'pay_time'            => ['label' => '支付时间', 'group' => '时间信息', 'default' => true],
        'submitted_at'        => ['label' => '提交上游时间', 'group' => '时间信息', 'default' => false],
        'completed_at'        => ['label' => '发货时间', 'group' => '时间信息', 'default' => true],
        'updated_at'          => ['label' => '更新时间', 'group' => '时间信息', 'default' => false],
        'activation_time'     => ['label' => '激活时间', 'group' => '时间信息', 'default' => false],
        'create_ip'           => ['label' => '下单 IP', 'group' => '时间信息', 'default' => false],

        'receiver_name'       => ['label' => '客户姓名', 'group' => '客户信息', 'default' => true],
        'receiver_phone'      => ['label' => '手机号', 'group' => '客户信息', 'default' => true],
        'receiver_idcard'     => ['label' => '身份证', 'group' => '客户信息', 'default' => true],
        'receiver_region'     => ['label' => '收货地区', 'group' => '客户信息', 'default' => true],
        'receiver_address'    => ['label' => '详细地址', 'group' => '客户信息', 'default' => true],

        'product_id'          => ['label' => '产品 ID', 'group' => '产品与渠道', 'default' => false],
        'product_title'       => ['label' => '产品名称', 'group' => '产品与渠道', 'default' => true],
        'spec_name'           => ['label' => '套餐规格', 'group' => '产品与渠道', 'default' => true],
        'product_type'        => ['label' => '产品类型', 'group' => '产品与渠道', 'default' => true],
        'operator'            => ['label' => '运营商', 'group' => '产品与渠道', 'default' => true],
        'channel_id'          => ['label' => '上游渠道 ID', 'group' => '产品与渠道', 'default' => false],
        'channel_name'        => ['label' => '上游渠道账户', 'group' => '产品与渠道', 'default' => true],
        'channel_product_code' => ['label' => '上游产品编码', 'group' => '产品与渠道', 'default' => false],
        'promo_user_id'       => ['label' => '推广账户 ID', 'group' => '产品与渠道', 'default' => false],
        'promo_user_name'     => ['label' => '推广账户', 'group' => '产品与渠道', 'default' => true],
        'promo_channel_id'    => ['label' => '销售渠道 ID', 'group' => '产品与渠道', 'default' => false],
        'promo_channel_name'  => ['label' => '销售渠道', 'group' => '产品与渠道', 'default' => true],
        'source'              => ['label' => '来源标识', 'group' => '产品与渠道', 'default' => false],
        'service_admin_name'  => ['label' => '服务人', 'group' => '产品与渠道', 'default' => true],

        'select_number'       => ['label' => '选号', 'group' => '履约与物流', 'default' => true],
        'ship_status_text'    => ['label' => '发货状态', 'group' => '履约与物流', 'default' => false],
        'active_status_text'  => ['label' => '激活状态', 'group' => '履约与物流', 'default' => true],
        'charge_status_text'  => ['label' => '充值状态', 'group' => '履约与物流', 'default' => true],
        'express_company'     => ['label' => '物流公司', 'group' => '履约与物流', 'default' => true],
        'express_no'          => ['label' => '物流单号', 'group' => '履约与物流', 'default' => true],
        'iccid'               => ['label' => 'ICCID', 'group' => '履约与物流', 'default' => true],
        'device_no'           => ['label' => '设备号', 'group' => '履约与物流', 'default' => false],

        'financial_status_text' => ['label' => '财务状态', 'group' => '财务与支付', 'default' => true],
        'financial_reason'    => ['label' => '财务备注', 'group' => '财务与支付', 'default' => false],
        'recharge_amount'     => ['label' => '首充金额', 'group' => '财务与支付', 'default' => true],
        'commission'          => ['label' => '佣金', 'group' => '财务与支付', 'default' => true],
        'rebate_type_text'    => ['label' => '结算规则', 'group' => '财务与支付', 'default' => true],
        'pay_status_text'     => ['label' => '支付状态', 'group' => '财务与支付', 'default' => true],
        'pay_amount'          => ['label' => '支付金额', 'group' => '财务与支付', 'default' => true],
        'pay_method_text'     => ['label' => '支付方式', 'group' => '财务与支付', 'default' => true],
        'pay_transaction_id'  => ['label' => '支付平台交易号', 'group' => '财务与支付', 'default' => false],
        'refund_state_text'   => ['label' => '退款状态', 'group' => '财务与支付', 'default' => false],

        'admin_note'          => ['label' => '内部备注', 'group' => '跟进与其他', 'default' => false],
        'follow_assignee'     => ['label' => '跟进人', 'group' => '跟进与其他', 'default' => false],
        'last_operator'       => ['label' => '最后操作人', 'group' => '跟进与其他', 'default' => false],
    ];

    private const PII_COLUMNS = [
        'receiver_name'   => true,
        'receiver_phone'  => true,
        'receiver_idcard' => true,
        'receiver_address' => true,
    ];

    /** 列 → 敏感字段权限点；无权限时该列不返回、不可导出 */
    private const COLUMN_PERMISSIONS = [
        'commission' => 'order.commission_view',
        'rebate_type_text' => 'order.commission_view',
        'pay_time' => 'order.finance_view',
        'financial_status_text' => 'order.finance_view',
        'financial_reason' => 'order.finance_view',
        'recharge_amount' => 'order.finance_view',
        'pay_amount' => 'order.finance_view',
        'pay_method_text' => 'order.finance_view',
        'pay_transaction_id' => 'order.finance_view',
        'refund_state_text' => 'order.finance_view',
        'channel_order_no' => 'product.upstream_info_view',
        'channel_id' => 'product.upstream_info_view',
        'channel_name' => 'product.upstream_info_view',
        'channel_product_code' => 'product.upstream_info_view',
    ];

    public static function canUseColumn(int $adminId, string $column): bool
    {
        $perm = self::COLUMN_PERMISSIONS[$column] ?? null;
        return $perm === null || Rbac::can($adminId, $perm);
    }

    public static function allowedColumnKeys(int $adminId): array
    {
        $keys = [];
        foreach (self::COLUMNS as $key => $_) {
            if (self::canUseColumn($adminId, $key)) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    /** GET /admin/export/meta 的元数据 */
    public static function meta(int $adminId): array
    {
        $columns = [];
        $allowedKeys = self::allowedColumnKeys($adminId);
        foreach (self::COLUMNS as $key => $def) {
            if (!in_array($key, $allowedKeys, true)) continue;
            $columns[] = [
                'key'     => $key,
                'label'   => $def['label'],
                'group'   => $def['group'],
                'default' => (bool) $def['default'],
            ];
        }
        $timeFields = [];
        foreach (self::TIME_FIELDS as $key => $label) {
            $timeFields[] = ['value' => $key, 'label' => $label];
        }
        $presets = [];
        foreach (self::PRESETS as $key => $label) {
            $presets[] = ['value' => $key, 'label' => $label];
        }
        $summaryDims = [];
        foreach (self::SUMMARY_DIMS as $key => $label) {
            $summaryDims[] = ['value' => $key, 'label' => $label];
        }
        $formats = [];
        foreach (self::FORMATS as $key => $label) {
            $formats[] = ['value' => $key, 'label' => $label];
        }
        $options = self::filterOptions();
        if (!FieldPermission::canOrderFinance($adminId)) {
            unset($options['payKinds'], $options['payMethods'], $options['financialStatuses'], $options['payStatuses'], $options['chargeStatuses']);
        }
        $canViewOpenApi = Rbac::can($adminId, 'openapi.view');
        $options['openApiClients'] = $canViewOpenApi
            ? array_map(static fn(array $r): array => [
                'value' => (int) $r['id'],
                'label' => (string) $r['name'] . ' #' . (int) $r['id'],
            ], Db::name('open_api_clients')->field('id,name')->order('id', 'desc')->select()->toArray())
            : [];
        return [
            'columns'       => $columns,
            'time_fields'   => $timeFields,
            'presets'       => $presets,
            'formats'       => $formats,
            'summary_dims'  => $summaryDims,
            'default_columns' => array_values(array_filter(
                array_keys(array_filter(self::COLUMNS, static fn(array $d): bool => (bool) $d['default'])),
                static fn(string $k): bool => in_array($k, $allowedKeys, true)
            )),
            'can_pii_full'  => Rbac::can($adminId, 'export.pii_full'),
            'can_reveal_idcard' => Rbac::can($adminId, 'order.idcard.reveal'),
            'can_order_all' => Rbac::can($adminId, 'order.view.all'),
            'can_view_admin' => Rbac::can($adminId, 'admin.view'),
            'can_view_sales' => Rbac::canAny($adminId, ['sales.view', 'sales.view.all']),
            'can_view_channel' => Rbac::can($adminId, 'channel.view'),
            'can_view_product' => Rbac::can($adminId, 'product.view'),
            'can_view_finance' => FieldPermission::canOrderFinance($adminId),
            'can_view_commission' => FieldPermission::canOrderCommission($adminId),
            'can_view_upstream' => FieldPermission::canUpstreamInfo($adminId),
            'can_view_openapi' => $canViewOpenApi,
            'options'       => $options,
        ];
    }

    /** 前端筛选器下拉选项 */
    public static function filterOptions(): array
    {
        return [
            'statuses' => [
                ['value' => 1, 'label' => '待处理'],
                ['value' => 2, 'label' => '已提交'],
                ['value' => 3, 'label' => '已完成'],
                ['value' => 4, 'label' => '订单失败'],
                ['value' => 5, 'label' => '异常'],
            ],
            'pushStatuses' => [
                ['value' => 0, 'label' => '未推送'],
                ['value' => 1, 'label' => '已推送'],
                ['value' => 2, 'label' => '推送失败'],
            ],
            'payStatuses' => [
                ['value' => 0, 'label' => '待支付'],
                ['value' => 1, 'label' => '已支付'],
                ['value' => 2, 'label' => '已退款'],
                ['value' => 3, 'label' => '支付失败'],
            ],
            'payKinds' => [
                ['value' => 'unpaid', 'label' => '待支付'],
                ['value' => 'paid', 'label' => '已支付（含免费）'],
                ['value' => 'real_paid', 'label' => '真实支付'],
                ['value' => 'free', 'label' => '免费单'],
                ['value' => 'refunded', 'label' => '已退款'],
                ['value' => 'failed', 'label' => '支付失败'],
            ],
            'payMethods' => [
                ['value' => 'alipay', 'label' => '支付宝'],
                ['value' => 'wxpay', 'label' => '微信支付'],
                ['value' => 'free', 'label' => '免费'],
                ['value' => 'balance', 'label' => 'API 余额'],
            ],
            'shipStatuses' => [
                ['value' => 1, 'label' => '未发货'],
                ['value' => 2, 'label' => '已发货'],
                ['value' => 3, 'label' => '已签收'],
            ],
            'activeStatuses' => [
                ['value' => 1, 'label' => '未激活'],
                ['value' => 2, 'label' => '已激活'],
            ],
            'chargeStatuses' => [
                ['value' => 1, 'label' => '未充值'],
                ['value' => 2, 'label' => '已充值'],
            ],
            'financialStatuses' => [
                ['value' => 1, 'label' => '待结算'],
                ['value' => 2, 'label' => '已结算'],
                ['value' => 3, 'label' => '数据修正'],
                ['value' => 4, 'label' => '拒绝结算'],
            ],
            'archived' => [
                ['value' => '0', 'label' => '未归档'],
                ['value' => '1', 'label' => '已归档'],
                ['value' => '-1', 'label' => '全部'],
            ],
            'productTypes' => [
                ['value' => 'sim', 'label' => '号卡'],
                ['value' => 'broadband', 'label' => '宽带'],
                ['value' => 'device', 'label' => '设备'],
            ],
            'operators' => [
                ['value' => 'mobile', 'label' => '移动'],
                ['value' => 'unicom', 'label' => '联通'],
                ['value' => 'telecom', 'label' => '电信'],
                ['value' => 'broadcast', 'label' => '广电'],
            ],
            'hasRejects' => [
                ['value' => '1', 'label' => '有异常原因'],
                ['value' => '0', 'label' => '无异常原因'],
            ],
            'customerMatchStatuses' => [
                ['value' => 'unmatched', 'label' => '未匹配'],
                ['value' => 'pending', 'label' => '待确认'],
                ['value' => 'auto', 'label' => '自动关联'],
                ['value' => 'manual', 'label' => '手动关联'],
                ['value' => 'link', 'label' => '专属链接'],
            ],
        ];
    }

    /**
     * 校验并规整创建任务入参
     *
     * @return array{filters:array,time_field:string,preset:string,start_at:?string,end_at:?string,columns:string[],summary_dim:string,masked:int}
     * @throws InvalidArgumentException
     */
    public static function normalizeInput(array $input, int $adminId, bool $allScope): array
    {
        $rawFilters = $input['filters'] ?? [];
        if (!is_array($rawFilters)) {
            $rawFilters = [];
        }
        $filters = self::normalizeFilters($rawFilters, $adminId, $allScope);

        $timeField = trim((string) ($input['time_field'] ?? 'created_at'));
        if (!isset(self::TIME_FIELDS[$timeField])) {
            throw new InvalidArgumentException('不支持的时间字段');
        }

        $preset = trim((string) ($input['preset'] ?? 'custom'));
        if ($preset === '') {
            $preset = 'custom';
        }
        if (!isset(self::PRESETS[$preset])) {
            throw new InvalidArgumentException('不支持的时间快捷选项');
        }
        $startAt = trim((string) ($input['start_at'] ?? ''));
        $endAt = trim((string) ($input['end_at'] ?? ''));
        [$startAt, $endAt, $preset] = self::resolveTimeRange($preset, $startAt, $endAt);

        $columns = $input['columns'] ?? [];
        if (!is_array($columns)) {
            $columns = [];
        }
        $columns = array_values(array_unique(array_filter(
            array_map(static fn($c): string => trim((string) $c), $columns),
            static fn(string $c): bool => isset(self::COLUMNS[$c])
        )));
        foreach ($columns as $col) {
            if (!self::canUseColumn($adminId, $col)) {
                throw new InvalidArgumentException('当前账号没有导出该字段的权限：' . (self::COLUMNS[$col]['label'] ?? $col));
            }
        }
        if ($columns === []) {
            throw new InvalidArgumentException('请至少选择一列导出字段');
        }

        $summaryDim = trim((string) ($input['summary_dim'] ?? 'none'));
        if ($summaryDim === '') {
            $summaryDim = 'none';
        }
        if (!isset(self::SUMMARY_DIMS[$summaryDim])) {
            throw new InvalidArgumentException('不支持的汇总维度');
        }

        $wantMaskedOff = array_key_exists('masked', $input) && (int) $input['masked'] === 0;
        if ($wantMaskedOff && !Rbac::can($adminId, 'export.pii_full')) {
            throw new InvalidArgumentException('当前账号没有导出明文敏感信息的权限，仅支持脱敏导出');
        }
        $masked = $wantMaskedOff ? 0 : 1;

        $format = strtolower(trim((string) ($input['format'] ?? 'csv')));
        if ($format === '') {
            $format = 'csv';
        }
        if (!isset(self::FORMATS[$format])) {
            throw new InvalidArgumentException('不支持的导出格式');
        }

        return [
            'filters'     => $filters,
            'time_field'  => $timeField,
            'preset'      => $preset,
            'start_at'    => $startAt,
            'end_at'      => $endAt,
            'columns'     => $columns,
            'summary_dim' => $summaryDim,
            'masked'      => $masked,
            'format'      => $format,
        ];
    }

    private static function normalizeFilters(array $raw, int $adminId, bool $allScope): array
    {
        $out = [];

        // 文本类筛选
        $textFields = [
            'orderNo'            => 60,
            'apiOrderId'         => 64,
            'channelOrderNo'     => 50,
            'receiverPhone'      => 20,
            'receiverName'       => 50,
            'receiverIdcard'     => 20,
            'selectNumber'       => 20,
            'iccid'              => 30,
            'expressNo'          => 50,
            'source'             => 50,
            'payTxnId'           => 64,
            'noteKeyword'        => 255,
            'createIp'           => 45,
            'addressKeyword'     => 100,
            'channelProductCode' => 50,
            'channelNote'        => 100,
            'keyword'            => 60,
            'operator'           => 20,
            'productType'        => 20,
            'orderSource'        => 20,
            'payMethod'          => 20,
            'payKind'            => 20,
            'hasReject'          => 2,
            'archived'           => 4,
            'customerMatchStatus' => 20,
        ];
        foreach ($textFields as $field => $maxLen) {
            $val = trim((string) ($raw[$field] ?? ''));
            if ($val === '') {
                continue;
            }
            if (mb_strlen($val) > $maxLen) {
                throw new InvalidArgumentException('筛选条件「' . $field . '」内容过长');
            }
            $out[$field] = $val;
        }

        if (isset($out['receiverIdcard']) && $out['receiverIdcard'] !== '') {
            $idcard = strtoupper(preg_replace('/\s+/', '', $out['receiverIdcard']) ?? '');
            if (!preg_match('/^\d{17}[\dX]$/', $idcard)) {
                throw new InvalidArgumentException('身份证号格式不正确，请输入完整的 18 位号码');
            }
            $out['receiverIdcard'] = $idcard;
        }
        if (isset($out['hasReject']) && !in_array($out['hasReject'], ['0', '1'], true)) {
            throw new InvalidArgumentException('异常原因筛选参数不正确');
        }
        if (isset($out['archived'])) {
            if ($out['archived'] === 'all') {
                $out['archived'] = '-1';
            }
            if (!in_array($out['archived'], ['0', '1', '-1'], true)) {
                throw new InvalidArgumentException('归档状态筛选参数不正确');
            }
        }
        if (isset($out['payKind']) && !in_array(
            $out['payKind'],
            ['unpaid', 'paid', 'real_paid', 'free', 'refunded', 'failed'],
            true
        )) {
            throw new InvalidArgumentException('支付口径筛选参数不正确');
        }
        if (isset($out['operator']) && !isset(ProductType::OPERATORS[$out['operator']])) {
            throw new InvalidArgumentException('运营商筛选参数不正确');
        }
        if (isset($out['productType']) && !in_array(
            $out['productType'],
            [ProductType::SIM, ProductType::BROADBAND, ProductType::DEVICE],
            true
        )) {
            throw new InvalidArgumentException('产品类型筛选参数不正确');
        }
        if (isset($out['orderSource']) && !in_array($out['orderSource'], ['h5', 'api'], true)) {
            throw new InvalidArgumentException('订单来源筛选参数不正确');
        }
        if (isset($out['customerMatchStatus']) && !in_array(
            $out['customerMatchStatus'],
            ['unmatched', 'pending', 'auto', 'manual', 'link'],
            true
        )) {
            $out['customerMatchStatus'] = '';
            if ($out['customerMatchStatus'] === '') {
                unset($out['customerMatchStatus']);
            }
        }

        // 状态枚举
        $enumFields = [
            'status'          => [1, 2, 3, 4, 5],
            'pushStatus'      => [0, 1, 2],
            'payStatus'       => [0, 1, 2, 3],
            'shipStatus'      => [1, 2, 3],
            'activeStatus'    => [1, 2],
            'chargeStatus'    => [1, 2],
            'financialStatus' => [1, 2, 3, 4],
        ];
        foreach ($enumFields as $field => $allowed) {
            $val = $raw[$field] ?? '';
            if ($val === '' || $val === null) {
                continue;
            }
            if (!is_numeric($val) || !in_array((int) $val, $allowed, true)) {
                throw new InvalidArgumentException('状态筛选参数不正确：' . $field);
            }
            $out[$field] = (string) (int) $val;
        }

        // ID 类筛选
        $idFields = ['channelId', 'promoChannelId', 'promoUserId', 'serviceAdminId', 'productId', 'openApiClientId'];
        foreach ($idFields as $field) {
            $val = $raw[$field] ?? '';
            if ($val === '' || $val === null) {
                continue;
            }
            $id = (int) $val;
            if ($id <= 0) {
                throw new InvalidArgumentException('筛选条件「' . $field . '」不正确');
            }
            $out[$field] = $id;
        }

        // 数据范围：没有 order.view.all 时只能导出自己推广的订单
        if (!$allScope) {
            if (isset($out['promoUserId']) && (int) $out['promoUserId'] !== $adminId) {
                throw new InvalidArgumentException('当前账号只能导出自己推广的订单');
            }
            $out['promoUserId'] = $adminId;
        }
        if (!FieldPermission::canOrderFinance($adminId)
            && array_intersect(['payKind', 'payMethod', 'payTxnId', 'financialStatus', 'payStatus', 'chargeStatus'], array_keys($out)) !== []) {
            throw new InvalidArgumentException('当前账号没有使用订单财务筛选的权限');
        }
        if (!FieldPermission::canUpstreamInfo($adminId)
            && array_intersect(['channelId', 'channelOrderNo', 'channelProductCode', 'channelNote'], array_keys($out)) !== []) {
            throw new InvalidArgumentException('当前账号没有使用上游渠道筛选的权限');
        }

        return $out;
    }

    /**
     * 计算时间范围
     * @return array{0:?string,1:?string,2:string}
     */
    private static function resolveTimeRange(string $preset, string $start, string $end): array
    {
        if ($preset === 'custom') {
            $startAt = self::parseDate($start, '00:00:00');
            $endAt = self::parseDate($end, '23:59:59');
            if ($startAt !== null && $endAt !== null && $startAt > $endAt) {
                throw new InvalidArgumentException('开始日期不能晚于结束日期');
            }
            return [$startAt, $endAt, 'custom'];
        }

        $tz = new DateTimeZone('Asia/Shanghai');
        $today = (new DateTimeImmutable('now', $tz))->setTime(0, 0, 0);

        switch ($preset) {
            case 'today':
                $start = $today->setTime(0, 0, 0);
                $end = $today->setTime(23, 59, 59);
                break;
            case 'yesterday':
                $start = $today->modify('-1 day')->setTime(0, 0, 0);
                $end = $today->modify('-1 day')->setTime(23, 59, 59);
                break;
            case 'week':
                $start = $today->modify('-' . ((int) $today->format('N') - 1) . ' days');
                $end = $start->modify('+6 days')->setTime(23, 59, 59);
                break;
            case 'month':
                $start = $today->modify('first day of this month')->setTime(0, 0, 0);
                $end = $today->modify('last day of this month')->setTime(23, 59, 59);
                break;
            case 'last_month':
                $start = $today->modify('first day of last month')->setTime(0, 0, 0);
                $end = $today->modify('last day of last month')->setTime(23, 59, 59);
                break;
            case 'prev_last_month':
                $start = $today->modify('first day of this month')->modify('-2 months')->setTime(0, 0, 0);
                $end = $start->modify('+1 month')->modify('-1 second');
                break;
            case 'last30':
                $start = $today->modify('-29 days')->setTime(0, 0, 0);
                $end = $today->setTime(23, 59, 59);
                break;
            default:
                $start = null;
                $end = null;
        }
        return [
            $start ? $start->format('Y-m-d H:i:s') : null,
            $end ? $end->format('Y-m-d H:i:s') : null,
            $preset,
        ];
    }

    private static function parseDate(string $date, string $time): ?string
    {
        $date = trim($date);
        if ($date === '') {
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Asia/Shanghai'));
        if (!$dt || $dt->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('日期格式不正确，应为 YYYY-MM-DD');
        }
        return $dt->format('Y-m-d') . ' ' . $time;
    }

    /** 构造任务查询 */
    public static function buildQuery(array $filters, string $timeField, ?string $startAt, ?string $endAt): \think\db\BaseQuery
    {
        if (!isset(self::TIME_FIELDS[$timeField])) {
            throw new InvalidArgumentException('不支持的时间字段');
        }
        $query = Db::name('orders');
        $orderSource = trim((string) ($filters['orderSource'] ?? ''));
        if (in_array($orderSource, ['h5', 'api'], true)) {
            $query->where('order_source', $orderSource);
        }

        $filters['archived'] = $filters['archived'] ?? '0';
        if ($filters['archived'] !== '-1') {
            if ($filters['archived'] === '1') {
                $query->whereNotNull('archived_at');
            } else {
                $query->whereNull('archived_at');
            }
        }

        foreach ([
            'receiverPhone' => ['receiver_phone', '='],
            'selectNumber'  => ['select_number', '='],
            'receiverName'  => ['receiver_name', 'like'],
            'expressNo'     => ['express_no', 'like'],
            'source'        => ['source', 'like'],
            'payTxnId'      => ['pay_transaction_id', 'like'],
            'noteKeyword'   => ['admin_note', 'like'],
            'createIp'      => ['create_ip', 'like'],
            'channelProductCode' => ['channel_product_code', 'like'],
        ] as $param => [$field, $op]) {
            if ($param === 'channelProductCode') {
                continue;
            }
            $val = (string) ($filters[$param] ?? '');
            if ($val === '') {
                continue;
            }
            if ($op === 'like') {
                $query->whereLike($field, "%{$val}%");
            } else {
                $query->where($field, $val);
            }
        }

        // 订单号 / ICCID 智能匹配：完整单号等值走索引，片段模糊
        $orderNo = trim((string) ($filters['orderNo'] ?? ''));
        if ($orderNo !== '') {
            if (preg_match('/^\d{9,10}$/', $orderNo)) {
                $query->where('order_no', $orderNo);
            } else {
                $query->whereLike('order_no', "%{$orderNo}%");
            }
        }
        $apiOrderId = trim((string) ($filters['apiOrderId'] ?? ''));
        if ($apiOrderId !== '') {
            $query->whereLike('api_order_id', "%{$apiOrderId}%");
        }
        $channelOrderNo = trim((string) ($filters['channelOrderNo'] ?? ''));
        if ($channelOrderNo !== '') {
            $query->whereLike('channel_order_no', "%{$channelOrderNo}%");
        }
        $iccid = trim((string) ($filters['iccid'] ?? ''));
        if ($iccid !== '') {
            if (preg_match('/^\d{18,22}$/', $iccid)) {
                $query->where('iccid', $iccid);
            } else {
                $query->whereLike('iccid', "%{$iccid}%");
            }
        }

        $receiverIdcard = (string) ($filters['receiverIdcard'] ?? '');
        if ($receiverIdcard !== '') {
            $query->where('receiver_idcard_hash', Crypto::idcardHash($receiverIdcard));
        }

        $addressKeyword = trim((string) ($filters['addressKeyword'] ?? ''));
        if ($addressKeyword !== '') {
            $like = "%{$addressKeyword}%";
            $query->where(function ($q) use ($like) {
                $q->whereOr([
                    ['receiver_province', 'like', $like],
                    ['receiver_city', 'like', $like],
                    ['receiver_district', 'like', $like],
                    ['receiver_address', 'like', $like],
                ]);
                $q->whereOrRaw(
                    "CONCAT(IFNULL(receiver_province,''), IFNULL(receiver_city,''), "
                    . "IFNULL(receiver_district,''), IFNULL(receiver_address,'')) LIKE ?",
                    [$like]
                );
            });
        }

        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('order_no', "%{$keyword}%")
                    ->whereOr('receiver_phone', $keyword)
                    ->whereOr('channel_order_no', $keyword)
                    ->whereOr('select_number', $keyword);
            });
        }

        foreach ([
            'status'          => 'status',
            'pushStatus'      => 'push_status',
            'payStatus'       => 'pay_status',
            'shipStatus'      => 'ship_status',
            'activeStatus'    => 'active_status',
            'chargeStatus'    => 'charge_status',
            'financialStatus' => 'financial_status',
            'channelId'       => 'channel_id',
            'promoChannelId'  => 'promo_channel_id',
            'promoUserId'     => 'promo_user_id',
            'serviceAdminId'  => 'service_admin_id',
            'productId'       => 'product_id',
            'openApiClientId' => 'open_api_client_id',
        ] as $param => $field) {
            if (isset($filters[$param]) && $filters[$param] !== '') {
                $num = (int) $filters[$param];
                $query->where($field, $num);
            }
        }

        $customerMatchStatus = trim((string) ($filters['customerMatchStatus'] ?? ''));
        if ($customerMatchStatus !== '') {
            $query->where('customer_match_status', $customerMatchStatus);
        }

        $payKind = trim((string) ($filters['payKind'] ?? ''));
        if ($payKind !== '') {
            match ($payKind) {
                'unpaid'    => $query->where('pay_status', 0),
                'paid'      => $query->where('pay_status', 1),
                'real_paid' => $query->where('pay_status', 1)->where('pay_amount', '>', 0),
                'free'      => $query->where('pay_status', 1)->where('pay_amount', '<=', 0),
                'refunded'  => $query->where('pay_status', 2),
                'failed'    => $query->where('pay_status', 3),
                default     => null,
            };
        }
        $payMethod = trim((string) ($filters['payMethod'] ?? ''));
        if ($payMethod !== '') {
            $query->where('pay_method', $payMethod);
        }

        $hasReject = (string) ($filters['hasReject'] ?? '');
        if ($hasReject === '1') {
            $query->where('reject_reason', 'not null')->where('reject_reason', '<>', '');
        } elseif ($hasReject === '0') {
            $query->where(function ($q) {
                $q->whereNull('reject_reason')->whereOr('reject_reason', '');
            });
        }

        $operator = trim((string) ($filters['operator'] ?? ''));
        if ($operator !== '') {
            $query->where('product_id', 'in', function ($q) use ($operator) {
                $q->name('products')
                    ->where(function ($qq) use ($operator) {
                        $qq->where('operator', $operator)
                            ->whereOrRaw('JSON_CONTAINS(`supported_operators`, ?)', [json_encode($operator)]);
                    })
                    ->field('id');
            });
        }
        $productType = trim((string) ($filters['productType'] ?? ''));
        if ($productType !== '') {
            $query->where('product_id', 'in', function ($q) use ($productType) {
                $q->name('products')->where('product_type', $productType)->field('id');
            });
        }
        foreach (['channelProductCode' => 'channel_product_code', 'channelNote' => 'channel_note'] as $param => $field) {
            $val = trim((string) ($filters[$param] ?? ''));
            if ($val !== '') {
                $query->where('product_id', 'in', function ($q) use ($field, $val) {
                    $q->name('products')->whereLike($field, "%{$val}%")->field('id');
                });
            }
        }

        if ($startAt !== null) {
            $query->where($timeField, '>=', $startAt);
        }
        if ($endAt !== null) {
            $query->where($timeField, '<=', $endAt);
        }

        return $query;
    }

    /** 后台请求结束后异步触发（FPM 刷出响应后执行；失败由定时任务兜底） */
    public static function dispatchAsync(int $taskId): void
    {
        register_shutdown_function(static function () use ($taskId): void {
            if (function_exists('fastcgi_finish_request')) {
                try {
                    fastcgi_finish_request();
                } catch (\Throwable) {
                    // ignore
                }
            }
            ignore_user_abort(true);
            try {
                self::runTask($taskId);
            } catch (\Throwable $e) {
                Log::error('[export] async task ' . $taskId . ' failed: ' . $e->getMessage());
            }
        });
    }

    /** 定时任务入口：恢复僵尸任务并执行待处理任务 */
    public static function runPending(int $limit = 5): int
    {
        $limit = max(1, $limit);
        $staleBefore = date('Y-m-d H:i:s', time() - 600);
        Db::name('export_tasks')
            ->where('status', 1)
            ->where(function ($q) use ($staleBefore) {
                $q->whereNull('started_at')->whereOr('started_at', '<', $staleBefore);
            })
            ->update([
                'status'     => 0,
                'started_at' => null,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        $ids = Db::name('export_tasks')
            ->where('status', 0)
            ->order('id', 'asc')
            ->limit($limit)
            ->column('id');
        $done = 0;
        foreach ($ids as $id) {
            self::runTask((int) $id);
            $done++;
        }
        return $done;
    }

    /**
     * 执行单个导出任务
     *
     * 先原子抢占 status 0→1，并用文件锁防并发重复执行。
     */
    public static function runTask(int $taskId): void
    {
        $task = Db::name('export_tasks')->where('id', $taskId)->find();
        if (!$task || (int) $task['status'] !== 0) {
            return;
        }

        $dir = self::exportDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建导出目录');
        }

        $lockFp = @fopen($dir . DIRECTORY_SEPARATOR . 'task_' . $taskId . '.lock', 'c');
        if ($lockFp === false || !flock($lockFp, LOCK_EX | LOCK_NB)) {
            if ($lockFp !== false) {
                fclose($lockFp);
            }
            return;
        }

        $now = date('Y-m-d H:i:s');
        $affected = Db::name('export_tasks')
            ->where('id', $taskId)
            ->where('status', 0)
            ->update([
                'status'     => 1,
                'started_at' => $now,
                'error_msg'  => null,
                'updated_at' => $now,
            ]);
        if ($affected !== 1) {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            return;
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $detailAbs = null;
        $summaryAbs = null;
        $tmpFiles = [];
        $fp = null;
        try {
            $task = Db::name('export_tasks')->where('id', $taskId)->find();
            if (!$task) {
                throw new RuntimeException('导出任务不存在');
            }
            $adminId = (int) $task['admin_id'];
            $filters = json_decode((string) ($task['filters_json'] ?? '{}'), true);
            if (!is_array($filters)) {
                $filters = [];
            }
            $columns = json_decode((string) ($task['columns_json'] ?? '[]'), true);
            if (!is_array($columns)) {
                $columns = [];
            }
            $columns = array_values(array_filter($columns, static fn($c): bool => is_string($c) && isset(self::COLUMNS[$c]) && self::canUseColumn($adminId, $c)));
            if ($columns === []) {
                $columns = array_values(array_filter(
                    array_keys(array_filter(self::COLUMNS, static fn($d): bool => (bool) $d['default'])),
                    static fn(string $c): bool => self::canUseColumn($adminId, $c)
                ));
            }
            $canExportCommission = FieldPermission::canOrderCommission($adminId);
            $canExportFinance = FieldPermission::canOrderFinance($adminId);
            $summaryDim = (string) ($task['summary_dim'] ?? 'none');
            if (!isset(self::SUMMARY_DIMS[$summaryDim])) {
                $summaryDim = 'none';
            }
            $format = strtolower((string) ($task['format'] ?? 'csv'));
            if (!isset(self::FORMATS[$format])) {
                $format = 'csv';
            }

            // 权限在创建后可能被回收：执行时再校验一次，降级为脱敏
            $canFull = Rbac::can($adminId, 'export.pii_full');
            $canRevealIdcard = Rbac::can($adminId, 'order.idcard.reveal');
            $masked = ((int) $task['masked'] === 1 || !$canFull) ? 1 : 0;

            $timeField = (string) $task['time_field'];
            if (!isset(self::TIME_FIELDS[$timeField])) {
                throw new RuntimeException('不支持的时间字段');
            }
            $query = self::buildQuery(
                $filters,
                $timeField,
                $task['range_start'] ?: null,
                $task['range_end'] ?: null
            );

            $ext = $format === 'xlsx' ? 'xlsx' : 'csv';
            $baseName = 'orders_' . date('Ymd_His') . '_' . $taskId . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $detailAbs = $dir . DIRECTORY_SEPARATOR . $baseName;
            $detailName = $baseName;

            $header = [];
            foreach ($columns as $col) {
                $label = self::COLUMNS[$col]['label'];
                if ($masked === 1 && isset(self::PII_COLUMNS[$col])) {
                    $label .= '（脱敏）';
                }
                $header[] = $label;
            }

            // 固定映射只查一次
            $channelMap = [];
            foreach (Db::name('channels')->field('id, name')->select()->toArray() as $c) {
                $channelMap[(int) $c['id']] = (string) $c['name'];
            }
            $salesMap = [];
            foreach (Db::name('sales_channels')->field('id, name')->select()->toArray() as $s) {
                $salesMap[(int) $s['id']] = (string) $s['name'];
            }

            $summary = [];
            $written = 0;
            $summaryName = null;
            $summarySize = 0;

            if ($format === 'csv') {
                $fp = fopen($detailAbs, 'wb');
                if ($fp === false) {
                    throw new RuntimeException('无法创建导出文件');
                }
                fwrite($fp, "\xEF\xBB\xBF");
                fwrite($fp, self::csvLine($header));

                $query->order('id', 'desc')->chunk(500, function ($rows) use (
                    &$fp,
                    &$written,
                    &$summary,
                    $columns,
                    $masked,
                    $canRevealIdcard,
                    $channelMap,
                    $salesMap,
                    $summaryDim,
                    $timeField
                ): void {
                    $rows = $rows instanceof \think\Collection ? $rows->toArray() : (array) $rows;
                    $ctx = self::buildChunkContext($rows, $masked, $canRevealIdcard, $channelMap, $salesMap);
                    $buffer = '';
                    foreach ($rows as $r) {
                        $line = [];
                        foreach ($columns as $col) {
                            $line[] = self::columnValue($col, $r, $ctx);
                        }
                        $buffer .= self::csvLine($line);
                        $written++;
                        if ($summaryDim !== 'none') {
                            self::accumulateSummary($summary, $summaryDim, $r, $ctx, $timeField);
                        }
                    }
                    fwrite($fp, $buffer);
                }, 'id', 'desc');

                fclose($fp);
                $fp = null;
                clearstatcache(true, $detailAbs);
                $detailSize = (int) filesize($detailAbs);

                if ($summaryDim !== 'none' && $summary !== []) {
                    $summaryName = 'orders_summary_' . date('Ymd_His') . '_' . $taskId . '_' . bin2hex(random_bytes(4)) . '.csv';
                    $summaryAbs = $dir . DIRECTORY_SEPARATOR . $summaryName;
                    $sfp = fopen($summaryAbs, 'wb');
                    if ($sfp !== false) {
                        fwrite($sfp, "\xEF\xBB\xBF");
                        $sumHeader = [self::SUMMARY_DIMS[$summaryDim], '订单数', '已支付订单数', '已完成订单数'];
                        if ($canExportFinance) $sumHeader[] = '支付金额合计';
                        if ($canExportCommission) $sumHeader[] = '预估佣金';
                        fwrite($sfp, self::csvLine($sumHeader));
                        $sorted = self::sortSummary($summary, $summaryDim);
                        foreach ($sorted as $g) {
                            $line = [
                                $g['label'],
                                (string) $g['orders'],
                                (string) $g['paid'],
                                (string) $g['completed'],
                            ];
                            if ($canExportFinance) $line[] = number_format((float) $g['pay_amount'], 2, '.', '');
                            if ($canExportCommission) $line[] = number_format((float) $g['commission'], 2, '.', '');
                            fwrite($sfp, self::csvLine($line));
                        }
                        fclose($sfp);
                        clearstatcache(true, $summaryAbs);
                        $summarySize = (int) filesize($summaryAbs);
                    } else {
                        $summaryName = null;
                        $summaryAbs = null;
                    }
                }
            } else {
                // XLSX：流式写工作表 XML 到临时文件，再打包为 ZIP，内存占用与行数无关
                $tmp1 = tempnam($dir, 'xlsx_sheet1_');
                if ($tmp1 === false) {
                    throw new RuntimeException('无法创建临时工作表');
                }
                $tmpFiles[] = $tmp1;
                $sfp = fopen($tmp1, 'wb');
                if ($sfp === false) {
                    throw new RuntimeException('无法创建导出文件');
                }
                $widths = [];
                foreach ($columns as $col) {
                    $widths[] = self::xlsxColumnWidth($col);
                }
                fwrite($sfp, self::xlsxSheetHeaderXml($header, $widths));
                fwrite($sfp, self::xlsxRowXml(1, $header, [], true));

                $excelRow = 1;
                $types = [];
                foreach ($columns as $col) {
                    $types[] = in_array($col, ['recharge_amount', 'commission', 'pay_amount'], true) ? 'money' : 's';
                }

                $query->order('id', 'desc')->chunk(500, function ($rows) use (
                    &$sfp,
                    &$written,
                    &$summary,
                    &$excelRow,
                    $columns,
                    $types,
                    $masked,
                    $canRevealIdcard,
                    $channelMap,
                    $salesMap,
                    $summaryDim,
                    $timeField
                ): void {
                    $rows = $rows instanceof \think\Collection ? $rows->toArray() : (array) $rows;
                    $ctx = self::buildChunkContext($rows, $masked, $canRevealIdcard, $channelMap, $salesMap);
                    $buffer = '';
                    foreach ($rows as $r) {
                        $line = [];
                        foreach ($columns as $col) {
                            $line[] = self::columnValue($col, $r, $ctx);
                        }
                        $excelRow++;
                        $buffer .= self::xlsxRowXml($excelRow, $line, $types, false);
                        $written++;
                        if ($summaryDim !== 'none') {
                            self::accumulateSummary($summary, $summaryDim, $r, $ctx, $timeField);
                        }
                    }
                    fwrite($sfp, $buffer);
                }, 'id', 'desc');

                fwrite($sfp, '</sheetData></worksheet>');
                fclose($sfp);
                $sfp = null;

                $summaryTmp = null;
                $hasSummarySheet = false;
                if ($summaryDim !== 'none' && $summary !== []) {
                    $summaryTmp = tempnam($dir, 'xlsx_sheet2_');
                    if ($summaryTmp !== false) {
                        $tmpFiles[] = $summaryTmp;
                        $s2 = fopen($summaryTmp, 'wb');
                        if ($s2 !== false) {
                            $sumHeader = [self::SUMMARY_DIMS[$summaryDim], '订单数', '已支付订单数', '已完成订单数'];
                            $sumWidths = [26, 12, 16, 16];
                            $sumTypes = ['s', 'n', 'n', 'n'];
                            if ($canExportFinance) { $sumHeader[] = '支付金额合计'; $sumWidths[] = 16; $sumTypes[] = 'money'; }
                            if ($canExportCommission) { $sumHeader[] = '预估佣金'; $sumWidths[] = 16; $sumTypes[] = 'money'; }
                            fwrite($s2, self::xlsxSheetHeaderXml($sumHeader, $sumWidths));
                            fwrite($s2, self::xlsxRowXml(1, $sumHeader, [], true));
                            $sr = 1;
                            foreach (self::sortSummary($summary, $summaryDim) as $g) {
                                $sr++;
                                $line = [$g['label'], (string) $g['orders'], (string) $g['paid'], (string) $g['completed']];
                                if ($canExportFinance) $line[] = number_format((float) $g['pay_amount'], 2, '.', '');
                                if ($canExportCommission) $line[] = number_format((float) $g['commission'], 2, '.', '');
                                fwrite($s2, self::xlsxRowXml($sr, $line, $sumTypes, false));
                            }
                            fwrite($s2, '</sheetData></worksheet>');
                            fclose($s2);
                            $hasSummarySheet = true;
                        }
                    }
                }

                self::buildXlsxWorkbook($detailAbs, $tmp1, $summaryTmp, $hasSummarySheet);
                clearstatcache(true, $detailAbs);
                $detailSize = (int) filesize($detailAbs);
            }

            Db::name('export_tasks')->where('id', $taskId)->update([
                'status'             => 2,
                'format'             => $format,
                'masked'             => $masked,
                'total_rows'         => $written,
                'file_name'          => $detailName,
                'file_path'          => $detailName,
                'file_size'          => $detailSize,
                'summary_file_name'  => $summaryName,
                'summary_file_path'  => $summaryName,
                'summary_file_size'  => $summarySize,
                'error_msg'          => null,
                'finished_at'        => date('Y-m-d H:i:s'),
                'updated_at'         => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            if ($fp !== null && is_resource($fp)) {
                @fclose($fp);
            }
            if ($detailAbs !== null && is_file($detailAbs)) {
                @unlink($detailAbs);
            }
            if ($summaryAbs !== null && is_file($summaryAbs)) {
                @unlink($summaryAbs);
            }
            Db::name('export_tasks')->where('id', $taskId)->update([
                'status'      => 3,
                'error_msg'   => mb_substr($e->getMessage(), 0, 500),
                'finished_at' => date('Y-m-d H:i:s'),
                'updated_at'  => date('Y-m-d H:i:s'),
            ]);
            Log::error('[export] task ' . $taskId . ' failed: ' . $e->getMessage());
        } finally {
            foreach ($tmpFiles as $tmp) {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }
            if (isset($sfp) && is_resource($sfp)) {
                @fclose($sfp);
            }
            if (isset($s2) && is_resource($s2)) {
                @fclose($s2);
            }
            if ($lockFp !== false) {
                flock($lockFp, LOCK_UN);
                fclose($lockFp);
            }
        }
    }

    // ------------------------------------------------------------------
    // XLSX 生成（轻量流式，无第三方依赖）
    // ------------------------------------------------------------------

    private static function xlsxColumnWidth(string $col): int
    {
        $map = [
            'order_no' => 18, 'api_order_id' => 22, 'order_source_text' => 10, 'order_id' => 10, 'channel_order_no' => 20, 'status_text' => 10,
            'push_status_text' => 12, 'upstream_status_text' => 16, 'reject_reason' => 28,
            'created_at' => 20, 'pay_time' => 20, 'submitted_at' => 20, 'completed_at' => 20,
            'updated_at' => 20, 'activation_time' => 20, 'create_ip' => 16,
            'receiver_name' => 14, 'receiver_phone' => 16, 'receiver_idcard' => 22,
            'receiver_region' => 24, 'receiver_address' => 34, 'product_title' => 30, 'spec_name' => 20,
            'product_type' => 10, 'operator' => 12, 'channel_name' => 20, 'channel_product_code' => 18,
            'promo_user_name' => 16, 'promo_channel_name' => 18, 'service_admin_name' => 14,
            'select_number' => 14, 'express_company' => 16, 'express_no' => 20, 'iccid' => 24,
            'device_no' => 18, 'financial_reason' => 22, 'archive_reason' => 24,
            'pay_transaction_id' => 28, 'admin_note' => 30, 'source' => 18,
            'follow_assignee' => 14, 'last_operator' => 14,
        ];
        if (isset($map[$col])) {
            return $map[$col];
        }
        $label = self::COLUMNS[$col]['label'] ?? '';
        return min(36, max(12, mb_strlen($label) * 2 + 4));
    }

    private static function xlsxSheetHeaderXml(array $header, array $widths = []): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $xml .= '<sheetViews><sheetView workbookViewId="0"/></sheetViews>';
        $xml .= '<sheetFormatPr defaultRowHeight="15"/>';
        $xml .= '<cols>';
        foreach ($header as $i => $label) {
            $index = $i + 1;
            $width = $widths[$i] ?? min(36, max(12, mb_strlen((string) $label) * 2 + 4));
            $xml .= '<col min="' . $index . '" max="' . $index . '" width="' . $width . '" customWidth="1"/>';
        }
        $xml .= '</cols><sheetData>';
        return $xml;
    }

    private static function xlsxColName(int $index): string
    {
        $name = '';
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $name = chr(65 + $mod) . $name;
            $index = intdiv($index - 1, 26);
        }
        return $name;
    }

    private static function xlsxText(string $value): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * 生成一行 XML
     * @param array $types 每列类型：s 字符串 / n 数字 / money 数字(两位小数样式)
     */
    private static function xlsxRowXml(int $rowNum, array $values, array $types, bool $isHeader): string
    {
        $xml = '<row r="' . $rowNum . '">';
        foreach ($values as $i => $value) {
            $ref = self::xlsxColName($i + 1) . $rowNum;
            $value = (string) $value;
            if ($isHeader) {
                $xml .= '<c r="' . $ref . '" s="1" t="inlineStr"><is><t xml:space="preserve">'
                    . self::xlsxText($value) . '</t></is></c>';
                continue;
            }
            $type = $types[$i] ?? 's';
            if ($value === '') {
                $xml .= '<c r="' . $ref . '"/>';
                continue;
            }
            if (($type === 'money' || $type === 'n') && is_numeric($value)) {
                $style = $type === 'money' ? ' s="2"' : '';
                $xml .= '<c r="' . $ref . '"' . $style . '><v>' . $value . '</v></c>';
            } else {
                $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">'
                    . self::xlsxText($value) . '</t></is></c>';
            }
        }
        $xml .= '</row>';
        return $xml;
    }

    private static function buildXlsxWorkbook(string $absPath, string $sheet1Tmp, ?string $sheet2Tmp, bool $hasSummary): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($absPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('无法创建 XLSX 文件');
        }

        $sheetsXml = '<sheet name="明细" sheetId="1" r:id="rId1"/>';
        $wbRels = '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>';
        $overrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $styleRel = '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        if ($hasSummary && $sheet2Tmp !== null) {
            $sheetsXml .= '<sheet name="汇总" sheetId="2" r:id="rId2"/>';
            $wbRels .= '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>';
            $overrides .= '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $zip->addFile($sheet2Tmp, 'xl/worksheets/sheet2.xml');
        }
        $wbRels .= $styleRel;

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . $overrides
            . '</Types>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheetsXml . '</sheets></workbook>';

        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $wbRels . '</Relationships>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '</fonts>'
            . '<fills count="3">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEDF3FF"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1">'
            . '<alignment horizontal="center" vertical="center"/></xf>'
            . '<xf numFmtId="2" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/styles.xml', $styles);
        $zip->addFile($sheet1Tmp, 'xl/worksheets/sheet1.xml');

        if (!$zip->close()) {
            throw new RuntimeException('写入 XLSX 文件失败');
        }
    }

    public static function exportDir(): string
    {
        return rtrim(root_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'export';
    }

    /** 按 chunk 批量取产品 / 管理员 / 跟进人 / 最后操作人 */
    private static function buildChunkContext(array $rows, int $masked, bool $canRevealIdcard, array $channelMap, array $salesMap): array
    {
        $orderIds = [];
        $productIds = [];
        $adminIds = [];
        foreach ($rows as $r) {
            $orderIds[] = (int) $r['id'];
            $productIds[] = (int) $r['product_id'];
            if (!empty($r['promo_user_id'])) {
                $adminIds[] = (int) $r['promo_user_id'];
            }
            if (!empty($r['service_admin_id'])) {
                $adminIds[] = (int) $r['service_admin_id'];
            }
        }
        $productMap = [];
        if ($productIds !== []) {
            foreach (Db::name('products')
                ->whereIn('id', array_values(array_unique($productIds)))
                ->field('id, title, product_type, operator, supported_operators, channel_id, channel_product_code')
                ->select()->toArray() as $p) {
                $productMap[(int) $p['id']] = $p;
            }
        }

        $assigneeRaw = [];
        if ($orderIds !== []) {
            $latest = Db::name('order_follow_runs')
                ->whereIn('order_id', $orderIds)
                ->whereNotNull('assignee_id')
                ->field('order_id, MAX(id) AS max_id')
                ->group('order_id')
                ->select()->toArray();
            if ($latest !== []) {
                $latestIds = array_column($latest, 'max_id');
                $runs = Db::name('order_follow_runs')
                    ->whereIn('id', $latestIds)
                    ->field('id, order_id, assignee_id')
                    ->select()->toArray();
                $assigneeByRun = [];
                foreach ($runs as $run) {
                    $aid = (int) ($run['assignee_id'] ?? 0);
                    $assigneeByRun[(int) $run['id']] = $aid;
                    if ($aid > 0) {
                        $adminIds[] = $aid;
                    }
                }
                foreach ($latest as $row) {
                    $aid = $assigneeByRun[(int) $row['max_id']] ?? 0;
                    if ($aid > 0) {
                        $assigneeRaw[(int) $row['order_id']] = $aid;
                    }
                }
            }
        }

        // 最后操作人
        $operatorRaw = [];
        if ($orderIds !== []) {
            $latestEvents = Db::name('order_events')
                ->whereIn('order_id', $orderIds)
                ->field('order_id, MAX(id) AS max_id')
                ->group('order_id')
                ->select()->toArray();
            if ($latestEvents !== []) {
                $eventIds = array_column($latestEvents, 'max_id');
                $events = Db::name('order_events')
                    ->whereIn('id', $eventIds)
                    ->field('id, order_id, operator')
                    ->select()->toArray();
                $operatorByEvent = [];
                foreach ($events as $ev) {
                    $operatorByEvent[(int) $ev['id']] = $ev;
                }
                foreach ($latestEvents as $row) {
                    $ev = $operatorByEvent[(int) $row['max_id']] ?? null;
                    if ($ev) {
                        $operatorRaw[(int) $row['order_id']] = $ev;
                    }
                }
            }
        }

        $adminMap = [];
        if ($adminIds !== []) {
            foreach (Db::name('admins')
                ->whereIn('id', array_values(array_unique($adminIds)))
                ->field('id, username, name')
                ->select()->toArray() as $a) {
                $adminMap[(int) $a['id']] = (string) (($a['name'] ?? '') !== '' ? $a['name'] : ($a['username'] ?? ''));
            }
        }

        $systemLabels = [
            'system' => '系统', 'auto' => '系统自动', 'h5' => '客户（H5）',
            'pay' => '支付回调', 'callback' => '上游回调', 'cron' => '定时任务',
            'logistics' => '物流订阅',
        ];
        $operatorNames = [];
        foreach ($operatorRaw as $ev) {
            $operator = (string) ($ev['operator'] ?? '');
            if ($operator !== '' && !isset($systemLabels[strtolower($operator)])) {
                $operatorNames[$operator] = true;
            }
        }
        $adminByUsername = [];
        if ($operatorNames !== []) {
            foreach (Db::name('admins')
                ->whereIn('username', array_keys($operatorNames))
                ->field('username, name')
                ->select()->toArray() as $a) {
                $adminByUsername[(string) $a['username']] = (string) ($a['name'] ?? '');
            }
        }
        $lastOperatorMap = [];
        foreach ($operatorRaw as $oid => $ev) {
            $operator = (string) ($ev['operator'] ?? '');
            $lower = strtolower($operator);
            if (isset($systemLabels[$lower])) {
                $lastOperatorMap[$oid] = $systemLabels[$lower];
            } elseif (isset($adminByUsername[$operator]) && $adminByUsername[$operator] !== '') {
                $lastOperatorMap[$oid] = $adminByUsername[$operator];
            } elseif ($operator !== '') {
                $lastOperatorMap[$oid] = $operator;
            }
        }

        return [
            'masked'           => $masked,
            'can_reveal_idcard' => $canRevealIdcard,
            'products'         => $productMap,
            'admins'           => $adminMap,
            'channels'         => $channelMap,
            'sales'            => $salesMap,
            'assignees'        => $assigneeRaw,
            'last_operators'   => $lastOperatorMap,
        ];
    }

    private static function columnValue(string $key, array $r, array $ctx): string
    {
        $masked = (int) $ctx['masked'] === 1;
        $snapshot = self::snapshotOf($r);
        $pid = (int) ($r['product_id'] ?? 0);
        $product = $ctx['products'][$pid] ?? null;
        $cid = (int) ($r['channel_id'] ?? 0);

        switch ($key) {
            case 'order_no':
                return (string) ($r['order_no'] ?? '');
            case 'api_order_id':
                return (string) ($r['api_order_id'] ?? '');
            case 'order_source_text':
                return ((string) ($r['order_source'] ?? 'h5')) === 'api' ? 'API' : 'C端';
            case 'order_id':
                return (string) ($r['id'] ?? '');
            case 'channel_order_no':
                return (string) ($r['channel_order_no'] ?? '');
            case 'status_text':
                return OrderService::STATUS_LABELS[(int) ($r['status'] ?? 0)] ?? '';
            case 'push_status_text':
                return [0 => '未推送', 1 => '已推送', 2 => '推送失败'][(int) ($r['push_status'] ?? 0)] ?? '';
            case 'push_count':
                return (string) ($r['push_count'] ?? '0');
            case 'upstream_status_text':
                return (string) ($r['upstream_status_text'] ?? '');
            case 'reject_reason':
                return (string) ($r['reject_reason'] ?? '');
            case 'archived_text':
                return !empty($r['archived_at']) ? '已归档' : '未归档';
            case 'archived_at':
                return (string) ($r['archived_at'] ?? '');
            case 'archive_reason':
                return (string) ($r['archive_reason'] ?? '');
            case 'created_at':
                return (string) ($r['created_at'] ?? '');
            case 'pay_time':
                return (string) ($r['pay_time'] ?? '');
            case 'submitted_at':
                return (string) ($r['submitted_at'] ?? '');
            case 'completed_at':
                return (string) ($r['completed_at'] ?? '');
            case 'updated_at':
                return (string) ($r['updated_at'] ?? '');
            case 'activation_time':
                return (string) ($r['activation_time'] ?? '');
            case 'create_ip':
                return (string) ($r['create_ip'] ?? '');
            case 'receiver_name':
                $v = (string) ($r['receiver_name'] ?? '');
                return $masked ? self::maskName($v) : $v;
            case 'receiver_phone':
                $v = (string) ($r['receiver_phone'] ?? '');
                return $masked ? self::maskPhone($v) : $v;
            case 'receiver_idcard':
                return self::idcardValue($r, $masked, (bool) $ctx['can_reveal_idcard']);
            case 'receiver_region':
                return (string) ($r['receiver_province'] ?? '') . (string) ($r['receiver_city'] ?? '')
                    . (string) ($r['receiver_district'] ?? '');
            case 'receiver_address':
                $v = (string) ($r['receiver_address'] ?? '');
                return $masked ? self::maskAddress($v) : $v;
            case 'product_id':
                return (string) ($r['product_id'] ?? '');
            case 'product_title':
                return (string) ($snapshot['title'] ?? $product['title'] ?? '');
            case 'spec_name':
                return (string) ($snapshot['spec_name'] ?? $r['spec_name'] ?? '');
            case 'product_type':
                $type = (string) ($product['product_type'] ?? $snapshot['product_type'] ?? '');
                return $type !== '' ? ProductType::label($type) : '';
            case 'operator':
                if ($product && !empty($product['operator'])) {
                    return ProductType::OPERATORS[(string) $product['operator']] ?? (string) $product['operator'];
                }
                if ($product && !empty($product['supported_operators'])) {
                    $txt = ProductType::operatorsText($product['supported_operators']);
                    if ($txt !== '') {
                        return $txt;
                    }
                }
                $op = (string) ($snapshot['operator'] ?? '');
                return $op !== '' ? (ProductType::OPERATORS[$op] ?? $op) : '';
            case 'channel_id':
                return $r['channel_id'] === null ? '' : (string) $r['channel_id'];
            case 'channel_name':
                if ($cid > 0) {
                    return $ctx['channels'][$cid] ?? ('渠道 #' . $cid);
                }
                return '本地';
            case 'channel_product_code':
                return (string) ($product['channel_product_code'] ?? $snapshot['channel_product_code'] ?? '');
            case 'promo_user_id':
                return $r['promo_user_id'] === null ? '' : (string) $r['promo_user_id'];
            case 'promo_user_name':
                $v = (string) ($r['promo_user_name'] ?? '');
                if ($v !== '') {
                    return $v;
                }
                $uid = (int) ($r['promo_user_id'] ?? 0);
                if ($uid > 0) {
                    return $ctx['admins'][$uid] ?? ('管理员 #' . $uid);
                }
                return '';
            case 'promo_channel_id':
                return $r['promo_channel_id'] === null ? '' : (string) $r['promo_channel_id'];
            case 'promo_channel_name':
                $v = (string) ($r['promo_channel_name'] ?? '');
                if ($v !== '') {
                    return $v;
                }
                $scid = (int) ($r['promo_channel_id'] ?? 0);
                if ($scid > 0) {
                    return $ctx['sales'][$scid] ?? ('销售渠道 #' . $scid);
                }
                return '';
            case 'source':
                return (string) ($r['source'] ?? '');
            case 'service_admin_name':
                $v = (string) ($r['service_admin_name'] ?? '');
                if ($v !== '') {
                    return $v;
                }
                $sid = (int) ($r['service_admin_id'] ?? 0);
                return $sid > 0 ? ($ctx['admins'][$sid] ?? ('管理员 #' . $sid)) : '';
            case 'select_number':
                return (string) ($r['select_number'] ?? '');
            case 'ship_status_text':
                return [1 => '未发货', 2 => '已发货', 3 => '已签收'][(int) ($r['ship_status'] ?? 0)] ?? '';
            case 'active_status_text':
                return [1 => '未激活', 2 => '已激活'][(int) ($r['active_status'] ?? 0)] ?? '';
            case 'charge_status_text':
                return [1 => '未充值', 2 => '已充值'][(int) ($r['charge_status'] ?? 0)] ?? '';
            case 'express_company':
                return (string) ($r['express_company'] ?? '');
            case 'express_no':
                return (string) ($r['express_no'] ?? '');
            case 'iccid':
                return (string) ($r['iccid'] ?? '');
            case 'device_no':
                return (string) ($r['device_no'] ?? '');
            case 'financial_status_text':
                return $r['financial_status'] !== null
                    ? (OrderService::FINANCIAL_STATUS_LABELS[(int) $r['financial_status']] ?? '')
                    : '';
            case 'financial_reason':
                return (string) ($r['financial_reason'] ?? '');
            case 'recharge_amount':
                return $r['recharge_amount'] === null ? '' : number_format((float) $r['recharge_amount'], 2, '.', '');
            case 'commission':
                return $r['commission'] === null ? '' : number_format((float) $r['commission'], 2, '.', '');
            case 'rebate_type_text':
                return [1 => '月返', 2 => '秒返'][(int) ($r['rebate_type'] ?? 0)] ?? '本地';
            case 'pay_status_text':
                return PayService::STATUS_LABELS[(int) ($r['pay_status'] ?? 0)] ?? '';
            case 'pay_amount':
                return number_format((float) ($r['pay_amount'] ?? 0), 2, '.', '');
            case 'pay_method_text':
                return PayService::methodLabel((string) ($r['pay_method'] ?? ''));
            case 'pay_transaction_id':
                return (string) ($r['pay_transaction_id'] ?? '');
            case 'refund_state_text':
                return [0 => '未退款', 1 => '退款处理中', 2 => '已退款'][(int) ($r['refund_state'] ?? 0)] ?? '';
            case 'admin_note':
                return (string) ($r['admin_note'] ?? '');
            case 'follow_assignee':
                $aid = (int) ($ctx['assignees'][(int) ($r['id'] ?? 0)] ?? 0);
                if ($aid <= 0) {
                    return '';
                }
                return $ctx['admins'][$aid] ?? ('管理员 #' . $aid);
            case 'last_operator':
                return $ctx['last_operators'][(int) ($r['id'] ?? 0)] ?? '';
            default:
                return '';
        }
    }

    private static function snapshotOf(array $r): array
    {
        $raw = $r['product_snapshot'] ?? null;
        if (is_array($raw)) {
            return $raw;
        }
        if (!empty($raw)) {
            $decoded = json_decode((string) $raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    private static function idcardValue(array $r, bool $masked, bool $canReveal): string
    {
        if (empty($r['receiver_idcard_cipher'])) {
            return '';
        }
        try {
            $plain = Crypto::decryptIdcard((string) $r['receiver_idcard_cipher']);
        } catch (\Throwable) {
            return '***';
        }
        if (!$masked && $canReveal) {
            return $plain;
        }
        return mask_idcard($plain);
    }

    public static function maskName(string $name): string
    {
        $len = mb_strlen($name);
        if ($len === 0) {
            return '';
        }
        if ($len === 1) {
            return '*';
        }
        return mb_substr($name, 0, 1) . str_repeat('*', $len - 1);
    }

    public static function maskPhone(string $phone): string
    {
        $len = strlen($phone);
        if ($len === 0) {
            return '';
        }
        if ($len >= 8) {
            return substr($phone, 0, 3) . '****' . substr($phone, -4);
        }
        if ($len <= 2) {
            return str_repeat('*', $len);
        }
        return substr($phone, 0, 1) . str_repeat('*', $len - 2) . substr($phone, -1);
    }

    public static function maskAddress(string $address): string
    {
        $len = mb_strlen($address);
        if ($len === 0) {
            return '';
        }
        if ($len <= 2) {
            return mb_substr($address, 0, 1) . str_repeat('*', max(1, $len - 1));
        }
        return mb_substr($address, 0, 3) . '****';
    }

    private static function accumulateSummary(array &$summary, string $dim, array $r, array $ctx, string $timeField): void
    {
        $key = '';
        $label = '';
        switch ($dim) {
            case 'promo_user':
                $id = (int) ($r['promo_user_id'] ?? 0);
                $key = (string) $id;
                $label = $id > 0
                    ? ((string) (($r['promo_user_name'] ?? '') !== '' ? $r['promo_user_name'] : ($ctx['admins'][$id] ?? ('管理员 #' . $id))) . ' #' . $id)
                    : '未归属';
                break;
            case 'promo_channel':
                $id = (int) ($r['promo_channel_id'] ?? 0);
                $key = (string) $id;
                $name = (string) ($r['promo_channel_name'] ?? '');
                if ($name === '' && $id > 0) {
                    $name = $ctx['sales'][$id] ?? ('销售渠道 #' . $id);
                }
                $label = $id > 0 ? ($name . ' #' . $id) : '未归属';
                break;
            case 'channel':
                $id = (int) ($r['channel_id'] ?? 0);
                $key = (string) $id;
                $label = $id > 0 ? (($ctx['channels'][$id] ?? ('渠道 #' . $id)) . ' #' . $id) : '本地';
                break;
            case 'service_admin':
                $id = (int) ($r['service_admin_id'] ?? 0);
                $key = (string) $id;
                $name = (string) ($r['service_admin_name'] ?? '');
                if ($name === '' && $id > 0) {
                    $name = $ctx['admins'][$id] ?? ('管理员 #' . $id);
                }
                $label = $id > 0 ? ($name . ' #' . $id) : '未分配';
                break;
            case 'product':
                $id = (int) ($r['product_id'] ?? 0);
                $key = (string) $id;
                $snapshot = self::snapshotOf($r);
                $name = (string) ($snapshot['title'] ?? $ctx['products'][$id]['title'] ?? '');
                $label = ($name !== '' ? $name : '已删除产品') . ' #' . $id;
                break;
            case 'status':
                $st = (int) ($r['status'] ?? 0);
                $key = (string) $st;
                $label = OrderService::STATUS_LABELS[$st] ?? (string) $st;
                break;
            case 'date':
                $raw = (string) ($r[$timeField] ?? '');
                $key = $raw !== '' ? substr($raw, 0, 10) : '';
                $label = $key !== '' ? $key : '无时间';
                break;
            default:
                return;
        }
        if (!isset($summary[$key])) {
            $summary[$key] = [
                'label' => $label, 'orders' => 0, 'paid' => 0, 'completed' => 0,
                'pay_amount' => 0.0, 'commission' => 0.0,
            ];
        }
        $st = (int) ($r['status'] ?? 0);
        $paySt = (int) ($r['pay_status'] ?? 0);
        $summary[$key]['orders']++;
        if ($paySt === 1) {
            $summary[$key]['paid']++;
            $summary[$key]['pay_amount'] += (float) ($r['pay_amount'] ?? 0);
            if (!in_array($st, OrderService::COMMISSION_EXCLUDE_STATUS, true)) {
                $summary[$key]['commission'] += (float) ($r['commission'] ?? 0);
            }
        }
        if ($st === 3) {
            $summary[$key]['completed']++;
        }
    }

    private static function sortSummary(array $summary, string $dim): array
    {
        $rows = array_values($summary);
        if ($dim === 'date') {
            usort($rows, static fn($a, $b): int => strcmp((string) $a['label'], (string) $b['label']));
        } else {
            usort($rows, static function ($a, $b): int {
                return ($b['orders'] <=> $a['orders']) ?: strcmp((string) $a['label'], (string) $b['label']);
            });
        }
        return $rows;
    }

    private static function csvLine(array $cells): string
    {
        return implode(',', array_map(static function ($v): string {
            $v = (string) $v;
            if (preg_match('/^[=+\-@\t\r]/', $v)) {
                $v = "'" . $v;
            }
            return preg_match('/[",\n\r]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
        }, $cells)) . "\n";
    }
}
