<?php
declare(strict_types=1);

namespace app\service\channel\haoyi;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;

/**
 * 号易（haomifi.com）适配器
 * 文档：https://hyapi.haomifi.com/admin/doc/joint?ids=2
 *
 * 凭证：agent_id（商户号）+ secret（密钥）+ base_url
 * 鉴权：请求参数里带 agent_id / time / sign
 *   sign = strtolower(md5(按 key 升序拼「k=v」且不含空值 + secret))
 * 响应：code=1 成功
 * 回调：form-urlencoded POST，返回小写 success
 *   （配置回调地址时平台会先 GET 一条 msg=check 的测试消息，必须回 success）
 * 前置：需联系上游把服务器 IP 加入白名单
 */
class HaoyiChannel extends AbstractChannel
{
    private const API_NUMBERS       = '/api/distribution/goods/get_selection_number_list';
    private const API_PRODUCTS      = '/api/distribution/goods/product_list';
    private const API_PRODUCT_CONF  = '/api/distribution/goods/product_details_config';
    private const API_SUBMIT        = '/api/distribution/order/submit_order';

    /** 上游 up_status → 本地主状态 + 并行状态 */
    public const STATUS_MAP = [
        0  => ['local' => 2, 'label' => '未处理',   'ship' => null],
        1  => ['local' => 2, 'label' => '开卡中',   'ship' => null],
        3  => ['local' => 2, 'label' => '已发货',   'ship' => 2],
        4  => ['local' => 2, 'label' => '待激活',   'ship' => 2],
        5  => ['local' => 2, 'label' => '待证件上传', 'ship' => null],
        6  => ['local' => 4, 'label' => '开卡失败', 'ship' => null],
        8  => ['local' => 2, 'label' => '已激活',   'ship' => 2],
        10 => ['local' => 4, 'label' => '已取消',   'ship' => null],
        11 => ['local' => 2, 'label' => '待上传证件', 'ship' => null],
    ];

    /** 运营商：1移动 2联通 3电信 4广电 */
    private const OPERATOR_MAP = [1 => 'mobile', 2 => 'unicom', 3 => 'telecom', 4 => 'broadcast'];

    /** 返佣类型：1秒返 2次月返 → 本地 2秒返 1月返 */
    private const SETTLE_MAP = [1 => 2, 2 => 1];

    // ------------------------------------------------------------------
    // 凭证
    // ------------------------------------------------------------------

    public static function credentialsSchema(): array
    {
        return [
            [
                'key' => 'agent_id', 'label' => '商户号 agent_id', 'type' => 'text',
                'required' => true, 'secret' => false,
                'hint' => '平台「钱包管理 → 佣金管理 → 接口信息」查看（需先加 IP 白名单）',
            ],
            [
                'key' => 'secret', 'label' => '密钥 secret', 'type' => 'password',
                'required' => true, 'secret' => true,
                'hint' => '同上页面获取，用于生成 sign 签名',
            ],
            [
                'key' => 'base_url', 'label' => '接口地址', 'type' => 'url',
                'required' => false, 'secret' => false,
                'default' => 'https://hyapi.haomifi.com',
            ],
        ];
    }

    public static function adapterName(): string
    {
        return '号易';
    }

    public static function adapterDescription(): string
    {
        return '凭证为 agent_id + secret（MD5 签名）；需先向上游报备服务器 IP';
    }

    // ------------------------------------------------------------------
    // 签名与请求
    // ------------------------------------------------------------------

    /**
     * 签名：剔除空值 → key 升序 → 拼「k=v」无分隔符 → 末尾接 secret → md5 小写
     * 注意上游文档的拼接串是 `k=vk=v`（无 & 分隔）
     */
    private function sign(array $params): string
    {
        $params = array_filter($params, fn($v) => $v !== '' && $v !== null);
        ksort($params);
        $str = '';
        foreach ($params as $k => $v) {
            $str .= $k . '=' . $v;
        }
        return strtolower(md5($str . (string) $this->cred('secret')));
    }

