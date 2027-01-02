<?php
declare(strict_types=1);

namespace app\service\channel;

use app\service\storage\PhotoAsset;

/**
 * 渠道适配器统一契约（多上游核心，见 AGENTS.md 四）
 *
 * 约定：
 * - 所有出站请求的日志由 AbstractChannel 统一落 channel_logs
 * - 状态字典映射（上游状态 → 本地状态）由各适配器自行维护
 * - 方法入参/出参使用标准化数组，键名见各方法注释，渠道差异全部收敛在适配器内
 */
interface ChannelInterface
{
    /** 核心能力标识（capabilities() 的键） */
    public const CAP_CATALOG             = 'catalog';              // 产品拉取
    public const CAP_CATALOG_SKU         = 'catalog_sku';          // 产品多规格
    public const CAP_PRODUCT_SYNC        = 'product_sync';         // 商品目录同步（定时/手动对账）
    public const CAP_NUMBERS             = 'numbers';              // 选号
    public const CAP_NUMBERS_META        = 'numbers_meta';         // 选号附加信息（numberId/checkCode 等）
    public const CAP_SUBMIT              = 'submit';               // 下单
    public const CAP_SUBMIT_SKU          = 'submit_sku';           // 下单传 SKU
    public const CAP_SUBMIT_NUMBER_META  = 'submit_number_meta';   // 下单传选号附加信息
    public const CAP_SUBMIT_CALLBACK_URL = 'submit_callback_url';  // 下单传回调地址
    public const CAP_CALLBACK_ORDER      = 'callback_order';       // 订单回调
    public const CAP_CALLBACK_PRODUCT    = 'callback_product';     // 商品上下架回调
    public const CAP_QUERY               = 'query';                // 查单
    public const CAP_PHOTOS_RESEND       = 'photos_resend';        // 补传照片
    public const CAP_PHOTOS_UPLOAD       = 'photos_upload';        // 独立照片上传
    public const CAP_PHOTOS_INLINE       = 'photos_inline_submit'; // 照片随下单自动提交

    /**
     * 能力声明（唯一事实来源）
     *
     * 业务层/后台/定时任务按此决定是否允许调用，禁止再靠「返回空数组/false」判断。
     * 额外元信息：callback_ack（成功应答格式）、callback_ping_ack（GET 连通性测试应答）、
     * photos_mode（url/base64/multipart）、query_batch（单次查单上限）。
     */
    public static function capabilities(): array;

    /**
     * 拉取上游产品列表
     * 出参：['list' => 上游原始产品数组, 'total' => int]
     */
    public function queryProducts(int $page, int $pageSize = 20, array $filters = []): array;

    /**
     * 上游产品原始结构 → 本地产品草稿字段（导入用）
     * 出参键：product_type/title/subtitle/operator/contract_period/age_min/age_max/rebate_type/
     *         upstream_commission/settlement_note/location_desc/delivery_method/
     *         need_select_number/need_sms_code/need_idcard_photos/need_photo4/photo4_title/photo4_prompt/
     *         channel_product_code/is_sku/cover_img/upstream_raw/upstream_contract_id
     */
    public function normalizeProduct(array $raw): array;

    /**
     * 为导入补齐商品详情
     *
     * 同步任务会用轻量列表拉取在售目录（不带逐商品详情），只有发现本地不存在、
     * 需要新建导入的商品时才调用本方法补齐详情/配置字段。
     */
    public function enrichProductForImport(array $raw): array;

    /**
     * 获取产品多规格列表
     * 出参：[['id'=>.., 'name'=>.., 'commission'=>.., 'is_default'=>bool], ...]
     */
    public function getSkuList(string $productCode): array;

    /**
     * 获取可选号码
     * 出参：手机号字符串数组
     */
    public function selectNumbers(string $productCode, string $province, string $city, int $page = 1, string $searchName = ''): array;

    /**
     * 提交订单（提单）
     * 入参标准化键：api_order_id/product_code/receiver_name/receiver_phone/receiver_idcard/
     *   receiver_province/receiver_city/receiver_district/receiver_address/
     *   select_number?/photos?{idcard_front,idcard_back,idcard_hand,photo4: url}/product_sku_id?
     * 出参：['ok' => bool, 'upstream_order_no' => ?string, 'error' => ?string, 'raw' => array]
     */
    public function submitOrder(array $order): array;

