<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\SettingService;
use app\service\VerifyService;
use app\service\captcha\Manager as CaptchaManager;
use app\service\captcha\Ticket;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;
use think\Request;

/**
 * C 端：下单前置验证（短信验证码 / 三要素核验）
 */
class Verify extends BaseController
{
    /** POST /h5/verify/sendSms  {product_id, mobile} */
    public function sendSms(Request $request)
    {
        $mobile    = preg_replace('/\D/', '', (string) $request->post('mobile', ''));
        $productId = (int) $request->post('product_id', 0);

        $product = Db::name('products')->where('id', $productId)->where('status', 1)->find();
        if (!$product) {
            return json_fail(404, '产品不存在或已下架');
        }
        $mode = (int) ($product['verify_mode'] ?? 0);
        if (!in_array($mode, [VerifyService::MODE_SMS, VerifyService::MODE_BOTH], true)) {
            return json_fail(422, '该产品无需短信验证');
        }
        if (!preg_match('/^1[3-9]\d{9}$/', $mobile)) {
            return json_fail(422, '手机号格式不正确');
        }

        // ── 人机验证前置（无感）：配置启用时必须带有效票据
        $protect = CaptchaManager::config();
        if (($protect['enabled'] ?? true) && ($protect['captcha_provider'] ?? 'pow') !== 'none') {
            $token = (string) $request->post('captcha_token', '');
            if (!Ticket::consume($token)) {
                return json_fail(428, '请先完成人机验证', ['need_captcha' => true]);
            }
        }

        // 同 IP 每分钟 5 次（防刷）
        $ip = $request->ip();
        $key = 'sms_send:' . $ip . ':' . intdiv(time(), 60);
        $cnt = (int) Cache::store('file')->get($key, 0);
        if ($cnt >= 5) {
            return json_fail(429, '操作过于频繁，请稍后再试');
        }
        Cache::store('file')->set($key, $cnt + 1, 60);

        try {
            $res = VerifyService::sendSms($mobile, $ip);
            return json_ok($res);
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    /**
     * POST /h5/verify/three  三要素核验
     * {product_id, real_name, id_card, mobile}
     * @return {passed, token, msg}
     */
    public function three(Request $request)
    {
        $productId = (int) $request->post('product_id', 0);
        $product   = Db::name('products')->where('id', $productId)->where('status', 1)->find();
        if (!$product) {
            return json_fail(404, '产品不存在或已下架');
        }
        $mode = (int) ($product['verify_mode'] ?? 0);
        if (!in_array($mode, [VerifyService::MODE_THREE, VerifyService::MODE_BOTH], true)) {
            return json_fail(422, '该产品无需三要素核验');
        }

        $name   = trim((string) $request->post('real_name', ''));
        $idCard = strtoupper(preg_replace('/\s/u', '', (string) $request->post('id_card', '')));
        $mobile = preg_replace('/\D/', '', (string) $request->post('mobile', ''));

        if ($name === '' || $idCard === '' || $mobile === '') {
            return json_fail(422, '姓名、身份证、手机号不能为空');
        }
        if (!preg_match('/^\d{17}[\dX]$/', $idCard)) {
            return json_fail(422, '身份证号格式不正确');
        }
        if (!preg_match('/^1[3-9]\d{9}$/', $mobile)) {
            return json_fail(422, '手机号格式不正确');
        }

        // 同手机号 10 分钟内最多 3 次（三要素按次计费）
        $key = 'three_chk:' . $mobile . ':' . intdiv(time(), 600);
        $cnt = (int) Cache::store('file')->get($key, 0);
        if ($cnt >= 3) {
            return json_fail(429, '核验次数过多，请 10 分钟后再试');
        }
        // 同 IP 10 分钟最多 10 次，避免换手机号刷付费核验
        $ipKey = 'three_ip:' . md5((string) $request->ip()) . ':' . intdiv(time(), 600);
        $ipCnt = (int) Cache::store('file')->get($ipKey, 0);
        if ($ipCnt >= 10) {
            return json_fail(429, '当前网络核验次数过多，请稍后再试');
        }
        Cache::store('file')->set($key, $cnt + 1, 600);
        Cache::store('file')->set($ipKey, $ipCnt + 1, 600);

        try {
            $res = VerifyService::checkThree($name, $idCard, $mobile, $request->ip(), $productId);
            return json_ok($res);
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    /** GET /h5/verify/status  返回 ApiZes 是否可用（C 端提示用） */
    public function status()
    {
        $cfg = (array) SettingService::get('apizes_config', []);
        return json_ok([
            'enabled' => !empty($cfg['enabled']) && !empty($cfg['base_url']) && !empty($cfg['uid']) && !empty($cfg['secret_key']),
        ]);
    }
}
