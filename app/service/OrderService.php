<?php
declare(strict_types=1);

namespace app\service;

use app\service\captcha\Ticket;
use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\http\ChannelHttpException;
use app\service\risk\RiskBlockedException;
use app\service\product\ProductSpecService;
use app\service\risk\RuleEngine;
use app\service\storage\PhotoAsset;
use RuntimeException;
use think\facade\Db;

/**
 * 订单服务：C 端下单 / 推送上游 / 回调与对账驱动状态流转
 * 状态机（定稿）：1待处理 2已提交 3已完成 4订单失败 5异常
 */
class OrderService
{
    /** 本地状态 → 展示文案 */
    /** 主状态（5 态）：只表达我方处理进度，物理履约由 ship/active/charge_status 并行表达 */
    public const STATUS_LABELS = [
        1 => '待处理',   // 新单未推上游
        2 => '已提交',   // 已推上游，履约中
        3 => '已完成',   // 发货 + 激活均完成（自动推进）
        4 => '订单失败', // 上游驳回/开卡失败，不可补救
        5 => '异常',     // 推送失败等可补救问题
    ];

    /** 允许推送的状态（待处理 / 异常） */
    private const PUSHABLE = [1, 5];

    /** 终态 */
    private const TERMINAL = [3, 4];

    /** 佣金统计排除：订单失败(4) / 异常(5) 不应计入预估佣金 */
    public const COMMISSION_EXCLUDE_STATUS = [4, 5];

    /**
     * SQL 聚合片段：只累加有效订单的佣金（用于 GROUP BY 查询）
     *
     * 有效 = 已支付 + 非失败/异常。未支付订单只是意向，退款订单已无佣金，
     * 两者都不能计入预估佣金。
     */
    public static function commissionSumSql(string $column = 'commission'): string
    {
        return 'SUM(CASE WHEN status NOT IN (' . implode(',', self::COMMISSION_EXCLUDE_STATUS)
            . ') AND pay_status = 1 THEN ' . $column . ' ELSE 0 END)';
    }

    /** 上游 numberStatus 字典 */
    public const NUMBER_STATUS_LABELS = [1 => '未激活', 2 => '已激活', 3 => '激活且充值'];

    /** 上游 financialStatus 字典 */
    public const FINANCIAL_STATUS_LABELS = [1 => '待结算', 2 => '已结算', 3 => '数据修正', 4 => '拒绝结算'];

    /** 照片材料键 → 中文名 */
    public const PHOTO_LABELS = [
        'idcard_front' => '身份证人像面', 'idcard_back' => '身份证国徽面',
        'idcard_hand' => '手持身份证', 'photo4' => '第四照',
    ];

    // ------------------------------------------------------------------
    // C 端下单
    // ------------------------------------------------------------------

