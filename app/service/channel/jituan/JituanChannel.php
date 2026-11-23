<?php
declare(strict_types=1);

namespace app\service\channel\jituan;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;
use app\service\http\HttpClient;
use app\service\storage\PhotoAsset;

/**
 * 极团（号卡极团系统开放接口）适配器
 *
 * 接口文档：https://docs.apipost.net/docs/detail/4c98ce2ce09e000
 *
 * 对接要点（与其他上游差异较大，逐条记录）：
 *  1. 请求方式：POST，普通接口 form-urlencoded，**提单/补照片用 multipart**
 *  2. 认证：父级 Basic Auth + 业务参数里再带 apiuser / apipwd
 *  3. 密钥：apipwd 必须传 md5(真实密钥)，不是明文
 *  4. 提单：api_xid 为我方订单号，**必须全局唯一**，重复只接收一条
 *  5. 照片：随提单一起以文件字段上传（face/back/hand），≤2MB；另有 getimg 接口单独补传
 *  6. 回调：JSON POST，携带 ApiKey = 我方密钥 MD5 后大写，需比对验签
 *  7. 响应：code=200 成功，其他一律视为拒绝，reason 给原因
 *  8. 状态：中文状态串（待处理/已提交/待发货/已发货/已激活/待传照片/审核失败/订单终止）
 */
class JituanChannel extends AbstractChannel
{
    private const API_PRODUCTS      = '/order/api/haoteam/getlist';
    private const API_NUMBERS       = '/order/api/haoteam/gethao';
    private const API_SUBMIT        = '/order/api/haoteam/pushorder';
    private const API_QUERY         = '/order/api/haoteam/haoteamquery';
    private const API_UPLOAD_PHOTO  = '/order/api/haoteam/getimg';
    private const API_GTH_ORDER     = '/order/api/haoteam/gthorder';

    /**
     * 上游中文状态 → 本地主状态
     *
     * 本地主状态：1待处理 2已提交 3已完成 4订单失败 5异常
     * 「待传照片」映射为 2（仍在履约中），由后台手动补传，不自动处理。
     */
    private const STATUS_MAP = [
        '待处理'   => ['local' => 2, 'ship' => null],
        '已提交'   => ['local' => 2, 'ship' => null],
        '待发货'   => ['local' => 2, 'ship' => null],
        '已发货'   => ['local' => 2, 'ship' => 2],
        '已激活'   => ['local' => 3, 'ship' => 2],
        '待传照片' => ['local' => 2, 'ship' => null],
        '审核失败' => ['local' => 4, 'ship' => null],
        '订单终止' => ['local' => 4, 'ship' => null],
    ];

    /** 运营商中文 → 本地标识 */
    private const OPERATOR_MAP = [
        '中国移动' => 'mobile', '移动' => 'mobile',
        '中国联通' => 'unicom', '联通' => 'unicom',
        '中国电信' => 'telecom', '电信' => 'telecom',
        '中国广电' => 'broadcast', '广电' => 'broadcast',
    ];

    /**
     * 照片以文件形式随提单上传
     */
    public function photoMode(): string
    {
        return 'multipart';
    }

    // ------------------------------------------------------------------
    // 凭证声明
    // ------------------------------------------------------------------

    public static function adapterName(): string
    {
        return '极团';
    }

    public static function adapterDescription(): string
    {
        return '号卡极团系统开放接口，提单与照片均走 multipart 文件上传';
    }

    public static function credentialsSchema(): array
    {
        return [
            ['key' => 'base_url', 'label' => '对接站点地址', 'type' => 'url', 'required' => true,
             'hint' => '被对接极团系统的域名，如 https://www.haoka.com'],
            ['key' => 'apiuser', 'label' => '接入账户', 'type' => 'text', 'required' => true,
             'hint' => '在对方站点注册的对接账号'],
            ['key' => 'apipwd', 'label' => '接入密钥', 'type' => 'password', 'required' => true, 'secret' => true,
             'hint' => '对方站点获取的原始密钥；系统会自动 MD5 后传输，无需手填密文'],
        ];
    }

