<?php
declare(strict_types=1);

namespace app\service\channel\kaye;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;
use think\facade\Cache;

/**
 * 卡业联盟（gantanhao.com）适配器
 * 接口事实依据：docs/upstream/README.md
 * 特点：api_key 明文鉴权；apiOrderId 我方生成唯一；照片传公网 URL；回调返回字符串 OK
 */
class KayeChannel extends AbstractChannel
{
    public static function capabilities(): array
    {
        $caps = parent::capabilities();
        return array_replace($caps, [
            self::CAP_CATALOG            => true,
            self::CAP_PRODUCT_SYNC       => true,
            self::CAP_NUMBERS            => true,
            self::CAP_SUBMIT             => true,
            self::CAP_CALLBACK_ORDER     => true,
            self::CAP_CALLBACK_PRODUCT   => true,
            self::CAP_QUERY              => true,
            self::CAP_PHOTOS_RESEND      => true,
            self::CAP_PHOTOS_INLINE      => true,
            'query_batch'  => 50,
            'callback_ack' => 'OK',
            'photos_mode'  => 'url',
            'extensions'   => array_replace($caps['extensions'], ['copywriting' => true]),
        ]);
    }

    /** 上游服务基础地址（可被渠道凭证 base_url 覆盖） */
    public const BASE_URL = 'https://server.gantanhao.com';

    private const API_SELECT_PRODUCT  = '/api/api/selectProduct';
    private const API_GET_SKU_LIST    = '/api/api/getProductSkuList';
    private const API_SELECT_NUMBER   = '/api/api/selectNumber';
    private const API_SUBMIT_ORDER    = '/api/api/submitOrder';
    private const API_SELECT_ORDER    = '/api/api/selectOrder';
    private const API_RESEND_PHOTOS   = '/api/api/resendThreePhotos';
    private const API_GET_COPYWRITING = '/api/api/getProductCopywriting';

    /** 上游 orderStatus → 本地主状态 + 展示文案 */
    /**
     * 上游 orderStatus → 本地主状态（5 态机）
     * 1待开卡/2开卡中 → 2已提交；3已发货 → 2已提交（发货由 ship_status 表达）
     * 4开卡失败/5三照异常 → 4订单失败（不可补救，终态）
     */
    public const ORDER_STATUS_MAP = [
        1 => ['local_status' => 2, 'label' => '待开卡'],
        2 => ['local_status' => 2, 'label' => '开卡中'],
        3 => ['local_status' => 2, 'label' => '已发货'],
        4 => ['local_status' => 4, 'label' => '开卡失败'],
        5 => ['local_status' => 4, 'label' => '三照异常'],
    ];

    /** 运营商文本 → 本地枚举 */
    private const OPERATOR_MAP = [
        '移动' => 'mobile',
        '联通' => 'unicom',
        '电信' => 'telecom',
        '广电' => 'broadcast',
    ];

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        // 导入弹窗的 keyword/operator 是本地筛选，不能传给上游
        $hasLocalFilter = trim((string) ($filters['keyword'] ?? '')) !== ''
            || trim((string) ($filters['operator'] ?? '')) !== '';

        if ($hasLocalFilter) {
            $all = $this->allProductsCached();
            $all = self::filterProductRows($all, $filters, fn ($r) => $this->normalizeProduct($r));
            $total = count($all);
            $page = max(1, $page);
            $pageSize = max(1, min(100, $pageSize));
            return [
                'list'  => array_slice($all, ($page - 1) * $pageSize, $pageSize),
                'total' => $total,
            ];
        }

        // 只把上游认识的参数透传，避免 keyword/operator 变成非法字段
        $allowed = ['productNumber', 'isOnSale', 'rebateType', 'isProvince', 'isSelectNumber',
            'measurementAddress', 'measurementAge', 'nowDayChecked', 'hideLikeProducts', 'isRecommend'];
        $upstreamFilters = array_intersect_key($filters, array_flip($allowed));

