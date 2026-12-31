<?php
declare(strict_types=1);

namespace app\service\openapi;

use app\service\Crypto;
use app\service\OrderPhotoService;
use app\service\OrderService;
use app\service\pay\PayService;
use app\service\ProductType;
use app\service\product\ProductSpecService;
use app\service\Region;
use app\service\risk\RuleEngine;
use app\service\RiskService;
use RuntimeException;
use think\facade\Db;
use think\facade\Log;

/**
 * 开放 API 订单：下单、查询、补照片、异步推送上游、事件回调
 */
final class OrderApiService
{
    /** 下单（同步创建本地订单 + 扣余额；上游推送异步执行） */
    public static function create(array $channel, array $input, string $ip, string $ua = ''): array
    {
        $clientId = (int) $channel['id'];
        $apiOrderId = trim((string) ($input['api_order_id'] ?? ''));
        if ($apiOrderId === '') {
            throw new RuntimeException('api_order_id 必填');
        }
        if (mb_strlen($apiOrderId) > 64) {
            throw new RuntimeException('api_order_id 最多 64 个字符');
        }

        $existing = self::findByApiOrderId($clientId, $apiOrderId);
        if ($existing) {
            return ['existing' => true, 'order' => $existing];
        }

        $productId = (int) ($input['product_id'] ?? 0);
        $product = ProductService::findExposed($productId);
        if (!$product) {
            throw new RuntimeException('产品不存在或未开放 API');
        }
        if ((int) $product['status'] !== 1) {
            throw new RuntimeException('该产品已下架');
        }
        if ((int) ($product['service_mode'] ?? 0) !== 0) {
            throw new RuntimeException('该产品为跳转办理产品，不支持通过开放 API 下单');
        }

        // 多规格商品：商品配置了规格时必须传有效的 spec_id
        $selectedSpec = ProductSpecService::findForOrder((int) $product['id'], (int) ($input['spec_id'] ?? 0));
        $specId = (int) ($selectedSpec['id'] ?? 0);
        $specName = $specId > 0 ? (string) ($selectedSpec['spec_name'] ?? '') : '';
        $specDesc = $specId > 0 ? (string) ($selectedSpec['spec_desc'] ?? '') : '';
        $specUpstreamCode = $specId > 0 ? trim((string) ($selectedSpec['upstream_code'] ?? '')) : '';

        $isDevice = ProductType::isDevice((string) $product['product_type']);
        $name = trim((string) ($input['receiver_name'] ?? ''));
        $phone = preg_replace('/\D/', '', (string) ($input['receiver_phone'] ?? '')) ?: '';
        $idcard = strtoupper(preg_replace('/\s+/', '', (string) ($input['receiver_idcard'] ?? '')) ?: '');
        $province = trim((string) ($input['receiver_province'] ?? ''));
        $city = trim((string) ($input['receiver_city'] ?? ''));
        $district = trim((string) ($input['receiver_district'] ?? ''));
        $address = trim((string) ($input['receiver_address'] ?? ''));
        if ($name === '' || mb_strlen($name) > 50) {
            throw new RuntimeException('收件人姓名不正确');
        }
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
            throw new RuntimeException('收件人手机号格式不正确');
        }
        if ($province === '' || $city === '' || $district === '' || $address === '') {
            throw new RuntimeException('收货省市区和详细地址必填');
        }
        if (!$isDevice && !OrderService::isValidIdcard($idcard)) {
            throw new RuntimeException('身份证号格式不正确');
        }
        if ($isDevice) {
            $idcard = '';
        }
        if (mb_strlen($address) > 255) {
            throw new RuntimeException('详细地址最多 255 个字符');
        }
        try {
            OrderService::checkRegion($product, $province, $city);
            if (!$isDevice) {
                OrderService::checkAge($product, $idcard);
            }
        } catch (RuntimeException $e) {
            throw new RuntimeException($e->getMessage());
        }
        $regionCodes = Region::codeByPath($province, $city, $district);
        if ($regionCodes[2] === '') {
            throw new RuntimeException('区县选择不正确，请检查省市区');
        }

        $selectNumber = $isDevice ? '' : trim((string) ($input['select_number'] ?? ''));
        if (!$isDevice && (int) $product['need_select_number'] === 1 && $selectNumber === '') {
            throw new RuntimeException('该产品需要选择号码');
        }

