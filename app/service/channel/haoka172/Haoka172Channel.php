<?php
declare(strict_types=1);

namespace app\service\channel\haoka172;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;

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
    private const API_ORDER      = '/api/order/ApiToOrder';
    private const API_QUERY      = '/api/order/GetOrderInfo';
    private const API_PRODUCTS   = '/api/order/GetProductsV2';
    private const API_PICK_NUM   = '/api/order/PickNumber';
    private const API_UP_PIC     = '/api/order/UpPicFile';
    private const API_BLACK_AGENT = '/api/black/BlackCheckAgent';
    private const API_BLACK_CUS   = '/api/black/BlackCheckCus';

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
        $ch = curl_init($url);
        if ($ch === false) {
            throw new ChannelHttpException('curl init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($body),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_CONNECTTIMEOUT => 6,
        ]);
        $caInfo = (string) \think\facade\Env::get('http.cainfo', '');
        if ($caInfo !== '' && is_file($caInfo)) {
            curl_setopt($ch, CURLOPT_CAINFO, $caInfo);
        }

        $t0 = microtime(true);
        $raw = curl_exec($ch);
        $costMs = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            $this->logOutbound($path, $body, ['http_code' => -1, 'body' => $err, 'cost_ms' => $costMs]);
            throw new ChannelHttpException('请求失败: ' . $err);
        }
        curl_close($ch);
        $this->logOutbound($path, $body, ['http_code' => $httpCode, 'body' => (string) $raw, 'cost_ms' => $costMs]);

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new ChannelHttpException('响应非 JSON: ' . mb_substr((string) $raw, 0, 200));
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
        return ['list' => $list, 'total' => count($list)];
    }

    public function normalizeProduct(array $raw): array
    {
        $operator = (string) ($raw['operator'] ?? '');
        $sel      = (int) ($raw['numberSel'] ?? 0);
        $back     = (string) ($raw['BackMoneyType'] ?? '');
        $price    = $raw['Price'] ?? null;

        // 详情图是逗号分隔的字符串
        $little = (string) ($raw['littlepicture'] ?? '');
        $images = $little === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $little))));

        return [
            'channel_product_code' => (string) ($raw['productID'] ?? ''),
            'product_type'         => 'sim',
            'title'                => (string) ($raw['productName'] ?? ''),
            'subtitle'             => mb_substr((string) ($raw['Taocan'] ?? ''), 0, 200),
            // 归属地（不是运营商）放 location_desc
            'location_desc'        => (string) ($raw['area'] ?? ''),
            'operator'             => self::OPERATOR_MAP[$operator] ?? null,
            'cover_img'            => (string) ($raw['mainPic'] ?? ''),
            'detail_images'        => $images,
            'monthly_fee'          => null,
            'data_general'         => null,
            'data_directional'     => null,
            'voice_minutes'        => null,
            'contract_period'      => (string) ($raw['PriceTime'] ?? ''),
            'rebate_type'          => str_contains($back, '秒') ? 2 : (str_contains($back, '次月') ? 1 : null),
            'upstream_commission'  => $price !== null ? (float) $price : null,
            'settlement_note'      => mb_substr((string) ($raw['Rule'] ?? ''), 0, 255),
            'age_min'              => isset($raw['Age1']) ? (int) $raw['Age1'] : null,
            'age_max'              => isset($raw['Age2']) ? (int) $raw['Age2'] : null,
            'need_select_number'   => $sel > 0 ? 1 : 0,
            'need_sms_code'        => 0,
            'need_idcard_photos'   => 0,
            'need_photo4'          => 0,
            'upstream_status'      => !empty($raw['flag']) ? 1 : 2,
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
        $skus = $item['Skus'] ?? [];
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
            $out[] = [
                'number'       => (string) $row['number'],
                'numberId'     => (string) ($row['numberId'] ?? ''),
                'numberPoolId' => (string) ($row['numberPoolId'] ?? ''),
                'type'         => (string) ($row['type'] ?? ''),
            ];
        }
        return $out;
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
        // 不参与签名的可选字段
        if (!empty($order['number_id'])) {
            $params['NumberId'] = (string) $order['number_id'];
        }
        if (!empty($order['number_pool_id'])) {
            $params['NumberPoolId'] = (string) $order['number_pool_id'];
        }
        if (!empty($order['sku_id'])) {
            $params['SkuID'] = (string) $order['sku_id'];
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
        return [
            'ok' => true,
            'upstream_order_no' => (string) ($res['message'] ?? ''),
            'error' => null,
            'raw' => $res,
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
        } elseif ($cardStatus === '已激活') {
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

        // 验签：AES 解密 Header.sign 应等于本单的 172 订单号
        $sign = (string) ($params['_header_sign'] ?? $params['sign'] ?? '');
        $platformNo = (string) ($data['OrderNo172'] ?? '');
        if ($sign !== '' && $platformNo !== '') {
            $decrypted = $this->aesDecrypt($sign);
            if ($decrypted !== null && trim($decrypted) !== $platformNo) {
                return null; // 解出来不等，视为伪造
            }
        }

        return $this->normalizeOrder($data, $downId);
    }

    public function parseProductCallback(array $params): ?array
    {
        return null; // 172 无商品上下架回调
    }

    /** 重传证件照（base64 jpg） */
    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        // 需要本地照片文件转 base64；由调用方传 url 时无法直接取，这里只处理 base64 前缀
        $toB64 = function (string $v): string {
            if (str_starts_with($v, 'data:image')) {
                return $v;
            }
            return '';
        };
        $head  = $toB64((string) ($photos['idcard_front'] ?? ''));
        $back  = $toB64((string) ($photos['idcard_back'] ?? ''));
        $front = $toB64((string) ($photos['idcard_hand'] ?? ''));
        if ($head === '' || $back === '' || $front === '') {
            return false;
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
            $yzt = $toB64((string) $photos['photo4']);
            if ($yzt !== '') {
                $params['YztImage'] = $yzt;
            }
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
            return (int) ($res['code'] ?? -1) === 0;
        } catch (ChannelHttpException) {
            return false;
        }
    }

    public function verifyApiKey(string $apiKey): bool
    {
        return false;
    }

    // ------------------------------------------------------------------
    // 黑名单（额外能力，可被风险模块调用）
    // ------------------------------------------------------------------

    /**
     * 查询黑名单
     * @param string $number 手机号或身份证号
     * @param int    $type   1 手机号 / 2 身份证号
     * @param bool   $isAgent true=查代理黑名单，false=查用户黑名单
     * @return bool|null true 命中黑名单 / false 未命中 / null 查询失败
     */
    public function checkBlacklist(string $number, int $type, bool $isAgent = false): ?bool
    {
        $path = $isAgent ? self::API_BLACK_AGENT : self::API_BLACK_CUS;
        $payload = [
            'username' => (string) $this->cred('user_id'),
            'number'   => $number,
            'type'     => (string) $type,
        ];
        $payload['sign'] = $this->sign([
            'number'   => $number,
            'type'     => (string) $type,
            'username' => $payload['username'],
        ], true);

        try {
            $res = $this->apiPost($path, $payload);
        } catch (ChannelHttpException) {
            return null;
        }
        $code = (int) ($res['code'] ?? -1);
        if ($code === 0) {
            return true;
        }
        if ($code === 1) {
            return false;
        }
        return null;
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
