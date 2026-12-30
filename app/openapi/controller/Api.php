<?php
declare(strict_types=1);

namespace app\openapi\controller;

use app\BaseController;
use app\service\OrderService;
use app\service\openapi\OpenApiHelper;
use app\service\openapi\OrderApiService;
use app\service\openapi\ProductService;
use think\facade\Db;
use think\facade\Log;
use think\Request;

/**
 * 开放 API 对外接口（/openapi/v1/*）
 */
class Api extends BaseController
{
    public function products(Request $request)
    {
        return $this->handle($request, 'product', fn(array $channel, array $input) => ProductService::handle($channel, $input));
    }

    public function numbers(Request $request)
    {
        return $this->handle($request, 'number', fn(array $channel, array $input) => ProductService::selectNumbers($channel, $input));
    }

    public function createOrder(Request $request)
    {
        return $this->handle($request, 'order', function (array $channel, array $input) use ($request) {
            $res = OrderApiService::create($channel, $input, (string) $request->ip(), (string) $request->header('user-agent', ''));
            $order = $res['order'];
            $status = (int) ($order['status'] ?? 1);
            return [
                'data' => [
                    'order_no'      => (string) ($order['order_no'] ?? ''),
                    'api_order_id'  => (string) ($order['api_order_id'] ?? ($input['api_order_id'] ?? '')),
                    'spec_id'       => isset($order['spec_id']) && $order['spec_id'] !== null && $order['spec_id'] !== ''
                        ? (int) $order['spec_id'] : null,
                    'spec_name'     => (string) ($order['spec_name'] ?? ''),
                    'status'        => $status,
                    'status_text'   => OrderService::STATUS_LABELS[$status] ?? '',
                    'pay_amount'    => number_format((float) ($order['pay_amount'] ?? 0), 2, '.', ''),
                    'created_at'    => (string) ($order['created_at'] ?? ''),
                    'existing'      => (bool) ($res['existing'] ?? false),
                ],
                'msg' => !empty($res['existing']) ? '订单已存在，返回已有订单' : '下单成功',
            ];
        });
    }

    public function queryOrders(Request $request)
    {
        return $this->handle($request, 'query', fn(array $channel, array $input) => OrderApiService::query($channel, $input));
    }

    public function resendPhotos(Request $request)
    {
        return $this->handle($request, 'photo', fn(array $channel, array $input) => OrderApiService::resendPhotos($channel, $input));
    }

    public function ping(Request $request)
    {
        return $this->handle($request, '', function (array $channel) {
            $sc = !empty($channel['sales_channel_id'])
                ? Db::name('sales_channels')->where('id', (int) $channel['sales_channel_id'])->field('id,code,name')->find()
                : null;
            return [
                'client_id'          => (int) $channel['id'],
                'client_name'        => (string) $channel['name'],
                'sales_channel_code' => (string) (($sc['code'] ?? '')),
                'sales_channel_name' => (string) (($sc['name'] ?? '')),
                'scopes'             => OpenApiHelper::scopesOf($channel),
                'balance'            => number_format((float) ($channel['api_balance'] ?? 0), 2, '.', ''),
                'photo_mode'         => (string) ($channel['api_photo_mode'] ?? 'transfer'),
                'server_time'        => date('Y-m-d H:i:s'),
            ];
        });
    }

    private function handle(Request $request, string $scope, callable $fn)
    {
        $channel = $request->openApiClient ?? $request->openApiChannel ?? null;
        if (!is_array($channel)) {
            return json_fail(401, '未通过 API 鉴权');
        }
        if ($scope !== '' && !OpenApiHelper::hasScope($channel, $scope)) {
            return json_fail(403, '当前 API 客户端未开通该接口权限');
        }
        $raw = (string) $request->getContent();
        $input = json_decode($raw, true);
        if (!is_array($input)) {
            $post = $request->post();
            $input = is_array($post) ? $post : [];
        }
        try {
            $result = $fn($channel, $input);
            if (is_array($result) && array_key_exists('data', $result) && array_key_exists('msg', $result)) {
                return json_ok($result['data'], (string) $result['msg']);
            }
            return json_ok($result);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('[openapi] ' . $request->pathinfo() . ': ' . $e->getMessage());
            return json_fail(500, '服务器内部错误，请稍后重试');
        }
    }
}