    /** apipwd 统一 md5 后使用 */
    private function md5Pwd(): string
    {
        return md5((string) $this->cred('apipwd'));
    }

    /** 公共业务参数 */
    private function baseParams(): array
    {
        return [
            'apiuser' => (string) $this->cred('apiuser'),
            'apipwd'  => $this->md5Pwd(),
        ];
    }

    // ------------------------------------------------------------------
    // 产品
    // ------------------------------------------------------------------

    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array
    {
        // 极团 getlist 一次返回全量，不支持分页；用本地切片保持接口契约
        $rows = $this->postForm(self::API_PRODUCTS, $this->baseParams());
        $list = is_array($rows) ? $rows : [];

        $total = count($list);
        $offset = max(0, ($page - 1) * $pageSize);
        $slice = array_slice($list, $offset, $pageSize);

        return ['list' => $slice, 'total' => $total];
    }

    public function normalizeProduct(array $raw): array
    {
        $operator = (string) ($raw['shop_yys'] ?? '');
        $needPhoto = (string) ($raw['shop_photos'] ?? '0') === '1';

        // shop_money：0 次月返 / 1 秒返 / 2 月月返
        $rebate = match ((string) ($raw['shop_money'] ?? '0')) {
            '1' => 2,
            '2' => 1,
            default => 1,
        };

        // 佣金：shop_bkge 为基础佣金，first_bkge 为秒返额外部分
        $commission = (float) ($raw['shop_bkge'] ?? 0);

        $ruleHtml = (string) ($raw['shop_rule'] ?? '');

        return [
            'channel_product_code' => (string) ($raw['id'] ?? ''),
            'product_type'         => 'sim',
            'title'                => (string) ($raw['shop_name'] ?? ''),
            'subtitle'             => mb_substr(trim(strip_tags((string) ($raw['shop_des'] ?? ''))), 0, 200),
            'operator'             => self::OPERATOR_MAP[$operator] ?? null,
            'cover_img'            => (string) ($raw['shop_img'] ?? ''),
            'detail_images'        => [],
            'detail_content'       => $ruleHtml,
            'monthly_fee'          => self::extractFee((string) ($raw['shop_des'] ?? '')),
            'data_general'         => self::extractData((string) ($raw['shop_des'] ?? ''), '通用'),
            'data_directional'     => self::extractData((string) ($raw['shop_des'] ?? ''), '定向'),
            'voice_minutes'        => self::extractVoice((string) ($raw['shop_des'] ?? '')),
            'contract_period'      => null,
            'rebate_type'          => $rebate,
            'upstream_commission'  => $commission > 0 ? $commission : null,
            'need_select_number'   => (string) ($raw['shop_number'] ?? '') !== '' ? 1 : 0,
            'need_sms_code'        => 0,
            'need_idcard_photos'   => $needPhoto ? 1 : 0,
            'need_photo4'          => 0,
            'sold_count'           => 0,
            'age_min'              => isset($raw['min_age']) ? (int) $raw['min_age'] : null,
            'age_max'              => isset($raw['max_age']) ? (int) $raw['max_age'] : null,
            'upstream_raw'         => $raw,
        ];
    }

    /** 从描述里抠月租：「19元包50G…」 */
    private static function extractFee(string $text): ?string
    {
        return preg_match('/(\d+(?:\.\d+)?)\s*元/', $text, $m) ? $m[1] : null;
    }

    /** 抠流量：「50G通用」「30G定向」 */
    private static function extractData(string $text, string $type): ?string
    {
        if (preg_match('/(\d+)\s*G\s*' . $type . '/iu', $text, $m)) {
            return $m[1] . 'G';
        }
        return $type === '定向' ? '无' : null;
    }

    /** 抠通话：「通话0.1元/分钟」这类不含时长，只有「N分钟」才算 */
    private static function extractVoice(string $text): ?string
    {
        return preg_match('/(\d+)\s*分钟/iu', $text, $m) ? $m[1] . '分钟' : null;
    }

