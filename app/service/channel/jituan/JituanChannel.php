<?php
declare(strict_types=1);

namespace app\service\channel\jituan;

use app\service\channel\AbstractChannel;
use app\service\http\ChannelHttpException;
use app\service\http\HttpClient;
use app\service\storage\PhotoAsset;
use think\facade\Cache;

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
 *  5. 照片：随提单以文件字段上传 face/back/hand，第四照字段为 custom（≤2MB）；另有 getimg 接口补传
 *  6. 回调：JSON POST，携带 ApiKey = 我方密钥 MD5 后大写，需比对验签；成功必须返回小写 success
 *  7. 响应：code=200 成功（成功无 msg/error 字段）；其他状态一律拒绝，失败原因在 reason 字段
 *  8. 状态：中文状态串（待处理/已提交/待发货/已发货/已激活/待传照片/审核失败/订单终止）
 *  9. 选号：部分产品 gethao 返回「号码=>checkCode 密文」对象，提单时必须带回 checkCode
 */
class JituanChannel extends AbstractChannel
{
    public static function capabilities(): array
    {
        $caps = parent::capabilities();
        return array_replace($caps, [
            self::CAP_CATALOG             => true,
            self::CAP_PRODUCT_SYNC        => true,
            self::CAP_NUMBERS             => true,
            self::CAP_NUMBERS_META        => true,
            self::CAP_SUBMIT              => true,
            self::CAP_SUBMIT_CALLBACK_URL => true,
            self::CAP_SUBMIT_NUMBER_META  => true,
            self::CAP_CALLBACK_ORDER      => true,
            self::CAP_QUERY               => true,
            self::CAP_PHOTOS_RESEND       => true,
            self::CAP_PHOTOS_UPLOAD       => true,
            self::CAP_PHOTOS_INLINE       => true,
            'query_batch'  => 1,
            // 文档核实：订单回调需立即返回小写 success，否则 10 分钟后重推、再失败停止
            'callback_ack' => 'success',
            'photos_mode'  => 'multipart',
        ]);
    }

    private const API_PRODUCTS      = '/order/api/haoteam/getlist';
    private const API_NUMBERS       = '/order/api/haoteam/gethao';
    private const API_SUBMIT        = '/order/api/haoteam/pushorder';
    private const API_QUERY         = '/order/api/haoteam/haoteamquery';
    private const API_UPLOAD_PHOTO  = '/order/api/haoteam/getimg';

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
        return '号卡极团';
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

    /** 查单用上游订单号（api_sn），不是我们的 api_xid */
    public function queryKey(): string
    {
        return 'channel_order_no';
    }

    /** apipwd 统一 md5 后使用 */
    private function md5Pwd(): string
    {
        return md5((string) $this->cred('apipwd'));
    }

    /** 选号密文缓存键：部分产品选号返回 checkCode，提单时需带回 */
    private static function checkCodeCacheKey(int $channelId, string $productCode, string $number): string
    {
        return 'jituan_checkcode:' . $channelId . ':' . md5($productCode . '|' . $number);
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

        // 上游不支持按编码单查，本地过滤（导入/同步都依赖）
        if (!empty($filters['productNumber'])) {
            $code = (string) $filters['productNumber'];
            $list = array_values(array_filter($list, fn($r) => (string) ($r['id'] ?? '') === $code));
        }

        // 导入弹窗的关键词/运营商筛选（上游不支持，本地过滤后再分页）
        $list = self::filterProductRows($list, $filters, fn ($r) => $this->normalizeProduct($r));

        $total = count($list);
        $offset = max(0, ($page - 1) * $pageSize);
        $slice = array_slice($list, $offset, $pageSize);

        return ['list' => $slice, 'total' => $total];
    }

