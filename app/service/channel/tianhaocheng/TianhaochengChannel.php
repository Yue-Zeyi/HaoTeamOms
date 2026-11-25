<?php
declare(strict_types=1);

namespace app\service\channel\tianhaocheng;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;
use app\service\http\HttpFactory;
use GuzzleHttp\Exception\GuzzleException;
use think\facade\Cache;

/**
 * 天号城（10000hk）适配器
 *
 * 文档：https://www.yuque.com/10000hk/szww81/mxkgm2zga2tiwasr
 * 凭证：skyDownstreamId（合伙人id）+ skyDownstreamKey（私钥）
 *
 * 所有接口 POST JSON，Header 带：
 *   skyDownstreamId: 合伙人id
 *   skyDownstreamSign: 每个接口不同的 MD5 小写签名
 *
 * 商品需手工建（产品编码 THC 开头 11 位），无商品列表接口；
 * 有选号、提单、订单回调；订单查询接口未开放；重提证件文档不可用，暂不支持。
 */
class TianhaochengChannel extends AbstractChannel
{
    public static function capabilities(): array
    {
        $caps = parent::capabilities();
        return array_replace($caps, [
            self::CAP_NUMBERS        => true,
            self::CAP_SUBMIT         => true,
            self::CAP_CALLBACK_ORDER => true,
            self::CAP_PHOTOS_INLINE  => true,
            'callback_ack'      => 'JSON_SUCCESS', // {"success":true}
            'callback_ping_ack' => '',
            'photos_mode'       => 'base64',
        ]);
    }

    public const STATUS_MAP = [
        0  => ['local' => 2, 'label' => '待开卡',           'ship' => null],
        1  => ['local' => 4, 'label' => '前置拦截',         'ship' => null],
        2  => ['local' => 2, 'label' => '开卡中',           'ship' => null],
        3  => ['local' => 4, 'label' => '开卡失败',         'ship' => null],
        4  => ['local' => 2, 'label' => '已发货',           'ship' => 2],
        6  => ['local' => 4, 'label' => '订单终止',         'ship' => null],
        18 => ['local' => 2, 'label' => '证件不合格待重传', 'ship' => null],
        19 => ['local' => 2, 'label' => '待审核照片',       'ship' => null],
    ];

    private const API_CREATE  = '/api/order/downstream/create';
    private const API_SELECT  = '/api/order/downstream/pick_number';
    private const API_ADDRESS = '/api/order/downstream/deliver/list';

    public static function credentialsSchema(): array
    {
        return [
            [
                'key' => 'downstream_id', 'label' => '合伙人ID skyDownstreamId', 'type' => 'text',
                'required' => true, 'secret' => false,
                'hint' => '天号城后台「我的资料」查看',
            ],
            [
                'key' => 'downstream_key', 'label' => '合伙人私钥 skyDownstreamKey', 'type' => 'password',
                'required' => true, 'secret' => true,
                'hint' => '天号城后台「我的资料」查看，用于生成请求签名',
            ],
            [
                'key' => 'base_url', 'label' => '接口地址', 'type' => 'url',
                'required' => false, 'secret' => false,
                'default' => 'https://api.10000hk.com',
            ],
        ];
    }

    public static function adapterName(): string
    {
        return '天号城';
    }

    public static function adapterDescription(): string
    {
        return '合伙人id + 私钥；无商品列表（手工填 THC 产品编码），有选号/提单/回调，照片走 base64';
    }

    /** 照片按 base64 放进 orderAffix */
    public function photoMode(): string
    {
        return 'base64';
    }

    // ------------------------------------------------------------------
    // HTTP
    // ------------------------------------------------------------------

    private function id(): string
    {
        return trim((string) $this->cred('downstream_id'));
    }

    private function key(): string
    {
        return trim((string) $this->cred('downstream_key'));
    }

    /** 提单签名：md5(idCard&productPublicCode&key) 小写 */
    private function signCreate(string $idCard, string $productCode): string
    {
        return strtolower(md5($idCard . '&' . $productCode . '&' . $this->key()));
    }

    /** 选号签名：md5(productPublicCode&key) 小写 */
    private function signSelect(string $productCode): string
    {
        return strtolower(md5($productCode . '&' . $this->key()));
    }

