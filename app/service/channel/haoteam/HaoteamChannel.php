<?php
declare(strict_types=1);

namespace app\service\channel\haoteam;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;
use app\service\http\HttpFactory;
use app\service\OrderService;
use app\service\ProductType;
use GuzzleHttp\Exception\GuzzleException;
use think\facade\Db;

/**
 * 同系统（HaoTeam OMS）适配器
 *
 * 上游也是本系统站点，通过上游「开放 API」对接：
 *   凭证：base_url + AppKey + AppSecret
 *   请求签名：X-App-Key / X-Timestamp / X-Nonce / X-Signature（HMAC-SHA256）
 *   回调签名：X-OpenApi-Signature = HMAC-SHA256(AppSecret, timestamp + "\n" + rawBody)
 *
 * 注意：
 *   - 上游回调地址需在「上游系统 → 开放 API → 应用配置」里填写本渠道生成的
 *     订单回调地址 / 商品上下架回调地址（不支持随提单传 callback_url）
 *   - 补传照片按 api_order_id（我方系统订单号）定位；本地订单的 channel_order_no
 *     是上游订单号，适配器会按渠道账户反查本地系统订单号后再提交
 *   - 产品导入的 channel_product_code = 上游产品 ID；选号/提单都用它作为 product_id
 */
class HaoteamChannel extends AbstractChannel
{
    public static function capabilities(): array
    {
        $caps = parent::capabilities();
        return array_replace($caps, [
            self::CAP_CATALOG             => true,
            self::CAP_PRODUCT_SYNC        => true,
            self::CAP_NUMBERS             => true,
            self::CAP_SUBMIT              => true,
            self::CAP_CALLBACK_ORDER      => true,
            self::CAP_CALLBACK_PRODUCT    => true,
            self::CAP_QUERY               => true,
            self::CAP_PHOTOS_RESEND       => true,
            self::CAP_PHOTOS_INLINE       => true,
            'query_batch'       => 50,
            'callback_ack'      => 'OK',
            'callback_ping_ack' => '',
            'photos_mode'       => 'url',
        ]);
    }

    private const API_PRODUCTS     = '/openapi/v1/products';
    private const API_NUMBERS      = '/openapi/v1/products/numbers';
    private const API_ORDER_CREATE = '/openapi/v1/orders/create';
    private const API_ORDER_QUERY  = '/openapi/v1/orders/query';
    private const API_ORDER_PHOTOS = '/openapi/v1/orders/photos';

    // ------------------------------------------------------------------
    // 凭证
    // ------------------------------------------------------------------

    public static function credentialsSchema(): array
    {
        return [
            [
                'key' => 'base_url', 'label' => '上游系统地址', 'type' => 'url',
                'required' => true, 'secret' => false,
                'hint' => '上游 HaoTeam OMS 站点根地址，如 https://up.example.com（不要带 /admin、/manage 或末尾斜杠）',
            ],
            [
                'key' => 'app_key', 'label' => 'AppKey', 'type' => 'text',
                'required' => true, 'secret' => false,
                'hint' => '上游系统「开放 API」应用配置中的 AppKey（ak_ 开头）',
            ],
            [
                'key' => 'app_secret', 'label' => 'AppSecret', 'type' => 'password',
                'required' => true, 'secret' => true,
                'hint' => '同一应用的 AppSecret，用于请求签名与回调验签；编辑时留空表示不修改',
            ],
        ];
    }

    public static function adapterName(): string
    {
        return '同系统（HaoTeam OMS）';
    }

    public static function adapterDescription(): string
    {
        return '对接另一套 HaoTeam OMS 的开放 API（地址 + AppKey + AppSecret）；保存后把本账户订单/商品回调地址填到上游开放 API 应用配置';
    }

    // ------------------------------------------------------------------
    // 签名与请求
    // ------------------------------------------------------------------

