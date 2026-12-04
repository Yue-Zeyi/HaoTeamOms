<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\captcha\Gd as GdCaptcha;
use app\service\captcha\Manager as CaptchaManager;
use app\service\captcha\Ticket;
use app\service\LoginGuard;
use think\Request;

/**
 * 人机验证（免登录，登录页与 C 端发短信前都要用）
 *
 * GET  /admin/captcha/config     取当前 provider 与前端初始化参数
 * POST /admin/captcha/verify     单独校验一次（前端预校验 / 发短信前）
 * GET  /admin/captcha/image      输出 GD 图形码 PNG
 */
class Captcha extends BaseController
{
    /** 当前启用的验证方式 + 前端初始化参数 */
    public function config(Request $request)
    {
        $guard = new LoginGuard();
        $cfg   = CaptchaManager::config();

        // 全局关闭时前端不必渲染任何验证
        if (!($cfg['enabled'] ?? true) || ($cfg['captcha_provider'] ?? 'pow') === 'none') {
            return json_ok([
                'enabled'  => false,
                'provider' => 'none',
            ]);
        }

        $mgr = new CaptchaManager($request->get('client') === 'h5');
        return json_ok(array_merge(
            ['enabled' => true],
            $mgr->clientConfig(),
            ['guard_enabled' => $guard->enabled()]
        ));
    }

    /**
     * 校验一次票据
     * body: { payload: {...} }
     * 用于：登录（失败达阈值后）、C 端发短信前
     */
    public function verify(Request $request)
    {
        $payload = $request->post('payload', []);
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($payload) || $payload === []) {
            return json_fail(422, '缺少验证参数');
        }

        $mgr = new CaptchaManager($request->get('client') === 'h5');
        $ok  = $mgr->verify($payload, (string) $request->ip());

        if (!$ok) {
            return json_fail(403, '人机验证未通过，请重试');
        }

        // 通过后签发一个短期一次性 token，供「登录」或「发短信」接口消费，
        // 避免前端每次都要重复求解 PoW / 重复弹滑块
        $token = Ticket::issue();

        return json_ok([
            'verified'   => true,
            'token'      => $token,
            'expires_in' => 300,
            'provider'   => $mgr->providerCode(),
        ]);
    }

    /** GD 图形码图片（仅 provider=gd 时可用） */
    public function image(Request $request)
    {
        $mgr = new CaptchaManager($request->get('client') === 'h5');
        $adapter = $mgr->adapter();
        if (!($adapter instanceof GdCaptcha)) {
            return json_fail(404, '当前未启用图形验证码');
        }

        $id = (string) $request->get('id', '');
        if ($id === '' || !preg_match('/^[a-f0-9]{16,32}$/', $id)) {
            return json_fail(422, '参数不合法');
        }

        [$binary] = $adapter->render($id);

        return response($binary, 200)
            ->header([
                'Content-Type'  => 'image/png',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'Pragma'        => 'no-cache',
            ]);
    }

    /** @deprecated 用 Ticket::consume()，保留仅为兼容旧调用 */
    public static function consumeToken(string $token): bool
    {
        return Ticket::consume($token);
    }
}
