<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\DataScope;
use app\service\Rbac;
use app\service\SettingService;
use think\facade\Db;
use think\Request;

/**
 * 管理端：推广链接与分享海报
 *
 * 推广员在后台生成链接/海报，再发给客户 —— C 端不提供这些入口。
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
     * GET /admin/share/config?adminId=2
     * 返回底图、坐标、该用户的店铺链接与可选渠道
     *
     * adminId 不传 = 当前登录用户（超管可指定别人生成）
     */
    public function config(Request $request)
    {
        $adminId = (int) $request->get('adminId', 0);
        if ($adminId <= 0) {
            $adminId = (int) $request->adminId;
        }
        // 非超管且无 admin.view 时，只能给自己生成
        if ($adminId !== (int) $request->adminId) {
            if ($deny = Rbac::guard($request, 'admin.view')) {
                return $deny;
            }
        }

        $admin = Db::name('admins')->where('id', $adminId)->field('id, name, shop_code, shop_config, status')->find();
        if (!$admin) {
            return json_fail(404, '用户不存在');
        }
        // 没 shop_code 的补一个（存量兼容）
        $shopCode = (string) ($admin['shop_code'] ?? '');
        if ($shopCode === '') {
            $shopCode = \app\service\ShopCode::ensure($adminId);
        }

        $cfg = SettingService::get('poster_config', []);
        if (!is_array($cfg) || $cfg === []) {
            $cfg = self::DEFAULTS;
        }
        $cfg = array_replace_recursive(self::DEFAULTS, $cfg);

        $siteUrl = rtrim((string) SettingService::get('site_url', ''), '/');
        if ($siteUrl === '') {
            $siteUrl = $request->domain();
        }

        // 渠道：只列**该用户自己名下**的（海报 /c/ 段应归到该用户）
        $channels = Db::name('sales_channels')
            ->where('status', 1)
            ->where('owner_id', $adminId)
            ->field('id, code, name')
            ->order('sort', 'desc')->order('id', 'desc')
            ->select()->toArray();
        foreach ($channels as &$c) {
            $c['id'] = (int) $c['id'];
        }

        // 店铺名（用户覆盖优先）
        $shopName = (string) SettingService::get('site_name', '');
        $override = is_string($admin['shop_config'])
            ? (json_decode($admin['shop_config'], true) ?: [])
            : (is_array($admin['shop_config'] ?? null) ? $admin['shop_config'] : []);
        if (!empty($override['site_name'])) {
            $shopName = (string) $override['site_name'];
        }

        return json_ok([
            'base'       => $siteUrl,
            'shop_name'  => $shopName,
            'owner_name' => (string) $admin['name'],
            'owner_code' => $shopCode,
            'shop_link'  => $siteUrl . '/site/s/' . $shopCode,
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
     * GET /admin/share/product?id=8&adminId=2
     * 产品海报数据（主图 + 产品链接）
     */
    public function product(Request $request)
    {
        $id = (int) $request->get('id', 0);
        $row = Db::name('products')->where('id', $id)
            ->field('id, title, cover_img, monthly_fee, product_type, status')
            ->find();
        if (!$row) {
            return json_fail(404, '产品不存在');
        }

        $adminId = (int) $request->get('adminId', 0) ?: (int) $request->adminId;
        // 非超管且无 admin.view 时，只能为自己的产品生成推广海报
        if ($adminId !== (int) $request->adminId) {
            if ($deny = Rbac::guard($request, 'admin.view')) {
                return $deny;
            }
        }
        $shopCode = (string) (Db::name('admins')->where('id', $adminId)->value('shop_code') ?? '');
        if ($shopCode === '') {
            $shopCode = \app\service\ShopCode::ensure($adminId);
        }
        $siteUrl = rtrim((string) SettingService::get('site_url', ''), '/') ?: $request->domain();

        $productLink = $shopCode !== '' ? $siteUrl . '/site/s/' . $shopCode . '/product/' . $id : '';

        return json_ok([
            'id'           => (int) $row['id'],
            'title'        => (string) $row['title'],
            'cover_img'    => (string) ($row['cover_img'] ?? ''),
            'monthly_fee'  => $row['monthly_fee'],
            'product_type' => (string) $row['product_type'],
            'product_link' => $productLink,
        ]);
    }

    /**
     * POST /admin/share/posterConfig 保存海报底图与坐标（超管）
     * body: {shop_bg?, product_bg?, shop_qr?, product_qr?, product_img?}
     */
    public function savePosterConfig(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.site')) {
            return $deny;
        }
        $cur = SettingService::get('poster_config', []);
        if (!is_array($cur) || $cur === []) {
            $cur = self::DEFAULTS;
        }
        $cur = array_replace_recursive(self::DEFAULTS, $cur);

        $in = $request->post();
        foreach (['shop_bg', 'product_bg'] as $k) {
            if (!empty($in[$k]) && is_string($in[$k])) {
                $cur[$k] = $in[$k];
            }
        }
        foreach (['shop_qr', 'product_qr', 'product_img'] as $k) {
            if (!empty($in[$k]) && is_array($in[$k])) {
                $box = [];
                foreach (['x', 'y', 'w', 'h'] as $f) {
                    $box[$f] = round(min(1, max(0, (float) ($in[$k][$f] ?? 0))), 4);
                }
                $cur[$k] = $box;
            }
        }

        \app\service\SettingService::set('poster_config', $cur);
        \app\service\AuditLog::write($request, 'setting.poster', '更新海报底图配置', [
            'keys' => array_keys($in),
        ], ['category' => 'setting']);

        return json_ok($cur);
    }
}
