<?php
declare(strict_types=1);

namespace app\service\channel\guangmeng;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;
use app\service\http\HttpFactory;
use app\service\Region;
use app\service\storage\PhotoAsset;
use GuzzleHttp\Exception\GuzzleException;
use think\facade\Cache;

/**
 * 广梦云 V2.0（代理商开放能力）适配器 —— 号卡/宽带业务
 *
 * 对接凭证：app_id（应用ID）+ api_key（API密钥）+ base_url（代理后台域名，去掉 /admin）+ promo_code
 * 鉴权：Header 传 appID / apiVersion / traceID / timestamp / sign
 *   sign = md5(appID + apiVersion + traceID + timestamp + API密钥)
 * 应答：HTTP 200 且 code=0 为成功
 * 回调：提交订单时传 callbackUrl，状态变化主动推送；应答 HTTP 200，失败重试 2 次（2h/4h）
 *
 * 注意：商品 code 实际为空，唯一标识用 id；照片必须先上传到 /openapi/hk/uploadCert
 * 拿到 fileUrl 再填 frontImage/backImage/headImage/customImage1。
 *
 * 文档：https://s.apifox.cn/1cad9662-1cd9-48af-9649-cd23d7c9be7a
 */
class GuangmengChannel extends AbstractChannel
{
    public static function capabilities(): array
    {
        $caps = parent::capabilities();
        return array_replace($caps, [
            self::CAP_CATALOG             => true,
            self::CAP_PRODUCT_SYNC        => true,
            self::CAP_NUMBERS             => true,
            self::CAP_SUBMIT              => true,
            self::CAP_SUBMIT_CALLBACK_URL => true,
            self::CAP_CALLBACK_ORDER      => true,
            self::CAP_QUERY               => true,
            self::CAP_PHOTOS_RESEND       => true,
            self::CAP_PHOTOS_UPLOAD       => true,
            self::CAP_PHOTOS_INLINE       => true,
            'query_batch'  => 10,
            'callback_ack' => 'HTTP200',
            'photos_mode'  => 'multipart',
        ]);
    }

    private const API_VERSION = '2.0.0';

    private const API_GOODS_LIST     = '/openapi/goods/list';
    private const API_GOODS_DETAIL   = '/openapi/goods/details';
    private const API_NUMBERS        = '/openapi/base/selectNumber';
    private const API_ORDER_APPLY    = '/openapi/order/apply';
    private const API_ORDER_QUERY    = '/openapi/order/search';
    private const API_RESEND_PHOTOS  = '/openapi/base/uploadCert';
    private const API_UPLOAD_STATIC  = '/openapi/hk/uploadCert';
    private const API_SEND_SMS       = '/openapi/base/sendCode';

    /**
     * 上游订单状态码 → 本地主状态 + 并行状态
     * 1初步审核 2审核中 4已发货 5已激活 6已签收 → 已提交(2)
     * 3审核失败 9998无效废单 → 订单失败(4)
     * 7待上传证件 8证件审核中 11客服外呼 13待发货 15已取消 16停销户 17已拒签 18激活未首充 999待受理 9999未知 → 保持/异常
     */
    public const STATUS_MAP = [
        1    => ['local' => 2, 'label' => '初步审核',   'ship' => null],
        2    => ['local' => 2, 'label' => '审核中',     'ship' => null],
        3    => ['local' => 4, 'label' => '审核失败',   'ship' => null],
        4    => ['local' => 2, 'label' => '已发货',     'ship' => 2],
        5    => ['local' => 2, 'label' => '已激活',     'ship' => 2],
        6    => ['local' => 2, 'label' => '已签收',     'ship' => 3],
        7    => ['local' => 2, 'label' => '待上传证件', 'ship' => null],
        8    => ['local' => 2, 'label' => '证件审核中', 'ship' => null],
        10   => ['local' => 2, 'label' => '待激活',     'ship' => 2],
        11   => ['local' => 2, 'label' => '客服外呼',   'ship' => null],
        13   => ['local' => 2, 'label' => '待发货',     'ship' => null],
        15   => ['local' => 4, 'label' => '已取消',     'ship' => null],
        16   => ['local' => 4, 'label' => '停销户',     'ship' => null],
        17   => ['local' => 4, 'label' => '已拒签',     'ship' => null],
        18   => ['local' => 2, 'label' => '激活未首充', 'ship' => 2],
        999  => ['local' => 2, 'label' => '待受理',     'ship' => null],
        9998 => ['local' => 4, 'label' => '无效废单',   'ship' => null],
        9999 => ['local' => 2, 'label' => '未知状态',   'ship' => null],
    ];

    /** 上游 settleMode → 本地 rebate_type（1月返 2秒返） */
    private const SETTLE_MAP = [
        '1' => 2, // 日结秒返
        '2' => 1, // 次月返佣
        '3' => 1, // 月月返佣
        '4' => 2, // 下单即返
    ];

    /** 需要用户选号的模式：1全国归属地 2固定归属地 3收货归属地 5省内自选（4 省内随机不算） */
    private const SELECT_NUMBER_MODES = [1, 2, 3, 5];

    /** operatorType → 本地运营商 */
    private const OPERATOR_MAP = [
        1 => 'mobile', 2 => 'unicom', 3 => 'telecom', 4 => 'broadcast',
    ];