    public function getSkuList(string $productCode): array
    {
        // 极团无多规格概念
        return [];
    }

    // ------------------------------------------------------------------
    // 选号
    // ------------------------------------------------------------------

    public function selectNumbers(
        string $productCode,
        string $province,
        string $city,
        int $page = 1,
        string $searchName = ''
    ): array {
        $rows = $this->postForm(self::API_NUMBERS, array_merge($this->baseParams(), [
            'pid'      => $productCode,
            'province' => $province,
            'city'     => $city,
        ]));

        if (!is_array($rows)) {
            throw new ChannelHttpException('选号接口返回异常');
        }

        // 元素可能是纯号码串，也可能是 {号码, 密文} 结构
        $numbers = [];
        foreach ($rows as $item) {
            if (is_string($item)) {
                $numbers[] = ['number' => $item, 'check_code' => ''];
            } elseif (is_array($item)) {
                $numbers[] = [
                    'number'     => (string) ($item['number'] ?? $item['haoma'] ?? ''),
                    'check_code' => (string) ($item['checkCode'] ?? ''),
                ];
            }
        }

        // 搜索过滤 + 本地分页（上游一次返回全量）
        if ($searchName !== '') {
            $numbers = array_values(array_filter(
                $numbers,
                fn($n) => str_contains($n['number'], $searchName)
            ));
        }

        $pageSize = 20;
        $total = count($numbers);
        $slice = array_slice($numbers, max(0, ($page - 1) * $pageSize), $pageSize);

        return ['list' => $slice, 'total' => $total];
    }

    // ------------------------------------------------------------------
    // 提单（multipart 文件上传）
    // ------------------------------------------------------------------

    public function submitOrder(array $order): array
    {
        $photos = is_array($order['photos'] ?? null) ? $order['photos'] : [];

        $multipart = [];
        $fields = [
            'order_Name'    => (string) $order['receiver_name'],
            'order_Phone'   => (string) $order['receiver_phone'],
            'order_IDCard'  => (string) $order['receiver_idcard'],
            // 省市区用空格隔开，上游自行解析
            'order_Province' => trim(implode(' ', array_filter([
                (string) $order['receiver_province'],
                (string) $order['receiver_city'],
                (string) $order['receiver_district'],
            ]))),
            'order_Address' => (string) $order['receiver_address'],
            'api_xid'       => (string) $order['api_order_id'],
            'pid'           => (string) $order['product_code'],
            'apiuser'       => (string) $this->cred('apiuser'),
            'apipwd'        => $this->md5Pwd(),
        ];
        foreach ($fields as $k => $v) {
            $multipart[] = ['name' => $k, 'contents' => $v];
        }

        if (!empty($order['select_number'])) {
            $multipart[] = ['name' => 'haoma', 'contents' => (string) $order['select_number']];
        }
        if (!empty($order['check_code'])) {
            $multipart[] = ['name' => 'checkCode', 'contents' => (string) $order['check_code']];
        }
        if (!empty($order['callback_url'])) {
            $multipart[] = ['name' => 'callbackurl', 'contents' => (string) $order['callback_url']];
        }

        // 三照文件：字段名 face/back/hand
        foreach (['face' => 'idcard_front', 'back' => 'idcard_back', 'hand' => 'idcard_hand'] as $field => $key) {
            $asset = $photos[$key] ?? null;
            if ($asset instanceof PhotoAsset) {
                $multipart[] = [
                    'name'     => $field,
                    'contents' => $asset->binary(),
                    'filename' => $asset->filename(),
                    'headers'  => ['Content-Type' => $asset->mime()],
                ];
            }
        }

        $res = $this->postMultipart(self::API_SUBMIT, $multipart);

        // code=200 才算成功
        if ((string) ($res['code'] ?? '') !== '200') {
            $reason = (string) ($res['reason'] ?? $res['msg'] ?? '提交失败');
            return ['ok' => false, 'upstream_order_no' => null, 'error' => $reason, 'raw' => $res];
        }

        return [
            'ok'                => true,
            'upstream_order_no' => (string) ($res['apiorder'] ?? ''),
            'raw'               => $res,
        ];
    }

