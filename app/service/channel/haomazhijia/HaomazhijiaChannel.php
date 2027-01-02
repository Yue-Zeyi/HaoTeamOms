<?php
declare(strict_types=1);

namespace app\service\channel\haomazhijia;

use app\service\channel\AbstractChannel;
use app\service\channel\ChannelInterface;
use app\service\http\ChannelHttpException;
use app\service\http\HttpFactory;
use app\service\Region;
use GuzzleHttp\Exception\GuzzleException;
use think\facade\Cache;
use think\facade\Db;

/**
 * 号码之家（api.haoma.cn）宽带适配器
 *
 * 文档：https://s.apifox.cn/c6e37bf2-d097-4aa9-a893-a87d17e7edd0
 *
 * - 鉴权：app_id + app_secret 换 access_token（有效期约 2 小时），后续接口用 query 参数 access_token
 * - 商品：上架宽带套餐列表（分页 max 20，每公司 10 次/分钟）
 * - 下单：multipart/form-data，订单号通过 partnerOrderCode 传系统订单号
 * - 回调：订单状态、商品上下架推送（JSON POST，无签名）
 * - 无选号、无查单、无照片上传
 */
class HaomazhijiaChannel extends AbstractChannel
{
    private const API_TOKEN    = '/oauth/access_token';
    private const API_LAN_LIST = '/product/api/item/lan/pageList';
    private const API_ORDER    = '/order/api/public/lan/order/v2';

    private const CACHE_TTL = 300;
    private const RAW_CACHE_TTL = 86400;

    private const OPERATOR_MAP = [
        'yd' => 'mobile',
        'lt' => 'unicom',
        'dx' => 'telecom',
        'gd' => 'broadcast',
    ];

    private const LAN_TYPE_MAP = [
        '000001' => '单宽',
        '000002' => '融合',
        '000003' => '权益宽带',
        '000005' => '企业宽带',
    ];

    /** 上游订单状态 → 本地状态 */
    private const ORDER_STATUS_MAP = [
        '0003' => ['local' => 2, 'label' => '下单成功'],
        '0000' => ['local' => 3, 'label' => '竣工'],
        '0001' => ['local' => 4, 'label' => '下单失败'],
        '0002' => ['local' => 4, 'label' => '订单失败'],
        '0004' => ['local' => 4, 'label' => '审核失败'],
    ];

    public static function capabilities(): array
    {
        $caps = parent::capabilities();
        return array_replace($caps, [
            self::CAP_CATALOG          => true,
            self::CAP_PRODUCT_SYNC     => true,
            self::CAP_SUBMIT           => true,
            self::CAP_CALLBACK_ORDER   => true,
            self::CAP_CALLBACK_PRODUCT => true,
            'callback_ack'             => 'JSON_EMPTY', // HTTP 200 {}
            'callback_ping_ack'        => '',
            'photos_mode'              => 'url',
            'query_batch'              => 0,
        ]);
    }

    public static function credentialsSchema(): array
    {
        return [
            [
                'key' => 'app_id', 'label' => '开发者ID app_id', 'type' => 'text',
                'required' => true, 'secret' => false,
                'hint' => '号码之家开放平台分配的开发者 ID',
            ],
            [
                'key' => 'app_secret', 'label' => '开发者密码 app_secret', 'type' => 'password',
                'required' => true, 'secret' => true,
                'hint' => '号码之家开放平台分配的开发者密码',
            ],
            [
                'key' => 'source', 'label' => '渠道编码 source', 'type' => 'text',
                'required' => true, 'secret' => false,
                'hint' => '上游分配的固定渠道编码，下单与订单回调都会使用',
            ],
            [
                'key' => 'base_url', 'label' => '接口地址', 'type' => 'url',
                'required' => false, 'secret' => false,
                'default' => 'https://api.haoma.cn',
            ],
        ];
    }

    public static function adapterName(): string
    {
        return '号码之家';
    }

    public static function adapterDescription(): string
    {
        return '宽带直连：app_id + app_secret + 渠道编码；支持宽带商品、下单、订单回调与商品上下架回调，无查单/选号/照片接口';
    }

