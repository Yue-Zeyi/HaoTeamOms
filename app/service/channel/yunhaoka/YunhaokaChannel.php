<?php
declare(strict_types=1);

namespace app\service\channel\yunhaoka;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;
use app\service\http\HttpFactory;
use GuzzleHttp\Exception\GuzzleException;

/**
 * 云号卡（yunhaoka.vip）适配器
 *
 * 文档：https://www.showdoc.com.cn/yunhaoka/10238488431363096
 *
 * 凭证：只有 appId（个人中心授权应用获取，兼作身份凭证）
 * 请求：JSON POST，无签名
 * 成功：code=20000（不是 0）
 * 回调：JSON POST，body 里的 appId 必须与本账户一致；成功应答 HTTP 200
 *
 * 该上游没有商品列表/选号接口：
 *   - 产品由后台手工创建，channel_product_code 填上游 product ID
 *   - 提单可带 selNum（订购号码），但无法在本系统做选号
 */
class YunhaokaChannel extends AbstractChannel
{
    public static function capabilities(): array
    {
        $caps = parent::capabilities();
        return array_replace($caps, [
            self::CAP_SUBMIT              => true,
            self::CAP_SUBMIT_CALLBACK_URL => true,
            self::CAP_CALLBACK_ORDER      => true,
            self::CAP_QUERY               => true,
            self::CAP_PHOTOS_RESEND       => true,
            self::CAP_PHOTOS_INLINE       => true,
            'query_batch'      => 1,
            'callback_ack'     => 'HTTP200',
            'callback_ping_ack' => '',
            'photos_mode'      => 'url',
        ]);
    }

    public const STATUS_MAP = [
        1  => ['local' => 2, 'label' => '待上传照片', 'ship' => null],
        30 => ['local' => 2, 'label' => '待人工审核', 'ship' => null],
        40 => ['local' => 2, 'label' => '待开卡',     'ship' => null],
        60 => ['local' => 2, 'label' => '待发货',     'ship' => null],
        65 => ['local' => 2, 'label' => '已发货',     'ship' => 2],
        70 => ['local' => 2, 'label' => '已激活',     'ship' => 2],
        99 => ['local' => 4, 'label' => '开卡失败',   'ship' => null],
    ];

    private const API_CREATE      = '/api/v1/order/create';
    private const API_QUERY       = '/api/v1/orderQuery';
    private const API_UPLOAD_IMG  = '/api/v1/order/uploadImg';

    public static function credentialsSchema(): array
    {
        return [
            [
                'key' => 'app_id', 'label' => '应用ID appId', 'type' => 'password',
                'required' => true, 'secret' => true,
                'hint' => '个人中心授权应用获取；云号卡没有单独密钥，appId 就是唯一凭证',
            ],
            [
                'key' => 'base_url', 'label' => '接口地址', 'type' => 'url',
                'required' => false, 'secret' => false,
                'default' => 'https://yunhaoka.vip',
            ],
        ];
    }

    public static function adapterName(): string
    {
        return '云号卡';
    }

    public static function adapterDescription(): string
    {
        return 'appId 直连，JSON 提单/查单；无商品列表与选号接口，产品需手工建并填上游商品 ID';
    }

    // ------------------------------------------------------------------
    // HTTP
    // ------------------------------------------------------------------