    /**
     * @param array $body
     * @return array{code:?int,message:string,data:mixed,raw:array}
     */
    private function apiPost(string $path, array $body, string $sign): array
    {
        $id = $this->id();
        $key = $this->key();
        if ($id === '' || $key === '') {
            throw new ChannelHttpException('天号城未配置合伙人ID/私钥');
        }

        $url = $this->baseUrl() . $path;
        $t0  = microtime(true);
        $logBody = $body;
        if (is_array($logBody['orderAffix'] ?? null)) {
            $logBody['orderAffix'] = array_fill_keys(array_keys($logBody['orderAffix']), '[base64]');
        }
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout' => 25,
                'json'    => $body,
                'headers' => [
                    'skyDownstreamId'   => $id,
                    'skyDownstreamSign' => $sign,
                ],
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
        return [
            'code'    => isset($decoded['code']) ? (int) $decoded['code'] : null,
            'message' => (string) ($decoded['message'] ?? $decoded['msg'] ?? ''),
            'data'    => $decoded['data'] ?? null,
            'raw'     => $decoded,
        ];
    }

    // ------------------------------------------------------------------
    // 商品：无列表，手工建产品
    // ------------------------------------------------------------------

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        return ['list' => [], 'total' => 0];
    }

    public function normalizeProduct(array $raw): array
    {
        return [
            'channel_product_code' => (string) ($raw['productPublicCode'] ?? ''),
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

    // ------------------------------------------------------------------
    // 选号
    // ------------------------------------------------------------------

    public function selectNumbers(string $productCode, string $province, string $city, int $page = 1, string $searchName = ''): array
    {
        $body = array_filter([
            'productPublicCode' => $productCode,
            'province'          => $province,
            'city'              => $city,
            'keyword'           => $searchName,
        ], fn ($v) => $v !== '');

        $res = $this->apiPost(self::API_SELECT, $body, $this->signSelect($productCode));
        if ($res['code'] !== null && $res['code'] !== 200) {
            throw new ChannelHttpException('选号失败: ' . ($res['message'] ?: '未知错误'));
        }
        $data = is_array($res['data']) ? $res['data'] : [];
        $list = is_array($data['dataList'] ?? null) ? $data['dataList'] : [];

        $numbers = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $number = (string) ($row['phoneNumber'] ?? '');
            if ($number === '') {
                continue;
            }
            $numbers[] = $number;
            // 提单需要 phoneNumberId；订单可能几小时后才支付，缓存 24h
            Cache::store('file')->set($this->numberCacheKey($productCode, $number), [
                'id'       => (string) ($row['phoneNumberId'] ?? ''),
                'province' => $province,
                'city'     => $city,
            ], 86400);
        }
        return $numbers;
    }

    private function numberCacheKey(string $productCode, string $number): string
    {
        return 'thc:num:' . $this->channelId . ':' . $productCode . ':' . $number;
    }

    // ------------------------------------------------------------------
    // 提单
    // ------------------------------------------------------------------

    public function submitOrder(array $order): array
    {
        $productCode = trim((string) $order['product_code']);
        if ($productCode === '') {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '天号城产品编码为空', 'raw' => null];
        }

        $body = [
            'province'            => (string) $order['receiver_province'],
            'city'                => (string) $order['receiver_city'],
            'area'                => (string) $order['receiver_district'],
            'address'             => (string) $order['receiver_address'],
            'phone'               => (string) $order['receiver_phone'],
            'fullName'            => (string) $order['receiver_name'],
            'idCard'              => (string) $order['receiver_idcard'],
            'productPublicCode'   => $productCode,
            'downstreamOrderSn'   => (string) $order['api_order_id'],
        ];

        if (!empty($order['select_number'])) {
            $number = (string) $order['select_number'];
            $body['productionPhone'] = $number;
            $meta = Cache::store('file')->get($this->numberCacheKey($productCode, $number));
            if (is_array($meta)) {
                if (!empty($meta['id'])) {
                    $body['productionPhoneId'] = (string) $meta['id'];
                }
                $body['productionPhoneProvince'] = (string) ($meta['province'] ?? '');
                $body['productionPhoneCity']     = (string) ($meta['city'] ?? '');
            }
        }

        // orderAffix 是对象，字段值必须是标准 data:image base64
        $photos = is_array($order['photos'] ?? null) ? $order['photos'] : [];
        $affix = [];
        if (!empty($photos['idcard_front'])) $affix['idCardPortrait'] = (string) $photos['idcard_front'];
        if (!empty($photos['idcard_back']))  $affix['idCardSeal']     = (string) $photos['idcard_back'];
        if (!empty($photos['idcard_hand']))  $affix['bareheaded']     = (string) $photos['idcard_hand'];
        if (!empty($photos['photo4']))       $affix['other']          = (string) $photos['photo4'];
        if ($affix !== []) {
            $body['orderAffix'] = $affix;
        }

        try {
            $res = $this->apiPost(
                self::API_CREATE,
                $body,
                $this->signCreate((string) $order['receiver_idcard'], $productCode)
            );
        } catch (ChannelHttpException $e) {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => $e->getMessage(), 'raw' => null];
        }

        $raw = $res['raw'];
        $upstreamNo = (string) ($raw['orderSn'] ?? '');
        if ($upstreamNo === '' && is_array($raw['data'] ?? null)) {
            $upstreamNo = (string) ($raw['data']['orderSn'] ?? '');
        }
        if ($upstreamNo === '' && is_string($raw['data'] ?? null)) {
            $upstreamNo = (string) $raw['data'];
        }

        if ($upstreamNo === '') {
            return [
                'ok' => false, 'upstream_order_no' => null,
                'error' => $res['message'] ?: '提交失败（上游未返回订单号）', 'raw' => $raw,
            ];
        }

        return ['ok' => true, 'upstream_order_no' => $upstreamNo, 'error' => null, 'raw' => $raw];
    }

    // ------------------------------------------------------------------
    // 回调（无签名，返回 {"success":true}）
    // ------------------------------------------------------------------

    public function parseOrderCallback(array $params): ?array
    {
        $ourOrderNo = (string) ($params['downstreamOrderSn'] ?? '');
        if ($ourOrderNo === '') {
            return null;
        }
        $status = (int) ($params['orderStatus'] ?? -1);
        $mapped = self::STATUS_MAP[$status] ?? null;
        if ($mapped === null) {
            return null;
        }

        $card = is_array($params['cardData'] ?? null) ? $params['cardData'] : [];
        $logistics = is_array($params['logisticsData'] ?? null) ? $params['logisticsData'] : [];
        $settlement = is_array($params['settlementData'] ?? null) ? $params['settlementData'] : [];

        $activated = (int) ($card['activatedStatus'] ?? 0) === 1;
        $recharged = (int) ($card['rechargeStatus'] ?? 0) === 1;
        $rechargeAmount = $card['rechargeAmount'] ?? null;
        $recharge = is_numeric($rechargeAmount) ? (float) $rechargeAmount : null;

        $reason = '';
        if (in_array($status, [1, 3, 6], true)) {
            $reason = trim((string) ($params['remark'] ?? ''));
        }

        $settlementStatus = isset($settlement['status']) ? (int) $settlement['status'] : null;

        return [
            'api_order_id'          => $ourOrderNo,
            'channel_order_no'      => (string) ($params['orderSn'] ?? '') ?: null,
            'status'                => $mapped['local'],
            'upstream_order_status' => $status,
            'upstream_status_name'  => $mapped['label'],
            'number_status'         => $activated ? ($recharged || ($recharge !== null && $recharge > 0) ? 3 : 2) : null,
            'active_status'         => $activated ? 2 : null,
            'charge_status'         => ($recharged || ($recharge !== null && $recharge > 0)) ? 2 : null,
            'financial_status'      => match ($settlementStatus) {
                1 => 2, 0 => 1, -1 => 4, default => null,
            },
            'financial_reason'      => null,
            'express'               => (string) ($logistics['company'] ?? '') ?: null,
            'express_no'            => (string) ($logistics['sn'] ?? '') ?: null,
            'select_number'         => (string) ($card['productionPhone'] ?? '') ?: null,
            'iccid'                 => null,
            'activation_time'       => $this->parseTime($card['activatedTime'] ?? null),
            'recharge_amount'       => $recharge,
            'reject_reason'         => $reason ?: null,
            'ship_status'           => $mapped['ship'],
        ];
    }

    public function parseProductCallback(array $params): ?array
    {
        return null;
    }

    /** 订单查询接口未开放 */
    public function queryOrders(array $apiOrderIds): array
    {
        return [];
    }

    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        return false; // 重提证件接口文档不可用，暂不支持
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