    /** 统一 POST（JSON body，参数含 agent_id/time/sign） */
    private function apiPost(string $path, array $body = []): array
    {
        $payload = array_merge($body, [
            'agent_id' => (string) $this->cred('agent_id'),
            'time'     => (string) time(),
        ]);
        $payload['sign'] = $this->sign($payload);

        $url = $this->baseUrl() . $path;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new ChannelHttpException('curl init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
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
            $this->logOutbound($path, $payload, ['http_code' => -1, 'body' => $err, 'cost_ms' => $costMs]);
            throw new ChannelHttpException('请求失败: ' . $err);
        }
        curl_close($ch);
        $this->logOutbound($path, $payload, ['http_code' => $httpCode, 'body' => (string) $raw, 'cost_ms' => $costMs]);

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new ChannelHttpException('响应非 JSON: ' . mb_substr((string) $raw, 0, 200));
        }
        return $decoded;
    }

    private function assertOk(array $res, string $action): void
    {
        if ((int) ($res['code'] ?? 0) !== 1) {
            throw new ChannelHttpException($action . '失败: ' . (string) ($res['msg'] ?? '未知错误'));
        }
    }

    // ------------------------------------------------------------------
    // 商品
    // ------------------------------------------------------------------

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        $body = ['page' => $page];
        if (!empty($filters['productNumber'])) {
            $body['good_id'] = (int) $filters['productNumber'];
        }
        $res = $this->apiPost(self::API_PRODUCTS, $body);
        $this->assertOk($res, '查询商品');

        $list = $res['data'] ?? [];
        if (!is_array($list)) {
            $list = [];
        }
        return ['list' => $list, 'total' => count($list)];
    }

    public function normalizeProduct(array $raw): array
    {
        $micro = $raw['micro_store_configuration'] ?? [];
        if (is_string($micro)) {
            $micro = json_decode($micro, true) ?: [];
        }
        $operator = (int) ($raw['operator'] ?? 0);
        $settle   = (int) ($raw['settlement_method'] ?? 0);

        $points = $raw['point'] ?? '';
        $selling = is_string($points) ? array_values(array_filter(array_map('trim', explode(',', $points)))) : [];

        return [
            'channel_product_code' => (string) ($raw['id'] ?? ''),
            'product_type'         => 'sim',
            'title'                => (string) ($raw['title'] ?? ''),
            'subtitle'             => mb_substr((string) ($raw['point'] ?? ''), 0, 200),
            'operator'             => self::OPERATOR_MAP[$operator] ?? null,
            'cover_img'            => (string) ($raw['title_picture'] ?? ''),
            'detail_images'        => [],
            'monthly_fee'          => isset($micro['original_monthly']) ? (string) $micro['original_monthly'] : null,
            'data_general'         => $micro['current'] ?? null,
            'data_directional'     => $micro['directional'] ?? null,
            'voice_minutes'        => $micro['telephone'] ?? null,
            'contract_period'      => null,
            'rebate_type'          => self::SETTLE_MAP[$settle] ?? null,
            'upstream_commission'  => isset($raw['rule']) ? (float) $raw['rule'] : null,
            'settlement_note'      => mb_substr((string) ($raw['settlement_rule'] ?? ''), 0, 255),
            'age_min'              => isset($raw['age_min']) ? (int) $raw['age_min'] : null,
            'age_max'              => isset($raw['age_max']) ? (int) $raw['age_max'] : null,
            'selling_points'       => array_slice($selling, 0, 6),
            'need_select_number'   => 0,
            'need_sms_code'        => 0,
            'need_idcard_photos'   => 0,
            'need_photo4'          => 0,
            'upstream_raw'         => $raw,
        ];
    }

    public function getSkuList(string $productCode): array
    {
        return []; // 号易无多规格
    }

    // ------------------------------------------------------------------
    // 选号
    // ------------------------------------------------------------------

    public function selectNumbers(string $productCode, string $province, string $city, int $page = 1, string $searchName = ''): array
    {
        $body = ['goods_id' => (int) $productCode];
        // 上游要「省 市」用空格连接 + 对应编码
        if ($province !== '' || $city !== '') {
            $body['qcellCore_province'] = trim($province . ' ' . $city);
            $code = $this->regionCode($province) . ' ' . $this->regionCode($city);
            $body['qcellCore_provinceid'] = trim($code);
        }
        $res = $this->apiPost(self::API_NUMBERS, $body);
        $this->assertOk($res, '选号');

        $data = $res['data'] ?? [];
        if (!is_array($data)) {
            return [];
        }
        $numbers = [];
        foreach ($data as $row) {
            if (is_array($row) && !empty($row['numbers'])) {
                $numbers[] = (string) $row['numbers'];
            } elseif (is_string($row)) {
                $numbers[] = $row;
            }
        }
        return $numbers;
    }

    // ------------------------------------------------------------------
    // 提单
    // ------------------------------------------------------------------

    public function submitOrder(array $order): array
    {
        $photos = is_array($order['photos'] ?? null) ? $order['photos'] : [];

        $body = [
            'ext_order_sn'    => (string) $order['api_order_id'],
            'username'        => (string) $order['receiver_name'],
            'card'            => (string) $order['receiver_idcard'],
            'moblie'          => (string) $order['receiver_phone'],
            'province'        => trim((string) $order['receiver_province'] . ' ' . $order['receiver_city'] . ' ' . $order['receiver_district']),
            'provinceid'      => implode(',', array_filter([
                $this->regionCode((string) $order['receiver_province']),
                $this->regionCode((string) $order['receiver_city']),
                $this->regionCode((string) $order['receiver_district']),
            ])),
            'detailedAddress' => (string) $order['receiver_address'],
            'goods_id'        => (int) $order['product_code'],
        ];
        if (!empty($order['select_number'])) {
            $body['user_card'] = (string) $order['select_number'];
        }
        // 三照（上游要公网 URL）
        if (!empty($photos['idcard_front'])) $body['face'] = (string) $photos['idcard_front'];
        if (!empty($photos['idcard_back']))  $body['id_back'] = (string) $photos['idcard_back'];
        if (!empty($photos['idcard_hand']))  $body['zhenren'] = (string) $photos['idcard_hand'];

        try {
            $res = $this->apiPost(self::API_SUBMIT, $body);
            if ((int) ($res['code'] ?? 0) !== 1) {
                return [
                    'ok' => false, 'upstream_order_no' => null,
                    'error' => (string) ($res['msg'] ?? '提交失败'), 'raw' => $res,
                ];
            }
            return [
                'ok' => true,
                'upstream_order_no' => (string) ($res['order_sn'] ?? ''),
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

    /** 号易无批量查单接口，返回空（依赖回调） */
    public function queryOrders(array $apiOrderIds): array
    {
        return [];
    }

    /**
     * 订单回调（form-urlencoded）
     * 返回统一结构；签名校验失败返回 null
     */
    public function parseOrderCallback(array $params): ?array
    {
        // 平台配置回调时的连通性测试：{msg: check}，由控制器回 success
        if (isset($params['msg']) && $params['msg'] === 'check' && count($params) === 1) {
            return null;
        }
        if (!$this->verifyCallback($params)) {
            return null;
        }
        $extNo = (string) ($params['ext_order_sn'] ?? '');
        if ($extNo === '') {
            return null;
        }

        $up = isset($params['up_status']) ? (int) $params['up_status'] : null;
        $mapped = self::STATUS_MAP[$up] ?? ['local' => 2, 'label' => '未知', 'ship' => null];

        // 结算状态：0未生成 1冻结中 2已返佣 4失败
        $settle = isset($params['commission']) ? (int) $params['commission'] : null;

        return [
            'api_order_id'          => $extNo,
            'channel_order_no'      => (string) ($params['order_sn'] ?? '') ?: null,
            'status'                => $mapped['local'],
            'upstream_order_status' => $up,
            'upstream_status_name'  => $mapped['label'],
            'number_status'         => null,
            'financial_status'      => match ($settle) {
                2 => 2, 1 => 1, 4 => 4, default => null,
            },
            'financial_reason'      => (string) ($params['commission_msg'] ?? '') ?: null,
            'express'               => (string) ($params['express_name'] ?? '') ?: null,
            'express_no'            => (string) ($params['express_sn'] ?? '') ?: null,
            'select_number'         => (string) ($params['number'] ?? '') ?: null,
            'iccid'                 => null,
            'activation_time'       => $this->parseTime($params['activated_at'] ?? null),
            'recharge_amount'       => isset($params['first_recharge']) ? (float) $params['first_recharge'] : null,
            'reject_reason'         => (string) ($params['mark'] ?? $params['cancel_msg'] ?? '') ?: null,
            'ship_status'           => $mapped['ship'],
        ];
    }

    /** 验签：与请求一致（剔除空值 → ksort → k=v 拼接 + secret → md5小写） */
    private function verifyCallback(array $params): bool
    {
        $sign = (string) ($params['sign'] ?? '');
        if ($sign === '') {
            return false;
        }
        return hash_equals($this->sign($params), strtolower($sign));
    }

    public function parseProductCallback(array $params): ?array
    {
        return null;
    }

    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        return false; // 号易文档未提供重传接口
    }

    public function verifyApiKey(string $apiKey): bool
    {
        return false; // 号易用 agent_id+secret 签名，不走单一 apiKey
    }

    // ------------------------------------------------------------------
    // 工具
    // ------------------------------------------------------------------

    /** 行政区名称 → 6 位国标码（复用广梦云的映射表） */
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

    private function parseTime(mixed $v): ?string
    {
        if (empty($v)) {
            return null;
        }
        $ts = is_numeric($v) ? (int) $v : strtotime((string) $v);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }
}