    // ------------------------------------------------------------------
    // 凭证声明
    // ------------------------------------------------------------------

    public static function credentialsSchema(): array
    {
        return [
            [
                'key' => 'app_id', 'label' => '应用ID appID', 'type' => 'text',
                'required' => true, 'secret' => false,
                'hint' => '代理后台【系统设置】-【个人设置】-【开放API对接】获取',
            ],
            [
                'key' => 'api_key', 'label' => 'API密钥', 'type' => 'password',
                'required' => true, 'secret' => true,
                'hint' => '同上页面获取，用于生成 sign 签名',
            ],
            [
                'key' => 'base_url', 'label' => '对接地址', 'type' => 'url',
                'required' => true, 'secret' => false,
                'hint' => '代理后台地址去掉 /admin，如 https://xxx.cn',
            ],
            [
                'key' => 'promo_code', 'label' => '渠道推广码 promoCode', 'type' => 'text',
                'required' => true, 'secret' => false,
                'hint' => '后台销售渠道编码，每个账户不同；提单/选号必带，不能沿用默认 1',
            ],
        ];
    }

    public static function adapterName(): string
    {
        return '广梦云 V2.0';
    }

    public static function adapterDescription(): string
    {
        return '凭证为 appID + API密钥 + 对接地址 + 渠道推广码（MD5 签名，Header 鉴权）';
    }

    // ------------------------------------------------------------------
    // 鉴权
    // ------------------------------------------------------------------

    /** 渠道推广码（每个账户不同，不能默认 1） */
    private function promoCode(): string
    {
        $code = trim((string) $this->cred('promo_code'));
        if ($code === '') {
            throw new ChannelHttpException('广梦云未配置渠道推广码 promoCode');
        }
        return $code;
    }

    /** 生成签名 Header */
    private function authHeaders(): array
    {
        $appId     = (string) $this->cred('app_id');
        $apiKey    = (string) $this->cred('api_key');
        if ($appId === '' || $apiKey === '') {
            throw new ChannelHttpException('广梦云未配置 appID / API密钥');
        }
        $traceId   = bin2hex(random_bytes(16)); // 32 位小写十六进制
        $timestamp = (string) time();

        $sign = md5($appId . self::API_VERSION . $traceId . $timestamp . $apiKey);

        return [
            'appID'      => $appId,
            'apiVersion' => self::API_VERSION,
            'traceID'    => $traceId,
            'timestamp'  => $timestamp,
            'sign'       => $sign,
        ];
    }

