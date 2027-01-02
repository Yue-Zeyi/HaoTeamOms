<?php
declare(strict_types=1);

namespace app\service\channel\haoyi;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;
use app\service\http\HttpFactory;
use app\service\Region;
use GuzzleHttp\Exception\GuzzleException;
use think\facade\Cache;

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
            'callback_ping_ack' => 'success',
            'photos_mode'       => 'url',
        ]);
    }

    private const API_NUMBERS       = '/api/distribution/goods/get_selection_number_list';
    private const API_PRODUCTS      = '/api/distribution/goods/product_list';
    private const API_PRODUCT_CONF  = '/api/distribution/goods/product_details_config';
    private const API_SUBMIT        = '/api/distribution/order/submit_order';
    private const API_REUPLOAD      = '/api/distribution/order/re_upload';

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

        $t0 = microtime(true);
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout' => 25,
                'json'    => $payload,
            ]);
        } catch (GuzzleException $e) {
            $costMs = (int) round((microtime(true) - $t0) * 1000);
            $this->logOutbound($path, $payload, ['http_code' => -1, 'body' => $e->getMessage(), 'cost_ms' => $costMs]);
            throw new ChannelHttpException('请求失败: ' . $e->getMessage());
        }

        $costMs   = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = $resp->getStatusCode();
        $raw      = (string) $resp->getBody();
        $this->logOutbound($path, $payload, ['http_code' => $httpCode, 'body' => $raw, 'cost_ms' => $costMs]);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new ChannelHttpException('响应非 JSON: ' . mb_substr($raw, 0, 200));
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
        $all = $this->allProducts();

        // 上游 product_list 的 good_id 过滤实际不生效（传了也返回整页），
        // 按编码导入时必须在本地精确过滤，否则会把第一个商品当成目标商品导入。
        $code = trim((string) ($filters['productNumber'] ?? ''));
        if ($code !== '') {
            $all = array_values(array_filter(
                $all,
                fn ($p) => (string) ($p['id'] ?? '') === $code
            ));
        }
        // 导入弹窗的关键词/运营商筛选（本地全量过滤后再分页）
        $all = self::filterProductRows($all, $filters, fn ($p) => $this->normalizeProduct($p));

        $total   = count($all);
        $page    = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $slice   = array_slice($all, ($page - 1) * $pageSize, $pageSize);

        // 只给当前页拉商品配置（发货区域/照片要求/选号类型），避免一次请求 150 次配置
        // 同步任务只比对目录时传 light=1，跳过逐商品配置请求，发现新商品再单独 enrich
        if (empty($filters['light'])) {
            foreach ($slice as &$item) {
                $item['_config'] = $this->productConfig((int) ($item['id'] ?? 0));
            }
            unset($item);
        }

        return ['list' => $slice, 'total' => $total];
    }

    /** 同步发现新商品需要导入时，再补拉该商品配置 */
    public function enrichProductForImport(array $raw): array
    {
        if (is_array($raw['_config'] ?? null) && $raw['_config'] !== []) {
            return $raw;
        }
        $id = (int) ($raw['id'] ?? 0);
        if ($id > 0) {
            $raw['_config'] = $this->productConfig($id);
        }
        return $raw;
    }

    /**
     * 上游全量商品（本地分页 + 按编码过滤）
     *
     * product_list 只支持 page，每页固定 15 条且 good_id 过滤无效；
     * 这里一次性拉全量并缓存 5 分钟，列表分页、按编码导入、商品同步共用。
     */
    private function allProducts(): array
    {
        $key = 'haoyi:catalog:' . $this->cacheScope();
        $cached = Cache::store('file')->get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $all  = [];
        $page = 1;
        $last = 1;
        do {
            $res = $this->apiPost(self::API_PRODUCTS, ['page' => $page]);
            $this->assertOk($res, '查询商品');
            foreach ((array) ($res['data'] ?? []) as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $all[(string) $row['id']] = $row;
                }
            }
            $last = max(1, (int) ($res['last_page'] ?? $page));
            $page++;
        } while ($page <= $last && $page <= 500); // 兜底：最多 500 页（每页 15 条）

        $all = array_values($all);
        Cache::store('file')->set($key, $all, 300);
        return $all;
    }

    /** 商品配置（发货区域、照片数量、是否选号等），缓存 10 分钟 */
    private function productConfig(int $goodsId): array
    {
        if ($goodsId <= 0) {
            return [];
        }
        $key = 'haoyi:cfg:' . $this->cacheScope() . ':' . $goodsId;
        $cached = Cache::store('file')->get($key);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $res = $this->apiPost(self::API_PRODUCT_CONF, ['goods_id' => $goodsId]);
        } catch (\Throwable) {
            return [];
        }
        if ((int) ($res['code'] ?? 0) !== 1) {
            return [];
        }
        unset($res['code'], $res['msg']);
        Cache::store('file')->set($key, $res, 600);
        return $res;
    }

    private function cacheScope(): string
    {
        return $this->channelId > 0
            ? (string) $this->channelId
            : md5((string) $this->cred('agent_id'));
    }

    public function normalizeProduct(array $raw): array
    {
        $cfg   = is_array($raw['_config'] ?? null) ? $raw['_config'] : [];
        $doc   = $this->decodeJson($cfg['goods_document'] ?? []);
        $micro = $this->decodeJson($raw['micro_store_configuration'] ?? []);

        $operator = (int) ($raw['operator'] ?? 0);
        $settle   = (int) ($raw['settlement_method'] ?? 0);

        // 真实接口商品名是 goods_name（文档没写 title）
        $title = trim((string) ($raw['goods_name'] ?? ''));
        if ($title === '') {
            $title = trim((string) ($doc['title'] ?? ''));
        }

        $monthly = $micro['current_monthly'] ?? null;
        if ($monthly === null || $monthly === '') {
            $monthly = $micro['original_monthly'] ?? null;
        }

        $sellingPoint = trim((string) ($cfg['selling_point'] ?? ''));
        $subtitle     = trim((string) ($micro['goods_subtitle'] ?? ''));
        if ($subtitle === '') {
            $subtitle = $sellingPoint;
        }

        $points = [];
        if ($sellingPoint !== '') {
            $points = preg_split('/[,，;；\n]+/u', $sellingPoint) ?: [];
            $points = array_values(array_filter(array_map('trim', $points)));
            if ($points === []) {
                $points = [$sellingPoint];
            }
        }

        // 详情图文：商品详情图 + 商品配置里的完整优惠详情
        $detail = trim((string) ($raw['product_details'] ?? ''));
        $detailMore = trim((string) ($doc['details'] ?? ''));
        if ($detailMore !== '' && !str_contains($detail, $detailMore)) {
            $detail .= ($detail !== '' ? '<hr>' : '') . $detailMore;
        }

        // 激活说明：优先商品级 document_activation，其次配置里的富文本
        $activation = trim((string) ($raw['document_activation'] ?? ''));
        if ($activation === '') {
            $activation = (string) ($doc['activation'] ?? '');
        }
        if ($activation === '') {
            $activation = trim((string) ($doc['activation_method'] ?? ''));
        }

        // 首充说明：微店配置的一句话优先，其次充值说明（去 HTML）
        $firstCharge = trim((string) ($micro['charge_description'] ?? ''));
        if ($firstCharge === '') {
            $firstCharge = trim((string) ($raw['document_recharge_explanation'] ?? ''));
        }
        if ($firstCharge === '') {
            $firstCharge = $this->plainText($raw['recharge_explanation'] ?? '');
        }

        $photoNum = (int) ($cfg['photo_num'] ?? 0);
        $needUpload = (int) ($cfg['is_upload_file'] ?? 0) === 1;
        $needSelect = (int) ($cfg['select_type'] ?? 2) === 1;

        $isBroadband = preg_match('/宽带|单宽|光纤/u', $title) === 1;
        $general     = $this->flowText($micro['current'] ?? null, 'G');
        $directional = $this->flowText($micro['directional'] ?? null, 'G');
        $voice       = $this->flowText($micro['telephone'] ?? null, '');
        $monthlyFee  = ($monthly !== null && $monthly !== '') ? (string) $monthly : null;

        // 宽带：micro 里的月租/流量都是 0，速率从标题取（480元包年300M）
        if ($isBroadband) {
            $bandwidth = null;
            if (preg_match('/(\d+)\s*M(?![a-zA-Z]*B)/iu', $title, $m)) {
                $bandwidth = $m[1] . 'M';
            } elseif ($general !== null && preg_match('/M/i', $general)) {
                $bandwidth = $general;
            }
            $general     = $bandwidth;
            $directional = null;
            $monthlyFee  = null;
        }

        $rawForStore = $raw;
        unset($rawForStore['_config']);

        return [
            'channel_product_code' => (string) ($raw['id'] ?? ''),
            'product_type'         => $isBroadband ? 'broadband' : 'sim',
            'title'                => $title,
            'subtitle'             => mb_substr($subtitle, 0, 200),
            'operator'             => self::OPERATOR_MAP[$operator] ?? null,
            'cover_img'            => (string) ($raw['title_picture'] ?? ($doc['title_picture'] ?? '')),
            'monthly_fee'          => $monthlyFee,
            'data_general'         => $general,
            'data_directional'     => $directional,
            'voice_minutes'        => $voice,
            'contract_period'      => $this->textOrNull($doc['contract_period'] ?? null),
            'rebate_type'          => self::SETTLE_MAP[$settle] ?? null,
            'upstream_commission'  => isset($raw['rule']) ? (float) $raw['rule'] : null,
            'settlement_note'      => mb_substr((string) ($raw['settlement_rule'] ?? ''), 0, 255) ?: null,
            'age_min'              => isset($raw['age_min']) ? (int) $raw['age_min'] : null,
            'age_max'              => isset($raw['age_max']) ? (int) $raw['age_max'] : null,
            'selling_points'       => array_slice($points, 0, 6),
            // 归属地说明：取上游 goods_document.top_level（如「收货地」），不是可发地区
            'location_desc'        => $this->textOrNull($doc['top_level'] ?? null),
            'delivery_method'      => mb_substr((string) ($doc['delivery_method'] ?? ''), 0, 50) ?: null,
            'delivery_desc'        => $this->textOrNull($doc['delivery_method'] ?? null),
            'service_regions'      => $this->mapServiceRegions($cfg),
            'need_select_number'   => $needSelect ? 1 : 0,
            'need_sms_code'        => 0,
            'need_idcard_photos'   => $needUpload ? 1 : 0,
            'need_photo4'          => $photoNum >= 4 ? 1 : 0,
            'photo4_title'         => $photoNum >= 4 ? '一证通查截图' : null,
            'photo4_prompt'        => $photoNum >= 4 ? '请上传一证通查结果截图（第四张照片）' : null,
            'activation_desc'      => $activation !== '' ? $activation : null,
            'first_charge_desc'    => $firstCharge !== '' ? $firstCharge : null,
            'detail_content'       => $detail !== '' ? $detail : null,
            'upstream_raw'         => $rawForStore,
        ];
    }

    /** 号易无多规格 */
    public function getSkuList(string $productCode): array
    {
        return [];
    }

    /** 主动查询在售商品编码（号易无商品下架回调，靠 product:sync 兜底） */
    public function productCodesOnSale(): array
    {
        $codes = [];
        foreach ($this->allProducts() as $p) {
            $id = (string) ($p['id'] ?? '');
            if ($id !== '') {
                $codes[$id] = true;
            }
        }
        return array_keys($codes);
    }

    // ------------------------------------------------------------------
    // 商品配置转换
    // ------------------------------------------------------------------

    private function decodeJson(mixed $v): array
    {
        if (is_array($v)) {
            return $v;
        }
        if (is_string($v) && trim($v) !== '') {
            $d = json_decode($v, true);
            return is_array($d) ? $d : [];
        }
        return [];
    }

    private function plainText(mixed $v): string
    {
        $s = html_entity_decode(strip_tags((string) $v), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = preg_replace('/\s+/u', ' ', $s) ?? '';
        return trim($s);
    }

    private function textOrNull(mixed $v): ?string
    {
        $s = trim((string) $v);
        return $s === '' ? null : $s;
    }

    /**
     * 流量/通话数值规范化
     *
     * 上游 micro 配置给的是纯数字（230/0），H5 不会自动补流量单位；
     * 纯数字补 G，0 视为未配置（避免展示「0G」「0分钟」）。
     */
    private function flowText(mixed $v, string $unit = 'G'): ?string
    {
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        if (is_numeric($s)) {
            return (float) $s == 0.0 ? null : $s . $unit;
        }
        return $s;
    }

    /**
     * 发货区域 → 本地 service_regions（国标编码）
     *
     * region=ShippingRegionOnly：province 是允许省份，city 是允许城市（父级为省）
     * region=NonShippingRegion ：province/city 是禁发区域，取反得到可发区域
     */
    private function mapServiceRegions(array $cfg): ?array
    {
        $type = strtolower(trim((string) ($cfg['region'] ?? '')));
        $zone = $this->decodeJson($cfg['region_zone_id'] ?? []);
        if ($zone === []) {
            return null;
        }

        $zoneProv = [];
        foreach ((array) ($zone['province'] ?? []) as $hid) {
            $code = $this->haoyiProvinceCode((string) $hid);
            if ($code !== '') {
                $zoneProv[$code] = true;
            }
        }
        $zoneCity = [];
        foreach ((array) ($zone['city'] ?? []) as $cities) {
            foreach ((array) $cities as $cid) {
                $code = $this->haoyiCityCode((string) $cid);
                if ($code !== '') {
                    $zoneCity[$code] = true;
                }
            }
        }

        if ($type === 'shippingregiononly') {
            if ($zoneProv === [] && $zoneCity === []) {
                return null;
            }
            $out = [];
            foreach (array_keys($zoneProv) as $pcode) {
                $out['' . $pcode] = []; // 全省可发
            }
            foreach (array_keys($zoneCity) as $ccode) {
                $pcode = (string) Region::parent((string) $ccode);
                if ($pcode === '') {
                    $pcode = substr((string) $ccode, 0, 2) . '0000';
                }
                if (isset($out[$pcode]) && $out[$pcode] === []) {
                    continue; // 整省已可发
                }
                $out[$pcode][] = (string) $ccode;
            }
            foreach ($out as $p => $cities) {
                $out[$p] = array_values(array_unique($cities));
            }
            return $out !== [] ? $out : null;
        }

        // 默认按禁发区域处理（region=NonShippingRegion）
        if ($zoneProv === [] && $zoneCity === []) {
            return null;
        }
        $map = self::regionMap();
        $supportedProv = array_flip(array_values($map['provinces'] ?? []));
        $supportedCity = array_flip(array_values($map['cities'] ?? []));

        $out = [];
        foreach (Region::provinces() as $pcode => $pname) {
            $pcode = (string) $pcode;
            // 号易地址库没有的省份（港澳台等）不上架，避免 C 端能卖但提单必失败
            if (!isset($supportedProv[$pcode]) || isset($zoneProv[$pcode])) {
                continue;
            }
            $regionCities = array_map('strval', Region::cities($pcode));
            $cities = array_values(array_filter($regionCities, fn ($c) => isset($supportedCity[$c])));
            if ($cities === []) {
                continue;
            }
            $allowed = array_values(array_filter($cities, fn ($c) => !isset($zoneCity[$c])));
            if ($allowed === []) {
                continue; // 所有市都禁发
            }
            // 只有「国标城市与号易城市完全一致且全部可发」才用 [] 表示全省
            $out[$pcode] = (count($allowed) === count($regionCities)) ? [] : $allowed;
        }
        return $out !== [] ? $out : null;
    }

    /** 号易商品配置里的省份 id → 国标编码 */
    private function haoyiProvinceCode(string $id): string
    {
        $map = self::regionMap();
        return (string) ($map['provinces'][$id] ?? '');
    }

    /** 号易商品配置里的城市 id → 国标编码 */
    private function haoyiCityCode(string $id): string
    {
        $map = self::regionMap();
        return (string) ($map['cities'][$id] ?? '');
    }

    /** 国标编码 → 号易地址库 id（提单 provinceid 用） */
    private function haoyiIdByCode(string $code): string
    {
        $map = self::regionMap();
        return (string) ($map['codes'][$code] ?? '');
    }

    /** @return array{provinces:array<string,string>,cities:array<string,string>,codes:array<string,string>} */
    private static function regionMap(): array
    {
        static $map = null;
        if ($map === null) {
            $file = __DIR__ . '/region-map.php';
            $map = is_file($file) ? (include $file) : [];
        }
        return is_array($map) ? $map : [];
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
        $globalExt = $res['ext'] ?? null;
        if (isset($data['list']) && is_array($data['list'])) {
            if (array_key_exists('ext', $data)) {
                $globalExt = $data['ext'];
            }
            $data = $data['list'];
        }
        if (isset($data['numbers']) || isset($data['number']) || isset($data['mobile'])) {
            $data = [$data]; // 兼容单条对象
        }
        $numbers = [];
        foreach ($data as $row) {
            $number = '';
            $ext = $globalExt;
            if (is_array($row)) {
                $number = trim((string) ($row['numbers'] ?? $row['number'] ?? $row['mobile'] ?? ''));
                if (array_key_exists('ext', $row)) {
                    $ext = $row['ext'];
                }
            } elseif (is_scalar($row)) {
                $number = trim((string) $row);
            }
            if ($number === '') {
                continue;
            }
            $numbers[] = $number;
            // 选号接口返回的 ext（若有）缓存 24h，提单时随 user_card 回传
            if ($ext !== null && $ext !== '' && $ext !== []) {
                Cache::store('file')->set($this->numberExtCacheKey($productCode, $number), $ext, 86400);
            }
        }
        return $numbers;
    }

    private function numberExtCacheKey(string $productCode, string $number): string
    {
        $scope = $this->channelId > 0 ? (string) $this->channelId : md5((string) $this->cred('agent_id'));
        return 'haoyi:ext:' . $scope . ':' . md5($productCode . '|' . $number);
    }

    // ------------------------------------------------------------------
    // 提单
    // ------------------------------------------------------------------

    public function submitOrder(array $order): array
    {
        $photos = is_array($order['photos'] ?? null) ? $order['photos'] : [];

        // 号易 provinceid 要的是它自己地址库的 id（如 2,3,4），不是国标编码。
        // 订单表已存省市区国标码，这里用 region-map 反查；缺失时按名称兜底。
        $provCode = (string) ($order['receiver_province_code'] ?? '');
        $cityCode = (string) ($order['receiver_city_code'] ?? '');
        $distCode = (string) ($order['receiver_district_code'] ?? '');
        if ($provCode === '') $provCode = $this->regionCode((string) $order['receiver_province']);
        if ($cityCode === '') $cityCode = $this->regionCode((string) $order['receiver_city']);
        if ($distCode === '') $distCode = $this->regionCode((string) $order['receiver_district']);

        $provinceIds = [];
        $pid = $this->haoyiIdByCode($provCode);
        if ($pid === '') {
            throw new ChannelHttpException('号易无法识别收货省份编码：' . (string) $order['receiver_province']);
        }
        $provinceIds[] = $pid;
        if ($cityCode !== '' && ($cid = $this->haoyiIdByCode($cityCode)) !== '') {
            $provinceIds[] = $cid;
        }
        if ($distCode !== '' && ($did = $this->haoyiIdByCode($distCode)) !== '') {
            $provinceIds[] = $did;
        }

        $body = [
            'ext_order_sn'    => (string) $order['api_order_id'],
            'username'        => (string) $order['receiver_name'],
            'card'            => (string) $order['receiver_idcard'],
            'moblie'          => (string) $order['receiver_phone'],
            'province'        => trim((string) $order['receiver_province'] . ' ' . $order['receiver_city'] . ' ' . $order['receiver_district']),
            'provinceid'      => implode(',', $provinceIds),
            'detailedAddress' => (string) $order['receiver_address'],
            'goods_id'        => (int) $order['product_code'],
        ];
        if (!empty($order['select_number'])) {
            $body['user_card'] = (string) $order['select_number'];
            // select_type=1 且 is_belonging_place=1 时上游要求号码归属省份
            $body['ownership'] = (string) $order['receiver_province'];

            // 选号接口返回的 ext（若有）必须随提单带回；优先取订单快照，其次读选号缓存
            $meta = is_array($order['number_meta'] ?? null) ? $order['number_meta'] : [];
            $ext = $meta['ext'] ?? null;
            if ($ext === null || $ext === '' || $ext === []) {
                $cached = Cache::store('file')->get(
                    $this->numberExtCacheKey((string) $order['product_code'], (string) $order['select_number'])
                );
                if ($cached !== null && $cached !== '' && $cached !== []) {
                    $ext = $cached;
                }
            }
            if (is_array($ext)) {
                $ext = json_encode($ext, JSON_UNESCAPED_UNICODE);
            }
            if ($ext !== null && $ext !== '') {
                $body['ext'] = (string) $ext;
            }
        }
        // 照片（上游要公网 URL）：face/id_back/zhenren 为三照，hand 为第四照（一证通查/公安码）
        if (!empty($photos['idcard_front'])) $body['face'] = (string) $photos['idcard_front'];
        if (!empty($photos['idcard_back']))  $body['id_back'] = (string) $photos['idcard_back'];
        if (!empty($photos['idcard_hand']))  $body['zhenren'] = (string) $photos['idcard_hand'];
        if (!empty($photos['photo4']))       $body['hand'] = (string) $photos['photo4'];

        try {
            $res = $this->apiPost(self::API_SUBMIT, $body);
            if ((int) ($res['code'] ?? 0) !== 1) {
                return [
                    'ok' => false, 'upstream_order_no' => null,
                    'error' => (string) ($res['msg'] ?? '提交失败'), 'raw' => $res,
                ];
            }
            // 文档字段是 order_sn，示例里出现过 oder_sn，两种都兼容
            $upstreamNo = (string) ($res['order_sn'] ?? $res['oder_sn'] ?? '');
            if ($upstreamNo === '') {
                $data = is_array($res['data'] ?? null) ? $res['data'] : [];
                $upstreamNo = (string) ($data['order_sn'] ?? $data['oder_sn'] ?? '');
            }
            return [
                'ok' => true,
                'upstream_order_no' => $upstreamNo,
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

        $up = isset($params['up_status']) && $params['up_status'] !== ''
            ? (int) $params['up_status'] : null;
        // 文档外的新状态不猜测，避免把订单改成错误状态
        if ($up === null || !isset(self::STATUS_MAP[$up])) {
            return null;
        }
        $mapped = self::STATUS_MAP[$up];

        // 结算状态：0未生成 1冻结中 2已返佣 4失败
        $settle = isset($params['commission']) && $params['commission'] !== ''
            ? (int) $params['commission'] : null;

        $firstRecharge = isset($params['first_recharge']) && $params['first_recharge'] !== ''
            ? (float) $params['first_recharge'] : null;
        $activated = $up === 8;

        // 失败/取消才写异常原因；成功回调里的 mark 可能只是备注
        $reason = '';
        if (in_array($up, [6, 10], true)) {
            $reason = trim((string) ($params['mark'] ?? $params['cancel_msg'] ?? ''));
        }

        return [
            'api_order_id'          => $extNo,
            'channel_order_no'      => (string) ($params['order_sn'] ?? '') ?: null,
            'status'                => $mapped['local'],
            'upstream_order_status' => $up,
            'upstream_status_name'  => $mapped['label'],
            'number_status'         => $activated
                ? (($firstRecharge !== null && $firstRecharge > 0) ? 3 : 2) : null,
            'active_status'         => $activated ? 2 : null,
            'charge_status'         => ($firstRecharge !== null && $firstRecharge > 0) ? 2 : null,
            'financial_status'      => match ($settle) {
                0, 1 => 1, 2 => 2, 4 => 4, default => null,
            },
            'financial_reason'      => (string) ($params['commission_msg'] ?? '') ?: null,
            'express'               => (string) ($params['express_name'] ?? '') ?: null,
            'express_no'            => (string) ($params['express_sn'] ?? '') ?: null,
            'select_number'         => (string) ($params['number'] ?? '') ?: null,
            'iccid'                 => null,
            'activation_time'       => $this->parseTime($params['activated_at'] ?? null),
            'recharge_amount'       => $firstRecharge,
            'reject_reason'         => $reason ?: null,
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
        // 签名不包含 sign 自身，否则永远对不上
        $calc = $params;
        unset($calc['sign']);
        return hash_equals($this->sign($calc), strtolower($sign));
    }

    public function parseProductCallback(array $params): ?array
    {
        return null;
    }

    /**
     * 补传照片（仅 up_status=5/11 待证件上传可用）
     *
     * 文档：POST /api/distribution/order/re_upload
     * order_sn 传上游订单号（orders.channel_order_no），不是我们的 ext_order_sn。
     */
    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw new ChannelHttpException('号易补传照片缺少上游订单号');
        }
        $body = ['order_sn' => $orderNumber];
        if (!empty($photos['idcard_front'])) $body['face'] = (string) $photos['idcard_front'];
        if (!empty($photos['idcard_back']))  $body['id_back'] = (string) $photos['idcard_back'];
        if (!empty($photos['idcard_hand']))  $body['zhenren'] = (string) $photos['idcard_hand'];
        if (!empty($photos['photo4']))       $body['hand'] = (string) $photos['photo4'];

        foreach (['face', 'id_back', 'zhenren'] as $required) {
            if (empty($body[$required])) {
                throw new ChannelHttpException('号易补传照片要求三照齐全（人像面/国徽面/手持）');
            }
        }

        $res = $this->apiPost(self::API_REUPLOAD, $body);
        if ((int) ($res['code'] ?? 0) !== 1) {
            throw new ChannelHttpException('照片补传失败: ' . (string) ($res['msg'] ?? '未知错误'));
        }
        return true;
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
