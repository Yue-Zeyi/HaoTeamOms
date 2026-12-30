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
        'h5_notice', 'h5_footer', 'h5_slogan',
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
        if (is_string($config['site_url'])) {
            $config['site_url'] = \app\service\SettingService::siteRoot($config['site_url']);
        }

        // 2) 用户覆盖（?u= 解析出的店铺标识码）
        $shopCode = strtolower(trim((string) $request->get('u', '')));
        $owner = null;
        if ($shopCode !== '' && preg_match('/^[a-z0-9_-]{1,16}$/', $shopCode)) {
            $owner = Db::name('admins')
                ->where('shop_code', $shopCode)
                ->field('id, name, shop_config, status, wecom_userid, wecom_status')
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

            // 防引流：仅对已绑定企微的员工生效；未绑定员工保持店铺自定义二维码
            $ownerBound = trim((string) ($owner['wecom_userid'] ?? '')) !== ''
                && (int) ($owner['wecom_status'] ?? 0) !== 2;
            $forceWecomQr = $ownerBound && !empty(\app\service\wecom\Config::all()['force_service_qr']);
            foreach (self::OVERRIDABLE as $key) {
                // 防引流：强制模式下同时忽略员工自定义客服二维码与客服联系方式
                if ($forceWecomQr && in_array($key, ['site_service_qr', 'site_contact'], true)) {
                    continue;
                }
                if (isset($override[$key]) && $override[$key] !== '') {
                    $config[$key] = $override[$key];
                }
            }

            $wecomQr = Db::name('wecom_contact_ways')
                ->where('admin_id', (int) $owner['id'])
                ->where('status', 1)
                ->where('qr_code', '<>', '')
                ->whereRaw("qr_code NOT LIKE ?", ['%open.work.weixin.qq.com/wwopen/sso/qrImg%'])
                ->order('id', 'desc')
                ->value('qr_code');
            $wecomQr = is_string($wecomQr) ? $wecomQr : '';

            if ($forceWecomQr) {
                // 有活码用活码；没有活码保留主系统二维码，但绝不回落到员工自定义二维码
                if ($wecomQr !== '') {
                    $config['site_service_qr'] = $wecomQr;
                }
            } else {
                // 普通模式：自定义二维码优先；未上传则自动使用员工活码
                $hasCustomQr = isset($override['site_service_qr']) && $override['site_service_qr'] !== '';
                if (!$hasCustomQr && $wecomQr !== '') {
                    $config['site_service_qr'] = $wecomQr;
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
        $config['product_count'] = Db::name('products')->where('status', 1)->where('hide_in_shop', 0)->count();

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

    /**
     * GET /h5/config/ipLocation
     *
     * 按来访网络 IP 推荐收货地（省/市名称与 regions.json 一致）。
     * 定位失败、内网 IP 或海外 IP 返回空省/市，前端保持「全国（不限）」。
     */
    public function ipLocation(Request $request)
    {
        $loc = \app\service\IpLocation::locateRequest($request);
        return json_ok($loc ?: ['province' => '', 'city' => '']);
    }
}