    public function normalizeProduct(array $raw): array
    {
        $rule   = $this->parseRule((string) ($raw['shop_rule'] ?? ''));
        $photos = (int) ($raw['shop_photos'] ?? 0);
        $tagList = array_values(array_filter(array_map(
            'trim',
            preg_split('/[,，]/u', (string) ($raw['shop_tag'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: []
        )));

        // 上游结构化资费优先；为 0 时再从描述抠
        $monthly = (int) ($raw['monthly_rent'] ?? 0) > 0
            ? (string) $raw['monthly_rent']
            : self::extractFee((string) ($raw['shop_des'] ?? ''));
        $general = (int) ($raw['general_flow'] ?? 0) > 0
            ? (string) $raw['general_flow'] . 'G'
            : self::extractData((string) ($raw['shop_des'] ?? ''), '通用');
        $directional = (int) ($raw['directed_flow'] ?? 0) > 0
            ? (string) $raw['directed_flow'] . 'G'
            : self::extractData((string) ($raw['shop_des'] ?? ''), '定向');
        $voice = (int) ($raw['call_minutes'] ?? 0) > 0
            ? (string) $raw['call_minutes'] . '分钟'
            : self::extractVoice((string) ($raw['shop_des'] ?? ''));

        $location = (string) ($rule['套餐归属'] ?? '');
        if ($location === '' && !empty($raw['area'])) {
            $location = (string) $raw['area'];
        }

        $rebate = match ((string) ($raw['shop_money'] ?? '0')) {
            '1' => 2,
            '2' => 1,
            default => 1,
        };

        $commission = (float) ($raw['shop_bkge'] ?? 0);

        return [
            'channel_product_code' => (string) ($raw['id'] ?? ''),
            'product_type'         => 'sim',
            'title'                => (string) ($raw['shop_name'] ?? ''),
            'subtitle'             => mb_substr((string) ($raw['shop_des'] ?? ''), 0, 200),
            'selling_points'       => array_slice($tagList, 0, 6),
            'operator'             => self::OPERATOR_MAP[(string) ($raw['shop_yys'] ?? '')] ?? null,
            'cover_img'            => $this->absoluteUrl((string) ($raw['shop_img'] ?? '')),
            'detail_content'       => $this->normalizeHtml((string) ($raw['shop_link'] ?? '')),
            'monthly_fee'          => $monthly,
            'data_general'         => $general,
            'data_directional'     => $directional,
            'voice_minutes'        => $voice,
            'contract_period'      => (string) ($rule['套餐合约'] ?? '') ?: null,
            'rebate_type'          => $rebate,
            'upstream_commission'  => $commission > 0 ? $commission : null,
            'settlement_note'      => mb_substr((string) ($rule['其他备注'] ?? ''), 0, 255) ?: null,
            'location_desc'        => mb_substr($location, 0, 100) ?: null,
            'delivery_method'      => mb_substr((string) ($rule['配送方式'] ?? ''), 0, 50) ?: null,
            'activation_desc'      => !empty($rule['开卡方式'])
                ? '<p>' . htmlspecialchars((string) $rule['开卡方式'], ENT_QUOTES, 'UTF-8') . '</p>' : null,
            'first_charge_desc'    => (string) ($rule['首充渠道'] ?? '') ?: null,
            'service_regions'      => $this->mapServiceRegions($raw),
            'age_min'              => isset($raw['min_age']) && $raw['min_age'] !== '' ? (int) $raw['min_age'] : null,
            'age_max'              => isset($raw['max_age']) && $raw['max_age'] !== '' ? (int) $raw['max_age'] : null,
            'need_select_number'   => (string) ($raw['shop_number'] ?? '') !== '' ? 1 : 0,
            // shop_photos: 0 无 / 1 三照 / 2 四照（四照时 otherphoto 是自定义照片标题）
            'need_idcard_photos'   => $photos > 0 ? 1 : 0,
            'need_photo4'          => $photos === 2 ? 1 : 0,
            'photo4_title'         => $photos === 2 && !empty($raw['otherphoto']) ? mb_substr((string) $raw['otherphoto'], 0, 100) : null,
            'need_sms_code'        => 0,
            'upstream_raw'         => $raw,
        ];
    }

    /** 规则 HTML 解析成 key=>value（套餐归属/配送方式/开卡方式/首充渠道/套餐合约/其他备注…） */
    private function parseRule(string $html): array
    {
        if ($html === '') {
            return [];
        }
        $html = str_ireplace(['<br>', '<br/>', '<br />', '</p>'], "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
        $out = [];
        foreach (preg_split('/\n+/u', $text) ?: [] as $line) {
            if (preg_match('/^\s*([^：:]{2,12})[：:]\s*(.*)$/u', $line, $m)) {
                $out[trim($m[1])] = trim($m[2]);
            }
        }
        return $out;
    }

    /** 详情 HTML 里的相对图片补全域名 */
    private function normalizeHtml(string $html): ?string
    {
        if ($html === '') {
            return null;
        }
        $base = $this->baseUrl();
        $html = preg_replace_callback('/src=([\'"])(\/[^\'"]+)/i', fn($m) => 'src=' . $m[1] . $base . $m[2], $html);
        return $html;
    }

    /** shop_img / 图片路径 → 绝对 URL */
    private function absoluteUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }
        return rtrim($this->baseUrl(), '/') . '/' . ltrim($url, '/');
    }

    /**
     * 可发地区：shop_provinces 是允许省份，shop_citys 是允许城市
     *
     * 省为空 = 全国可发；单省 + 城市列表 → 精确到市；多省 → 整省可发。
     */
    private function mapServiceRegions(array $raw): ?array
    {
        $provinceNames = array_values(array_filter(array_map('trim', preg_split('/[,，]/u', (string) ($raw['shop_provinces'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [])));
        if ($provinceNames === []) {
            return null;
        }
        $cityNames = array_values(array_filter(array_map('trim', preg_split('/[,，]/u', (string) ($raw['shop_citys'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [])));

        $out = [];
        foreach ($provinceNames as $province) {
            $pcode = \app\service\Region::codeByName($province, 1);
            if ($pcode === '') {
                continue;
            }
            if (count($provinceNames) === 1 && $cityNames !== []) {
                $cities = [];
                foreach ($cityNames as $city) {
                    $ccode = \app\service\Region::codeByName($city, 2, $pcode);
                    if ($ccode !== '') {
                        $cities[] = $ccode;
                    }
                }
                $out[$pcode] = array_values(array_unique($cities));
            } else {
                $out[$pcode] = [];
            }
        }
        return $out !== [] ? $out : null;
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

        // 统一契约：返回号码字符串数组。
        // 文档：普通返回 ["号码", ...]；部分产品返回 {"号码": "checkCode 密文", ...}，提单时必须带 checkCode
        $numbers = [];
        $checkCodes = [];
        if (!array_is_list($rows)) {
            foreach ($rows as $number => $checkCode) {
                $number = trim((string) $number);
                if ($number === '') {
                    continue;
                }
                $numbers[] = $number;
                if (is_scalar($checkCode) && trim((string) $checkCode) !== '') {
                    $checkCodes[$number] = trim((string) $checkCode);
                }
            }
        } else {
            foreach ($rows as $item) {
                $number = is_string($item)
                    ? $item
                    : (string) (is_array($item) ? ($item['number'] ?? $item['haoma'] ?? '') : '');
                $number = trim($number);
                if ($number === '') {
                    continue;
                }
                $numbers[] = $number;
                $code = is_array($item) ? trim((string) ($item['checkCode'] ?? '')) : '';
                if ($code !== '') {
                    $checkCodes[$number] = $code;
                }
            }
        }
        if ($checkCodes !== []) {
            $cache = Cache::store('file');
            foreach ($checkCodes as $number => $code) {
                $cache->set(self::checkCodeCacheKey($this->channelId, $productCode, $number), $code, 604800);
            }
        }

        if ($searchName !== '') {
            $numbers = array_values(array_filter(
                $numbers,
                fn($n) => str_contains($n, $searchName)
            ));
        }

        return array_values(array_unique($numbers));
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
            $number = (string) $order['select_number'];
            $multipart[] = ['name' => 'haoma', 'contents' => $number];
            // 选号接口返回过 checkCode 的产品，提单必须带回对应密文
            $checkCode = (string) Cache::store('file')->get(
                self::checkCodeCacheKey($this->channelId, (string) ($order['product_code'] ?? ''), $number),
                ''
            );
            if ($checkCode !== '') {
                $multipart[] = ['name' => 'checkCode', 'contents' => $checkCode];
            }
        }
        if (!empty($order['callback_url'])) {
            $multipart[] = ['name' => 'callbackurl', 'contents' => (string) $order['callback_url']];
        }

        // 照片文件：三照 face/back/hand，第四照字段 custom
        foreach (['face' => 'idcard_front', 'back' => 'idcard_back', 'hand' => 'idcard_hand', 'custom' => 'photo4'] as $field => $key) {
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
            // 文档：除成功 code=200 外均为拒绝，失败原因在 reason 字段（兼容旧 msg）
            $rawReason = $res['reason'] ?? $res['msg'] ?? '';
            $reason = is_scalar($rawReason) ? trim((string) $rawReason) : '';
            if ($reason === '') {
                $reason = '提交失败（code=' . (string) ($res['code'] ?? '未知') . '）';
            }
            return ['ok' => false, 'upstream_order_no' => null, 'error' => $reason, 'raw' => $res];
        }

        // 文档成功响应为 code=200 + apiorder；同时兼容个别网关包装为 data 的情况
        $upstreamNo = trim((string) ($res['apiorder'] ?? $res['order_id'] ?? $res['order_no'] ?? ''));
        if ($upstreamNo === '' && is_array($res['data'] ?? null)) {
            $upstreamNo = trim((string) ($res['data']['apiorder'] ?? $res['data']['order_id'] ?? $res['data']['order_no'] ?? ''));
        }
        return [
            'ok'                => true,
            'upstream_order_no' => $upstreamNo,
            'error'             => null,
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
            // 极团查不到订单也返回 code=200 + msg=未查询到此订单，没有 order_status
            $status = (string) ($res['order_status'] ?? '');
            if ($status === '') {
                continue;
            }
            $mapped = self::STATUS_MAP[$status] ?? ['local' => null, 'ship' => null];

            // 物流：「顺丰快递 SF1613919984815」
            [$company, $no] = self::splitExpress((string) ($res['order_Express'] ?? ''));

            $isActive = (string) ($res['is_active'] ?? '') === '1' || $status === '已激活';
            $isRecharge = (string) ($res['is_recharge'] ?? '') === '1';
            $rechargeAmount = trim((string) ($res['recharge_amount'] ?? ''));
            $out[$key] = array_filter([
                'api_order_id'          => (string) $key,
                'upstream_status_name'  => $status,
                'channel_order_no'      => (string) ($res['order_id'] ?? '') ?: null,
                'status'                => $mapped['local'],
                'upstream_order_status' => $status,
                'ship_status'           => $mapped['ship'],
                'active_status'         => ($isActive || $isRecharge) ? 2 : null,
                'charge_status'         => $isRecharge ? 2 : null,
                'number_status'         => $isRecharge ? 3 : ($isActive ? 2 : null),
                'express'               => $company,
                'express_no'            => $no,
                'select_number'         => (string) ($res['plan_mobile'] ?? '') ?: null,
                'remark'                => (string) ($res['api_reason'] ?? '') ?: null,
                'recharge_amount'       => $rechargeAmount !== '' ? $rechargeAmount : null,
            ], fn($v) => $v !== null && $v !== '');
        }
        return $out;
    }

    /**
     * 主动查询在售商品编码（极团无上下架回调，且列表只返回在售）
     */
    public function productCodesOnSale(): array
    {
        $res = $this->queryProducts(1, 1000, ['isOnSale' => 1]);
        $codes = [];
        foreach ($res['list'] as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id !== '') {
                $codes[] = $id;
            }
        }
        return array_values(array_unique($codes));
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
     * 重传照片（三照 + 可选第四照）
     *
     * 上游要求一次传 face/back/hand，所以这里不逐个调用 uploadPhoto，
     * 而是按 getimg 接口契约一次性提交。
     * 第四照字段文档未列出，实际字段名为 custom（与提单一致）。
     */
    public function resendPhotos(string $orderNumber, array $photos): bool
    {
        $multipart = [
            ['name' => 'order_id', 'contents' => $orderNumber],
            ['name' => 'apiuser', 'contents' => (string) $this->cred('apiuser')],
            ['name' => 'apipwd', 'contents' => $this->md5Pwd()],
        ];

        $map = [
            'face'  => 'idcard_front',
            'back'  => 'idcard_back',
            'hand'  => 'idcard_hand',
            'custom' => 'photo4',
        ];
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
        $isActive = (string) ($params['is_active'] ?? '') === '1' || $status === '已激活';
        $isRecharge = (string) ($params['is_recharge'] ?? '') === '1';
        $rechargeAmount = trim((string) ($params['recharge_amount'] ?? ''));

        return [
            'api_order_id'          => $apiOrderId,
            'channel_order_no'      => (string) ($params['order_id'] ?? ''),
            'status'                => $mapped['local'],
            'upstream_order_status' => $status,
            'upstream_status_name'  => $status,
            'ship_status'           => $mapped['ship'],
            'active_status'         => ($isActive || $isRecharge) ? 2 : null,
            'charge_status'         => $isRecharge ? 2 : null,
            'number_status'         => $isRecharge ? 3 : ($isActive ? 2 : null),
            'express'               => $company,
            'express_no'            => $no,
            'select_number'         => (string) ($params['plan_mobile'] ?? ''),
            'remark'                => (string) ($params['api_reason'] ?? ''),
            'recharge_amount'       => $rechargeAmount !== '' ? $rechargeAmount : null,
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