    // ------------------------------------------------------------------
    // 查单
    // ------------------------------------------------------------------

    public function queryOrders(array $apiOrderIds): array
    {
        $out = [];
        foreach ($apiOrderIds as $key => $upstreamNo) {
            $upstreamNo = trim((string) $upstreamNo);
            if ($upstreamNo === '') continue;

            try {
                $res = $this->postForm(self::API_QUERY, array_merge($this->baseParams(), [
                    'api_sn' => $upstreamNo,
                ]));
            } catch (ChannelHttpException) {
                continue;
            }

            if ((string) ($res['code'] ?? '') !== '200') {
                continue;
            }

            $status = (string) ($res['order_status'] ?? '');
            $mapped = self::STATUS_MAP[$status] ?? ['local' => null, 'ship' => null];

            // 物流：「顺丰快递 SF1613919984815」
            [$company, $no] = self::splitExpress((string) ($res['order_Express'] ?? ''));

            $out[$key] = array_filter([
                'status'                => $mapped['local'],
                'upstream_order_status' => $status,
                'ship_status'           => $mapped['ship'],
                'express'               => $company,
                'express_no'            => $no,
                'select_number'         => (string) ($res['plan_mobile'] ?? '') ?: null,
                'remark'                => (string) ($res['api_reason'] ?? '') ?: null,
                'recharge_amount'       => (string) ($res['recharge_amount'] ?? '') ?: null,
            ], fn($v) => $v !== null && $v !== '');
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // 照片补传（独立接口）
    // ------------------------------------------------------------------

    /**
     * 单独上传照片到上游：POST /order/api/haoteam/getimg
     *
     * 与提单不同，这里必须带 order_id（上游订单号），一次传三张。
     * 本方法实现 ChannelInterface::uploadPhoto 的单张语义，
     * 实际批量补传走 resendPhotos()。
     */
    public function uploadPhoto(PhotoAsset $photo, string $orderNumber = ''): string
    {
        if ($orderNumber === '') {
            throw new ChannelHttpException('极团补传照片必须提供上游订单号');
        }

        $multipart = [
            ['name' => 'order_id', 'contents' => $orderNumber],
            ['name' => 'apiuser', 'contents' => (string) $this->cred('apiuser')],
            ['name' => 'apipwd', 'contents' => $this->md5Pwd()],
            ['name' => 'face', 'contents' => $photo->binary(),
             'filename' => $photo->filename(),
             'headers' => ['Content-Type' => $photo->mime()]],
        ];

        $res = $this->postMultipart(self::API_UPLOAD_PHOTO, $multipart);
        if ((string) ($res['code'] ?? '') !== '200') {
            throw new ChannelHttpException('照片上传失败: ' . ($res['msg'] ?? '未知原因'));
        }
        return (string) ($res['url'] ?? $orderNumber);
    }

    /**
     * 重传三照
     *
     * 上游要求一次传 face/back/hand 三张，所以这里不逐个调用 uploadPhoto，
     * 而是按 getimg 接口契约一次性提交。
     */
    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        $multipart = [
            ['name' => 'order_id', 'contents' => $orderNumber],
            ['name' => 'apiuser', 'contents' => (string) $this->cred('apiuser')],
            ['name' => 'apipwd', 'contents' => $this->md5Pwd()],
        ];

        $map = ['face' => 'idcard_front', 'back' => 'idcard_back', 'hand' => 'idcard_hand'];
        $attached = 0;
        foreach ($map as $field => $key) {
            $asset = $photos[$key] ?? null;
            if ($asset instanceof PhotoAsset) {
                $multipart[] = [
                    'name'     => $field,
                    'contents' => $asset->binary(),
                    'filename' => $asset->filename(),
                    'headers'  => ['Content-Type' => $asset->mime()],
                ];
                $attached++;
            } elseif (is_string($asset) && $asset !== '') {
                // 兼容直接传 URL 的调用方：现场下载
                $obj = PhotoAsset::fromStored($asset);
                if ($obj !== null) {
                    $multipart[] = [
                        'name'     => $field,
                        'contents' => $obj->binary(),
                        'filename' => $obj->filename(),
                        'headers'  => ['Content-Type' => $obj->mime()],
                    ];
                    $attached++;
                }
            }
        }

        if ($attached === 0) {
            return false;
        }

        try {
            $res = $this->postMultipart(self::API_UPLOAD_PHOTO, $multipart);
            return (string) ($res['code'] ?? '') === '200';
        } catch (ChannelHttpException) {
            return false;
        }
    }

    // ------------------------------------------------------------------
    // 回调
    // ------------------------------------------------------------------

    /**
     * 订单回调（JSON POST）
     *
     * 验签：ApiKey = 我方密钥 MD5 后大写，需严格比对。
     * 注意：回调参数里 api_xid 才是我方订单号，order_id 是上游单号。
     */
    public function parseOrderCallback(array $params): ?array
    {
        $apiKey = strtoupper((string) ($params['ApiKey'] ?? ''));
        if ($apiKey === '' || !hash_equals(strtoupper($this->md5Pwd()), $apiKey)) {
            return null;
        }

        $apiOrderId = (string) ($params['api_xid'] ?? '');
        if ($apiOrderId === '') {
            return null;
        }

        $status = (string) ($params['order_status'] ?? '');
        $mapped = self::STATUS_MAP[$status] ?? ['local' => null, 'ship' => null];
        [$company, $no] = self::splitExpress((string) ($params['order_Express'] ?? ''));

        return [
            'api_order_id'          => $apiOrderId,
            'channel_order_no'      => (string) ($params['order_id'] ?? ''),
            'status'                => $mapped['local'],
            'upstream_order_status' => $status,
            'ship_status'           => $mapped['ship'],
            'express'               => $company,
            'express_no'            => $no,
            'select_number'         => (string) ($params['plan_mobile'] ?? ''),
            'remark'                => (string) ($params['api_reason'] ?? ''),
            'recharge_amount'       => (string) ($params['recharge_amount'] ?? ''),
        ];
    }

    public function parseProductCallback(array $params): ?array
    {
        return null; // 极团无商品上下架回调
    }

    public function verifyApiKey(string $apiKey): bool
    {
        return hash_equals(strtoupper($this->md5Pwd()), strtoupper(trim($apiKey)));
    }

    // ------------------------------------------------------------------
    // 工具
    // ------------------------------------------------------------------

    /** 「顺丰快递 SF1613919984815」→ ['顺丰快递', 'SF1613919984815'] */
    private static function splitExpress(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') return ['', ''];
        // 单号通常是最后一段「字母+数字」或纯数字
        if (preg_match('/^(.*?)\s+([A-Za-z]*\d{6,})$/', $raw, $m)) {
            return [trim($m[1]), $m[2]];
        }
        return [$raw, ''];
    }

    /** form-urlencoded POST */
    private function postForm(string $path, array $params): mixed
    {
        $res = HttpClient::postForm($this->baseUrl() . $path, $params);
        $this->logOutbound($path, $params, $res);

        $decoded = json_decode($res['body'], true);
        if ($decoded === null) {
            throw new ChannelHttpException('上游响应非 JSON: ' . mb_substr($res['body'], 0, 200));
        }
        return $decoded;
    }

    /** multipart POST */
    private function postMultipart(string $path, array $multipart): array
    {
        // 日志里记录字段名与文件大小，不记录二进制
        $summary = [];
        foreach ($multipart as $part) {
            $summary[$part['name']] = isset($part['filename'])
                ? '[file ' . strlen((string) $part['contents']) . 'B]'
                : (string) $part['contents'];
        }

        $res = HttpClient::postMultipart($this->baseUrl() . $path, $multipart, 40);
        $this->logOutbound($path, $summary, $res);

        $decoded = json_decode($res['body'], true);
        if (!is_array($decoded)) {
            throw new ChannelHttpException('上游响应非 JSON: ' . mb_substr($res['body'], 0, 200));
        }
        return $decoded;
    }
}
