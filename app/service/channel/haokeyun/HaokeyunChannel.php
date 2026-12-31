<?php
declare(strict_types=1);

namespace app\service\channel\haokeyun;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;
use app\service\http\HttpFactory;
use GuzzleHttp\Exception\GuzzleException;
use think\facade\Cache;

/**
 * 号氪云（haokeyun.vip）适配器
 *
 * 文档：https://haokeyun.vip/admin/doc/joint
 * 凭证：user_id（用户id）+ token（用户秘钥）
 *
 * 签名：参数名升序 → k=v 用 ; 连接 → 末尾接 token → md5 转大写
 * 响应：code=200 成功
 * 回调：配置时 GET msg=check 必须回大写 SUCCESS；正式回调成功回小写 success
 *
 * 商品列表字段很少（名称/编号/图片/详情/佣金记录），资费需导入后人工补。
 */
class HaokeyunChannel extends AbstractChannel
{
    public static function capabilities(): array
    {
        $caps = parent::capabilities();
        return array_replace($caps, [
            self::CAP_CATALOG          => true,
            self::CAP_PRODUCT_SYNC     => true,
            self::CAP_NUMBERS          => true,
            self::CAP_SUBMIT           => true,
            self::CAP_CALLBACK_ORDER   => true,
            self::CAP_PHOTOS_RESEND    => true,
            self::CAP_PHOTOS_INLINE    => true,
            'callback_ack'      => 'success',
            'callback_ping_ack' => 'SUCCESS',
            'photos_mode'       => 'base64',
        ]);
    }

    public const STATUS_MAP = [
        10 => ['local' => 2, 'label' => '待开卡',     'ship' => null],
        20 => ['local' => 2, 'label' => '开卡中',     'ship' => null],
        21 => ['local' => 4, 'label' => '开卡失败',   'ship' => null],
        23 => ['local' => 2, 'label' => '待上传证件', 'ship' => null],
        26 => ['local' => 2, 'label' => '已发货',     'ship' => 2],
        30 => ['local' => 4, 'label' => '订单取消',   'ship' => null],
    ];

    private const API_GOODS   = '/api/outside/goods/get_goods_lists';
    private const API_NUMBERS = '/api/outside/order/get_card_list';
    private const API_SUBMIT  = '/api/outside/order/submit_order';
    private const API_UPLOAD  = '/api/outside/order/upload_imgs';

    public static function credentialsSchema(): array
    {
        return [
            [
                'key' => 'user_id', 'label' => '用户ID userId', 'type' => 'text',
                'required' => true, 'secret' => false,
                'hint' => '号氪云后台右上角「个人信息」查看（需先加服务器 IP 白名单）',
            ],
            [
                'key' => 'token', 'label' => '用户秘钥 token', 'type' => 'password',
                'required' => true, 'secret' => true,
                'hint' => '同上页面查看；用于生成 sign，不下发到请求体',
            ],
            [
                'key' => 'base_url', 'label' => '接口地址', 'type' => 'url',
                'required' => false, 'secret' => false,
                'default' => 'https://hh.haokeyun.vip',
            ],
        ];
    }

    public static function adapterName(): string
    {
        return '号氪云';
    }

    public static function adapterDescription(): string
    {
        return 'userId + token（MD5 大写签名）；商品/选号/提单/订单回调/三证补传，需报备 IP 白名单';
    }

    /** 照片按 base64 放进 upload_base（不参与签名） */
    public function photoMode(): string
    {
        return 'base64';
    }

    // ------------------------------------------------------------------
    // 签名与请求
    // ------------------------------------------------------------------

