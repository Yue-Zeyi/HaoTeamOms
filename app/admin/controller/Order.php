<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\ImageStore;
use app\service\OrderService;
use app\service\Rbac;
use app\service\DataScope;
use app\service\SettingService;
use app\service\channel\ChannelManager;
use app\service\http\ChannelHttpException;
use app\service\Crypto;
use RuntimeException;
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

        $query = Db::name('orders');
        // 数据范围：无 order.view.all 时只看自己推广的订单
        DataScope::applyOrder($query, $request);

        // 独立字段精确/模糊筛选（支持多条件 AND 组合，互不干扰）
        $textFilters = [
            'orderNo'         => ['order_no', 'like'],
            'channelOrderNo'  => ['channel_order_no', 'like'],
            'receiverPhone'   => ['receiver_phone', '='],
            'selectNumber'    => ['select_number', '='],
            'receiverName'    => ['receiver_name', 'like'],
            'iccid'           => ['iccid', 'like'],
            'expressNo'       => ['express_no', 'like'],
            // 支付/备注类
            'noteKeyword'     => ['admin_note', 'like'],
            'payTxnId'        => ['pay_transaction_id', 'like'],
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
        if ($request->get('status', '') !== '') {
            $query->where('status', (int) $request->get('status'));
        }
        if ($request->get('pushStatus', '') !== '') {
            $query->where('push_status', (int) $request->get('pushStatus'));
        }
        if ($request->get('payStatus', '') !== '') {
            $query->where('pay_status', (int) $request->get('payStatus'));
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
                $q->name('products')->where('operator', $operator)->field('id');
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
        // 订单来源筛选：推广用户（?u=）或销售渠道（?c=）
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

        $page     = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('pageSize', 15)));

        $total = (clone $query)->count();
        $list  = $query->order('id', 'desc')->page($page, $pageSize)
            ->field('id, order_no, product_id, channel_id, channel_order_no, product_snapshot,
                receiver_name, receiver_phone,
                receiver_idcard_cipher, receiver_idcard_hash,
                receiver_province, receiver_city, receiver_district, receiver_address,
                receiver_province_code, receiver_city_code, receiver_district_code,
                select_number, status, push_status, push_count, reject_reason, upstream_status_text,
                ship_status, active_status, charge_status,
                number_status, financial_status, financial_reason,
                express_company, express_no, iccid, activation_time, recharge_amount,
                commission, rebate_type, source, promo_channel_id, promo_channel_name,
                promo_user_id, promo_user_name, promo_user_code,
                admin_note, create_ip, create_ua,
                pay_status, pay_amount, pay_method, pay_transaction_id, pay_time,
                submitted_at, completed_at, created_at')
            ->select()
            ->each(function (&$row) {
                $snapshot = is_string($row['product_snapshot']) ? (json_decode($row['product_snapshot'], true) ?: []) : [];
                $row['product_title']   = (string) ($snapshot['title'] ?? '');
                // 产品类型：快照优先（历史订单可能没有，回查产品表）
                $row['productType']     = (string) ($snapshot['product_type'] ?? '');
                if ($row['productType'] === '') {
                    $row['productType'] = (string) (Db::name('products')->where('id', $row['product_id'])->value('product_type') ?? 'sim');
                }
                $row['statusText']      = OrderService::STATUS_LABELS[(int) $row['status']] ?? '';
                $row['numberText']      = $row['number_status'] !== null ? (OrderService::NUMBER_STATUS_LABELS[(int) $row['number_status']] ?? '') : '';
                $row['financialText']   = $row['financial_status'] !== null ? (OrderService::FINANCIAL_STATUS_LABELS[(int) $row['financial_status']] ?? '') : '';
                $row['pushText']        = [0 => '未推送', 1 => '已推送', 2 => '推送失败'][(int) $row['push_status']] ?? '';
                $row['shipText']        = [1 => '未发货', 2 => '已发货', 3 => '已签收'][(int) ($row['ship_status'] ?? 0)] ?? '';
                $row['activeText']      = [1 => '未激活', 2 => '已激活'][(int) ($row['active_status'] ?? 0)] ?? '';
                $row['chargeText']      = [1 => '未充值', 2 => '已充值'][(int) ($row['charge_status'] ?? 0)] ?? '';
                $row['idcardAge']       = $this->calcAge($row);
                // 产品渠道信息（上游渠道名 + 编码 + 渠道备注）
                $prod = Db::name('products')->where('id', $row['product_id'])
                    ->field('channel_id, channel_product_code, channel_note, source_type')->find();
                $row['channelProductCode'] = (string) ($prod['channel_product_code'] ?? '');
                $row['channelNote']        = (string) ($prod['channel_note'] ?? '');
                $row['channelName']        = (int) ($prod['channel_id'] ?? 0) > 0
                    ? (string) (Db::name('channels')->where('id', $prod['channel_id'])->value('name') ?? '') : '';
                $row['rebateText']      = [1 => '月返', 2 => '秒返'][(int) ($row['rebate_type'] ?? 0)] ?? '';
                // 运营商 + 产品类型（订单「产品类型」列显示「移动/号卡」）
                $opMap = ['mobile' => '移动', 'unicom' => '联通', 'telecom' => '电信', 'broadcast' => '广电'];
                $opKey = (string) ($snapshot['operator'] ?? '');
                $row['operator']     = $opKey;
                $row['operatorText'] = $opMap[$opKey] ?? '';
                $row['typeText']     = $row['productType'] === 'broadband' ? '宽带' : '号卡';
                $row['productTypeText'] = ($row['operatorText'] !== '' ? $row['operatorText'] : '')
                    . ($row['operatorText'] !== '' ? '/' : '') . $row['typeText'];
                // 销售渠道：优先用下单时快照（渠道改名不影响历史），为空则取当前名
                $row['promoChannelId']   = $row['promo_channel_id'] !== null ? (int) $row['promo_channel_id'] : null;
                $row['promoChannelName'] = (string) ($row['promo_channel_name'] ?? '');
                if ($row['promoChannelName'] === '' && $row['promoChannelId']) {
                    $row['promoChannelName'] = (string) (Db::name('sales_channels')->where('id', $row['promoChannelId'])->value('name') ?? '');
                }

                // 推广用户（业绩归属，?u= 维度）：快照优先，缺失则回查
                $row['promoUserId']   = $row['promo_user_id'] !== null ? (int) $row['promo_user_id'] : null;
                $row['promoUserName'] = (string) ($row['promo_user_name'] ?? '');
                if ($row['promoUserName'] === '' && $row['promoUserId']) {
                    $row['promoUserName'] = (string) (Db::name('admins')->where('id', $row['promoUserId'])->value('name') ?? '');
                }
                $row['promoUserCode'] = (string) ($row['promo_user_code'] ?? '');
                // 渠道维度（?c=）另行展示，前端分别着色
                $row['receiverIdcard']  = $this->maskIdcard($row);
                // 密文与哈希不出接口（前端用不到，避免无谓扩散）
                unset($row['receiver_idcard_cipher'], $row['receiver_idcard_hash']);
                // 支付信息（免费单：已支付 + 0 + 免费）
                $row['payText']     = \app\service\pay\PayService::STATUS_LABELS[(int) ($row['pay_status'] ?? 0)] ?? '';
                $row['payMethodText'] = \app\service\pay\PayService::methodLabel((string) ($row['pay_method'] ?? ''));
                unset($row['product_snapshot']);
                return $row;
            });

        // 各状态角标
        $badges = Db::name('orders')->group('status')->column('COUNT(*) AS n', 'status');

        return json_ok([
            'list'     => $list,
            'total'    => $total,
            'page'     => $page,
            'pageSize' => $pageSize,
            'badges'   => [
                1 => $badges[1] ?? 0, 2 => $badges[2] ?? 0, 3 => $badges[3] ?? 0,
                4 => $badges[4] ?? 0, 5 => $badges[5] ?? 0, 6 => $badges[6] ?? 0,
            ],
        ]);
    }

    /** GET /admin/order/detail?id= 详情（含事件时间线/推送记录/照片） */
    public function detail(Request $request)
    {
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

        // 身份证：默认脱敏；显式 reveal=1 时解密明文并记录审计事件
        $reveal = (int) $request->get('reveal', 0) === 1;
        $masked = '';
        if (!empty($row['receiver_idcard_cipher'])) {
            $plain  = Crypto::decryptIdcard($row['receiver_idcard_cipher']);
            $masked = mask_idcard($plain);
            if ($reveal) {
                $row['receiver_idcard_plain'] = $plain;
                // detail 里带上订单号：追查泄露时一眼能定位是哪一单（只记单号，不记明文）
                OrderService::addEvent($id, 'manual', '后台查看身份证明文', [
                    'order_no' => (string) $row['order_no'],
                ], (string) $request->adminName);
            }
        }
        $row['receiver_idcard_masked'] = $masked;
        unset($row['receiver_idcard_cipher'], $row['receiver_idcard_hash']);

        $row['photos']        = is_string($row['photos']) ? (json_decode($row['photos'], true) ?: (object) []) : (object) [];
        $row['product_snapshot'] = is_string($row['product_snapshot']) ? (json_decode($row['product_snapshot'], true) ?: (object) []) : (object) [];
        $row['statusText']    = OrderService::STATUS_LABELS[(int) $row['status']] ?? '';
        $row['numberText']    = $row['number_status'] !== null ? (OrderService::NUMBER_STATUS_LABELS[(int) $row['number_status']] ?? '') : '';
        $row['financialText'] = $row['financial_status'] !== null ? (OrderService::FINANCIAL_STATUS_LABELS[(int) $row['financial_status']] ?? '') : '';
        $row['payText']       = \app\service\pay\PayService::STATUS_LABELS[(int) ($row['pay_status'] ?? 0)] ?? '';
        $row['payMethodText'] = \app\service\pay\PayService::methodLabel((string) ($row['pay_method'] ?? ''));

        // 上游渠道信息（详情抽屉展示用）
        $prod = Db::name('products')->where('id', (int) $row['product_id'])
            ->field('channel_id, channel_product_code, channel_note')->find();
        $row['channelName'] = !empty($row['channel_id'])
            ? (string) (Db::name('channels')->where('id', $row['channel_id'])->value('name') ?? '')
            : '';
        $row['channelProductCode'] = (string) ($prod['channel_product_code'] ?? '');
        $row['channelNote'] = (string) ($prod['channel_note'] ?? '');
        $row['rebateText'] = [1 => '月返', 2 => '秒返'][(int) ($row['rebate_type'] ?? 0)] ?? '';

        $events = Db::name('order_events')->where('order_id', $id)->order('id', 'desc')->select();
        $pushes = Db::name('order_pushes')->where('order_id', $id)->order('id', 'desc')->select();

        return json_ok(['order' => $row, 'events' => $events, 'pushes' => $pushes]);
    }

    /** POST /admin/order/push 推送上游（首次或重推） */
    public function push(Request $request)
    {
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $newProductId = (int) $request->post('productId', 0);

        // 重提时若指定了新产品，切换订单关联产品（失败则回滚）
        $rollback = null;
        if ($newProductId > 0) {
            $rollback = Db::name('orders')->where('id', $id)->find();
            $product = Db::name('products')->where('id', $newProductId)->where('status', 1)->find();
            if (!$product) {
                return json_fail(422, '目标产品不存在或未上架');
            }
            if (empty($product['channel_product_code'])) {
                return json_fail(422, '该产品为纯本地产品，无法推送到上游');
            }
            Db::name('orders')->where('id', $id)->update([
                'product_id'      => $newProductId,
                'channel_id'      => (int) $product['channel_id'],
                'commission'      => $product['upstream_commission'],
                'rebate_type'     => $product['rebate_type'],
                'product_snapshot' => json_encode([
                    'title' => $product['title'], 'subtitle' => $product['subtitle'],
                    'monthly_fee' => $product['monthly_fee'], 'data_general' => $product['data_general'],
                ], JSON_UNESCAPED_UNICODE),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);
            OrderService::addEvent($id, 'manual', '重提切换产品为：' . $product['title'], null, (string) $request->adminName);
        }

        try {
            $baseUrl = $this->photoBaseUrl($request);
            $result  = OrderService::pushToChannel($id, $baseUrl, (string) $request->adminName);
            \app\service\AuditLog::write($request, 'order.push', $result['ok'] ? '推送订单到上游成功' : '推送订单到上游失败', [
                'order_no'    => (string) ($order['order_no'] ?? ''),
                'product_id'  => $newProductId ?: null,
                'ok'          => $result['ok'],
                'msg'         => $result['msg'] ?? '',
            ], [
                'category'    => 'order',
                'target_type' => 'order',
                'target_id'   => $id,
                'order_no'    => (string) ($order['order_no'] ?? ''),
                'level'       => $result['ok'] ? 1 : 2,
            ]);
        } catch (\Throwable $e) {
            return json_fail(500, '推送异常: ' . $e->getMessage());
        }
        if (!$result['ok'] && $rollback !== null) {
            // 重提失败：回滚产品切换，避免订单被改到失败的产品上
            Db::name('orders')->where('id', $id)->update([
                'product_id'       => $rollback['product_id'],
                'channel_id'       => $rollback['channel_id'],
                'commission'       => $rollback['commission'],
                'rebate_type'      => $rollback['rebate_type'],
                'product_snapshot' => $rollback['product_snapshot'],
                'updated_at'       => date('Y-m-d H:i:s'),
            ]);
            OrderService::addEvent($id, 'manual', '重提失败，产品已回滚为 ' . ($rollback['product_id']), null, (string) $request->adminName);
        }

        return $result['ok'] ? json_ok(null, $result['msg']) : json_fail(422, $result['msg']);
    }

    /**
     * POST /admin/order/update 编辑订单（仅待处理/异常状态允许修改收件信息）
     * 允许改：收件人姓名/手机/身份证/收货地址/选号/内部备注
     * 身份证变更时重新加密+计算哈希；已推送订单改资料会记录事件提醒重推
     */
    public function update(Request $request)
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
            // 行政区划编码（6 位国标）；名称改动后由下方统一重算，允许传空
            'receiver_province_code' => ['省份编码', 6],
            'receiver_city_code' => ['城市编码', 6],
            'receiver_district_code' => ['区县编码', 6],
            'select_number' => ['选号', 20],
            'admin_note' => ['内部备注', 2000],
            'source' => ['推广来源', 50],
            'express_company' => ['物流公司', 50],
            'express_no' => ['物流单号', 50],
            'iccid' => ['ICCID', 30],
            'reject_reason' => ['异常原因', 255],
        ] as $field => [$label, $maxLen]) {
            if (!array_key_exists($field, $request->post())) {
                continue;
            }
            $val = trim((string) $request->post($field, ''));
            $val = $val === '' ? null : mb_substr($val, 0, $maxLen);
            if ((string) $order[$field] !== (string) $val) {
                $update[$field] = $val;
                $changed[] = $label;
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
            if ($st >= 1 && $st <= 5 && $st !== (int) $order['status']) {
                $update['status'] = $st;
                $changed[] = '主状态→' . (OrderService::STATUS_LABELS[$st] ?? $st);
            }
        }
        foreach (['number_status' => '号码状态', 'financial_status' => '财务状态',
                  'ship_status' => '发货状态', 'active_status' => '激活状态', 'charge_status' => '充值状态'] as $f => $label) {
            if (array_key_exists($f, $request->post())) {
                $v = $request->post($f);
                $v = ($v === '' || $v === null) ? null : (int) $v;
                if ($order[$f] !== $v) {
                    $update[$f] = $v;
                    $changed[] = $label;
                }
            }
        }
        // 手工把发货状态改为已发货时，首次记录发货时间
        if (isset($update['ship_status']) && (int) $update['ship_status'] >= 2 && empty($order['completed_at'])) {
            $update['completed_at'] = date('Y-m-d H:i:s');
        }
        // 发货 + 激活齐 → 自动推进到已完成
        $effShip2 = isset($update['ship_status']) ? (int) $update['ship_status'] : (int) ($order['ship_status'] ?? 0);
        $effActive2 = isset($update['active_status']) ? (int) $update['active_status'] : (int) ($order['active_status'] ?? 0);
        if ($effShip2 >= 2 && $effActive2 === 2 && !isset($update['status'])) {
            $update['status'] = 3;
        }
        if (array_key_exists('commission', $request->post())) {
            $v = $request->post('commission');
            $v = ($v === '' || $v === null) ? null : round((float) $v, 2);
            if ((string) $order['commission'] !== (string) $v) {
                $update['commission'] = $v;
                $changed[] = '佣金';
            }
        }
        if (array_key_exists('recharge_amount', $request->post())) {
            $v = $request->post('recharge_amount');
            $v = ($v === '' || $v === null) ? null : round((float) $v, 2);
            if ((string) $order['recharge_amount'] !== (string) $v) {
                $update['recharge_amount'] = $v;
                $changed[] = '首充金额';
            }
        }

        // 支付信息（人工修正/补录线下收款）
        if (array_key_exists('pay_status', $request->post())) {
            $v = (int) $request->post('pay_status');
            if ($v >= 0 && $v <= 3 && $v !== (int) $order['pay_status']) {
                $update['pay_status'] = $v;
                $changed[] = '支付状态→' . (\app\service\pay\PayService::STATUS_LABELS[$v] ?? $v);
                if ($v === 1 && empty($order['pay_time'])) {
                    $update['pay_time'] = date('Y-m-d H:i:s');
                }
            }
        }
        if (array_key_exists('pay_amount', $request->post())) {
            $v = $request->post('pay_amount');
            $v = ($v === '' || $v === null) ? 0 : round((float) $v, 2);
            if (abs((float) $order['pay_amount'] - $v) > 0.001) {
                $update['pay_amount'] = $v;
                $changed[] = '支付金额';
            }
        }
        if (array_key_exists('pay_transaction_id', $request->post())) {
            $v = trim((string) $request->post('pay_transaction_id', ''));
            $v = $v === '' ? null : mb_substr($v, 0, 64);
            if ((string) $order['pay_transaction_id'] !== (string) $v) {
                $update['pay_transaction_id'] = $v;
                $changed[] = '支付交易号';
            }
        }
        if (array_key_exists('pay_method', $request->post())) {
            $v = trim((string) $request->post('pay_method', ''));
            $v = $v === '' ? null : $v;
            if (!in_array($v, [null, 'alipay', 'wxpay', 'epay', 'free'], true)) {
                return json_fail(422, '支付方式不支持');
            }
            if ((string) $order['pay_method'] !== (string) $v) {
                $update['pay_method'] = $v;
                $changed[] = '支付方式';
            }
        }

        if ($changed === []) {
            return json_ok(['changed' => 0]);
        }

        Db::name('orders')->where('id', $id)->update($update);

        $msg = '编辑订单：' . implode('、', $changed);
        if ((int) $order['push_status'] === 1) {
            $msg .= '（已推送上游，资料变更后需重新推送）';
        }
        OrderService::addEvent($id, 'manual', $msg, null, (string) $request->adminName);
        \app\service\AuditLog::write($request, 'order.update', '编辑订单', [
            'fields'  => $changed,
            'changes' => array_intersect_key($update, array_flip(array_keys($update))),
        ], [
            'category'    => 'order',
            'target_type' => 'order',
            'target_id'   => $id,
            'order_no'    => (string) ($order['order_no'] ?? ''),
        ]);

        return json_ok(['changed' => count($changed), 'fields' => $changed]);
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
        Db::name('orders')->where('id', $id)->update(['admin_note' => mb_substr($note, 0, 2000)]);
        OrderService::addEvent($id, 'manual', '修改内部备注', ['note' => $note], (string) $request->adminName);
        return json_ok();
    }

    /** POST /admin/order/cancel 取消订单（待处理/处理中/异常可取消） */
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
            return json_fail(422, '已完成/订单失败的订单不可操作');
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
        if ($company === '' || $no === '') {
            return json_fail(422, '快递公司和中通单号都要填');
        }
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        $updateExpress = [
            'express_company' => mb_substr($company, 0, 50),
            'express_no'      => mb_substr($no, 0, 50),
            'ship_status'     => max((int) ($order['ship_status'] ?? 1), 2), // 至少已发货
            'updated_at'      => date('Y-m-d H:i:s'),
        ];
        // 发货 + 已激活 → 推进到「已完成」；否则主状态不动（发货由 ship_status 表达）
        if (($updateExpress['ship_status'] >= 2) && (int) ($order['active_status'] ?? 1) === 2) {
            $updateExpress['status'] = 3;
        }
        // 首次发货才记录发货时间
        if (empty($order['completed_at'])) {
            $updateExpress['completed_at'] = date('Y-m-d H:i:s');
        }
        Db::name('orders')->where('id', $id)->update($updateExpress);
        OrderService::addEvent($id, 'manual', "人工填入物流：{$company} {$no}", null, (string) $request->adminName);
        \app\service\AuditLog::write($request, 'order.set_express', '填写物流信息', [
            'company' => $company, 'express_no' => $no,
        ], [
            'category'    => 'order',
            'target_type' => 'order',
            'target_id'   => $id,
            'order_no'    => (string) ($order['order_no'] ?? ''),
        ]);
        return json_ok();
    }

    /**
     * POST /admin/order/checkOnline  实时在网查询（ApiZes）
     * body: {id} 取订单的选号/收件手机号
     */
    public function checkOnline(Request $request)
    {
        $id = (int) $request->post('id', 0);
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
            OrderService::addEvent($id, 'query', '查询实时在网：' . $mobile, $res, (string) $request->adminName);
            return json_ok([
                'mobile'  => $mobile,
                'status'  => $res['status'],
                'carrier' => $res['carrier'],
                'area'    => $res['area'],
                'inNet'   => in_array($res['status'], ['1', '在网', 'normal', 'online'], true),
                'raw'     => $res['raw'],
            ]);
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    /**
     * POST /admin/order/refund  发起退款（仅「已支付」订单）
     * body: {id, amount?, reason?}
     * amount 留空 = 全额退款
     */
    public function refund(Request $request)
    {
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $order = Db::name('orders')->where('id', $id)->field('id, pay_status, pay_amount, pay_method')->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        if ((int) $order['pay_status'] !== 1) {
            return json_fail(422, '只有「已支付」的订单可以退款');
        }

        $paid = (float) $order['pay_amount'];
        $amountRaw = $request->post('amount', '');
        $amount = ($amountRaw === '' || $amountRaw === null) ? $paid : round((float) $amountRaw, 2);
        $reason = trim((string) $request->post('reason', ''));

        $res = \app\service\pay\PayService::refund($id, $amount, $reason, (string) $request->adminName);
        \app\service\AuditLog::write($request, 'order.refund', $res['ok'] ? '订单退款成功' : '订单退款失败', [
            'order_no' => (string) $order['order_no'],
            'amount'   => $amount,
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
        return json_ok(['msg' => $res['msg'], 'amount' => $amount]);
    }

    /**
     * POST /admin/order/checkExpress  物流轨迹查询（ApiZes）
     * body: {id, expressCode?}
     */
    public function checkExpress(Request $request)
    {
        $id  = (int) $request->post('id', 0);
        $order = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        $no = trim((string) $order['express_no']);
        if ($no === '') {
            return json_fail(422, '该订单还没有物流单号');
        }

        try {
            $client = SettingService::apiZes('order_query', $id, (string) $request->adminName);
            $res    = $client->express(
                $no,
                (string) $request->post('expressCode', 'auto'),
                (string) $order['receiver_phone'],
            );
            $raw = $res['raw'];
            // ApiZes 常见结构：detect_result.data.{company,number,list[{time,status}]}
            $data = $raw['detect_result']['data'] ?? $raw['data'] ?? [];
            $traces = $data['list'] ?? $data['traces'] ?? [];
            return json_ok([
                'express_no' => $no,
                'company'    => $data['company'] ?? $order['express_company'],
                'traces'     => $traces,
                'raw'        => $raw,
            ]);
        } catch (\Throwable $e) {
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
        Db::name('orders')->where('id', $id)->update([
            'status'          => $shipNow >= 2 ? 3 : 2, // 发货+激活齐 → 已完成
            'active_status'   => 2,
            'number_status'   => 2,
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

    /** POST /admin/order/uploadPhoto 管理端上传重传照片（multipart file）→ 返回 token */
    public function uploadPhoto(Request $request)
    {
        $file = $request->file('file');
        if (!$file || !$file->isValid()) {
            return json_fail(422, '请选择照片文件');
        }
        $ext = strtolower($file->getOriginalExtension());
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return json_fail(422, '仅支持 JPG/PNG/WebP');
        }
        try {
            $saved = ImageStore::saveFromBinary(
                (string) file_get_contents($file->getPathname()),
                'image/' . ($ext === 'jpeg' ? 'jpg' : $ext),
                'photos_tmp',
            );
        } catch (\Throwable $e) {
            return json_fail(500, '保存失败');
        }
        return json_ok(['token' => pathinfo(basename($saved['path']), PATHINFO_FILENAME)]);
    }

    /** POST /admin/order/resendPhotos 重传三照/第四照 body: {id, photos:{idcard_front:token,...}} */
    public function resendPhotos(Request $request)
    {
        // 数据范围：无 order.view.all 时只能操作自己推广的订单
        $id = (int) ($request->get('id') ?: $request->post('id', 0));
        if ($id > 0 && !DataScope::canAccessOrder($id, $request)) {
            return json_fail(403, '无权操作该订单（不在你的推广范围内）');
        }
        $tokens = (array) $request->post('photos', []);
        $order  = Db::name('orders')->where('id', $id)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        if (empty($order['channel_id'])) {
            return json_fail(422, '纯本地订单无上游，直接更新照片即可');
        }

        // token 转正 + 替换 photos JSON
        //
        // 注意：不能用 rename()，因为照片要落到当前配置的存储驱动（可能在云端），
        // 跨介质 rename 不成立。走「读 → 写 → 删」与 OrderService::materializePhotos 一致。
        $current = is_string($order['photos']) ? (json_decode($order['photos'], true) ?: []) : [];
        $tmpDir  = public_path() . 'storage/photos_tmp';
        $photos  = [];
        foreach ($tokens as $key => $token) {
            $token = strtolower(trim((string) $token));
            if (!preg_match('/^[0-9a-f]{32}$/', $token) || !isset(OrderService::PHOTO_LABELS[$key])) {
                continue;
            }
            $matches = glob($tmpDir . '/' . $token . '.*');
            if (!$matches) {
                return json_fail(422, '照片已过期，请重新上传');
            }
            $tmpFile = $matches[0];
            $ext  = strtolower(pathinfo($tmpFile, PATHINFO_EXTENSION));
            $binary = (string) file_get_contents($tmpFile);
            if ($binary === '') {
                return json_fail(422, '照片读取失败，请重新上传');
            }
            $mime = match ($ext) {
                'png'  => 'image/png',
                'webp' => 'image/webp',
                'gif'  => 'image/gif',
                default => 'image/jpeg',
            };

            // 落到当前存储驱动（本地或云端），返回可访问 URL
            $path = \app\service\storage\Manager::put("photos/{$token}.{$ext}", $binary, $mime);
            @unlink($tmpFile);

            $photos[$key] = ['file' => $path, 'token' => $token, 'size' => strlen($binary)];
        }
        if ($photos === []) {
            return json_fail(422, '没有有效的照片 token');
        }
        // 记录被替换的旧照片，等 DB 更新后再清理（顺序很重要，见下）
        $stalePhotos = [];
        foreach (array_keys($photos) as $key) {
            $oldFile = (string) ($current[$key]['file'] ?? '');
            if ($oldFile !== '') $stalePhotos[] = $oldFile;
        }

        $newPhotos = array_merge($current, $photos);
        Db::name('orders')->where('id', $id)->update([
            'photos'     => json_encode($newPhotos, JSON_UNESCAPED_UNICODE),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        /**
         * 清理被替换的旧照片
         *
         * 必须在 DB 更新之后：ImageGc::referenced() 会查 orders.photos，
         * 旧值还在库里时会命中自己，导致文件永远删不掉。
         *
         * 走 ImageGc 而不是直接 unlink：它会检查全库引用，
         * 避免同一张照片被多个订单共用时误删。
         */
        if ($stalePhotos !== []) {
            \app\service\ImageGc::deleteMany($stalePhotos, "重传照片替换 #{$id}");
        }

        // 调上游重传：按渠道要求的形态准备照片
        //
        //   url       → 键名转 picFaceUrl/picBackUrl...（多数上游）
        //   base64    → 含 data:image 前缀的字符串（172）
        //   multipart → PhotoAsset 对象，适配器自己取 binary() 上传（极团）
        $channel = ChannelManager::makeById((int) $order['channel_id']);
        $mode = $channel->photoMode();

        $resendPayload = [];
        foreach ($photos as $key => $p) {
            $asset = \app\service\storage\PhotoAsset::fromStored((string) $p['file']);
            if ($asset === null) continue;
            $resendPayload[$key] = match ($mode) {
                'base64'    => $asset->base64(),
                'multipart' => $asset,
                default     => $asset->url(),
            };
        }

        try {
            $target = $order['channel_order_no'] ?: Db::name('order_pushes')->where('order_id', $id)->order('id', 'desc')->value('api_order_id');
            $channel->resendPhotos((string) $target, $resendPayload);
        } catch (ChannelHttpException $e) {
            OrderService::addEvent($id, 'photo_resend', '重传照片失败：' . $e->getMessage(), null, (string) $request->adminName);
            return json_fail(422, '照片已替换本地，上游重传失败: ' . $e->getMessage());
        }

        OrderService::addEvent($id, 'photo_resend', '重传照片：' . implode('、', array_map(
            fn ($k) => OrderService::PHOTO_LABELS[$k], array_keys($photos)
        )), null, (string) $request->adminName);
        return json_ok();
    }

    /**
     * GET /admin/order/export CSV 导出（复用列表筛选条件，七维状态列）
     * 注意：导出含客户手机号，身份证仅打码，不输出明文
     */
    public function export(Request $request)
    {
        $query = Db::name('orders');

        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('order_no', "%{$keyword}%")
                  ->whereOr('receiver_phone', $keyword)
                  ->whereOr('channel_order_no', $keyword)
                  ->whereOr('select_number', $keyword);
            });
        }
        if ($request->get('status', '') !== '') {
            $query->where('status', (int) $request->get('status'));
        }
        if ($request->get('productId', '') !== '') {
            $query->where('product_id', (int) $request->get('productId'));
        }
        foreach (['createdAtStart' => '>=', 'createdAtEnd' => '<='] as $field => $op) {
            $val = (string) $request->get($field, '');
            if ($val !== '') {
                $query->where('created_at', $op, $field === 'createdAtEnd' ? $val . ' 23:59:59' : $val . ' 00:00:00');
            }
        }

        $rows = $query->order('id', 'desc')->limit(10000)->select();

        $header = ['订单号', '产品', '客户姓名', '手机号', '身份证(打码)', '收货地区', '详细地址', '选号',
            '主状态', '推送状态', '推送次数', '驳回原因', '号码状态', '财务状态', '物流公司', '物流单号',
            'ICCID', '激活时间', '首充金额', '佣金', '结算规则', '来源', '下单IP',
            '支付状态', '支付金额', '支付方式', '支付平台交易号', '支付时间',
            '下单时间'];

        $csv = "\xEF\xBB\xBF" . implode(',', $header) . "\n"; // BOM 保证 Excel 中文不乱码
        foreach ($rows as $r) {
            $snapshot = is_string($r['product_snapshot']) ? (json_decode($r['product_snapshot'], true) ?: []) : [];
            $idcardMasked = '';
            if (!empty($r['receiver_idcard_cipher'])) {
                try {
                    $idcardMasked = mask_idcard(Crypto::decryptIdcard((string) $r['receiver_idcard_cipher']));
                } catch (\Throwable) {
                    $idcardMasked = '***';
                }
            }
            $line = [
                $r['order_no'],
                (string) ($snapshot['title'] ?? ''),
                $r['receiver_name'],
                $r['receiver_phone'],
                $idcardMasked,
                $r['receiver_province'] . $r['receiver_city'] . $r['receiver_district'],
                $r['receiver_address'],
                (string) ($r['select_number'] ?? ''),
                OrderService::STATUS_LABELS[(int) $r['status']] ?? '',
                [0 => '未推送', 1 => '已推送', 2 => '推送失败'][(int) $r['push_status']] ?? '',
                (string) $r['push_count'],
                (string) ($r['reject_reason'] ?? ''),
                $r['number_status'] !== null ? (OrderService::NUMBER_STATUS_LABELS[(int) $r['number_status']] ?? '') : '',
                $r['financial_status'] !== null ? (OrderService::FINANCIAL_STATUS_LABELS[(int) $r['financial_status']] ?? '') : '',
                (string) ($r['express_company'] ?? ''),
                (string) ($r['express_no'] ?? ''),
                (string) ($r['iccid'] ?? ''),
                (string) ($r['activation_time'] ?? ''),
                (string) ($r['recharge_amount'] ?? ''),
                (string) ($r['commission'] ?? ''),
                [1 => '月返', 2 => '秒返'][(int) $r['rebate_type']] ?? '',
                (string) ($r['source'] ?? ''),
                (string) ($r['create_ip'] ?? ''),
                \app\service\pay\PayService::STATUS_LABELS[(int) ($r['pay_status'] ?? 0)] ?? '',
                number_format((float) ($r['pay_amount'] ?? 0), 2, '.', ''),
                \app\service\pay\PayService::methodLabel((string) ($r['pay_method'] ?? '')),
                (string) ($r['pay_transaction_id'] ?? ''),
                (string) ($r['pay_time'] ?? ''),
                (string) $r['created_at'],
            ];
            // CSV 转义：含逗号/引号/换行时加引号并转义内部引号
            $csv .= implode(',', array_map(function ($v) {
                $v = (string) $v;
                return preg_match('/[",\n\r]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
            }, $line)) . "\n";
        }

        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="orders_' . date('YmdHis') . '.csv"',
        ]);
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
        $siteUrl = trim((string) Db::name('settings')->where('s_key', 'site_url')->value('s_value'));
        $siteUrl = trim((string) json_decode($siteUrl ?: '""', true));
        return $siteUrl !== '' ? $siteUrl : $request->domain();
    }
}
