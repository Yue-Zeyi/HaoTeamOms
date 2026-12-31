<?php
declare(strict_types=1);

namespace app\service\channel\haoka172;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;
use app\service\http\HttpFactory;
use GuzzleHttp\Exception\GuzzleException;
use think\facade\Cache;

/**
 * 172 号卡（lot-ml.com）适配器
 * 文档：https://www.yuque.com/172hk/mlhk（密码保护）
 *
 * 凭证：user_id（代理登录账号）+ secret（密钥）+ base_url
 * 请求：POST form-data，公共参数 user_id / Timestamp / user_sign
 * 签名：md5(固定字段顺序拼 "K=V&K=V" + secret) 32 位小写
 *   - 只加密指定字段，且按文档给定顺序；NumberId/NumberPoolId/SkuID 等不参与签名
 *   例（下单）：Address&Area&City&DownOrderID&IDCard&Name&Phone&ProductID&Province&ThirdPhone&Timestamp&user_id
 * 时间戳：10 位，与服务器时差 ≤ 5 分钟
 * 响应：code=0 成功，message 为订单号/错误信息
 * 回调：POST raw/json，Header `sign` = AES 加密的 172 订单号（向量 MengLong172HaoKa）
 *
 * 限频：商品列表 10 次/分钟；查单 200 次/分钟且建议每单每天 ≤10 次
 */
class Haoka172Channel extends AbstractChannel
{
    public static function capabilities(): array
    {
        $caps = parent::capabilities();
        return array_replace($caps, [
            self::CAP_CATALOG             => true,
            self::CAP_PRODUCT_SYNC        => true,
            self::CAP_NUMBERS             => true,
            self::CAP_NUMBERS_META        => true,
            self::CAP_SUBMIT              => true,
            self::CAP_SUBMIT_NUMBER_META  => true,
            self::CAP_CALLBACK_ORDER      => true,
            self::CAP_QUERY               => true,
            self::CAP_PHOTOS_RESEND       => true,
            self::CAP_PHOTOS_INLINE       => true,
            'query_batch'  => 1,
            'callback_ack' => 'JSON',
            'photos_mode'  => 'base64',
        ]);
    }

    private const API_ORDER      = '/api/order/ApiToOrder';
    private const API_QUERY      = '/api/order/GetOrderInfo';
    private const API_PRODUCTS   = '/api/order/GetProductsV2';
    private const API_PICK_NUM   = '/api/order/PickNumber';
    private const API_UP_PIC     = '/api/order/UpPicFile';

    /** 回调 sign 的 AES 向量 */
    private const AES_IV = 'MengLong172HaoKa';

    /**
     * 上游订单状态（中文）→ 本地主状态 + 并行状态
     * 已发货/已完成 → 已提交 + ship=2；审核不通过/已撤单/已取消 → 订单失败
     */
    public const STATUS_MAP = [
        '正在进单'    => ['local' => 2, 'label' => '正在进单',   'ship' => null],
        '已提运营商'  => ['local' => 2, 'label' => '已提运营商', 'ship' => null],
        '已发货'      => ['local' => 2, 'label' => '已发货',     'ship' => 2],
        '已完成'      => ['local' => 2, 'label' => '已完成',     'ship' => 3],
        '已撤单'      => ['local' => 4, 'label' => '已撤单',     'ship' => null],
        '审核不通过'  => ['local' => 4, 'label' => '审核不通过', 'ship' => null],
        '已取消'      => ['local' => 4, 'label' => '已取消',     'ship' => null],
        '已结算'      => ['local' => 2, 'label' => '已结算',     'ship' => 3],
        '无法结算'    => ['local' => 2, 'label' => '无法结算',   'ship' => 3],
        '信息未补全'  => ['local' => 2, 'label' => '信息未补全', 'ship' => null],
        '已提交待审核' => ['local' => 2, 'label' => '已提交待审核', 'ship' => null],
        // 部分场景 orderStatus 直接返回激活态
        '已激活'      => ['local' => 2, 'label' => '已激活',     'ship' => 2],
        '待激活'      => ['local' => 2, 'label' => '待激活',     'ship' => 2],
    ];