        $payload = array_merge([
            'api_key'  => $this->cred('api_key'),
            'page'     => $page,
            'pageSize' => min($pageSize, 20), // 上游单次最大 20
        ], $upstreamFilters);

        $res = $this->post(self::API_SELECT_PRODUCT, $payload);
        $this->assertOk($res, '查询产品');

        return [
            'list'  => (array) ($res['result']['data'] ?? []),
            'total' => (int) ($res['result']['total'] ?? 0),
        ];
    }

    /** 主动查询上游在售商品编码（商品目录对账） */
    public function productCodesOnSale(): array
    {
        $codes = [];
        $pageSize = 20;
        $page = 1;
        $pages = 1;
        do {
            $res = $this->queryProducts($page, $pageSize, ['isOnSale' => 1]);
            $list = is_array($res['list'] ?? null) ? $res['list'] : [];
            if ($page === 1) {
                $total = max(0, (int) ($res['total'] ?? 0));
                $pages = $list !== [] ? max(1, (int) ceil($total / count($list))) : 1;
            }
            foreach ($list as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $code = trim((string) ($row['codeNumber'] ?? ''));
                if ($code !== '') {
                    $codes[$code] = true;
                }
            }
            if ($list === [] || $page >= $pages || $page >= 1000) {
                break;
            }
            $page++;
        } while (true);
        return array_keys($codes);
    }

    /** 卡业产品列表（仅导入筛选用），缓存 5 分钟，避免每次搜索都翻页 */
    private function allProductsCached(): array
    {
        $key = 'kaye:catalog:' . ($this->channelId > 0 ? $this->channelId : 'default');
        $cached = Cache::store('file')->get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $out = [];
        $total = 0;
        for ($p = 1; $p <= 50; $p++) {
            $res = $this->post(self::API_SELECT_PRODUCT, [
                'api_key'  => $this->cred('api_key'),
                'page'     => $p,
                'pageSize' => 20,
                'isOnSale' => 1,
            ]);
            $this->assertOk($res, '查询产品');
            $rows = (array) ($res['result']['data'] ?? []);
            $total = (int) ($res['result']['total'] ?? $total);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['codeNumber'])) {
                    $out[(string) $row['codeNumber']] = $row;
                }
            }
            if (count($out) >= $total) {
                break;
            }
        }
        $out = array_values($out);
        Cache::store('file')->set($key, $out, 300);
        return $out;
    }

    public function normalizeProduct(array $raw): array
    {
        // ageLimit 形如 "18-70周岁"，解析失败则留空交由运营手填
        [$ageMin, $ageMax] = $this->parseAgeLimit((string) ($raw['ageLimit'] ?? ''));
        // 上游没有结构化月租/流量/通话字段，只能从资费摘要里解析
        $desc = trim((string) ($raw['subName'] ?? ''));
        if ($desc === '') {
            $desc = (string) ($raw['name'] ?? '');
        }

        // tags 是卖点串：常规为逗号分隔，兼容数组 / JSON 数组
        $rawTags = $raw['tags'] ?? '';
        if (is_string($rawTags) && str_starts_with(trim($rawTags), '[')) {
            $decoded = json_decode($rawTags, true);
            if (is_array($decoded)) {
                $rawTags = $decoded;
            }
        }
        $parts = is_array($rawTags)
            ? $rawTags
            : (preg_split('/[,，]/u', (string) $rawTags, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $tagList = array_values(array_filter(array_map(
            static fn($v) => trim((string) $v),
            $parts
        )));

        // 激活方式：openCardMethod + againType（后者有时是数字代码，过滤掉）
        $activationParts = [];
        $openCard = trim((string) ($raw['openCardMethod'] ?? ''));
        if ($openCard !== '') {
            $activationParts[] = $openCard;
        }
        $again = trim((string) ($raw['againType'] ?? ''));
        if ($again !== '' && preg_match('/[\x{4e00}-\x{9fa5}]/u', $again)) {
            $activationParts[] = $again;
        }
        $activationDesc = '';
        foreach ($activationParts as $part) {
            $activationDesc .= '<p>' . htmlspecialchars($part, ENT_QUOTES, 'UTF-8') . '</p>';
        }

        return [
            'product_type'        => 'sim',
            'title'               => mb_substr((string) ($raw['name'] ?? ''), 0, 100),
            'subtitle'            => mb_substr((string) ($raw['subName'] ?? ''), 0, 200),
            'operator'            => self::OPERATOR_MAP[(string) ($raw['type'] ?? '')] ?? null,
            'selling_points'      => array_slice($tagList, 0, 6),
            'monthly_fee'         => self::extractFee($desc),
            'data_general'        => self::extractGeneral($desc),
            'data_directional'    => self::extractDirectional($desc),
            'voice_minutes'       => self::extractVoice($desc),
            'contract_period'     => (string) ($raw['packageContract'] ?? '') ?: null,
            'age_min'             => $ageMin,
            'age_max'             => $ageMax,
            'rebate_type'         => in_array((int) ($raw['rebateType'] ?? 0), [1, 2], true) ? (int) $raw['rebateType'] : null,
            'upstream_commission' => isset($raw['commission']) ? (float) $raw['commission'] : null,
            'settlement_note'     => mb_substr((string) ($raw['settlementRules'] ?? ''), 0, 255) ?: null,
            'location_desc'       => mb_substr((string) ($raw['location'] ?? ''), 0, 100) ?: null,
            // 禁发区域：上游是自由文本（省份列表 / “仅发某某”），原样存快照供 C 端展示
            'forbidden_regions'   => mb_substr(trim((string) ($raw['forbiddenArea'] ?? '')), 0, 255) ?: null,
            'delivery_method'     => mb_substr((string) ($raw['deliveryMethod'] ?? ''), 0, 50) ?: null,
            'activation_desc'     => $activationDesc ?: null,
            'first_charge_desc'   => trim((string) ($raw['firstChargeChannel'] ?? '')) ?: null,
            // 详情图/激活说明图：导入时转存到本地，拼成富文本
            'detail_img'          => (string) ($raw['descImg'] ?? '') ?: null,
            'activation_img'      => (string) ($raw['activationImg'] ?? '') ?: null,
            'need_select_number'  => ((int) ($raw['isSelectNumber'] ?? 2)) === 1 ? 1 : 0,
            'need_sms_code'       => ((int) ($raw['needVerificationCode'] ?? 2)) === 1 ? 1 : 0,
            'need_idcard_photos'  => ((int) ($raw['needUploadThreeCertificates'] ?? 2)) === 1 ? 1 : 0,
            'need_photo4'         => ((int) ($raw['isPublicSecurityCode'] ?? 2)) === 1 ? 1 : 0,
            'photo4_title'        => mb_substr((string) ($raw['fourthPhotoTitle'] ?? ''), 0, 100) ?: null,
            'photo4_prompt'       => mb_substr((string) ($raw['fourthPhotoPrompt'] ?? ''), 0, 255) ?: null,
            'photo4_demo'         => (string) ($raw['fourthPhotoUrl'] ?? '') ?: null,
            'take_down_time'      => $this->parseDatetime($raw['takeDownTime'] ?? null),
            'channel_product_code' => (string) ($raw['codeNumber'] ?? ''),
            'is_sku'              => !empty($raw['isSku']),
            'cover_img'           => (string) ($raw['img'] ?? '') ?: null,   // URL，导入时转存
            'upstream_raw'        => $raw,
        ];
    }

    /** 从资费摘要抠月租：「29元包100G」→ 29 */
    private static function extractFee(string $text): ?string
    {
        return preg_match('/(\d+(?:\.\d+)?)\s*元/u', $text, $m) ? $m[1] : null;
    }

    /** 抠通用流量：「100G通用」优先，否则第一个「N G」 */
    private static function extractGeneral(string $text): ?string
    {
        if (preg_match('/(\d+)\s*G\s*通用/iu', $text, $m)) {
            return $m[1] . 'G';
        }
        return preg_match('/(\d+)\s*G/u', $text, $m) ? $m[1] . 'G' : null;
    }

    /** 抠定向流量：「30G定向」或「定向 30G」 */
    private static function extractDirectional(string $text): ?string
    {
        if (preg_match('/(\d+)\s*G\s*定向/iu', $text, $m)) {
            return $m[1] . 'G';
        }
        return preg_match('/定向\s*(\d+)\s*G/iu', $text, $m) ? $m[1] . 'G' : null;
    }

    /** 抠通话：「100分钟」；「0.19元/分钟」不算 */
    private static function extractVoice(string $text): ?string
    {
        return preg_match('/(\d+)\s*分钟/u', $text, $m) ? $m[1] . '分钟' : null;
    }

    public function getSkuList(string $productCode): array
    {
        $this->throttle('sku', 10, 60); // 上游限频 10 次/分钟

        $res = $this->post(self::API_GET_SKU_LIST, [
            'api_key'   => $this->cred('api_key'),
            'codeNumber' => $productCode,
        ]);
        $this->assertOk($res, '获取产品规格');

        $list = [];
        foreach ((array) ($res['result']['data'] ?? []) as $row) {
            $list[] = [
                'id'         => $row['id'],
                'name'       => (string) ($row['name'] ?? ''),
                'commission' => isset($row['commission']) ? (float) $row['commission'] : null,
                'is_default' => !empty($row['is_default']),
            ];
        }
        return $list;
    }

    public function selectNumbers(string $productCode, string $province, string $city, int $page = 1, string $searchName = ''): array
    {
        $payload = [
            'api_key'          => $this->cred('api_key'),
            'page'             => $page,
            'productNumber'    => $productCode,
            'address_province' => $province,
            'address_city'     => $city,
        ];
        if ($searchName !== '') {
            $payload['search_name'] = $searchName;
        }

        $res = $this->post(self::API_SELECT_NUMBER, $payload);
        $this->assertOk($res, '获取可选号码');

        $mobiles = [];
        foreach ((array) ($res['result'] ?? []) as $row) {
            if (!empty($row['mobile'])) {
                $mobiles[] = (string) $row['mobile'];
            }
        }
        return $mobiles;
    }

    public function submitOrder(array $order): array
    {
        $payload = [
            'api_key'          => $this->cred('api_key'),
            'productNumber'    => (string) $order['product_code'],
            'apiOrderId'       => (string) $order['api_order_id'],
            'receiverName'     => (string) $order['receiver_name'],
            'receiverPhone'    => (string) $order['receiver_phone'],
            'receiverIdCard'   => (string) $order['receiver_idcard'],
            'receiverProvince' => (string) $order['receiver_province'],
            'receiverCity'     => (string) $order['receiver_city'],
            'receiverDistrict' => (string) $order['receiver_district'],
            'receiverAddress'  => (string) $order['receiver_address'],
        ];
        foreach (['select_number' => 'selectNumber', 'product_sku_id' => 'productSkuId'] as $src => $dst) {
            if (!empty($order[$src])) {
                $payload[$dst] = $order[$src];
            }
        }
        // 照片：本地外链 URL 直接透传给上游
        foreach (['idcard_front' => 'idCardFront', 'idcard_back' => 'idCardBack', 'idcard_hand' => 'idCardHand', 'photo4' => 'fourPhotos'] as $src => $dst) {
            if (!empty($order['photos'][$src])) {
                $payload[$dst] = (string) $order['photos'][$src];
            }
        }

        $res = $this->post(self::API_SUBMIT_ORDER, $payload);

        if ((int) ($res['code'] ?? 0) === 200) {
            return [
                'ok'                => true,
                'upstream_order_no' => (string) ($res['result']['orderNumber'] ?? ''),
                'error'             => null,
                'raw'               => $res,
            ];
        }
        return [
            'ok'                => false,
            'upstream_order_no' => null,
            'error'             => (string) ($res['msg'] ?? '上游提单失败'),
            'raw'               => $res,
        ];
    }

    public function queryOrders(array $apiOrderIds): array
    {
        $apiOrderIds = array_slice(array_values($apiOrderIds), 0, 50); // 上游单次最多 50
        if ($apiOrderIds === []) {
            return [];
        }

        $res = $this->post(self::API_SELECT_ORDER, [
            'api_key'    => $this->cred('api_key'),
            'apiOrderId' => implode(',', $apiOrderIds),
        ]);
        $this->assertOk($res, '订单查询');

        // result 单条为对象、多条可能为数组，统一成列表
        $result = $res['result'] ?? [];
        $rows   = isset($result[0]) || array_is_list($result) ? (array) $result : [$result];

        $out = [];
        foreach ($rows as $row) {
            $apiOrderId = (string) ($row['downOrderNumber'] ?? '');
            if ($apiOrderId === '') {
                continue;
            }
            $statusCode = isset($row['orderStatus']) ? (int) $row['orderStatus'] : null;
            $out[$apiOrderId] = [
                'upstream_order_status' => $statusCode,
                'upstream_status_name'  => self::ORDER_STATUS_MAP[$statusCode]['label'] ?? null,
                'status'                => self::ORDER_STATUS_MAP[(int) ($row['orderStatus'] ?? 0)]['local_status'] ?? null,
                'ship_status'           => $statusCode === 3 ? 2 : null,
                'number_status'         => isset($row['numberStatus']) ? (int) $row['numberStatus'] : null,
                'financial_status'      => isset($row['financialStatus']) ? (int) $row['financialStatus'] : null,
                'financial_reason'      => (string) ($row['financialReason'] ?? '') ?: null,
                'express'               => (string) ($row['deliveryMethod'] ?? '') ?: null,
                'express_no'            => (string) ($row['expressNumber'] ?? '') ?: null,
                'select_number'         => (string) ($row['productionNumber'] ?? $row['selectNumber'] ?? '') ?: null,
                'remark'                => (string) ($row['remark'] ?? '') ?: null,
                'activation_time'       => $this->parseDatetime($row['activationTime'] ?? null),
                'recharge_amount'       => isset($row['rechargeAmount']) && $row['rechargeAmount'] !== null ? (float) $row['rechargeAmount'] : null,
                'iccid'                 => (string) ($row['iccid'] ?? '') ?: null,
                'channel_order_no'      => (string) ($row['orderNumber'] ?? '') ?: null,
            ];
        }
        return $out;
    }

    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        $this->throttle('resend', 10, 60); // 上游限频 10 次/分钟

        // 框架统一用 idcard_* 键名，这里映射成上游的 picXxxUrl
        $payload = [
            'orderNumber' => $orderNumber, // 上游单号或 apiOrderId 均可
            'picFaceUrl'  => (string) ($photos['idcard_front'] ?? ''),
            'picBackUrl'  => (string) ($photos['idcard_back'] ?? ''),
            'picHandUrl'  => (string) ($photos['idcard_hand'] ?? ''),
        ];
        if (!empty($photos['photo4'])) {
            $payload['fourPhotos'] = (string) $photos['photo4'];
        }

        $res = $this->post(self::API_RESEND_PHOTOS, $payload);
        $this->assertOk($res, '重传三照');
        return true;
    }

    public function parseOrderCallback(array $params): ?array
    {
        if (!$this->verifyApiKey((string) ($params['apiKey'] ?? ''))) {
            return null;
        }
        if (empty($params['apiOrderId'])) {
            return null;
        }

        $orderStatus = isset($params['orderStatus']) ? (int) $params['orderStatus'] : null;

        return [
            'api_order_id'          => (string) $params['apiOrderId'],
            'channel_order_no'      => (string) ($params['orderNumber'] ?? '') ?: null,
            'upstream_order_status' => $orderStatus,
            'upstream_status_name'  => self::ORDER_STATUS_MAP[$orderStatus]['label'] ?? null,
            'status'                => self::ORDER_STATUS_MAP[$orderStatus]['local_status'] ?? null,
            'ship_status'           => $orderStatus === 3 ? 2 : null,
            'number_status'         => isset($params['numberStatus']) ? (int) $params['numberStatus'] : null,
            'financial_status'      => isset($params['financialStatus']) ? (int) $params['financialStatus'] : null,
            'financial_reason'      => (string) ($params['financialReason'] ?? '') ?: null,
            'express'               => (string) ($params['express'] ?? '') ?: null,
            'express_no'            => (string) ($params['expressNumber'] ?? '') ?: null,
            'select_number'         => (string) ($params['selectNumber'] ?? '') ?: null,
            'remark'                => (string) ($params['remark'] ?? '') ?: null,
            'activation_time'       => $this->parseDatetime($params['activationTime'] ?? null),
            'recharge_amount'       => isset($params['rechargeAmount']) && $params['rechargeAmount'] !== null ? (float) $params['rechargeAmount'] : null,
            'iccid'                 => (string) ($params['iccid'] ?? '') ?: null,
        ];
    }

    public function parseProductCallback(array $params): ?array
    {
        if (!$this->verifyApiKey((string) ($params['apiKey'] ?? ''))) {
            return null;
        }
        if (empty($params['productCode']) || empty($params['isOnSale'])) {
            return null;
        }
        $onSale = (int) $params['isOnSale'];
        if (!in_array($onSale, [1, 2], true)) {
            return null;
        }
        return [
            'channel_product_code' => (string) $params['productCode'],
            // 仅用于「是否要同步下架」的判断，不再入库（products.upstream_status 已移除）
            'upstream_status'      => $onSale,
        ];
    }

    public function verifyApiKey(string $apiKey): bool
    {
        $expected = (string) $this->cred('api_key');
        return $apiKey !== '' && $expected !== '' && hash_equals($expected, $apiKey);
    }

    /**
     * 卡业联盟凭证：只有 api_key（上游按 backURL 签发），加上可选的接口地址
     */
    public static function credentialsSchema(): array
    {
        return [
            [
                'key' => 'api_key', 'label' => 'API Key', 'type' => 'password',
                'required' => true, 'secret' => true,
                'hint' => '上游审核回调地址后签发的提单密钥',
            ],
            [
                'key' => 'base_url', 'label' => '接口地址', 'type' => 'url',
                'required' => false, 'secret' => false,
                'default' => 'https://server.gantanhao.com',
                'hint' => '一般不用改，上游换域名时填',
            ],
        ];
    }

    public static function adapterName(): string
    {
        return '卡业联盟';
    }

    public static function adapterDescription(): string
    {
        return '凭证为单个 api_key（上游按回调地址签发）';
    }

    protected static function defaultBaseUrl(): string
    {
        return self::BASE_URL;
    }

    /** 获取产品朋友圈文案（运营素材） */
    public function getCopywriting(string $productCode): string
    {
        $res = $this->post(self::API_GET_COPYWRITING, [
            'api_key'       => $this->cred('api_key'),
            'productNumber' => $productCode,
        ]);
        $this->assertOk($res, '获取文案');
        return (string) ($res['result'] ?? '');
    }

    /** 上游 code != 200 视为业务失败 */
    private function assertOk(array $res, string $scene): void
    {
        if ((int) ($res['code'] ?? 0) !== 200) {
            throw new ChannelHttpException("[{$scene}]上游返回失败: " . (string) ($res['msg'] ?? json_encode($res, JSON_UNESCAPED_UNICODE)));
        }
    }

    /** "18-70周岁" → [18, 70]；解析失败 [null, null] */
    private function parseAgeLimit(string $text): array
    {
        if (preg_match('/(\d+)\s*[-~到]\s*(\d+)/u', $text, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }
        return [null, null];
    }

    /** 各类时间字符串 → Y-m-d H:i:s；无效返回 null */
    private function parseDatetime(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === 'null') {
            return null;
        }
        $ts = strtotime((string) $value);
        return $ts === false ? null : date('Y-m-d H:i:s', $ts);
    }
}
