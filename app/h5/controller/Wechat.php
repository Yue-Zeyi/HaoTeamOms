<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\h5\WechatOAuth;
use app\service\h5\WechatSession;
use app\service\wechat\Jssdk;
use RuntimeException;
use think\facade\Log;
use think\Request;

/**
 * 微信网页授权 + JS-SDK
 *
 * C 端公开端点：不做店铺门禁，微信回调必须能直接落地。
 */
class Wechat extends BaseController
{
    /** GET /h5/wechat/status?purpose=pay|mp */
    public function status(Request $request)
    {
        $purpose = $this->purpose($request);
        $cfg = WechatOAuth::config($purpose);
        $session = WechatSession::read($request, $purpose);
        return json_ok([
            'purpose'       => $purpose,
            'in_wechat'     => str_contains(strtolower((string) $request->header('user-agent', '')), 'micromessenger'),
            'oauth_ready'   => $cfg['oauth_ready'] ?? $cfg['ready'],
            'authorized'    => $session !== null && $session['appid'] === $cfg['appid'],
            'share_enabled' => Jssdk::shareEnabled(),
        ]);
    }

    /** GET /h5/wechat/oauthStart?purpose=pay|mp&return=/site/... */
    public function oauthStart(Request $request)
    {
        $purpose = $this->purpose($request);
        try {
            $url = WechatOAuth::startUrl($request, (string) $request->get('return', '/site/'), $purpose);
            return json_ok(['url' => $url]);
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    /** GET /h5/wechat/oauthCallback?code=&state= */
    public function oauthCallback(Request $request)
    {
        $state = (string) $request->get('state', '');
        $data = WechatOAuth::consumeState($state);
        $code = (string) $request->get('code', '');

        // state 必须一次性有效，防止登录 CSRF / 伪造回调
        if ($data === null) {
            return redirect(WechatOAuth::withQuery('/site/', ['wx_error' => 'state']));
        }
        $purpose = $data['purpose'];
        $return = $data['return'];

        if ($code === '') {
            return redirect(WechatOAuth::withQuery($return, ['wx_error' => 'cancel']));
        }

        try {
            $identity = WechatOAuth::exchange($code, $purpose);
            $cfg = WechatOAuth::config($purpose);
            [$token, $exp] = WechatSession::issue($purpose, $cfg['appid'], $identity['openid'], $identity['unionid']);
            $response = redirect(WechatOAuth::withQuery($return, ['wx' => '1']));
            WechatSession::attachCookie($response, $request, $purpose, $token, $exp);
            return $response;
        } catch (RuntimeException $e) {
            Log::warning('[wechat oauth] callback failed: ' . $e->getMessage(), ['purpose' => $purpose]);
            return redirect(WechatOAuth::withQuery($return, ['wx_error' => 'oauth']));
        }
    }

    /** GET /h5/wechat/jssdkConfig?url=当前页面完整URL */
    public function jssdkConfig(Request $request)
    {
        if (!Jssdk::shareEnabled()) {
            return json_ok(['enabled' => false]);
        }
        try {
            return json_ok(Jssdk::config(
                (string) $request->get('url', ''),
                (string) $request->host()
            ));
        } catch (RuntimeException $e) {
            // 分享是增强能力，失败不影响页面；返回 enabled=false 让前端静默
            Log::warning('[wechat jssdk] config failed: ' . $e->getMessage());
            return json_ok(['enabled' => false]);
        }
    }

    private function purpose(Request $request): string
    {
        return (string) $request->get('purpose', 'pay') === 'mp' ? 'mp' : 'pay';
    }
}
