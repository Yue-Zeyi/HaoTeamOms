<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use think\facade\Db;
use think\Request;

/**
 * C 端站点配置（仅展示类，AGENTS.md 品牌可配置原则）
 *
 * 支持按推广用户（?u=s1）返回该用户自己的店铺信息：
 *   admins.shop_config 里配了哪几项就用哪几项，未配置的**自动回落主系统 settings**。
 *   这样每个推广员可以有独立店铺名/客服二维码/公告，也能只改其中一两项。
 */
class Config extends BaseController
{
    /** 允许 C 端读取的展示键（不包含任何密钥） */
    private const PUBLIC_KEYS = [
        'site_name', 'site_logo', 'site_contact', 'site_service_qr', 'site_url',
        'h5_notice', 'h5_footer', 'h5_banner', 'h5_slogan',
        'site_icp',
    ];

    /** 用户可覆盖的键（与全局键同名，便于前端零改动） */
    public const OVERRIDABLE = [
        'site_name', 'site_logo', 'site_contact', 'site_service_qr',
        'h5_notice', 'h5_footer', 'h5_slogan',
    ];

    /**
     * GET /h5/config?u=s1
     * u 为空 → 主系统配置；u 有值 → 主系统配置 + 该用户覆盖项
     */
    public function index(Request $request)
    {
        // 1) 主系统配置（兜底基线）
        $rows = Db::name('settings')->whereIn('s_key', self::PUBLIC_KEYS)->column('s_value', 's_key');
        $config = [];
        foreach (self::PUBLIC_KEYS as $key) {
            $config[$key] = isset($rows[$key]) ? (json_decode($rows[$key], true) ?? '') : '';
        }

        // 2) 用户覆盖（?u= 解析出的店铺标识码）
        $shopCode = strtolower(trim((string) $request->get('u', '')));
        $owner = null;
        if ($shopCode !== '' && preg_match('/^[a-z0-9_-]{1,16}$/', $shopCode)) {
            $owner = Db::name('admins')
                ->where('shop_code', $shopCode)
                ->field('id, name, shop_config, status')
                ->find();
            // 停用账号不再生效（与归因规则一致）
            if ($owner && (int) $owner['status'] !== 1) {
                $owner = null;
            }
        }

        if ($owner) {
            $override = is_string($owner['shop_config'])
                ? (json_decode($owner['shop_config'], true) ?: [])
                : (is_array($owner['shop_config'] ?? null) ? $owner['shop_config'] : []);
            foreach (self::OVERRIDABLE as $key) {
                if (isset($override[$key]) && $override[$key] !== '') {
                    $config[$key] = $override[$key];
                }
            }
            // 店铺主人信息（前端可展示「XX 的店铺」）
            $config['shop_owner_name'] = (string) ($owner['name'] ?? '');
            $config['shop_owner_code'] = $shopCode;
        } else {
            $config['shop_owner_name'] = '';
            $config['shop_owner_code'] = '';
        }

        // 店铺信任条数据（真实统计，不编造）
        $config['product_count'] = Db::name('products')->where('status', 1)->count();

        // 办理材料示例图（系统级统一配置，三照在全站一致）
        $config['photo_demo'] = \app\service\PhotoDemo::forClient();

        // 查单验证与支付窗口：C 端据此决定是否显示验证码、倒计时
        $config['order_query'] = \app\service\OrderAccess::queryConfig();
        $config['pay_timeout_minutes'] = \app\service\OrderAccess::payTimeoutMinutes();

        // 微信分享卡片（只暴露开关与展示文案，不暴露 AppID/Secret）
        $config['wechat_share'] = \app\service\wechat\Config::publicShare();
        // 地址智能识别开关（关闭后 C 端整个「智能填写」入口隐藏）
        $config['address_parse_enabled'] = !empty(\app\service\address\Config::get()['enabled']);

        return json_ok($config);
    }
}