    /**
     * 表单 POST（广梦云全部接口用 application/x-www-form-urlencoded）
     */
    private function formPost(string $path, array $body = [], bool $allowEmpty = false): array
    {
        $url = $this->baseUrl() . $path;
        $headers = $this->authHeaders();

        $t0 = microtime(true);
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout'     => 25,
                'form_params' => $body,
                'headers'     => array_merge($headers, [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ]),
            ]);
        } catch (GuzzleException $e) {
            $costMs = (int) round((microtime(true) - $t0) * 1000);
            $this->logCall($path, $body, ['http_code' => -1, 'body' => $e->getMessage(), 'cost_ms' => $costMs]);
            throw new ChannelHttpException('请求失败: ' . $e->getMessage());
        }

        $costMs   = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = $resp->getStatusCode();
        $bodyRaw  = (string) $resp->getBody();
        $this->logCall($path, $body, ['http_code' => $httpCode, 'body' => $bodyRaw, 'cost_ms' => $costMs]);

        $decoded = json_decode($bodyRaw, true);
        if (!is_array($decoded)) {
            // 重传证件照成功时上游可能返回空 body
            if ($allowEmpty && trim($bodyRaw) === '') {
                return ['code' => 0, 'message' => 'ok', 'data' => null];
            }
            throw new ChannelHttpException('响应非 JSON: ' . mb_substr($bodyRaw, 0, 200));
        }
        return $decoded;
    }

    /** 校验 HTML 状态码 + code=0 */
    private function assertOk(array $res, string $action): void
    {
        $code = $res['code'] ?? null;
        if ($code !== 0 && $code !== '0') {
            $msg = (string) ($res['message'] ?? '未知错误');
            throw new ChannelHttpException("{$action}失败: {$msg}");
        }
    }

    private function logCall(string $path, array $request, array $result): void
    {
        try {
            $rawRequest = $request;
            $rawResponse = $result['body'] ?? '';
            $request = self::maskSensitive($request);

            // 响应里有证件姓名/号码（查询/回调会返回 base64），日志同样脱敏
            $response = (string) ($result['body'] ?? '');
            $decoded  = json_decode($response, true);
            if (is_array($decoded)) {
                $response = json_encode(self::maskSensitive($decoded), JSON_UNESCAPED_UNICODE);
            }

            $logId = (int) \think\facade\Db::name('channel_logs')->insertGetId([
                'channel_id' => $this->channelId() ?: null,
                'direction'  => 1,
                'api_path'   => $path,
                'request'    => json_encode($request, JSON_UNESCAPED_UNICODE),
                'response'   => json_encode([
                    'http_code' => $result['http_code'] ?? 0,
                    'body'      => mb_substr($response, 0, 4000),
                ], JSON_UNESCAPED_UNICODE),
                'cost_ms'    => $result['cost_ms'] ?? 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            \app\service\ChannelLogDebug::capture(
                $logId,
                $this->channelId() ?: null,
                $path,
                $rawRequest,
                ['http_code' => $result['http_code'] ?? 0, 'body' => $rawResponse]
            );
        } catch (\Throwable $e) {
            // 日志失败不影响主流程，但要能排查（字段/编码问题容易被静默吞掉）
            \think\facade\Log::error('[guangmeng log] ' . $e->getMessage());
        }
    }

    /** 广梦云照片必须走它自己的静态资源上传，上传后把 fileUrl 填进提单 */
    public function photoMode(): string
    {
        return 'multipart';
    }

    /**
     * 上传图片到广梦云静态资源
     *
     * POST /openapi/hk/uploadCert（multipart，file 字段）→ data.fileUrl
     */
    private function uploadStatic(PhotoAsset $photo, string $goodsId = ''): string
    {
        $url = $this->baseUrl() . self::API_UPLOAD_STATIC;
        $multipart = [
            [
                'name'     => 'file',
                'contents' => $photo->binary(),
                'filename' => $photo->filename(),
                'headers'  => ['Content-Type' => $photo->mime()],
            ],
        ];
        if ($goodsId !== '') {
            $multipart[] = ['name' => 'goodsId', 'contents' => $goodsId];
        }

        $t0 = microtime(true);
        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout'   => 30,
                'multipart' => $multipart,
                'headers'   => $this->authHeaders(),
            ]);
        } catch (GuzzleException $e) {
            $costMs = (int) round((microtime(true) - $t0) * 1000);
            $this->logCall(self::API_UPLOAD_STATIC, ['file' => $photo->filename(), 'goodsId' => $goodsId], [
                'http_code' => -1, 'body' => $e->getMessage(), 'cost_ms' => $costMs,
            ]);
            throw new ChannelHttpException('照片上传失败: ' . $e->getMessage());
        }

        $costMs   = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = $resp->getStatusCode();
        $raw      = (string) $resp->getBody();
        $this->logCall(self::API_UPLOAD_STATIC, ['file' => $photo->filename(), 'goodsId' => $goodsId], [
            'http_code' => $httpCode, 'body' => $raw, 'cost_ms' => $costMs,
        ]);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || (int) ($decoded['code'] ?? -1) !== 0) {
            throw new ChannelHttpException('照片上传失败: ' . (string) ($decoded['message'] ?? '响应异常'));
        }
        $fileUrl = (string) ($decoded['data']['fileUrl'] ?? '');
        if ($fileUrl === '') {
            throw new ChannelHttpException('照片上传失败: 上游未返回 fileUrl');
        }
        return $fileUrl;
    }

    /** 统一把 PhotoAsset / 已有 URL 转成可提交的图片地址 */
    private function photoUrl(mixed $photo, string $goodsId = ''): string
    {
        if ($photo instanceof PhotoAsset) {
            try {
                return $this->uploadStatic($photo, $goodsId);
            } catch (ChannelHttpException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new ChannelHttpException('照片处理失败: ' . $e->getMessage());
            }
        }
        return trim((string) $photo);
    }

    /** 单独上传照片（接口要求，业务层一般不用） */
    public function uploadPhoto(PhotoAsset $photo, string $orderNumber = ''): string
    {
        return $this->uploadStatic($photo);
    }

    // ------------------------------------------------------------------
    // 产品
    // ------------------------------------------------------------------

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        $all = $this->allProducts();

        // 上游商品 code 实际为空，唯一标识是 id；列表接口不支持单查，本地精确过滤
        $code = trim((string) ($filters['productNumber'] ?? ''));
        if ($code !== '') {
            $all = array_values(array_filter($all, fn ($g) => $this->goodsMatches($g, $code)));
        }
        // 导入弹窗的关键词/运营商筛选（本地全量过滤后再分页）
        $all = self::filterProductRows($all, $filters, fn ($g) => $this->normalizeProduct($g));

        $total    = count($all);
        $page     = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $slice    = array_slice($all, ($page - 1) * $pageSize, $pageSize);

        // 列表接口没有佣金/年龄/发货区域/照片要求，当前页逐个补商品详情（缓存 10 分钟）
        // 同步任务只比对目录时传 light=1，跳过逐商品详情请求，发现新商品再单独 enrich
        if (empty($filters['light'])) {
            foreach ($slice as &$item) {
                $item['_detail'] = $this->productDetail((int) ($item['id'] ?? 0));
            }
            unset($item);
        }

        return ['list' => $slice, 'total' => $total];
    }

    /** 同步发现新商品需要导入时，再补拉该商品详情 */
    public function enrichProductForImport(array $raw): array
    {
        if (is_array($raw['_detail'] ?? null) && $raw['_detail'] !== []) {
            return $raw;
        }
        $id = (int) ($raw['id'] ?? 0);
        if ($id > 0) {
            $raw['_detail'] = $this->productDetail($id);
        }
        return $raw;
    }

    /** 上游在售商品（列表接口无分页，一次全量；缓存 5 分钟） */
    private function allProducts(): array
    {
        $key = 'guangmeng:catalog:' . $this->cacheScope();
        $cached = Cache::store('file')->get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $res = $this->formPost(self::API_GOODS_LIST, []);
        $this->assertOk($res, '查询商品');
        $rows = $res['data'] ?? [];
        if (!is_array($rows)) {
            $rows = [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id'])) {
                $out[(string) $row['id']] = $row;
            }
        }
        $out = array_values($out);
        Cache::store('file')->set($key, $out, 300);
        return $out;
    }

    /** 商品详情（佣金/年龄/发货区域/照片要求），缓存 10 分钟 */
    private function productDetail(int $id): array
    {
        if ($id <= 0) {
            return [];
        }
        $key = 'guangmeng:detail:' . $this->cacheScope() . ':' . $id;
        $cached = Cache::store('file')->get($key);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $res = $this->formPost(self::API_GOODS_DETAIL, ['id' => (string) $id]);
            $this->assertOk($res, '查询商品详情');
        } catch (\Throwable) {
            return [];
        }
        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        Cache::store('file')->set($key, $data, 600);
        return $data;
    }

    /** 主动查询在售商品编码（商品目录对账） */
    public function productCodesOnSale(): array
    {
        $codes = [];
        foreach ($this->allProducts() as $g) {
            $id = (string) ($g['id'] ?? '');
            if ($id !== '') {
                $codes[$id] = true;
            }
        }
        return array_keys($codes);
    }

    public function normalizeProduct(array $raw): array
    {
        $detail = is_array($raw['_detail'] ?? null) ? $raw['_detail'] : [];
        $d = array_replace($raw, $detail);

        $operatorType = (int) ($d['operatorType'] ?? 0);
        $selectNumber = (int) ($d['selectNumber'] ?? 0);
        $smsCode      = (int) ($d['smsCode'] ?? 0);
        $uploadPhoto  = (int) ($d['uploadPhoto'] ?? 0);
        $settleMode   = (string) ($d['settleMode'] ?? '');

        $lr = $this->decodeJson($d['limitRule'] ?? []);
        $cu = is_array($lr['customUpload'] ?? null) ? $lr['customUpload'] : [];

        // 详情图 JSON 数组 → 富文本；导入时由 Product::insertImportedDraft 逐图转存
        $detailHtml = '';
        foreach ($this->decodeJson($d['details'] ?? []) as $url) {
            if (is_string($url) && trim($url) !== '') {
                $detailHtml .= '<p><img src="' . htmlspecialchars(trim($url), ENT_QUOTES, 'UTF-8')
                    . '" style="max-width:100%"></p>';
            }
        }

        $monthly = (float) ($d['favourMonthFee'] ?? 0);
        if ($monthly <= 0) {
            $monthly = (float) ($d['monthFee'] ?? 0);
        }

        $commission = 0.0;
        if ($settleMode === '3' && (float) ($d['monthCommission'] ?? 0) > 0) {
            $commission = (float) $d['monthCommission'];
        } elseif ((float) ($d['commission'] ?? 0) > 0) {
            $commission = (float) $d['commission'];
        }

        $age = array_values(array_filter((array) ($lr['age'] ?? []), fn ($v) => is_numeric($v)));

        $needPhoto4 = trim((string) ($cu['title'] ?? '')) !== '';
        $term = trim((string) ($d['favourTerm'] ?? ''));
        if ($term === '') {
            $term = trim((string) ($d['contractTerm'] ?? ''));
        }
        if ($term !== '' && is_numeric($term)) {
            $term .= '个月';
        }

        $rawForStore = $raw;
        unset($rawForStore['_detail']);
        $rawForStore['_detail'] = $detail;

        return [
            'channel_product_code' => (string) ($d['id'] ?? ($d['code'] ?? '')),
            'is_sku'               => (int) ($d['specMode'] ?? 1) !== 1,
            'product_type'         => 'sim',
            'title'                => (string) ($d['name'] ?? ''),
            'subtitle'             => mb_substr((string) ($d['des'] ?? ''), 0, 200),
            'operator'             => self::OPERATOR_MAP[$operatorType] ?? null,
            'cover_img'            => (string) ($d['tips'] ?? ''),
            'monthly_fee'          => $monthly > 0 ? (string) $monthly : null,
            'data_general'         => $this->flowText($d['commonFlow'] ?? null, 'G'),
            'data_directional'     => $this->flowText($d['fixedFlow'] ?? null, 'G'),
            'voice_minutes'        => $this->flowText($d['callDuration'] ?? null, ''),
            'contract_period'      => $term !== '' ? $term : null,
            'age_min'              => isset($age[0]) ? (int) $age[0] : null,
            'age_max'              => isset($age[1]) ? (int) $age[1] : null,
            'rebate_type'          => self::SETTLE_MAP[$settleMode] ?? null,
            'upstream_commission'  => $commission > 0 ? $commission : null,
            'sold_count'           => (int) ($d['sales'] ?? 0),
            'location_desc'        => $this->locationDesc($d, $selectNumber),
            'service_regions'      => $this->buildServiceRegions($lr),
            'need_select_number'   => in_array($selectNumber, self::SELECT_NUMBER_MODES, true) ? 1 : 0,
            'need_sms_code'        => $smsCode === 1 ? 1 : 0,
            'need_idcard_photos'   => $uploadPhoto === 1 ? 1 : 0,
            'need_photo4'          => $needPhoto4 ? 1 : 0,
            'photo4_title'         => $needPhoto4 ? mb_substr((string) $cu['title'], 0, 100) : null,
            'photo4_prompt'        => $needPhoto4 ? mb_substr((string) ($cu['description'] ?? ''), 0, 255) : null,
            'photo4_demo'          => $needPhoto4 ? (string) ($cu['exampleImg'] ?? '') : null,
            'first_charge_desc'    => ($v = trim((string) ($lr['firstCharge'] ?? ''))) !== '' ? $v : null,
            'detail_content'       => $detailHtml !== '' ? $detailHtml : null,
            'upstream_raw'         => $rawForStore,
        ];
    }

    public function getSkuList(string $productCode): array
    {
        // 广梦云号卡无多规格概念（规格为物联卡业务），返回空
        return [];
    }

    // ------------------------------------------------------------------
    // 商品字段转换
    // ------------------------------------------------------------------

    private function goodsMatches(array $g, string $code): bool
    {
        return (string) ($g['id'] ?? '') === $code || (string) ($g['code'] ?? '') === $code;
    }

    private function cacheScope(): string
    {
        return $this->channelId > 0
            ? (string) $this->channelId
            : md5((string) $this->cred('app_id'));
    }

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

    /** 流量/通话：纯数字补单位，0 视为未配置 */
    private function flowText(mixed $v, string $unit): ?string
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

    /** 归属地说明：固定归属地取城市名，收货归属地显示「收货地」 */
    private function locationDesc(array $d, int $selectNumber): ?string
    {
        $name = trim((string) ($d['numberRegionName'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        $code = trim((string) ($d['numberRegion'] ?? ''));
        if ($code !== '') {
            $n = Region::name($code);
            if ($n !== '') {
                return $n;
            }
        }
        return $selectNumber === 3 ? '收货地' : null;
    }

    /**
     * limitRule 可发地区 → service_regions
     *
     * onlyShippingRegion 是允许省份；noShippingRegion 可能是省/市/区。
     * 本地最小粒度是市：区县禁发时保守排除其所属市。
     */
    private function buildServiceRegions(array $lr): ?array
    {
        $onlyProv = $onlyCity = $noProv = $noCity = [];
        $this->collectRegions((array) ($lr['onlyShippingRegion'] ?? []), $onlyProv, $onlyCity);
        $this->collectRegions((array) ($lr['noShippingRegion'] ?? []), $noProv, $noCity);

        if ($onlyProv === [] && $onlyCity === [] && $noProv === [] && $noCity === []) {
            return null; // 未配置 = 全国
        }

        $out = [];
        if ($onlyProv !== [] || $onlyCity !== []) {
            foreach (array_keys($onlyProv) as $p) {
                $out[(string) $p] = [];
            }
            foreach (array_keys($onlyCity) as $c) {
                $p = (string) Region::parent((string) $c);
                if ($p === '') {
                    $p = substr((string) $c, 0, 2) . '0000';
                }
                if (isset($out[$p]) && $out[$p] === []) {
                    continue; // 整省已可发
                }
                $out[$p][] = (string) $c;
            }
        } else {
            foreach (Region::provinces() as $pcode => $pname) {
                $pcode = (string) $pcode;
                if (isset($noProv[$pcode])) {
                    continue;
                }
                $out[$pcode] = [];
            }
        }

        // 去掉禁发省份 / 禁发城市；省级整省可发遇到禁发城市时降级为城市白名单
        foreach ($out as $p => $cities) {
            $p = (string) $p;
            if (isset($noProv[$p])) {
                unset($out[$p]);
                continue;
            }
            $all = array_map('strval', Region::cities($p));
            $allowed = $cities === []
                ? array_values(array_filter($all, fn ($c) => !isset($noCity[$c])))
                : array_values(array_filter(array_map('strval', $cities), fn ($c) => !isset($noCity[$c])));

            if ($allowed === []) {
                unset($out[$p]);
                continue;
            }
            $out[$p] = count($allowed) === count($all) ? [] : $allowed;
        }

        return $out !== [] ? $out : null;
    }

    /** 把省/市/区代码归入省或市集合（区县归到所属市） */
    private function collectRegions(array $codes, array &$prov, array &$city): void
    {
        foreach ($codes as $raw) {
            $code = preg_replace('/\D/', '', (string) $raw);
            if ($code === '' || strlen($code) !== 6) {
                continue;
            }
            $level = Region::level($code);
            if ($level === 1) {
                $prov[$code] = true;
                continue;
            }
            if ($level === 2) {
                $city[$code] = true;
                continue;
            }
            if ($level === 3) {
                $parent = Region::parent($code);
                if (Region::level($parent) === 2) {
                    $city[$parent] = true;
                } elseif (Region::level($parent) === 1) {
                    $prov[$parent] = true;
                } else {
                    // 省直辖县级市（parent 指向自身）→ 按市排除
                    $city[$code] = true;
                }
                continue;
            }
            // 数据缺失的代码：按前 4 位推导市码（如 513321 → 513300）
            $guess = substr($code, 0, 4) . '00';
            $gLevel = Region::level($guess);
            if ($gLevel === 2) {
                $city[$guess] = true;
            } elseif ($gLevel === 3) {
                // 省直辖县级市（儋州等）：能落在市列表就排除该市，否则保守禁发整省
                $parent = Region::parent($guess);
                if ($parent === $guess) {
                    $p = substr($code, 0, 2) . '0000';
                    if (in_array($guess, array_map('strval', Region::cities($p)), true)) {
                        $city[$guess] = true;
                    } else {
                        $prov[$p] = true;
                    }
                } elseif (Region::level($parent) === 2) {
                    $city[$guess] = true;
                } elseif (Region::level($parent) === 1) {
                    $prov[$parent] = true;
                }
            } else {
                $p = substr($code, 0, 2) . '0000';
                if (Region::level($p) === 1) {
                    $prov[$p] = true;
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // 选号
    // ------------------------------------------------------------------

    public function selectNumbers(string $productCode, string $province, string $city, int $page = 1, string $searchName = ''): array
    {
        // 需要上游 goodsId：用商品编码查商品详情
        $goods = $this->fetchGoodsByCode($productCode);
        if ($goods === null) {
            throw new ChannelHttpException("未找到商品 {$productCode}");
        }
        $goodsId = (string) ($goods['id'] ?? '');

        $provCode = $this->regionCodeToUpstream($province);
        $cityCode = $this->regionCodeToUpstream($city);
        if ($provCode === '' || $cityCode === '') {
            throw new ChannelHttpException('无法识别选号归属地：' . $province . ' ' . $city);
        }
        // 文档要求 countyCode，收货归属地模式可传该市下第一个区县
        $districts = Region::districts($cityCode);
        $countyCode = (string) ($districts[0] ?? '');

        $body = [
            'promoCode'  => $this->promoCode(),
            'goodsId'    => $goodsId,
            'provinceCode' => $provCode,
            'cityCode'     => $cityCode,
            'countyCode'   => $countyCode,
            'page'       => (string) max(1, $page),
            'pageSize'   => '20',
        ];
        if ($searchName !== '') {
            $body['searchValue'] = $searchName;
        }

        $res = $this->formPost(self::API_NUMBERS, $body);
        $this->assertOk($res, '选号');

        $data = $res['data'] ?? [];
        if ((string) ($data['rspCode'] ?? '') !== 'M0') {
            return [];
        }
        $numbers = $data['numbers'] ?? [];
        if (!is_array($numbers)) {
            return [];
        }
        $out = [];
        foreach ($numbers as $row) {
            $number = is_array($row)
                ? (string) ($row['selectPhone'] ?? $row['number'] ?? $row['mobile'] ?? $row['phone'] ?? '')
                : (is_scalar($row) ? (string) $row : '');
            $number = trim($number);
            if ($number !== '') {
                $out[] = $number;
            }
        }
        return array_values(array_unique($out));
    }

    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') {
            throw new ChannelHttpException('广梦云补传照片缺少订单号');
        }

        // 10 位纯数字是我方订单号，用 customNo；否则视为上游 keyNo
        $body = preg_match('/^\d{9,10}$/', $orderNumber)
            ? ['customNo' => $orderNumber]
            : ['keyNo' => $orderNumber];

        if (!empty($photos['idcard_front'])) $body['frontImage'] = $this->photoUrl($photos['idcard_front']);
        if (!empty($photos['idcard_back']))  $body['backImage']  = $this->photoUrl($photos['idcard_back']);
        if (!empty($photos['idcard_hand']))  $body['headImage']  = $this->photoUrl($photos['idcard_hand']);
        if (!empty($photos['photo4']))       $body['customImage1'] = $this->photoUrl($photos['photo4']);

        $res = $this->formPost(self::API_RESEND_PHOTOS, $body, true);
        $this->assertOk($res, '重传证件照');
        return true;
    }

    // ------------------------------------------------------------------
    // 提单
    // ------------------------------------------------------------------

    public function submitOrder(array $order): array
    {
        $goods = $this->fetchGoodsByCode((string) $order['product_code']);
        if ($goods === null) {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '上游未找到商品 ' . $order['product_code'], 'raw' => null];
        }

        $photos = is_array($order['photos'] ?? null) ? $order['photos'] : [];

        $provCode = (string) ($order['receiver_province_code'] ?? '');
        $cityCode = (string) ($order['receiver_city_code'] ?? '');
        $countyCode = (string) ($order['receiver_district_code'] ?? '');
        if ($provCode === '') $provCode = $this->regionCodeToUpstream((string) $order['receiver_province']);
        if ($cityCode === '') $cityCode = $this->regionCodeToUpstream((string) $order['receiver_city']);
        if ($countyCode === '') $countyCode = $this->regionCodeToUpstream((string) $order['receiver_district']);
        if ($provCode === '' || $cityCode === '' || $countyCode === '') {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => '无法识别收货地区编码', 'raw' => null];
        }

        $body = [
            'goodsId'       => (string) ($goods['id'] ?? ''),
            'certName'      => (string) $order['receiver_name'],
            'certId'        => (string) $order['receiver_idcard'],
            'contractPhone' => (string) $order['receiver_phone'],
            'province'      => $provCode,
            'city'          => $cityCode,
            'county'        => $countyCode,
            'provinceName'  => (string) $order['receiver_province'],
            'cityName'      => (string) $order['receiver_city'],
            'countyName'    => (string) $order['receiver_district'],
            'address'       => (string) $order['receiver_address'],
            'customNo'      => (string) $order['api_order_id'], // 我方订单标识，唯一
            'promoCode'     => $this->promoCode(),
            'payNum'        => '1',
        ];

        if (!empty($order['select_number'])) {
            $body['selectPhone'] = (string) $order['select_number'];
            // 全国归属地/省内自选需要 ess 省市区；当前 H5 按收货地选号，直接用收货编码
            $body['essProvinceCode'] = $provCode;
            $body['essCityCode']     = $cityCode;
        }

        // 回调地址：优先用 OrderService 实时拼好的地址（来自实际请求域名）
        $callback = trim((string) ($order['callback_url'] ?? ''));
        if ($callback === '') {
            $site = (string) \app\service\SettingService::get('site_url', '');
            $token = (string) \think\facade\Db::name('channels')->where('id', $this->channelId())->value('callback_token');
            if ($site !== '' && $token !== '') {
                $callback = rtrim($site, '/') . '/callback/channel/' . $token . '/order';
            }
        }
        if ($callback !== '') {
            $body['callbackUrl'] = $callback;
        }

        try {
            // 广梦云要求图片先上传到它的静态资源，再把 fileUrl 填入提单
            if (!empty($photos['idcard_front'])) $body['frontImage'] = $this->photoUrl($photos['idcard_front'], (string) $goods['id']);
            if (!empty($photos['idcard_back']))  $body['backImage']  = $this->photoUrl($photos['idcard_back'], (string) $goods['id']);
            if (!empty($photos['idcard_hand']))  $body['headImage']  = $this->photoUrl($photos['idcard_hand'], (string) $goods['id']);
            if (!empty($photos['photo4']))       $body['customImage1'] = $this->photoUrl($photos['photo4'], (string) $goods['id']);

            $res = $this->formPost(self::API_ORDER_APPLY, $body);
            $this->assertOk($res, '提交订单');
            $keyNo = (string) ($res['data']['keyNo'] ?? '');
            return ['ok' => true, 'upstream_order_no' => $keyNo ?: null, 'error' => null, 'raw' => $res];
        } catch (ChannelHttpException $e) {
            return ['ok' => false, 'upstream_order_no' => null, 'error' => $e->getMessage(), 'raw' => null];
        }
    }

    // ------------------------------------------------------------------
    // 查单
    // ------------------------------------------------------------------

    public function queryOrders(array $apiOrderIds): array
    {
        if ($apiOrderIds === []) {
            return [];
        }
        // 上游单次最多 10 单
        $chunks = array_chunk($apiOrderIds, 10);
        $out = [];
        foreach ($chunks as $chunk) {
            $body = ['customNos' => json_encode(array_values($chunk), JSON_UNESCAPED_UNICODE)];
            try {
                $res = $this->formPost(self::API_ORDER_QUERY, $body);
                $this->assertOk($res, '查单');
            } catch (ChannelHttpException) {
                continue;
            }
            $list = $res['data']['list'] ?? [];
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $row) {
                $customNo = (string) ($row['customNo'] ?? '');
                if ($customNo === '') {
                    continue;
                }
                $out[$customNo] = $this->normalizeOrderRow($row);
            }
        }
        return $out;
    }

    /** 上游订单行 → 标准化结构（查单与回调同构） */
    private function normalizeOrderRow(array $row): array
    {
        $status = (int) ($row['status'] ?? 0);
        $mapped = self::STATUS_MAP[$status] ?? ['local' => 2, 'label' => '未知', 'ship' => null];

        // 首充状态 0未获取 1未首充 2已首充
        $firstRecharge = isset($row['firstRechargeStatus']) && $row['firstRechargeStatus'] !== ''
            ? (int) $row['firstRechargeStatus'] : null;
        // 结算状态 1未结算 2已结算 3待结算 4结算失败 5已撤回
        $settleStatus  = isset($row['settleStatus']) && $row['settleStatus'] !== ''
            ? (int) $row['settleStatus'] : null;

        $active = in_array($status, [5, 18], true) || $firstRecharge === 2;
        $recharge = isset($row['firstRechargeMoney']) && (float) $row['firstRechargeMoney'] > 0
            ? (float) $row['firstRechargeMoney'] : null;
        $statusName = trim((string) ($row['statusName'] ?? ''));
        if ($statusName === '') {
            $statusName = $mapped['label'];
        }

        return [
            'api_order_id'          => (string) ($row['customNo'] ?? ''),
            'channel_order_no'      => (string) ($row['keyNo'] ?? '') ?: null,
            'status'                => $mapped['local'],
            'upstream_order_status' => $status,
            'upstream_status_name'  => $statusName,
            'number_status'         => $firstRecharge === 2 ? 3 : ($active ? 2 : null),
            'active_status'         => $active ? 2 : null,
            'charge_status'         => $firstRecharge === 2 ? 2 : null,
            'financial_status'      => match ($settleStatus) {
                2 => 2, 3 => 1, 4 => 4, 1 => 1, default => null,
            },
            'financial_reason'      => (string) ($row['settleFailReason'] ?? '') ?: null,
            'express'               => (string) ($row['expressName'] ?? '') ?: null,
            'express_no'            => (string) ($row['expressNo'] ?? '') ?: null,
            'select_number'         => (string) ($row['selectPhone'] ?? '') ?: null,
            'iccid'                 => (string) ($row['iccid'] ?? '') ?: null,
            'activation_time'       => $this->parseDatetime($row['activateAt'] ?? null),
            'recharge_amount'       => $recharge,
            'reject_reason'         => in_array($status, [3, 15, 16, 17, 9998], true)
                ? ((string) ($row['applyFailReason'] ?? '') ?: null)
                : null,
            'ship_status'           => $mapped['ship'],
            'commission'            => isset($row['settleReward']) ? (float) $row['settleReward'] : null,
        ];
    }

    // ------------------------------------------------------------------
    // 回调
    // ------------------------------------------------------------------

    /**
     * 订单回调：上游推送的 Header 带签名，正文与查单响应同构
     *
     * 验签：appID + apiVersion + traceID + timestamp + API密钥 的 MD5
     */
    public function parseOrderCallback(array $params): ?array
    {
        if (!$this->verifyCallbackSignature($params)) {
            return null;
        }
        // 正常回调正文就是订单对象；兼容部分网关包了一层 data
        $payload = $params;
        if (empty($payload['customNo']) && is_array($params['data'] ?? null)) {
            $payload = $params['data'];
        }
        if (empty($payload['customNo'])) {
            return null;
        }
        return $this->normalizeOrderRow($payload);
    }

    public function parseProductCallback(array $params): ?array
    {
        return null; // 广梦云无商品上下架回调
    }

    /**
     * 校验回调签名
     * Header 参数优先从 $params 里取（控制器会把 header 一并收集）
     */
    public function verifyCallbackSignature(array $params): bool
    {
        $appId     = (string) ($params['appID'] ?? '');
        $apiVersion = (string) ($params['apiVersion'] ?? '');
        $traceId   = (string) ($params['traceID'] ?? '');
        $timestamp = (string) ($params['timestamp'] ?? '');
        $sign      = (string) ($params['sign'] ?? '');

        if ($appId === '' || $apiVersion === '' || $traceId === '' || $timestamp === '' || $sign === '') {
            return false;
        }
        // appID 必须匹配本账户
        if ($appId !== (string) $this->cred('app_id')) {
            return false;
        }
        // 时间戳 10 分钟内
        if (abs(time() - (int) $timestamp) > 600) {
            return false;
        }
        $expect = md5($appId . $apiVersion . $traceId . $timestamp . (string) $this->cred('api_key'));
        return hash_equals($expect, strtolower($sign));
    }

    public function verifyApiKey(string $apiKey): bool
    {
        $expected = (string) $this->cred('api_key');
        return $apiKey !== '' && $expected !== '' && hash_equals($expected, $apiKey);
    }

    // ------------------------------------------------------------------
    // 工具
    // ------------------------------------------------------------------

    /** 按商品编码取上游商品（列表接口拉全量后过滤） */
    private function fetchGoodsByCode(string $code): ?array
    {
        try {
            foreach ($this->allProducts() as $g) {
                if ($this->goodsMatches($g, $code)) {
                    return $g;
                }
            }
        } catch (\Throwable) {
            return null;
        }
        return null;
    }

    /**
     * 本地行政区名称 → 上游 6 位国标码（440000/440100/440113）
     *
     * 上游要求传编码，我方订单存的是名称。用内置的省市区编码表（与前端 china-division 同源国标码）
     * 做反查；查不到时返回空串，上游会按 name 字段兜底或报错，可在渠道日志里看到。
     *
     * 说明：不依赖前端 node_modules（部署环境不一定有），表数据从 china-division 导出为 PHP 数组。
     */
    private function regionCodeToUpstream(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '';
        }
        static $map = null;
        if ($map === null) {
            $map = self::regionMap();
        }
        if (isset($map[$name])) {
            return $map[$name];
        }
        // 宽松匹配：去掉「省/市/区/自治区」等后缀再试
        $stripped = preg_replace('/(省|市|自治区|自治州|地区|盟|特别行政区)+$/u', '', $name);
        return $stripped !== $name && isset($map[$stripped]) ? $map[$stripped] : '';
    }

    /**
     * 行政区名称 → 6 位国标码
     * 数据文件由 scripts/build-region-map.php 从 china-division 生成，
     * 放在 app/service/channel/guangmeng/region-map.php（数组，约 3000 项）
     */
    private static function regionMap(): array
    {
        $file = __DIR__ . '/region-map.php';
        if (is_file($file)) {
            $data = include $file;
            if (is_array($data)) {
                return $data;
            }
        }
        return [];
    }

    private function parseDatetime(mixed $v): ?string
    {
        if (empty($v)) {
            return null;
        }
        $ts = is_numeric($v) ? (int) $v : strtotime((string) $v);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }
}
