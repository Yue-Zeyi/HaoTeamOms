<?php
declare(strict_types=1);

namespace app\service\channel\guangmeng;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;

/**
 * 广梦云 V2.0（代理商开放能力）适配器 —— 号卡/宽带业务
 *
 * 对接凭证：app_id（应用ID）+ api_key（API密钥）+ base_url（代理后台域名，去掉 /admin）
 * 鉴权：Header 传 appID / apiVersion / traceID / timestamp / sign
 *   sign = md5(appID + apiVersion + traceID + timestamp + API密钥)
 * 应答：HTTP 200 且 code=0 为成功
 * 回调：提交订单时传 callbackUrl，状态变化主动推送；应答 HTTP 200，失败重试 2 次（2h/4h）
 *
 * 文档：https://s.apifox.cn/1cad9662-1cd9-48af-9649-cd23d7c9be7a
 */
class GuangmengChannel extends AbstractChannel
{
    private const API_VERSION = '2.0.0';

    private const API_GOODS_LIST     = '/openapi/goods/list';
    private const API_GOODS_DETAIL   = '/openapi/goods/detail';
    private const API_NUMBERS        = '/openapi/order/numbers';
    private const API_ORDER_APPLY    = '/openapi/order/apply';
    private const API_ORDER_QUERY    = '/openapi/order/query';
    private const API_RESEND_PHOTOS  = '/openapi/order/resendPhoto';
    private const API_SEND_SMS       = '/openapi/order/sms';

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
        5    => ['local' => 2, 'label' => '已激活',     'ship' => null],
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

