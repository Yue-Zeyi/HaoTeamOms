<?php
declare(strict_types=1);

namespace app\service\channel\gantanhao;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;
use app\service\http\HttpFactory;
use GuzzleHttp\Exception\GuzzleException;

/**
 * 敢探号（91haoka.cn）适配器
 * 文档：https://s.apifox.cn/d4dd9241-095d-46a1-8d6e-113f5309be6e/doc-3001910
 *
 * 凭证：share_id（推广位ID）+ api_token + base_url
 * 鉴权（提单接口）：
 *   sign = md5(share_id={share_id}&sku={sku}&source_id={source_id} + api_token) 32位小写
 *   按固定顺序拼接，直接接 token，无分隔符
 * 敏感字段加密：aes-256-ecb
 *   key = strtoupper(md5(api_token . share_id)) 取前 32 字节
 *   加密后 base64；适用于 id_name / id_num / mobile / name / address
 *
 * 该平台只提供「提交订单」接口（无商品列表/选号/查单）；
 * 有订单状态回调 + 商品上下架回调，成功应答均为大写 SUCCESS。
 * 商品在后台手工新建，订单状态靠回调（无查单兜底）。
 */
class GantanhaoChannel extends AbstractChannel
{
    public static function capabilities(): array
    {
        $caps = parent::capabilities();
        return array_replace($caps, [
            self::CAP_SUBMIT          => true,
            self::CAP_CALLBACK_ORDER  => true,
            self::CAP_CALLBACK_PRODUCT => true,
            self::CAP_PHOTOS_INLINE   => true,
            'callback_ack'      => 'SUCCESS',
            'callback_ping_ack' => 'SUCCESS',
            'photos_mode'       => 'url',
        ]);
    }

    /** 提单接口（V2） */
    private const API_PURCHASE = '/api/plan-market/order/purchase/v2';

    /** 订单回调状态（中文，旧版）→ 本地状态 */
    private const CALLBACK_STATUS_MAP = [
        '待发货'       => ['local' => 2, 'ship' => null, 'label' => '待发货'],
        '已发货'       => ['local' => 2, 'ship' => 2, 'label' => '已发货'],
        '开卡失败'     => ['local' => 4, 'ship' => null, 'label' => '开卡失败'],
        '身份证审核失败' => ['local' => 4, 'ship' => null, 'label' => '身份证审核失败'],
        '订单终止'     => ['local' => 4, 'ship' => null, 'label' => '订单终止'],
    ];

    /**
     * 订单回调状态（数字，敢探号实际推送）→ 本地状态
     *
     * 文档「订单状态码」：
     * 0 订单终止；100 已支付；120 初步审核；122 订单欠费；125 敏感地区待审核；
     * 140 等待填写身份信息；150 等待上传照片；200 待审核；450 待开卡；
     * 460 已领取；470 开卡中；500 待发货；550 已发货；
     * -100 待支付；-120 信息审核失败；-200 证件不合格待重传；-460 开卡失败。
     *
     * 只有真正终态失败（0 / -120 / -460）落本地 4；-200 证件不合格待重传落本地 5（异常，
     * 可补传材料后继续处理）；其余仍在履约中落 2，并把中文状态写进 upstream_status_text。
     */
    private const CALLBACK_NUMERIC_MAP = [
        '0'    => ['local' => 4, 'ship' => null, 'label' => '订单终止'],
        '100'  => ['local' => 2, 'ship' => null, 'label' => '已支付'],
        '120'  => ['local' => 2, 'ship' => null, 'label' => '初步审核'],
        '122'  => ['local' => 2, 'ship' => null, 'label' => '订单欠费'],
        '125'  => ['local' => 2, 'ship' => null, 'label' => '敏感地区待审核'],
        '140'  => ['local' => 2, 'ship' => null, 'label' => '等待填写身份信息'],
        '150'  => ['local' => 2, 'ship' => null, 'label' => '等待上传照片'],
        '200'  => ['local' => 2, 'ship' => null, 'label' => '待审核'],
        '450'  => ['local' => 2, 'ship' => null, 'label' => '待开卡'],
        '460'  => ['local' => 2, 'ship' => null, 'label' => '已领取'],
        '470'  => ['local' => 2, 'ship' => null, 'label' => '开卡中'],
        '500'  => ['local' => 2, 'ship' => null, 'label' => '待发货'],
        '550'  => ['local' => 2, 'ship' => 2, 'label' => '已发货'],
        '-100' => ['local' => 2, 'ship' => null, 'label' => '待支付'],
        '-120' => ['local' => 4, 'ship' => null, 'label' => '信息审核失败'],
        '-200' => ['local' => 5, 'ship' => null, 'label' => '证件不合格待重传'],
        '-460' => ['local' => 4, 'ship' => null, 'label' => '开卡失败'],
    ];

