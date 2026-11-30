<?php
declare(strict_types=1);

namespace app\service\pay;

/**
 * 支付通道统一接口
 *
 * 每个通道支持多个「场景」（见 PayCapabilities），create() 需带 scene 参数。
 * 返回统一的 pay_type，前端按此渲染：
 *   - redirect  直接跳转 pay_url（WAP/Page/H5/易支付 jump）
 *   - qrcode    展示二维码 qr_content（Native/当面付 precreate/易支付 qrcode）
 *   - jsapi     前端用 jsapi_params 调起（微信 WeixinJSBridge）
 *   - app       返回 app_params 给原生 App SDK
 */
interface PayInterface
{
    /**
     * 创建支付
     *
     * @param array{order_no:string, amount:float, subject:string, ip:string} $order
     * @param string $scene   场景：wap/page/native/h5/jsapi/app/jump/qrcode
     * @param array  $extra   场景附加参数，如 jsapi 需要 openid
     * @return array{
     *   ok:bool, pay_type:string, pay_url?:string, qr_content?:string,
     *   jsapi_params?:array, app_params?:array, transaction_id?:string,
     *   msg?:string, raw?:array
     * }
     */
    public function create(array $order, string $scene = '', array $extra = []): array;

    /**
     * 校验回调并解析出统一结构
     * @return array{ok:bool, order_no:string, amount:float, transaction_id:string, raw:array, reply:string}
     */
    public function notify(array $params): array;

    /**
     * 申请退款
     *
     * @param array $refund {
     *   order_no: string   我方订单号（商户单号）
     *   amount: float      退款金额（元）
     *   total: float       原订单金额（元）
     *   transaction_id: string 原交易号（部分通道必需）
     *   reason: string     退款原因
     *   refund_no: string  退款单号（我方生成，保证唯一）
     * }
     * @return array{ok:bool, refund_id?:string, status?:string, msg?:string, raw?:array}
     */
    public function refund(array $refund): array;

    /**
     * 主动查询支付状态
     *
     * 用于回调丢失/延迟时后台手动核对，不依赖回调。
     *
     * @param array $order {order_no:string, amount:float, transaction_id?:string}
     * @return array{
     *   supported:bool, paid:bool,
     *   status:string,
     *   amount:float, transaction_id:string,
     *   msg:string, raw:array
     * }
     */
    public function query(array $order): array;

    /** 该通道支持的场景键 */
    public static function scenes(): array;
}
