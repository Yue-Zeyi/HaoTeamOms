<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\http\ChannelHttpException;
use think\facade\Cache;
use think\facade\Db;
use think\Request;

/**
 * C 端：选号（转发上游，短缓存 + 限频）
 */
class Number extends BaseController
{
    /** GET /h5/number/list?productId=&province=&city=&page=&search= */
    public function list(Request $request)
    {
        $productId = (int) $request->get('productId', 0);
        $province  = trim((string) $request->get('province', ''));
        $city      = trim((string) $request->get('city', ''));
        $page      = max(1, (int) $request->get('page', 1));
        $search    = trim((string) $request->get('search', ''));

        if ($province === '' || $city === '') {
            return json_fail(422, '请先选择省份和城市');
        }

        $product = Db::name('products')
            ->where('id', $productId)->where('status', 1)
            ->where('need_select_number', 1)
            ->field('id, channel_id, channel_product_code')
            ->find();
        if (!$product) {
            return json_fail(404, '该产品不支持选号');
        }

        if (!ChannelManager::capable((int) $product['channel_id'], ChannelInterface::CAP_NUMBERS)) {
            return json_fail(422, '该产品所属渠道不支持选号');
        }
        try {
            $channel = ChannelManager::makeById((int) $product['channel_id']);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        }

        /**
         * 选号用的产品编码
         *
         * 部分上游的「选号接口」与「提单接口」产品编码不同，
         * 产品可单独配置 select_number_code；留空时回落 channel_product_code。
         */
        $numberCode = trim((string) ($product['select_number_code'] ?? '')) ?: (string) $product['channel_product_code'];

        // 短缓存（60s）：同一产品+归属地+页 的选号结果复用，减少上游压力
        $cacheKey = 'h5num:' . md5("{$numberCode}|{$province}|{$city}|{$page}|{$search}");
        $cached = Cache::store('file')->get($cacheKey);
        if (is_array($cached)) {
            return json_ok($cached);
        }

        // 缓存未命中才真正请求上游：同 IP 每分钟最多 30 次，防止刷选号配额
        $ipKey = 'h5num_ip:' . md5((string) $request->ip()) . ':' . intdiv(time(), 60);
        $ipCnt = (int) Cache::store('file')->get($ipKey, 0);
        if ($ipCnt >= 30) {
            return json_fail(429, '选号过于频繁，请稍后再试');
        }
        Cache::store('file')->set($ipKey, $ipCnt + 1, 60);

        try {
            $mobiles = $channel->selectNumbers($numberCode, $province, $city, $page, $search);
        } catch (ChannelHttpException $e) {
            return json_fail(422, '号码获取失败: ' . $e->getMessage());
        }

        $data = ['list' => $mobiles, 'page' => $page];
        Cache::store('file')->set($cacheKey, $data, 60);
        return json_ok($data);
    }
}