    /** 运营商文本 → 本地枚举 */
    private const OPERATOR_MAP = [
        '移动' => 'mobile', '联通' => 'unicom', '电信' => 'telecom', '广电' => 'broadcast',
    ];

    // ------------------------------------------------------------------
    // 凭证
    // ------------------------------------------------------------------

    public static function credentialsSchema(): array
    {
        return [
            [
                'key' => 'user_id', 'label' => '代理账号 user_id', 'type' => 'text',
                'required' => true, 'secret' => false,
                'hint' => '172 号卡后台登录账号',
            ],
            [
                'key' => 'secret', 'label' => '密钥 secret', 'type' => 'password',
                'required' => true, 'secret' => true,
                'hint' => '向平台管理员索取，用于生成签名与解密回调',
            ],
            [
                'key' => 'base_url', 'label' => '接口地址', 'type' => 'url',
                'required' => false, 'secret' => false,
                'default' => 'https://haokaopenapi.lot-ml.com',
            ],
        ];
    }

    public static function adapterName(): string
    {
        return '172 号卡';
    }

    public static function adapterDescription(): string
    {
        return '凭证为 user_id + secret（MD5 签名，回调 sign 用 AES 解密校验）';
    }

    // ------------------------------------------------------------------
    // 签名与请求
    // ------------------------------------------------------------------

    /**
     * 按固定字段顺序生成签名
     *
     * @param array $ordered 有序字段 => 值（顺序即为拼接顺序）
     * @param bool  $naturalSort 是否再按 key 自然排序（商品/查单类接口是自然排序）
     */
    private function sign(array $ordered, bool $naturalSort = false): string
    {
        if ($naturalSort) {
            ksort($ordered, SORT_STRING | SORT_FLAG_CASE);
        }
        $pairs = [];
        foreach ($ordered as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }
        return md5(implode('&', $pairs) . (string) $this->cred('secret'));
    }

