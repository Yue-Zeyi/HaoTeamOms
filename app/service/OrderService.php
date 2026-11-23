<?php
declare(strict_types=1);

namespace app\service;

use app\service\captcha\Ticket;
use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\http\ChannelHttpException;
use app\service\risk\RiskBlockedException;
use app\service\risk\RuleEngine;
use app\service\storage\Manager as StorageManager;
use app\service\storage\PhotoAsset;
use RuntimeException;
use think\facade\Db;

/**
 * 订单服务：C 端下单 / 推送上游 / 回调与对账驱动状态流转
 * 状态机（定稿）：1待处理 2处理中 3已发货 4已激活 5异常 6已取消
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
        self::checkRegion($product, (string) $in['receiver_province'], (string) $in['receiver_city']);

        // 2. 身份证校验（格式 + 校验位 + 年龄）
        $idcard = strtoupper(preg_replace('/\s/u', '', (string) $in['receiver_idcard']));
        if (!self::isValidIdcard($idcard)) {
            throw new RuntimeException('身份证号格式不正确');
        }
        self::checkAge($product, $idcard);

        // 3. 风控（黑名单 + 频率规则）
        // 构造与 orders 列同名的上下文，供 RuleEngine 各维度取用
        $riskCtx = [
            'receiver_phone'       => (string) $in['receiver_phone'],
            'receiver_idcard_hash' => Crypto::idcardHash($idcard),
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

        // 4. 材料完备性（按产品开关）
        $photos = self::materializePhotos($product, (array) ($in['photos'] ?? []));
        $selectNumber = trim((string) ($in['select_number'] ?? ''));
        if ((int) $product['need_select_number'] === 1 && $selectNumber === '') {
            throw new RuntimeException('该产品需要选择号码');
        }

        // 4.5 下单前置验证（短信验证码 / 三要素核验）
        $verifyMode = (int) ($product['verify_mode'] ?? 0);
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
                if (!VerifyService::verifyToken($token, $phone, $idcard)) {
                    throw new RuntimeException('三要素核验已过期，请重新核验');
                }
            }
        }

        // 4.6 商品价格（>0 走支付流程，支付成功后才推上游）
        $salePrice = round((float) ($product['sale_price'] ?? 0), 2);
        $needPay   = $salePrice > 0;

        // 5. 组装落库
        $now = date('Y-m-d H:i:s');
        // 只有「上游产品 + 有效渠道」才关联渠道；其余一律 null（避免写入 0）
        $channelId = null;
        if ((int) $product['source_type'] === 2 && !empty($product['channel_id'])) {
            $channelId = (int) $product['channel_id'];
            // 渠道必须存在且启用，否则下单后无法推送（提前拦截，避免产生异常单）
            $ch = Db::name('channels')->where('id', $channelId)->field('id, status')->find();
            if (!$ch) {
                throw new RuntimeException('该产品关联的上游渠道已被删除，请联系客服');
            }
            if ((int) $ch['status'] !== 1) {
                throw new RuntimeException('该产品关联的上游渠道已停用，请联系客服');
            }
        } elseif ((int) $product['source_type'] === 2 && empty($product['channel_id'])) {
            // 产品数据异常（标了上游但没绑渠道）—— 直接拒绝，避免静默变成异常单
            throw new RuntimeException('该产品未配置上游渠道，请联系客服');
        }
        $snapshot = [
            // 产品类型决定展示形态（号卡看流量通话，宽带看带宽/时长）
            'product_type' => (string) ($product['product_type'] ?? 'sim'),
            'title' => $product['title'], 'subtitle' => $product['subtitle'],
            'cover_img' => $product['cover_img'], 'operator' => $product['operator'],
            'monthly_fee' => $product['monthly_fee'], 'data_general' => $product['data_general'],
            'data_directional' => $product['data_directional'], 'voice_minutes' => $product['voice_minutes'],
            'contract_period' => $product['contract_period'], 'delivery_method' => $product['delivery_method'],
            // 下单时点价格与佣金快照（产品后续改价不影响历史订单对账）
            'sale_price' => $salePrice,
            'commission' => $product['upstream_commission'],
            'rebate_type' => $product['rebate_type'],
        ];

        // 5.1 销售渠道归因（实时归因：以本次下单链接里的 ?c= 为准，不做缓存/有效期）
        $promo = self::resolvePromo(
            (string) ($in['promo_user'] ?? ''),
            (string) ($in['source'] ?? '')
        );

        $order = [
            'order_no'              => self::genOrderNo(),
            'product_id'            => (int) $product['id'],
            'channel_id'            => $channelId,
            'product_snapshot'      => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'commission'            => $product['upstream_commission'],
            'rebate_type'           => $product['rebate_type'],
            'receiver_name'         => mb_substr(trim((string) $in['receiver_name']), 0, 50),
            'receiver_phone'        => preg_replace('/\D/', '', (string) $in['receiver_phone']),
            'receiver_idcard_cipher' => Crypto::encryptIdcard($idcard),
            'receiver_idcard_hash'  => Crypto::idcardHash($idcard),
            'receiver_province'     => (string) $in['receiver_province'],
            'receiver_city'         => (string) $in['receiver_city'],
            'receiver_district'     => (string) $in['receiver_district'],
            // 行政区划编码：名称会因区划调整而变，编码不变，用于统计/对账/对接物流
            'receiver_province_code' => self::regionCode($in['receiver_province_code'] ?? '', 2),
            'receiver_city_code'     => self::regionCode($in['receiver_city_code'] ?? '', 4),
            'receiver_district_code' => self::regionCode($in['receiver_district_code'] ?? '', 6),
            'receiver_address'      => mb_substr(trim((string) $in['receiver_address']), 0, 255),
            'select_number'         => $selectNumber ?: null,
            'photos'                => json_encode($photos, JSON_UNESCAPED_UNICODE),
            'source'                => $promo['source'],
            'promo_channel_id'      => $promo['channel']['id'],
            'promo_channel_name'    => $promo['channel']['name'],
            'promo_user_id'         => $promo['user']['id'],
            'promo_user_name'       => $promo['user']['name'],
            'promo_user_code'       => $promo['user']['code'],
            'create_ip'             => (string) ($in['ip'] ?? ''),
            'create_ua'             => mb_substr($ua, 0, 255) ?: null,
            'status'                => 1,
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
            $orderId = (int) Db::name('orders')->insertGetId($order);
            self::addEvent($orderId, 'h5_create', '客户下单', [
                'product' => $snapshot['title'], 'select_number' => $selectNumber ?: null,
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

        return [
            'id' => $orderId,
            'order_no' => $order['order_no'],
            'status' => 1,
            'need_pay' => $needPay,
            'pay_amount' => $salePrice,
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
     * 推送订单到上游渠道（首次推送或重推，重推自动换新 apiOrderId）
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
        if (in_array((int) $order['status'], [4, 6], true)) {
            return ['ok' => false, 'msg' => '已激活/已取消的订单不可重提'];
        }
        if (empty($order['channel_id'])) {
            return ['ok' => false, 'msg' => '该订单为纯本地产品，无上游渠道'];
        }

        try {
            $channel = ChannelManager::makeById((int) $order['channel_id']);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }

        $product = Db::name('products')->where('id', (int) $order['product_id'])->find();
        $pushNo  = (int) $order['push_count'] + 1;
        $apiOrderId = $orderId . '-' . $pushNo;

        // 记录当前渠道要的照片形态（url/base64/multipart），供 buildPushPayload 分流
        self::$currentPhotoMode = $channel->photoMode();

        // 推送记录先行落库（含打码 payload）
        $payloadForLog = self::buildPushPayload($order, $product, $apiOrderId, $photoBaseUrl, true);
        $pushId = (int) Db::name('order_pushes')->insertGetId([
            'order_id'     => $orderId,
            'push_no'      => $pushNo,
            'api_order_id' => $apiOrderId,
            'payload'      => json_encode($payloadForLog, JSON_UNESCAPED_UNICODE),
            'status'       => 0,
            'created_at'   => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        // 真实提单（密文解出明文身份证）
        $idcardPlain = Crypto::decryptIdcard((string) $order['receiver_idcard_cipher']);
        $realOrder = array_merge($order, ['receiver_idcard' => $idcardPlain]);
        $payloadReal = self::buildPushPayload($realOrder, $product, $apiOrderId, $photoBaseUrl, false);

        try {
            $result = $channel->submitOrder($payloadReal);
        } catch (ChannelHttpException $e) {
            $result = ['ok' => false, 'upstream_order_no' => null, 'error' => $e->getMessage(), 'raw' => null];
        }

        $now = date('Y-m-d H:i:s');
        Db::name('order_pushes')->where('id', $pushId)->update([
            'response'  => json_encode($result['raw'], JSON_UNESCAPED_UNICODE),
            'status'    => $result['ok'] ? 1 : 2,
            'error_msg' => $result['error'],
            'pushed_at' => $now,
        ]);

        if ($result['ok']) {
            Db::name('orders')->where('id', $orderId)->update([
                'status'           => 2,
                'push_status'      => 1,
                'push_count'       => $pushNo,
                'channel_order_no' => $result['upstream_order_no'] ?: ($order['channel_order_no'] ?? null),
                'reject_reason'    => null,
                'submitted_at'     => $now,
                'updated_at'       => $now,
            ]);
            self::addEvent($orderId, 'push', "推送上游成功（第{$pushNo}次，上游单号 {$result['upstream_order_no']}）", null, $operator);
            // 渠道恢复：清零连续失败计数（不发通知，恢复是预期结果）
            self::healthSuccess((int) ($order['channel_id'] ?? 0));
            return ['ok' => true, 'msg' => '推送成功，上游单号 ' . $result['upstream_order_no']];
        }

        Db::name('orders')->where('id', $orderId)->update([
            'push_status' => 2,
            'push_count'  => $pushNo,
            'status'      => 5, // 推送失败进异常，可修复后重推
            'reject_reason' => mb_substr((string) $result['error'], 0, 255),
            'updated_at'  => $now,
        ]);
        self::addEvent($orderId, 'push', "推送上游失败（第{$pushNo}次）：" . $result['error'], null, $operator);
        // 渠道健康：连续基础设施故障达阈值时告警（业务失败不告警）
        self::healthFailure((int) ($order['channel_id'] ?? 0), (string) $result['error'], $result['http_code'] ?? null);
        return ['ok' => false, 'msg' => '推送失败: ' . $result['error']];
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
    private static function buildPushPayload(array $order, ?array $product, string $apiOrderId, string $photoBaseUrl, bool $masked): array
    {
        $idcard = $masked
            ? mask_idcard(Crypto::decryptIdcard((string) $order['receiver_idcard_cipher']))
            : Crypto::decryptIdcard((string) $order['receiver_idcard_cipher']);

        $photos = self::decode($order['photos'] ?? null) ?? [];
        $photoUrls = self::preparePhotos($photos, $photoBaseUrl, $masked);

        return [
            'api_order_id'     => $apiOrderId,
            'product_code'     => (string) ($product['channel_product_code'] ?? ''),
            'receiver_name'    => $order['receiver_name'],
            'receiver_phone'   => $order['receiver_phone'],
            'receiver_idcard'  => $idcard,
            'receiver_province' => $order['receiver_province'],
            'receiver_city'    => $order['receiver_city'],
            'receiver_district' => $order['receiver_district'],
            'receiver_address' => $order['receiver_address'],
            'select_number'    => $order['select_number'],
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
                default     => self::toAbsoluteUrl($asset->url(), $photoBaseUrl),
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
     * @param string $source callback | reconcile
     */
    public static function applyUpstreamState(array $normalized, string $source): bool
    {
        $apiOrderId = (string) $normalized['api_order_id'];
        $push = Db::name('order_pushes')->where('api_order_id', $apiOrderId)->find();
        if (!$push) {
            return false;
        }
        $order = Db::name('orders')->where('id', (int) $push['order_id'])->find();
        if (!$order) {
            return false;
        }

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

        // 幂等：内容无变化直接跳过
        if ((int) $order['status'] === (int) ($normalized['status'] ?? $order['status'])
            && (string) $order['express_no'] === (string) ($normalized['express_no'] ?? '')
            && (int) ($order['number_status'] ?? 0) === (int) ($normalized['number_status'] ?? 0)
            && (int) ($order['financial_status'] ?? 0) === (int) ($normalized['financial_status'] ?? 0)
            && (string) $order['iccid'] === (string) ($normalized['iccid'] ?? '')
        ) {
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

        // 保存上游原始状态文字：用于「待传照片」这类上游特有能力的前端提示
        // （本地主状态只有 1-5，表达不了「待传照片」）
        if (!empty($normalized['upstream_order_status'])) {
            $update['upstream_status_text'] = mb_substr((string) $normalized['upstream_order_status'], 0, 32);
        }

        // ---- 单向守卫：回调重放/乱序不允许状态回退 ----
        // 主状态只进不退；5 异常 仅可来自 1/2/3；6 取消 仅人工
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
        if (!empty($normalized['remark']) && (int) ($update['status'] ?? 0) === 5) {
            $update['reject_reason'] = mb_substr((string) $normalized['remark'], 0, 255);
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
        $willShip = (isset($update['ship_status']) && (int) $update['ship_status'] >= 2)
            || (isset($update['status']) && (int) $update['status'] >= 3);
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
        $title = ($source === 'reconcile' ? '对账修正' : '上游回调') . '：' . (implode('；', array_filter($parts)) ?: '数据同步');
        self::addEvent((int) $order['id'], $source, $title, ['normalized' => $normalized], 'system');

        // 发货 / 激活不在 addEvent 的 type 里，需要按字段单独判断
        self::notifyShipAndActive($order, $update);

        // 状态变为失败/异常 → 订单异常通知（callback/reconcile 走这里，addEvent 不映射）
        $problemEvent = \app\service\notify\EventMap::byStatus((int) ($update['status'] ?? 0));
        if ($problemEvent !== null) {
            try {
                $fresh = Db::name('orders')->where('id', (int) $order['id'])->find();
                if ($fresh) {
                    \app\service\notify\NotifyService::orderEvent($fresh, $problemEvent, [
                        'problem' => $source === 'reconcile' ? '对账发现订单异常' : '上游回调返回异常/失败状态'
                            . ($fresh['reject_reason'] ? '：' . $fresh['reject_reason'] : ''),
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
            // 首次发货
            $willShip = (isset($update['ship_status']) && (int) $update['ship_status'] >= 2)
                || (isset($update['status']) && (int) $update['status'] >= 3);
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
     * 行政区划编码规整
     *
     * C 端传的是 china-division 的 code（省2位/市4位/区6位）。
     * 只保留数字并按期望长度截断；不合规一律存空串 ——
     * 存量前端版本可能不传这个字段，不能因此阻塞下单。
     */
    private static function regionCode(mixed $raw, int $len): string
    {
        $code = preg_replace('/\D/', '', (string) $raw);
        if ($code === '') {
            return '';
        }
        // 编码必须比期望长度长或等长，且首位非零（GB/T 2260 无前导零）
        if (strlen($code) < $len || $code[0] === '0') {
            return '';
        }
        return substr($code, 0, $len);
    }

    /**
     * 按 key 从当前存储驱动读回文件内容
     *
     * 用于「临时照片在云端」的情形：本地 photos_tmp 里没有文件，
     * 但对象存储里有，必须通过驱动读回来才能转正。
     */
    private static function readStorage(string $key): string
    {
        $bin = StorageManager::get($key);
        return $bin === null ? '' : $bin;
    }

    /**
     * 可发地区校验
     *
     * service_regions 三种格式都要支持（老数据不迁移，读取时自动识别）：
     *   当前：{ "四川省": ["5101","5103"] }              城市编码（省名做 key 便于阅读）
     *   过渡：{ "四川省": [{"code":"5101","name":"成都市"}] }
     *   最老：{ "四川省": ["成都市"] }                   纯名称
     *   空数组 { "四川省": [] } = 全省可发；NULL / {} = 全国可发
     *
     * 统一换算成「市编码」后比对：用户提交的是名称，先经 Region 换成 5101。
     */
    private static function checkRegion(array $product, string $province, string $city): void
    {
        $regions = self::decode($product['service_regions'] ?? null);
        if (empty($regions)) {
            return; // 全国可发
        }
        $allowed = $regions[$province] ?? null;
        if ($allowed === null) {
            throw new RuntimeException('该地区暂不可办理');
        }
        // 空数组 = 整省可发
        if ($allowed === []) {
            return;
        }

        // 用户提交的市 → 编码
        $cityCode = \app\service\Region::cityCode($province, $city);

        $hit = false;
        foreach ((array) $allowed as $item) {
            if (is_array($item)) {
                // 过渡格式：{code, name}
                $code = (string) ($item['code'] ?? '');
                $name = (string) ($item['name'] ?? '');
                if (($cityCode !== '' && $code === $cityCode) || ($name !== '' && $name === $city)) {
                    $hit = true;
                    break;
                }
                continue;
            }
            $v = (string) $item;
            // 当前格式（4 位编码）
            if (preg_match('/^\d{4}$/', $v)) {
                if ($cityCode !== '' && $v === $cityCode) {
                    $hit = true;
                    break;
                }
                continue;
            }
            // 最老格式（纯名称）
            if ($v === $city) {
                $hit = true;
                break;
            }
        }

        if (!$hit) {
            throw new RuntimeException('该地区暂不可办理');
        }
    }

    /** 年龄校验：身份证出生日期 vs 产品 age_min/age_max */
    private static function checkAge(array $product, string $idcard): void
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
     * 临时照片转正：photos_tmp/{token} → photos/{token}，并按产品开关校验必传
     *
     * 两种材料**完全独立**，互不依赖（这是易混淆点，务必理解正确）：
     *
     *   need_idcard_photos=1  需要三照  → idcard_front / idcard_back / idcard_hand
     *   need_photo4=1         需要自定义照片 → photo4（字段名沿用历史命名，语义是「自定义照片」）
     *
     * 四种组合都合法：
     *   ③ 只开三照           → 上传人像面/国徽面/手持
     *   ① 只开自定义照片     → 只上传自定义那一张（用户下单只需传这一张）
     *   ④ 两者都开           → 三照 + 自定义照片（业务上叫「四照」，但仍是两个独立开关）
     *   ⓪ 都不开             → 无需上传
     *
     * 注意：产品历史命名里叫「第四照」，实际与三照无耦合关系。
     *
     * @return array 键 → {file, token, size}
     */
    private static function materializePhotos(array $product, array $photoTokens): array
    {
        $required = [];
        if ((int) $product['need_idcard_photos'] === 1) {
            $required = ['idcard_front', 'idcard_back', 'idcard_hand'];
        }
        // 自定义照片独立判断：即使没开三照，也要校验这一张
        if ((int) $product['need_photo4'] === 1) {
            $required[] = 'photo4';
        }

        /**
         * 临时照片的位置取决于**上传时**的存储驱动：
         *   本地驱动 → public/storage/photos_tmp/{token}.{ext}
         *   云端驱动 → 对象存储里的 photos_tmp/{token}.{ext}（本地压根没有这个文件）
         *
         * 旧实现只在本地 glob，一旦运营切了云端存储，下单会 100% 报
         * 「照片已过期或不存在」。现在两条路都走：
         *   1. 本地文件存在就直接读（快，且兼容历史数据）
         *   2. 否则用当前驱动把 photos_tmp/{token}.{ext} 读回来
         *      （PhotoAsset 已有「本地优先 → HTTP 下载」的能力，直接复用）
         */
        $tmpDir = public_path() . 'storage/photos_tmp';

        $result = [];
        foreach ($photoTokens as $key => $token) {
            $token = strtolower(trim((string) $token));
            // 只接受 32 位十六进制 token，防目录穿越
            if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
                continue;
            }
            if (!in_array($key, array_merge($required, ['idcard_front', 'idcard_back', 'idcard_hand', 'photo4']), true)) {
                continue; // 产品未开启的材料忽略
            }
            $matches = glob($tmpDir . '/' . $token . '.*');
            $tmpFile = $matches[0] ?? '';
            $ext     = $tmpFile !== '' ? strtolower(pathinfo($tmpFile, PATHINFO_EXTENSION)) : '';
            $binary  = '';

            if ($tmpFile !== '') {
                // 情况 1：本地有临时文件（本地驱动，或切换驱动前上传的）
                $binary = (string) file_get_contents($tmpFile);
            } else {
                // 情况 2：临时文件在云端 —— 按当前驱动逐个扩展名尝试读取
                foreach (['jpg', 'jpeg', 'png', 'webp', 'gif'] as $tryExt) {
                    try {
                        $binary = self::readStorage("photos_tmp/{$token}.{$tryExt}");
                        if ($binary !== '') { $ext = $tryExt; break; }
                    } catch (\Throwable) {
                        // 该扩展名不存在，继续试下一个
                    }
                }
            }

            if ($binary === '') {
                throw new RuntimeException('照片已过期或不存在，请重新上传');
            }

            $mime = match ($ext) {
                'png'  => 'image/png',
                'webp' => 'image/webp',
                'gif'  => 'image/gif',
                default => 'image/jpeg',
            };

            // 正式照片落到当前配置的驱动（本地或云端）
            $url = StorageManager::put("photos/{$token}.{$ext}", $binary, $mime);

            // 转正成功后删临时文件（本地文件直接删；云端由存储层生命周期清理）
            if ($tmpFile !== '') {
                @unlink($tmpFile);
            }

            $result[$key] = [
                'file'  => $url,
                'token' => $token,
                'size'  => strlen($binary),
            ];
        }

        foreach ($required as $key) {
            if (!isset($result[$key])) {
                throw new RuntimeException('请上传' . (self::PHOTO_LABELS[$key] ?? $key));
            }
        }
        return $result;
    }

    /**
     * 生成订单号：YYMMDD + 当日序号（3 位起，超 999 自动扩展为 4 位）
     * 示例：261121001、261121002 … 261121999 → 2611211000
     * 唯一性：order_no 唯一索引 + 冲突重试
     */
    /**
     * 解析推广来源（两个独立维度）
     *
     *   ?u=s1       → 推广用户（admins.shop_code），谁推的
     *   ?c=xhs001   → 销售渠道（sales_channels.code），用什么渠道推的
     *
     * 两者可任意组合，互不依赖：
     *   ?u=s1&c=xhs001  用户 A 通过小红书渠道推广
     *   ?u=s1           用户 A 分享默认店铺链接
     *   ?c=xhs001       公共投放，无归属人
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

    private static function genOrderNo(): string
    {
        $prefix = date('ymd'); // 261121
        $todayStart = date('Y-m-d 00:00:00');

        // 取当日最大序号（按 order_no 长度降序，兼容 3/4 位混用）
        $maxNo = Db::name('orders')
            ->where('order_no', 'like', $prefix . '%')
            ->where('created_at', '>=', $todayStart)
            ->order('order_no', 'desc')
            ->value('order_no');

        $seq = 1;
        if ($maxNo) {
            $seq = (int) substr((string) $maxNo, strlen($prefix)) + 1;
        }

        for ($retry = 0; $retry < 10; $retry++) {
            $no = $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
            if (!Db::name('orders')->where('order_no', $no)->count()) {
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