    /**
     * 创建 C 端订单（含可发性/年龄/风控校验，照片临时文件转正）
     *
     * @param array $in 标准化入参：product_id/receiver_name/receiver_phone/receiver_idcard/
     *                  receiver_province/receiver_city/receiver_district/receiver_address/
     *                  select_number/photos{键:token}/source/ip
     * @return array 订单基础信息
     * @throws RuntimeException 携带用户可读的失败原因
     */
    public static function createFromH5(array $in, string $ua = ''): array
    {
        // 1. 产品与可发性
        $product = Db::name('products')->where('id', (int) $in['product_id'])->find();
        if (!$product || (int) $product['status'] !== 1) {
            throw new RuntimeException('该产品已下架或不存在');
        }
        $isDevice = ProductType::isDevice((string) ($product['product_type'] ?? ''));
        $isBroadband = ($product['product_type'] ?? '') === 'broadband';
        // 商品配置了套餐规格时必须选择规格；单规格商品保持原逻辑
        $selectedSpec = ProductSpecService::findForOrder((int) $product['id'], (int) ($in['spec_id'] ?? 0));
        $specId = (int) ($selectedSpec['id'] ?? 0);
        $specName = $specId > 0 ? (string) ($selectedSpec['spec_name'] ?? '') : '';
        $specDesc = $specId > 0 ? (string) ($selectedSpec['spec_desc'] ?? '') : '';
        $specUpstreamCode = $specId > 0 ? trim((string) ($selectedSpec['upstream_code'] ?? '')) : '';
        $serviceMode = (int) ($product['service_mode'] ?? 0);
        if ($serviceMode === 1) {
            throw new RuntimeException('该产品为跳转办理产品，请直接点击办理链接');
        }
        $specRedirect = $specId > 0 ? trim((string) ($selectedSpec['redirect_url'] ?? '')) : '';
        $productRedirect = trim((string) ($product['redirect_url'] ?? ''));
        $orderRedirectUrl = $serviceMode === 2
            ? ($specRedirect !== '' ? $specRedirect : $productRedirect)
            : '';
        $effectiveCommission = $product['upstream_commission'];
        if ($specId > 0 && ($selectedSpec['commission'] ?? null) !== null) {
            $effectiveCommission = $selectedSpec['commission'];
        }
        if (trim((string) ($in['receiver_district'] ?? '')) === '') {
            throw new RuntimeException('请选择收货区县');
        }
        self::checkRegion($product, (string) $in['receiver_province'], (string) $in['receiver_city']);

        // 2. 身份证校验（格式 + 校验位 + 年龄）；设备不需要身份证
        $idcard = '';
        if (!$isDevice) {
            $idcard = strtoupper(preg_replace('/\s/u', '', (string) ($in['receiver_idcard'] ?? '')));
            if (!self::isValidIdcard($idcard)) {
                throw new RuntimeException('身份证号格式不正确');
            }
            self::checkAge($product, $idcard);
        }

        // 3. 风控（黑名单 + 频率规则）
        // 构造与 orders 列同名的上下文，供 RuleEngine 各维度取用
        $riskCtx = [
            'receiver_phone'       => (string) $in['receiver_phone'],
            'receiver_idcard_hash' => $isDevice ? '' : Crypto::idcardHash($idcard),
            'receiver_name'        => (string) ($in['receiver_name'] ?? ''),
            'receiver_province'    => (string) ($in['receiver_province'] ?? ''),
            'receiver_city'        => (string) ($in['receiver_city'] ?? ''),
            'receiver_district'    => (string) ($in['receiver_district'] ?? ''),
            'create_ip'            => (string) ($in['ip'] ?? ''),
            'product_id'           => (int) $product['id'],
        ];
        $risk = RiskService::checkOrder($riskCtx);

        // 需要人机验证：已带有效票据则放行（消费掉，防重放），否则 428 让前端去解
        $riskHitId = (int) ($risk['hit_id'] ?? 0);
        if (!$risk['pass'] && ($risk['action'] ?? '') === RiskService::ACTION_CAPTCHA) {
            $ticket = trim((string) ($in['captcha_token'] ?? ''));
            if ($ticket !== '' && Ticket::consume($ticket)) {
                $risk['pass'] = true;   // 票据有效，视为已通过本次风控
            }
        }

        if (!$risk['pass']) {
            // 带 action 抛出：控制器据此返回 422 / 428，前端按动作弹验证
            throw new RiskBlockedException(
                (string) $risk['reason'],
                (string) ($risk['action'] ?? 'reject'),
                (string) ($risk['rule'] ?? ''),
                $riskHitId,
            );
        }

        // 4. 材料完备性（按产品开关）；设备不需要照片，设备/宽带不需要选号
        $photos = $isDevice ? [] : self::materializePhotos($product, (array) ($in['photos'] ?? []));
        $needSelect = !$isDevice && !$isBroadband;
        $selectNumber = $needSelect ? trim((string) ($in['select_number'] ?? '')) : '';
        if ($needSelect && (int) $product['need_select_number'] === 1 && $selectNumber === '') {
            throw new RuntimeException('该产品需要选择号码');
        }

        // 4.5 下单前置验证（短信验证码 / 三要素核验）；设备不做实名核验
        $verifyMode = $isDevice ? VerifyService::MODE_NONE : (int) ($product['verify_mode'] ?? 0);
        if ($verifyMode !== VerifyService::MODE_NONE) {
            $phone = preg_replace('/\D/', '', (string) $in['receiver_phone']);
            if (in_array($verifyMode, [VerifyService::MODE_SMS, VerifyService::MODE_BOTH], true)) {
                $code = trim((string) ($in['sms_code'] ?? ''));
                if ($code === '') {
                    throw new RuntimeException('请填写短信验证码');
                }
                if (!VerifyService::checkSms($phone, $code)) {
                    throw new RuntimeException('短信验证码错误或已过期');
                }
            }
            if (in_array($verifyMode, [VerifyService::MODE_THREE, VerifyService::MODE_BOTH], true)) {
                $token = trim((string) ($in['verify_token'] ?? ''));
                if ($token === '') {
                    throw new RuntimeException('请先完成三要素核验');
                }
                if (!VerifyService::verifyToken($token, $phone, $idcard, (int) $product['id'])) {
                    throw new RuntimeException('三要素核验已过期，请重新核验');
                }
            }
        }

        // 4.6 商品价格（>0 走支付流程，支付成功后才推上游）
        $salePrice = round((float) ($product['sale_price'] ?? 0), 2);
        $needPay   = $salePrice > 0;

        // 5. 组装落库
        $now = date('Y-m-d H:i:s');
        // 设备为纯本地商品，不关联上游渠道
        $channelId = null;
        if (!$isDevice && (int) $product['source_type'] === 2 && !empty($product['channel_id'])) {
            $channelId = (int) $product['channel_id'];
            // 渠道必须存在且启用，否则下单后无法推送（提前拦截，避免产生异常单）
            $ch = Db::name('channels')->where('id', $channelId)->field('id, status')->find();
            if (!$ch) {
                throw new RuntimeException('该产品关联的上游渠道已被删除，请联系客服');
            }
            if ((int) $ch['status'] !== 1) {
                throw new RuntimeException('该产品关联的上游渠道已停用，请联系客服');
            }
        } elseif (!$isDevice && (int) $product['source_type'] === 2 && empty($product['channel_id'])) {
            // 产品数据异常（标了上游但没绑渠道）—— 直接拒绝，避免静默变成异常单
            throw new RuntimeException('该产品未配置上游渠道，请联系客服');
        }
        $snapshot = [
            // 产品类型决定展示形态（号卡看流量通话，宽带看带宽/时长）
            'product_type' => (string) ($product['product_type'] ?? 'sim'),
            'channel_id' => $channelId,
            'channel_product_code' => (string) ($product['channel_product_code'] ?? ''),
            'title' => $product['title'], 'subtitle' => $product['subtitle'],
            'cover_img' => $product['cover_img'], 'operator' => $product['operator'],
            'supported_operators' => $isDevice ? ProductType::normalizeOperators($product['supported_operators'] ?? null) : [],
            'monthly_fee' => $product['monthly_fee'], 'data_general' => $product['data_general'],
            'data_directional' => $product['data_directional'], 'voice_minutes' => $product['voice_minutes'],
            'contract_period' => $product['contract_period'], 'delivery_method' => $product['delivery_method'],
            'is_converged' => (int) ($product['is_converged'] ?? 0),
            'broadband_rate' => $product['broadband_rate'] ?? null,
            'broadband_up_rate' => $product['broadband_up_rate'] ?? null,
            'broadband_extra' => $product['broadband_extra'] ?? null,
            'broadband_install_cost' => $product['broadband_install_cost'] ?? null,
            'broadband_payment_model' => (int) ($product['broadband_payment_model'] ?? 0) === 1 ? 1 : 0,
            // 下单时点价格与佣金快照（产品后续改价不影响历史订单对账）
            'sale_price' => $salePrice,
            'commission' => $effectiveCommission,
            'rebate_type' => $product['rebate_type'],
            // 套餐规格快照：列表/详情展示 + 推上游按规格编码（为空沿用商品编码）
            'spec_id' => $specId > 0 ? $specId : null,
            'spec_name' => $specName !== '' ? $specName : null,
            'spec_desc' => $specDesc !== '' ? $specDesc : null,
            'spec_upstream_code' => $specUpstreamCode !== '' ? $specUpstreamCode : null,
            'service_mode' => $serviceMode,
            'redirect_url' => $orderRedirectUrl !== '' ? $orderRedirectUrl : null,
            // 材料照片要求快照（产品后续改配置不影响历史订单的补传要求）
            'need_idcard_photos' => (int) ($product['need_idcard_photos'] ?? 0),
            'need_photo4' => (int) ($product['need_photo4'] ?? 0),
            'photo4_title' => (string) ($product['photo4_title'] ?? ''),
            'photo4_prompt' => (string) ($product['photo4_prompt'] ?? ''),
        ];

        // 5.1 销售渠道归因（实时归因：以本次下单链接里的 ?c= 为准，不做缓存/有效期）
        $promo = self::resolvePromo(
            (string) ($in['promo_user'] ?? ''),
            (string) ($in['source'] ?? '')
        );

        /**
         * 地址编码：**以名称反查为准**，不信任前端传的 code。
         *
         * 前端可以随意传 code，若直接采信，一条伪造请求就能让订单的地区统计错乱。
         * 名称是用户选的、且已被 checkRegion 校验过，用名称反查编码才可靠。
         */
        $regionCodes = \app\service\Region::codeByPath(
            (string) $in['receiver_province'],
            (string) $in['receiver_city'],
            (string) ($in['receiver_district'] ?? '')
        );
        if ($regionCodes[2] === '') {
            throw new RuntimeException('区县选择不正确，请重新选择');
        }

        // 5.2 客户关联：专属链接（Cookie）优先；否则按手机号唯一匹配
        $customerMatch = \app\service\customer\CustomerService::matchForOrder(
            (string) $in['receiver_phone'],
            (int) ($promo['user']['id'] ?? 0),
            (int) ($in['wecom_customer_id'] ?? 0),
            (int) ($in['wecom_customer_admin_id'] ?? 0)
        );

        // 合并归属：订单推广人也跟随客户归属；分开归属：保留当前店铺推广人
        if (!empty($customerMatch['customer_id'])
            && \app\service\wecom\Config::all()['attribution_mode'] === 'combined') {
            $ownerId = (int) Db::name('customers')->where('id', (int) $customerMatch['customer_id'])->value('promo_admin_id');
            if ($ownerId > 0 && $ownerId !== (int) ($promo['user']['id'] ?? 0)) {
                $owner = Db::name('admins')->where('id', $ownerId)->where('status', 1)->field('id,name,username,shop_code')->find();
                if ($owner) {
                    $promo['user'] = [
                        'id' => (int) $owner['id'],
                        'name' => (string) ($owner['name'] ?: $owner['username']),
                        'code' => (string) ($owner['shop_code'] ?? ''),
                    ];
                    $customerMatch['attribution_conflict'] = 0;
                }
            }
        }

        $order = [
            'order_no'              => self::genOrderNo(),
            'product_id'            => (int) $product['id'],
            'spec_id'               => $specId > 0 ? $specId : null,
            'spec_name'             => $specName !== '' ? $specName : null,
            'spec_desc'             => $specDesc !== '' ? $specDesc : null,
            'channel_id'            => $channelId,
            'product_snapshot'      => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'commission'            => $effectiveCommission,
            'rebate_type'           => $product['rebate_type'],
            'receiver_name'         => mb_substr(trim((string) $in['receiver_name']), 0, 50),
            'receiver_phone'        => preg_replace('/\D/', '', (string) $in['receiver_phone']),
            'receiver_idcard_cipher' => $isDevice ? null : Crypto::encryptIdcard($idcard),
            'receiver_idcard_hash'  => $isDevice ? null : Crypto::idcardHash($idcard),
            'receiver_province'     => (string) $in['receiver_province'],
            'receiver_city'         => (string) $in['receiver_city'],
            'receiver_district'     => (string) $in['receiver_district'],
            // 地址编码：以名称反查为准（不信任前端传值，防止伪造/错版）
            // 名称会因区划调整而变，编码不变，用于统计/对账/对接物流
            'receiver_province_code' => $regionCodes[0],
            'receiver_city_code'     => $regionCodes[1],
            'receiver_district_code' => $regionCodes[2],
            'receiver_address'      => mb_substr(trim((string) $in['receiver_address']), 0, 255),
            'select_number'         => $selectNumber ?: null,
            'photos'                => json_encode($photos, JSON_UNESCAPED_UNICODE),
            'source'                => $promo['source'],
            'promo_channel_id'      => $promo['channel']['id'],
            'promo_channel_name'    => $promo['channel']['name'],
            'promo_user_id'         => $promo['user']['id'],
            'promo_user_name'       => $promo['user']['name'],
            'promo_user_code'       => $promo['user']['code'],
            'customer_id'           => $customerMatch['customer_id'],
            'service_admin_id'      => $customerMatch['service_admin_id'],
            'service_admin_name'    => $customerMatch['service_admin_name'],
            'customer_match_status' => $customerMatch['customer_match_status'],
            'customer_link_source'  => $customerMatch['customer_link_source'],
            'customer_phone_mismatch' => (int) $customerMatch['customer_phone_mismatch'],
            'attribution_conflict'  => (int) $customerMatch['attribution_conflict'],
            'create_ip'             => (string) ($in['ip'] ?? ''),
            'create_ua'             => mb_substr($ua, 0, 255) ?: null,
            'status'                => 1,
            // 履约/财务状态显式初始化，避免库里 NULL 导致各端展示与筛选口径不一
            'ship_status'           => 1,
            'active_status'         => 1,
            'charge_status'         => 1,
            'number_status'         => 1,
            'financial_status'      => 1,
            // 支付：免费单直接标记已支付，金额 0
            'pay_status'            => $needPay ? 0 : 1,
            'pay_amount'            => $salePrice,
            'pay_method'            => $needPay ? null : 'free',
            'pay_time'              => $needPay ? null : $now,
            'created_at'            => $now,
            'updated_at'            => $now,
        ];

        Db::startTrans();
        try {
            $orderId = 0;
            for ($attempt = 0; $attempt < 3; $attempt++) {
                if ($attempt > 0) {
                    // 并发下两个请求可能抢到同一个当日序号，重新取号后再插
                    $order['order_no'] = self::genOrderNo();
                }
                try {
                    $orderId = (int) Db::name('orders')->insertGetId($order);
                    break;
                } catch (\Throwable $e) {
                    $duplicate = str_contains($e->getMessage(), 'Duplicate entry')
                        || str_contains($e->getMessage(), '1062');
                    if ($duplicate && $attempt < 2) {
                        continue;
                    }
                    throw $e;
                }
            }
            if ($orderId <= 0) {
                throw new RuntimeException('订单号生成失败，请重试');
            }
            self::addEvent($orderId, 'h5_create', '客户下单', [
                'product' => $snapshot['title'], 'spec' => $specName ?: null,
                'select_number' => $selectNumber ?: null,
                'sale_price' => $salePrice,
            ], 'h5');
            // 销量冗余
            Db::name('products')->where('id', (int) $product['id'])->inc('sold_count')->update();
            // 消耗验证码
            if ($verifyMode === VerifyService::MODE_SMS || $verifyMode === VerifyService::MODE_BOTH) {
                VerifyService::consumeSms(preg_replace('/\D/', '', (string) $in['receiver_phone']));
            }
            // 风控 log 动作：把订单号回填到命中记录，便于追溯「这条放行的单」是哪次命中
            if ($riskHitId > 0) {
                RuleEngine::attachOrder($riskHitId, $orderId, (string) $order['order_no']);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        // 客户关联后置：补手机号/统计/年龄；失败不能影响下单
        try {
            \app\service\customer\CustomerService::afterOrderCreated($orderId, $order, $customerMatch);
            if (!empty($customerMatch['customer_id']) && !$isDevice && $idcard !== '') {
                \app\service\customer\CustomerService::maybeSetAge((int) $customerMatch['customer_id'], $idcard);
            }
        } catch (\Throwable $e) {
            \think\facade\Log::error('[customer] after order#' . $orderId . ': ' . $e->getMessage());
        }

        // 订单落库后启动跟进流程；失败不能影响下单
        try {
            \app\service\follow\FollowEngine::startForOrder($orderId, null, null, 'system');
        } catch (\Throwable $e) {
            \think\facade\Log::error('[follow] start after order#' . $orderId . ': ' . $e->getMessage());
        }

        return [
            'id' => $orderId,
            'order_no' => $order['order_no'],
            'spec_id' => $specId > 0 ? $specId : null,
            'status' => 1,
            'need_pay' => $needPay,
            'pay_amount' => $salePrice,
            'service_mode' => $serviceMode,
            'redirect_url' => $orderRedirectUrl !== '' ? $orderRedirectUrl : null,
        ];
    }

    /**
     * 免费单自动推送上游（等价于「已支付 → 推上游」）
     * 由 C 端下单接口在落库后调用；失败不抛出，改为异常状态交人工重推
     *
     * @return array{ok:bool, msg:string}
     */
    public static function autoPushAfterPaid(int $orderId): array
    {
        $order = Db::name('orders')->where('id', $orderId)->field('id, channel_id, pay_status')->find();
        if (!$order) {
            return ['ok' => false, 'msg' => '订单不存在'];
        }
        // 无需推送（本地产品 / 未支付）
        if (empty($order['channel_id']) || (int) $order['pay_status'] !== 1) {
            return ['ok' => true, 'msg' => '无需推送'];
        }

        try {
            $baseUrl = (string) \app\service\SettingService::get('site_url', '');
            return self::pushToChannel($orderId, $baseUrl, 'auto');
        } catch (\Throwable $e) {
            Db::name('orders')->where('id', $orderId)->update([
                'status' => 5, 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            self::addEvent($orderId, 'push_fail', '自动推送上游失败', ['error' => $e->getMessage()], 'auto');
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
    }

    // ------------------------------------------------------------------
    // 推送上游
    // ------------------------------------------------------------------

    /**
     * 推送订单到上游渠道（首次推送或重推）
     *
     * apiOrderId 固定使用我方系统订单号（orders.order_no），重推也不变；
     * 推送版本只记录在 order_pushes.push_no，唯一键为 (order_id, push_no)。
     *
     * @param string $photoBaseUrl 照片外链域名（settings.site_url 或请求域名）
     * @return array{ok: bool, msg: string}
     */
    public static function pushToChannel(int $orderId, string $photoBaseUrl, string $operator): array
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            return ['ok' => false, 'msg' => '订单不存在'];
        }
        if (!in_array((int) $order['status'], [1, 5], true)) {
            return ['ok' => false, 'msg' => '只有待处理或异常订单可以重提上游'];
        }
        // 未支付订单不能推上游（免费单下单即 pay_status=1，不受影响）
        if ((int) ($order['pay_status'] ?? 0) !== 1) {
            return ['ok' => false, 'msg' => '订单未支付，不能推送上游'];
        }
        if (empty($order['channel_id'])) {
            return ['ok' => false, 'msg' => '该订单为纯本地产品，无上游渠道'];
        }

        try {
            $channel = ChannelManager::makeById((int) $order['channel_id']);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
        if (!ChannelManager::capable((int) $order['channel_id'], ChannelInterface::CAP_SUBMIT)) {
            return ['ok' => false, 'msg' => '该渠道不支持下单'];
        }

        $product = Db::name('products')->where('id', (int) $order['product_id'])->find();

        // 提交给上游的 apiOrderId 永远是系统订单号，重推不换号
        $apiOrderId = trim((string) ($order['order_no'] ?? ''));
        if ($apiOrderId === '') {
            $apiOrderId = (string) $orderId;
        }

        // 防并发：同一订单已有「进行中」的推送记录时直接拒绝（120 秒内视为仍在推）
        $runningBefore = date('Y-m-d H:i:s', time() - 120);
        $running = Db::name('order_pushes')
            ->where('order_id', $orderId)
            ->where('status', 0)
            ->where('updated_at', '>=', $runningBefore)
            ->find();
        if ($running) {
            return ['ok' => false, 'msg' => '该订单正在推送中，请稍后再试'];
        }

        // 上次进程被中断会留下 status=0 的孤儿记录，先标记失败再开新版本
        Db::name('order_pushes')
            ->where('order_id', $orderId)
            ->where('status', 0)
            ->update([
                'status'     => 2,
                'error_msg'  => '推送中断（未收到上游响应）',
                'pushed_at'  => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        // 推送版本以 order_pushes 实际最大值为准，不能只信 orders.push_count：
        // 进程中断时 push_count 未更新，重推会复用同一 push_no 撞唯一键
        $pushNo = ((int) Db::name('order_pushes')->where('order_id', $orderId)->max('push_no')) + 1;
        $nowStart = date('Y-m-d H:i:s');

        // 记录当前渠道要的照片形态（url/base64/multipart），供 buildPushPayload 分流
        self::$currentPhotoMode = $channel->photoMode();

        // 该账户的回调地址（部分上游要求随提单传入，如极团）
        $callbackToken = (string) Db::name('channels')->where('id', (int) $order['channel_id'])->value('callback_token');
        $callbackUrl = $callbackToken !== ''
            ? rtrim($photoBaseUrl, '/') . '/callback/channel/' . $callbackToken . '/order'
            : '';

        // 推送记录先行落库（含打码 payload）
        $payloadForLog = self::buildPushPayload($order, $product, $apiOrderId, $photoBaseUrl, true, $callbackUrl);
        try {
            $pushId = (int) Db::name('order_pushes')->insertGetId([
                'order_id'     => $orderId,
                'push_no'      => $pushNo,
                'api_order_id' => $apiOrderId,
                'payload'      => json_encode($payloadForLog, JSON_UNESCAPED_UNICODE),
                'status'       => 0,
                'created_at'   => $nowStart,
                'updated_at'   => $nowStart,
            ]);
        } catch (\Throwable $e) {
            // 并发重推抢到同一个 push_no 时会撞唯一键，友好返回而不是 500
            if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), '1062')) {
                return ['ok' => false, 'msg' => '该订单正在推送中，请稍后再试'];
            }
            throw $e;
        }

        // 真实提单（密文解出明文身份证）
        $idcardPlain = Crypto::decryptIdcard((string) $order['receiver_idcard_cipher']);
        $realOrder = array_merge($order, ['receiver_idcard' => $idcardPlain]);
        $payloadReal = self::buildPushPayload($realOrder, $product, $apiOrderId, $photoBaseUrl, false, $callbackUrl);

        try {
            $result = $channel->submitOrder($payloadReal);
        } catch (ChannelHttpException $e) {
            $result = ['ok' => false, 'upstream_order_no' => null, 'error' => $e->getMessage(), 'raw' => null];
        } catch (\Throwable $e) {
            // 适配器内部异常也统一成失败结果，避免绕过推送记录落库
            $result = ['ok' => false, 'upstream_order_no' => null, 'error' => $e->getMessage(), 'raw' => null];
        }
        if (!is_array($result)) {
            $result = ['ok' => false, 'upstream_order_no' => null, 'error' => '上游返回结果格式异常', 'raw' => $result];
        }
        // 各适配器返回结构不完全一致：统一补齐字段，避免成功返回缺少 error 键时在日志/状态更新处抛异常
        $result = array_merge([
            'ok'                => false,
            'upstream_order_no' => null,
            'error'             => null,
            'raw'               => null,
            'http_code'         => null,
            'photo_error'       => null,
        ], $result);
        $result['ok'] = !empty($result['ok']);
        $upstreamOrderNo = (string) ($result['upstream_order_no'] ?? '');
        $result['upstream_order_no'] = $upstreamOrderNo;
        $errorText = trim((string) ($result['error'] ?? $result['msg'] ?? ''));
        if (!$result['ok'] && $errorText === '') {
            $errorText = '上游返回失败';
        }

        $now = date('Y-m-d H:i:s');
        Db::name('order_pushes')->where('id', $pushId)->update([
            'response'  => json_encode($result['raw'] ?? null, JSON_UNESCAPED_UNICODE),
            'status'    => $result['ok'] ? 1 : 2,
            'error_msg' => $result['ok'] ? null : $errorText,
            'pushed_at' => $now,
        ]);

        if ($result['ok']) {
            // 只允许待处理/异常订单推进到已提交；若推送期间已被取消/完成，不能覆盖终态
            $affected = Db::name('orders')->where('id', $orderId)->whereIn('status', [1, 5])->update([
                'status'           => 2,
                'push_status'      => 1,
                'push_count'       => $pushNo,
                'channel_order_no' => $upstreamOrderNo !== '' ? $upstreamOrderNo : ($order['channel_order_no'] ?? null),
                'reject_reason'    => null,
                'submitted_at'     => $now,
                'updated_at'       => $now,
            ]);
            if ($affected === 0) {
                self::addEvent($orderId, 'push', "推送上游成功（第{$pushNo}次，上游单号 {$upstreamOrderNo}），但订单状态已变更，未覆盖当前状态", null, $operator);
                return ['ok' => true, 'msg' => '推送成功，上游单号 ' . $upstreamOrderNo];
            }
            self::addEvent($orderId, 'push', "推送上游成功（第{$pushNo}次，上游单号 {$upstreamOrderNo}）", null, $operator);
            // 下单与照片同属一个动作：照片自动上传失败时订单仍算推送成功，但必须留痕
            if (!empty($result['photo_error'])) {
                self::addEvent($orderId, 'photo_resend', '下单成功，但照片自动上传失败：' . $result['photo_error'], null, $operator);
            }
            // 渠道恢复：清零连续失败计数（不发通知，恢复是预期结果）
            self::healthSuccess((int) ($order['channel_id'] ?? 0));
            return ['ok' => true, 'msg' => '推送成功，上游单号 ' . $upstreamOrderNo];
        }

        $affected = Db::name('orders')->where('id', $orderId)->whereIn('status', [1, 5])->update([
            'push_status' => 2,
            'push_count'  => $pushNo,
            'status'      => 5, // 推送失败进异常，可修复后重推
            'reject_reason' => mb_substr($errorText, 0, 255),
            'updated_at'  => $now,
        ]);
        self::addEvent($orderId, 'push', "推送上游失败（第{$pushNo}次）：" . $errorText, null, $operator);
        if ($affected === 0) {
            // 推送期间订单已进入终态，仅留痕，不把终态改回异常
            self::addEvent($orderId, 'push', "推送失败但订单状态已变更，未覆盖当前状态", null, $operator);
        }
        // 渠道健康：连续基础设施故障达阈值时告警（业务失败不告警）
        self::healthFailure((int) ($order['channel_id'] ?? 0), $errorText, $result['http_code'] ?? null);
        return ['ok' => false, 'msg' => '推送失败: ' . $errorText];
    }

    /** 渠道推送成功：清零失败计数 */
    private static function healthSuccess(int $channelId): void
    {
        try {
            \app\service\notify\ChannelHealth::recordSuccess($channelId);
        } catch (\Throwable $e) {
            \think\facade\Log::error('[notify] 渠道健康记录失败: ' . $e->getMessage());
        }
    }

    /** 渠道推送失败：累计计数，达阈值发渠道故障告警 */
    private static function healthFailure(int $channelId, string $error, ?int $httpCode): void
    {
        try {
            $shouldAlert = \app\service\notify\ChannelHealth::recordFailure($channelId, $error, $httpCode);
            if ($shouldAlert) {
                \app\service\notify\NotifyService::channelDown(
                    $channelId,
                    \app\service\notify\ChannelHealth::statusOf($channelId)
                );
            }
        } catch (\Throwable $e) {
            \think\facade\Log::error('[notify] 渠道故障告警失败: ' . $e->getMessage());
        }
    }

    /**
     * 组装提单参数
     *
     * @param bool $masked true=日志用（身份证打码）
     */
    private static function buildPushPayload(
        array $order,
        ?array $product,
        string $apiOrderId,
        string $photoBaseUrl,
        bool $masked,
        string $callbackUrl = ''
    ): array
    {
        $idcard = $masked
            ? mask_idcard(Crypto::decryptIdcard((string) $order['receiver_idcard_cipher']))
            : Crypto::decryptIdcard((string) $order['receiver_idcard_cipher']);

        $photos = self::decode($order['photos'] ?? null) ?? [];
        $photoUrls = self::preparePhotos($photos, $photoBaseUrl, $masked);
        $orderSnapshot = self::decode($order['product_snapshot'] ?? null) ?? [];
        $specUpstreamCode = trim((string) ($orderSnapshot['spec_upstream_code'] ?? ''));
        $snapshotProductCode = trim((string) ($orderSnapshot['channel_product_code'] ?? ''));
        $productCode = $specUpstreamCode !== ''
            ? $specUpstreamCode
            : ($snapshotProductCode !== '' ? $snapshotProductCode : (string) ($product['channel_product_code'] ?? ''));

        $receiverName = (string) ($order['receiver_name'] ?? '');
        $receiverPhone = (string) ($order['receiver_phone'] ?? '');
        $receiverAddress = (string) ($order['receiver_address'] ?? '');
        if ($masked) {
            $receiverName = $receiverName !== '' ? mb_substr($receiverName, 0, 1) . '***' : '';
            $receiverPhone = $receiverPhone !== '' ? mask_phone($receiverPhone) : '';
            $receiverAddress = $receiverAddress !== '' ? mb_substr($receiverAddress, 0, 6) . '***' : '';
        }

        return [
            'api_order_id'     => $apiOrderId,
            'product_code'     => $productCode,
            'product_name'     => (string) ($product['title'] ?? ''),
            'spec_id'          => $orderSnapshot['spec_id'] ?? null,
            'spec_name'        => (string) ($orderSnapshot['spec_name'] ?? ''),
            'spec_desc'        => (string) ($orderSnapshot['spec_desc'] ?? ''),
            'receiver_name'    => $receiverName,
            'receiver_phone'   => $receiverPhone,
            'receiver_idcard'  => $idcard,
            'receiver_province' => $order['receiver_province'],
            'receiver_city'    => $order['receiver_city'],
            'receiver_district' => $order['receiver_district'],
            'receiver_province_code' => $order['receiver_province_code'] ?? '',
            'receiver_city_code'     => $order['receiver_city_code'] ?? '',
            'receiver_district_code' => $order['receiver_district_code'] ?? '',
            'receiver_address' => $receiverAddress,
            'select_number'    => $order['select_number'],
            'number_meta'      => self::decode($order['number_meta'] ?? null) ?? [],
            // 日志版不再保存回调地址（回调 token 属于渠道凭证）；真实提单仍带 callbackUrl
            'callback_url'     => $masked ? '' : $callbackUrl,
            'photos'           => $photoUrls,
            '_masked'          => $masked,
        ];
    }

    /**
     * 按渠道要求准备照片
     *
     * 三种形态（由适配器 photoMode() 决定）：
     *   url       → 完整外链字符串（绝大多数上游）
     *   base64    → data:image 前缀的 base64（172）
     *   multipart → PhotoAsset 对象，适配器自己取 binary() 上传（极团）
     *
     * 日志版本（$masked=true）永远只放 URL —— 不能把 base64 或二进制写进 order_pushes.payload，
     * 否则单条记录会膨胀到几 MB。
     *
     * @param array<string, array{file?: string}> $photos 订单里的照片快照
     */
    private static function preparePhotos(array $photos, string $photoBaseUrl, bool $masked): array
    {
        if ($photos === []) return [];

        // 日志用：一律输出可读 URL
        if ($masked) {
            $out = [];
            foreach ($photos as $key => $p) {
                $stored = (string) ($p['file'] ?? '');
                $out[$key] = self::toAbsoluteUrl($stored, $photoBaseUrl);
            }
            return $out;
        }

        $mode = self::$currentPhotoMode ?? 'url';
        $out = [];
        foreach ($photos as $key => $p) {
            $asset = PhotoAsset::fromStored((string) ($p['file'] ?? ''));
            if ($asset === null) continue;

            $out[$key] = match ($mode) {
                'base64'    => $asset->base64(),
                'multipart' => $asset,
                // 本地照片用签名URL（30天），避免 /storage/photos 被直读；云端URL原样
                // 签名结果是相对路径，必须补成完整 URL 上游才能拉取
                default     => self::toAbsoluteUrl(
                    \app\service\MediaGate::url((string) ($p['file'] ?? ''), \app\service\MediaGate::TTL_UPSTREAM),
                    $photoBaseUrl
                ) ?: self::toAbsoluteUrl($asset->url(), $photoBaseUrl),
            };
        }
        return $out;
    }

    /** 相对路径补域名；已是绝对 URL 则原样返回 */
    private static function toAbsoluteUrl(string $stored, string $photoBaseUrl): string
    {
        if ($stored === '') return '';
        if (preg_match('#^https?://#i', $stored)) return $stored;
        if (str_starts_with($stored, 'data:')) return '[base64]';   // 日志里不落 base64
        return rtrim($photoBaseUrl, '/') . '/' . ltrim($stored, '/');
    }

    /** 推送期间暂存当前渠道的照片模式（避免层层传参） */
    private static ?string $currentPhotoMode = null;

    // ------------------------------------------------------------------
    // 回调 / 对账 → 状态流转（幂等）
    // ------------------------------------------------------------------

    /**
     * 应用上游状态到订单（回调与对账共用）
     *
     * @param array $normalized 适配器 parseOrderCallback/queryOrders 的标准化结构
     * @param string $source callback | reconcile | manual
     */
    public static function applyUpstreamState(array $normalized, string $source, string $operator = 'system'): bool
    {
        // 回调与查单共用：整个状态应用放在事务内，并在读取订单时加行锁，
        // 避免两条并发回调基于旧状态各自更新造成终态降级/字段覆盖
        Db::startTrans();
        try {
            $result = self::doApplyUpstreamState($normalized, $source, $operator);
            Db::commit();
            return $result;
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    private static function doApplyUpstreamState(array $normalized, string $source, string $operator = 'system'): bool
    {
        $apiOrderId = trim((string) ($normalized['api_order_id'] ?? ''));
        if ($apiOrderId === '') {
            return false;
        }

        // apiOrderId 固定为系统订单号，优先直接按 orders.order_no 命中
        // （不依赖推送记录：推送记录可能被数据清理删掉，但订单号永远在）
        $order = Db::name('orders')->where('order_no', $apiOrderId)->find();

        // 兼容历史数据：早期推送给上游的是 {order_id}-{push_no}
        if (!$order) {
            $push = Db::name('order_pushes')
                ->where('api_order_id', $apiOrderId)
                ->order('id', 'desc')
                ->find();
            if ($push) {
                $order = Db::name('orders')->where('id', (int) $push['order_id'])->find();
            }
        }
        // 推送记录已被清理/规范化时，按旧格式解析回订单 ID（在途回调用旧单号）
        if (!$order && preg_match('/^(\d+)-(\d+)$/', $apiOrderId, $m)) {
            $order = Db::name('orders')->where('id', (int) $m[1])->find();
        }
        if (!$order) {
            return false;
        }
        // 事务内加行锁重读，确保后续状态守卫基于最新订单状态
        $lockedOrder = Db::name('orders')->where('id', (int) $order['id'])->lock(true)->find();
        if (!$lockedOrder) {
            return false;
        }
        $order = $lockedOrder;

        // 账户隔离：回调必须来自订单所属的渠道账户，防止 A 账户凭证篡改 B 账户订单
        $fromChannel = $normalized['_channel_id'] ?? null;
        if ($fromChannel !== null
            && (int) $order['channel_id'] !== (int) $fromChannel
            && $source === 'callback'
        ) {
            self::addEvent((int) $order['id'], 'callback_reject', '回调来源账户与订单不符，已忽略', [
                'callback_channel_id' => (int) $fromChannel,
                'order_channel_id'    => (int) $order['channel_id'],
            ], 'system');
            return false;
        }

        // 幂等：所有可更新字段都与库里一致才跳过
        // （早期只比 status/express/number/financial/iccid，ship/active/charge/充值/激活时间变化会被吞掉）
        $idemFields = [
            'status', 'number_status', 'financial_status', 'financial_reason',
            'express_no', 'iccid', 'activation_time', 'recharge_amount',
            'ship_status', 'active_status', 'charge_status',
        ];
        $unchanged = true;
        foreach ($idemFields as $f) {
            if (!array_key_exists($f, $normalized) || $normalized[$f] === null) {
                continue;
            }
            if ((string) ($order[$f] ?? '') !== (string) $normalized[$f]) {
                $unchanged = false;
                break;
            }
        }

        // 幂等还要覆盖「状态文字 / 物流公司 / 上游单号回填 / 选号回填 / 失败原因 / 发货时间」
        // 否则只有这些字段变化时会被提前 return 吞掉（手动查单曾因此显示有差异但不落库）。
        $statusText = (string) ($normalized['upstream_status_name'] ?? '');
        if ($statusText === '') {
            $statusText = (string) ($normalized['upstream_order_status'] ?? '');
        }
        if ($statusText !== '' && (string) ($order['upstream_status_text'] ?? '') !== mb_substr($statusText, 0, 32)) {
            $unchanged = false;
        }
        if (!empty($normalized['express'])
            && (string) ($order['express_company'] ?? '') !== (string) $normalized['express']) {
            $unchanged = false;
        }
        if (empty($order['channel_order_no']) && !empty($normalized['channel_order_no'])) {
            $unchanged = false;
        }
        if (empty($order['select_number']) && !empty($normalized['select_number'])) {
            $unchanged = false;
        }

        $normalizedStatus = (int) ($normalized['status'] ?? $order['status'] ?? 0);
        $reason = (string) ($normalized['reject_reason'] ?? $normalized['remark'] ?? '');
        if ($reason !== '' && in_array($normalizedStatus, [4, 5], true)
            && (string) ($order['reject_reason'] ?? '') !== mb_substr($reason, 0, 255)) {
            $unchanged = false;
        }

        $willShipEarly = (int) ($normalized['ship_status'] ?? 0) >= 2 || $normalizedStatus >= 3;
        if ($willShipEarly && empty($order['completed_at'])) {
            $unchanged = false;
        }

        if ($unchanged) {
            return true;
        }

        $update = ['updated_at' => date('Y-m-d H:i:s')];
        foreach ([
            'status', 'number_status', 'financial_status', 'financial_reason',
            'express_no', 'iccid', 'activation_time', 'recharge_amount',
            'ship_status', 'active_status', 'charge_status',
        ] as $field) {
            if (array_key_exists($field, $normalized) && $normalized[$field] !== null) {
                $update[$field] = $normalized[$field];
            }
        }
        // 适配器输出 express（配送方式文本）→ 本地 express_company
        if (!empty($normalized['express'])) {
            $update['express_company'] = $normalized['express'];
        }

        // 保存上游原始状态文字：优先用适配器给的展示名（中文），没有才回退状态码
        // （本地主状态只有 1-5，表达不了「待传照片」这类上游特有能力）
        if ($statusText !== '') {
            $update['upstream_status_text'] = mb_substr($statusText, 0, 32);
        }

        // ---- 单向守卫：回调重放/乱序不允许状态回退 ----
        // 主状态只进不退；5 异常 仅可来自 1/2
        if (isset($update['status'])) {
            $cur = (int) $order['status'];
            $new = (int) $update['status'];
            $ok  = match (true) {
                $new === $cur               => false,
                in_array($cur, self::TERMINAL, true) => false, // 已完成/订单失败 不可回退
                $new === 4                  => in_array($cur, [1, 2, 5], true), // 失败可从待处理/已提交/异常进入
                $new === 5                  => in_array($cur, [1, 2], true),    // 异常可从待处理/已提交进入
                $new === 3                  => in_array($cur, [1, 2, 5], true), // 完成可从待处理/已提交/异常进入
                $new === 2                  => $cur === 1,
                default                     => false,
            };
            if (!$ok) {
                unset($update['status']);
            }
        }
        // 激活状态只进不退
        if (isset($update['number_status']) && (int) $update['number_status'] <= (int) ($order['number_status'] ?? 0)) {
            unset($update['number_status']);
        }
        // 自动推进到「已完成」：发货 + 激活都完成（不看充值）
        $effShip = isset($update['ship_status']) ? (int) $update['ship_status'] : (int) ($order['ship_status'] ?? 0);
        $effActive = isset($update['active_status']) ? (int) $update['active_status'] : (int) ($order['active_status'] ?? 0);
        if ($effShip >= 2 && $effActive === 2 && !in_array((int) ($update['status'] ?? $order['status']), [4], true)) {
            $update['status'] = 3;
        }
        // 派生三维独立状态（发货/激活/充值）
        if (!empty($normalized['express_no'])) {
            $update['ship_status'] = 2; // 有物流单号 = 已发货
        }
        $numSt = isset($update['number_status']) ? (int) $update['number_status'] : (int) ($order['number_status'] ?? 0);
        if ($numSt >= 2) {
            $update['active_status'] = 2;
        }
        if ($numSt === 3) {
            $update['charge_status'] = 2;
        }
        // 失败原因：适配器有的返回 remark，有的返回 reject_reason；状态 4/5 都应落库
        $reason = (string) ($normalized['reject_reason'] ?? $normalized['remark'] ?? '');
        $effStatus = (int) ($update['status'] ?? $order['status'] ?? 0);
        if ($reason !== '' && in_array($effStatus, [4, 5], true)) {
            $update['reject_reason'] = mb_substr($reason, 0, 255);
        }
        // 上游单号补录
        if (!empty($normalized['channel_order_no']) && empty($order['channel_order_no'])) {
            $update['channel_order_no'] = $normalized['channel_order_no'];
        }
        // 开卡号码回填（上游开卡后 select_number 可能刷新）
        if (!empty($normalized['select_number']) && empty($order['select_number'])) {
            $update['select_number'] = $normalized['select_number'];
        }
        // 发货时间：只在首次变为已发货时写入（不覆盖）
        // 失败/异常/取消（status 4/5/6）不是发货，不能写 completed_at
        $willShip = (isset($update['ship_status']) && (int) $update['ship_status'] >= 2)
            || (isset($update['status']) && (int) $update['status'] === 3);
        if ($willShip && empty($order['completed_at'])) {
            $update['completed_at'] = date('Y-m-d H:i:s');
        }

        // 守卫后无实质变更：视为幂等命中，不写事件
        if (count($update) === 1) {
            return true;
        }

        Db::name('orders')->where('id', (int) $order['id'])->update($update);

        // 事件标题（人话）
        $parts = [];
        if (isset($update['status'])) {
            $parts[] = '状态→' . (self::STATUS_LABELS[(int) $update['status']] ?? $update['status']);
        }
        if (isset($update['express_no'])) {
            $parts[] = '物流 ' . ($update['express_company'] ?? $order['express_company'] ?? '') . ' ' . $update['express_no'];
        }
        if (isset($update['number_status'])) {
            $parts[] = self::NUMBER_STATUS_LABELS[(int) $update['number_status']] ?? '';
        }
        if (isset($update['financial_status'])) {
            $parts[] = self::FINANCIAL_STATUS_LABELS[(int) $update['financial_status']] ?? '';
        }
        if (isset($update['reject_reason'])) {
            $parts[] = '原因: ' . $update['reject_reason'];
        }
        $sourceLabel = match ($source) {
            'reconcile' => '对账修正',
            'manual'    => '手动查单更新',
            default     => '上游回调',
        };
        $title = $sourceLabel . '：' . (implode('；', array_filter($parts)) ?: '数据同步');
        self::addEvent((int) $order['id'], $source, $title, ['normalized' => $normalized], $operator);

        // 发货 / 激活不在 addEvent 的 type 里，需要按字段单独判断
        self::notifyShipAndActive($order, $update);

        // 上游带回新的物流单号：触发物流订阅（异常不影响回调处理）
        if (isset($update['express_no']) && trim((string) $update['express_no']) !== '') {
            try {
                \app\service\logistics\ExpressSubscribeService::ensureForOrder((int) $order['id']);
            } catch (\Throwable $e) {
                \think\facade\Log::error('[logistics_subscribe] order#' . $order['id'] . ': ' . $e->getMessage());
            }
        }

        // 状态变为失败/异常 → 订单异常通知（callback/reconcile 走这里，addEvent 不映射）
        $problemEvent = \app\service\notify\EventMap::byStatus((int) ($update['status'] ?? 0));
        if ($problemEvent !== null) {
            try {
                $fresh = Db::name('orders')->where('id', (int) $order['id'])->find();
                if ($fresh) {
                    $problem = match ($source) {
                        'reconcile' => '对账发现订单异常',
                        'manual'    => '手动查单发现订单异常',
                        default     => '上游回调返回异常/失败状态',
                    };
                    \app\service\notify\NotifyService::orderEvent($fresh, $problemEvent, [
                        'problem' => $problem . ($fresh['reject_reason'] ? '：' . $fresh['reject_reason'] : ''),
                    ]);
                }
            } catch (\Throwable $e) {
                \think\facade\Log::error('[notify] 订单异常通知失败: ' . $e->getMessage());
            }
        }

        return true;
    }

    /**
     * 发货 / 激活通知
     *
     * 为什么要单独处理而不是在 addEvent 里：
     * 这两个不是「事件」，而是 update 里的字段变化，addEvent 的 type 表达不了。
     *
     * 发货只在「首次」通知：completed_at 只在第一次发货时写入，
     * 用它做判据和现有「发货时间只写一次」的语义完全一致，不用额外加标记。
     */
    private static function notifyShipAndActive(array $order, array $update): void
    {
        try {
            // 首次发货：失败/异常/取消（status 4/5/6）不触发发货通知
            $willShip = (isset($update['ship_status']) && (int) $update['ship_status'] >= 2)
                || (isset($update['status']) && (int) $update['status'] === 3);
            if ($willShip && empty($order['completed_at'])) {
                $fresh = Db::name('orders')->where('id', (int) $order['id'])->find();
                if ($fresh) {
                    \app\service\notify\NotifyService::orderEvent($fresh, 'order.shipped');
                }
            }

            // 激活：只进不退，number_status 变 2 才算新激活
            $newActive = (int) ($update['active_status'] ?? 0);
            $oldActive = (int) ($order['active_status'] ?? 0);
            if ($newActive === 2 && $oldActive !== 2) {
                $fresh = Db::name('orders')->where('id', (int) $order['id'])->find();
                if ($fresh) {
                    \app\service\notify\NotifyService::orderEvent($fresh, 'order.activated');
                }
            }
        } catch (\Throwable $e) {
            \think\facade\Log::error('[notify] 发货/激活通知失败 #' . ($order['id'] ?? 0) . ': ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // 工具
    // ------------------------------------------------------------------

    /** 追加订单事件 */
    public static function addEvent(int $orderId, string $type, string $title, ?array $content = null, string $operator = 'system'): void
    {
        $operator = self::resolveOperator($operator);
        Db::name('order_events')->insert([
            'order_id'   => $orderId,
            'type'       => $type,
            'title'      => mb_substr($title, 0, 100),
            'content'    => $content === null ? null : json_encode($content, JSON_UNESCAPED_UNICODE),
            'operator'   => $operator,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        // 事件 → 通知（内部自行判断是否需要发、发给谁；任何异常都不影响主流程）
        self::dispatchNotify($orderId, $type, $title);

        // 开放 API 订单事件：进入下游回调队列 / 失败单自动退回渠道余额
        try {
            \app\service\openapi\OrderApiService::onOrderEvent($orderId, $type);
        } catch (\Throwable $e) {
            \think\facade\Log::error('[openapi] onOrderEvent #' . $orderId . ': ' . $e->getMessage());
        }
    }

    /**
     * 操作人展示名：后台人工操作写成「显示名（登录名 #ID）」
     *
     * order_events.operator 列只有 50 字符；旧事件仍是登录名，前端会做兼容展示。
     * 系统/回调/客户类标识保持不变。
     */
    private static function resolveOperator(string $operator): string
    {
        $operator = trim($operator);
        if ($operator === '') {
            return 'system';
        }
        if (in_array(strtolower($operator), ['system', 'auto', 'h5', 'pay', 'callback', 'cron'], true)) {
            return $operator;
        }
        try {
            $request = request();
            $login = (string) ($request->adminName ?? '');
            if ($login !== '' && $login === $operator) {
                $real = trim((string) ($request->adminRealName ?? ''));
                $id = (int) ($request->adminId ?? 0);
                $suffix = $id > 0 ? ' #' . $id : '';
                $operator = $real !== '' && $real !== $operator
                    ? $real . '（' . $operator . $suffix . '）'
                    : $operator . $suffix;
            }
        } catch (\Throwable) {
            // 无请求上下文（CLI/队列）时保持原值
        }
        return mb_substr($operator, 0, 50);
    }

    /**
     * 把订单事件转成通知
     *
     * 单独抽出来是为了让 addEvent 保持简短，并且异常隔离更清晰：
     * 通知模块出任何问题都不能影响订单时间线写入。
     */
    private static function dispatchNotify(int $orderId, string $type, string $title): void
    {
        try {
            $event = \app\service\notify\EventMap::byType($type, $title);
            if ($event === null) {
                return;
            }
            $order = Db::name('orders')->where('id', $orderId)->find();
            if (!$order) {
                return;
            }
            $extra = [];
            if ($event === 'order.problem') {
                // addEvent 的 title 通常已含具体错误（如「推送上游失败（第1次）：cURL error 28」），
                // 优先用它；reject_reason 只在 title 是泛化描述时兜底
                $problem = '';
                if (str_contains($title, '：') || str_contains($title, ':')) {
                    $problem = $title;
                } else {
                    $problem = (string) ($order['reject_reason'] ?: $title);
                }
                $extra['problem'] = $problem;
            }
            \app\service\notify\NotifyService::orderEvent($order, $event, $extra);
        } catch (\Throwable $e) {
            \think\facade\Log::error('[notify] addEvent 转通知失败 #' . $orderId . ': ' . $e->getMessage());
        }
    }

    /**
     * 可发地区校验（最小粒度到「市」）
     *
     * service_regions 唯一格式（国标 6 位码，省码做 key）：
     *   { "510000": [] }                       → 四川省全省可发
     *   { "510000": ["510100","510300"] }      → 只发成都、自贡
     *   null                                    → 全国可发
     *
     * 用户提交的是名称（四川省 / 成都市），先用 Region 换成编码再比对。
     */
    public static function checkRegion(array $product, string $province, string $city): void
    {
        $regions = self::decode($product['service_regions'] ?? null);
        if (empty($regions) || !is_array($regions)) {
            return; // 全国可发
        }

        // 用户地址 → 编码
        $pcode = \app\service\Region::codeByName($province, 1);
        if ($pcode === '') {
            $pcode = \app\service\Region::codeByShortName($province, 1);
        }
        if ($pcode === '') {
            throw new RuntimeException('该地区暂不可办理');
        }

        $allowed = $regions[$pcode] ?? null;
        if (!is_array($allowed)) {
            throw new RuntimeException('该地区暂不可办理');
        }
        // 空数组 = 全省可发
        if ($allowed === []) {
            return;
        }

        $ccode = \app\service\Region::codeByName($city, 2, $pcode);
        if ($ccode === '') {
            // 直辖市：该省下只有一个市级项
            $siblings = \app\service\Region::cities($pcode);
            $ccode = count($siblings) === 1 ? (string) $siblings[0] : '';
        }

        $codes = array_map('strval', $allowed);
        if ($ccode === '' || !in_array($ccode, $codes, true)) {
            throw new RuntimeException('该地区暂不可办理');
        }
    }

    /** 年龄校验：身份证出生日期 vs 产品 age_min/age_max */
    public static function checkAge(array $product, string $idcard): void
    {
        $ageMin = $product['age_min'] !== null ? (int) $product['age_min'] : null;
        $ageMax = $product['age_max'] !== null ? (int) $product['age_max'] : null;
        if ($ageMin === null && $ageMax === null) {
            return;
        }
        $birth = substr($idcard, 6, 8);
        $age = (int) date('Y') - (int) substr($birth, 0, 4);
        if ((int) date('md') < (int) substr($birth, 4, 4)) {
            $age--; // 未到生日
        }
        if ($ageMin !== null && $age < $ageMin) {
            throw new RuntimeException("该产品要求满 {$ageMin} 周岁");
        }
        if ($ageMax !== null && $age > $ageMax) {
            throw new RuntimeException("该产品要求不超过 {$ageMax} 周岁");
        }
    }

    /**
     * 临时照片转正（统一交给 OrderPhotoService；下单时的产品要求在这里校验）
     *
     * @return array 键 → {file, token, size}
     */
    private static function materializePhotos(array $product, array $photoTokens): array
    {
        return OrderPhotoService::materializeForCreate($product, $photoTokens);
    }

    /**
     * 解析推广来源（两个独立维度）
     *
     *   /site/s/s1               → 推广用户（admins.shop_code），谁推的
     *   .../c/xhs001             → 销售渠道（sales_channels.code），用什么渠道推的
     *
     * 两者可任意组合，互不依赖：
     *   /site/s/s1/c/xhs001  用户 A 通过小红书渠道推广
     *   /site/s/s1           用户 A 分享默认店铺链接
     *   .../c/xhs001         公共投放，无归属人（由店铺入口决定归属）
     *
     * 规则：实时归因，不缓存、不设有效期；未匹配的原始 code 保留在 orders.source
     * 便于运营排查失效链接，但不建立关联（不产生错误业绩）。
     *
     * @return array{user: array, channel: array, source: ?string}
     */
    private static function resolvePromo(string $rawUser, string $rawChannel): array
    {
        $channelCode = strtolower(trim($rawChannel));
        $user = ['id' => null, 'name' => null, 'code' => null];
        $channel = ['id' => null, 'name' => null];

        // 用户维度
        if ($rawUser !== '') {
            $user = ShopCode::resolve($rawUser);
        }

        // 渠道维度
        $sourceValue = null;
        if ($channelCode !== '' && preg_match('/^[a-z0-9_-]{1,32}$/', $channelCode)) {
            $row = Db::name('sales_channels')
                ->where('code', $channelCode)
                ->field('id, name, status')
                ->find();
            if ($row && (int) $row['status'] === 1) {
                $channel = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
                $sourceValue = $channelCode;
            } else {
                // 渠道不存在/已停用：保留原始值供排查，但不关联
                $sourceValue = $channelCode;
            }
        }

        return ['user' => $user, 'channel' => $channel, 'source' => $sourceValue];
    }

    /**
     * 生成订单号：YYMMDD + 当日序号（3 位起，超 999 自动扩展为 4 位）
     * 示例：261121001、261121002 … 261121999 → 2611211000
     * 唯一性：order_no 唯一索引 + 冲突重试
     */
    public static function genOrderNo(): string
    {
        $prefix = date('ymd'); // 261121
        $prefixLen = strlen($prefix);
        $seqExpr = 'CAST(SUBSTRING(order_no, ' . ($prefixLen + 1) . ') AS UNSIGNED) DESC';

        // 取当日最大序号；同时参考物理删除墓碑，已删除的订单号永不复用
        $maxSeq = 0;
        $hasPurgeLog = true;
        try {
            $tomb = Db::name('order_purge_logs')
                ->whereLike('order_no', $prefix . '%')
                ->orderRaw($seqExpr)
                ->value('order_no');
            if ($tomb) {
                $maxSeq = max($maxSeq, (int) substr((string) $tomb, $prefixLen));
            }
        } catch (\Throwable) {
            // 老版本尚未建墓碑表时不影响下单
            $hasPurgeLog = false;
        }
        $maxNo = Db::name('orders')
            ->whereLike('order_no', $prefix . '%')
            ->orderRaw($seqExpr)
            ->value('order_no');
        if ($maxNo) {
            $maxSeq = max($maxSeq, (int) substr((string) $maxNo, $prefixLen));
        }

        $seq = $maxSeq + 1;
        for ($retry = 0; $retry < 100; $retry++) {
            $no = $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            $exists = Db::name('orders')->where('order_no', $no)->count() > 0;
            if (!$exists && $hasPurgeLog) {
                $exists = Db::name('order_purge_logs')->where('order_no', $no)->count() > 0;
            }
            if (!$exists) {
                return $no;
            }
            $seq++;
        }
        throw new RuntimeException('订单号生成失败，请重试');
    }

    /** 18 位身份证校验（含 GB11643 校验位） */
    public static function isValidIdcard(string $id): bool
    {
        if (!preg_match('/^\d{17}[\dX]$/', $id)) {
            return false;
        }
        $birth = substr($id, 6, 8);
        if (!checkdate((int) substr($birth, 4, 2), (int) substr($birth, 6, 2), (int) substr($birth, 0, 4))) {
            return false;
        }
        $weights = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];
        $codes   = ['1', '0', 'X', '9', '8', '7', '6', '5', '4', '3', '2'];
        $sum = 0;
        for ($i = 0; $i < 17; $i++) {
            $sum += (int) $id[$i] * $weights[$i];
        }
        return $codes[$sum % 11] === $id[17];
    }

    private static function decode(mixed $value): mixed
    {
        return is_string($value) ? (json_decode($value, true) ?? null) : $value;
    }
}