    /**
     * 统一 POST：JSON body + HMAC 签名，返回上游 JSON 信封
     *
     * 签名串与上游 OpenApiAuth 完全一致：
     *   POST + "\n" + REQUEST_PATH + "\n" + TIMESTAMP + "\n" + NONCE + "\n" + sha256(rawBody)
     * 必须对「实际发送的原始 body」求哈希，所以这里手工 json_encode 并用 body 选项发送，
     * 不交给 Guzzle 再序列化（避免转义差异导致验签失败）。
     */
    private function apiPost(string $path, array $body = []): array
    {
        $base   = rtrim((string) $this->cred('base_url'), '/');
        $appKey = trim((string) $this->cred('app_key'));
        $secret = trim((string) $this->cred('app_secret'));
        if ($base === '') {
            throw new ChannelHttpException('同系统渠道未配置上游系统地址');
        }
        if (!preg_match('#^https?://#i', $base)) {
            throw new ChannelHttpException('上游系统地址需以 http:// 或 https:// 开头');
        }
        if ($appKey === '' || $secret === '') {
            throw new ChannelHttpException('同系统渠道未配置 AppKey / AppSecret');
        }

        $url     = $base . $path;
        $rawBody = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($rawBody === false) {
            throw new ChannelHttpException('请求参数编码失败');
        }
        $timestamp  = (string) time();
        $nonce      = bin2hex(random_bytes(16));
        $requestPath = (string) (parse_url($url, PHP_URL_PATH) ?: $path);
        $canonical  = "POST\n{$requestPath}\n{$timestamp}\n{$nonce}\n" . hash('sha256', $rawBody);
        $signature  = hash_hmac('sha256', $canonical, $secret);

        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Accept'       => 'application/json',
            'X-App-Key'    => $appKey,
            'X-Timestamp'  => $timestamp,
            'X-Nonce'      => $nonce,
            'X-Signature'  => $signature,
            'X-Request-Id' => bin2hex(random_bytes(8)),
        ];