        // 上游渠道校验
        $upstreamChannelId = null;
        if (!$isDevice && (int) $product['source_type'] === 2) {
            $upstreamChannelId = (int) ($product['channel_id'] ?? 0);
            $ch = $upstreamChannelId > 0
                ? Db::name('channels')->where('id', $upstreamChannelId)->field('id,status')->find()
                : null;
            if (!$ch) {
                throw new RuntimeException('产品关联的上游渠道不存在');
            }
            if ((int) $ch['status'] !== 1) {
                throw new RuntimeException('产品关联的上游渠道已停用');
            }
        } elseif (!$isDevice && (int) $product['source_type'] !== 2) {
            $upstreamChannelId = null;
        }

        // 材料照片（按 API 渠道配置：direct 直接存 URL / transfer 转存）
        $photos = $isDevice
            ? []
            : PhotoResolver::resolveForCreate($product, (array) ($input['photos'] ?? []), (string) ($channel['api_photo_mode'] ?? 'transfer'));

        // 风控（API 无法做人机验证，命中 captcha 也直接拒绝）
        $riskCtx = [
            'receiver_phone'       => $phone,
            'receiver_idcard_hash' => $isDevice ? '' : Crypto::idcardHash($idcard),
            'receiver_name'        => $name,
            'receiver_province'    => $province,
            'receiver_city'        => $city,
            'receiver_district'    => $district,
            'create_ip'            => $ip,
            'product_id'           => (int) $product['id'],
        ];
        $risk = RiskService::checkOrder($riskCtx);
        if (!$risk['pass']) {
            throw new RuntimeException('风控拦截：' . (string) ($risk['reason'] ?? '不满足下单条件'));
        }
        $riskHitId = (int) ($risk['hit_id'] ?? 0);

        $pricing = ProductService::effectivePricing($channel, $product);
        $price = $pricing['api_price'];
        $commission = $pricing['api_commission'];

        $salesChannel = OpenApiHelper::ensureSalesChannel($channel);
        $promoChannelId = (int) ($salesChannel['id'] ?? 0);
        $promoChannelName = (string) ($salesChannel['name'] ?? $channel['name'] ?? '');
        $owner = null;
        if (!empty($salesChannel['owner_id'])) {
            $owner = Db::name('admins')->where('id', (int) $salesChannel['owner_id'])->field('id,name,username,shop_code')->find();
        }
        $now = date('Y-m-d H:i:s');
        $snapshot = [
            'product_type' => (string) ($product['product_type'] ?? 'sim'),
            'channel_id' => $upstreamChannelId,
            'channel_product_code' => (string) ($product['channel_product_code'] ?? ''),
            'title' => $product['title'],
            'subtitle' => $product['subtitle'],
            'cover_img' => $product['cover_img'],
            'operator' => $product['operator'],
            'supported_operators' => $isDevice ? ProductType::normalizeOperators($product['supported_operators'] ?? null) : [],
            'monthly_fee' => $product['monthly_fee'],
            'data_general' => $product['data_general'],
            'data_directional' => $product['data_directional'],
            'voice_minutes' => $product['voice_minutes'],
            'contract_period' => $product['contract_period'],
            'delivery_method' => $product['delivery_method'],
            'is_converged' => (int) ($product['is_converged'] ?? 0),
            'broadband_rate' => $product['broadband_rate'] ?? null,
            'broadband_up_rate' => $product['broadband_up_rate'] ?? null,
            'broadband_extra' => $product['broadband_extra'] ?? null,
            'broadband_install_cost' => $product['broadband_install_cost'] ?? null,
            'broadband_payment_model' => (int) ($product['broadband_payment_model'] ?? 0) === 1 ? 1 : 0,
            'sale_price' => $price,
            'commission' => $commission,
            'rebate_type' => $product['rebate_type'],
            'spec_id' => $specId > 0 ? $specId : null,
            'spec_name' => $specName !== '' ? $specName : null,
            'spec_desc' => $specDesc !== '' ? $specDesc : null,
            'spec_upstream_code' => $specUpstreamCode !== '' ? $specUpstreamCode : null,
            'service_mode' => 0,
            'redirect_url' => null,
            'need_idcard_photos' => (int) ($product['need_idcard_photos'] ?? 0),
            'need_photo4' => (int) ($product['need_photo4'] ?? 0),
            'photo4_title' => (string) ($product['photo4_title'] ?? ''),
            'photo4_prompt' => (string) ($product['photo4_prompt'] ?? ''),
        ];