    private function apiPost(string $path, array $body): array
    {
        $appId = trim((string) $this->cred('app_id'));
        if ($appId === '') {
            throw new ChannelHttpException('云号卡未配置 appId');
        }
        $body['appId'] = $appId;

        $url = $this->baseUrl() . $path;
        $t0  = microtime(true);

        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout' => 25,
                'json'    => $body,
            ]);
        } catch (GuzzleException $e) {
            $costMs = (int) round((microtime(true) - $t0) * 1000);
            $this->logOutbound($path, $body, [
                'http_code' => -1, 'body' => $e->getMessage(), 'cost_ms' => $costMs,
            ]);
            throw new ChannelHttpException('请求失败: ' . $e->getMessage());
        }

        $costMs   = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = $resp->getStatusCode();
        $raw      = (string) $resp->getBody();

        $decoded = json_decode($raw, true);
        $logBody = is_array($decoded)
            ? json_encode(self::maskSensitive($decoded), JSON_UNESCAPED_UNICODE)
            : $raw;
        $this->logOutbound($path, $body, [
            'http_code' => $httpCode, 'body' => $logBody, 'cost_ms' => $costMs,
        ]);

        if (!is_array($decoded)) {
            throw new ChannelHttpException('响应非 JSON: ' . mb_substr($raw, 0, 200));
        }
        return $decoded;
    }

    private function assertOk(array $res, string $action): void
    {
        if ((int) ($res['code'] ?? 0) !== 20000) {
            $msg = (string) ($res['msg'] ?? $res['message'] ?? '未知错误');
            throw new ChannelHttpException("{$action}失败: {$msg}");
        }
    }

    // ------------------------------------------------------------------
    // 商品：无列表接口，只能后台手工建产品
    // ------------------------------------------------------------------

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        return ['list' => [], 'total' => 0];
    }

    public function normalizeProduct(array $raw): array
    {
        return [
            'channel_product_code' => (string) ($raw['id'] ?? $raw['product'] ?? ''),
            'product_type'         => 'sim',
            'title'                => (string) ($raw['name'] ?? ''),
            'subtitle'             => '',
            'operator'             => null,
            'cover_img'            => '',
            'monthly_fee'          => null,
            'data_general'         => null,
            'data_directional'     => null,
            'voice_minutes'        => null,
            'contract_period'      => null,
            'rebate_type'          => null,
            'upstream_commission'  => null,
            'need_select_number'   => 0,
            'need_sms_code'        => 0,
            'need_idcard_photos'   => 0,
            'need_photo4'          => 0,
            'upstream_raw'         => $raw,
        ];
    }

    public function getSkuList(string $productCode): array
    {
        return [];
    }

    public function selectNumbers(string $productCode, string $province, string $city, int $page = 1, string $searchName = ''): array
    {
        return [];
    }

    // ------------------------------------------------------------------
    // 提单
    // ------------------------------------------------------------------

    public function submitOrder(array $order): array
    {
        $productId = (int) ($order['product_code'] ?? 0);
        if ($productId <= 0) {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '云号卡产品编码必须是数字商品ID', 'raw' => null];
        }

        $photos = is_array($order['photos'] ?? null) ? $order['photos'] : [];

        $body = [
            'product'      => $productId,
            'outOrderNo'   => (string) $order['api_order_id'],
            'mobile'       => (string) $order['receiver_phone'],
            'idCardNumber' => (string) $order['receiver_idcard'],
            'idCardName'   => (string) $order['receiver_name'],
            'name'         => (string) $order['receiver_name'],
            'province'     => (string) $order['receiver_province'],
            'city'         => (string) $order['receiver_city'],
            'district'     => (string) $order['receiver_district'],
            'address'      => (string) $order['receiver_address'],
        ];

        if (!empty($order['select_number'])) {
            $body['selNum'] = (string) $order['select_number'];
        }

        $fromTerminal = trim((string) \app\service\SettingService::get('site_name', 'HaoTeam OMS'));
        if ($fromTerminal !== '') {
            $body['fromTerminal'] = mb_substr($fromTerminal, 0, 50);
        }

        // 回调地址（每个渠道账户独立 token）
        $callback = trim((string) ($order['callback_url'] ?? ''));
        if ($callback !== '') {
            $body['notifyUrl'] = $callback;
        }

        if (!empty($photos['idcard_front'])) $body['frontImage'] = (string) $photos['idcard_front'];
        if (!empty($photos['idcard_back']))  $body['backImage']  = (string) $photos['idcard_back'];
        if (!empty($photos['idcard_hand']))  $body['headImage']  = (string) $photos['idcard_hand'];
        if (!empty($photos['photo4']))       $body['workImg']    = (string) $photos['photo4'];

        try {
            $res = $this->apiPost(self::API_CREATE, $body);
            $this->assertOk($res, '提交订单');
            $data = is_array($res['data'] ?? null) ? $res['data'] : [];
            return [
                'ok' => true,
                'upstream_order_no' => (string) ($data['oid'] ?? ''),
                'error' => null,
                'raw' => $res,
            ];
        } catch (ChannelHttpException $e) {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => $e->getMessage(), 'raw' => null];
        }
    }

    // ------------------------------------------------------------------
    // 查单 / 回调
    // ------------------------------------------------------------------

    /** 查单键：云号卡 orderQuery 用平台 oid */
    public function queryKey(): string
    {
        return 'channel_order_no';
    }

    /**
     * 查单（上游一次只能查一单）
     *
     * @param array $apiOrderIds [我方单号 => 上游 oid]
     */
    public function queryOrders(array $apiOrderIds): array
    {
        $out = [];
        foreach ($apiOrderIds as $key => $oid) {
            $oid = trim((string) $oid);
            if ($oid === '') {
                continue;
            }
            try {
                $res = $this->apiPost(self::API_QUERY, ['oid' => $oid]);
                $this->assertOk($res, '查单');
            } catch (ChannelHttpException) {
                continue;
            }
            $row = $this->decodeData($res['data'] ?? null);
            if ($row === []) {
                continue;
            }
            $normalized = $this->normalizeOrderRow($row);
            if ($normalized === null) {
                continue;
            }
            // 个别查询响应可能不回 outOrderNo，用请求键兜底
            if (($normalized['api_order_id'] ?? '') === '') {
                $normalized['api_order_id'] = (string) $key;
            }
            $out[(string) $key] = $normalized;
        }
        return $out;
    }

    /**
     * 订单回调（JSON POST）
     *
     * 无签名，靠 body 里的 appId 与本账户匹配；返回 HTTP 200 即成功。
     */
    public function parseOrderCallback(array $params): ?array
    {
        $appId = trim((string) ($params['appId'] ?? ''));
        if ($appId === '' || $appId !== trim((string) $this->cred('app_id'))) {
            return null;
        }
        if (empty($params['outOrderNo'])) {
            return null;
        }
        return $this->normalizeOrderRow($params);
    }

    public function parseProductCallback(array $params): ?array
    {
        return null;
    }

    private function normalizeOrderRow(array $row): ?array
    {
        $state = (int) ($row['state'] ?? 0);
        $mapped = self::STATUS_MAP[$state] ?? null;
        if ($mapped === null) {
            return null;
        }

        $recharge = isset($row['rechargeAmount']) && (float) $row['rechargeAmount'] > 0
            ? (float) $row['rechargeAmount'] : null;
        $active = $state === 70 || $recharge !== null;

        return [
            'api_order_id'          => (string) ($row['outOrderNo'] ?? ''),
            'channel_order_no'      => (string) ($row['oid'] ?? '') ?: null,
            'status'                => $mapped['local'],
            'upstream_order_status' => $state,
            'upstream_status_name'  => $mapped['label'],
            'number_status'         => $recharge !== null ? 3 : ($active ? 2 : null),
            'active_status'         => $active ? 2 : null,
            'charge_status'         => $recharge !== null ? 2 : null,
            'express'               => (string) ($row['expressCompany'] ?? '') ?: null,
            'express_no'            => (string) ($row['expressNo'] ?? '') ?: null,
            'select_number'         => (string) ($row['produceMobile'] ?? '') ?: null,
            'iccid'                 => (string) ($row['iccid'] ?? '') ?: null,
            'activation_time'       => $this->parseTime($row['activeTime'] ?? null),
            'recharge_amount'       => $recharge,
            'reject_reason'         => $state === 99 ? ((string) ($row['remark'] ?? '') ?: null) : null,
            'ship_status'           => $mapped['ship'],
        ];
    }

    private function decodeData(mixed $data): array
    {
        if (is_array($data)) {
            return $data;
        }
        if (is_string($data) && trim($data) !== '') {
            $d = json_decode($data, true);
            return is_array($d) ? $d : [];
        }
        return [];
    }

    /** 毫秒时间戳/日期字符串 → datetime */
    private function parseTime(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            $ts = (float) $v;
            if ($ts > 100000000000) {
                $ts /= 1000; // 毫秒
            }
            return date('Y-m-d H:i:s', (int) $ts);
        }
        $ts = strtotime((string) $v);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }

    // ------------------------------------------------------------------
    // 补传照片
    // ------------------------------------------------------------------

    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        $oid = trim($orderNumber);
        if ($oid === '') {
            throw new ChannelHttpException('云号卡补传照片缺少平台订单号');
        }

        $body = ['oid' => $oid];
        if (!empty($photos['idcard_front'])) $body['frontImage'] = (string) $photos['idcard_front'];
        if (!empty($photos['idcard_back']))  $body['backImage']  = (string) $photos['idcard_back'];
        if (!empty($photos['idcard_hand']))  $body['headImage']  = (string) $photos['idcard_hand'];
        if (!empty($photos['photo4']))       $body['workImg']    = (string) $photos['photo4'];

        foreach (['frontImage', 'backImage', 'headImage'] as $required) {
            if (empty($body[$required])) {
                throw new ChannelHttpException('云号卡补传照片要求三照齐全（正面/反面/真人）');
            }
        }

        $res = $this->apiPost(self::API_UPLOAD_IMG, $body);
        $this->assertOk($res, '上传三证照片');
        return true;
    }

    public function verifyApiKey(string $apiKey): bool
    {
        $expected = trim((string) $this->cred('app_id'));
        return $apiKey !== '' && $expected !== '' && hash_equals($expected, $apiKey);
    }
}
