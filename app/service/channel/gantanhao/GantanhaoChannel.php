<?php
declare(strict_types=1);

namespace app\service\channel\gantanhao;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;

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
 * 该平台只提供「提交订单」接口（无商品列表/选号/查单），
 * 商品在后台手工新建，查单依赖状态回调。
 */
class GantanhaoChannel extends AbstractChannel
{
    /** 提单接口（V2） */
    private const API_PURCHASE = '/api/plan-market/order/purchase/v2';

    /** 上游订单状态（文档只明确 120=受理成功） */
    public const STATUS_MAP = [
        120 => ['local' => 2, 'label' => '已受理', 'ship' => null],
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
                'hint' => '用于生成 sign 与 AES 加密密钥',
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
        return '凭证为 share_id + api_token（MD5 签名，敏感字段 AES-256-ECB 加密）';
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
            'detail_images'        => [],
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
        $sku      = (string) $order['product_code'];
        $sourceId = (string) $order['api_order_id'];
        $shareId  = (string) $this->cred('share_id');
        $token    = (string) $this->cred('api_token');

        if ($shareId === '' || $token === '') {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '敢探号未配置 share_id / api_token', 'raw' => null];
        }

        // 签名：固定字段顺序 + 直接接 token
        $sign = md5('share_id=' . $shareId . '&sku=' . $sku . '&source_id=' . $sourceId . $token);

        $body = [
            'sku'        => $sku,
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

        $status = (int) ($res['status'] ?? 0);
        if ($status === 120) {
            return [
                'ok' => true,
                'upstream_order_no' => (string) ($res['id'] ?? ''),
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
        $msg = $errMap[$status] ?? (string) ($res['message'] ?? $res['msg'] ?? ('未知错误 ' . $status));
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
     * 订单回调
     * 平台未公开回调字段细节，这里按 source_id + status 做通用解析，
     * 校验来源用 share_id 匹配。
     */
    public function parseOrderCallback(array $params): ?array
    {
        $shareId = (string) ($params['share_id'] ?? '');
        if ($shareId !== '' && $shareId !== (string) $this->cred('share_id')) {
            return null;
        }
        $sourceId = (string) ($params['source_id'] ?? '');
        if ($sourceId === '') {
            return null;
        }

        $status = (int) ($params['status'] ?? 0);
        // 120 已受理；其余按有物流信息判断发货，有激活时间判断激活
        $expressNo = (string) ($params['express_no'] ?? $params['expressNo'] ?? '');
        $activeAt  = $params['activated_at'] ?? $params['activation_time'] ?? null;

        $local = 2;
        $ship = $expressNo !== '' ? 2 : null;
        if ($activeAt) {
            $ship = 2;
        }

        return [
            'api_order_id'          => $sourceId,
            'channel_order_no'      => (string) ($params['id'] ?? '') ?: null,
            'status'                => $local,
            'upstream_order_status' => $status,
            'upstream_status_name'  => (string) ($params['status_text'] ?? ''),
            'number_status'         => $activeAt ? 2 : null,
            'financial_status'      => null,
            'financial_reason'      => null,
            'express'               => (string) ($params['express'] ?? $params['express_company'] ?? '') ?: null,
            'express_no'            => $expressNo ?: null,
            'select_number'         => (string) ($params['number'] ?? $params['mobile'] ?? '') ?: null,
            'iccid'                 => (string) ($params['iccid'] ?? '') ?: null,
            'activation_time'       => $this->parseTime($activeAt),
            'recharge_amount'       => isset($params['first_charge']) ? (float) $params['first_charge'] : null,
            'reject_reason'         => (string) ($params['remark'] ?? $params['fail_reason'] ?? '') ?: null,
            'ship_status'           => $ship,
        ];
    }

    public function parseProductCallback(array $params): ?array
    {
        return null;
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

    /** AES-256-ECB 加密（key = 大写 md5(api_token . share_id)，base64 输出） */
    private function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $token   = (string) $this->cred('api_token');
        $shareId = (string) $this->cred('share_id');
        $key = substr(strtoupper(md5($token . $shareId)), 0, 32);

        $cipher = openssl_encrypt($plain, 'aes-256-ecb', $key, OPENSSL_RAW_DATA);
        return $cipher === false ? '' : base64_encode($cipher);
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
        $ch = curl_init($url);
        if ($ch === false) {
            throw new ChannelHttpException('curl init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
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
        // 日志里脱敏敏感字段
        $logBody = $body;
        foreach (['name', 'mobile', 'address', 'id_name', 'id_num'] as $k) {
            if (isset($logBody[$k])) $logBody[$k] = '***';
        }
        $this->logOutbound($path, $logBody, ['http_code' => $httpCode, 'body' => (string) $raw, 'cost_ms' => $costMs]);

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new ChannelHttpException('响应非 JSON: ' . mb_substr((string) $raw, 0, 200));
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