        $order = [
            'product_id' => (int) $product['id'],
            'spec_id' => $specId > 0 ? $specId : null,
            'spec_name' => $specName !== '' ? $specName : null,
            'spec_desc' => $specDesc !== '' ? $specDesc : null,
            'channel_id' => $upstreamChannelId,
            'product_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'commission' => $commission,
            'rebate_type' => $product['rebate_type'],
            'receiver_name' => $name,
            'receiver_phone' => $phone,
            'receiver_idcard_cipher' => $isDevice ? null : Crypto::encryptIdcard($idcard),
            'receiver_idcard_hash' => $isDevice ? null : Crypto::idcardHash($idcard),
            'receiver_province' => $province,
            'receiver_city' => $city,
            'receiver_district' => $district,
            'receiver_province_code' => $regionCodes[0],
            'receiver_city_code' => $regionCodes[1],
            'receiver_district_code' => $regionCodes[2],
            'receiver_address' => $address,
            'select_number' => $selectNumber !== '' ? $selectNumber : null,
            'photos' => json_encode($photos, JSON_UNESCAPED_UNICODE),
            'source' => (string) ($salesChannel['code'] ?? ''),
            'promo_channel_id' => $promoChannelId ?: null,
            'promo_channel_name' => $promoChannelName,
            'promo_user_id' => $owner ? (int) $owner['id'] : null,
            'promo_user_name' => $owner ? (string) (($owner['name'] ?? '') !== '' ? $owner['name'] : $owner['username']) : null,
            'promo_user_code' => $owner ? (string) ($owner['shop_code'] ?? '') : null,
            'order_source' => 'api',
            'open_api_client_id' => $clientId,
            'api_order_id' => $apiOrderId,
            'balance_refunded' => 0,
            'create_ip' => mb_substr($ip, 0, 45),
            'create_ua' => mb_substr($ua, 0, 255) ?: null,
            'status' => 1,
            'push_status' => 0,
            'ship_status' => 1,
            'active_status' => 1,
            'charge_status' => 1,
            'number_status' => 1,
            'financial_status' => 1,
            'pay_status' => 1,
            'pay_amount' => $price,
            'pay_method' => 'balance',
            'pay_time' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $orderId = 0;
        Db::startTrans();
        try {
            // 事务内二次幂等检查 + 锁定渠道账户余额
            $dup = Db::name('orders')
                ->where('open_api_client_id', $clientId)
                ->where('api_order_id', $apiOrderId)
                ->lock(true)->find();
            if ($dup) {
                Db::commit();
                return ['existing' => true, 'order' => $dup];
            }
            $freshChannel = Db::name('open_api_clients')->where('id', $clientId)->lock(true)->find();
            if (!$freshChannel) {
                throw new RuntimeException('开放 API 应用不存在');
            }
            $before = round((float) $freshChannel['api_balance'], 2);
            if ($price > 0 && $before + 0.0001 < $price) {
                throw new RuntimeException('API 余额不足，请先联系平台充值');
            }
            $after = round($before - $price, 2);

            for ($attempt = 0; $attempt < 3; $attempt++) {
                $order['order_no'] = OrderService::genOrderNo();
                try {
                    $orderId = (int) Db::name('orders')->insertGetId($order);
                    break;
                } catch (\Throwable $e) {
                    $msg = $e->getMessage();
                    if (str_contains($msg, 'uk_openapi_order') || str_contains($msg, 'api_order_id')) {
                        Db::rollback();
                        $again = self::findByApiOrderId($clientId, $apiOrderId);
                        if ($again) return ['existing' => true, 'order' => $again];
                        throw $e;
                    }
                    if ((str_contains($msg, 'Duplicate entry') || str_contains($msg, '1062')) && $attempt < 2) {
                        continue;
                    }
                    throw $e;
                }
            }
            if ($orderId <= 0) {
                throw new RuntimeException('订单号生成失败，请重试');
            }
            if ($price > 0) {
                Db::name('open_api_clients')->where('id', $clientId)->update([
                    'api_balance' => $after,
                    'updated_at'  => $now,
                ]);
                Db::name('open_api_balance_logs')->insert([
                    'client_id'      => $clientId,
                    'type'           => 'order_deduct',
                    'order_id'       => $orderId,
                    'order_no'       => $order['order_no'],
                    'amount'         => -$price,
                    'balance_before' => $before,
                    'balance_after'  => $after,
                    'operator_id'    => null,
                    'operator_name'  => 'openapi',
                    'remark'         => '开放 API 下单扣款',
                    'created_at'     => $now,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        try {
            Db::name('products')->where('id', (int) $product['id'])->inc('sold_count')->update();
            OrderService::addEvent($orderId, 'api_create', 'API 下单：' . $apiOrderId, [
                'api_order_id' => $apiOrderId,
                'product' => $product['title'],
                'spec' => $specName ?: null,
                'api_price' => $price,
                'api_commission' => $commission,
            ], 'openapi');
            if ($riskHitId > 0) {
                RuleEngine::attachOrder($riskHitId, $orderId, (string) $order['order_no']);
            }
        } catch (\Throwable $e) {
            Log::error('[openapi] post create #' . $orderId . ': ' . $e->getMessage());
        }
        try {
            \app\service\follow\FollowEngine::startForOrder($orderId, null, null, 'system');
        } catch (\Throwable $e) {
            Log::error('[openapi] follow start #' . $orderId . ': ' . $e->getMessage());
        }

        if ($upstreamChannelId !== null) {
            self::schedulePush($orderId);
        }

        $fresh = Db::name('orders')->where('id', $orderId)->find();
        return ['existing' => false, 'order' => $fresh ?: $order];
    }

    public static function findByApiOrderId(int $clientId, string $apiOrderId): ?array
    {
        $row = Db::name('orders')
            ->where('open_api_client_id', $clientId)
            ->where('api_order_id', $apiOrderId)
            ->find();
        return $row ?: null;
    }

    /** 请求结束后异步推送上游；定时任务 openapi:push 兜底 */
    public static function schedulePush(int $orderId): void
    {
        register_shutdown_function(static function () use ($orderId): void {
            if (function_exists('fastcgi_finish_request')) {
                try { fastcgi_finish_request(); } catch (\Throwable) {}
            }
            ignore_user_abort(true);
            try {
                self::pushOne($orderId);
            } catch (\Throwable $e) {
                Log::error('[openapi] async push #' . $orderId . ': ' . $e->getMessage());
            }
        });
    }

    public static function pushOne(int $orderId): bool
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order || (string) ($order['order_source'] ?? '') !== 'api') {
            return false;
        }
        if ((int) $order['status'] !== 1 || (int) $order['push_status'] !== 0 || empty($order['channel_id'])) {
            return false;
        }
        $res = ['ok' => false, 'msg' => '推送失败'];
        try {
            $res = OrderService::autoPushAfterPaid($orderId);
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'msg' => $e->getMessage()];
            Log::error('[openapi] pushOne #' . $orderId . ': ' . $e->getMessage());
        }
        // 推送方法内部的 addEvent 会触发回调；若推送被前置拒绝（如渠道停用）没有更新状态，
        // 这里补记异常，避免订单永远停在待处理被定时任务反复扫描
        $after = Db::name('orders')->where('id', $orderId)->find();
        if ($after && empty($res['ok']) && (int) $after['status'] === 1 && (int) $after['push_status'] === 0) {
            $msg = (string) ($res['msg'] ?? '推送失败');
            Db::name('orders')->where('id', $orderId)->update([
                'status' => 5,
                'push_status' => 2,
                'reject_reason' => mb_substr($msg, 0, 255),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            OrderService::addEvent($orderId, 'push', '推送上游失败：' . $msg, null, 'openapi');
            CallbackService::enqueueOrder($orderId);
        } elseif ($after && (int) $after['status'] === 5 && (int) $after['push_status'] === 0) {
            CallbackService::enqueueOrder($orderId);
        }
        // 已在请求结束后的 shutdown / 定时任务中，立即发送刚入队的回调
        try {
            CallbackService::dispatchPending(10);
        } catch (\Throwable) {
        }
        return true;
    }

    public static function pushPending(int $limit = 30): int
    {
        $rows = Db::name('orders')
            ->where('order_source', 'api')
            ->where('status', 1)
            ->where('push_status', 0)
            ->whereNotNull('channel_id')
            ->where('channel_id', '<>', 0)
            ->order('id', 'asc')
            ->limit(max(1, $limit))
            ->column('id');
        $n = 0;
        foreach ($rows as $id) {
            if (self::pushOne((int) $id)) $n++;
        }
        return $n;
    }

    /** 订单事件钩子（由 OrderService::addEvent 调用） */
    public static function onOrderEvent(int $orderId, string $type): void
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order || (string) ($order['order_source'] ?? '') !== 'api') {
            return;
        }
        if (in_array($type, ['callback_reject'], true)) {
            return;
        }
        // 失败/退款自动退回渠道余额（幂等）
        try {
            if (((int) $order['status'] === 4 || (int) $order['pay_status'] === 2 || $type === 'refund')
                && (string) ($order['pay_method'] ?? '') === 'balance'
                && (int) ($order['balance_refunded'] ?? 0) === 0) {
                BalanceService::refundOrder(
                    $orderId,
                    (int) $order['status'] === 4 ? '订单失败退回' : '订单退款退回'
                );
            }
        } catch (\Throwable $e) {
            Log::error('[openapi] balance refund #' . $orderId . ': ' . $e->getMessage());
        }
        CallbackService::enqueueOrder($orderId);
    }

    /** 订单查询：api_order_ids 精确批量，或按多维筛选分页 */
    public static function query(array $channel, array $input): array
    {
        $clientId = (int) $channel['id'];
        $apiOrderIds = $input['api_order_ids'] ?? $input['api_order_id'] ?? [];
        if (is_string($apiOrderIds)) {
            $apiOrderIds = preg_split('/[\s,]+/', trim($apiOrderIds)) ?: [];
        }
        if (is_array($apiOrderIds) && $apiOrderIds !== []) {
            $ids = array_values(array_unique(array_filter(array_map(
                static fn ($v): string => trim((string) $v),
                $apiOrderIds
            ), static fn (string $v): bool => $v !== '')));
            if (count($ids) > 50) {
                throw new RuntimeException('单次最多查询 50 个 api_order_id');
            }
            $rows = Db::name('orders')
                ->where('open_api_client_id', $clientId)
                ->whereIn('api_order_id', $ids)
                ->select()->toArray();
            $map = [];
            foreach ($rows as $row) {
                $map[(string) $row['api_order_id']] = CallbackService::formatOrderForQuery($row);
            }
            $list = [];
            $missing = [];
            foreach ($ids as $id) {
                if (isset($map[$id])) $list[] = $map[$id];
                else $missing[] = $id;
            }
            return ['list' => $list, 'missing' => $missing];
        }

        $query = Db::name('orders')->where('open_api_client_id', $clientId);

        foreach ([
            'receiver_phone' => ['receiver_phone', '='],
            'select_number'  => ['select_number', '='],
            'receiver_name'  => ['receiver_name', 'like'],
            'express_no'     => ['express_no', 'like'],
            'api_order_id'   => ['api_order_id', 'like'],
        ] as $param => [$field, $op]) {
            $val = trim((string) ($input[$param] ?? ''));
            if ($val === '') continue;
            if ($op === 'like') $query->whereLike($field, "%{$val}%");
            else $query->where($field, $val);
        }
        $orderNo = trim((string) ($input['order_no'] ?? ''));
        if ($orderNo !== '') {
            if (preg_match('/^\d{9,10}$/', $orderNo)) $query->where('order_no', $orderNo);
            else $query->whereLike('order_no', "%{$orderNo}%");
        }
        $iccid = trim((string) ($input['iccid'] ?? ''));
        if ($iccid !== '') {
            if (preg_match('/^\d{18,22}$/', $iccid)) $query->where('iccid', $iccid);
            else $query->whereLike('iccid', "%{$iccid}%");
        }
        $idcard = strtoupper((string) preg_replace('/\s+/', '', (string) ($input['receiver_idcard'] ?? '')));
        if ($idcard !== '') {
            if (!preg_match('/^\d{17}[\dX]$/', $idcard)) {
                throw new RuntimeException('receiver_idcard 格式不正确');
            }
            $query->where('receiver_idcard_hash', Crypto::idcardHash($idcard));
        }
        foreach ([
            'status' => 'status', 'push_status' => 'push_status', 'pay_status' => 'pay_status',
            'financial_status' => 'financial_status',
            'ship_status' => 'ship_status', 'active_status' => 'active_status', 'charge_status' => 'charge_status',
        ] as $param => $field) {
            $val = $input[$param] ?? '';
            if ($val !== '' && $val !== null) {
                if (!is_numeric($val)) throw new RuntimeException($param . ' 必须是数字');
                $num = (int) $val;
                // 对外状态做了归一化（如 active_status 无值按 1 未激活返回），
                // 因此筛选默认态 1 时同时匹配数据库 NULL。
                if ($num === 1 && in_array($field, ['ship_status', 'active_status', 'charge_status', 'financial_status'], true)) {
                    $query->where(function ($q) use ($field) {
                        $q->whereNull($field)->whereOr($field, 1);
                    });
                } else {
                    $query->where($field, $num);
                }
            }
        }
        $productId = (int) ($input['product_id'] ?? 0);
        if ($productId > 0) $query->where('product_id', $productId);
        $specIdFilter = (int) ($input['spec_id'] ?? 0);
        if ($specIdFilter > 0) $query->where('spec_id', $specIdFilter);

        $hasReject = $input['has_reject'] ?? '';
        if ($hasReject !== '' && $hasReject !== null) {
            if (!in_array((string) $hasReject, ['0', '1'], true)) {
                throw new RuntimeException('has_reject 仅支持 0 / 1');
            }
            if ((string) $hasReject === '1') {
                $query->whereNotNull('reject_reason')->where('reject_reason', '<>', '');
            } else {
                $query->where(function ($q) {
                    $q->whereNull('reject_reason')->whereOr('reject_reason', '');
                });
            }
        }

        foreach ([
            'created_start' => ['created_at', '>='],
            'created_end'   => ['created_at', '<='],
            'updated_start' => ['updated_at', '>='],
            'updated_end'   => ['updated_at', '<='],
        ] as $param => [$field, $op]) {
            $val = trim((string) ($input[$param] ?? ''));
            if ($val === '') continue;
            $query->where($field, $op, self::normalizeDateValue($val, str_ends_with($param, '_end')));
        }

        $page = max(1, (int) ($input['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($input['page_size'] ?? 20)));
        $total = (int) (clone $query)->count();
        $rows = $query->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = CallbackService::formatOrderForQuery($row);
        }
        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
            'missing'   => [],
        ];
    }

    private static function normalizeDateValue(string $val, bool $isEnd): string
    {
        $val = trim($val);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
            $ts = strtotime($val);
            if ($ts === false) throw new RuntimeException('日期格式不正确');
            return date('Y-m-d', $ts) . ($isEnd ? ' 23:59:59' : ' 00:00:00');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $val)) {
            $ts = strtotime(str_replace('T', ' ', $val));
            if ($ts === false) throw new RuntimeException('时间格式不正确');
            return date('Y-m-d H:i:s', $ts);
        }
        throw new RuntimeException('时间格式应为 YYYY-MM-DD 或 YYYY-MM-DD HH:mm:ss');
    }

