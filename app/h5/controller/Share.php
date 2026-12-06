<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\http\HttpClient;
use app\service\ProductPoster;
use app\service\SettingService;
use think\facade\Db;
use think\Request;

/**
 * C 端：分享海报配置
 *
 * 海报由前端 Canvas 合成（底图 + 二维码 + 产品主图），后端只提供：
 *   - 底图 URL
 *   - 二维码/主图的位置（0-1 比例，换底图不用改代码）
 *   - 可选的销售渠道列表（该用户名下的）
 */
class Share extends BaseController
{
    /** 默认坐标（settings 未配置时兜底） */
    private const DEFAULTS = [
        'shop_bg'     => '/storage/poster/shop-default.png',
        'product_bg'  => '/storage/poster/product-default.png',
        'shop_qr'     => ['x' => 0.262, 'y' => 0.146, 'w' => 0.480, 'h' => 0.350],
        'product_qr'  => ['x' => 0.011, 'y' => 0.742, 'w' => 0.354, 'h' => 0.250],
        'product_img' => ['x' => 0.0,  'y' => 0.0,  'w' => 1.0,  'h' => 0.7273],
    ];

    /**
     * GET /h5/share/config?u=s1
     * 返回底图、坐标、可选渠道、店铺链接
     */
    public function config(Request $request)
    {
        $cfg = SettingService::get('poster_config', []);
        if (!is_array($cfg) || $cfg === []) {
            $cfg = self::DEFAULTS;
        }
        // 与默认值深度合并，保证新增子键有默认
        $cfg = array_replace_recursive(self::DEFAULTS, $cfg);

        $siteUrl = rtrim((string) SettingService::get('site_url', ''), '/');
        if ($siteUrl === '') {
            $siteUrl = $request->domain();
        }

        // 当前用户（?u=）
        $shopCode = strtolower(trim((string) $request->get('u', '')));
        $owner = null;
        if ($shopCode !== '' && preg_match('/^[a-z0-9_-]{1,16}$/', $shopCode)) {
            $owner = Db::name('admins')
                ->where('shop_code', $shopCode)
                ->field('id, name, status')
                ->find();
            if ($owner && (int) $owner['status'] !== 1) {
                $owner = null;
            }
        }

        // 该用户名下的销售渠道（用于海报切换）
        $channels = [];
        if ($owner) {
            $channels = Db::name('sales_channels')
                ->where('owner_id', (int) $owner['id'])
                ->where('status', 1)
                ->field('id, code, name')
                ->order('sort', 'desc')->order('id', 'desc')
                ->select()->toArray();
            foreach ($channels as &$c) {
                $c['id'] = (int) $c['id'];
            }
        }

        // 店铺信息（海报上可展示店名）
        $shopName = (string) SettingService::get('site_name', '');
        if ($owner) {
            $override = Db::name('admins')->where('id', (int) $owner['id'])->value('shop_config');
            $o = is_string($override) ? (json_decode($override, true) ?: []) : [];
            if (!empty($o['site_name'])) {
                $shopName = (string) $o['site_name'];
            }
        }

        return json_ok([
            'base'       => $siteUrl,
            'shop_name'  => $shopName,
            'owner_name' => $owner ? (string) $owner['name'] : '',
            'owner_code' => $owner ? $shopCode : '',
            'channels'   => $channels,
            'poster'     => [
                'shop_bg'     => (string) $cfg['shop_bg'],
                'product_bg'  => (string) $cfg['product_bg'],
                'shop_qr'     => array_map('floatval', $cfg['shop_qr']),
                'product_qr'  => array_map('floatval', $cfg['product_qr']),
                'product_img' => array_map('floatval', $cfg['product_img']),
            ],
        ]);
    }

    /**
     * GET /h5/share/product?id=8&u=s1
     * 产品海报需要的数据（产品名/主图/价格 + 落地链接）
     */
    public function product(Request $request)
    {
        $id = (int) $request->get('id', 0);
        $row = Db::name('products')->where('id', $id)->where('status', 1)
            ->field('id, title, subtitle, cover_img, sale_price, monthly_fee, product_type')
            ->find();
        if (!$row) {
            return json_fail(404, '产品不存在或已下架');
        }
        return json_ok([
            'id'           => (int) $row['id'],
            'title'        => (string) $row['title'],
            'cover_img'    => (string) ($row['cover_img'] ?? ''),
            'monthly_fee'  => $row['monthly_fee'],
            'product_type' => (string) $row['product_type'],
        ]);
    }

    /**
     * GET /h5/share/productImage?id=3
     *
     * 产品封面可能来自上游外链，外链没有 CORS 时 Canvas 无法绘制。
     * 这里只按产品 ID 读取已入库的 cover_img，再同源输出，避免前端传任意 URL。
     */
    public function productImage(Request $request)
    {
        $id = (int) $request->get('id', 0);
        if ($id <= 0) {
            return response('', 404);
        }
        $row = Db::name('products')->where('id', $id)->find();
        if (!$row) {
            return response('', 404);
        }
        $cover = trim((string) ($row['cover_img'] ?? ''));

        // 未上传封面：用同风格 SVG 主图兜底，保证分享海报仍有产品主图。
        // 设备商品不使用图文模板，保持原来的无主图行为。
        if ($cover === '') {
            if ((string) ($row['product_type'] ?? '') === 'device') {
                return response('', 404);
            }
            return response(ProductPoster::svg($row), 200, [
                'Content-Type'  => 'image/svg+xml; charset=utf-8',
                'Cache-Control' => 'public, max-age=3600',
            ]);
        }

        $headers = [
            'Content-Type'  => 'image/jpeg',
            'Cache-Control' => 'public, max-age=3600',
        ];

        // 本地 /storage 文件
        if (!preg_match('#^https?://#i', $cover)) {
            $publicRoot = realpath(public_path());
            $path = realpath(public_path() . ltrim($cover, '/'));
            if (!$path || !$publicRoot || !str_starts_with($path, $publicRoot) || !is_file($path)) {
                return response('', 404);
            }
            $mime = function_exists('mime_content_type') ? (string) mime_content_type($path) : '';
            if ($mime !== '') {
                $headers['Content-Type'] = $mime;
            }
            return response((string) file_get_contents($path), 200, $headers);
        }

        // 上游外链：服务端拉取后同源输出（仅限已入库的产品封面）
        if (!filter_var($cover, FILTER_VALIDATE_URL)) {
            return response('', 404);
        }
        try {
            $res = HttpClient::get($cover, 15);
            $body = (string) ($res['body'] ?? '');
            $type = strtolower(trim(explode(';', (string) ($res['content_type'] ?? ''))[0]));
            if ((int) ($res['http_code'] ?? 0) !== 200 || $body === '' || strlen($body) > 8 * 1024 * 1024) {
                return response('', 404);
            }
            if (str_starts_with($type, 'image/')) {
                $headers['Content-Type'] = $type;
            }
            return response($body, 200, $headers);
        } catch (\Throwable) {
            return response('', 404);
        }
    }
}