    public function sign(array $params): string
    {
        unset($params['sign'], $params['upload_base']); // upload_base 不参与签名
        $params = array_filter($params, fn ($v) => $v !== '' && $v !== null);
        ksort($params);
        $parts = [];
        foreach ($params as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        return strtoupper(md5(implode(';', $parts) . (string) $this->cred('token')));
    }

    private function apiPost(string $path, array $body): array
    {
        $userId = trim((string) $this->cred('user_id'));
        $token  = trim((string) $this->cred('token'));
        if ($userId === '' || $token === '') {
            throw new ChannelHttpException('号氪云未配置 userId / token');
        }
        $body['userId'] = $userId;
        $body['sign']   = $this->sign($body);

        $url = $this->baseUrl() . $path;
        $t0  = microtime(true);
        $logBody = $body;
        if (isset($logBody['upload_base'])) {
            $logBody['upload_base'] = '[base64]';
        }
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout' => 25,
                'json'    => $body,
            ]);
        } catch (GuzzleException $e) {
            $costMs = (int) round((microtime(true) - $t0) * 1000);
            $this->logOutbound($path, $logBody, [
                'http_code' => -1, 'body' => $e->getMessage(), 'cost_ms' => $costMs,
            ]);
            throw new ChannelHttpException('请求失败: ' . $e->getMessage());
        }

        $costMs   = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = $resp->getStatusCode();
        $raw      = (string) $resp->getBody();
        $this->logOutbound($path, $logBody, [
            'http_code' => $httpCode, 'body' => $raw, 'cost_ms' => $costMs,
        ]);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new ChannelHttpException('响应非 JSON: ' . mb_substr($raw, 0, 200));
        }
        return $decoded;
    }

    private function assertOk(array $res, string $action): void
    {
        if ((int) ($res['code'] ?? 0) !== 200) {
            throw new ChannelHttpException($action . '失败: ' . (string) ($res['msg'] ?? '未知错误'));
        }
    }

    private function cacheScope(): string
    {
        return (string) ($this->channelId > 0 ? $this->channelId : md5((string) $this->cred('user_id')));
    }

    // ------------------------------------------------------------------
    // 商品
    // ------------------------------------------------------------------

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        $all = $this->allProducts();
        $code = trim((string) ($filters['productNumber'] ?? ''));
        if ($code !== '') {
            $all = array_values(array_filter($all, fn ($g) => (string) ($g['goods_code'] ?? '') === $code));
        }
        // 导入弹窗的关键词/运营商筛选（上游无 operator，标题兜底识别）
        $all = self::filterProductRows($all, $filters, fn ($g) => $this->normalizeProduct($g));
        $total = count($all);
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        return [
            'list'  => array_slice($all, ($page - 1) * $pageSize, $pageSize),
            'total' => $total,
        ];
    }

    private function allProducts(): array
    {
        $key = 'haokeyun:catalog:' . $this->cacheScope();
        $cached = Cache::store('file')->get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $out = [];
        for ($p = 1; $p <= 30; $p++) {
            $before = count($out);
            $res = $this->apiPost(self::API_GOODS, ['p' => (string) $p]);
            $this->assertOk($res, '查询商品');
            $rows = $res['data'] ?? $res['list'] ?? [];
            if (is_string($rows)) {
                $rows = json_decode($rows, true) ?: [];
            }
            if (is_array($rows) && isset($rows['list']) && is_array($rows['list'])) {
                $rows = $rows['list'];
            }
            if (!is_array($rows) || $rows === []) {
                break;
            }
            foreach ($rows as $row) {
                if (is_array($row) && !empty($row['goods_code'])) {
                    $out[(string) $row['goods_code']] = $row;
                }
            }
            if (count($out) === $before) {
                break; // 上游对越界页返回重复内容时防止死循环
            }
        }
        $out = array_values($out);
        Cache::store('file')->set($key, $out, 300);
        return $out;
    }

    public function normalizeProduct(array $raw): array
    {
        return [
            'channel_product_code' => (string) ($raw['goods_code'] ?? ''),
            'product_type'         => 'sim',
            'title'                => (string) ($raw['goods_name'] ?? ''),
            'subtitle'             => '',
            'operator'             => null,
            'cover_img'            => (string) ($raw['goods_image'] ?? ''),
            'monthly_fee'          => null,
            'data_general'         => null,
            'data_directional'     => null,
            'voice_minutes'        => null,
            'contract_period'      => null,
            'rebate_type'          => null,
            'upstream_commission'  => null,
            'settlement_note'      => mb_substr((string) ($raw['rule_text'] ?? ''), 0, 255) ?: null,
            'need_select_number'   => 0,
            'need_sms_code'        => 0,
            'need_idcard_photos'   => 0,
            'need_photo4'          => 0,
            'detail_content'       => (string) ($raw['detail'] ?? '') ?: null,
            'upstream_raw'         => $raw,
        ];
    }

    public function getSkuList(string $productCode): array
    {
        return [];
    }

    public function productCodesOnSale(): array
    {
        $codes = [];
        foreach ($this->allProducts() as $g) {
            $code = (string) ($g['goods_code'] ?? '');
            if ($code !== '') $codes[$code] = true;
        }
        return array_keys($codes);
    }

    // ------------------------------------------------------------------
    // 选号
    // ------------------------------------------------------------------

    public function selectNumbers(string $productCode, string $province, string $city, int $page = 1, string $searchName = ''): array
    {
        $res = $this->apiPost(self::API_NUMBERS, array_filter([
            'goodsCode' => $productCode,
            'province'  => $province,
            'city'      => $city,
        ], fn ($v) => $v !== ''));
        $this->assertOk($res, '选号');

        $data = $res['data'] ?? [];
        if (is_string($data)) {
            $data = json_decode($data, true) ?: [];
        }
        if (!is_array($data)) {
            return [];
        }

        $ext = $res['ext'] ?? null;
        if (isset($data['list']) && is_array($data['list'])) {
            if ($ext === null && array_key_exists('ext', $data)) {
                $ext = $data['ext'];
            }
            $data = $data['list'];
        }
        $numbers = [];
        foreach ($data as $row) {
            $number = is_array($row) ? (string) ($row['number'] ?? '') : (string) $row;
            if ($number === '') {
                continue;
            }
            $numbers[] = $number;
            Cache::store('file')->set($this->numberCacheKey($productCode, $number), [
                'ext' => $ext,
                'province' => $province,
                'city' => $city,
            ], 86400);
        }
        return $numbers;
    }

    private function numberCacheKey(string $productCode, string $number): string
    {
        return 'hky:num:' . $this->cacheScope() . ':' . $productCode . ':' . $number;
    }

    // ------------------------------------------------------------------
    // 提单
    // ------------------------------------------------------------------

    public function submitOrder(array $order): array
    {
        $productCode = trim((string) $order['product_code']);
        if ($productCode === '') {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '号氪云产品编号为空', 'raw' => null];
        }

        $districtCode = (string) ($order['receiver_district_code'] ?? '');
        if ($districtCode === '') {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '缺少收货区县编码 address_code', 'raw' => null];
        }

        $body = [
            'goodsCode'    => $productCode,
            'orderSn'      => (string) $order['api_order_id'],
            'cusName'      => (string) $order['receiver_name'],
            'cusPhone'     => (string) $order['receiver_phone'],
            'cusIdno'      => (string) $order['receiver_idcard'],
            'consignee'    => (string) $order['receiver_name'],
            'province'     => (string) $order['receiver_province'],
            'city'         => (string) $order['receiver_city'],
            'district'     => (string) $order['receiver_district'],
            'address_code' => $districtCode,
            'address'      => (string) $order['receiver_address'],
        ];

        if (!empty($order['select_number'])) {
            $number = (string) $order['select_number'];
            $body['number'] = $number;
            $meta = Cache::store('file')->get($this->numberCacheKey($productCode, $number));
            if (is_array($meta) && !empty($meta['ext'])) {
                $ext = $meta['ext'];
                $body['is_card_ext'] = is_array($ext)
                    ? json_encode($ext, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : (string) $ext;
            }
        }

        // 照片走 upload_base（不参与签名），避免 upload JSON 字符串签名细节不一致
        $photos = is_array($order['photos'] ?? null) ? $order['photos'] : [];
        $uploadBase = [];
        if (!empty($photos['idcard_front'])) $uploadBase['face'] = (string) $photos['idcard_front'];
        if (!empty($photos['idcard_back']))  $uploadBase['id_back'] = (string) $photos['idcard_back'];
        if (!empty($photos['idcard_hand']))  $uploadBase['zhenren'] = (string) $photos['idcard_hand'];
        if (!empty($photos['photo4']))       $uploadBase['hand'] = (string) $photos['photo4'];
        if ($uploadBase !== []) {
            $body['upload_base'] = json_encode($uploadBase, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        try {
            $res = $this->apiPost(self::API_SUBMIT, $body);
        } catch (ChannelHttpException $e) {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => $e->getMessage(), 'raw' => null];
        }

        if ((int) ($res['code'] ?? 0) !== 200) {
            return [
                'ok' => false, 'upstream_order_no' => null,
                'error' => (string) ($res['msg'] ?? '提交失败'), 'raw' => $res,
            ];
        }
        $upstreamNo = is_array($res['data'] ?? null)
            ? (string) ($res['data']['orderSn'] ?? '')
            : (string) ($res['data'] ?? '');
        return ['ok' => true, 'upstream_order_no' => $upstreamNo ?: null, 'error' => null, 'raw' => $res];
    }

    // ------------------------------------------------------------------
    // 回调
    // ------------------------------------------------------------------

    public function parseOrderCallback(array $params): ?array
    {
        $ourOrderNo = (string) ($params['order_sn'] ?? '');
        if ($ourOrderNo === '') {
            return null;
        }
        $status = (int) ($params['status'] ?? -1);
        $mapped = self::STATUS_MAP[$status] ?? null;
        if ($mapped === null) {
            return null;
        }

        $activated = (int) ($params['is_activated'] ?? 0) === 1;
        $recharged = (int) ($params['is_recharged'] ?? 0) === 1;
        $amount = isset($params['recharged_amount']) && is_numeric($params['recharged_amount'])
            ? (float) $params['recharged_amount'] : null;
        $reason = '';
        if (in_array($status, [21, 30], true)) {
            $reason = trim((string) ($params['reason'] ?? ''));
        }

        return [
            'api_order_id'          => $ourOrderNo,
            'channel_order_no'      => null,
            'status'                => $mapped['local'],
            'upstream_order_status' => $status,
            'upstream_status_name'  => $mapped['label'],
            'number_status'         => $activated ? ($recharged || ($amount !== null && $amount > 0) ? 3 : 2) : null,
            'active_status'         => $activated ? 2 : null,
            'charge_status'         => ($recharged || ($amount !== null && $amount > 0)) ? 2 : null,
            'financial_status'      => null,
            'financial_reason'      => null,
            'express'               => (string) ($params['express_name'] ?? '') ?: null,
            'express_no'            => (string) ($params['express_sn'] ?? '') ?: null,
            'select_number'         => (string) ($params['number'] ?? '') ?: null,
            'iccid'                 => (string) ($params['iccid'] ?? '') ?: null,
            'activation_time'       => $this->parseTime($params['activated_at'] ?? null),
            'recharge_amount'       => $amount,
            'reject_reason'         => $reason ?: null,
            'ship_status'           => $mapped['ship'],
        ];
    }

    public function parseProductCallback(array $params): ?array
    {
        return null;
    }

    /** 文档未提供订单查询接口，状态依赖回调 */
    public function queryOrders(array $apiOrderIds): array
    {
        return [];
    }

    // ------------------------------------------------------------------
    // 补传三证
    // ------------------------------------------------------------------

    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw new ChannelHttpException('号氪云补传照片缺少订单号');
        }

        $uploadBase = [];
        if (!empty($photos['idcard_front'])) $uploadBase['face'] = (string) $photos['idcard_front'];
        if (!empty($photos['idcard_back']))  $uploadBase['id_back'] = (string) $photos['idcard_back'];
        if (!empty($photos['idcard_hand']))  $uploadBase['zhenren'] = (string) $photos['idcard_hand'];
        if (!empty($photos['photo4']))       $uploadBase['hand'] = (string) $photos['photo4'];

        if (!isset($uploadBase['face'], $uploadBase['id_back'], $uploadBase['zhenren'])) {
            throw new ChannelHttpException('号氪云补传照片要求三照齐全（正面/反面/真人）');
        }

        $body = [
            'order_sn'    => $orderNumber,
            'upload_base' => json_encode($uploadBase, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        $res = $this->apiPost(self::API_UPLOAD, $body);
        $this->assertOk($res, '上传三证照片');
        return true;
    }

    public function verifyApiKey(string $apiKey): bool
    {
        return false;
    }

    private function parseTime(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            $ts = (float) $v;
            if ($ts > 100000000000) {
                $ts /= 1000;
            }
            return date('Y-m-d H:i:s', (int) $ts);
        }
        $ts = strtotime((string) $v);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }
}