    /** detailsAtlas 里的背景图（beijingtu / 中文「背景」）是页面底色，不是详情内容，导入时跳过 */
    public static function isBackgroundImageUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }
        $clean = (string) (preg_split('/[?#]/', $url, 2)[0] ?? $url);
        // 不用 parse_url：含未编码中文的 URL 会被它截断成乱码，导致无法识别「背景」
        if (preg_match('#^[a-z][a-z0-9+.-]*://[^/]*(/.*)?$#i', $clean, $m)) {
            $path = $m[1] ?? '';
        } else {
            $path = $clean;
        }
        $path = rawurldecode($path);
        return stripos($path, 'beijingtu') !== false || str_contains($path, '背景');
    }

    protected static function defaultBaseUrl(): string
    {
        return 'https://api.haoma.cn';
    }

    // ------------------------------------------------------------------
    // 鉴权 / HTTP
    // ------------------------------------------------------------------

    private function tokenCacheKey(): string
    {
        return 'haomazhijia:token:' . $this->channelId;
    }

    private function accessToken(bool $refresh = false): string
    {
        $key = $this->tokenCacheKey();
        if (!$refresh) {
            $cached = Cache::store('file')->get($key);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $appId  = trim((string) $this->cred('app_id'));
        $secret = trim((string) $this->cred('app_secret'));
        if ($appId === '' || $secret === '') {
            throw new ChannelHttpException('号码之家未配置 app_id / app_secret');
        }

        $res = $this->request(self::API_TOKEN, [
            'app_id'     => $appId,
            'app_secret' => $secret,
            'grant_type' => 'client_credential',
        ], false);
        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        $token = trim((string) ($data['access_token'] ?? ''));
        if (($res['result'] ?? false) !== true || strtoupper((string) ($res['code'] ?? '')) !== 'OK' || $token === '') {
            throw new ChannelHttpException('号码之家获取授权失败: ' . self::errorMessage($res));
        }
        $ttl = max(60, (int) ($data['expires_in'] ?? 7200) - 120);
        Cache::store('file')->set($key, $token, $ttl);
        return $token;
    }

    /**
     * 统一请求：JSON POST 或 multipart POST，自动带 access_token 并记录日志
     *
     * @param array $payload JSON 数组或 multipart 字段 map
     * @return array 上游 JSON 响应
     */
    private function request(string $path, array $payload, bool $withToken = true, bool $multipart = false): array
    {
        $url = $this->baseUrl() . $path;
        if ($withToken) {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'access_token=' . rawurlencode($this->accessToken());
        }

        $t0 = microtime(true);
        try {
            $options = ['timeout' => 25, 'headers' => ['Accept' => 'application/json']];
            if ($multipart) {
                $parts = [];
                foreach ($payload as $name => $value) {
                    if ($value === null) {
                        continue;
                    }
                    $parts[] = ['name' => (string) $name, 'contents' => (string) $value];
                }
                $options['multipart'] = $parts;
            } else {
                $options['json'] = $payload;
            }
            $resp = HttpFactory::client()->post($url, $options);
        } catch (GuzzleException $e) {
            $costMs = (int) round((microtime(true) - $t0) * 1000);
            $this->logOutbound($path, $payload, [
                'http_code' => -1, 'body' => $e->getMessage(), 'cost_ms' => $costMs,
            ]);
            throw new ChannelHttpException('号码之家请求失败: ' . $e->getMessage());
        }

        $costMs   = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = $resp->getStatusCode();
        $raw      = (string) $resp->getBody();
        $this->logOutbound($path, $payload, [
            'http_code' => $httpCode, 'body' => $raw, 'cost_ms' => $costMs,
        ]);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new ChannelHttpException('号码之家响应非 JSON: ' . mb_substr($raw, 0, 200));
        }
        return $decoded;
    }

    private static function errorMessage(array $res): string
    {
        $msg = trim((string) ($res['msg'] ?? $res['message'] ?? ''));
        $code = trim((string) ($res['code'] ?? ''));
        if ($msg === '' && $code !== '' && strtoupper($code) !== 'OK') {
            $msg = $code;
        }
        return $msg;
    }

    private static function isOk(array $res): bool
    {
        return ($res['result'] ?? false) === true
            && (!isset($res['code']) || strtoupper((string) $res['code']) === 'OK');
    }

    // ------------------------------------------------------------------
    // 商品
    // ------------------------------------------------------------------

    /**
     * 请求一页宽带套餐（统一校验、限频与页缓存）
     *
     * 同一页 5 分钟内重复读取直接走缓存，不再消耗上游 10 次/分钟额度。
     *
     * @return array{list:array,total:int}
     */
    private function apiListPage(array $body): array
    {
        $cacheKey = $this->pageCacheKey($body);
        $cached = Cache::store('file')->get($cacheKey);
        if (is_array($cached) && isset($cached['list'], $cached['total'])) {
            return $cached;
        }

        $this->throttle('lan_list:' . $this->channelId, 10, 60);
        $res = $this->request(self::API_LAN_LIST, $body);
        if (!self::isOk($res)) {
            throw new ChannelHttpException('查询号码之家宽带套餐失败: ' . (self::errorMessage($res) ?: '未知错误'));
        }
        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        $list = is_array($data['list'] ?? null) ? $data['list'] : [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            // 最近拉取过的商品原始行缓存 24 小时：点击导入/同步任务后续查找时直接命中，不再为单个编码重新翻页
            foreach (['itemCode', 'contractId'] as $key) {
                $code = trim((string) ($row[$key] ?? ''));
                if ($code !== '') {
                    Cache::store('file')->set($this->rawCacheKey($code), $row, self::RAW_CACHE_TTL);
                }
            }
        }
        $out = ['list' => $list, 'total' => max(0, (int) ($data['pageCount'] ?? count($list)))];
        Cache::store('file')->set($cacheKey, $out, self::CACHE_TTL);
        return $out;
    }

    private function pageCacheKey(array $body): string
    {
        ksort($body);
        return 'haomazhijia:page:' . $this->channelId . ':' . md5(json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    private function rawCacheKey(string $code): string
    {
        return 'haomazhijia:raw:' . $this->channelId . ':' . $code;
    }

    private function catalogAll(): array
    {
        $key = 'haomazhijia:catalog:' . $this->channelId;
        $cached = Cache::store('file')->get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $all = [];
        $page = 1;
        $pageSize = 20;
        $pages = 1;

        do {
            $res = $this->apiListPage(['index' => $page, 'pageSize' => $pageSize]);
            $list = $res['list'];
            if ($page === 1) {
                $pages = max(1, (int) ceil($res['total'] / $pageSize));
            }
            foreach ($list as $row) {
                if (is_array($row)) {
                    $all[] = $row;
                }
            }
            if ($list === []) {
                break;
            }
            $page++;
        } while ($page <= $pages);

        Cache::store('file')->set($key, $all, self::CACHE_TTL);
        return $all;
    }

    /** 按商品编码找原始行：优先原始行缓存，其次按 contractId 精确查，最后才翻页查找 */
    private function findProductByCode(string $productNumber): ?array
    {
        $cached = Cache::store('file')->get($this->rawCacheKey($productNumber));
        if (is_array($cached)) {
            return $cached;
        }

        if (ctype_digit($productNumber)) {
            try {
                $res = $this->apiListPage(['index' => 1, 'pageSize' => 20, 'contractId' => (int) $productNumber]);
                foreach ($res['list'] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    if ((string) ($row['itemCode'] ?? '') === $productNumber
                        || (string) ($row['contractId'] ?? '') === $productNumber) {
                        return $row;
                    }
                }
            } catch (ChannelHttpException $e) {
                // 精确查询失败时继续走原始行缓存/翻页兜底，不让整个导入直接失败
            }
        }

        // 本地已有该编码的商品：用已保存的 upstream_contract_id 精确查单条，避免翻全量页
        try {
            $contractId = Db::name('products')
                ->where('channel_id', $this->channelId)
                ->where('channel_product_code', $productNumber)
                ->value('upstream_contract_id');
            $contractId = trim((string) ($contractId ?? ''));
            if ($contractId !== '' && ctype_digit($contractId)) {
                $res = $this->apiListPage(['index' => 1, 'pageSize' => 20, 'contractId' => (int) $contractId]);
                foreach ($res['list'] as $row) {
                    if (is_array($row) && (string) ($row['itemCode'] ?? '') === $productNumber) {
                        return $row;
                    }
                }
            }
        } catch (\Throwable) {
            // 继续兜底翻页
        }

        // 非数字编码无法按 contractId 查询时逐页查找；已看过的页走缓存
        // 不再硬截断前 10 页：由限频异常向调用方抛出，等待下一次请求继续（已看页有缓存）
        $pageSize = 20;
        $page = 1;
        $pages = 1;
        do {
            $res = $this->apiListPage(['index' => $page, 'pageSize' => $pageSize]);
            if ($page === 1) {
                $pages = max(1, (int) ceil($res['total'] / $pageSize));
            }
            foreach ($res['list'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if ((string) ($row['itemCode'] ?? '') === $productNumber
                    || (string) ($row['contractId'] ?? '') === $productNumber) {
                    return $row;
                }
            }
            $page++;
        } while ($page <= $pages && $page <= 1000);

        return null;
    }

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        $page = max(1, $page);
        $pageSize = min(20, max(1, $pageSize));
        $productNumber = trim((string) ($filters['productNumber'] ?? ''));
        $keyword = trim((string) ($filters['keyword'] ?? ''));

        // 单个商品导入：优先命中最近页面抓到过的原始行，避免再整库翻页触发限频
        if ($productNumber !== '') {
            $row = $this->findProductByCode($productNumber);
            return $row !== null
                ? ['list' => [$row], 'total' => 1]
                : ['list' => [], 'total' => 0];
        }

        // 无搜索词时只请求当前页：用户翻到第几页才拉第几页
        if ($keyword === '') {
            $body = ['index' => $page, 'pageSize' => $pageSize];
            $opLocal = trim((string) ($filters['operator'] ?? ''));
            $opUpstream = array_search($opLocal, self::OPERATOR_MAP, true);
            if (is_string($opUpstream)) {
                $body['operator'] = $opUpstream;
            }
            $res = $this->apiListPage($body);
            return ['list' => $res['list'], 'total' => $res['total']];
        }

        // 关键词搜索：上游接口没有 keywords，拉取带缓存的商品目录后本地过滤
        $rows = $this->catalogAll();
        $rows = self::filterProductRows($rows, $filters, fn ($r) => $this->normalizeProduct($r));

        $total = count($rows);
        $offset = max(0, ($page - 1) * $pageSize);
        return [
            'list'  => array_slice($rows, $offset, $pageSize),
            'total' => $total,
        ];
    }

    /** 主动查询在售商品编码（商品目录对账） */
    public function productCodesOnSale(): array
    {
        $codes = [];
        $page = 1;
        $pages = 1;
        do {
            $res = $this->apiListPage(['index' => $page, 'pageSize' => 20]);
            if ($page === 1) {
                $pages = max(1, (int) ceil($res['total'] / 20));
            }
            foreach ($res['list'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $code = trim((string) ($row['itemCode'] ?? ''));
                if ($code !== '') {
                    $codes[$code] = true;
                }
            }
            if ($res['list'] === [] || $page >= $pages || $page >= 1000) {
                break;
            }
            $page++;
        } while (true);
        return array_keys($codes);
    }

    public function normalizeProduct(array $raw): array
    {
        $itemCode = trim((string) ($raw['itemCode'] ?? ''));
        $lanType  = trim((string) ($raw['lanType'] ?? ''));
        $operatorRaw = strtolower(trim((string) ($raw['operator'] ?? '')));
        $operator = self::OPERATOR_MAP[$operatorRaw] ?? null;
        $isConverged = $lanType === '000002' ? 1 : 0;

        $span = trim((string) ($raw['span'] ?? ''));
        if ($span !== '' && !preg_match('/[A-Za-z]$/', $span)) {
            $span .= 'M';
        }
        $paymentModel = (int) ($raw['paymentModel'] ?? 0) === 1 ? 1 : 0;
        $priceRaw = $raw['price'] ?? null;
        $price = ($priceRaw !== null && $priceRaw !== '' && is_numeric($priceRaw)) ? (float) $priceRaw : null;
        $priceText = $price !== null ? rtrim(rtrim(number_format($price, 2, '.', ''), '0'), '.') : '';

        $title = trim((string) ($raw['contractName'] ?? ''));
        if ($title === '') {
            $title = $itemCode;
        }

        $subtitleParts = [];
        if ($span !== '') {
            $subtitleParts[] = $span;
        }
        if ($priceText !== '') {
            $subtitleParts[] = $priceText . ($paymentModel === 1 ? '元/年' : '元/月');
        }

        $voice = trim((string) ($raw['packageInCall'] ?? ''));
        if ($voice !== '' && is_numeric($voice)) {
            $voice .= '分钟';
        }
        $data = $isConverged ? (trim((string) ($raw['packageInData'] ?? '')) ?: null) : null;

        $contract = trim((string) ($raw['lowInLine'] ?? ''));
        if ($contract !== '' && ctype_digit($contract)) {
            $contract .= '个月';
        }

        $extraParts = [];
        if (isset(self::LAN_TYPE_MAP[$lanType]) && !in_array($lanType, ['000001', '000002'], true)) {
            $extraParts[] = self::LAN_TYPE_MAP[$lanType];
        }
        $extra = mb_substr(implode(' · ', $extraParts), 0, 100);
        $upSpeed = trim((string) ($raw['upSpeed'] ?? ''));
        if ($upSpeed !== '' && is_numeric($upSpeed)) {
            $upSpeed .= 'M';
        }
        $installCostRaw = $raw['installCost'] ?? null;
        $installCost = ($installCostRaw !== null && $installCostRaw !== '' && is_numeric($installCostRaw) && (float) $installCostRaw > 0)
            ? (float) $installCostRaw : null;
        $delivery = trim((string) ($raw['deliveryMethod'] ?? ''));

        $images = [];
        $atlas = $raw['detailsAtlas'] ?? [];
        if (is_array($atlas)) {
            foreach ($atlas as $url) {
                $url = trim((string) $url);
                if ($url === '' || self::isBackgroundImageUrl($url)) {
                    continue;
                }
                $images[] = '<p><img src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" alt=""></p>';
            }
        }

        $commissionRaw = $raw['commission'] ?? null;
        $commission = ($commissionRaw !== null && $commissionRaw !== '' && is_numeric($commissionRaw))
            ? (float) $commissionRaw : null;
        $commissionDesc = trim((string) ($raw['commissionDesc'] ?? ''));

        return [
            'channel_product_code' => $itemCode,
            'upstream_contract_id' => isset($raw['contractId']) && $raw['contractId'] !== ''
                ? (string) $raw['contractId'] : null,
            'product_type'         => 'broadband',
            'title'                => $title,
            'subtitle'             => mb_substr(implode(' · ', $subtitleParts), 0, 200),
            'operator'             => $operator,
            'cover_img'            => trim((string) ($raw['itemMainImg'] ?? '')),
            'detail_content'       => $images !== [] ? implode('', $images) : null,
            'monthly_fee'          => $price,
            'broadband_payment_model' => $paymentModel,
            'is_converged'         => $isConverged,
            'data_general'         => $data,
            'data_directional'     => null,
            'voice_minutes'        => $voice !== '' ? $voice : null,
            'broadband_rate'       => $span !== '' ? $span : null,
            'broadband_up_rate'    => $upSpeed !== '' ? $upSpeed : null,
            'broadband_extra'      => $extra !== '' ? $extra : null,
            'broadband_install_cost' => $installCost,
            'contract_period'      => $contract !== '' ? $contract : null,
            'rebate_type'          => null,
            'upstream_commission'  => $commission,
            'settlement_note'      => $commissionDesc !== '' ? mb_substr($commissionDesc, 0, 255) : null,
            'location_desc'        => null,
            'delivery_method'      => $delivery !== '' ? $delivery : '上门安装',
            'service_regions'      => self::mapServiceRegions($raw),
            'need_select_number'   => 0,
            'need_sms_code'        => 0,
            'need_idcard_photos'   => 0,
            'need_photo4'          => 0,
            'photo4_title'         => null,
            'photo4_prompt'        => null,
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
    // 地区映射
    // ------------------------------------------------------------------

    private static function regionMap(): array
    {
        static $map = null;
        if ($map === null) {
            $file = __DIR__ . '/region-map.php';
            $map = is_file($file) ? (array) (include $file) : [];
        }
        return $map;
    }

    /**
     * 号码之家 cityCodes → 本地 service_regions
     *
     * cityCodes 可能是省码 + 市码混合（样例 8440000,5180000 = 广东省 + 深圳市）。
     * 上游常同时返回父级省码和实际限制的市码，此时以**更细的市码**为准；
     * 只有该省没有出现任何市码时，省码才表示整省可发。
     * 000000 表示全国可发，返回 null。
     */
    public static function mapServiceRegions(array $raw): ?array
    {
        $codesRaw = trim((string) ($raw['cityCodes'] ?? ''));
        if ($codesRaw === '') {
            return null;
        }
        $codes = array_values(array_filter(array_map('trim', explode(',', $codesRaw)), static fn ($v) => $v !== ''));
        if ($codes === [] || in_array('000000', $codes, true)) {
            return null;
        }

        $map = self::regionMap();
        $provinceCodes = $map['province_codes'] ?? [];
        $cityCodes = $map['city_codes'] ?? [];

        $explicitCities = [];  // 省码 => [市码 => true]
        $wholeProvinces = [];  // 省码 => true

        foreach ($codes as $code) {
            if (isset($cityCodes[$code])) {
                [$provCode, $cityCode] = $cityCodes[$code];
                $provCode = (string) $provCode;
                $cityCode = (string) $cityCode;
                $explicitCities[$provCode][$cityCode] = true;
                continue;
            }
            if (isset($provinceCodes[$code])) {
                $wholeProvinces[(string) $provinceCodes[$code]] = true;
            }
        }

        $out = [];
        // 先落市码：同一省份只要出现市码，就不能再扩成整省
        foreach ($explicitCities as $provCode => $cities) {
            $out[(string) $provCode] = array_map('strval', array_keys($cities));
        }
        foreach (array_keys($wholeProvinces) as $provCode) {
            if (!isset($out[$provCode])) {
                $out[(string) $provCode] = [];
            }
        }

        return $out !== [] ? $out : null;
    }

    private function provinceNameForOrder(array $order): string
    {
        $map = self::regionMap();
        $provinceNames = $map['province_names'] ?? [];
        $code = trim((string) ($order['receiver_province_code'] ?? ''));
        if ($code !== '' && isset($provinceNames[$code])) {
            return (string) $provinceNames[$code];
        }
        $name = trim((string) ($order['receiver_province'] ?? ''));
        return Region::shortName($name);
    }

    private function cityNameForOrder(array $order): string
    {
        $map = self::regionMap();
        $districtCity = $map['district_city_names'] ?? [];
        $cityNames = $map['city_names'] ?? [];

        $districtCode = trim((string) ($order['receiver_district_code'] ?? ''));
        if ($districtCode !== '' && isset($districtCity[$districtCode])) {
            return (string) $districtCity[$districtCode];
        }
        $cityCode = trim((string) ($order['receiver_city_code'] ?? ''));
        if ($cityCode !== '' && isset($cityNames[$cityCode])) {
            return (string) $cityNames[$cityCode];
        }
        $cityName = trim((string) ($order['receiver_city'] ?? ''));
        if (str_contains($cityName, '直辖县级行政区划')) {
            $district = trim((string) ($order['receiver_district'] ?? ''));
            return self::shortPlaceName($district);
        }
        return self::shortPlaceName($cityName);
    }

    private static function shortPlaceName(string $name): string
    {
        $name = trim($name);
        $s = preg_replace('/(省|市|自治区|壮族自治区|回族自治区|维吾尔自治区|特别行政区|自治州|地区|盟|林区)+$/u', '', $name);
        return ($s !== null && $s !== '') ? (string) $s : $name;
    }

    // ------------------------------------------------------------------
    // 下单
    // ------------------------------------------------------------------

    public function submitOrder(array $order): array
    {
        $itemCode = trim((string) ($order['product_code'] ?? ''));
        $source = trim((string) $this->cred('source'));
        if ($itemCode === '') {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '缺少上游商品编码 itemCode', 'raw' => null];
        }
        if ($source === '') {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '号码之家未配置渠道编码 source', 'raw' => null];
        }

        $body = [
            'itemCode'         => $itemCode,
            'source'           => $source,
            'customerName'     => trim((string) ($order['receiver_name'] ?? '')),
            'idCard'           => strtoupper(trim((string) ($order['receiver_idcard'] ?? ''))),
            'phoneNumber'      => trim((string) ($order['receiver_phone'] ?? '')),
            'address'          => trim((string) ($order['receiver_address'] ?? '')),
            'operator'         => 'lt', // 文档固定值
            'provinceName'     => $this->provinceNameForOrder($order),
            'cityName'         => $this->cityNameForOrder($order),
            'countyName'       => trim((string) ($order['receiver_district'] ?? '')),
            'partnerOrderCode' => trim((string) ($order['api_order_id'] ?? '')),
        ];

        try {
            $res = $this->request(self::API_ORDER, $body, true, true);
            $data = is_array($res['data'] ?? null) ? $res['data'] : [];
            $orderResult = $data['orderResult'] ?? null;
            if (($res['result'] ?? false) !== true || $orderResult !== true) {
                $msg = trim((string) ($data['errorMsg'] ?? ''));
                if ($msg === '') {
                    $msg = self::errorMessage($res);
                }
                return [
                    'ok' => false,
                    'upstream_order_no' => null,
                    'error' => $msg !== '' ? $msg : '号码之家下单失败',
                    'raw' => $res,
                ];
            }
            $upstreamNo = trim((string) ($data['orderLanDetailCode'] ?? ''));
            if ($upstreamNo === '') {
                $upstreamNo = trim((string) ($data['orderSummaryCode'] ?? ''));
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

    public function queryOrders(array $apiOrderIds): array
    {
        return []; // 号码之家未提供订单查询接口
    }

    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        return false; // 宽带下单不要求上传照片
    }

    // ------------------------------------------------------------------
    // 回调
    // ------------------------------------------------------------------

    public function parseOrderCallback(array $params): ?array
    {
        $partnerOrderCode = trim((string) ($params['partnerOrderCode'] ?? ''));
        $itemCode = trim((string) ($params['itemCode'] ?? ''));
        $notifyStatus = trim((string) ($params['notifyStatus'] ?? ''));
        $sourceCode = trim((string) ($params['sourceCode'] ?? ''));
        if ($partnerOrderCode === '' || $itemCode === '' || $notifyStatus === '') {
            return null;
        }

        $source = trim((string) $this->cred('source'));
        if ($source === '' || !hash_equals($source, $sourceCode)) {
            return null;
        }
        $mapped = self::ORDER_STATUS_MAP[$notifyStatus] ?? null;
        if ($mapped === null) {
            return null; // 未知状态不猜测，避免误改订单
        }

        $local = (int) $mapped['local'];
        $remark = trim((string) ($params['remark'] ?? ''));
        $failed = $local === 4;
        $completed = $notifyStatus === '0000';

        return [
            'api_order_id'          => $partnerOrderCode,
            'channel_order_no'      => trim((string) ($params['hmOrderCode'] ?? '')),
            'status'                => $local,
            'upstream_order_status' => $notifyStatus,
            'upstream_status_name'  => (string) $mapped['label'],
            'ship_status'           => $completed ? 2 : null,
            'active_status'         => $completed ? 2 : null,
            'reject_reason'         => $failed && $remark !== '' ? $remark : null,
            'remark'                => $remark !== '' ? $remark : null,
            '_operator_order_id'    => trim((string) ($params['operatorOrderId'] ?? '')),
            '_item_code'            => $itemCode,
            '_phone_number'         => trim((string) ($params['phoneNumber'] ?? '')),
            '_settle_order_label'   => $params['settleOrderLabel'] ?? null,
            '_effective_notify_flag' => $params['effectiveNotifyFlag'] ?? null,
        ];
    }

    public function parseProductCallback(array $params): ?array
    {
        $itemCode = trim((string) ($params['itemCode'] ?? ''));
        if ($itemCode === '' || !isset($params['notifyStatus']) || $params['notifyStatus'] === '') {
            return null;
        }
        $status = (int) $params['notifyStatus'];
        if (!in_array($status, [0, 1], true)) {
            return null;
        }
        return [
            'channel_product_code' => $itemCode,
            'upstream_status'      => $status === 0 ? 2 : 1,
        ];
    }

    public function verifyApiKey(string $apiKey): bool
    {
        $secret = (string) $this->cred('app_secret');
        return $secret !== '' && hash_equals($secret, $apiKey);
    }
}