    /**
     * 查单使用的单号类型
     *
     * api_order_id  → 我方系统订单号 orders.order_no（大多数上游，重推不变）
     * channel_order_no → 上游返回的订单号（极团 api_sn）
     */
    public function queryKey(): string;

    /**
     * 批量查询上游订单（对账/补偿，单次 ≤50）
     * 出参：[apiOrderId => [status,number_status,financial_status,financial_reason,express,express_no,remark,
     *                          activation_time,recharge_amount,iccid,channel_order_no]]（查不到的键缺失）
     */
    public function queryOrders(array $apiOrderIds): array;

    /**
     * 重传三照/第四照
     * 入参：orderNumber + photos{picFaceUrl,picBackUrl,picHandUrl,fourPhotos?}（均为外链 URL）
     */
    public function resendPhotos(string $orderNumber, array $photos): bool;

    /**
     * 解析订单回调参数 → 标准化结构；apiKey 校验失败返回 null
     * 出参键：api_order_id/channel_order_no/status(本地状态)/upstream_order_status/
     *         number_status/financial_status/financial_reason/express/express_no/
     *         select_number/remark/activation_time/recharge_amount/iccid
     */
    public function parseOrderCallback(array $params): ?array;

    /**
     * 主动查询上游在售商品编码（商品目录对账/兼容旧逻辑）
     *
     * 返回「上游当前在售」的商品编码数组；本地有、返回里没有 → 视为已下架。
     *
     * @return string[]
     */
    public function productCodesOnSale(): array;

    /**
     * 解析商品上下架回调；非法返回 null
     * 出参：['channel_product_code' => .., 'upstream_status' => 1|2]
     *     （upstream_status 仅用于回调判断是否要同步下架，不再入库）
     */
    public function parseProductCallback(array $params): ?array;

    /** 当前渠道配置的 apiKey 是否与回调/请求携带的一致 */
    public function verifyApiKey(string $apiKey): bool;

    /**
     * 照片提交方式
     *
     *   url       → 把照片的公网 URL 放进请求参数（卡业/广梦/光梦/敢探号）
     *   base64    → 把照片转 base64 放进请求参数（172）
     *   multipart → 照片作为文件字段随表单上传（极团）
     *
     * 由框架按此值决定传给适配器的 photos 数组里放什么：
     *   url       → string（已解析的完整 URL）
     *   base64    → string（含 data:image 前缀）
     *   multipart → PhotoAsset 对象（适配器自行取 binary()/filename()）
     */
    public function photoMode(): string;

    /**
     * 单独上传一张照片到上游，返回上游的资源标识（URL / media_id）
     *
     * 仅当上游提供「独立的照片上传接口」时需要实现（如极团的 getimg 补传接口）。
     * 若上游是「随提单一起传文件」（multipart），不需要实现本方法。
     *
     * @param \app\service\storage\PhotoAsset $photo
     * @param string $orderNumber 上游订单号（补传场景必传）
     */
    public function uploadPhoto(PhotoAsset $photo, string $orderNumber = ''): string;

    /** 适配器显示名（渠道表单下拉用） */
    public static function adapterName(): string;

    /** 适配器简短说明（渠道表单提示用） */
    public static function adapterDescription(): string;

    /**
     * 该适配器需要的凭证/配置字段声明（后台"新增渠道"表单据此动态生成）
     *
     * 返回数组，每项：
     *   key      string  存储键（存 channels.credentials JSON）
     *   label    string  表单标签
     *   hint     string  字段说明（可空）
     *   type     string  控件类型：text | password | url | textarea | number | select
     *   required bool    是否必填
     *   secret   bool    是否敏感（脱敏展示、编辑留空不改）
     *   default  mixed   默认值（可空）
     *   options  array   type=select 时的选项 [{label, value}]
     *
     * 示例（广梦云）：app_id + api_key + base_url + (可选) promo_code
     */
    public static function credentialsSchema(): array;
}