    /** 上游选号模式 */
    private const SELECT_NUMBER_MODES = [1, 2, 3, 4, 5];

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
                'required' => false, 'secret' => false,
                'hint' => '后台销售渠道编码，提交订单时必带，一般填 1',
                'default' => '1',
            ],
        ];
    }

    public static function adapterName(): string
    {
        return '广梦云 V2.0';
    }

    public static function adapterDescription(): string
    {
        return '凭证为 appID + API密钥 + 对接地址（MD5 签名，Header 鉴权）';
    }

    // ------------------------------------------------------------------
    // 鉴权
    // ------------------------------------------------------------------

    /** 生成签名 Header */
    private function authHeaders(): array
    {
        $appId     = (string) $this->cred('app_id');
        $apiKey    = (string) $this->cred('api_key');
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
    private function formPost(string $path, array $body = []): array
    {
        $url = $this->baseUrl() . $path;
        $headers = $this->authHeaders();

        $ch = curl_init($url);
        if ($ch === false) {
            throw new ChannelHttpException('curl init failed');
        }
        $hdrLines = [];
        foreach ($headers as $k => $v) {
            $hdrLines[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($body),
            CURLOPT_HTTPHEADER     => array_merge($hdrLines, ['Content-Type: application/x-www-form-urlencoded']),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_CONNECTTIMEOUT => 6,
        ]);
        $caInfo = (string) \think\facade\Env::get('http.cainfo', '');
        if ($caInfo !== '' && is_file($caInfo)) {
            curl_setopt($ch, CURLOPT_CAINFO, $caInfo);
        }

        $t0 = microtime(true);
        $bodyRaw = curl_exec($ch);
        $costMs = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($bodyRaw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            $this->logCall($path, $body, ['http_code' => -1, 'body' => $err, 'cost_ms' => $costMs]);
            throw new ChannelHttpException('请求失败: ' . $err);
        }
        curl_close($ch);

        $this->logCall($path, $body, ['http_code' => $httpCode, 'body' => (string) $bodyRaw, 'cost_ms' => $costMs]);

        $decoded = json_decode((string) $bodyRaw, true);
        if (!is_array($decoded)) {
            throw new ChannelHttpException('响应非 JSON: ' . mb_substr((string) $bodyRaw, 0, 200));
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
            \think\facade\Db::name('channel_logs')->insert([
                'channel_id' => $this->channelId() ?: null,
                'direction'  => 1,
                'api_path'   => $path,
                'request'    => json_encode($request, JSON_UNESCAPED_UNICODE),
                'response'   => mb_substr((string) ($result['body'] ?? ''), 0, 4000),
                'http_code'  => $result['http_code'] ?? 0,
                'cost_ms'    => $result['cost_ms'] ?? 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // 日志失败不影响主流程
        }
    }

    // ------------------------------------------------------------------
    // 产品
    // ------------------------------------------------------------------

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        $body = [];
        if (isset($filters['productNumber'])) {
            // 按编码精确查单个：上游列表接口无单查，拉全量后本地过滤
            $body = [];
        }
        $res = $this->formPost(self::API_GOODS_LIST, $body);
        $this->assertOk($res, '查询商品');

        $list = $res['data'] ?? [];
        if (!is_array($list)) {
            $list = [];
        }
        // 本地按编码过滤（上游不支持单查）
        if (!empty($filters['productNumber'])) {
            $code = (string) $filters['productNumber'];
            $list = array_values(array_filter($list, fn($g) => (string) ($g['code'] ?? '') === $code));
        }

        $total = count($list);
        $offset = ($page - 1) * $pageSize;
        $paged = array_slice($list, $offset, $pageSize);

        return ['list' => $paged, 'total' => $total];
    }

    public function normalizeProduct(array $raw): array
    {
        $operatorType = (int) ($raw['operatorType'] ?? 0);
        $selectNumber = (int) ($raw['selectNumber'] ?? 0);
        $smsCode      = (int) ($raw['smsCode'] ?? 0);
        $uploadPhoto  = (int) ($raw['uploadPhoto'] ?? 0);
        $settleMode   = (string) ($raw['settleMode'] ?? '');

        $details = $raw['details'] ?? [];
        $details = is_array($details) ? array_values(array_filter($details)) : [];

        return [
            'channel_product_code' => (string) ($raw['code'] ?? ''),
            'product_type'         => 'sim',
            'title'                => (string) ($raw['name'] ?? ''),
            'subtitle'             => mb_substr((string) ($raw['des'] ?? ''), 0, 200),
            'operator'             => self::OPERATOR_MAP[$operatorType] ?? null,
            'cover_img'            => (string) ($raw['tips'] ?? ''),
            'detail_images'        => $details,
            'monthly_fee'          => isset($raw['favourMonthFee']) && $raw['favourMonthFee'] ? (string) $raw['favourMonthFee']
                : (isset($raw['monthFee']) ? (string) $raw['monthFee'] : null),
            'data_general'         => isset($raw['commonFlow']) ? $raw['commonFlow'] . 'G' : null,
            'data_directional'     => isset($raw['fixedFlow']) && $raw['fixedFlow'] ? $raw['fixedFlow'] . 'G' : '无',
            'voice_minutes'        => isset($raw['callDuration']) ? $raw['callDuration'] . '分钟' : null,
            'contract_period'      => isset($raw['favourTerm']) && $raw['favourTerm'] ? $raw['favourTerm'] . '个月' : null,
            'rebate_type'          => self::SETTLE_MAP[$settleMode] ?? null,
            'upstream_commission'  => null, // 广梦云列表接口不返回佣金，需商品详情
            'need_select_number'   => in_array($selectNumber, self::SELECT_NUMBER_MODES, true) ? 1 : 0,
            'need_sms_code'        => $smsCode === 1 ? 1 : 0,
            'need_idcard_photos'   => $uploadPhoto === 1 ? 1 : 0,
            'need_photo4'          => 0,
            'sold_count'           => (int) ($raw['sales'] ?? 0),
            'upstream_raw'         => $raw,
        ];
    }

    public function getSkuList(string $productCode): array
    {
        // 广梦云号卡无多规格概念（规格为物联卡业务），返回空
        return [];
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

        $body = [
            'promoCode'  => (string) $this->cred('promo_code', '1'),
            'goodsId'    => $goodsId,
            'provinceCode' => $this->regionCodeToUpstream($province),
            'cityCode'     => $this->regionCodeToUpstream($city),
            'page'       => (string) $page,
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
        return is_array($numbers) ? array_values(array_filter($numbers)) : [];
    }

    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        $body = ['keyNo' => $orderNumber];
        if (!empty($photos['idcard_front'])) $body['frontImage'] = (string) $photos['idcard_front'];
        if (!empty($photos['idcard_back']))  $body['backImage']  = (string) $photos['idcard_back'];
        if (!empty($photos['idcard_hand']))  $body['headImage']  = (string) $photos['idcard_hand'];
        if (!empty($photos['photo4']))       $body['customImage1'] = (string) $photos['photo4'];

        try {
            $res = $this->formPost(self::API_RESEND_PHOTOS, $body);
            $this->assertOk($res, '重传证件照');
            return true;
        } catch (ChannelHttpException $e) {
            return false;
        }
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

        $body = [
            'goodsId'       => (string) ($goods['id'] ?? ''),
            'certName'      => (string) $order['receiver_name'],
            'certId'        => (string) $order['receiver_idcard'],
            'contractPhone' => (string) $order['receiver_phone'],
            'provinceName'  => (string) $order['receiver_province'],
            'cityName'      => (string) $order['receiver_city'],
            'countyName'    => (string) $order['receiver_district'],
            'address'       => (string) $order['receiver_address'],
            'customNo'      => (string) $order['api_order_id'], // 我方订单标识，唯一
            'promoCode'     => (string) $this->cred('promo_code', '1'),
        ];
        // 省市区编码（上游要求编码，本地有则带上；街道可选暂不传）
        $body['province'] = $this->regionCodeToUpstream((string) $order['receiver_province']);
        $body['city']     = $this->regionCodeToUpstream((string) $order['receiver_city']);
        $body['county']   = $this->regionCodeToUpstream((string) $order['receiver_district']);

        if (!empty($order['select_number'])) {
            $body['selectPhone'] = (string) $order['select_number'];
        }
        // 回调地址
        $callback = (string) \app\service\SettingService::get('site_url', '');
        $token = (string) \think\facade\Db::name('channels')->where('id', $this->channelId())->value('callback_token');
        if ($callback !== '' && $token !== '') {
            $body['callbackUrl'] = rtrim($callback, '/') . '/callback/channel/' . $token . '/order';
        }

        // 证件照（上游要求外链，我方已提供公网 URL）
        if (!empty($photos['idcard_front'])) $body['frontImage'] = (string) $photos['idcard_front'];
        if (!empty($photos['idcard_back']))  $body['backImage']  = (string) $photos['idcard_back'];
        if (!empty($photos['idcard_hand']))  $body['headImage']  = (string) $photos['idcard_hand'];
        if (!empty($photos['photo4']))       $body['customImage1'] = (string) $photos['photo4'];

        try {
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
        $firstRecharge = (int) ($row['firstRechargeStatus'] ?? 0);
        // 结算状态 1未结算 2已结算 3待结算 4结算失败 5已撤回
        $settleStatus  = (int) ($row['settleStatus'] ?? 0);

        return [
            'api_order_id'          => (string) ($row['customNo'] ?? ''),
            'channel_order_no'      => (string) ($row['keyNo'] ?? '') ?: null,
            'status'                => $mapped['local'],
            'upstream_order_status' => $status,
            'upstream_status_name'  => (string) ($row['statusName'] ?? $mapped['label']),
            'number_status'         => match ($firstRecharge) {
                2 => 3,  // 已首充 → 激活且充值
                1 => 2,  // 未首充但已激活
                default => null,
            },
            'financial_status'      => match ($settleStatus) {
                2 => 2, 3 => 1, 4 => 4, 1 => 1, default => null,
            },
            'financial_reason'      => (string) ($row['settleFailReason'] ?? '') ?: null,
            'express'               => (string) ($row['expressName'] ?? '') ?: null,
            'express_no'            => (string) ($row['expressNo'] ?? '') ?: null,
            'select_number'         => (string) ($row['selectPhone'] ?? '') ?: null,
            'iccid'                 => null, // 广梦云查单不返回 ICCID
            'activation_time'       => $this->parseDatetime($row['activateAt'] ?? null),
            'recharge_amount'       => isset($row['firstRechargeMoney']) ? (float) $row['firstRechargeMoney'] : null,
            'reject_reason'         => (string) ($row['applyFailReason'] ?? '') ?: null,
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
        if (empty($params['customNo'])) {
            return null;
        }
        return $this->normalizeOrderRow($params);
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

        if ($appId === '' || $traceId === '' || $timestamp === '' || $sign === '') {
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
        $expect = md5($appId . self::API_VERSION . $traceId . $timestamp . (string) $this->cred('api_key'));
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
            $res = $this->formPost(self::API_GOODS_LIST, []);
            $this->assertOk($res, '查询商品');
        } catch (ChannelHttpException) {
            return null;
        }
        $list = $res['data'] ?? [];
        if (!is_array($list)) {
            return null;
        }
        foreach ($list as $g) {
            if ((string) ($g['code'] ?? '') === $code) {
                return $g;
            }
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