    /** 补传材料照片（下游传 URL） */
    public static function resendPhotos(array $channel, array $input): array
    {
        $apiOrderId = trim((string) ($input['api_order_id'] ?? ''));
        if ($apiOrderId === '') {
            throw new RuntimeException('api_order_id 必填');
        }
        $order = self::findByApiOrderId((int) $channel['id'], $apiOrderId);
        if (!$order) {
            throw new RuntimeException('订单不存在');
        }
        if (!empty($order['archived_at'])) {
            throw new RuntimeException('订单已归档，不能修改照片');
        }
        $urls = $input['photos'] ?? [];
        if (!is_array($urls) || $urls === []) {
            throw new RuntimeException('请提供 photos 照片 URL');
        }
        $fresh = PhotoResolver::resolveForResend($urls, (string) ($channel['api_photo_mode'] ?? 'transfer'));
        if ($fresh === []) {
            throw new RuntimeException('没有有效的照片');
        }
        $res = OrderPhotoService::saveResources($order, $fresh, 'openapi');
        return [
            'api_order_id'    => $apiOrderId,
            'order_no'        => (string) $order['order_no'],
            'local_saved'     => $res['local_saved'],
            'upstream_synced' => $res['upstream_synced'],
            'upstream_msg'    => $res['upstream_msg'],
            'changed'         => $res['changed'],
        ];
    }
}