    public static function credentialsSchema(): array
    {
        return [
            [
                'key' => 'share_id', 'label' => '推广位ID share_id', 'type' => 'text',
                'required' => true, 'secret' => false,
                'hint' => '敢探号后台获取的开发者/推广位 ID（数字）',
            ],
            [
                'key' => 'api_token', 'label' => 'API Token', 'type' => 'password',
                'required' => true, 'secret' => true,
                'hint' => '同时用于生成 sign 与 AES 密钥；AES 密钥无需单独配置，按「md5(api_token+share_id) 转大写」自动推导',
            ],
            [
                'key' => 'base_url', 'label' => '接口地址', 'type' => 'url',
                'required' => false, 'secret' => false,
                'default' => 'https://notify.91haoka.cn',
            ],
        ];
    }

    public static function adapterName(): string
    {
        return '敢探号';
    }

    public static function adapterDescription(): string
    {
        return '公开接口仅支持提单（share_id + api_token，MD5 签名 + AES-256-ECB 加密）；无商品/选号/查单，有订单与商品上下架回调';
    }

    // ------------------------------------------------------------------
    // 商品 / 选号（该平台未公开这些接口）
    // ------------------------------------------------------------------

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        // 上游不提供商品列表接口（仅支持提单），商品由后台手工新建
        return ['list' => [], 'total' => 0];
    }

    public function normalizeProduct(array $raw): array
    {
        return [
            'channel_product_code' => (string) ($raw['sku'] ?? ''),
            'product_type'         => 'sim',
            'title'                => (string) ($raw['sku'] ?? ''),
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
        // 上游不提供选号接口；如产品支持靓号，提单时用 pretty_number 直接传号码
        return [];
    }

    // ------------------------------------------------------------------
    // 提单
    // ------------------------------------------------------------------

    public function submitOrder(array $order): array
    {
        // 文档：sku=商品名称，source_sku=商品编码（2026.1.12 新增）
        $sourceSku = (string) $order['product_code'];
        $sku       = trim((string) ($order['product_name'] ?? '')) ?: $sourceSku;
        $sourceId  = (string) $order['api_order_id'];
        $shareId   = (string) $this->cred('share_id');
        $token     = (string) $this->cred('api_token');

        if ($shareId === '' || $token === '') {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '敢探号未配置 share_id / api_token', 'raw' => null];
        }

        // 签名：固定字段顺序 + 直接接 token
        $sign = md5('share_id=' . $shareId . '&sku=' . $sku . '&source_id=' . $sourceId . $token);

        $body = [
            'sku'        => $sku,
            'source_sku' => $sourceSku,
            'source_id'  => $sourceId,
            'share_id'   => $shareId,
            // 敏感字段 AES 加密
            'name'       => $this->encrypt((string) $order['receiver_name']),
            'mobile'     => $this->encrypt((string) $order['receiver_phone']),
            'address'    => $this->encrypt((string) $order['receiver_address']),
            'province'   => (string) $order['receiver_province'],
            'city'       => (string) $order['receiver_city'],
            'district'   => (string) $order['receiver_district'],
            'sign'       => $sign,
        ];
        if (!empty($order['receiver_idcard'])) {
            $body['id_name'] = $this->encrypt((string) $order['receiver_name']);
            $body['id_num']  = $this->encrypt((string) $order['receiver_idcard']);
        }
        // 省市区编码（推荐传）
        $provCode = $this->regionCode((string) $order['receiver_province']);
        $cityCode = $this->regionCode((string) $order['receiver_city']);
        $distCode = $this->regionCode((string) $order['receiver_district']);
        if ($provCode !== '') $body['province_code'] = (int) $provCode;
        if ($cityCode !== '') $body['city_code'] = (int) $cityCode;
        if ($distCode !== '') $body['district_code'] = (int) $distCode;
        if (!empty($order['select_number'])) {
            $body['pretty_number'] = (string) $order['select_number'];
            // 选号附加参数（文档要求与平台确认后开启；有省市区编码时带上）
            if ($provCode !== '' && $cityCode !== '') {
                $body['attach'] = [
                    'mobile_province_code' => (int) $provCode,
                    'mobile_province'      => (string) $order['receiver_province'],
                    'mobile_city_code'     => (int) $cityCode,
                    'mobile_city'          => (string) $order['receiver_city'],
                ];
            }
        }

        // 照片：优先传外链 URL（避免 multipart 复杂度）
        $photos = is_array($order['photos'] ?? null) ? $order['photos'] : [];
        if (!empty($photos['idcard_front'])) $body['face_url'] = (string) $photos['idcard_front'];
        if (!empty($photos['idcard_back']))  $body['back_url'] = (string) $photos['idcard_back'];
        if (!empty($photos['idcard_hand']))  $body['hand_url'] = (string) $photos['idcard_hand'];
        if (!empty($photos['photo4']))       $body['custom_photos_url'] = (string) $photos['photo4'];

        try {
            $res = $this->postJson(self::API_PURCHASE, $body);
        } catch (ChannelHttpException $e) {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => $e->getMessage(), 'raw' => null];
        }

        // 文档响应：{"msg":{"code":0,"info":""},"data":{"status":120,"id":...}}
        $msgNode = $res['msg'] ?? null;
        $msgCode = is_array($msgNode) ? (int) ($msgNode['code'] ?? -1) : -1;
        $msgInfo = is_array($msgNode) ? (string) ($msgNode['info'] ?? '') : (string) $msgNode;
        $data    = is_array($res['data'] ?? null) ? $res['data'] : [];
        $status  = (int) ($data['status'] ?? 0);
        if ($msgCode === 0 && $status === 120) {
            return [
                'ok' => true,
                'upstream_order_no' => (string) ($data['id'] ?? ''),
                'error' => null,
                'raw' => $res,
            ];
        }
        // 错误码映射
        $errMap = [
            50405 => '提交方式错误（需 POST）',
            50422 => '必填参数缺失',
            51401 => '签名错误',
            51304 => '商品不存在或已下架',
            51601 => '解密失败',
            52000 => '数据异常（外部单号重复？）',
        ];
        // 错误码通常在 msg.code；兼容少数把错误码放在 data.status 的响应
        $msg = (string) ($errMap[$msgCode] ?? $errMap[$status] ?? '');
        if ($msg === '') {
            $msg = $msgInfo;
        }
        if ($msg === '') {
            $msg = (string) ($res['message'] ?? ('未知错误 ' . ($msgCode !== 0 && $msgCode !== -1 ? $msgCode : $status)));
        }
        return ['ok' => false, 'upstream_order_no' => null, 'error' => $msg, 'raw' => $res];
    }

    // ------------------------------------------------------------------
    // 查单 / 回调
    // ------------------------------------------------------------------

    /** 上游不提供查单接口，状态完全依赖回调 */
    public function queryOrders(array $apiOrderIds): array
    {
        return [];
    }

    /**
     * 订单回调（form-data）
     *
     * 验签：outer_id、plan_mobile_produced、status 按字段名升序拼 key=val&...，
     * 末尾追加 api_token，md5 小写。
     * 成功应答：大写 SUCCESS。
     */
    public function parseOrderCallback(array $params): ?array
    {
        $outerId = (string) ($params['outer_id'] ?? '');
        $status  = (string) ($params['status'] ?? '');
        $mobile  = (string) ($params['plan_mobile_produced'] ?? '');
        $sign    = strtolower((string) ($params['sign'] ?? ''));
        if ($outerId === '' || $status === '' || $sign === '') {
            return null;
        }

        $token = (string) $this->cred('api_token');
        $calc  = md5('outer_id=' . $outerId . '&plan_mobile_produced=' . $mobile . '&status=' . $status . $token);
        if (!hash_equals($calc, $sign)) {
            return null;
        }

        $mapped = self::CALLBACK_STATUS_MAP[$status] ?? self::CALLBACK_NUMERIC_MAP[$status] ?? null;
        if ($mapped === null) {
            /**
             * 未知数字状态：负数按上游审核失败处理；正数严格不猜测，
             * 避免把「已发货 / 待开卡」等未知成功态误判成失败。
             */
            if (is_numeric($status) && (float) $status < 0) {
                $mapped = ['local' => 4, 'ship' => null, 'label' => '上游审核失败'];
            } else {
                return null;
            }
        }

        $activated = (string) ($params['is_activated'] ?? '') === '1';
        $recharged = (string) ($params['is_recharged'] ?? '') === '1';

        // 三个字段都可能是异常原因：reason_tag（带标签）、upstream_reason（渠道原因）、reason（失败原因）
        // 全部保留，去掉完全重复的值后用「；」合并，避免只取第一个丢掉渠道补充说明。
        $reasonParts = [];
        foreach (['reason_tag', 'upstream_reason', 'reason'] as $reasonKey) {
            $v = trim((string) ($params[$reasonKey] ?? ''));
            if ($v !== '' && !in_array($v, $reasonParts, true)) {
                $reasonParts[] = $v;
            }
        }
        $reason = implode('；', $reasonParts);

        $numberStatus = null;
        if ($recharged) {
            $numberStatus = 3;
        } elseif ($activated) {
            $numberStatus = 2;
        }

        $statusName = (string) ($mapped['label'] ?? $status);
        // 失败态没有 reason 时用状态名兜底，保证订单详情/列表能看到失败原因
        if ((int) $mapped['local'] === 4 && $reason === '') {
            $reason = $statusName;
        }

        return [
            'api_order_id'          => $outerId,
            'channel_order_no'      => null,
            'status'                => $mapped['local'],
            'upstream_order_status' => $status,
            'upstream_status_name'  => $statusName,
            'number_status'         => $numberStatus,
            'financial_status'      => null,
            'financial_reason'      => null,
            'express'               => (string) ($params['tracking_company'] ?? '') ?: null,
            'express_no'            => (string) ($params['tracking_number'] ?? '') ?: null,
            'select_number'         => $mobile ?: null,
            'iccid'                 => (string) ($params['iccid'] ?? '') ?: null,
            'activation_time'       => $this->parseTime($params['activated_at'] ?? null),
            'recharge_amount'       => isset($params['recharge_amount']) && $params['recharge_amount'] !== ''
                ? (float) $params['recharge_amount'] : null,
            'reject_reason'         => $reason ?: null,
            'ship_status'           => $mapped['ship'],
        ];
    }

    /**
     * 商品上下架回调
     *
     * 字段 event_type=product_status / product_status=1上架 2下架 / product_code
     * 文档未提供签名，成功应答大写 SUCCESS。
     */
    public function parseProductCallback(array $params): ?array
    {
        $event = (string) ($params['event_type'] ?? '');
        if ($event !== '' && $event !== 'product_status') {
            return null;
        }
        $code   = (string) ($params['product_code'] ?? '');
        $status = (int) ($params['product_status'] ?? 0);
        if ($code === '' || !in_array($status, [1, 2], true)) {
            return null;
        }
        return [
            'channel_product_code' => $code,
            'upstream_status'      => $status,
        ];
    }

    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        // 上游未提供重传照片接口
        return false;
    }

    public function verifyApiKey(string $apiKey): bool
    {
        return false;
    }

    // ------------------------------------------------------------------
    // 工具
    // ------------------------------------------------------------------

    /**
     * AES-256-ECB 加密（base64 输出）
     *
     * 敢探号没有独立的「AES 密钥」配置项，文档规定由凭证推导：
     *   aes_key = strtoupper(md5(api_token . share_id))   // 32 位十六进制 = 32 字节
     * 加密字段：id_name / id_num / mobile / name / address
     */
    private function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $key = $this->aesKey();
        $cipher = openssl_encrypt($plain, 'aes-256-ecb', $key, OPENSSL_RAW_DATA);
        if ($cipher === false) {
            throw new ChannelHttpException('敢探号 AES 加密失败：' . (openssl_error_string() ?: '未知错误'));
        }
        return base64_encode($cipher);
    }

    /** 文档：aes_key = strtoupper(md5(api_token . share_id)) */
    private function aesKey(): string
    {
        $token   = (string) $this->cred('api_token');
        $shareId = (string) $this->cred('share_id');
        if ($token === '' || $shareId === '') {
            throw new ChannelHttpException('敢探号未配置 share_id / api_token，无法生成 AES 密钥');
        }
        return strtoupper(md5($token . $shareId));
    }

    /** 行政区名称 → 6 位国标码（复用已生成的映射表） */
    private function regionCode(string $name): string
    {
        static $map = null;
        if ($map === null) {
            $file = dirname(__DIR__) . '/guangmeng/region-map.php';
            $map = is_file($file) ? (include $file) : [];
        }
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        if (isset($map[$name])) {
            return $map[$name];
        }
        $stripped = preg_replace('/(省|市|自治区|自治州|地区|盟|特别行政区)+$/u', '', $name);
        return ($stripped !== $name && isset($map[$stripped])) ? $map[$stripped] : '';
    }

    private function postJson(string $path, array $body): array
    {
        $url = $this->baseUrl() . $path;

        $t0 = microtime(true);
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout' => 25,
                'json'    => $body,
                'headers' => ['Accept' => 'application/json'],
            ]);
        } catch (GuzzleException $e) {
            $costMs = (int) round((microtime(true) - $t0) * 1000);
            $this->logOutbound($path, $body, ['http_code' => -1, 'body' => $e->getMessage(), 'cost_ms' => $costMs]);
            throw new ChannelHttpException('请求失败: ' . $e->getMessage());
        }

        $costMs   = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = $resp->getStatusCode();
        $raw      = (string) $resp->getBody();

        // 日志里脱敏敏感字段
        $logBody = $body;
        foreach (['name', 'mobile', 'address', 'id_name', 'id_num'] as $k) {
            if (isset($logBody[$k])) $logBody[$k] = '***';
        }
        $this->logOutbound($path, $logBody, ['http_code' => $httpCode, 'body' => $raw, 'cost_ms' => $costMs]);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new ChannelHttpException('响应非 JSON: ' . mb_substr($raw, 0, 200));
        }
        return $decoded;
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
