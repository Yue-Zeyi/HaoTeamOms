<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\ImageGc;
use app\service\ImageStore;
use app\service\OrderPhotoService;
use app\service\OrderService;
use app\service\FieldPermission;
use app\service\product\ProductSpecService;
use app\service\ProductType;
use app\service\Rbac;
use app\service\DataScope;
use app\service\SettingService;
use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\http\ChannelHttpException;
use app\service\Crypto;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;
use think\Request;

/**
 * 后台订单管理：列表 / 详情 / 人工操作 / 推送上游 / 重传照片
 */
class Order extends BaseController
{
    /** GET /admin/order/list 分页 + 多维筛选 + 状态角标 */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.view')) {
            return $deny;
        }
        $adminId = (int) $request->adminId;
        if (!FieldPermission::canOrderFinance($adminId)
            && (trim((string) $request->get('financialStatus', '')) !== ''
                || trim((string) $request->get('payMethod', '')) !== ''
                || trim((string) $request->get('payStatus', '')) !== ''
                || trim((string) $request->get('payTxnId', '')) !== ''
                || trim((string) $request->get('payKind', '')) !== '')) {
            return json_fail(403, '没有查看订单财务信息的权限');
        }

        $query = Db::name('orders');
        // 数据范围：无 order.view.all 时只看自己推广的订单
        DataScope::applyOrder($query, $request);
        $archived = (string) $request->get('archived', '0');
        $this->applyArchiveFilter($query, $archived);
        $orderSource = trim((string) $request->get('orderSource', ''));
        if (in_array($orderSource, ['h5', 'api'], true)) {
            $query->where('order_source', $orderSource);
        }

        // 独立字段精确/模糊筛选（支持多条件 AND 组合，互不干扰）
        $textFilters = [
            'channelOrderNo'  => ['channel_order_no', 'like'],
            'apiOrderId'      => ['api_order_id', 'like'],
            'receiverPhone'   => ['receiver_phone', '='],
            'selectNumber'    => ['select_number', '='],
            'receiverName'    => ['receiver_name', 'like'],
            'expressNo'       => ['express_no', 'like'],
            // 支付/备注类
            'noteKeyword'     => ['admin_note', 'like'],
            'payTxnId'        => ['pay_transaction_id', 'like'],
            'createIp'        => ['create_ip', 'like'],
        ];
        foreach ($textFilters as $param => [$field, $mode]) {
            $val = trim((string) $request->get($param, ''));
            if ($val === '') {
                continue;
            }
            if ($mode === '=') {
                $query->where($field, $val);
            } else {
                $query->whereLike($field, "%{$val}%");
            }
        }

        // 订单号 / ICCID：完整单号走等值匹配（命中唯一/普通索引），片段才用前缀通配。
        // 用户查单最常粘贴完整单号，等值查询在几十万单量下仍是毫秒级；模糊查询无法走索引。
        $fullOrderNo = trim((string) $request->get('orderNo', ''));
        if ($fullOrderNo !== '') {
            if (preg_match('/^\d{9,10}$/', $fullOrderNo)) {
                $query->where('order_no', $fullOrderNo);
            } else {
                $query->whereLike('order_no', "%{$fullOrderNo}%");
            }
        }
        $fullIccid = trim((string) $request->get('iccid', ''));
        if ($fullIccid !== '') {
            if (preg_match('/^\d{18,22}$/', $fullIccid)) {
                $query->where('iccid', $fullIccid);
            } else {
                $query->whereLike('iccid', "%{$fullIccid}%");
            }
        }

        // 身份证号：库里只存 HMAC 哈希，只能按完整 18 位号码做等值匹配（不支持掩码/后四位模糊查）
        $receiverIdcard = strtoupper((string) preg_replace('/\s+/', '', (string) $request->get('receiverIdcard', '')));
        if ($receiverIdcard !== '') {
            if (!preg_match('/^\d{17}[\dX]$/', $receiverIdcard)) {
                return json_fail(422, '身份证号格式不正确，请输入完整的 18 位号码');
            }
            $query->where('receiver_idcard_hash', Crypto::idcardHash($receiverIdcard));
        }

        /**
         * 地址关键词：跨省/市/区/详址模糊匹配
         *
         * 为什么单独处理而不是塞进 $textFilters：
         * 地址分散在 receiver_province / city / district / address 四个字段，
         * 用户搜「成都」时要能命中「四川省 成都市 武侯区」这种组合，
         * 单字段 LIKE 会漏。用 OR 包一层子查询，不影响其它 AND 条件。
         *
         * 用途：验证某个地区到底发不发货 —— 搜一下有没有该地的成功订单。
         */
        /**
         * 地址关键词：跨省/市/区/详址模糊匹配
         *
         * 两种匹配并行，覆盖用户两种输入习惯：
         *   1. 单字段命中：搜「成都」→ receiver_city LIKE '%成都%'
         *   2. 拼接命中：搜「成都市锦江区」→ 省市区分开存，单字段永远匹配不到，
         *      必须 CONCAT 成一个完整地址串再 LIKE
         *
         * 用途：验证某个地区到底发不发货 —— 搜一下有没有该地的订单。
         */
        $addressKeyword = trim((string) $request->get('addressKeyword', ''));
        if ($addressKeyword !== '') {
            $like = "%{$addressKeyword}%";
            $query->where(function ($q) use ($like) {
                // 单字段（省/市/区/详址各自包含关键词）
                $q->whereOr([
                    ['receiver_province', 'like', $like],
                    ['receiver_city', 'like', $like],
                    ['receiver_district', 'like', $like],
                    ['receiver_address', 'like', $like],
                ]);
                // 拼接串（支持「成都市锦江区」「四川省成都市锦江区天府大道」这类连续输入）
                // 省市区之间不加分隔符，与用户习惯的书写方式一致
                $q->whereOrRaw(
                    "CONCAT(IFNULL(receiver_province,''), IFNULL(receiver_city,''), "
                    . "IFNULL(receiver_district,''), IFNULL(receiver_address,'')) LIKE ?",
                    [$like]
                );
            });
        }
        // 兼容旧 keyword 参数（导出等场景）
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('order_no', "%{$keyword}%")
                    ->whereOr('channel_order_no', 'like', "%{$keyword}%")
                    ->whereOr('receiver_name', 'like', "%{$keyword}%")
                    ->whereOr('iccid', 'like', "%{$keyword}%");
            });
        }
        // 主状态不在这里立即过滤：先算「当前筛选下的各状态数量」，再对列表应用状态条件
        if ($request->get('pushStatus', '') !== '') {
            $query->where('push_status', (int) $request->get('pushStatus'));
        }
        if ($request->get('payStatus', '') !== '') {
            $query->where('pay_status', (int) $request->get('payStatus'));
        }
        // 支付口径：把「真实支付」和「免费单」拆开（免费单也是 pay_status=1）
        $payKind = trim((string) $request->get('payKind', ''));
        if ($payKind !== '') {
            match ($payKind) {
                'unpaid'   => $query->where('pay_status', 0),
                // paid 含免费单；需要只看真实支付时传 real_paid
                'paid'     => $query->where('pay_status', 1),
                'real_paid' => $query->where('pay_status', 1)->where('pay_amount', '>', 0),
                'free'     => $query->where('pay_status', 1)->where('pay_amount', '<=', 0),
                'refunded' => $query->where('pay_status', 2),
                'failed'   => $query->where('pay_status', 3),
                default    => null,
            };
        }
        // 支付方式：alipay / wxpay / free
        $payMethod = trim((string) $request->get('payMethod', ''));
        if ($payMethod !== '') {
            $query->where('pay_method', $payMethod);
        }
        if ($request->get('productId', '') !== '') {
            $query->where('product_id', (int) $request->get('productId'));
        }
        // 号码状态 / 财务状态 / 渠道 / 运营商 / 来源 / 处理人
        foreach (['numberStatus' => 'number_status', 'financialStatus' => 'financial_status',
                  'channelId' => 'channel_id', 'shipStatus' => 'ship_status',
                  'activeStatus' => 'active_status', 'chargeStatus' => 'charge_status'] as $param => $field) {
            $val = $request->get($param, '');
            if ($val !== '' && $val !== null) {
                $query->where($field, (int) $val);
            }
        }
        $operator = trim((string) $request->get('operator', ''));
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
        // 上游产品编码（模糊）
        $channelProductCode = trim((string) $request->get('channelProductCode', ''));
        if ($channelProductCode !== '') {
            $query->where('product_id', 'in', function ($q) use ($channelProductCode) {
                $q->name('products')->whereLike('channel_product_code', "%{$channelProductCode}%")->field('id');
            });
        }
        // 渠道备注（模糊）
        $channelNote = trim((string) $request->get('channelNote', ''));
        if ($channelNote !== '') {
            $query->where('product_id', 'in', function ($q) use ($channelNote) {
                $q->name('products')->whereLike('channel_note', "%{$channelNote}%")->field('id');
            });
        }
        // 订单来源筛选：推广用户（店铺码）或销售渠道（渠道码）
        $promoUserId = (int) $request->get('promoUserId', 0);
        if ($promoUserId > 0) {
            $query->where('promo_user_id', $promoUserId);
        }
        $promoChannelId = (int) $request->get('promoChannelId', 0);
        if ($promoChannelId > 0) {
            $query->where('promo_channel_id', $promoChannelId);
        } elseif ((string) $request->get('unmatched', '') === '1') {
            // 未匹配归因：有 source 但没有关联到渠道（链接写错或渠道已删）
            $query->whereNotNull('source')->whereNull('promo_channel_id');
        }
        // 产品类型（号卡/宽带）
        $productType = trim((string) $request->get('productType', ''));
        if ($productType !== '') {
            $query->where('product_id', 'in', function ($q) use ($productType) {
                $q->name('products')->where('product_type', $productType)->field('id');
            });
        }
        $source = trim((string) $request->get('source', ''));
        if ($source !== '') {
            $query->whereLike('source', "%{$source}%");
        }
        // 有/无异常原因
        $hasReject = (string) $request->get('hasReject', '');
        if ($hasReject === '1') {
            $query->where('reject_reason', 'not null')->where('reject_reason', '<>', '');
        } elseif ($hasReject === '0') {
            $query->where(function ($q) {
                $q->whereNull('reject_reason')->whereOr('reject_reason', '');
            });
        }
        // 客户关联状态
        $customerMatch = (string) $request->get('customerMatchStatus', '');
        if ($customerMatch === 'linked') {
            $query->where('customer_id', '>', 0);
        } elseif ($customerMatch === 'unmatched') {
            $query->where(function ($q) {
                $q->whereNull('customer_id')->whereOr('customer_id', 0);
            });
        } elseif (in_array($customerMatch, ['auto', 'link', 'manual', 'pending'], true)) {
            $query->where('customer_match_status', $customerMatch);
        }
        // 时间区间（下单时间 / 激活时间）
        foreach ([
            'createdAtStart' => ['created_at', '>=', ' 00:00:00'],
            'createdAtEnd'   => ['created_at', '<=', ' 23:59:59'],
            'activationStart'=> ['activation_time', '>=', ' 00:00:00'],
            'activationEnd'  => ['activation_time', '<=', ' 23:59:59'],
        ] as $param => [$field, $op, $suffix]) {
            $val = (string) $request->get($param, '');
            if ($val !== '') {
                $query->where($field, $op, $val . $suffix);
            }
        }

        // 各状态角标：保留其它筛选条件，只排除 status 本身，保证「点状态前」看到的是当前筛选结果的数量
        $badges = (clone $query)->group('status')->column('COUNT(*) AS n', 'status');

        if ($request->get('status', '') !== '') {
            $query->where('status', (int) $request->get('status'));
        }

        $page     = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 15)));

        $total = (clone $query)->count();
        $rows  = $query->order('id', 'desc')->page($page, $pageSize)
            ->field('id, order_no, product_id, spec_id, spec_name, spec_desc, channel_id, channel_order_no, product_snapshot,
                receiver_name, receiver_phone,
                receiver_idcard_cipher, receiver_idcard_hash,
                receiver_province, receiver_city, receiver_district, receiver_address,
                receiver_province_code, receiver_city_code, receiver_district_code,
                select_number, status, push_status, push_count, reject_reason, upstream_status_text,
                ship_status, active_status, charge_status,
                number_status, financial_status, financial_reason,
                express_company, express_no, iccid, device_no, activation_time, recharge_amount,
                commission, rebate_type, source, promo_channel_id, promo_channel_name,
                promo_user_id, promo_user_name, promo_user_code,
                customer_id, service_admin_id, service_admin_name,
                customer_match_status, customer_link_source, customer_phone_mismatch,
                attribution_conflict, customer_linked_at,
                admin_note, create_ip, create_ua,
                order_source, open_api_client_id, api_order_id,
                pay_status, pay_amount, pay_method, pay_transaction_id, pay_time,
                submitted_at, completed_at, archived_at, archived_by, archive_reason, created_at')
            ->select();

        // 同手机号 / 同身份证的历史下单数：整页批量聚合（最多两条 GROUP BY），不逐行 COUNT。
        // 计数同样套数据范围：没有 order.view.all 的账号只统计自己推广的订单，
        // 否则「共 N 单」本身就会泄露别人的订单存在。
        $phones = $hashes = [];
        foreach ($rows as $r) {
            $p = trim((string) ($r['receiver_phone'] ?? ''));
            if ($p !== '') {
                $phones[$p] = true;
            }
            $h = trim((string) ($r['receiver_idcard_hash'] ?? ''));
            if ($h !== '') {
                $hashes[$h] = true;
            }
        }
        $phoneCounts = $hashCounts = [];
        if ($phones !== []) {
            $cq = Db::name('orders')->whereIn('receiver_phone', array_keys($phones));
            DataScope::applyOrder($cq, $request);
            $this->applyArchiveFilter($cq, $archived);
            $phoneCounts = $cq->group('receiver_phone')->column('COUNT(*) AS n', 'receiver_phone');
        }
        if ($hashes !== []) {
            $cq = Db::name('orders')->whereIn('receiver_idcard_hash', array_keys($hashes));
            DataScope::applyOrder($cq, $request);
            $this->applyArchiveFilter($cq, $archived);
            $hashCounts = $cq->group('receiver_idcard_hash')->column('COUNT(*) AS n', 'receiver_idcard_hash');
        }

        // 物流订阅状态：整页按运单号批量查，避免逐行 N+1
        $rowArray = $rows->toArray();
        $logisticsMap = \app\service\logistics\ExpressSubscribeService::mapByExpressNos(
            array_map(static fn ($r) => (string) ($r['express_no'] ?? ''), $rowArray)
        );

        /**
         * 列表页所有关联数据一次性批量加载
         *
         * 早期实现每行单独查 products / channels / sales_channels / admins，
         * 50 条/页会产生上百次 SQL；这里改为整页映射，行内只做内存读取。
         */
        $productIds = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r['product_id'] ?? 0),
            $rowArray
        ))));
        $productMap = [];
        if ($productIds !== []) {
            $productRows = Db::name('products')->whereIn('id', $productIds)
                ->field('id, product_type, channel_id, channel_product_code, channel_note')
                ->select()->toArray();
            foreach ($productRows as $productRow) {
                $productMap[(int) $productRow['id']] = $productRow;
            }
        }

        $channelIds = array_values(array_unique(array_filter(array_map(
            static fn ($p) => (int) ($p['channel_id'] ?? 0),
            $productMap
        ))));
        $channelMap = $channelIds === [] ? [] : Db::name('channels')->whereIn('id', $channelIds)->column('name', 'id');

        $promoChannelIds = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r['promo_channel_id'] ?? 0),
            $rowArray
        ))));
        $promoChannelMap = $promoChannelIds === []
            ? []
            : Db::name('sales_channels')->whereIn('id', $promoChannelIds)->column('name', 'id');

        $promoUserIds = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r['promo_user_id'] ?? 0),
            $rowArray
        ))));
        $promoUserMap = $promoUserIds === [] ? [] : Db::name('admins')->whereIn('id', $promoUserIds)->column('name', 'id');

        $customerIds = array_values(array_unique(array_filter(array_map(
            static fn ($r) => (int) ($r['customer_id'] ?? 0),
            $rowArray
        ))));
        $customerMap = [];
        if ($customerIds !== []) {
            foreach (Db::name('customers')->whereIn('id', $customerIds)
                ->field('id,name,primary_phone,external_userid')->select()->toArray() as $custRow) {
                $customerMap[(int) $custRow['id']] = $custRow;
            }
        }

        $list = $rows->each(function (&$row) use ($phoneCounts, $hashCounts, $logisticsMap, $productMap, $channelMap, $promoChannelMap, $promoUserMap, $customerMap) {
                $snapshot = is_string($row['product_snapshot']) ? (json_decode($row['product_snapshot'], true) ?: []) : [];
                $row['product_title']   = (string) ($snapshot['title'] ?? '');
                if (($row['spec_name'] ?? '') === '') {
                    $row['spec_name'] = (string) ($snapshot['spec_name'] ?? '');
                }
                if (($row['spec_desc'] ?? '') === '') {
                    $row['spec_desc'] = (string) ($snapshot['spec_desc'] ?? '');
                }
                // 产品类型：快照优先（历史订单可能没有，回查产品表）
                $prod = $productMap[(int) $row['product_id']] ?? [];
                $row['productType']     = (string) ($snapshot['product_type'] ?? '');
                if ($row['productType'] === '') {
                    $row['productType'] = (string) ($prod['product_type'] ?? 'sim');
                }
                $row['statusText']      = OrderService::STATUS_LABELS[(int) $row['status']] ?? '';
                $row['numberText']      = $row['number_status'] !== null ? (OrderService::NUMBER_STATUS_LABELS[(int) $row['number_status']] ?? '') : '';
                $row['financialText']   = $row['financial_status'] !== null ? (OrderService::FINANCIAL_STATUS_LABELS[(int) $row['financial_status']] ?? '') : '';
                $row['pushText']        = [0 => '未推送', 1 => '已推送', 2 => '推送失败'][(int) $row['push_status']] ?? '';
                $row['shipText']        = [1 => '未发货', 2 => '已发货', 3 => '已签收'][(int) ($row['ship_status'] ?? 0)] ?? '';
                $row['activeText']      = [1 => '未激活', 2 => '已激活'][(int) ($row['active_status'] ?? 0)] ?? '';
                $row['chargeText']      = [1 => '未充值', 2 => '已充值'][(int) ($row['charge_status'] ?? 0)] ?? '';
                $row['idcardAge']       = $this->calcAge($row);
                // 产品渠道信息（整页已批量加载）
                $channelId = (int) ($prod['channel_id'] ?? 0);
                $specCode = trim((string) ($snapshot['spec_upstream_code'] ?? ''));
                $row['channelProductCode'] = $specCode !== ''
                    ? $specCode
                    : (string) ($prod['channel_product_code'] ?? '');
                $row['channelNote']        = (string) ($prod['channel_note'] ?? '');
                $row['channelName']        = $channelId > 0 ? (string) ($channelMap[$channelId] ?? '') : '';
                $row['rebateText']      = [1 => '月返', 2 => '秒返'][(int) ($row['rebate_type'] ?? 0)] ?? '';
                // 运营商 + 产品类型（订单「产品类型」列显示「移动/号卡」或「移动 / 联通 / 电信/设备」）
                $opMap = ProductType::OPERATORS;
                $isDevice = ProductType::isDevice((string) $row['productType']);
                $opKey = (string) ($snapshot['operator'] ?? '');
                $row['operator']     = $opKey;
                $row['operatorText'] = $isDevice
                    ? ProductType::operatorsText($snapshot['supported_operators'] ?? [])
                    : ($opMap[$opKey] ?? '');
                $row['typeText']     = ProductType::label((string) $row['productType']);
                $row['productTypeText'] = $isDevice
                    ? $row['typeText']
                    : (($row['operatorText'] !== '' ? $row['operatorText'] : '')
                        . ($row['operatorText'] !== '' ? '/' : '') . $row['typeText']);
                // 销售渠道：优先用下单时快照（渠道改名不影响历史），为空则取当前名
                $row['promoChannelId']   = $row['promo_channel_id'] !== null ? (int) $row['promo_channel_id'] : null;
                $row['promoChannelName'] = (string) ($row['promo_channel_name'] ?? '');
                if ($row['promoChannelName'] === '' && $row['promoChannelId']) {
                    $row['promoChannelName'] = (string) ($promoChannelMap[$row['promoChannelId']] ?? '');
                }

                // 推广用户（业绩归属，店铺维度）：快照优先，缺失则回查
                $row['promoUserId']   = $row['promo_user_id'] !== null ? (int) $row['promo_user_id'] : null;
                $row['promoUserName'] = (string) ($row['promo_user_name'] ?? '');
                if ($row['promoUserName'] === '' && $row['promoUserId']) {
                    $row['promoUserName'] = (string) ($promoUserMap[$row['promoUserId']] ?? '');
                }
                $row['promoUserCode'] = (string) ($row['promo_user_code'] ?? '');
                // 客户档案（企微客户 / 手机号匹配）
                $cust = $customerMap[(int) ($row['customer_id'] ?? 0)] ?? null;
                $row['customerName'] = $cust ? (string) ($cust['name'] ?? '') : '';
                $row['customerPrimaryPhone'] = $cust ? (string) ($cust['primary_phone'] ?? '') : '';
                // 渠道维度（/c/{channel}）另行展示，前端分别着色
                $row['receiverIdcard']  = $this->maskIdcard($row);
                // 同手机号 / 同身份证的下单数（点击可查看关联订单）
                $row['phoneOrderCount']  = (int) ($phoneCounts[(string) $row['receiver_phone']] ?? 0);
                $row['idcardOrderCount'] = (int) ($hashCounts[(string) ($row['receiver_idcard_hash'] ?? '')] ?? 0);
                // 密文与哈希不出接口（前端用不到，避免无谓扩散）
                unset($row['receiver_idcard_cipher'], $row['receiver_idcard_hash']);
                // 支付信息（免费单：已支付 + 0 + 免费）
                $row['payText']     = \app\service\pay\PayService::STATUS_LABELS[(int) ($row['pay_status'] ?? 0)] ?? '';
                $row['payMethodText'] = \app\service\pay\PayService::methodLabel((string) ($row['pay_method'] ?? ''));
                $row['orderSource'] = (string) ($row['order_source'] ?? 'h5');
                $row['orderSourceText'] = $row['orderSource'] === 'api' ? 'API' : 'C端';
                $row['apiOrderId'] = (string) ($row['api_order_id'] ?? '');
                $sub = $logisticsMap[(string) ($row['express_no'] ?? '')] ?? null;
                $row['logisticsStatus']      = (string) ($sub['logistics_status'] ?? '');
                $row['logisticsSubStatus']   = (string) ($sub['sub_status'] ?? '');
                $row['logisticsStatusText']  = (string) ($sub['statusText'] ?? '');
                $row['logisticsStatusColor'] = (string) ($sub['statusColor'] ?? '');
                $row['logisticsUpdatedAt']   = (string) ($sub['updatedAt'] ?? '');
                $row['logisticsSubscribed']  = $sub !== null && (int) ($sub['status'] ?? 0) === 1;
                unset($row['product_snapshot']);
                return $row;
            });
        $adminId = (int) $request->adminId;
        $list = $list->each(function (&$row) use ($adminId) {
            FieldPermission::sanitizeOrderPayload($row, $adminId);
            return $row;
        });

        return json_ok([
            'list'     => $list,
            'total'    => $total,
            'page'     => $page,
            'pageSize' => $pageSize,
            'badges'   => [
                1 => $badges[1] ?? 0, 2 => $badges[2] ?? 0, 3 => $badges[3] ?? 0,
                4 => $badges[4] ?? 0, 5 => $badges[5] ?? 0,
            ],
        ]);
    }

    /**
     * GET /admin/order/newAlerts 新订单提醒（右下角卡片轮询）
     *
     * afterId=0 只返回当前可见的最大订单 ID 作为基线，不返回历史订单；
     * 之后只返回该用户有权限看到的新订单（数据范围与列表一致）。
     */
    public function newAlerts(Request $request)
    {
        if (!Rbac::can((int) $request->adminId, 'order.view')) {
            return json_ok(['items' => [], 'lastId' => 0]);
        }

        $maxQuery = Db::name('orders');
        DataScope::applyOrder($maxQuery, $request);
        $maxQuery->whereNull('archived_at');
        $maxVisible = (int) $maxQuery->max('id');

        $afterId = (int) $request->get('afterId', 0);
        if ($afterId === 0) {
            return json_ok(['items' => [], 'lastId' => $maxVisible]);
        }
        // -1 用于「基线时没有任何订单」的场景：显式查询最近订单
        if ($afterId < 0) {
            $afterId = -1;
        }

        // 只提醒最近 10 分钟内的单，避免长时间未打开后台后补弹一堆历史单
        $recent = date('Y-m-d H:i:s', time() - 600);
        $query = Db::name('orders')->alias('o')
            ->leftJoin('products p', 'p.id = o.product_id')
            ->field('o.id,o.order_no,o.product_id,o.product_snapshot,o.receiver_name,o.receiver_phone,o.push_status,o.push_count,o.created_at,p.title AS product_title,p.cover_img AS cover_img')
            ->where('o.id', '>', $afterId)
            ->where('o.created_at', '>=', $recent)
            ->whereNull('o.archived_at')
            ->order('o.id', 'asc')
            ->limit(5);
        if (!DataScope::orderAll($request)) {
            $query->where('o.promo_user_id', (int) $request->adminId);
        }
        $rows = $query->select()->toArray();

        $items = [];
        foreach ($rows as $row) {
            $snapshot = [];
            if (!empty($row['product_snapshot'])) {
                $snapshot = is_array($row['product_snapshot'])
                    ? $row['product_snapshot']
                    : (json_decode((string) $row['product_snapshot'], true) ?: []);
            }
            $pushStatus = (int) ($row['push_status'] ?? 0);
            $pushCount = (int) ($row['push_count'] ?? 0);
            $pushText = [0 => '未推送', 1 => '已推送', 2 => '推送失败'][$pushStatus] ?? '未推送';
            if ($pushStatus === 1 && $pushCount > 1) {
                $pushText .= ' ×' . $pushCount;
            }
            $items[] = [
                'id'             => (int) $row['id'],
                'order_no'       => (string) $row['order_no'],
                'product_id'     => (int) $row['product_id'],
                'product_title'  => (string) ($row['product_title'] ?: ($snapshot['title'] ?? '')),
                'cover_img'      => ImageStore::url((string) ($row['cover_img'] ?? '')),
                'receiver_name'  => (string) $row['receiver_name'],
                'receiver_phone' => (string) $row['receiver_phone'],
                'push_status'    => $pushStatus,
                'push_count'     => $pushCount,
                'pushText'       => $pushText,
                'created_at'     => (string) $row['created_at'],
            ];
        }

        $lastId = $maxVisible;
        if (count($rows) >= 5) {
            $lastId = (int) end($rows)['id'];
        }

        return json_ok(['items' => $items, 'lastId' => $lastId]);
    }

    /** GET /admin/order/detail?id= 详情（含事件时间线/推送记录/照片） */
    public function detail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.view')) {
            return $deny;
        }
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $row = Db::name('orders')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '订单不存在');
        }

        // 销售渠道名称（快照优先，缺省取当前渠道名）
        if (empty($row['promo_channel_name']) && !empty($row['promo_channel_id'])) {
            $row['promo_channel_name'] = (string) (Db::name('sales_channels')->where('id', (int) $row['promo_channel_id'])->value('name') ?? '');
        }

        // 关联客户档案（详情页客户卡片）
        $row['customer'] = null;
        if (!empty($row['customer_id'])) {
            $cust = Db::name('customers')->where('id', (int) $row['customer_id'])
                ->field('id,name,avatar,gender,primary_phone,age,service_admin_id,source_type,status,last_order_at')
                ->find();
            if ($cust) {
                $row['customer'] = $cust;
            }
        }

        // 身份证：默认脱敏；显式 reveal=1 时解密明文并记录审计事件
        $reveal = (int) $request->get('reveal', 0) === 1;
        if ($reveal && empty($request->isSuper)
            && !\app\service\Rbac::can((int) $request->adminId, 'order.idcard.reveal')) {
            return json_fail(403, '没有查看身份证明文的权限');
        }
        $masked = '';
        if (!empty($row['receiver_idcard_cipher'])) {
            try {
                $plain  = Crypto::decryptIdcard($row['receiver_idcard_cipher']);
                $masked = mask_idcard($plain);
                if ($reveal) {
                    $row['receiver_idcard_plain'] = $plain;
                    // detail 里带上订单号：追查泄露时一眼能定位是哪一单（只记单号，不记明文）
                    OrderService::addEvent($id, 'manual', '后台查看身份证明文', [
                        'order_no' => (string) $row['order_no'],
                    ], (string) $request->adminName);
                }
            } catch (\Throwable) {
                // 密钥变更/密文损坏不能让整个订单详情 500
                $masked = '******（证件解密失败）';
                $row['idcard_error'] = 1;
            }
        }
        $row['receiver_idcard_masked'] = $masked;
        unset($row['receiver_idcard_cipher'], $row['receiver_idcard_hash']);

        $row['photos']        = is_string($row['photos']) ? (json_decode($row['photos'], true) ?: (object) []) : (object) [];
        // 材料照片走签名 URL（敏感影像不暴露直读地址）
        if (is_array($row['photos']) && $row['photos'] !== []) {
            $row['photos'] = \app\service\MediaGate::mapPhotos($row['photos']);
        }
        $row['product_snapshot'] = is_string($row['product_snapshot']) ? (json_decode($row['product_snapshot'], true) ?: (object) []) : (object) [];
        $detailSnapshot = is_array($row['product_snapshot']) ? $row['product_snapshot'] : [];
        if (($row['spec_name'] ?? '') === '') {
            $row['spec_name'] = (string) ($detailSnapshot['spec_name'] ?? '');
        }
        if (($row['spec_desc'] ?? '') === '') {
            $row['spec_desc'] = (string) ($detailSnapshot['spec_desc'] ?? '');
        }
        $row['statusText']    = OrderService::STATUS_LABELS[(int) $row['status']] ?? '';
        $row['numberText']    = $row['number_status'] !== null ? (OrderService::NUMBER_STATUS_LABELS[(int) $row['number_status']] ?? '') : '';
        $row['activeText']    = [1 => '未激活', 2 => '已激活'][(int) ($row['active_status'] ?? 0)] ?? '';
        $row['chargeText']    = [1 => '未充值', 2 => '已充值'][(int) ($row['charge_status'] ?? 0)] ?? '';
        $row['financialText'] = $row['financial_status'] !== null ? (OrderService::FINANCIAL_STATUS_LABELS[(int) $row['financial_status']] ?? '') : '';
        $row['payText']       = \app\service\pay\PayService::STATUS_LABELS[(int) ($row['pay_status'] ?? 0)] ?? '';
        $row['payMethodText'] = \app\service\pay\PayService::methodLabel((string) ($row['pay_method'] ?? ''));
        $row['archivedByName'] = (int) ($row['archived_by'] ?? 0) > 0
            ? (string) (Db::name('admins')->where('id', (int) $row['archived_by'])->value('name') ?: '')
            : '';

        // 上游渠道信息（详情抽屉展示用）
        $prod = Db::name('products')->where('id', (int) $row['product_id'])
            ->field('channel_id, channel_product_code, channel_note')->find();
        $row['channelName'] = !empty($row['channel_id'])
            ? (string) (Db::name('channels')->where('id', $row['channel_id'])->value('name') ?? '')
            : '';
        $detailSpecCode = trim((string) ($detailSnapshot['spec_upstream_code'] ?? ''));
        $row['channelProductCode'] = $detailSpecCode !== ''
            ? $detailSpecCode
            : (string) ($prod['channel_product_code'] ?? '');
        $row['channelNote'] = (string) ($prod['channel_note'] ?? '');
        $row['rebateText'] = [1 => '月返', 2 => '秒返'][(int) ($row['rebate_type'] ?? 0)] ?? '';
        $row['channelCapabilities'] = (int) ($row['channel_id'] ?? 0) > 0
            ? ChannelManager::capabilitiesOfChannel((int) $row['channel_id'])
            : [];

        // 材料照片要求 + 客户上传链接状态（不返回 token，避免详情接口扩散链接凭证）
        $row['photoRequirements'] = OrderPhotoService::requirements($row);
        $row['photoLinkExpiresAt'] = (string) ($row['photo_link_expires_at'] ?? '');
        $row['photoLinkActive'] = trim((string) ($row['photo_link_token'] ?? '')) !== ''
            && trim((string) ($row['photo_link_expires_at'] ?? '')) !== ''
            && strtotime((string) $row['photo_link_expires_at']) > time();
        unset($row['photo_link_token']);

        $events = Db::name('order_events')->where('order_id', $id)->order('id', 'desc')->select()->toArray();
        // 历史「编辑订单」事件没有存明细：从同次请求的审计日志补齐「改了什么」
        $events = $this->enrichLegacyEditEvents($events, $id);
        $pushes = Db::name('order_pushes')->where('order_id', $id)->order('id', 'desc')->select();

        /**
         * 上游回调记录（channel_logs.direction=2）
         *
         * 回调日志没有 order_id 列，按请求 JSON 里的订单号搜索：
         * 不同渠道字段名不同（outer_id / orderNo / customNo …），JSON_SEARCH
         * 能统一匹配到任意字符串值，避免为每个适配器写一套查询。
         * request 已经过 maskSensitive 脱敏，展示给运营是安全的。
         */
        $callbackLogs = Db::name('channel_logs')
            ->where('direction', 2)
            ->where('api_path', 'like', 'callback/%/order')
            ->whereRaw("JSON_SEARCH(`request`, 'one', ?) IS NOT NULL", [(string) $row['order_no']])
            ->order('id', 'desc')
            ->limit(30)
            ->select()
            ->each(function (&$log) {
                $log['request'] = is_string($log['request'] ?? null)
                    ? (json_decode($log['request'], true) ?: $log['request'])
                    : $log['request'];
                $log['response'] = is_string($log['response'] ?? null)
                    ? (json_decode($log['response'], true) ?: $log['response'])
                    : $log['response'];
                return $log;
            });

        $logistics = [];
        $expressNo = trim((string) ($row['express_no'] ?? ''));
        if ($expressNo !== '') {
            $map = \app\service\logistics\ExpressSubscribeService::mapByExpressNos([$expressNo]);
            $logistics = $map[$expressNo] ?? [];
        }

        $adminId = (int) $request->adminId;
        FieldPermission::sanitizeOrderPayload($row, $adminId);
        $eventsArr = is_array($events) ? $events : $events->toArray();
        $eventsArr = $this->sanitizeOrderEvents($eventsArr, $adminId);
        FieldPermission::sanitizeOrderPayload($eventsArr, $adminId);
        $pushes = $pushes->each(function (&$p) use ($adminId) {
            if (is_string($p['payload'] ?? null)) {
                $dec = json_decode($p['payload'], true);
                if (is_array($dec)) {
                    unset($dec['callback_url']);
                    FieldPermission::sanitizeOrderPayload($dec, $adminId);
                    FieldPermission::sanitizeUpstreamPayload($dec, $adminId);
                    $p['payload'] = json_encode($dec, JSON_UNESCAPED_UNICODE);
                }
            }
            return $p;
        });
        if (!FieldPermission::canUpstreamInfo($adminId)) {
            $callbackLogs = [];
        }
        return json_ok([
            'order' => $row,
            'events' => $eventsArr,
            'pushes' => $pushes,
            'callbackLogs' => $callbackLogs,
            'logistics' => $logistics,
        ]);
    }

    /**
     * GET /admin/order/related?id=&type=phone|idcard
     *
     * 列表里「手机号 / 身份证」后面的「N 单」点开看关联订单。
     * 关联条件从**当前订单**取（不接收手机号/身份证原文），避免这个接口被当成
     * 「按任意手机号查单」的入口；同时整套数据范围校验与列表一致。
     */
    public function related(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.view')) {
            return $deny;
        }
        $id   = (int) $request->get('id', 0);
        $type = (string) $request->get('type', 'phone');
        if ($id <= 0 || !in_array($type, ['phone', 'idcard'], true)) {
            return json_fail(422, '参数错误');
        }
        if (!DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权查看该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)
            ->field('id, receiver_phone, receiver_idcard_hash')->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }

        if ($type === 'idcard') {
            $hash = (string) ($order['receiver_idcard_hash'] ?? '');
            if ($hash === '') {
                return json_ok(['list' => [], 'total' => 0, 'page' => 1, 'pageSize' => 20, 'type' => $type]);
            }
            $query = Db::name('orders')->where('receiver_idcard_hash', $hash);
        } else {
            $query = Db::name('orders')->where('receiver_phone', (string) $order['receiver_phone']);
        }
        DataScope::applyOrder($query, $request);
        $this->applyArchiveFilter($query, (string) $request->get('archived', '0'));

        $page     = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('pageSize', 20)));
        $total    = (clone $query)->count();
        $list     = $query->order('id', 'desc')->page($page, $pageSize)
            ->field('id, order_no, product_snapshot, receiver_name,
                status, ship_status, active_status, commission,
                promo_user_name, promo_channel_name, created_at')
            ->select()
            ->each(function (&$row) use ($id) {
                $snap = is_string($row['product_snapshot']) ? (json_decode($row['product_snapshot'], true) ?: []) : [];
                $row['productTitle'] = (string) ($snap['title'] ?? '');
                $row['statusText']   = OrderService::STATUS_LABELS[(int) $row['status']] ?? '';
                $row['shipText']     = [1 => '未发货', 2 => '已发货', 3 => '已签收'][(int) ($row['ship_status'] ?? 0)] ?? '';
                $row['activeText']   = [1 => '未激活', 2 => '已激活'][(int) ($row['active_status'] ?? 0)] ?? '';
                // 前端高亮「当前这一单」，避免同一客户多单时看串
                $row['isCurrent']    = (int) $row['id'] === $id;
                unset($row['product_snapshot']);
                return $row;
            });
        $list = $list->each(function (&$row) use ($request) {
            FieldPermission::sanitizeOrderPayload($row, (int) $request->adminId);
            return $row;
        });

        return json_ok([
            'list'     => $list,
            'total'    => $total,
            'page'     => $page,
            'pageSize' => $pageSize,
            'type'     => $type,
        ]);
    }

    /** POST /admin/order/push 推送上游（首次或重推，可同时修改收件信息） */
    public function push(Request $request)
    {
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        if ((int) $order['status'] === 4) {
            return json_fail(422, '订单已失败，不可重提');
        }

        $newProductId = (int) $request->post('productId', 0);
        $product = null;
        $newSpecId = (int) $request->post('specId', 0);
        $newSpec = [];
        $switchProduct = $newProductId > 0 && $newProductId !== (int) ($order['product_id'] ?? 0);
        $specChanged = false;
        if ($newProductId > 0) {
            $product = Db::name('products')->where('id', $newProductId)->where('status', 1)->find();
            if (!$product) {
                return json_fail(422, '目标产品不存在或未上架');
            }
            if (empty($product['channel_product_code'])) {
                return json_fail(422, '该产品为纯本地产品，无法推送到上游');
            }
            if ((int) ($product['service_mode'] ?? 0) !== 0) {
                return json_fail(422, '跳转办理产品不能重提上游');
            }
            if ((int) ($product['source_type'] ?? 0) !== 2 || (int) ($product['channel_id'] ?? 0) <= 0) {
                return json_fail(422, '目标产品未关联上游渠道，无法重提');
            }
            $targetChannel = Db::name('channels')->where('id', (int) $product['channel_id'])->field('id,status')->find();
            if (!$targetChannel || (int) $targetChannel['status'] !== 1) {
                return json_fail(422, '目标产品所属上游渠道不存在或已停用');
            }
            // 同产品重提：未传新规格时保留订单原有规格，不做规格必填校验
            $specChanged = $newSpecId > 0 && $newSpecId !== (int) ($order['spec_id'] ?? 0);
            if ($switchProduct || $specChanged) {
                try {
                    $newSpec = ProductSpecService::findForOrder($newProductId, $newSpecId);
                } catch (RuntimeException $e) {
                    return json_fail(422, $e->getMessage());
                }
            }
        }
        // 切换产品/规格属于订单编辑能力，不能仅凭 order.push 权限修改订单产品归属
        if (($switchProduct || $specChanged) && !Rbac::can((int) $request->adminId, 'order.edit')) {
            return json_fail(403, '修改产品/规格需要订单编辑权限');
        }

        // 重提时允许修改收件信息：先校验并落本地，再提交上游。
        // 推送失败也不回滚这些资料修改（客户资料修正应保留，方便下次重试）。
        try {
            $receiver = $this->buildRepushReceiverUpdate($request, $order);
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }
        if ($receiver['update'] !== [] && !Rbac::can((int) $request->adminId, 'order.edit')) {
            return json_fail(403, '修改收件信息需要订单编辑权限');
        }
        $photoInput = (array) $request->post('photos', []);
        if ($photoInput !== [] && !Rbac::can((int) $request->adminId, 'order.resend_photo')) {
            return json_fail(403, '修改材料照片需要补传照片权限');
        }
        // 按本次目标产品校验/更新材料照片（无新 token 时只校验现有照片是否齐全）
        $targetProduct = $product ?: (Db::name('products')->where('id', (int) $order['product_id'])->find() ?: []);
        if ($targetProduct !== []) {
            $effProvince = (string) ($receiver['update']['receiver_province'] ?? $order['receiver_province'] ?? '');
            $effCity = (string) ($receiver['update']['receiver_city'] ?? $order['receiver_city'] ?? '');
            try {
                OrderService::checkRegion($targetProduct, $effProvince, $effCity);
                if (!ProductType::isDevice((string) ($targetProduct['product_type'] ?? ''))) {
                    $cipher = (string) ($receiver['update']['receiver_idcard_cipher'] ?? $order['receiver_idcard_cipher'] ?? '');
                    if ($cipher !== '') {
                        OrderService::checkAge($targetProduct, Crypto::decryptIdcard($cipher));
                    }
                }
            } catch (RuntimeException $e) {
                return json_fail(422, $e->getMessage());
            }
        }
        try {
            $photoResult = OrderPhotoService::saveForProduct(
                $order,
                $targetProduct,
                (array) $request->post('photos', []),
                (string) $request->adminName
            );
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }

        if ($receiver['update'] !== []) {
            $receiver['update']['updated_at'] = date('Y-m-d H:i:s');
            Db::name('orders')->where('id', $id)->update($receiver['update']);
            OrderService::addEvent($id, 'manual', '重提修改收件信息：' . implode('、', $receiver['changed']), null, (string) $request->adminName);
        }

        // 重提时若切换了产品或规格，更新订单关联产品/规格（推送失败只回滚，不回滚收件信息/照片）
        $rollback = null;
        if ($product !== null && ($switchProduct || $newSpec !== [])) {
            $rollback = $order;
            $specCommission = ($newSpec !== [] && ($newSpec['commission'] ?? null) !== null)
                ? $newSpec['commission']
                : $product['upstream_commission'];
            $specUpstreamCode = $newSpec !== [] ? trim((string) ($newSpec['upstream_code'] ?? '')) : '';
            Db::name('orders')->where('id', $id)->update([
                'product_id'      => $newProductId,
                'spec_id'         => $newSpec !== [] ? (int) $newSpec['id'] : null,
                'spec_name'       => $newSpec !== [] ? (string) $newSpec['spec_name'] : null,
                'spec_desc'       => $newSpec !== [] && ($newSpec['spec_desc'] ?? null) !== null
                    ? (string) $newSpec['spec_desc'] : null,
                'channel_id'      => (int) $product['channel_id'],
                'commission'      => $specCommission,
                'rebate_type'     => $product['rebate_type'],
                'product_snapshot' => json_encode([
                    'product_type' => (string) ($product['product_type'] ?? 'sim'),
                    'channel_id' => (int) ($product['channel_id'] ?? 0),
                    'channel_product_code' => (string) ($product['channel_product_code'] ?? ''),
                    'title' => $product['title'], 'subtitle' => $product['subtitle'],
                    'cover_img' => $product['cover_img'], 'operator' => $product['operator'],
                    'supported_operators' => \app\service\ProductType::normalizeOperators($product['supported_operators'] ?? null),
                    'monthly_fee' => $product['monthly_fee'], 'data_general' => $product['data_general'],
                    'data_directional' => $product['data_directional'], 'voice_minutes' => $product['voice_minutes'],
                    'contract_period' => $product['contract_period'], 'delivery_method' => $product['delivery_method'],
                    'is_converged' => (int) ($product['is_converged'] ?? 0),
                    'broadband_rate' => $product['broadband_rate'] ?? null,
                    'broadband_up_rate' => $product['broadband_up_rate'] ?? null,
                    'broadband_extra' => $product['broadband_extra'] ?? null,
                    'broadband_install_cost' => $product['broadband_install_cost'] ?? null,
                    'broadband_payment_model' => (int) ($product['broadband_payment_model'] ?? 0) === 1 ? 1 : 0,
                    'sale_price' => (float) ($product['sale_price'] ?? 0),
                    'commission' => $specCommission,
                    'rebate_type' => $product['rebate_type'],
                    'spec_id' => $newSpec !== [] ? (int) $newSpec['id'] : null,
                    'spec_name' => $newSpec !== [] ? (string) $newSpec['spec_name'] : null,
                    'spec_desc' => $newSpec !== [] && ($newSpec['spec_desc'] ?? null) !== null
                        ? (string) $newSpec['spec_desc'] : null,
                    'spec_upstream_code' => $specUpstreamCode !== '' ? $specUpstreamCode : null,
                    'service_mode' => (int) ($product['service_mode'] ?? 0),
                    'redirect_url' => trim((string) ($product['redirect_url'] ?? '')) ?: null,
                    'need_idcard_photos' => (int) ($product['need_idcard_photos'] ?? 0),
                    'need_photo4' => (int) ($product['need_photo4'] ?? 0),
                    'photo4_title' => (string) ($product['photo4_title'] ?? ''),
                    'photo4_prompt' => (string) ($product['photo4_prompt'] ?? ''),
                ], JSON_UNESCAPED_UNICODE),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);
            OrderService::addEvent($id, 'manual', '重提切换产品为：' . $product['title'], null, (string) $request->adminName);
        }

        $rollbackProduct = function () use ($id, $rollback, $request): void {
            if ($rollback === null) {
                return;
            }
            Db::name('orders')->where('id', $id)->update([
                'product_id'       => $rollback['product_id'],
                'spec_id'          => $rollback['spec_id'] ?? null,
                'spec_name'        => $rollback['spec_name'] ?? null,
                'spec_desc'        => $rollback['spec_desc'] ?? null,
                'channel_id'       => $rollback['channel_id'],
                'commission'       => $rollback['commission'],
                'rebate_type'      => $rollback['rebate_type'],
                'product_snapshot' => $rollback['product_snapshot'],
                'updated_at'       => date('Y-m-d H:i:s'),
            ]);
            OrderService::addEvent($id, 'manual', '重提失败，产品已回滚为 ' . ($rollback['product_id']), null, (string) $request->adminName);
        };

        try {
            $baseUrl = $this->photoBaseUrl($request);
            $result  = OrderService::pushToChannel($id, $baseUrl, (string) $request->adminName);
            \app\service\AuditLog::write($request, 'order.push', $result['ok'] ? '推送订单到上游成功' : '推送订单到上游失败', [
                'order_no'         => (string) $order['order_no'],
                'product_id'       => $newProductId ?: null,
                'receiver_changed' => $receiver['changed'],
                'photos_changed'   => $photoResult['changed'],
                'ok'               => $result['ok'],
                'msg'              => $result['msg'] ?? '',
            ], [
                'category'    => 'order',
                'target_type' => 'order',
                'target_id'   => $id,
                'order_no'    => (string) $order['order_no'],
                'level'       => $result['ok'] ? 1 : 2,
            ]);
        } catch (\Throwable $e) {
            // 即使推送过程抛异常，也必须回滚产品/规格切换，避免订单停留在半更新状态
            $rollbackProduct();
            return json_fail(500, '推送异常: ' . $e->getMessage(), [
                'receiver_changed' => $receiver['changed'],
                'photos_changed'   => $photoResult['changed'],
            ]);
        }
        if (!$result['ok']) {
            // 重提失败：回滚产品切换，避免订单被改到失败的产品上（收件信息/照片按既有规则不回滚）
            $rollbackProduct();
        }

        return $result['ok']
            ? json_ok(null, $result['msg'])
            : json_fail(422, $result['msg'], [
                'receiver_changed' => $receiver['changed'],
                'photos_changed'   => $photoResult['changed'],
            ]);
    }

    /**
     * 重提时修改收件信息：只处理请求里出现的字段，返回待更新字段与中文变更项。
     *
     * @return array{update:array<string,mixed>,changed:string[]}
     */
    private function buildRepushReceiverUpdate(Request $request, array $order): array
    {
        $post = $request->post();
        $update = [];
        $changed = [];

        $textFields = [
            'receiver_name'     => ['收件人姓名', 50, true],
            'receiver_province' => ['省份', 20, true],
            'receiver_city'     => ['城市', 50, true],
            'receiver_district' => ['区县', 50, false],
            'receiver_address'  => ['详细地址', 255, true],
        ];
        foreach ($textFields as $field => [$label, $maxLen, $required]) {
            if (!array_key_exists($field, $post)) {
                continue;
            }
            $val = trim((string) $post[$field]);
            if ($required && $val === '') {
                throw new RuntimeException($label . '不能为空');
            }
            $val = mb_substr($val, 0, $maxLen);
            if ((string) ($order[$field] ?? '') !== $val) {
                $update[$field] = $val;
                $changed[] = $label;
            }
        }

        if (array_key_exists('receiver_phone', $post)) {
            $phone = preg_replace('/\D/', '', (string) $post['receiver_phone']);
            if (!preg_match('/^1\d{10}$/', $phone)) {
                throw new RuntimeException('手机号格式不正确');
            }
            if ((string) ($order['receiver_phone'] ?? '') !== $phone) {
                $update['receiver_phone'] = $phone;
                $changed[] = '手机号';
            }
        }

        if (array_key_exists('receiver_idcard', $post)) {
            $idcard = strtoupper(preg_replace('/\s/u', '', (string) $post['receiver_idcard']));
            if ($idcard !== '') {
                if (!OrderService::isValidIdcard($idcard)) {
                    throw new RuntimeException('身份证号格式不正确');
                }
                if (Crypto::idcardHash($idcard) !== (string) ($order['receiver_idcard_hash'] ?? '')) {
                    $update['receiver_idcard_cipher'] = Crypto::encryptIdcard($idcard);
                    $update['receiver_idcard_hash'] = Crypto::idcardHash($idcard);
                    $changed[] = '身份证';
                }
            }
        }

        // 省市区名称变化时，统一按名称反查国标编码，避免编码与名称不一致
        $regionFields = ['receiver_province', 'receiver_city', 'receiver_district'];
        if (array_intersect($regionFields, array_keys($post)) !== []) {
            $province = trim((string) ($post['receiver_province'] ?? $order['receiver_province'] ?? ''));
            $city = trim((string) ($post['receiver_city'] ?? $order['receiver_city'] ?? ''));
            $district = trim((string) ($post['receiver_district'] ?? $order['receiver_district'] ?? ''));
            $codes = \app\service\Region::codeByPath($province, $city, $district);
            if ($province !== '' && $codes[0] === '') {
                throw new RuntimeException('省份无法识别，请重新选择省 / 市 / 区');
            }
            if ($city !== '' && $codes[1] === '') {
                throw new RuntimeException('城市无法识别，请重新选择省 / 市 / 区');
            }
            if ($district !== '' && $codes[2] === '') {
                throw new RuntimeException('区县无法识别，请重新选择省 / 市 / 区');
            }
            foreach ([
                'receiver_province_code' => [$codes[0], '省份编码'],
                'receiver_city_code'     => [$codes[1], '城市编码'],
                'receiver_district_code' => [$codes[2], '区县编码'],
            ] as $field => [$val, $label]) {
                if ((string) ($order[$field] ?? '') !== $val) {
                    $update[$field] = $val;
                    $changed[] = $label;
                }
            }
        }

        return ['update' => $update, 'changed' => array_values(array_unique($changed))];
    }

    /**
     * POST /admin/order/queryUpstream 手动查单（只预览，不更新）
     *
     * 针对某一条推送记录查询上游当前状态，返回与本系统的字段对比；
     * 用户确认后再调用 confirmUpstream 落库，避免查单直接改数据。
     */
    public function queryUpstream(Request $request)
    {
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id <= 0 || !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        $channelId = (int) ($order['channel_id'] ?? 0);
        if ($channelId <= 0) {
            return json_fail(422, '该订单未关联上游渠道');
        }
        if (!ChannelManager::capable($channelId, ChannelInterface::CAP_QUERY)) {
            return json_fail(422, '该渠道不支持查单');
        }

        $pushId = (int) $request->post('pushId', 0);
        $pushQuery = Db::name('order_pushes')->where('order_id', $id);
        if ($pushId > 0) {
            $pushQuery->where('id', $pushId);
        }
        $push = $pushQuery->order('id', 'desc')->find();
        if (!$push) {
            return json_fail(422, '该订单没有推送记录');
        }

        try {
            $channel = ChannelManager::makeById($channelId);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        }

        $queryKey   = $channel->queryKey();
        $apiOrderId = (string) ($push['api_order_id'] ?: $order['order_no']);
        $upstreamNo = (string) ($order['channel_order_no'] ?? '');
        // 兼容历史异常单：上次推送实际成功但本地状态回写异常时，上游单号可能只存在于推送响应中
        if ($upstreamNo === '' && !empty($push['response'])) {
            $pushRaw = json_decode((string) $push['response'], true);
            if (is_array($pushRaw)) {
                foreach (['apiorder', 'channel_order_no', 'order_id', 'order_no', 'order_sn'] as $k) {
                    if (!empty($pushRaw[$k]) && is_scalar($pushRaw[$k])) {
                        $upstreamNo = trim((string) $pushRaw[$k]);
                        break;
                    }
                }
                if ($upstreamNo === '' && is_array($pushRaw['data'] ?? null)) {
                    foreach (['apiorder', 'channel_order_no', 'order_id', 'order_no', 'order_sn'] as $k) {
                        if (!empty($pushRaw['data'][$k]) && is_scalar($pushRaw['data'][$k])) {
                            $upstreamNo = trim((string) $pushRaw['data'][$k]);
                            break;
                        }
                    }
                }
            }
        }
        // 记录查询前的渠道日志最大 ID，用于事后取本次查单的原始请求/响应
        $logFromId = (int) Db::name('channel_logs')->max('id');

        try {
            if ($queryKey === 'channel_order_no') {
                if ($upstreamNo === '') {
                    return json_fail(422, '该订单缺少上游订单号，无法查单');
                }
                $results = $channel->queryOrders([$apiOrderId => $upstreamNo]);
                $target  = $upstreamNo;
            } else {
                $results = $channel->queryOrders([$apiOrderId]);
                $target  = $apiOrderId;
            }
        } catch (ChannelHttpException $e) {
            return json_fail(422, '查单失败: ' . $e->getMessage());
        }

        // 查单详情弹窗展示上游原报文：优先取请求/响应里含目标单号的日志，否则取最新一条
        $rawRequest = '';
        $rawResponse = '';
        $logs = Db::name('channel_logs')
            ->where('channel_id', $channelId)
            ->where('direction', 1)
            ->where('id', '>', $logFromId)
            ->order('id', 'desc')
            ->limit(10)
            ->select()
            ->toArray();
        $rawLog = null;
        foreach ($logs as $logRow) {
            if (str_contains((string) $logRow['request'], $target) || str_contains((string) $logRow['response'], $target)) {
                $rawLog = $logRow;
                break;
            }
        }
        $rawLog ??= $logs[0] ?? null;
        if ($rawLog) {
            $rawRequest = $this->maskRawText((string) $rawLog['request']);
            $decodedResp = json_decode((string) $rawLog['response'], true);
            $rawResponse = $this->maskRawText(is_array($decodedResp)
                ? (string) ($decodedResp['body'] ?? '')
                : (string) $rawLog['response']);
        }

        $normalized = null;
        foreach ($results as $row) {
            if (is_array($row)) {
                $normalized = $row;
                break;
            }
        }
        if ($normalized === null) {
            return json_fail(422, '上游未查询到该订单');
        }
        if (empty($normalized['api_order_id'])) {
            $normalized['api_order_id'] = (string) $order['order_no'];
        }
        if (!in_array((string) $normalized['api_order_id'], array_filter([
            (string) $order['order_no'], $apiOrderId,
        ]), true)) {
            return json_fail(422, '上游返回的订单号与当前订单不一致');
        }

        $fields  = $this->buildQueryFields($order, $normalized);
        $adminId = (int) $request->adminId;
        $fields = array_values(array_filter($fields, static function (array $f) use ($adminId): bool {
            $key = (string) ($f['key'] ?? '');
            if (!$key) return true;
            if (in_array($key, ['financial_status', 'recharge_amount'], true) && !FieldPermission::canOrderFinance($adminId)) return false;
            if ($key === 'commission' && !FieldPermission::canOrderCommission($adminId)) return false;
            if ($key === 'channel_order_no' && !FieldPermission::canUpstreamInfo($adminId)) return false;
            return true;
        }));
        if (!FieldPermission::canUpstreamInfo($adminId)) {
            $rawRequest = '';
            $rawResponse = '';
        }
        $changes = array_values(array_filter($fields, fn ($f) => $f['changed']));
        $token   = bin2hex(random_bytes(16));

        Cache::store('file')->set($this->queryCacheKey($id, (int) $request->adminId, $token), [
            'order_id'  => $id,
            'channel_id' => $channelId,
            'push_id'   => (int) $push['id'],
            'normalized' => $normalized,
            'changed'   => array_column($changes, 'label'),
        ], 600);

        return json_ok([
            'token'           => $token,
            'queried_at'      => date('Y-m-d H:i:s'),
            'query_key'       => $queryKey,
            'query_target'    => $target,
            'push_no'         => (int) $push['push_no'],
            'api_order_id'    => $apiOrderId,
            'upstream_status_name' => (string) ($normalized['upstream_status_name'] ?? ''),
            'fields'          => $fields,
            'changed_count'   => count($changes),
            'raw_request'     => $rawRequest,
            'raw_response'    => $rawResponse,
        ]);
    }

    /**
     * POST /admin/order/confirmUpstream 确认把查单结果写入本系统
     * body: {id, token}
     */
    public function confirmUpstream(Request $request)
    {
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id <= 0 || !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $token = trim((string) $request->post('token', ''));
        if ($token === '') {
            return json_fail(422, '缺少查单凭证，请重新查单');
        }

        $key    = $this->queryCacheKey($id, (int) $request->adminId, $token);
        $cached = Cache::store('file')->get($key);
        if (!is_array($cached) || (int) ($cached['order_id'] ?? 0) !== $id) {
            return json_fail(422, '查单结果已过期，请重新查单');
        }

        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        if ((int) ($order['channel_id'] ?? 0) !== (int) ($cached['channel_id'] ?? 0)) {
            return json_fail(422, '订单渠道已变更，请重新查单');
        }

        try {
            $ok = OrderService::applyUpstreamState($cached['normalized'], 'manual', (string) $request->adminName);
        } catch (\Throwable $e) {
            return json_fail(500, '更新失败: ' . $e->getMessage());
        }
        if (!$ok) {
            return json_fail(422, '上游数据未匹配到本订单，未更新');
        }

        Cache::store('file')->delete($key);

        \app\service\AuditLog::write($request, 'order.query_update', '手动查单更新订单', [
            'push_id' => (int) ($cached['push_id'] ?? 0),
            'changed' => $cached['changed'] ?? [],
        ], [
            'category'    => 'order',
            'target_type' => 'order',
            'target_id'   => $id,
            'order_no'    => (string) ($order['order_no'] ?? ''),
            'level'       => 1,
        ]);

        return json_ok(['changed' => $cached['changed'] ?? []]);
    }

    /** 订单时间线按字段权限裁剪：编辑记录里的佣金/财务/上游变更不可见 */
    private function sanitizeOrderEvents(array $events, int $adminId): array
    {
        $canCommission = FieldPermission::canOrderCommission($adminId);
        $canFinance = FieldPermission::canOrderFinance($adminId);
        $canUpstream = FieldPermission::canUpstreamInfo($adminId);
        if ($canCommission && $canFinance && $canUpstream) {
            return $events;
        }
        $out = [];
        foreach ($events as $ev) {
            $title = (string) ($ev['title'] ?? '');
            $raw = $ev['content'] ?? null;
            $content = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
            $changed = false;
            $onlySensitiveChanges = false;
            if (is_array($content)) {
                if (isset($content['changes']) && is_array($content['changes'])) {
                    $beforeCount = count($content['changes']);
                    $content['changes'] = array_values(array_filter($content['changes'], static function ($c) use ($canCommission, $canFinance, $canUpstream): bool {
                        $f = is_array($c) ? (string) ($c['field'] ?? '') : '';
                        if (!$canCommission && ($f !== '' && (str_contains($f, '佣金') || str_contains($f, '结算')))) return false;
                        if (!$canFinance && in_array($f, ['首充金额', '财务状态', '支付金额', '支付方式', '支付单号', '财务原因', '退款金额'], true)) return false;
                        if (!$canUpstream && ($f !== '' && (str_contains($f, '上游') || str_contains($f, '渠道')))) return false;
                        return true;
                    }));
                    if (count($content['changes']) !== $beforeCount) {
                        $changed = true;
                        $onlySensitiveChanges = $beforeCount > 0 && $content['changes'] === [];
                    }
                }
                $before = json_encode($content, JSON_UNESCAPED_UNICODE);
                FieldPermission::sanitizeOrderPayload($content, $adminId);
                FieldPermission::sanitizeUpstreamPayload($content, $adminId);
                if (json_encode($content, JSON_UNESCAPED_UNICODE) !== $before) {
                    $changed = true;
                }
            }
            if ($onlySensitiveChanges) continue;
            if (!$canCommission && ($title !== '' && (str_contains($title, '佣金') || str_contains($title, '结算')))) continue;
            if (!$canFinance && ($title !== '' && (str_contains($title, '首充') || str_contains($title, '财务') || str_contains($title, '支付金额')))) continue;
            if (!$canUpstream && ($title !== '' && (str_contains($title, '上游') || str_contains($title, '渠道')))) continue;
            if ($changed && is_array($content)) {
                $ev['content'] = json_encode($content, JSON_UNESCAPED_UNICODE);
            }
            $out[] = $ev;
        }
        return $out;
    }

    private function queryCacheKey(int $orderId, int $adminId, string $token): string
    {
        return 'order_query:' . $orderId . ':' . $adminId . ':' . $token;
    }

    /**
     * 查单结果 vs 本地字段对比
     *
     * 上游为 null/空的值不参与“变更”判断（applyUpstreamState 也会忽略这些值），
     * 避免上游没返回物流就显示成“清空物流”。
     *
     * @return array<int, array{key:string,label:string,local:string,upstream:string,changed:bool}>
     */
    private function buildQueryFields(array $order, array $normalized): array
    {
        $shipLabels   = [1 => '未发货', 2 => '已发货', 3 => '已签收'];
        $activeLabels = [1 => '未激活', 2 => '已激活'];
        $chargeLabels = [1 => '未充值', 2 => '已充值'];

        $localStatus = OrderService::STATUS_LABELS[(int) ($order['status'] ?? 0)] ?? '—';
        $upStatus = isset($normalized['status'])
            ? (OrderService::STATUS_LABELS[(int) $normalized['status']] ?? '')
            : '';
        $upStatusText = (string) ($normalized['upstream_status_name'] ?? '') ?: (string) ($normalized['upstream_order_status'] ?? '');

        $fields = [];
        $add = function (
            string $key,
            string $label,
            mixed $local,
            mixed $upstream,
            bool $changed
        ) use (&$fields): void {
            $fields[] = [
                'key'      => $key,
                'label'    => $label,
                'local'    => $local === null || $local === '' ? '—' : (string) $local,
                'upstream' => $upstream === null || $upstream === '' ? '—' : (string) $upstream,
                'changed'  => $changed,
            ];
        };

        $add('status', '主状态', $localStatus, $upStatus,
            isset($normalized['status']) && (int) $normalized['status'] !== (int) ($order['status'] ?? 0));
        $add('upstream_status_text', '上游状态原文', (string) ($order['upstream_status_text'] ?? ''), $upStatusText,
            $upStatusText !== '' && $upStatusText !== (string) ($order['upstream_status_text'] ?? ''));
        $add('channel_order_no', '上游订单号', (string) ($order['channel_order_no'] ?? ''), (string) ($normalized['channel_order_no'] ?? ''),
            !empty($normalized['channel_order_no']) && (string) $normalized['channel_order_no'] !== (string) ($order['channel_order_no'] ?? ''));

        foreach ([
            ['ship_status', '发货状态', $shipLabels, 'ship_status'],
            ['active_status', '激活状态', $activeLabels, 'active_status'],
            ['charge_status', '充值状态', $chargeLabels, 'charge_status'],
            ['number_status', '号码状态', OrderService::NUMBER_STATUS_LABELS, 'number_status'],
            ['financial_status', '财务状态', OrderService::FINANCIAL_STATUS_LABELS, 'financial_status'],
        ] as [$key, $label, $map, $field]) {
            $up = $normalized[$field] ?? null;
            $add($key, $label,
                $order[$field] !== null ? ($map[(int) $order[$field]] ?? (string) $order[$field]) : '',
                $up !== null ? ($map[(int) $up] ?? (string) $up) : '',
                $up !== null && (string) $up !== (string) ($order[$field] ?? ''));
        }

        $upExpress = (string) ($normalized['express'] ?? $normalized['express_company'] ?? '');
        $add('express_company', '物流公司', (string) ($order['express_company'] ?? ''), $upExpress,
            $upExpress !== '' && $upExpress !== (string) ($order['express_company'] ?? ''));
        $add('express_no', '物流单号', (string) ($order['express_no'] ?? ''), (string) ($normalized['express_no'] ?? ''),
            !empty($normalized['express_no']) && (string) $normalized['express_no'] !== (string) ($order['express_no'] ?? ''));
        $add('select_number', '号码', (string) ($order['select_number'] ?? ''), (string) ($normalized['select_number'] ?? ''),
            !empty($normalized['select_number']) && (string) $normalized['select_number'] !== (string) ($order['select_number'] ?? ''));
        $add('iccid', 'ICCID', (string) ($order['iccid'] ?? ''), (string) ($normalized['iccid'] ?? ''),
            !empty($normalized['iccid']) && (string) $normalized['iccid'] !== (string) ($order['iccid'] ?? ''));
        $add('device_no', '设备号', (string) ($order['device_no'] ?? ''), (string) ($normalized['device_no'] ?? ''),
            !empty($normalized['device_no']) && (string) $normalized['device_no'] !== (string) ($order['device_no'] ?? ''));
        $add('activation_time', '激活时间', (string) ($order['activation_time'] ?? ''), (string) ($normalized['activation_time'] ?? ''),
            !empty($normalized['activation_time']) && (string) $normalized['activation_time'] !== (string) ($order['activation_time'] ?? ''));

        $upRecharge = $normalized['recharge_amount'] ?? null;
        $localRecharge = $order['recharge_amount'] ?? null;
        $rechargeChanged = $upRecharge !== null
            && abs((float) $upRecharge - (float) ($localRecharge ?? 0)) > 0.001;
        $add('recharge_amount', '首充金额', $localRecharge, $upRecharge, $rechargeChanged);

        $upReason = in_array((int) ($normalized['status'] ?? $order['status'] ?? 0), [4, 5], true)
            ? (string) ($normalized['reject_reason'] ?? $normalized['remark'] ?? '')
            : '';
        $add('reject_reason', '异常原因', (string) ($order['reject_reason'] ?? ''), $upReason,
            $upReason !== '' && $upReason !== (string) ($order['reject_reason'] ?? ''));

        return $fields;
    }

    /**
     * POST /admin/order/update 编辑订单（仅待处理/异常状态允许修改收件信息）
     * 允许改：收件人姓名/手机/身份证/收货地址/选号/内部备注
     * 身份证变更时重新加密+计算哈希；已推送订单改资料会记录事件提醒重推
     */
    public function update(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.edit')) {
            return $deny;
        }
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        // 任意状态均可编辑本地数据；若已推送上游，修改后提示需重提


        $update = ['updated_at' => date('Y-m-d H:i:s')];
        $changed = [];

        // 文本字段
        foreach ([
            'receiver_name' => ['收件人姓名', 50],
            'receiver_province' => ['省份', 20],
            'receiver_city' => ['城市', 50],
            'receiver_district' => ['区县', 50],
            'receiver_address' => ['详细地址', 255],
            'select_number' => ['选号', 20],
            'admin_note' => ['内部备注', 2000],
            'source' => ['推广来源', 50],
            'express_company' => ['物流公司', 50],
            'express_no' => ['物流单号', 50],
            'iccid' => ['ICCID', 30],
            'device_no' => ['设备号', 64],
            'reject_reason' => ['异常原因', 255],
        ] as $field => [$label, $maxLen]) {
            if (!array_key_exists($field, $request->post())) {
                continue;
            }
            $val = trim((string) $request->post($field, ''));
            $notNull = in_array($field, [
                'receiver_name', 'receiver_province', 'receiver_city',
                'receiver_district', 'receiver_address',
            ], true);
            if ($val === '' && in_array($field, ['receiver_name', 'receiver_province', 'receiver_city', 'receiver_address'], true)) {
                return json_fail(422, $label . '不能为空');
            }
            $val = $val === '' ? ($notNull ? '' : null) : mb_substr($val, 0, $maxLen);
            // 设备号用于售后定位，不允许重复（空值除外）
            if ($field === 'device_no' && $val !== null && $val !== '') {
                $dup = Db::name('orders')->where('device_no', $val)->where('id', '<>', $id)->field('order_no')->find();
                if ($dup) {
                    return json_fail(422, '设备号已被订单 ' . $dup['order_no'] . ' 使用');
                }
            }
            if ((string) $order[$field] !== (string) $val) {
                // 通用编辑不能绕过内部备注/物流的独立权限
                if ($field === 'admin_note' && !Rbac::can((int) $request->adminId, 'order.note')) {
                    return json_fail(403, '没有修改内部备注权限');
                }
                if (in_array($field, ['express_company', 'express_no'], true)
                    && !Rbac::can((int) $request->adminId, 'order.express')) {
                    return json_fail(403, '没有修改物流信息权限');
                }
                $update[$field] = $val;
                $changed[] = $label;
            }
        }

        // 销售渠道归属（更新快照名称，保证统计展示一致）
        if (array_key_exists('promo_channel_id', $request->post())) {
            $newChannelId = (int) $request->post('promo_channel_id', 0);
            $oldChannelId = (int) ($order['promo_channel_id'] ?? 0);
            if ($newChannelId <= 0) {
                if ($oldChannelId > 0) {
                    $update['promo_channel_id'] = null;
                    $update['promo_channel_name'] = null;
                    $changed[] = '销售渠道';
                }
            } else {
                $sc = Db::name('sales_channels')->where('id', $newChannelId)->field('id, name')->find();
                if (!$sc) {
                    return json_fail(422, '销售渠道不存在');
                }
                $newName = (string) ($sc['name'] ?? '');
                if ($newChannelId !== $oldChannelId || (string) ($order['promo_channel_name'] ?? '') !== $newName) {
                    $update['promo_channel_id'] = $newChannelId;
                    $update['promo_channel_name'] = $newName;
                    $changed[] = '销售渠道';
                }
            }
        }

        // 省市区名称变化时，统一按名称反查国标编码；不信任前端传的编码
        if (array_intersect(['receiver_province', 'receiver_city', 'receiver_district'], array_keys($request->post())) !== []) {
            $province = trim((string) ($update['receiver_province'] ?? $order['receiver_province'] ?? ''));
            $city = trim((string) ($update['receiver_city'] ?? $order['receiver_city'] ?? ''));
            $district = trim((string) ($update['receiver_district'] ?? $order['receiver_district'] ?? ''));
            $codes = \app\service\Region::codeByPath($province, $city, $district);
            if ($province !== '' && $codes[0] === '') {
                return json_fail(422, '省份无法识别，请重新选择省 / 市 / 区');
            }
            if ($city !== '' && $codes[1] === '') {
                return json_fail(422, '城市无法识别，请重新选择省 / 市 / 区');
            }
            if ($district !== '' && $codes[2] === '') {
                return json_fail(422, '区县无法识别，请重新选择省 / 市 / 区');
            }
            foreach ([
                'receiver_province_code' => [$codes[0], '省份编码'],
                'receiver_city_code'     => [$codes[1], '城市编码'],
                'receiver_district_code' => [$codes[2], '区县编码'],
            ] as $field => [$val, $label]) {
                if ((string) ($order[$field] ?? '') !== $val) {
                    $update[$field] = $val;
                    $changed[] = $label;
                }
            }
        }

        // 手机号（唯一性无关，但要格式校验）
        if (array_key_exists('receiver_phone', $request->post())) {
            $phone = preg_replace('/\D/', '', (string) $request->post('receiver_phone', ''));
            if (!preg_match('/^1\d{10}$/', $phone)) {
                return json_fail(422, '手机号格式不正确');
            }
            if ($order['receiver_phone'] !== $phone) {
                $update['receiver_phone'] = $phone;
                $changed[] = '手机号';
            }
        }

        // 身份证（重新加密 + 哈希）
        if (array_key_exists('receiver_idcard', $request->post())) {
            $idcard = strtoupper(preg_replace('/\s/u', '', (string) $request->post('receiver_idcard', '')));
            if ($idcard !== '') {
                if (!OrderService::isValidIdcard($idcard)) {
                    return json_fail(422, '身份证号格式不正确');
                }
                if (Crypto::idcardHash($idcard) !== $order['receiver_idcard_hash']) {
                    $update['receiver_idcard_cipher'] = Crypto::encryptIdcard($idcard);
                    $update['receiver_idcard_hash'] = Crypto::idcardHash($idcard);
                    $changed[] = '身份证';
                }
            }
        }

        // 状态类字段（本地可改）
        if (array_key_exists('status', $request->post())) {
            $st = (int) $request->post('status');
            if (!isset(OrderService::STATUS_LABELS[$st])) {
                return json_fail(422, '主状态取值不正确');
            }
            if ($st !== (int) $order['status']) {
                // 通用编辑不能绕过取消/结算的高危权限
                if ($st === 4 && !Rbac::can((int) $request->adminId, 'order.cancel')) {
                    return json_fail(403, '没有取消订单权限');
                }
                if ($st === 3 && !Rbac::can((int) $request->adminId, 'order.settle')) {
                    return json_fail(403, '没有置为完成的权限');
                }
                $update['status'] = $st;
                $changed[] = '主状态→' . (OrderService::STATUS_LABELS[$st] ?? $st);
            }
        }
        $statusFieldRules = [
            'financial_status' => ['label' => '财务状态', 'allowed' => [1, 2, 3, 4]],
            'ship_status'      => ['label' => '发货状态', 'allowed' => [1, 2, 3]],
            'active_status'    => ['label' => '激活状态', 'allowed' => [1, 2]],
            'charge_status'    => ['label' => '充值状态', 'allowed' => [1, 2]],
        ];
        // number_status 为历史合并字段，不接受前端直接写入，统一由 active/charge 派生
        foreach ($statusFieldRules as $f => $rule) {
            if (!array_key_exists($f, $request->post())) {
                continue;
            }
            $raw = $request->post($f);
            if ($raw === '' || $raw === null) {
                continue;
            }
            $v = (int) $raw;
            if (!in_array($v, $rule['allowed'], true)) {
                return json_fail(422, $rule['label'] . '取值不正确');
            }
            $label = $rule['label'];
            if ($f === 'financial_status' && !FieldPermission::canOrderFinance((int) $request->adminId)) {
                return json_fail(403, '没有查看或修改订单财务信息的权限');
            }
            if ($f === 'financial_status' && $v === 2
                && !Rbac::can((int) $request->adminId, 'order.settle')) {
                return json_fail(403, '没有结算权限');
            }
            if ($f === 'active_status' && $v === 2
                && !Rbac::can((int) $request->adminId, 'order.activate')) {
                return json_fail(403, '没有标记已激活权限');
            }
            if ($f === 'ship_status' && $v !== (int) ($order[$f] ?? 1)
                && !Rbac::can((int) $request->adminId, 'order.express')) {
                return json_fail(403, '没有修改发货状态权限');
            }
            if ((int) ($order[$f] ?? 0) !== $v) {
                $update[$f] = $v;
                $changed[] = $label;
            }
        }
        // number_status 始终由 active_status / charge_status 派生，保持两套字段一致
        if (array_key_exists('active_status', $update) || array_key_exists('charge_status', $update)) {
            $effActive = (int) (array_key_exists('active_status', $update) ? $update['active_status'] : ($order['active_status'] ?? 1));
            $effCharge = (int) (array_key_exists('charge_status', $update) ? $update['charge_status'] : ($order['charge_status'] ?? 1));
            $derivedNumber = $effActive === 2 ? ($effCharge === 2 ? 3 : 2) : 1;
            if ($derivedNumber !== (int) ($order['number_status'] ?? 0)) {
                $update['number_status'] = $derivedNumber;
            }
        }
        // 手工把发货状态改为已发货时，首次记录发货时间
        if (isset($update['ship_status']) && (int) $update['ship_status'] >= 2 && empty($order['completed_at'])) {
            $update['completed_at'] = date('Y-m-d H:i:s');
        }
        // 发货 + 激活齐 → 自动推进到已完成；设备订单发货即完成（无激活环节）
        $orderSnapshot = is_string($order['product_snapshot'] ?? null)
            ? (json_decode((string) $order['product_snapshot'], true) ?: [])
            : [];
        $isDeviceOrder = ProductType::isDevice((string) ($orderSnapshot['product_type'] ?? ''));
        // 编辑订单把设备订单改为已发货时，同样必须登记设备号（与「发货」入口一致）
        if ($isDeviceOrder && isset($update['ship_status']) && (int) $update['ship_status'] >= 2) {
            $effectiveDeviceNo = array_key_exists('device_no', $update)
                ? $update['device_no']
                : ($order['device_no'] ?? null);
            if (trim((string) $effectiveDeviceNo) === '') {
                return json_fail(422, '设备订单请填写设备号 / SN 后再发货');
            }
        }
        $effShip2 = isset($update['ship_status']) ? (int) $update['ship_status'] : (int) ($order['ship_status'] ?? 0);
        $effActive2 = isset($update['active_status']) ? (int) $update['active_status'] : (int) ($order['active_status'] ?? 0);
        if ($effShip2 >= 2 && ($isDeviceOrder || $effActive2 === 2) && !isset($update['status'])) {
            $update['status'] = 3;
            $changed[] = '主状态→' . (OrderService::STATUS_LABELS[3] ?? 3);
        }
        if (array_key_exists('commission', $request->post())) {
            $v = $request->post('commission');
            $v = ($v === '' || $v === null) ? null : round((float) $v, 2);
            // 金额按数值比较：DB 是 decimal 字符串（"11.00"），表单回传 11，
            // 用字符串比会每次编辑都误判「佣金变了」
            $old = ($order['commission'] === null || $order['commission'] === '')
                ? null : round((float) $order['commission'], 2);
            if ($old === null ? $v !== null : ($v === null || abs($old - $v) > 0.001)) {
                if (empty($request->isSuper)
                    && !\app\service\Rbac::can((int) $request->adminId, 'order.commission')) {
                    return json_fail(403, '只有拥有「修改订单佣金」权限的账号可以调整佣金');
                }
                $update['commission'] = $v;
                $changed[] = '佣金';
            }
        }
        if (array_key_exists('recharge_amount', $request->post())) {
            $v = $request->post('recharge_amount');
            $v = ($v === '' || $v === null) ? null : round((float) $v, 2);
            $old = ($order['recharge_amount'] === null || $order['recharge_amount'] === '')
                ? null : round((float) $order['recharge_amount'], 2);
            if ($old === null ? $v !== null : ($v === null || abs($old - $v) > 0.001)) {
                if (!FieldPermission::canOrderFinance((int) $request->adminId)) {
                    return json_fail(403, '没有查看或修改订单财务信息的权限');
                }
                $update['recharge_amount'] = $v;
                $changed[] = '首充金额';
            }
        }

        // 支付信息只由支付网关/退款流程维护，订单编辑不再接受人工修改

        if ($changed === []) {
            return json_ok(['changed' => 0]);
        }

        Db::name('orders')->where('id', $id)->update($update);

        $msg = '编辑订单：' . implode('、', $changed);
        if ((int) $order['push_status'] === 1) {
            $msg .= '（已推送上游，资料变更后需重新推送）';
        }
        // 时间线明细：记录每个字段的「旧值 → 新值」，身份证只写「已更新」不落明文/密文
        $fieldLabels = $this->changeFieldLabels();
        $readable = fn(string $field, mixed $value): string => $this->readableFieldValue($field, $value);
        $changes = [];
        if (isset($update['receiver_idcard_cipher']) || isset($update['receiver_idcard_hash'])) {
            $changes[] = ['field' => '身份证', 'old' => '', 'new' => '已更新'];
        }
        foreach ($update as $field => $newValue) {
            if (in_array($field, ['updated_at', 'completed_at', 'receiver_idcard_cipher', 'receiver_idcard_hash'], true)) {
                continue;
            }
            $label = $fieldLabels[$field] ?? $field;
            $oldValue = $order[$field] ?? null;
            if ($readable($field, $oldValue) === $readable($field, $newValue)) {
                continue;
            }
            $changes[] = [
                'field' => $label,
                'old'   => $readable($field, $oldValue),
                'new'   => $readable($field, $newValue),
            ];
        }
        OrderService::addEvent($id, 'manual', $msg, ['changes' => $changes], (string) $request->adminName);
        \app\service\AuditLog::write($request, 'order.update', '编辑订单', [
            'fields'  => $changed,
            'changes' => array_intersect_key($update, array_flip(array_keys($update))),
        ], [
            'category'    => 'order',
            'target_type' => 'order',
            'target_id'   => $id,
            'order_no'    => (string) ($order['order_no'] ?? ''),
        ]);

        // 物流单号新增/变更：触发聚美物流订阅（失败不影响订单编辑）
        if (array_key_exists('express_no', $update) && trim((string) $update['express_no']) !== '') {
            $this->ensureLogisticsSubscription($id);
        }

        return json_ok(['changed' => count($changed), 'fields' => $changed]);
    }

    /** 订单可编辑字段的中文名（时间线明细与历史审计共用） */
    private function changeFieldLabels(): array
    {
        return [
            'receiver_name' => '收件人姓名', 'receiver_phone' => '手机号',
            'receiver_province' => '省份', 'receiver_city' => '城市', 'receiver_district' => '区县',
            'receiver_address' => '详细地址',
            'receiver_province_code' => '省份编码', 'receiver_city_code' => '城市编码',
            'receiver_district_code' => '区县编码',
            'select_number' => '选号', 'admin_note' => '内部备注', 'source' => '推广来源',
            'express_company' => '物流公司', 'express_no' => '物流单号', 'iccid' => 'ICCID', 'device_no' => '设备号',
            'reject_reason' => '异常原因', 'status' => '主状态', 'number_status' => '号码状态',
            'financial_status' => '财务状态', 'ship_status' => '发货状态',
            'active_status' => '激活状态', 'charge_status' => '充值状态',
            'commission' => '佣金', 'recharge_amount' => '首充金额',
            'pay_status' => '支付状态', 'pay_amount' => '支付金额',
            'pay_transaction_id' => '支付交易号', 'pay_method' => '支付方式',
            'pay_time' => '支付时间',
            'completed_at' => '发货时间',
        ];
    }

    /** 字段值转成时间线可读文本 */
    private function readableFieldValue(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $text = match ($field) {
            'status'           => OrderService::STATUS_LABELS[(int) $value] ?? (string) $value,
            'number_status'    => OrderService::NUMBER_STATUS_LABELS[(int) $value] ?? (string) $value,
            'financial_status' => OrderService::FINANCIAL_STATUS_LABELS[(int) $value] ?? (string) $value,
            'ship_status'      => [1 => '未发货', 2 => '已发货', 3 => '已签收'][(int) $value] ?? (string) $value,
            'active_status'    => [1 => '未激活', 2 => '已激活'][(int) $value] ?? (string) $value,
            'charge_status'    => [1 => '未充值', 2 => '已充值'][(int) $value] ?? (string) $value,
            'pay_status'       => \app\service\pay\PayService::STATUS_LABELS[(int) $value] ?? (string) $value,
            'pay_method'       => \app\service\pay\PayService::methodLabel((string) $value) ?: (string) $value,
            'commission', 'pay_amount', 'recharge_amount' => '¥' . number_format((float) $value, 2, '.', ''),
            default            => (string) $value,
        };
        return mb_substr($text, 0, 500);
    }

    /**
     * 历史「编辑订单」事件没有存字段明细，但同一次请求写了 audit_logs。
     * 这里按订单 + 操作时间回查审计记录，补出一份只含新值的 changes，供时间线展示。
     */
    private function enrichLegacyEditEvents(array $events, int $orderId): array
    {
        $need = [];
        foreach ($events as $idx => $ev) {
            if (($ev['type'] ?? '') !== 'manual') {
                continue;
            }
            if (!str_starts_with((string) ($ev['title'] ?? ''), '编辑订单')) {
                continue;
            }
            if (trim((string) ($ev['content'] ?? '')) !== '') {
                continue;
            }
            $need[$idx] = (string) ($ev['created_at'] ?? '');
        }
        if ($need === []) {
            return $events;
        }

        $audits = Db::name('audit_logs')
            ->where('action', 'order.update')
            ->where('title', '编辑订单')
            ->where('target_type', 'order')
            ->where('target_id', $orderId)
            ->field('id,detail,created_at')
            ->order('id', 'asc')
            ->limit(1000)
            ->select()
            ->toArray();

        $labels = $this->changeFieldLabels();
        $known = [];
        $byTime = [];
        foreach ($audits as $a) {
            $detail = is_array($a['detail'] ?? null)
                ? $a['detail']
                : (json_decode((string) ($a['detail'] ?? ''), true) ?: []);
            $changes = is_array($detail['changes'] ?? null) ? $detail['changes'] : [];
            if ($changes === []) {
                continue;
            }
            $built = [];
            if (isset($changes['receiver_idcard_cipher']) || isset($changes['receiver_idcard_hash'])) {
                $built[] = ['field' => '身份证', 'old' => null, 'new' => '已更新'];
            }
            foreach ($changes as $field => $newValue) {
                if (in_array($field, ['updated_at', 'receiver_idcard_cipher', 'receiver_idcard_hash'], true)) {
                    continue;
                }
                $readable = $this->readableFieldValue((string) $field, $newValue);
                $hasKnown = array_key_exists($field, $known);
                // 表单每次提交所有字段，字符串比较会把 11 和 11.00 误判为变化；
                // 用已知值比对，相同则跳过（老数据里的假变化也一并过滤）
                if ($hasKnown && $known[$field] === $readable) {
                    continue;
                }
                $built[] = [
                    'field' => $labels[$field] ?? $field,
                    // 第一次编辑没有更早的审计值，old=null 前端显示「改为 xxx」
                    'old'   => $hasKnown ? $known[$field] : null,
                    'new'   => $readable,
                ];
                $known[$field] = $readable;
            }
            if ($built !== []) {
                $byTime[(string) $a['created_at']] = $built;
            }
        }

        foreach ($need as $idx => $time) {
            // 时间跨秒时允许 ±2 秒匹配
            $matched = null;
            for ($offset = 0; $offset <= 2 && $matched === null; $offset++) {
                foreach ([$offset, -$offset] as $delta) {
                    if ($delta === 0 && $offset > 0) {
                        continue;
                    }
                    $key = date('Y-m-d H:i:s', strtotime($time) + $delta);
                    if (!empty($byTime[$key])) {
                        $matched = $byTime[$key];
                        break;
                    }
                }
            }
            if ($matched !== null) {
                $events[$idx]['content'] = json_encode(['changes' => $matched], JSON_UNESCAPED_UNICODE);
                // 老事件标题里可能带着被误判的字段（如佣金），按实际变化重写标题
                $fields = array_values(array_unique(array_column($matched, 'field')));
                if ($fields !== []) {
                    $events[$idx]['title'] = mb_substr('编辑订单：' . implode('、', $fields), 0, 100);
                }
            }
        }
        return $events;
    }

    /** 触发物流订阅，任何异常都不阻断主流程 */
    private function ensureLogisticsSubscription(int $orderId): void
    {
        try {
            \app\service\logistics\ExpressSubscribeService::ensureForOrder($orderId);
        } catch (\Throwable $e) {
            \think\facade\Log::error('[logistics_subscribe] order#' . $orderId . ': ' . $e->getMessage());
        }
    }

    /** POST /admin/order/note 备注 */
    public function note(Request $request)
    {
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $note = trim((string) $request->post('note', ''));
        if ($note === '') {
            return json_fail(422, '备注不能为空');
        }
        if (!$id || !Db::name('orders')->where('id', $id)->count()) {
            return json_fail(404, '订单不存在');
        }
        Db::name('orders')->where('id', $id)->update(['admin_note' => mb_substr($note, 0, 2000)]);
        OrderService::addEvent($id, 'manual', '修改内部备注', ['note' => $note], (string) $request->adminName);
        return json_ok();
    }

    /** POST /admin/order/cancel 置为订单失败（待处理/已提交/异常可操作） */
    public function cancel(Request $request)
    {
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $reason = trim((string) $request->post('reason', ''));
        $order  = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        if (in_array((int) $order['status'], [3, 4], true)) {
            return json_fail(422, '已发货 / 已失败的订单不可置为失败');
        }
        Db::name('orders')->where('id', $id)->update([
            'status'      => 4,
            'reject_reason' => $reason !== '' ? mb_substr($reason, 0, 255) : '人工置为失败',
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        OrderService::addEvent($id, 'manual', '人工置为订单失败' . ($reason !== '' ? '：' . $reason : ''), null, (string) $request->adminName);
        return json_ok();
    }

    /** POST /admin/order/setExpress 人工填写物流（本地履约或修正） */
    public function setExpress(Request $request)
    {
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $company = trim((string) $request->post('company', ''));
        $no      = trim((string) $request->post('no', ''));
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        $orderSnapshot = is_string($order['product_snapshot'] ?? null)
            ? (json_decode((string) $order['product_snapshot'], true) ?: [])
            : [];
        $isDeviceOrder = ProductType::isDevice((string) ($orderSnapshot['product_type'] ?? ''));
        // 设备支持「自提 / 无需物流」：只登记设备和发货状态，不要求快递单号
        $noLogistics = $isDeviceOrder && (string) $request->post('delivery_mode', '') === 'none';
        if ($noLogistics) {
            $company = '自提/无需物流';
            $no = '';
        } elseif ($company === '' || $no === '') {
            return json_fail(422, '快递公司和物流单号都要填');
        }
        $updateExpress = [
            'express_company' => mb_substr($company, 0, 50),
            'express_no'      => $no === '' ? null : mb_substr($no, 0, 50),
            'ship_status'     => max((int) ($order['ship_status'] ?? 1), 2), // 至少已发货
            'updated_at'      => date('Y-m-d H:i:s'),
        ];
        $deviceNo = $request->post('device_no', null);
        if ($deviceNo !== null) {
            $deviceNo = trim((string) $deviceNo);
            $deviceNo = $deviceNo === '' ? null : mb_substr($deviceNo, 0, 64);
            if ($deviceNo !== null) {
                $dup = Db::name('orders')->where('device_no', $deviceNo)->where('id', '<>', $id)->field('order_no')->find();
                if ($dup) {
                    return json_fail(422, '设备号已被订单 ' . $dup['order_no'] . ' 使用');
                }
            }
            $updateExpress['device_no'] = $deviceNo;
        }
        // 设备发货必须登记设备号 / SN（已在库里的旧值也算）
        if ($isDeviceOrder) {
            $effectiveDeviceNo = array_key_exists('device_no', $updateExpress)
                ? $updateExpress['device_no']
                : ($order['device_no'] ?? null);
            if (trim((string) $effectiveDeviceNo) === '') {
                return json_fail(422, '设备订单请填写设备号 / SN');
            }
        }
        // 设备订单：发货即完成；号卡/宽带：发货 + 已激活才推进到「已完成」
        if ($isDeviceOrder || (($updateExpress['ship_status'] >= 2) && (int) ($order['active_status'] ?? 1) === 2)) {
            $updateExpress['status'] = 3;
        }
        // 首次发货才记录发货时间
        if (empty($order['completed_at'])) {
            $updateExpress['completed_at'] = date('Y-m-d H:i:s');
        }
        Db::name('orders')->where('id', $id)->update($updateExpress);
        $eventText = $noLogistics
            ? '人工确认发货（自提/无需物流）'
            : "人工填入物流：{$company} {$no}";
        OrderService::addEvent($id, 'manual', $eventText, null, (string) $request->adminName);
        \app\service\AuditLog::write($request, 'order.set_express', $noLogistics ? '确认自提/无需物流' : '填写物流信息', [
            'company' => $company, 'express_no' => $no, 'delivery_mode' => $noLogistics ? 'none' : 'express',
        ], [
            'category'    => 'order',
            'target_type' => 'order',
            'target_id'   => $id,
            'order_no'    => (string) ($order['order_no'] ?? ''),
        ]);
        if (!$noLogistics) {
            $this->ensureLogisticsSubscription($id);
        }
        return json_ok();
    }

    /**
     * POST /admin/order/checkOnline  实时在网查询（ApiZes）
     * body: {id} 取订单的选号/收件手机号
     */
    public function checkOnline(Request $request)
    {
        $id = (int) $request->post('id', 0);
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        // 优先查生产号码（select_number），无则查收件手机号
        $mobile = trim((string) ($order['select_number'] ?: $order['receiver_phone']));
        if ($mobile === '') {
            return json_fail(422, '该订单没有可查询的号码');
        }
        if (!preg_match('/^1[3-9]\d{9}$/', $mobile)) {
            return json_fail(422, '号码格式不正确：' . $mobile);
        }

        try {
            $client = SettingService::apiZes('order_query', $id, (string) $request->adminName);
            $res    = $client->realOnline($mobile);
            OrderService::addEvent($id, 'query', '查询实时在网：' . $mobile, [
                'status'  => $res['status'],
                'carrier' => $res['carrier'],
                'area'    => $res['area'],
            ], (string) $request->adminName);
            return json_ok([
                'mobile'  => $mobile,
                'status'  => $res['status'],
                'carrier' => $res['carrier'],
                'area'    => $res['area'],
                'inNet'   => in_array($res['status'], ['1', '在网', 'normal', 'online'], true),
                'raw'     => $res['raw'],
            ]);
        } catch (\Throwable $e) {
            OrderService::addEvent($id, 'query', '查询实时在网失败：' . $mobile, [
                'error' => $e->getMessage(),
            ], (string) $request->adminName);
            return json_fail(422, $e->getMessage());
        }
    }

    /**
     * POST /admin/order/queryPay  主动向支付平台查询支付状态
     * body: {id}
     *
     * 只补记「平台已支付 + 金额一致」的订单；不会把未支付/已关闭状态写回本地。
     */
    public function queryPay(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.view')) {
            return $deny;
        }
        $id = (int) ($request->post('id', 0) ?: $request->get('id', 0));
        if ($id <= 0) {
            return json_fail(404, '订单不存在');
        }
        if (!DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)
            ->field('id, order_no, pay_status, pay_amount, pay_method')
            ->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }

        try {
            $res = \app\service\pay\PayService::queryStatus($id);
        } catch (\Throwable $e) {
            return json_fail(422, '查单失败：' . $e->getMessage());
        }

        \app\service\AuditLog::write($request, 'order.pay_query', $res['updated'] ? '支付查单：已补记支付' : '支付查单', [
            'order_no' => (string) $order['order_no'],
            'pay_method' => (string) ($order['pay_method'] ?? ''),
            'provider' => (string) ($res['provider'] ?? ''),
            'supported' => (bool) ($res['supported'] ?? false),
            'paid' => (bool) ($res['paid'] ?? false),
            'status' => (string) ($res['status'] ?? ''),
            'amount' => (float) ($res['amount'] ?? 0),
            'transaction_id' => (string) ($res['transaction_id'] ?? ''),
            'updated' => (bool) ($res['updated'] ?? false),
            'msg' => (string) ($res['msg'] ?? ''),
        ], [
            'category' => 'order',
            'target_type' => 'order',
            'target_id' => $id,
            'order_no' => (string) $order['order_no'],
            'level' => $res['updated'] ? 1 : 2,
        ]);

        return json_ok($res, (string) ($res['msg'] ?? '查单完成'));
    }

    /**
     * POST /admin/order/batchPush {ids:[]}
     * 批量重推上游：仅处理待处理/异常订单，单次最多 30 单
     */
    public function batchPush(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.push')) {
            return $deny;
        }
        $ids = $this->batchIds($request);
        if ($ids === []) {
            return json_fail(422, '请选择订单');
        }
        if (count($ids) > 30) {
            return json_fail(422, '单次最多操作 30 个订单，请分批处理');
        }

        $baseUrl = rtrim((string) SettingService::get('site_url', ''), '/') ?: $request->domain();
        $success = [];
        $failed = [];
        $skipped = [];
        foreach ($ids as $id) {
            if (!DataScope::canAccessOrder($id, $request)) {
                $failed[] = ['id' => $id, 'msg' => '无权操作'];
                continue;
            }
            $order = Db::name('orders')->where('id', $id)->field('id, order_no, status')->find();
            if (!$order) {
                $failed[] = ['id' => $id, 'msg' => '订单不存在'];
                continue;
            }
            if ((int) $order['status'] === 4) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '订单失败，不可重提'];
                continue;
            }
            if (!in_array((int) $order['status'], [1, 5], true)) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '当前状态不可重推'];
                continue;
            }
            try {
                $res = OrderService::pushToChannel($id, $baseUrl, (string) $request->adminName);
            } catch (\Throwable $e) {
                $res = ['ok' => false, 'msg' => $e->getMessage()];
            }
            if (!empty($res['ok'])) {
                $success[] = ['id' => $id, 'order_no' => $order['order_no']];
            } else {
                $failed[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => (string) ($res['msg'] ?? '推送失败')];
            }
        }

        \app\service\AuditLog::write($request, 'order.batch_push', '批量重推上游', [
            'ids' => $ids,
            'success' => count($success),
            'failed' => count($failed),
            'skipped' => count($skipped),
        ], ['category' => 'order', 'level' => $failed ? 2 : 1]);

        return json_ok(compact('success', 'failed', 'skipped'), '批量重推完成');
    }

    /**
     * POST /admin/order/batchNote {ids:[], note}
     * 批量追加内部备注（不覆盖已有备注）
     */
    public function batchNote(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.note')) {
            return $deny;
        }
        $ids = $this->batchIds($request);
        if ($ids === []) {
            return json_fail(422, '请选择订单');
        }
        if (count($ids) > 30) {
            return json_fail(422, '单次最多操作 30 个订单，请分批处理');
        }
        $note = trim((string) $request->post('note', ''));
        if ($note === '') {
            return json_fail(422, '备注不能为空');
        }
        $note = mb_substr($note, 0, 1000);

        $done = 0;
        $skipped = [];
        foreach ($ids as $id) {
            if (!DataScope::canAccessOrder($id, $request)) {
                $skipped[] = ['id' => $id, 'msg' => '无权操作'];
                continue;
            }
            $order = Db::name('orders')->where('id', $id)->field('id, admin_note')->find();
            if (!$order) {
                $skipped[] = ['id' => $id, 'msg' => '订单不存在'];
                continue;
            }
            $old = trim((string) ($order['admin_note'] ?? ''));
            if ($old === '') {
                $new = $note;
            } else {
                // 保留本次追加内容，超出 2000 字时截断旧备注尾部
                $room = max(0, 2000 - mb_strlen($note) - 1);
                $oldKeep = $room > 0 ? mb_substr($old, 0, $room) : '';
                $new = $oldKeep === '' ? $note : $oldKeep . "\n" . $note;
            }
            Db::name('orders')->where('id', $id)->update([
                'admin_note' => $new,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            OrderService::addEvent($id, 'manual', '批量备注：' . mb_substr($note, 0, 40), ['note' => $note], (string) $request->adminName);
            $done++;
        }

        \app\service\AuditLog::write($request, 'order.batch_note', '批量追加内部备注', [
            'ids' => $ids,
            'done' => $done,
            'note' => $note,
        ], ['category' => 'order']);

        return json_ok(['done' => $done, 'skipped' => $skipped], "已为 {$done} 个订单追加备注");
    }

    /**
     * POST /admin/order/batchReassign {ids:[], admin_id}
     * 批量转交当前未完成的人工跟进任务（不改变订单推广归属）
     */
    public function batchReassign(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.assign')) {
            return $deny;
        }
        $ids = $this->batchIds($request);
        if ($ids === []) {
            return json_fail(422, '请选择订单');
        }
        if (count($ids) > 30) {
            return json_fail(422, '单次最多操作 30 个订单，请分批处理');
        }
        $targetId = (int) $request->post('admin_id', 0);
        if ($targetId > 0 && !Db::name('admins')->where('id', $targetId)->where('status', 1)->count()) {
            return json_fail(422, '目标员工不存在或已禁用');
        }

        $done = 0;
        $runs = 0;
        $skipped = [];
        foreach ($ids as $id) {
            if (!DataScope::canAccessOrder($id, $request)) {
                $skipped[] = ['id' => $id, 'msg' => '无权操作'];
                continue;
            }
            $activeRuns = Db::name('order_follow_runs')
                ->where('order_id', $id)
                ->where('node_type', 'manual')
                ->whereIn('status', [0, 1, 2])
                ->field('id')
                ->select()->toArray();
            if ($activeRuns === []) {
                $skipped[] = ['id' => $id, 'msg' => '无待处理人工跟进任务'];
                continue;
            }
            $runOk = 0;
            $lastMsg = '';
            foreach ($activeRuns as $run) {
                $res = \app\service\follow\FollowEngine::reassign(
                    (int) $run['id'],
                    $targetId,
                    (int) $request->adminId,
                    (string) $request->adminName
                );
                if (!empty($res['ok'])) {
                    $runs++;
                    $runOk++;
                } else {
                    $lastMsg = (string) ($res['msg'] ?? '转交失败');
                }
            }
            if ($runOk > 0) {
                $done++;
            } else {
                $skipped[] = ['id' => $id, 'msg' => $lastMsg ?: '转交失败'];
            }
        }

        \app\service\AuditLog::write($request, 'order.batch_reassign', '批量转交跟进', [
            'ids' => $ids,
            'target_admin_id' => $targetId,
            'orders' => $done,
            'runs' => $runs,
            'skipped' => count($skipped),
        ], ['category' => 'order']);

        return json_ok(['orders' => $done, 'runs' => $runs, 'skipped' => $skipped], "已转交 {$done} 个订单的跟进任务");
    }

    /**
     * POST /admin/order/batchUpdateStatus {ids:[], status?, active_status?, reason?}
     * 批量修改主状态 / 激活状态（本地字段，不自动重推上游）
     */
    public function batchUpdateStatus(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.edit')) {
            return $deny;
        }
        $ids = $this->batchIds($request);
        if ($ids === []) {
            return json_fail(422, '请选择订单');
        }
        if (count($ids) > 30) {
            return json_fail(422, '单次最多修改 30 个订单，请分批处理');
        }

        $statusRaw = $request->post('status', '');
        $activeRaw = $request->post('active_status', '');
        $hasStatus = $statusRaw !== '' && $statusRaw !== null;
        $hasActive = $activeRaw !== '' && $activeRaw !== null;
        if (!$hasStatus && !$hasActive) {
            return json_fail(422, '请选择要修改的状态');
        }
        $status = $hasStatus ? (int) $statusRaw : null;
        if ($hasStatus && !isset(OrderService::STATUS_LABELS[$status])) {
            return json_fail(422, '主状态不正确');
        }
        $active = $hasActive ? (int) $activeRaw : null;
        if ($hasActive && !in_array($active, [1, 2], true)) {
            return json_fail(422, '激活状态不正确');
        }
        if ($hasStatus && $status === 4 && !Rbac::can((int) $request->adminId, 'order.cancel')) {
            return json_fail(403, '没有取消订单权限');
        }
        if ($hasStatus && $status === 3 && !Rbac::can((int) $request->adminId, 'order.settle')) {
            return json_fail(403, '没有置为完成的权限');
        }
        if ($hasActive && $active === 2 && !Rbac::can((int) $request->adminId, 'order.activate')) {
            return json_fail(403, '没有标记已激活权限');
        }
        $reason = trim((string) $request->post('reason', ''));
        $reason = $reason !== '' ? mb_substr($reason, 0, 255) : '';

        $done = 0;
        $skipped = [];
        foreach ($ids as $id) {
            if (!DataScope::canAccessOrder($id, $request)) {
                $skipped[] = ['id' => $id, 'msg' => '无权操作'];
                continue;
            }
            $order = Db::name('orders')->where('id', $id)->field(
                'id, order_no, status, active_status, charge_status, number_status, ship_status, archived_at, activation_time'
            )->find();
            if (!$order) {
                $skipped[] = ['id' => $id, 'msg' => '订单不存在'];
                continue;
            }
            if (!empty($order['archived_at'])) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '已归档订单请先恢复'];
                continue;
            }

            $newStatus = $hasStatus ? (int) $status : (int) $order['status'];
            $newActive = $hasActive ? (int) $active : ($order['active_status'] !== null ? (int) $order['active_status'] : null);
            if ($newStatus === 3 && $newActive !== 2) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '设为已完成需同时标记已激活'];
                continue;
            }
            if ($newStatus === 4 && $hasActive && $active === 2) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '订单失败不可标记激活'];
                continue;
            }
            if ($newActive === 1 && $newStatus === 3) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '已完成订单不可取消激活'];
                continue;
            }

            $update = ['updated_at' => date('Y-m-d H:i:s')];
            $labels = [];
            if ($hasStatus && (int) $order['status'] !== $status) {
                $update['status'] = $status;
                $labels[] = '主状态→' . (OrderService::STATUS_LABELS[$status] ?? $status);
            }
            if ($hasActive && (int) ($order['active_status'] ?? 0) !== $active) {
                $update['active_status'] = $active;
                if ($active === 2) {
                    // 已激活同时同步号码状态；已充值则直接为 3
                    $derived = (int) ($order['charge_status'] ?? 0) === 2 ? 3 : 2;
                    $update['number_status'] = max($derived, (int) ($order['number_status'] ?? 0));
                    if (empty($order['activation_time'])) {
                        $update['activation_time'] = date('Y-m-d H:i:s');
                    }
                } else {
                    $update['number_status'] = 1;
                    $update['activation_time'] = null;
                }
                $labels[] = '激活状态→' . ($active === 2 ? '已激活' : '未激活');
            }
            // 已完成 + 已激活的订单补齐激活时间/号码状态，避免历史脏数据继续空着
            if ($newStatus === 3 && $newActive === 2) {
                if (empty($order['activation_time']) && empty($update['activation_time'])) {
                    $update['activation_time'] = date('Y-m-d H:i:s');
                }
                if ((int) ($order['number_status'] ?? 0) < 2 && !isset($update['number_status'])) {
                    $update['number_status'] = 2;
                }
            }
            if ($labels === [] && count($update) > 1) {
                $labels[] = '补全激活信息';
            }
            if (count($labels) === 0) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '状态未变化'];
                continue;
            }

            Db::name('orders')->where('id', $id)->update($update);
            OrderService::addEvent($id, 'manual', '批量修改：' . implode('；', $labels), [
                'status' => $status,
                'active_status' => $active,
                'reason' => $reason,
            ], (string) $request->adminName);
            $done++;
        }

        \app\service\AuditLog::write($request, 'order.batch_update_status', '批量修改订单状态', [
            'ids' => $ids,
            'status' => $status,
            'active_status' => $active,
            'reason' => $reason,
            'updated' => $done,
            'skipped' => count($skipped),
        ], ['category' => 'order']);

        return json_ok(['updated' => $done, 'skipped' => $skipped], "已修改 {$done} 个订单");
    }

    /**
     * POST /admin/order/batchArchive {ids:[], reason?}
     * 批量归档终态订单（已完成 / 订单失败），只从默认列表隐藏，不删数据
     */
    public function batchArchive(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.archive')) {
            return $deny;
        }
        $ids = $this->batchIds($request);
        if ($ids === []) {
            return json_fail(422, '请选择订单');
        }
        if (count($ids) > 100) {
            return json_fail(422, '单次最多归档 100 个订单，请分批处理');
        }
        $reason = trim((string) $request->post('reason', ''));
        $reason = $reason !== '' ? mb_substr($reason, 0, 255) : '';
        $now = date('Y-m-d H:i:s');

        // 有退款处理中 / 活跃跟进任务的订单先排除，避免把待处理事项藏起来
        $refundBusy = array_flip(array_map('intval', Db::name('refund_requests')
            ->whereIn('order_id', $ids)
            ->whereIn('status', [1, 2])
            ->column('order_id')));
        $followBusy = array_flip(array_map('intval', Db::name('order_follow_runs')
            ->whereIn('order_id', $ids)
            ->whereIn('status', [0, 1, 2])
            ->column('order_id')));
        $instanceBusy = array_flip(array_map('intval', Db::name('order_follow_instances')
            ->whereIn('order_id', $ids)
            ->where('status', 1)
            ->column('order_id')));

        $done = 0;
        $skipped = [];
        foreach ($ids as $id) {
            if (!DataScope::canAccessOrder($id, $request)) {
                $skipped[] = ['id' => $id, 'msg' => '无权操作'];
                continue;
            }
            $order = Db::name('orders')
                ->where('id', $id)
                ->field('id, order_no, status, archived_at')
                ->find();
            if (!$order) {
                $skipped[] = ['id' => $id, 'msg' => '订单不存在'];
                continue;
            }
            if (!empty($order['archived_at'])) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '订单已归档'];
                continue;
            }
            if (!in_array((int) $order['status'], [3, 4], true)) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '仅已完成 / 订单失败可归档'];
                continue;
            }
            if (isset($refundBusy[$id])) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '有处理中的退款'];
                continue;
            }
            if (isset($followBusy[$id]) || isset($instanceBusy[$id])) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '有进行中的跟进任务'];
                continue;
            }

            Db::name('orders')->where('id', $id)->update([
                'archived_at'    => $now,
                'archived_by'    => (int) $request->adminId,
                'archive_reason' => $reason !== '' ? $reason : null,
                'updated_at'     => $now,
            ]);
            OrderService::addEvent($id, 'manual', '订单已归档' . ($reason !== '' ? '：' . mb_substr($reason, 0, 40) : ''), [
                'reason' => $reason,
            ], (string) $request->adminName);
            $done++;
        }

        \app\service\AuditLog::write($request, 'order.batch_archive', '批量归档订单', [
            'ids' => $ids,
            'archived' => $done,
            'reason' => $reason,
            'skipped' => count($skipped),
        ], ['category' => 'order']);

        return json_ok(['archived' => $done, 'skipped' => $skipped], "已归档 {$done} 个订单");
    }

    /**
     * POST /admin/order/batchUnarchive {ids:[]}
     * 批量恢复已归档订单
     */
    public function batchUnarchive(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.archive')) {
            return $deny;
        }
        $ids = $this->batchIds($request);
        if ($ids === []) {
            return json_fail(422, '请选择订单');
        }
        if (count($ids) > 100) {
            return json_fail(422, '单次最多恢复 100 个订单，请分批处理');
        }

        $done = 0;
        $skipped = [];
        foreach ($ids as $id) {
            if (!DataScope::canAccessOrder($id, $request)) {
                $skipped[] = ['id' => $id, 'msg' => '无权操作'];
                continue;
            }
            $order = Db::name('orders')
                ->where('id', $id)
                ->field('id, order_no, archived_at')
                ->find();
            if (!$order) {
                $skipped[] = ['id' => $id, 'msg' => '订单不存在'];
                continue;
            }
            if (empty($order['archived_at'])) {
                $skipped[] = ['id' => $id, 'order_no' => $order['order_no'], 'msg' => '订单未归档'];
                continue;
            }

            Db::name('orders')->where('id', $id)->update([
                'archived_at'    => null,
                'archived_by'    => null,
                'archive_reason' => null,
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);
            OrderService::addEvent($id, 'manual', '订单已恢复（取消归档）', null, (string) $request->adminName);
            $done++;
        }

        \app\service\AuditLog::write($request, 'order.batch_unarchive', '批量恢复归档订单', [
            'ids' => $ids,
            'restored' => $done,
            'skipped' => count($skipped),
        ], ['category' => 'order']);

        return json_ok(['restored' => $done, 'skipped' => $skipped], "已恢复 {$done} 个订单");
    }

    /**
     * POST /admin/order/purgePreview {ids:[]}
     * 彻底删除前置校验：返回每单是否可删及阻止原因
     */
    public function purgePreview(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.purge')) {
            return $deny;
        }
        if (!DataScope::orderAll($request)) {
            return json_fail(403, '仅拥有全系统订单查看权限的账号可彻底删除订单');
        }
        $ids = $this->batchIds($request);
        if ($ids === []) {
            return json_fail(422, '请选择订单');
        }
        if (count($ids) > 20) {
            return json_fail(422, '单次最多彻底删除 20 个订单，请分批处理');
        }
        return json_ok($this->analyzePurge($ids, $request, true));
    }

    /**
     * POST /admin/order/batchPurge {ids:[]}
     * 物理删除订单及推送、事件、跟进、退款、回调等关联记录（不可恢复）
     */
    public function batchPurge(Request $request)
    {
        if ($deny = Rbac::guard($request, 'order.purge')) {
            return $deny;
        }
        if (!DataScope::orderAll($request)) {
            return json_fail(403, '仅拥有全系统订单查看权限的账号可彻底删除订单');
        }
        $ids = $this->batchIds($request);
        if ($ids === []) {
            return json_fail(422, '请选择订单');
        }
        if (count($ids) > 20) {
            return json_fail(422, '单次最多彻底删除 20 个订单，请分批处理');
        }
        $purgeReason = trim((string) $request->post('reason', ''));
        $purgeReason = $purgeReason !== '' ? mb_substr($purgeReason, 0, 255) : null;

        $preview = $this->analyzePurge($ids, $request);
        $blocked = array_values(array_filter($preview['items'], static fn ($item) => !$item['eligible']));
        if ($blocked !== []) {
            $first = $blocked[0];
            return json_fail(422, '有 ' . count($blocked) . ' 个订单不满足彻底删除条件：'
                . ($first['order_no'] ?: ('#' . $first['id'])) . '（' . implode('；', $first['reasons']) . '）');
        }

        $result = Db::transaction(function () use ($ids, $request, $purgeReason) {
            $now = date('Y-m-d H:i:s');
            $orders = Db::name('orders')
                ->whereIn('id', $ids)
                ->lock(true)
                ->select()->toArray();
            $byId = [];
            foreach ($orders as $order) {
                $byId[(int) $order['id']] = $order;
            }

            $counts = [
                'pushes' => 0, 'events' => 0, 'follow_logs' => 0, 'follow_runs' => 0,
                'follow_instances' => 0, 'notifications' => 0, 'callbacks' => 0,
                'refunds' => 0, 'apizes' => 0, 'risk_hits' => 0,
            ];
            $deleted = 0;
            $orderNos = [];
            $photoOrders = [];
            $expressNos = [];

            foreach ($ids as $id) {
                $order = $byId[$id] ?? null;
                if (!$order) {
                    throw new RuntimeException('订单 #' . $id . ' 不存在，已取消本次删除');
                }
                // 事务内重新校验，避免预览后状态变化
                $reasons = $this->purgeBlockReasons($order, $request);
                if ($reasons !== []) {
                    throw new RuntimeException('订单 ' . $order['order_no'] . ' 不满足彻底删除条件：' . implode('；', $reasons));
                }

                $orderNo = (string) $order['order_no'];
                $orderNos[] = $orderNo;
                $photoOrders[] = $order;
                $expressNo = trim((string) ($order['express_no'] ?? ''));
                if ($expressNo !== '') {
                    $expressNos[$expressNo] = $expressNo;
                }

                // 通知（含投递明细）
                $notifyIds = Db::name('notifications')
                    ->where(function ($q) use ($id, $orderNo) {
                        $q->where(['ref_type' => 'order', 'ref_id' => $id]);
                        if ($orderNo !== '') {
                            $q->whereOr('order_no', $orderNo);
                        }
                    })
                    ->column('id');
                if ($notifyIds !== []) {
                    Db::name('notification_deliveries')->whereIn('notification_id', $notifyIds)->delete();
                    Db::name('notifications')->whereIn('id', $notifyIds)->delete();
                    $counts['notifications'] += count($notifyIds);
                }

                // 渠道日志：出站/入站都按订单号搜索 request/response，一并清理
                if ($orderNo !== '') {
                    $counts['callbacks'] += (int) Db::name('channel_logs')
                        ->where(function ($q) use ($orderNo) {
                            $q->whereRaw("JSON_SEARCH(`request`, 'one', ?) IS NOT NULL", [$orderNo])
                                ->whereOrRaw("JSON_SEARCH(`response`, 'one', ?) IS NOT NULL", [$orderNo]);
                        })
                        ->delete();
                }

                // 退款申请、ApiZes 调用、风控命中：按订单直接清理
                $counts['refunds'] += (int) Db::name('refund_requests')->where('order_id', $id)->delete();
                $counts['apizes'] += (int) Db::name('apizes_logs')->where('order_id', $id)->delete();
                $counts['risk_hits'] += (int) Db::name('risk_hits')
                    ->where(function ($q) use ($id, $orderNo) {
                        $q->where('order_id', $id);
                        if ($orderNo !== '') {
                            $q->whereOr('order_no', $orderNo);
                        }
                    })
                    ->delete();

                $counts['follow_logs'] += (int) Db::name('order_follow_logs')->where('order_id', $id)->delete();
                $counts['follow_runs'] += (int) Db::name('order_follow_runs')->where('order_id', $id)->delete();
                $counts['follow_instances'] += (int) Db::name('order_follow_instances')->where('order_id', $id)->delete();
                $counts['pushes'] += (int) Db::name('order_pushes')->where('order_id', $id)->delete();
                $counts['events'] += (int) Db::name('order_events')->where('order_id', $id)->delete();

                // 墓碑：保留最小信息，订单号永不复用
                Db::name('order_purge_logs')->insert([
                    'order_id' => $id,
                    'order_no' => $orderNo,
                    'status' => (int) ($order['status'] ?? 0),
                    'product_id' => (int) ($order['product_id'] ?? 0) ?: null,
                    'order_created_at' => $order['created_at'] ?? null,
                    'purged_by' => (int) $request->adminId,
                    'purged_by_name' => (string) $request->adminName,
                    'reason' => $purgeReason,
                    'purged_at' => $now,
                ]);

                Db::name('orders')->where('id', $id)->delete();
                $deleted++;
            }

            // 物流订阅：同一运单号还被其他订单引用时保留，只解绑被删订单
            foreach ($expressNos as $expressNo) {
                $left = (int) Db::name('orders')->where('express_no', $expressNo)->count();
                if ($left === 0) {
                    Db::name('logistics_subscriptions')->where('express_no', $expressNo)->delete();
                } else {
                    Db::name('logistics_subscriptions')
                        ->where('express_no', $expressNo)
                        ->whereIn('first_order_id', $ids)
                        ->update(['first_order_id' => null, 'updated_at' => $now]);
                }
            }

            // 物理删除是不可恢复动作，审计级别用 3（错误级），不会被数据清理任务删除
            \app\service\AuditLog::write($request, 'order.batch_purge', '彻底删除订单', [
                'order_nos' => $orderNos,
                'deleted' => $deleted,
                'reason' => $purgeReason,
                'relations' => $counts,
            ], ['category' => 'order', 'level' => 3, 'target_type' => 'order']);

            return [
                'deleted' => $deleted,
                'order_nos' => $orderNos,
                'relations' => $counts,
                'photo_orders' => $photoOrders,
            ];
        });

        // 订单行已删除后再清理照片：referenced() 不会再命中自己
        $photosDeleted = 0;
        foreach (($result['photo_orders'] ?? []) as $order) {
            $photosDeleted += ImageGc::gcDeletedOrder($order);
        }
        unset($result['photo_orders']);
        $result['photos_deleted'] = $photosDeleted;

        return json_ok($result, '已彻底删除 ' . $result['deleted'] . ' 个订单');
    }

    /** 彻底删除前的逐单校验 */
    /**
     * 彻底删除不再按业务状态拦截（自营场景，管理员自行判断）
     * 只保留权限、数据范围、订单存在性由调用方校验。
     */
    private function purgeBlockReasons(array $order, Request $request): array
    {
        return [];
    }

    /** 为预览组装每单的可删状态；$withSummary=true 时附带关联数据量统计 */
    private function analyzePurge(array $ids, Request $request, bool $withSummary = false): array
    {
        $rows = Db::name('orders')->whereIn('id', $ids)
            ->field('id, order_no, status, created_at, archived_at, archived_by, archive_reason,
                pay_status, pay_amount, pay_transaction_id, recharge_amount,
                financial_status, commission, express_no, photos')
            ->select()->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['id']] = $row;
        }

        $items = [];
        $eligible = 0;
        foreach ($ids as $id) {
            $order = $map[$id] ?? null;
            if (!$order) {
                $items[] = [
                    'id' => $id, 'order_no' => '', 'statusText' => '',
                    'eligible' => false, 'reasons' => ['订单不存在'],
                ];
                continue;
            }
            $reasons = $this->purgeBlockReasons($order, $request);
            $ok = $reasons === [];
            if ($ok) {
                $eligible++;
            }
            $items[] = [
                'id' => $id,
                'order_no' => (string) $order['order_no'],
                'statusText' => OrderService::STATUS_LABELS[(int) $order['status']] ?? '',
                'eligible' => $ok,
                'reasons' => $reasons,
            ];
        }

        $result = [
            'total' => count($ids),
            'eligible' => $eligible,
            'blocked' => count($ids) - $eligible,
            'items' => $items,
        ];
        if ($withSummary) {
            $result['summary'] = $this->purgeSummary(array_values($map));
        }
        return $result;
    }

    /**
     * 彻底删除预览：统计将被清理的关联数据量
     *
     * @param array<int,array> $orders 存在的订单行（含 id/order_no/photos/express_no）
     */
    private function purgeSummary(array $orders): array
    {
        $ids = array_values(array_map(static fn ($o) => (int) $o['id'], $orders));
        $orderNos = array_values(array_filter(array_map(static fn ($o) => (string) $o['order_no'], $orders)));
        if ($ids === []) {
            return [
                'orders' => 0, 'refunds' => 0, 'pushes' => 0, 'events' => 0, 'follow' => 0,
                'notifications' => 0, 'channel_logs' => 0, 'apizes' => 0, 'risk_hits' => 0,
                'photos' => 0, 'photos_local' => 0, 'photos_cloud' => 0, 'logistics' => 0,
            ];
        }

        $followLogs = (int) Db::name('order_follow_logs')->whereIn('order_id', $ids)->count();
        $followRuns = (int) Db::name('order_follow_runs')->whereIn('order_id', $ids)->count();
        $followInstances = (int) Db::name('order_follow_instances')->whereIn('order_id', $ids)->count();

        $notifyQuery = Db::name('notifications');
        $notifyQuery->where(function ($q) use ($ids, $orderNos) {
            $q->where('ref_type', 'order')->whereIn('ref_id', $ids);
            foreach ($orderNos as $orderNo) {
                $q->whereOr('order_no', $orderNo);
            }
        });
        $notifications = (int) $notifyQuery->count();

        $riskQuery = Db::name('risk_hits');
        $riskQuery->where(function ($q) use ($ids, $orderNos) {
            $q->whereIn('order_id', $ids);
            foreach ($orderNos as $orderNo) {
                $q->whereOr('order_no', $orderNo);
            }
        });
        $riskHits = (int) $riskQuery->count();

        $channelLogs = 0;
        foreach ($orderNos as $orderNo) {
            $channelLogs += (int) Db::name('channel_logs')
                ->where(function ($q) use ($orderNo) {
                    $q->whereRaw("JSON_SEARCH(`request`, 'one', ?) IS NOT NULL", [$orderNo])
                        ->whereOrRaw("JSON_SEARCH(`response`, 'one', ?) IS NOT NULL", [$orderNo]);
                })
                ->count();
        }

        $photosLocal = 0;
        $photosCloud = 0;
        foreach ($orders as $order) {
            $photos = $order['photos'] ?? [];
            if (is_string($photos)) {
                $photos = json_decode($photos, true) ?: [];
            }
            if (!is_array($photos)) {
                continue;
            }
            foreach ($photos as $photo) {
                $file = trim((string) (is_array($photo) ? ($photo['file'] ?? '') : ''));
                if ($file === '') {
                    continue;
                }
                if (str_starts_with($file, '/storage/')) {
                    $photosLocal++;
                } else {
                    $photosCloud++;
                }
            }
        }

        $logistics = 0;
        $expressNos = array_values(array_unique(array_filter(array_map(
            static fn ($o) => trim((string) ($o['express_no'] ?? '')),
            $orders
        ))));
        foreach ($expressNos as $expressNo) {
            $other = (int) Db::name('orders')
                ->where('express_no', $expressNo)
                ->whereNotIn('id', $ids)
                ->count();
            if ($other === 0) {
                $logistics += (int) Db::name('logistics_subscriptions')->where('express_no', $expressNo)->count();
            }
        }

        return [
            'orders' => count($ids),
            'refunds' => (int) Db::name('refund_requests')->whereIn('order_id', $ids)->count(),
            'pushes' => (int) Db::name('order_pushes')->whereIn('order_id', $ids)->count(),
            'events' => (int) Db::name('order_events')->whereIn('order_id', $ids)->count(),
            'follow' => $followLogs + $followRuns + $followInstances,
            'notifications' => $notifications,
            'channel_logs' => $channelLogs,
            'apizes' => (int) Db::name('apizes_logs')->whereIn('order_id', $ids)->count(),
            'risk_hits' => $riskHits,
            'photos' => $photosLocal + $photosCloud,
            'photos_local' => $photosLocal,
            'photos_cloud' => $photosCloud,
            'logistics' => $logistics,
        ];
    }

    /** 默认只看未归档；archived=1 看已归档；archived=-1 看全部 */
    private function applyArchiveFilter($query, string $archived): void
    {
        if ($archived === '1') {
            $query->whereNotNull('archived_at');
            return;
        }
        if ($archived === '-1' || strtolower($archived) === 'all') {
            return;
        }
        $query->whereNull('archived_at');
    }

    /** 批量接口 ids 参数规范化（上限由各接口校验） */
    private function batchIds(Request $request): array
    {
        $ids = $request->post('ids', []);
        if (!is_array($ids)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
    }

    /**
     * POST /admin/order/refund  发起退款（仅「已支付」订单，且只支持全额、仅一次）
     * body: {id, reason?}
     */
    public function refund(Request $request)
    {
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)->field('id, order_no, pay_status, pay_amount, pay_method')->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        if ((int) $order['pay_status'] !== 1) {
            return json_fail(422, '只有「已支付」的订单可以退款');
        }
        if ((float) $order['pay_amount'] <= 0) {
            return json_fail(422, '免费订单无需退款');
        }
        if (\app\service\refund\RefundRequestService::hasPriorRefund($id)) {
            return json_fail(422, '该订单已有退款记录，不能重复退款');
        }

        // 只允许全额退款：金额由服务端按实付金额决定，不信任前端传值
        $paid = round((float) $order['pay_amount'], 2);
        $reason = trim((string) $request->post('reason', ''));

        $res = \app\service\pay\PayService::refund($id, $paid, $reason, (string) $request->adminName);
        if ($res['ok']) {
            // 后台全额退款后，同步关闭客户已提交的退款申请
            \app\service\refund\RefundRequestService::markRefundedByOrder(
                $id,
                (string) ($res['refund_no'] ?? ''),
                (string) ($res['msg'] ?? '后台直接退款'),
                (string) ($res['refund_id'] ?? ''),
                (int) $request->adminId,
                (string) $request->adminName
            );
        }
        \app\service\AuditLog::write($request, 'order.refund', $res['ok'] ? '订单退款成功' : '订单退款失败', [
            'order_no' => (string) $order['order_no'],
            'amount'   => $paid,
            'reason'   => $reason,
            'ok'       => $res['ok'],
            'msg'      => $res['msg'],
        ], [
            'category'    => 'order',
            'target_type' => 'order',
            'target_id'   => $id,
            'order_no'    => (string) $order['order_no'],
            'level'       => $res['ok'] ? 1 : 2,
        ]);
        if (!$res['ok']) {
            return json_fail(422, $res['msg']);
        }
        return json_ok(['msg' => $res['msg'], 'amount' => $paid]);
    }

    /**
     * POST /admin/order/checkExpress  物流轨迹查询（ApiZes）
     * body: {id, expressCode?}
     */
    public function checkExpress(Request $request)
    {
        $id  = (int) $request->post('id', 0);
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        $no = trim((string) $order['express_no']);
        if ($no === '') {
            return json_fail(422, '该订单还没有物流单号');
        }

        // 物流订阅已有缓存时直接返回，避免每次打开弹窗都消耗 ApiZes 查询次数
        $refresh = (bool) $request->post('refresh', false);
        if (!$refresh) {
            $sub = \app\service\logistics\ExpressSubscribeService::findByExpressNo($no);
            if ($sub) {
                $sub = \app\service\logistics\ExpressSubscribeService::decorate($sub);
                if (!empty($sub['details'])) {
                    return json_ok([
                        'express_no' => $no,
                        'company'    => (string) ($sub['express_company'] ?: $order['express_company']),
                        'logo'       => (string) ($sub['logo'] ?? ''),
                        'traces'     => $sub['details'],
                        'source'     => 'subscription',
                        'updated_at' => (string) ($sub['updatedAt'] ?? ''),
                        'statusText' => (string) ($sub['statusText'] ?? ''),
                        'statusColor' => (string) ($sub['statusColor'] ?? ''),
                    ]);
                }
            }
        }

        try {
            $client = SettingService::apiZes('order_query', $id, (string) $request->adminName);
            $res    = $client->express(
                $no,
                (string) $request->post('expressCode', 'auto'),
                (string) $order['receiver_phone'],
            );
            $raw = $res['raw'];
            /**
             * ApiZes 物流接口存在两种结构：
             *   1) detect_result.data.list / traces
             *   2) detect_result.logisticsList（京东等）
             * 且快递公司名在 detect_result.expressName。
             */
            $detect = is_array($raw['detect_result'] ?? null) ? $raw['detect_result'] : [];
            $data = is_array($detect['data'] ?? null)
                ? $detect['data']
                : (is_array($raw['data'] ?? null) ? $raw['data'] : []);
            $traces = $data['list'] ?? $data['traces']
                ?? $detect['logisticsList'] ?? $raw['logisticsList'] ?? [];
            if (!is_array($traces)) {
                $traces = [];
            }
            $result = [
                'express_no' => (string) ($detect['number'] ?? $no),
                // 公司名与 logo 以 ApiZes 返回为准，失败再回退订单里手填的快递公司
                'company'    => (string) ($detect['expressName'] ?? $data['company'] ?? $order['express_company']),
                'logo'       => (string) ($detect['logo'] ?? ''),
                'traces'     => array_values($traces),
                'source'     => 'apizes',
                'updated_at' => date('Y-m-d H:i:s'),
                'raw'        => $raw,
            ];
            // 如果该运单已订阅，顺手把实时查询结果写入订阅缓存，回调丢失时也能看到
            \app\service\logistics\ExpressSubscribeService::cacheManualQuery($order, $result);
            $latest = $result['traces'][0] ?? [];
            OrderService::addEvent($id, 'query', '查询物流轨迹：' . $no, [
                'express_no'  => $no,
                'company'     => (string) $result['company'],
                'trace_count' => count($result['traces']),
                'latest_time' => (string) ($latest['time'] ?? $latest['ftime'] ?? ''),
                'latest_text' => (string) ($latest['context'] ?? $latest['desc'] ?? $latest['status'] ?? ''),
            ], (string) $request->adminName);
            return json_ok($result);
        } catch (\Throwable $e) {
            OrderService::addEvent($id, 'query', '查询物流轨迹失败：' . $no, [
                'error' => $e->getMessage(),
            ], (string) $request->adminName);
            return json_fail(422, $e->getMessage());
        }
    }

    /** POST /admin/order/markActivated 人工标记已激活（本地履约） */
    public function markActivated(Request $request)
    {
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order || !in_array((int) $order['status'], [2], true)) {
            return json_fail(422, '仅「已提交」状态可标记激活');
        }
        $shipNow = (int) ($order['ship_status'] ?? 1);
        $numberStatus = (int) ($order['charge_status'] ?? 0) === 2 ? 3 : 2;
        Db::name('orders')->where('id', $id)->update([
            'status'          => $shipNow >= 2 ? 3 : 2, // 发货+激活齐 → 已完成
            'active_status'   => 2,
            'number_status'   => $numberStatus,
            'activation_time' => date('Y-m-d H:i:s'),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);
        OrderService::addEvent($id, 'manual', '人工标记已激活', null, (string) $request->adminName);
        \app\service\AuditLog::write($request, 'order.mark_activated', '标记订单已激活', [], [
            'category'    => 'order',
            'target_type' => 'order',
            'target_id'   => $id,
            'order_no'    => (string) ($order['order_no'] ?? ''),
        ]);
        return json_ok();
    }

    /** POST /admin/order/settle 置为结算：财务状态=已结算，订单状态=已完成 */
    public function settle(Request $request)
    {
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        if ((int) $order['status'] === 4) {
            return json_fail(422, '订单失败状态不可置为已结算');
        }
        if ((int) ($order['financial_status'] ?? 0) === 2 && (int) $order['status'] === 3) {
            return json_ok(['already' => true]);
        }

        Db::name('orders')->where('id', $id)->update([
            'financial_status' => 2,
            'status'           => 3, // 已完成
            'updated_at'       => date('Y-m-d H:i:s'),
        ]);
        OrderService::addEvent($id, 'manual', '人工置为已结算（订单已完成）', null, (string) $request->adminName);
        \app\service\AuditLog::write($request, 'order.settle', '置订单为已结算', [], [
            'category'    => 'order',
            'target_type' => 'order',
            'target_id'   => $id,
            'order_no'    => (string) ($order['order_no'] ?? ''),
        ]);
        return json_ok();
    }

    /** POST /admin/order/uploadPhoto 管理端上传临时照片（multipart file）→ 返回 token */
    public function uploadPhoto(Request $request)
    {
        $file = $request->file('file');
        if (!$file) {
            return json_fail(422, '请选择照片文件');
        }
        try {
            return json_ok(OrderPhotoService::storeUploadedFile($file));
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        } catch (\Throwable $e) {
            return json_fail(500, '照片保存失败，请重试');
        }
    }

    /**
     * POST /admin/order/resendPhotos 修改材料照片
     *
     * body: {id, photos:{idcard_front:token,...}, sync_only?:0|1}
     *
     * 本地保存永远优先成功；上游同步是尽力而为：
     *   - 无渠道 / 渠道不支持补传 → local_saved=true, upstream_synced=null
     *   - 上游失败 → local_saved=true, upstream_synced=false（HTTP 仍 200）
     */
    public function resendPhotos(Request $request)
    {
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }

        $tokens = (array) $request->post('photos', []);
        $syncOnly = (int) $request->post('sync_only', 0) === 1;

        try {
            $result = OrderPhotoService::save($order, $tokens, (string) $request->adminName, $syncOnly);
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }

        \app\service\AuditLog::write(
            $request,
            'order.photo_update',
            $syncOnly ? '重试同步订单照片到上游' : '修改订单材料照片',
            [
                'changed'         => $result['changed'],
                'local_saved'     => $result['local_saved'],
                'upstream_synced' => $result['upstream_synced'],
                'upstream_msg'    => $result['upstream_msg'],
            ],
            [
                'category'    => 'order',
                'target_type' => 'order',
                'target_id'   => $id,
                'order_no'    => (string) ($order['order_no'] ?? ''),
                'level'       => $result['upstream_synced'] === false ? 2 : 1,
            ]
        );

        return json_ok($result);
    }

    /**
     * POST /admin/order/photoLink 获取/重新生成客户照片上传链接
     * body: {id, regenerate?:0|1}
     */
    public function photoLink(Request $request)
    {
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }

        $regenerate = (int) $request->post('regenerate', 0) === 1;
        try {
            $link = OrderPhotoService::issueLink($order, $regenerate, (string) $request->domain());
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }

        \app\service\AuditLog::write(
            $request,
            'order.photo_link',
            $link['regenerated'] ? '重新生成客户照片上传链接' : '获取客户照片上传链接',
            ['expires_at' => $link['expires_at'], 'regenerated' => $link['regenerated']],
            [
                'category'    => 'order',
                'target_type' => 'order',
                'target_id'   => $id,
                'order_no'    => (string) ($order['order_no'] ?? ''),
            ]
        );

        return json_ok([
            'url'         => $link['url'],
            'expires_at'  => $link['expires_at'],
            'regenerated' => $link['regenerated'],
        ]);
    }

    /**
     * 旧版订单导出入口已停用：统一迁移到「数据导出」中心
     * （避免绕过脱敏权限与导出历史，直接调旧接口不再返回数据）
     */
    public function export(Request $request)
    {
        return json_fail(410, '订单导出入口已迁移至「数据导出」页面，请前往该页面创建导出任务');
    }

    /** 身份证明文（后台列表展示，按业务要求不打码） */
    /**
     * 列表用的身份证展示值：**打码**
     *
     * 方法名一直叫 maskIdcard，早期实现却直接返回明文（名不副实）。
     * 列表按行渲染、外发截图风险高，这里统一打码；需要明文时
     * 前端调 detail?reveal=1，会写一条「后台查看身份证明文」审计事件。
     */
    private function maskIdcard(array $row): string
    {
        if (empty($row['receiver_idcard_hash'])) {
            return '-';
        }
        try {
            return mask_idcard(Crypto::decryptIdcard((string) ($row['receiver_idcard_cipher'] ?? '')));
        } catch (\Throwable) {
            return '***';
        }
    }

    /** 从身份证计算年龄 */
    private function calcAge(array $row): ?int
    {
        if (empty($row['receiver_idcard_hash'])) {
            return null;
        }
        try {
            $plain = Crypto::decryptIdcard((string) ($row['receiver_idcard_cipher'] ?? ''));
            if (strlen($plain) < 14) {
                return null;
            }
            $birth = substr($plain, 6, 8);
            $age = (int) date('Y') - (int) substr($birth, 0, 4);
            if ((int) date('md') < (int) substr($birth, 4, 4)) {
                $age--;
            }
            return $age > 0 && $age < 120 ? $age : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** 照片外链域名：优先 settings.site_url，回退请求域名 */
    private function photoBaseUrl(Request $request): string
    {
        $siteUrl = (string) SettingService::get('site_url', '');
        return $siteUrl !== '' ? SettingService::siteRoot($siteUrl) : $request->domain();
    }

    /**
     * 上游原报文脱敏：身份证 / 手机号 / 姓名 / 地址
     * 查单原报文只用于排障，不能绕过「查看身份证明文」权限直接暴露完整信息。
     */
    private function maskRawText(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return (string) json_encode(
                $this->maskRawValue($decoded),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }
        // 非 JSON 文本兜底：18 位身份证、11 位手机号
        return (string) preg_replace(
            ['/\b(\d{4})\d{10}(\d{4})\b/u', '/\b(1[3-9]\d)\d{4}(\d{4})\b/u'],
            ['$1**********$2', '$1****$2'],
            $raw
        );
    }

    private function maskRawValue(mixed $value, string $key = ''): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->maskRawValue($v, strtolower((string) $k));
            }
            return $out;
        }
        if (!is_string($value) || $value === '') {
            return $value;
        }

        // 先按值特征兜底，避免上游字段名不固定
        if (preg_match('/^\d{17}[\dXx]$/', $value)) {
            return substr($value, 0, 4) . str_repeat('*', 10) . substr($value, -4);
        }
        if (preg_match('/^1[3-9]\d{9}$/', $value)) {
            return substr($value, 0, 3) . '****' . substr($value, -4);
        }
        if (preg_match('/^(idcard|id_card|idnum|id_num|idno|id_no|certno|cert_no|certificateno|certificate_no)$/', $key)) {
            return mb_strlen($value) >= 8
                ? mb_substr($value, 0, 4) . str_repeat('*', 10) . mb_substr($value, -4)
                : '***';
        }
        if (preg_match('/^(phone|mobile|moblie|tel|telephone|receiver_phone|contact_phone)$/', $key)) {
            return mb_strlen($value) >= 7
                ? mb_substr($value, 0, 3) . '****' . mb_substr($value, -4)
                : '***';
        }
        if (preg_match('/^(name|realname|real_name|username|fullname|receiver_name|receiver|contact_name|id_name|cert_name)$/', $key)) {
            return mb_substr($value, 0, 1) . str_repeat('*', max(1, mb_strlen($value) - 1));
        }
        if (str_contains($key, 'address')) {
            return mb_substr($value, 0, 6) . '***';
        }
        return $value;
    }
}