    /** 统一 POST（form-data），返回 JSON */
    private function apiPost(string $path, array $body): array
    {
        $url = $this->baseUrl() . $path;

        $t0 = microtime(true);
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout'     => 25,
                'form_params' => $body,
            ]);
        } catch (GuzzleException $e) {
            $costMs = (int) round((microtime(true) - $t0) * 1000);
            $this->logOutbound($path, $body, ['http_code' => -1, 'body' => $e->getMessage(), 'cost_ms' => $costMs]);
            throw new ChannelHttpException('请求失败: ' . $e->getMessage());
        }

        $costMs   = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = $resp->getStatusCode();
        $raw      = (string) $resp->getBody();
        $this->logOutbound($path, $body, ['http_code' => $httpCode, 'body' => $raw, 'cost_ms' => $costMs]);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new ChannelHttpException('响应非 JSON: ' . mb_substr($raw, 0, 200));
        }
        return $decoded;
    }

    /** 公共参数 */
    private function baseParams(): array
    {
        return [
            'user_id'   => (string) $this->cred('user_id'),
            'Timestamp' => (string) time(),
        ];
    }

    // ------------------------------------------------------------------
    // 商品
    // ------------------------------------------------------------------

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        // 上游要求 ≤10 次/分钟
        $this->throttle('haoka172_products', 10, 60);

        $params = $this->baseParams();
        $params['ProductID'] = (string) ($filters['productNumber'] ?? '');
        $params['user_sign'] = $this->sign([
            'ProductID' => $params['ProductID'],
            'Timestamp' => $params['Timestamp'],
            'user_id'   => $params['user_id'],
        ], true);

        $res = $this->apiPost(self::API_PRODUCTS, $params);
        if ((int) ($res['code'] ?? -1) !== 0) {
            throw new ChannelHttpException('查询商品失败: ' . (string) ($res['message'] ?? '未知'));
        }
        $list = $res['data'] ?? [];
        if (!is_array($list)) {
            $list = [];
        }
        // 上游列表可能带下架商品；flag=1 视为在售
        if (!empty($filters['isOnSale'])) {
            $list = array_values(array_filter($list, function ($row) {
                if (!is_array($row) || !array_key_exists('flag', $row)) {
                    return true;
                }
                return (int) $row['flag'] === 1;
            }));
        }
        // 导入弹窗的关键词/运营商筛选
        $list = self::filterProductRows($list, $filters, fn ($r) => $this->normalizeProduct($r));
        // 上游返回全量，本地切片保持统一分页契约
        $total = count($list);
        $offset = max(0, ($page - 1) * $pageSize);
        return ['list' => array_slice($list, $offset, $pageSize), 'total' => $total];
    }

    public function normalizeProduct(array $raw): array
    {
        // 172 商品字段是 lowerCamel：productID/productName/taocan/price/backMoneyType/age1/age2/priceTime/rule/numberSel
        $name    = (string) ($raw['productName'] ?? $raw['ProductName'] ?? '');
        $taocan  = (string) ($raw['taocan'] ?? $raw['Taocan'] ?? '');
        $desc    = trim($name . ' ' . $taocan);
        $back    = (string) ($raw['backMoneyType'] ?? $raw['BackMoneyType'] ?? '');
        $price   = $raw['price'] ?? $raw['Price'] ?? null;
        $priceT  = (string) ($raw['priceTime'] ?? $raw['PriceTime'] ?? '');
        $sel     = (int) ($raw['numberSel'] ?? $raw['NumberSel'] ?? 0);

        $isBroadband = preg_match('/宽带|单宽|光纤/u', $desc) === 1;

        // 月租：年付宽带不把「600元/年」当成年月租
        $monthly = null;
        if (!$isBroadband && preg_match('/(\d+(?:\.\d+)?)\s*元/u', $desc, $m)) {
            $monthly = $m[1];
        }

        // 通用流量：宽带取速率（200M），号卡取 N G
        $general = null;
        if ($isBroadband) {
            if (preg_match('/(\d+)\s*M(?![a-zA-Z]*B)/iu', $desc, $m)) {
                $general = $m[1] . 'M';
            }
        } elseif (preg_match('/(\d+)\s*G/u', $desc, $m)) {
            $general = $m[1] . 'G';
        }

        $voice = preg_match('/(\d+)\s*分钟/u', $desc, $m) ? $m[1] . '分钟' : null;

        return [
            'channel_product_code' => (string) ($raw['productID'] ?? $raw['ProductID'] ?? ''),
            'is_sku'               => !empty($raw['skus']) || !empty($raw['Skus']),
            'product_type'         => $isBroadband ? 'broadband' : 'sim',
            'title'                => $name,
            'subtitle'             => mb_substr($taocan, 0, 200),
            'location_desc'        => (string) ($raw['area'] ?? '') ?: null,
            'operator'             => self::OPERATOR_MAP[(string) ($raw['operator'] ?? '')] ?? null,
            'cover_img'            => (string) ($raw['mainPic'] ?? $raw['MainPic'] ?? ''),
            'detail_img'           => (string) ($raw['littlepicture'] ?? '') ?: null,
            'monthly_fee'          => $monthly,
            'data_general'         => $general,
            'data_directional'     => null,
            'voice_minutes'        => $voice,
            'contract_period'      => $priceT ?: null,
            'rebate_type'          => str_contains($back, '秒') ? 2 : (str_contains($back, '次月') || str_contains($back, '月月') ? 1 : null),
            'upstream_commission'  => $price !== null && $price !== '' ? (float) $price : null,
            'settlement_note'      => mb_substr((string) ($raw['rule'] ?? $raw['Rule'] ?? ''), 0, 255) ?: null,
            'age_min'              => isset($raw['age1']) ? (int) $raw['age1'] : (isset($raw['Age1']) ? (int) $raw['Age1'] : null),
            'age_max'              => isset($raw['age2']) ? (int) $raw['age2'] : (isset($raw['Age2']) ? (int) $raw['Age2'] : null),
            'service_regions'      => $this->mapServiceRegions($raw),
            'need_select_number'   => $sel > 0 ? 1 : 0,
            'need_sms_code'        => 0,
            'need_idcard_photos'   => 0,
            'need_photo4'          => 0,
            'upstream_raw'         => $raw,
        ];
    }

    /** 多规格（办理区域） */
    public function getSkuList(string $productCode): array
    {
        try {
            $res = $this->queryProducts(1, 1, ['productNumber' => $productCode]);
        } catch (ChannelHttpException) {
            return [];
        }
        $item = $res['list'][0] ?? null;
        if ($item === null) {
            return [];
        }
        $skus = $item['skus'] ?? $item['Skus'] ?? [];
        if (!is_array($skus)) {
            return [];
        }
        $out = [];
        foreach ($skus as $s) {
            $out[] = [
                'id'         => (int) ($s['SkuID'] ?? 0),
                'name'       => (string) ($s['SkuName'] ?? ''),
                'desc'       => (string) ($s['Desc'] ?? ''),
                'commission' => (float) ($s['Price'] ?? 0),
                'is_default' => false,
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // 选号
    // ------------------------------------------------------------------

    /**
     * @return string[] 号码数组（numberId/numberPoolId 通过 selectNumbersDetail 取）
     */
    public function selectNumbers(string $productCode, string $province, string $city, int $page = 1, string $searchName = ''): array
    {
        $detail = $this->selectNumbersDetail($productCode, $province, $city, $searchName);
        return array_column($detail, 'number');
    }

    /**
     * 选号（含 numberId / numberPoolId，下单时必须一并上传）
     * @return array<int, array{number:string, numberId:string, numberPoolId:string, type:string}>
     */
    public function selectNumbersDetail(string $productCode, string $province, string $city, string $search = ''): array
    {
        $params = $this->baseParams();
        $params['prodID']       = $productCode;
        $params['province']     = $province;
        $params['city']         = $city;
        $params['searchValue']  = $search;
        // 注意：签名里固定带 searchCategory=3，但请求参数不传该字段
        $params['user_sign'] = $this->sign([
            'city'           => $city,
            'prodID'         => $productCode,
            'province'       => $province,
            'searchCategory' => '3',
            'searchValue'    => $search,
            'Timestamp'      => $params['Timestamp'],
            'user_id'        => $params['user_id'],
        ], true);

        $res = $this->apiPost(self::API_PICK_NUM, $params);
        if ((int) ($res['code'] ?? -1) !== 0) {
            return [];
        }
        $data = $res['data'] ?? [];
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $row) {
            if (!is_array($row) || empty($row['number'])) {
                continue;
            }
            $item = [
                'number'       => (string) $row['number'],
                'numberId'     => (string) ($row['numberId'] ?? ''),
                'numberPoolId' => (string) ($row['numberPoolId'] ?? ''),
                'type'         => (string) ($row['type'] ?? ''),
            ];
            $out[] = $item;
            // 提单必须带 numberId / numberPoolId；缓存 24h，支付后再推送也能取回
            Cache::store('file')->set(
                $this->numberMetaCacheKey($productCode, $item['number']),
                $item,
                86400
            );
        }
        return $out;
    }

    private function numberMetaCacheKey(string $productCode, string $number): string
    {
        $scope = $this->channelId > 0 ? (string) $this->channelId : md5((string) $this->cred('user_id'));
        return 'haoka172:num:' . $scope . ':' . md5($productCode . '|' . $number);
    }

    // ------------------------------------------------------------------
    // 提单
    // ------------------------------------------------------------------

    public function submitOrder(array $order): array
    {
        $params = $this->baseParams();
        $params['Name']        = (string) $order['receiver_name'];
        $params['Phone']       = (string) $order['receiver_phone'];
        $params['IDCard']      = (string) $order['receiver_idcard'];
        $params['Province']    = (string) $order['receiver_province'];
        $params['City']        = (string) $order['receiver_city'];
        $params['Area']        = (string) $order['receiver_district'];
        $params['Address']     = (string) $order['receiver_address'];
        $params['ProductID']   = (string) $order['product_code'];
        $params['DownOrderID'] = (string) $order['api_order_id'];
        // ThirdPhone 必须传，空也要传空字符串
        $params['ThirdPhone']  = (string) ($order['select_number'] ?? '');
        // 不参与签名的可选字段：优先取订单/快照，其次从选号缓存反查
        $meta = is_array($order['number_meta'] ?? null) ? $order['number_meta'] : [];
        $numberId = trim((string) ($order['number_id'] ?? $meta['numberId'] ?? $meta['number_id'] ?? ''));
        $numberPoolId = trim((string) ($order['number_pool_id'] ?? $meta['numberPoolId'] ?? $meta['number_pool_id'] ?? ''));
        $skuId = trim((string) ($order['sku_id'] ?? $meta['skuId'] ?? $meta['sku_id'] ?? ''));
        if (!empty($order['select_number']) && ($numberId === '' || $numberPoolId === '')) {
            $cached = Cache::store('file')->get(
                $this->numberMetaCacheKey((string) $order['product_code'], (string) $order['select_number'])
            );
            if (is_array($cached)) {
                if ($numberId === '') {
                    $numberId = trim((string) ($cached['numberId'] ?? ''));
                }
                if ($numberPoolId === '') {
                    $numberPoolId = trim((string) ($cached['numberPoolId'] ?? ''));
                }
            }
        }
        if ($numberId !== '') {
            $params['NumberId'] = $numberId;
        }
        if ($numberPoolId !== '') {
            $params['NumberPoolId'] = $numberPoolId;
        }
        if ($skuId !== '') {
            $params['SkuID'] = $skuId;
        }

        // 签名：固定字段顺序（自然排序后正好与文档一致）
        $params['user_sign'] = $this->sign([
            'Address'     => $params['Address'],
            'Area'        => $params['Area'],
            'City'        => $params['City'],
            'DownOrderID' => $params['DownOrderID'],
            'IDCard'      => $params['IDCard'],
            'Name'        => $params['Name'],
            'Phone'       => $params['Phone'],
            'ProductID'   => $params['ProductID'],
            'Province'    => $params['Province'],
            'ThirdPhone'  => $params['ThirdPhone'],
            'Timestamp'   => $params['Timestamp'],
            'user_id'     => $params['user_id'],
        ]);

        try {
            $res = $this->apiPost(self::API_ORDER, $params);
        } catch (ChannelHttpException $e) {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => $e->getMessage(), 'raw' => null];
        }

        if ((int) ($res['code'] ?? -1) !== 0) {
            return [
                'ok' => false, 'upstream_order_no' => null,
                'error' => (string) ($res['message'] ?? '下单失败'), 'raw' => $res,
            ];
        }
        $upstreamNo = (string) ($res['message'] ?? '');

        // 172 的「下单」与「传照片」是两个接口，但对本系统是一个动作：
        // 下单成功后立即把照片补传上去，用户不需要再单独操作。
        // 照片失败不回滚订单（订单已在上游创建），只把错误带回给业务层记事件。
        $photos = is_array($order['photos'] ?? null) ? $order['photos'] : [];
        $photoError = null;
        if ($photos !== []) {
            $upload = $this->uploadPhotosInternal($upstreamNo, $photos);
            if (!$upload['ok']) {
                $photoError = $upload['error'];
            }
        }

        return [
            'ok' => true,
            'upstream_order_no' => $upstreamNo,
            'error' => null,
            'raw' => $res,
            'photo_error' => $photoError,
        ];
    }

    // ------------------------------------------------------------------
    // 查单
    // ------------------------------------------------------------------

    public function queryOrders(array $apiOrderIds): array
    {
        $out = [];
        foreach ($apiOrderIds as $downId) {
            try {
                $normalized = $this->queryOne((string) $downId);
                if ($normalized !== null) {
                    $out[(string) $downId] = $normalized;
                }
            } catch (ChannelHttpException) {
                continue;
            }
        }
        return $out;
    }

    private function queryOne(string $downOrderId): ?array
    {
        $params = [
            'user_id'   => (string) $this->cred('user_id'),
            'Timestamp' => (string) time(),
            'DownOrderID' => $downOrderId,
        ];
        $params['user_sign'] = $this->sign([
            'DownOrderID' => $downOrderId,
            'Timestamp'   => $params['Timestamp'],
            'user_id'     => $params['user_id'],
        ], true);

        $res = $this->apiPost(self::API_QUERY, $params);
        if ((int) ($res['code'] ?? -1) !== 0) {
            return null;
        }
        $d = $res['data'] ?? null;
        if (!is_array($d)) {
            return null;
        }
        return $this->normalizeOrder($d, $downOrderId);
    }

    /** 上游订单结构 → 标准化（查单与回调共用） */
    private function normalizeOrder(array $d, string $downOrderId): array
    {
        $statusText = (string) ($d['orderStatus'] ?? $d['OrderStatus'] ?? '');
        $mapped = self::STATUS_MAP[$statusText] ?? ['local' => 2, 'label' => $statusText ?: '未知', 'ship' => null];

        $cardStatus = (string) ($d['cardStatus'] ?? $d['CardStatus'] ?? '');
        $firstCharge = (int) ($d['isFirstCharge'] ?? $d['IsFirstCharge'] ?? 0);

        // 首充已到 → 激活且充值；仅激活 → 已激活
        $numberStatus = null;
        if ($firstCharge === 1) {
            $numberStatus = 3;
        } elseif ($cardStatus === '已激活' || $statusText === '已激活') {
            $numberStatus = 2;
        }

        return [
            'api_order_id'          => $downOrderId,
            'channel_order_no'      => (string) ($d['orderNo'] ?? $d['OrderNo172'] ?? '') ?: null,
            'status'                => $mapped['local'],
            'upstream_order_status' => null,
            'upstream_status_name'  => $mapped['label'],
            'number_status'         => $numberStatus,
            'financial_status'      => null,
            'financial_reason'      => null,
            'express'               => (string) ($d['expressName'] ?? $d['ExpressName'] ?? '') ?: null,
            'express_no'            => (string) ($d['expressCode'] ?? $d['ExpressCode'] ?? '') ?: null,
            'select_number'         => (string) ($d['thirdPhone'] ?? $d['ThirdPhone'] ?? '') ?: null,
            'iccid'                 => (string) ($d['Iccid'] ?? '') ?: null,
            'activation_time'       => $this->parseTime($d['activationTime'] ?? $d['ActiveTime'] ?? null),
            'recharge_amount'       => isset($d['firstCharge']) && $d['firstCharge'] !== ''
                ? (float) $d['firstCharge']
                : (isset($d['FirstCharge']) && $d['FirstCharge'] !== '' ? (float) $d['FirstCharge'] : null),
            'reject_reason'         => (string) ($d['remark'] ?? $d['Remark'] ?? '') ?: null,
            'ship_status'           => $mapped['ship'],
        ];
    }

    // ------------------------------------------------------------------
    // 回调
    // ------------------------------------------------------------------

    /**
     * 订单回调：POST JSON {RequidId, Data}，Header sign = AES(172订单号)
     *
     * @param array $params 已合并 Header（_header_sign）
     */
    public function parseOrderCallback(array $params): ?array
    {
        $dataRaw = $params['Data'] ?? null;
        if ($dataRaw === null) {
            return null;
        }
        $data = is_string($dataRaw) ? (json_decode($dataRaw, true) ?: []) : (array) $dataRaw;
        if ($data === []) {
            return null;
        }
        // 合作方订单号
        $downId = (string) ($data['OrderNo'] ?? '');
        if ($downId === '') {
            return null;
        }

        // 验签：AES 解密 Header.sign 必须等于本单的 172 订单号
        $sign = (string) ($params['_header_sign'] ?? $params['sign'] ?? '');
        $platformNo = (string) ($data['OrderNo172'] ?? '');
        if ($sign === '' || $platformNo === '') {
            return null; // 缺签名或上游单号，直接拒绝
        }
        $decrypted = $this->aesDecrypt($sign);
        if ($decrypted === null || trim($decrypted) !== $platformNo) {
            return null; // 解密失败或与订单不匹配，视为伪造
        }

        return $this->normalizeOrder($data, $downId);
    }

    public function parseProductCallback(array $params): ?array
    {
        return null; // 172 无商品上下架回调
    }

    /**
     * disableArea（禁发区域）→ 本地 service_regions（可发区域）
     *
     * 上游给的是「禁发」名单：省名=全省禁发；省+市=该市禁发。
     * 转成可发区域时：
     *   - 未出现的省 → 全省可发（[]）
     *   - 只禁了部分市 → 存允许的市码
     *   - 省名/区县无法精确识别 → 保守处理为整省禁发
     */
    private function mapServiceRegions(array $raw): ?array
    {
        $text = trim((string) ($raw['disableArea'] ?? ''));
        if ($text === '') {
            return null; // 未配置 = 全国
        }
        $tokens = array_values(array_filter(array_map('trim', explode(',', $text)), fn($v) => $v !== ''));
        if ($tokens === []) {
            return null;
        }

        $provinceNames = []; // 简称 => [code, fullName, cities(name=>code)]
        foreach (\app\service\Region::provinces() as $pcode => $pname) {
            $pcode = (string) $pcode;
            $cities = [];
            foreach (\app\service\Region::cities($pcode) as $ccode) {
                $ccode = (string) $ccode;
                $cities[\app\service\Region::name($ccode)] = $ccode;
            }
            $provinceNames[\app\service\Region::shortName($pname)] = [
                'code' => $pcode,
                'name' => $pname,
                'cities' => $cities,
            ];
        }
        // 长简称优先匹配，避免「内蒙古」被「内蒙」之类误伤（当前没有，但保留）
        uksort($provinceNames, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        $disabledProvinces = [];
        $disabledCities = [];

        foreach ($tokens as $token) {
            $matched = false;
            foreach ($provinceNames as $short => $info) {
                if ($token !== $short && $token !== $info['name'] && !str_starts_with($token, $short)) {
                    continue;
                }
                $pcode = $info['code'];
                // 优先按全称截断（江西省萍乡市 → 萍乡市），否则按简称截断
                $rest = str_starts_with($token, $info['name'])
                    ? trim(mb_substr($token, mb_strlen($info['name'])))
                    : trim(mb_substr($token, mb_strlen($short)));
                if ($rest === '' || $token === $info['name']) {
                    $disabledProvinces[$pcode] = true; // 整省禁发
                } else {
                    // 市（全名或简称）
                    $ccode = $info['cities'][$rest] ?? '';
                    if ($ccode === '') {
                        $ccode = \app\service\Region::codeByShortName($rest, 2);
                        if ($ccode !== '' && \app\service\Region::parent($ccode) !== $pcode) {
                            $ccode = '';
                        }
                    }
                    if ($ccode !== '') {
                        $disabledCities[$ccode] = true;
                    } else {
                        // 区县无法精确落到市（如海南直辖县）→ 保守整省禁发
                        $disabledProvinces[$pcode] = true;
                    }
                }
                $matched = true;
                break;
            }
            // 无法识别的 token 不扩大禁发范围
            if (!$matched) {
                continue;
            }
        }

        $out = [];
        foreach ($provinceNames as $info) {
            $pcode = $info['code'];
            if (isset($disabledProvinces[$pcode])) {
                continue;
            }
            $cities = array_values($info['cities']);
            $disabled = array_values(array_filter($cities, fn($c) => isset($disabledCities[$c])));
            if ($disabled === []) {
                $out[(string) $pcode] = []; // 全省可发
            } else {
                $allowed = array_values(array_diff($cities, $disabled));
                if ($allowed !== []) {
                    $out[(string) $pcode] = $allowed;
                }
            }
        }
        return $out !== [] ? $out : null;
    }

    /**
     * 主动查询上游在售商品编码（172 无商品下架回调，靠定时任务同步）
     *
     * GetProductsV2 传空 ProductID 返回全量商品；返回的编码视为「在售」，
     * 本地有、这里没有的商品由 product:sync 置为下架。
     */
    public function productCodesOnSale(): array
    {
        $res = $this->queryProducts(1, 1000);
        $codes = [];
        foreach ($res['list'] as $row) {
            // flag=0 视为下架；没有 flag 字段时按在售处理
            if (array_key_exists('flag', $row) && (int) $row['flag'] !== 1) {
                continue;
            }
            $code = (string) ($row['productID'] ?? '');
            if ($code !== '') {
                $codes[] = $code;
            }
        }
        return array_values(array_unique($codes));
    }

    /**
     * 172 的照片字段要 base64（含 data:image 前缀），不是 URL
     * 框架会按此把 photos 数组里的值预先转成 base64 字符串
     */
    public function photoMode(): string
    {
        return 'base64';
    }

    /** 重传证件照（base64 jpg） */
    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        return $this->uploadPhotosInternal($orderNumber, $photos)['ok'];
    }

    /**
     * 调用 UpPicFile 上传照片（下单后自动传 / 后台重传共用）
     *
     * 框架已按 photoMode()='base64' 把照片转成 data:image 前缀的字符串。
     *
     * @return array{ok:bool,error:?string,skipped?:bool}
     */
    private function uploadPhotosInternal(string $orderNumber, array $photos): array
    {
        $head  = (string) ($photos['idcard_front'] ?? '');
        $back  = (string) ($photos['idcard_back'] ?? '');
        $front = (string) ($photos['idcard_hand'] ?? '');

        if ($head === '' && $back === '' && $front === '' && empty($photos['photo4'])) {
            return ['ok' => true, 'error' => null, 'skipped' => true];
        }
        if ($orderNumber === '') {
            return ['ok' => false, 'error' => '上游未返回订单号，照片未上传'];
        }
        if ($head === '' || $back === '' || $front === '') {
            return ['ok' => false, 'error' => '三照不完整（人像/国徽/手持），照片未上传'];
        }

        $params = [
            'user_id'     => (string) $this->cred('user_id'),
            'Timestamp'   => (string) time(),
            'DownOrderNo' => $orderNumber,
            'HeadImage'   => $head,
            'BackImage'   => $back,
            'FrontImage'  => $front,
        ];
        if (!empty($photos['photo4'])) {
            $params['YztImage'] = (string) $photos['photo4'];
        }
        $params['user_sign'] = $this->sign([
            'BackImage'   => $params['BackImage'],
            'DownOrderNo' => $params['DownOrderNo'],
            'FrontImage'  => $params['FrontImage'],
            'HeadImage'   => $params['HeadImage'],
            'Timestamp'   => $params['Timestamp'],
            'user_id'     => $params['user_id'],
        ], true);

        try {
            $res = $this->apiPost(self::API_UP_PIC, $params);
            if ((int) ($res['code'] ?? -1) !== 0) {
                return ['ok' => false, 'error' => (string) ($res['message'] ?? '照片上传失败')];
            }
            return ['ok' => true, 'error' => null];
        } catch (ChannelHttpException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public function verifyApiKey(string $apiKey): bool
    {
        return false;
    }

    // ------------------------------------------------------------------
    // 工具
    // ------------------------------------------------------------------

    /** AES 解密回调 sign（CBC + IV=MengLong172HaoKa，key 取 secret 前 16/24/32 字节） */
    private function aesDecrypt(string $cipherText): ?string
    {
        $secret = (string) $this->cred('secret');
        if ($secret === '' || $cipherText === '') {
            return null;
        }
        // 平台用 secret 作为 AES key（长度按 16/24/32 截取）
        $key = substr($secret, 0, 32);
        if (!in_array(strlen($key), [16, 24, 32], true)) {
            $key = str_pad($key, 32, '0');
        }

        $raw = base64_decode($cipherText, true);
        if ($raw === false) {
            return null;
        }
        $plain = openssl_decrypt($raw, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, self::AES_IV);
        if ($plain === false) {
            return null;
        }
        return $plain;
    }

    private function parseTime(mixed $v): ?string
    {
        if (empty($v)) {
            return null;
        }
        $ts = is_numeric($v) ? (int) $v : strtotime((string) $v);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }
}