        $t0 = microtime(true);
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout' => 30,
                'headers' => $headers,
                'body'    => $rawBody,
            ]);
        } catch (GuzzleException $e) {
            $costMs = (int) round((microtime(true) - $t0) * 1000);
            $this->logOutbound($path, $body, [
                'http_code' => -1, 'body' => $e->getMessage(), 'cost_ms' => $costMs,
            ]);
            throw new ChannelHttpException('请求上游失败: ' . $e->getMessage());
        }

        $costMs   = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = $resp->getStatusCode();
        $raw      = (string) $resp->getBody();
        $this->logOutbound($path, $body, [
            'http_code' => $httpCode, 'body' => $raw, 'cost_ms' => $costMs,
        ]);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $hint = $httpCode >= 400 ? '返回 HTTP ' . $httpCode : '响应非 JSON';
            throw new ChannelHttpException('上游' . $hint . ': ' . mb_substr($raw, 0, 200));
        }
        $code = (int) ($decoded['code'] ?? -1);
        if ($httpCode >= 400 || $code !== 0) {
            $msg = trim((string) ($decoded['msg'] ?? $decoded['message'] ?? ''));
            throw new ChannelHttpException($msg !== '' ? $msg : ('上游返回失败（HTTP ' . $httpCode . '）'));
        }
        return $decoded;
    }

    private function decodeData(array $res): array
    {
        return is_array($res['data'] ?? null) ? $res['data'] : [];
    }

    // ------------------------------------------------------------------
    // 商品
    // ------------------------------------------------------------------

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        // 按上游产品 ID 精确拉取（导入单个产品时用）
        $code = trim((string) ($filters['productNumber'] ?? ''));
        if ($code !== '') {
            $productId = (int) $code;
            if ($productId <= 0 || (string) $productId !== $code) {
                return ['list' => [], 'total' => 0];
            }
            $res = $this->apiPost(self::API_PRODUCTS, ['product_id' => $productId]);
            $product = is_array($res['data']['product'] ?? null) ? $res['data']['product'] : [];
            if ($product === []) {
                return ['list' => [], 'total' => 0];
            }
            if (!empty($filters['isOnSale']) && (int) ($product['is_on_sale'] ?? 0) !== 1) {
                return ['list' => [], 'total' => 0];
            }
            return ['list' => [$product], 'total' => 1];
        }

        $page     = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $payload  = ['page' => $page, 'page_size' => $pageSize];
        $keyword  = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $payload['keyword'] = $keyword;
        }
        $operator = trim((string) ($filters['operator'] ?? ''));
        if (isset(ProductType::OPERATORS[$operator])) {
            $payload['operator'] = $operator;
        }
        // 上游列表接口只返回上架且开放 API 的产品，isOnSale 无需再传
        $res  = $this->apiPost(self::API_PRODUCTS, $payload);
        $data = $this->decodeData($res);
        return [
            'list'  => is_array($data['list'] ?? null) ? $data['list'] : [],
            'total' => (int) ($data['total'] ?? 0),
        ];
    }

    public function normalizeProduct(array $raw): array
    {
        $type = (string) ($raw['product_type'] ?? ProductType::SIM);
        if (!in_array($type, [ProductType::SIM, ProductType::BROADBAND, ProductType::DEVICE], true)) {
            $type = ProductType::SIM;
        }
        $isDevice = $type === ProductType::DEVICE;

        $operator = $isDevice ? null : (string) ($raw['operator'] ?? '');
        if ($operator !== '' && !isset(ProductType::OPERATORS[$operator])) {
            $operator = null;
        }

        $points = $raw['selling_points'] ?? [];
        if (is_string($points)) {
            $decoded = json_decode($points, true);
            $points = is_array($decoded) ? $decoded : [];
        }
        $points = is_array($points)
            ? array_values(array_filter(array_map(
                static fn ($v): string => is_scalar($v) ? trim((string) $v) : '',
                $points
            )))
            : [];

        $serviceRegions = $raw['service_regions'] ?? null;
        if (is_string($serviceRegions)) {
            $decoded = json_decode($serviceRegions, true);
            $serviceRegions = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($serviceRegions) || $serviceRegions === []) {
            $serviceRegions = null;
        }

        $rebate = $raw['rebate_type'] ?? null;
        $rebate = ($rebate !== null && in_array((int) $rebate, [1, 2], true)) ? (int) $rebate : null;

        $monthly = $raw['monthly_fee'] ?? null;
        $monthly = ($monthly !== null && $monthly !== '' && is_numeric($monthly)) ? (float) $monthly : null;

        $commission = $raw['api_commission'] ?? null;
        $commission = ($commission !== null && $commission !== '' && is_numeric($commission))
            ? round((float) $commission, 2) : null;

        $ageMin = isset($raw['age_min']) && $raw['age_min'] !== '' && is_numeric($raw['age_min']) ? (int) $raw['age_min'] : null;
        $ageMax = isset($raw['age_max']) && $raw['age_max'] !== '' && is_numeric($raw['age_max']) ? (int) $raw['age_max'] : null;

        $tariff = $raw['tariff_desc'] ?? null;
        if (is_array($tariff)) {
            $tariff = json_encode($tariff, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $tariff = is_string($tariff) && trim($tariff) !== '' ? trim($tariff) : null;

        return [
            'channel_product_code' => (string) ($raw['product_id'] ?? ''),
            'product_type'         => $type,
            'title'                => (string) ($raw['title'] ?? ''),
            'subtitle'             => mb_substr((string) ($raw['subtitle'] ?? ''), 0, 200),
            'operator'             => $operator,
            'supported_operators'  => $isDevice ? ProductType::normalizeOperators($raw['supported_operators'] ?? []) : [],
            'cover_img'            => $this->absoluteUrl((string) ($raw['cover_img'] ?? '')),
            'selling_points'       => array_slice($points, 0, 6),
            'monthly_fee'          => $monthly,
            'data_general'         => $this->textOrNull($raw['data_general'] ?? null),
            'data_directional'     => $this->textOrNull($raw['data_directional'] ?? null),
            'broadband_rate'       => $this->textOrNull($raw['broadband_rate'] ?? null),
            'broadband_up_rate'    => $this->textOrNull($raw['broadband_up_rate'] ?? null),
            'broadband_extra'      => $this->textOrNull($raw['broadband_extra'] ?? null),
            'broadband_install_cost' => isset($raw['broadband_install_cost']) && $raw['broadband_install_cost'] !== '' && is_numeric($raw['broadband_install_cost'])
                ? round((float) $raw['broadband_install_cost'], 2) : null,
            'broadband_payment_model' => (int) ($raw['broadband_payment_model'] ?? 0) === 1 ? 1 : 0,
            'is_converged'         => (int) ($raw['is_converged'] ?? 0) === 1 ? 1 : 0,
            'voice_minutes'        => $this->textOrNull($raw['voice_minutes'] ?? null),
            'contract_period'      => $this->textOrNull($raw['contract_period'] ?? null),
            'age_min'              => $ageMin,
            'age_max'              => $ageMax,
            'rebate_type'          => $rebate,
            'settlement_note'      => null,
            'channel_note'         => null,
            'upstream_commission'  => $commission,
            'location_desc'        => $this->textOrNull($raw['location_desc'] ?? null, 100),
            'forbidden_regions'    => $this->textOrNull($raw['forbidden_regions'] ?? null, 255),
            'delivery_method'      => $this->textOrNull($raw['delivery_method'] ?? null, 50),
            'service_regions'      => $serviceRegions,
            'need_select_number'   => ($isDevice || $type === ProductType::BROADBAND)
                ? 0 : ((int) ($raw['need_select_number'] ?? 0) === 1 ? 1 : 0),
            'need_sms_code'        => 0,
            'need_idcard_photos'   => $isDevice ? 0 : ((int) ($raw['need_idcard_photos'] ?? 0) === 1 ? 1 : 0),
            'need_photo4'          => $isDevice ? 0 : ((int) ($raw['need_photo4'] ?? 0) === 1 ? 1 : 0),
            'photo4_title'         => $this->textOrNull($raw['photo4_title'] ?? null, 100),
            'photo4_prompt'        => $this->textOrNull($raw['photo4_prompt'] ?? null, 255),
            'photo4_demo'          => $this->absoluteUrl((string) ($raw['photo4_demo'] ?? '')),
            // 同系统上游选号接口按 product_id 查询，不能沿用上游内部的选号编码
            'select_number_code'   => null,
            'activation_desc'      => $this->normalizeHtml((string) ($raw['activation_desc'] ?? '')),
            'first_charge_desc'    => $this->htmlOrNull((string) ($raw['first_charge_desc'] ?? '')),
            'delivery_desc'        => $this->normalizeHtml((string) ($raw['delivery_desc'] ?? '')),
            'detail_content'       => $this->normalizeHtml((string) ($raw['detail_content'] ?? '')),
            'tariff_desc'          => $tariff,
            'popup_content'        => $this->normalizeHtml((string) ($raw['popup_content'] ?? '')),
            'take_down_time'       => $this->textOrNull($raw['take_down_time'] ?? null, 32),
            'upstream_raw'         => $raw,
        ];
    }

    public function getSkuList(string $productCode): array
    {
        return [];
    }

    public function productCodesOnSale(): array
    {
        $codes    = [];
        $page     = 1;
        $pageSize = 100;
        do {
            $res  = $this->apiPost(self::API_PRODUCTS, ['page' => $page, 'page_size' => $pageSize]);
            $data = $this->decodeData($res);
            $list = is_array($data['list'] ?? null) ? $data['list'] : [];
            foreach ($list as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = trim((string) ($row['product_id'] ?? ''));
                if ($id !== '') {
                    $codes[] = $id;
                }
            }
            $total = (int) ($data['total'] ?? 0);
            $page++;
        } while ($list !== [] && ($page - 1) * $pageSize < $total && $page <= 100);

        return array_values(array_unique($codes));
    }

    // ------------------------------------------------------------------
    // 选号
    // ------------------------------------------------------------------

    public function selectNumbers(string $productCode, string $province, string $city, int $page = 1, string $searchName = ''): array
    {
        $productId = (int) $productCode;
        if ($productId <= 0) {
            throw new ChannelHttpException('同系统产品编码必须是上游产品 ID');
        }
        $payload = [
            'product_id' => $productId,
            'province'   => $province,
            'city'       => $city,
            'page'       => max(1, $page),
        ];
        if (trim($searchName) !== '') {
            $payload['search_name'] = trim($searchName);
        }
        $res  = $this->apiPost(self::API_NUMBERS, $payload);
        $data = $this->decodeData($res);
        $list = is_array($data['list'] ?? null) ? $data['list'] : [];
        $out  = [];
        foreach ($list as $number) {
            $number = trim((string) $number);
            if ($number !== '') {
                $out[] = $number;
            }
        }
        return array_values(array_unique($out));
    }

    // ------------------------------------------------------------------
    // 提单 / 查单
    // ------------------------------------------------------------------

    public function submitOrder(array $order): array
    {
        $productId = (int) ($order['product_code'] ?? 0);
        if ($productId <= 0) {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '同系统产品编码必须是上游产品 ID', 'raw' => null];
        }

        $photos = is_array($order['photos'] ?? null) ? $order['photos'] : [];
        $photoPayload = [];
        foreach (['idcard_front', 'idcard_back', 'idcard_hand', 'photo4'] as $key) {
            if (!empty($photos[$key])) {
                $photoPayload[$key] = (string) $photos[$key];
            }
        }

        $payload = [
            'api_order_id'        => (string) ($order['api_order_id'] ?? ''),
            'product_id'          => $productId,
            'receiver_name'       => (string) ($order['receiver_name'] ?? ''),
            'receiver_phone'      => (string) ($order['receiver_phone'] ?? ''),
            'receiver_idcard'     => (string) ($order['receiver_idcard'] ?? ''),
            'receiver_province'   => (string) ($order['receiver_province'] ?? ''),
            'receiver_city'       => (string) ($order['receiver_city'] ?? ''),
            'receiver_district'   => (string) ($order['receiver_district'] ?? ''),
            'receiver_address'    => (string) ($order['receiver_address'] ?? ''),
        ];
        if (!empty($order['select_number'])) {
            $payload['select_number'] = (string) $order['select_number'];
        }
        if ($photoPayload !== []) {
            $payload['photos'] = $photoPayload;
        }

        try {
            $res = $this->apiPost(self::API_ORDER_CREATE, $payload);
        } catch (ChannelHttpException $e) {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => $e->getMessage(), 'raw' => null];
        }

        $data       = $this->decodeData($res);
        $upstreamNo = trim((string) ($data['order_no'] ?? ''));
        if ($upstreamNo === '') {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '上游未返回订单号', 'raw' => $res];
        }
        return [
            'ok'                => true,
            'upstream_order_no' => $upstreamNo,
            'error'             => null,
            'raw'               => $res,
        ];
    }

    public function queryOrders(array $apiOrderIds): array
    {
        if ($apiOrderIds === []) {
            return [];
        }
        $ids = [];
        if (array_is_list($apiOrderIds)) {
            foreach ($apiOrderIds as $value) {
                $value = trim((string) $value);
                if ($value !== '') {
                    $ids[] = $value;
                }
            }
        } else {
            // 兼容 queryKey=channel_order_no 时的 [api_order_id => 上游单号] 入参
            foreach ($apiOrderIds as $key => $_) {
                $key = trim((string) $key);
                if ($key !== '') {
                    $ids[] = $key;
                }
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            $res  = $this->apiPost(self::API_ORDER_QUERY, ['api_order_ids' => $chunk]);
            $data = $this->decodeData($res);
            foreach ((array) ($data['list'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $normalized = $this->normalizeOrder($row);
                if ($normalized !== null) {
                    $out[(string) $normalized['api_order_id']] = $normalized;
                }
            }
        }
        return $out;
    }

    /** 上游订单结构（查单/回调同构）→ 本地标准化结构 */
    private function normalizeOrder(array $row): ?array
    {
        $apiOrderId = trim((string) ($row['api_order_id'] ?? ''));
        if ($apiOrderId === '') {
            return null;
        }

        $status = isset($row['status']) && is_numeric($row['status']) ? (int) $row['status'] : null;
        if ($status !== null && !in_array($status, [1, 2, 3, 4, 5], true)) {
            $status = null;
        }
        $statusText = trim((string) ($row['upstream_status_text'] ?? ''));
        if ($statusText === '') {
            $statusText = trim((string) ($row['status_text'] ?? ''));
        }
        if ($statusText === '' && $status !== null) {
            $statusText = OrderService::STATUS_LABELS[$status] ?? '';
        }

        $active = isset($row['active_status']) && is_numeric($row['active_status']) ? (int) $row['active_status'] : null;
        $charge = isset($row['charge_status']) && is_numeric($row['charge_status']) ? (int) $row['charge_status'] : null;
        $numberStatus = $charge === 2 ? 3 : ($active === 2 ? 2 : null);
        $ship = isset($row['ship_status']) && is_numeric($row['ship_status']) ? (int) $row['ship_status'] : null;
        $financial = isset($row['financial_status']) && is_numeric($row['financial_status']) ? (int) $row['financial_status'] : null;

        $rechargeAmount = null;
        if (isset($row['recharge_amount']) && $row['recharge_amount'] !== '' && is_numeric($row['recharge_amount'])) {
            $amount = (float) $row['recharge_amount'];
            if ($amount > 0) {
                $rechargeAmount = $amount;
            }
        }
        $rejectReason = trim((string) ($row['reject_reason'] ?? ''));

        return [
            'api_order_id'          => $apiOrderId,
            'channel_order_no'      => trim((string) ($row['order_no'] ?? '')) ?: null,
            'status'                => $status,
            'upstream_order_status' => $status,
            'upstream_status_name'  => $statusText !== '' ? $statusText : null,
            'number_status'         => $numberStatus,
            'financial_status'      => ($financial !== null && in_array($financial, [1, 2, 3, 4], true)) ? $financial : null,
            'financial_reason'      => null,
            'express'               => trim((string) ($row['express_company'] ?? '')) ?: null,
            'express_no'            => trim((string) ($row['express_no'] ?? '')) ?: null,
            'select_number'         => trim((string) ($row['select_number'] ?? '')) ?: null,
            'iccid'                 => trim((string) ($row['iccid'] ?? '')) ?: null,
            'activation_time'       => trim((string) ($row['activation_time'] ?? '')) ?: null,
            'recharge_amount'       => $rechargeAmount,
            'reject_reason'         => $rejectReason !== '' ? $rejectReason : null,
            'ship_status'           => ($ship !== null && in_array($ship, [2, 3], true)) ? $ship : null,
            'active_status'         => $active === 2 ? 2 : null,
            'charge_status'         => $charge === 2 ? 2 : null,
        ];
    }

    // ------------------------------------------------------------------
    // 回调
    // ------------------------------------------------------------------

    public function parseOrderCallback(array $params): ?array
    {
        if (!$this->verifyCallbackSignature($params)) {
            return null;
        }
        return $this->normalizeOrder($params);
    }

    public function parseProductCallback(array $params): ?array
    {
        if (!$this->verifyCallbackSignature($params)) {
            return null;
        }
        $code = trim((string) ($params['product_id'] ?? ''));
        if ($code === '') {
            return null;
        }
        $onSale = isset($params['is_on_sale']) && $params['is_on_sale'] !== ''
            ? (int) $params['is_on_sale']
            : ((int) ($params['status'] ?? 0) === 1 ? 1 : 0);
        return [
            'channel_product_code' => $code,
            'upstream_status'      => $onSale === 1 ? 1 : 2,
        ];
    }

    /**
     * 回调验签：上游 CallbackService 发 X-OpenApi-Signature
     *   = HMAC-SHA256(AppSecret, X-OpenApi-Timestamp + "\n" + rawBody)
     * 原始 body 由回调控制器透传到 $params['_raw_body']。
     */
    private function verifyCallbackSignature(array $params): bool
    {
        $timestamp = trim((string) ($params['_openapi_timestamp'] ?? ''));
        $signature = strtolower(trim((string) ($params['_openapi_signature'] ?? '')));
        $rawBody   = (string) ($params['_raw_body'] ?? '');
        if ($timestamp === '' || $signature === '' || $rawBody === '') {
            return false;
        }
        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 600) {
            return false;
        }
        $secret = trim((string) $this->cred('app_secret'));
        if ($secret === '') {
            return false;
        }
        $expect = hash_hmac('sha256', $timestamp . "\n" . $rawBody, $secret);
        return hash_equals($expect, $signature);
    }

    // ------------------------------------------------------------------
    // 补传照片
    // ------------------------------------------------------------------

    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw new ChannelHttpException('同系统补传照片缺少订单号');
        }
        $apiOrderId = $this->resolveApiOrderId($orderNumber);
        if ($apiOrderId === '') {
            throw new ChannelHttpException('同系统补传照片无法确定接入方订单号');
        }

        $photoPayload = [];
        foreach (['idcard_front', 'idcard_back', 'idcard_hand', 'photo4'] as $key) {
            if (empty($photos[$key])) {
                continue;
            }
            $url = trim((string) $photos[$key]);
            if (str_starts_with($url, '/')) {
                $siteUrl = rtrim((string) \app\service\SettingService::get('site_url', ''), '/');
                if ($siteUrl !== '') {
                    $url = $siteUrl . '/' . ltrim($url, '/');
                }
            }
            if ($url !== '') {
                $photoPayload[$key] = $url;
            }
        }
        if ($photoPayload === []) {
            throw new ChannelHttpException('同系统补传照片没有有效照片');
        }

        // 上游补照片接口只认 api_order_id（我方系统订单号），而框架传入的通常是
        // channel_order_no（上游订单号），先按本渠道账户反查本地订单号。
        $this->apiPost(self::API_ORDER_PHOTOS, [
            'api_order_id' => $apiOrderId,
            'photos'       => $photoPayload,
        ]);
        return true;
    }

    private function resolveApiOrderId(string $orderNumber): string
    {
        if ($this->channelId > 0) {
            $orderNo = Db::name('orders')
                ->where('channel_id', $this->channelId)
                ->where('channel_order_no', $orderNumber)
                ->value('order_no');
            if (is_string($orderNo) && $orderNo !== '') {
                return $orderNo;
            }
        }
        return $orderNumber;
    }

    public function verifyApiKey(string $apiKey): bool
    {
        $expected = trim((string) $this->cred('app_key'));
        return $apiKey !== '' && $expected !== '' && hash_equals($expected, $apiKey);
    }

    // ------------------------------------------------------------------
    // 工具
    // ------------------------------------------------------------------

    private function absoluteUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }
        $base = rtrim((string) $this->cred('base_url'), '/');
        return $base !== '' ? $base . '/' . ltrim($url, '/') : $url;
    }

    /** 上游富文本里的站内图片/链接补全上游域名 */
    private function normalizeHtml(string $html): ?string
    {
        $html = trim($html);
        if ($html === '') {
            return null;
        }
        $base = rtrim((string) $this->cred('base_url'), '/');
        if ($base !== '') {
            $html = preg_replace_callback(
                '/(\b(?:src|href)=)([\'"])(\/[^\'"]*)\2/i',
                static fn (array $m): string => $m[1] . $m[2] . $base . $m[3] . $m[2],
                $html
            ) ?? $html;
        }
        return $html;
    }

    private function htmlOrNull(string $value): ?string
    {
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    private function textOrNull(mixed $value, int $max = 0): ?string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        return $max > 0 ? mb_substr($text, 0, $max) : $text;
    }
}
