<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AdminToken;
use app\service\AuditLog;
use app\service\Rbac;
use app\service\wecom\Client;
use app\service\wecom\Config;
use app\service\wecom\Token;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use think\Request;

/**
 * 企业微信（员工侧）
 *
 * - 公开：status / oauth / oauthCallback / exchange（登录页用）
 * - 受权限保护：test / members / bind / unbind
 */
class Wecom extends BaseController
{
    /** GET /admin/wecom/status 登录页公开状态 */
    public function status()
    {
        $cfg = Config::all();
        return json_ok([
            'enabled'       => $cfg['enabled'],
            'oauth_enabled' => $cfg['oauth_enabled'],
            'ready'         => Config::ready(),
            'label'         => '企业微信登录',
        ]);
    }

    /**
     * GET /admin/wecom/qrLogin 浏览器扫码登录
     *
     * 企微客户端内用 oauth（自动授权）；普通浏览器用官方 Web 登录组件展示二维码。
     * 扫码成功后仍回到 oauthCallback 换 JWT。
     */
    public function qrLogin(Request $request)
    {
        $cfg = Config::all();
        $base = Config::siteBase();
        $login = $this->loginUrl();
        if (!$cfg['enabled'] || !Config::ready() || $base === '') {
            return redirect($login . '?wecom_error=' . rawurlencode('企业微信登录未配置'));
        }
        $redirect = $this->safeRedirect((string) $request->get('redirect', '/manage/'));
        $state = bin2hex(random_bytes(16));
        Cache::store('file')->set('wecom:oauth:' . $state, ['redirect' => $redirect], 600);
        $callback = $base . '/admin/wecom/oauthCallback';
        $url = 'https://login.work.weixin.qq.com/wwlogin/sso/login?' . http_build_query([
            'login_type'  => 'CorpApp',
            'appid'       => $cfg['corp_id'],
            'agentid'     => $cfg['agent_id'],
            'redirect_uri' => $callback,
            'state'       => $state,
        ]);
        return redirect($url);
    }

    /**
     * GET /admin/wecom/deepLink 后台通知深链入口
     *
     * 企业微信消息里点开后：企微内置浏览器直接走 OAuth 自动登录；
     * 普通浏览器则回到后台目标页（未登录时由后台登录页接管）。
     */
    public function deepLink(Request $request)
    {
        $target = $this->safeRedirect((string) $request->get('redirect', '/manage/'));
        $cfg = Config::all();
        $base = Config::siteBase();
        $ua = strtolower((string) $request->header('user-agent', ''));

        if (!str_contains($ua, 'wxwork')
            || !$cfg['enabled']
            || !$cfg['oauth_enabled']
            || !Config::ready()
            || $base === '') {
            return redirect($target);
        }

        $state = bin2hex(random_bytes(16));
        Cache::store('file')->set('wecom:oauth:' . $state, ['redirect' => $target], 600);
        $callback = $base . '/admin/wecom/oauthCallback';
        $url = 'https://open.weixin.qq.com/connect/oauth2/authorize?' . http_build_query([
            'appid'         => $cfg['corp_id'],
            'redirect_uri'  => $callback,
            'response_type' => 'code',
            'scope'         => 'snsapi_base',
            'state'         => $state,
            'agentid'       => $cfg['agent_id'],
        ]) . '#wechat_redirect';

        return redirect($url);
    }

    /** GET /admin/wecom/oauth 跳转企业微信授权 */
    public function oauth(Request $request)
    {
        $cfg = Config::all();
        $login = $this->loginUrl();
        if (!$cfg['enabled'] || !$cfg['oauth_enabled'] || !Config::ready()) {
            return redirect($login . '?wecom_error=' . rawurlencode('企业微信登录未启用'));
        }

        $base = Config::siteBase();
        if ($base === '') {
            return redirect($login . '?wecom_error=' . rawurlencode('未配置站点域名'));
        }

        $redirect = $this->safeRedirect((string) $request->get('redirect', '/manage/'));
        $state = bin2hex(random_bytes(16));
        Cache::store('file')->set('wecom:oauth:' . $state, ['redirect' => $redirect], 600);

        $callback = $base . '/admin/wecom/oauthCallback';
        $url = 'https://open.weixin.qq.com/connect/oauth2/authorize?' . http_build_query([
            'appid'         => $cfg['corp_id'],
            'redirect_uri'  => $callback,
            'response_type' => 'code',
            'scope'         => 'snsapi_base',
            'state'         => $state,
            'agentid'       => $cfg['agent_id'],
        ]) . '#wechat_redirect';

        return redirect($url);
    }

    /** GET /admin/wecom/oauthCallback 企业微信授权回调 */
    public function oauthCallback(Request $request)
    {
        $login = $this->loginUrl();
        $state = (string) $request->get('state', '');
        $cache = Cache::store('file');
        $stateRow = $state !== '' ? $cache->get('wecom:oauth:' . $state) : null;
        if (!is_array($stateRow)) {
            return redirect($login . '?wecom_error=' . rawurlencode('授权已过期，请重新登录'));
        }
        $cache->delete('wecom:oauth:' . $state);
        $redirect = $this->safeRedirect((string) ($stateRow['redirect'] ?? '/manage/'));

        $code = (string) $request->get('code', '');
        if ($code === '') {
            return redirect($login . '?wecom_error=' . rawurlencode('未获得企业微信授权码'));
        }

        try {
            $info = (new Client('app'))->getUserInfoByCode($code);
        } catch (\Throwable $e) {
            Log::warning('[wecom] OAuth 换取身份失败：' . $e->getMessage());
            return redirect($login . '?wecom_error=' . rawurlencode('企业微信授权失败'));
        }

        $userid = (string) ($info['userid'] ?? '');
        if ($userid === '') {
            return redirect($login . '?wecom_error=' . rawurlencode('仅支持企业成员登录'));
        }

        $admin = Db::name('admins')->where('wecom_userid', $userid)->find();
        if (!$admin) {
            return redirect($login . '?wecom_error=' . rawurlencode('该企业微信成员尚未绑定后台账户'));
        }
        if ((int) $admin['status'] !== 1) {
            return redirect($login . '?wecom_error=' . rawurlencode('账户已被禁用'));
        }
        if ((int) ($admin['wecom_status'] ?? 0) === 2) {
            Db::name('admins')->where('id', (int) $admin['id'])->update(['wecom_status' => 1]);
        }

        $oneTime = bin2hex(random_bytes(24));
        $cache->set('wecom:exchange:' . hash('sha256', $oneTime), [
            'admin_id' => (int) $admin['id'],
            'redirect' => $redirect,
        ], 120);

        return redirect($login . '?wecom_token=' . $oneTime);
    }

    /** POST /admin/wecom/exchange 一次性凭证换 JWT */
    public function exchange(Request $request)
    {
        $plain = trim((string) $request->post('token', ''));
        if ($plain === '') {
            return json_fail(422, '缺少登录凭证');
        }
        $key = 'wecom:exchange:' . hash('sha256', $plain);
        $cache = Cache::store('file');
        $row = $cache->get($key);
        $cache->delete($key);
        if (!is_array($row) || empty($row['admin_id'])) {
            return json_fail(401, '登录凭证已失效，请重新登录');
        }

        $admin = Db::name('admins')->where('id', (int) $row['admin_id'])->find();
        if (!$admin || (int) $admin['status'] !== 1) {
            return json_fail(401, '账户不存在或已被禁用');
        }

        Db::name('admins')->where('id', (int) $admin['id'])->update([
            'last_login_at' => date('Y-m-d H:i:s'),
            'last_login_ip' => $request->ip(),
        ]);

        AuditLog::write($request, 'auth.login_success', '企业微信登录成功', [
            'username' => (string) $admin['username'],
            'wecom_userid' => (string) ($admin['wecom_userid'] ?? ''),
        ], [
            'category'    => 'auth',
            'admin_id'    => (int) $admin['id'],
            'admin_name'  => (string) $admin['username'],
            'target_type' => 'admin',
            'target_id'   => (int) $admin['id'],
        ]);

        $data = AdminToken::issue($admin, false, 'wecom');
        $data['redirect'] = $this->safeRedirect((string) ($row['redirect'] ?? '/manage/'));
        return json_ok($data);
    }

    /** POST /admin/wecom/bindTicket 生成扫码绑定链接（管理员操作） */
    public function bindTicket(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.write')) {
            return $deny;
        }
        $adminId = (int) $request->post('admin_id', 0);
        $admin = $adminId > 0 ? Db::name('admins')->where('id', $adminId)->find() : null;
        if (!$admin) {
            return json_fail(404, '账户不存在');
        }
        if (!$this->canManageBinding($request, $admin)) {
            return json_fail(403, '只有超级管理员可以操作其他账户的企业微信绑定');
        }
        $base = Config::siteBase();
        if ($base === '' || !Config::ready()) {
            return json_fail(422, '企业微信未配置或站点域名缺失');
        }
        $plain = bin2hex(random_bytes(24));
        Cache::store('file')->set('wecom:bind:' . hash('sha256', $plain), $adminId, 600);
        $url = $base . '/admin/wecom/bindOauth?token=' . $plain;
        return json_ok(['url' => $url, 'expires_at' => date('Y-m-d H:i:s', time() + 600)]);
    }

    /** GET /admin/wecom/bindOauth 员工扫码绑定入口 */
    public function bindOauth(Request $request)
    {
        $plain = trim((string) $request->get('token', ''));
        $cache = Cache::store('file');
        $key = 'wecom:bind:' . hash('sha256', $plain);
        $adminId = (int) $cache->get($key, 0);
        $cache->delete($key);
        if ($adminId <= 0) {
            return response('绑定链接已失效，请回到账户管理重新生成', 403, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $cfg = Config::all();
        $base = Config::siteBase();
        if (!$cfg['enabled'] || !Config::ready() || $base === '') {
            return response('企业微信未配置或站点域名缺失', 422, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $state = bin2hex(random_bytes(16));
        $cache->set('wecom:oauth:' . $state, ['mode' => 'bind', 'admin_id' => $adminId], 600);
        $callback = $base . '/admin/wecom/bindOauthCallback';
        $url = 'https://open.weixin.qq.com/connect/oauth2/authorize?' . http_build_query([
            'appid'         => $cfg['corp_id'],
            'redirect_uri'  => $callback,
            'response_type' => 'code',
            'scope'         => 'snsapi_base',
            'state'         => $state,
            'agentid'       => $cfg['agent_id'],
        ]) . '#wechat_redirect';
        return redirect($url);
    }

    /** GET /admin/wecom/bindOauthCallback 扫码绑定回调 */
    public function bindOauthCallback(Request $request)
    {
        $state = (string) $request->get('state', '');
        $cache = Cache::store('file');
        $stateRow = $state !== '' ? $cache->get('wecom:oauth:' . $state) : null;
        if (!is_array($stateRow) || ($stateRow['mode'] ?? '') !== 'bind') {
            return response('授权已过期，请重新生成绑定二维码', 403, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $cache->delete('wecom:oauth:' . $state);
        $adminId = (int) ($stateRow['admin_id'] ?? 0);
        $code = (string) $request->get('code', '');
        if ($code === '') {
            return response('未获得企业微信授权码', 422, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        try {
            $info = (new Client('app'))->getUserInfoByCode($code);
        } catch (\Throwable $e) {
            return response('企业微信授权失败：' . $e->getMessage(), 422, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $userid = trim((string) ($info['userid'] ?? ''));
        if ($userid === '') {
            return response('仅支持企业成员绑定', 422, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $occupied = Db::name('admins')->where('wecom_userid', $userid)->where('id', '<>', $adminId)->find();
        if ($occupied) {
            return response('该企微成员已绑定账户「' . $occupied['username'] . '」', 422, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $name = '';
        try {
            $name = (string) ((new Client('app'))->getUser($userid)['name'] ?? '');
        } catch (\Throwable) {
        }
        $admin = Db::name('admins')->where('id', $adminId)->find();
        if (!$admin) {
            return response('账户不存在', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        if ((int) $admin['status'] !== 1) {
            return response('账户已被禁用，无法绑定', 403, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        Db::name('admins')->where('id', $adminId)->update([
            'wecom_userid' => $userid,
            'wecom_name' => mb_substr($name, 0, 50),
            'wecom_status' => 1,
            'wecom_bound_at' => date('Y-m-d H:i:s'),
            'wecom_synced_at' => date('Y-m-d H:i:s'),
        ]);
        AuditLog::write($request, 'wecom.bind', '扫码绑定企业微信', [
            'admin_id' => $adminId, 'wecom_userid' => $userid,
        ], ['category' => 'admin', 'admin_id' => $adminId, 'admin_name' => (string) $admin['username'], 'target_type' => 'admin', 'target_id' => $adminId]);
        return response(
            '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><div style="font-family:system-ui;padding:40px;text-align:center">'
            . '<h2 style="color:#165dff">绑定成功</h2><p style="color:#4e5969">已绑定企微成员：' . htmlspecialchars($name ?: $userid) . '</p>'
            . '<p style="color:#86909c;font-size:13px">可以关闭此页面，回到后台继续操作</p></div>',
            200,
            ['Content-Type' => 'text/html; charset=utf-8']
        );
    }

    /** GET /admin/wecom/sidebarOauth 侧边栏 OAuth 跳转 */
    public function sidebarOauth(Request $request)
    {
        $cfg = Config::all();
        $base = Config::siteBase();
        $wecomHome = ($base !== '' ? $base : '') . '/wecom/';
        if (!$cfg['enabled'] || !$cfg['sidebar_enabled'] || !Config::ready() || $base === '') {
            return redirect($wecomHome . '?wecom_error=' . rawurlencode(
                !$cfg['sidebar_enabled'] ? '聊天侧边栏未启用' : '企业微信未配置或站点域名缺失'
            ));
        }

        $redirect = $this->safeSidebarRedirect((string) $request->get('redirect', '/wecom/'));
        $state = bin2hex(random_bytes(16));
        Cache::store('file')->set('wecom:oauth:' . $state, ['mode' => 'sidebar', 'redirect' => $redirect], 600);
        $callback = $base . '/admin/wecom/sidebarOauthCallback';
        $url = 'https://open.weixin.qq.com/connect/oauth2/authorize?' . http_build_query([
            'appid'         => $cfg['corp_id'],
            'redirect_uri'  => $callback,
            'response_type' => 'code',
            'scope'         => 'snsapi_base',
            'state'         => $state,
            'agentid'       => $cfg['agent_id'],
        ]) . '#wechat_redirect';
        return redirect($url);
    }

    /** GET /admin/wecom/sidebarOauthCallback 侧边栏 OAuth 回调 */
    public function sidebarOauthCallback(Request $request)
    {
        $base = Config::siteBase();
        $home = ($base !== '' ? $base : '') . '/wecom/';
        $state = (string) $request->get('state', '');
        $cache = Cache::store('file');
        $stateRow = $state !== '' ? $cache->get('wecom:oauth:' . $state) : null;
        if (!is_array($stateRow) || ($stateRow['mode'] ?? '') !== 'sidebar') {
            return redirect($home . '?wecom_error=' . rawurlencode('授权已过期，请重新打开'));
        }
        $cache->delete('wecom:oauth:' . $state);

        $code = (string) $request->get('code', '');
        if ($code === '') {
            return redirect($home . '?wecom_error=' . rawurlencode('未获得企业微信授权码'));
        }
        try {
            $info = (new Client('app'))->getUserInfoByCode($code);
        } catch (\Throwable $e) {
            Log::warning('[wecom] 侧边栏 OAuth 失败：' . $e->getMessage());
            return redirect($home . '?wecom_error=' . rawurlencode('企业微信授权失败'));
        }
        $userid = (string) ($info['userid'] ?? '');
        $admin = $userid !== '' ? Db::name('admins')->where('wecom_userid', $userid)->find() : null;
        if (!$admin) {
            return redirect($home . '?wecom_error=' . rawurlencode('该企业微信成员尚未绑定后台账户'));
        }
        if ((int) $admin['status'] !== 1) {
            return redirect($home . '?wecom_error=' . rawurlencode('账户已被禁用'));
        }
        if ((int) ($admin['wecom_status'] ?? 0) === 2) {
            Db::name('admins')->where('id', (int) $admin['id'])->update(['wecom_status' => 1]);
        }

        $oneTime = bin2hex(random_bytes(24));
        $cache->set('wecom:exchange:' . hash('sha256', $oneTime), [
            'admin_id' => (int) $admin['id'],
            'redirect' => $stateRow['redirect'] ?? '/wecom/',
        ], 120);
        $redirect = $this->safeSidebarRedirect((string) ($stateRow['redirect'] ?? '/wecom/'));
        $target = $base . '/' . ltrim($redirect, '/');
        $target .= (str_contains($target, '?') ? '&' : '?') . 'wecom_token=' . $oneTime;
        return redirect($target);
    }

    /** GET/POST /admin/wecom/jsConfig 企业微信 JS-SDK 签名 */
    public function jsConfig(Request $request)
    {
        if ($deny = Rbac::guard($request, 'wecom.sidebar')) {
            return $deny;
        }
        if (!Config::ready() || !Config::all()['sidebar_enabled']) {
            return json_fail(422, '企业微信未配置或聊天侧边栏未启用');
        }
        $url = trim((string) ($request->param('url', '')));
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return json_fail(422, 'url 不合法');
        }
        if (!str_starts_with(strtolower($url), 'https://')) {
            return json_fail(422, '企业微信 JS-SDK 必须使用 HTTPS 页面');
        }
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
        $allowed = [];
        $baseHost = strtolower((string) (parse_url(Config::siteBase(), PHP_URL_HOST) ?? ''));
        if ($baseHost !== '') $allowed[] = $baseHost;
        $reqHost = strtolower((string) (parse_url('http://' . $request->host(), PHP_URL_HOST) ?? ''));
        if ($reqHost !== '') $allowed[] = $reqHost;
        if ($host === '' || !in_array($host, $allowed, true)) {
            return json_fail(422, 'url 域名不在可信域名内');
        }

        try {
            $normalTicket = (new Client('app'))->jsapiTicket();
            $agentTicket = (new Client('app'))->agentJsapiTicket();
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
        $nonce = bin2hex(random_bytes(8));
        $ts = time();
        $sign = static fn(string $ticket): string => sha1(
            'jsapi_ticket=' . $ticket . '&noncestr=' . $nonce . '&timestamp=' . $ts . '&url=' . $url
        );
        $cfg = Config::all();
        $operatorUserid = (string) Db::name('admins')->where('id', (int) $request->adminId)->value('wecom_userid');
        $configSig = $sign($normalTicket);
        $agentSig = $sign($agentTicket);
        return json_ok([
            'corpId'        => (string) $cfg['corp_id'],
            'agentId'       => (string) $cfg['agent_id'],
            'operatorUserid' => $operatorUserid,
            'timestamp'     => $ts,
            'nonceStr'      => $nonce,
            'signature'     => $configSig,
            'agentTimestamp' => $ts,
            'agentNonceStr'  => $nonce,
            'agentSignature' => $agentSig,
            'config' => [
                'timestamp' => $ts,
                'nonceStr'  => $nonce,
                'signature' => $configSig,
            ],
            'agent' => [
                'timestamp' => $ts,
                'nonceStr'  => $nonce,
                'signature' => $agentSig,
            ],
            'jsApiList' => ['getCurExternalContact', 'sendChatMessage'],
        ]);
    }

    /** POST /admin/wecom/test 测试连接 */
    public function test()
    {
        if (!Config::credentialsReady()) {
            return json_fail(422, '请先填写企业 ID、AgentID 和应用 Secret');
        }

        $out = ['app' => false, 'agent' => false, 'contacts' => false, 'jsapi' => false, 'message' => ''];
        try {
            Token::get('app', true);
            $out['app'] = true;
            $agent = (new Client('app'))->agentInfo();
            $out['agent'] = true;
            $out['agent_name'] = (string) ($agent['name'] ?? '');
            $out['message'] = '应用连接正常';
        } catch (\Throwable $e) {
            return json_fail(422, '连接失败：' . $e->getMessage(), $out);
        }

        try {
            (new Client('app'))->jsapiTicket();
            (new Client('app'))->agentJsapiTicket();
            $out['jsapi'] = true;
        } catch (\Throwable $e) {
            $out['message'] .= '；JS-SDK ticket 异常：' . $e->getMessage();
        }

        $cfg = Config::all();
        if ($cfg['contact_enabled']) {
            try {
                Token::get('contacts', true);
                (new Client('contacts'))->post('/cgi-bin/externalcontact/get_corp_tag_list', []);
                $out['contacts'] = true;
            } catch (\Throwable $e) {
                $out['message'] .= '；客户联系接口异常：' . $e->getMessage()
                    . '（请确认「客户联系 → 权限配置 → 可调用接口的应用」已选中本自建应用）';
            }
        }

        return json_ok($out);
    }

    /** GET /admin/wecom/tags 企微标签映射 */
    public function tags(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.wecom')) {
            return $deny;
        }
        $rows = Db::name('wecom_tag_map')->where('status', 1)
            ->field('id,wecom_tag_id,local_tag,synced_at')
            ->order('id', 'asc')->select()->toArray();
        return json_ok(['list' => $rows, 'total' => count($rows)]);
    }

    /** POST /admin/wecom/syncTags 拉取企业标签库 */
    public function syncTags(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.wecom')) {
            return $deny;
        }
        try {
            $res = \app\service\wecom\TagSync::pull();
            $lib = \app\service\wecom\TagSync::library(false);
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
        AuditLog::write($request, 'wecom.sync_tags', '拉取企微标签库', $res, [
            'category' => 'customer', 'target_type' => 'wecom_tag',
        ]);
        return json_ok(array_merge($res, $lib));
    }

    /** POST /admin/wecom/syncCustomers 批量同步客户档案（单次限量） */
    public function syncCustomers(Request $request)
    {
        if ($deny = Rbac::guard($request, 'wecom.sync')) {
            return $deny;
        }
        $limit = max(1, min(50, (int) $request->post('limit', 30)));
        $res = \app\service\wecom\ContactSync::run(0, $limit, false);
        AuditLog::write($request, 'wecom.sync_customers', '批量同步企微客户', $res, [
            'category' => 'customer', 'target_type' => 'wecom_customer',
        ]);
        return json_ok($res);
    }

    /** GET /admin/wecom/events 回调事件日志 */
    public function events(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.wecom')) {
            return $deny;
        }
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        $q = Db::name('wecom_events');
        $processed = $request->get('processed', '');
        if ($processed !== '' && $processed !== null) {
            $q->where('processed', (int) $processed);
        }
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $q->where(function ($w) use ($keyword) {
                $w->whereLike('external_userid', '%' . $keyword . '%')
                    ->whereOr('userid', 'like', '%' . $keyword . '%')
                    ->whereOr('event_type', 'like', '%' . $keyword . '%');
            });
        }
        $total = (clone $q)->count();
        $rows = $q->field('id,event_key,event_type,change_type,external_userid,userid,state,processed,error,created_at,processed_at')
            ->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return json_ok(['list' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
    }

    /** POST /admin/wecom/retryEvents 重放处理失败的回调事件 */
    public function retryEvents(Request $request)
    {
        $limit = max(1, min(200, (int) $request->post('limit', 50)));
        $res = \app\service\wecom\EventProcessor::retryFailed($limit);
        AuditLog::write($request, 'wecom.retry_events', '重放企微失败回调', $res, [
            'category' => 'system', 'target_type' => 'wecom_event',
        ]);
        return json_ok($res);
    }

    /** GET /admin/wecom/messages 应用消息发送记录 */
    public function messages(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.wecom')) {
            return $deny;
        }
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        $q = Db::name('wecom_messages')->alias('m')
            ->leftJoin('admins a', 'a.id = m.admin_id');
        $status = $request->get('status', '');
        if ($status !== '' && $status !== null) {
            $q->where('m.status', (int) $status);
        }
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $q->where(function ($w) use ($keyword) {
                $w->whereLike('m.title', '%' . $keyword . '%')
                    ->whereOr('m.event', 'like', '%' . $keyword . '%');
            });
        }
        $total = (clone $q)->count();
        $rows = $q->field('m.*, a.name AS admin_name, a.username')
            ->order('m.id', 'desc')->page($page, $pageSize)->select()->toArray();
        foreach ($rows as &$row) {
            $row['admin_name'] = $row['admin_name'] ?: $row['username'];
            unset($row['username']);
        }
        unset($row);
        return json_ok(['list' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /admin/wecom/members 企业微信成员列表 + 本地绑定关系 */
    public function members()
    {
        if ($deny = Rbac::guard(request(), 'wecom.sync')) {
            return $deny;
        }
        if (!Config::ready()) {
            return json_fail(422, '企业微信未启用或凭证不完整');
        }

        try {
            $users = (new Client('app'))->listUsers();
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }

        $boundRows = Db::name('admins')
            ->field('id,username,name,wecom_userid')
            ->whereNotNull('wecom_userid')
            ->where('wecom_userid', '<>', '')
            ->select()->toArray();
        $bound = [];
        foreach ($boundRows as $b) {
            $bound[(string) $b['wecom_userid']] = $b;
        }

        $list = [];
        foreach ($users as $u) {
            $userid = (string) ($u['userid'] ?? '');
            if ($userid === '') {
                continue;
            }
            $b = $bound[$userid] ?? null;
            $list[] = [
                'userid'       => $userid,
                'name'         => (string) ($u['name'] ?? ''),
                'alias'        => (string) ($u['alias'] ?? ''),
                'mobile'       => (string) ($u['mobile'] ?? ''),
                'email'        => (string) ($u['email'] ?? ''),
                'department'   => array_map('intval', (array) ($u['department'] ?? [])),
                'position'     => (string) ($u['position'] ?? ''),
                'status'       => (int) ($u['status'] ?? 0),
                'bound_admin'  => $b ? [
                    'id'       => (int) $b['id'],
                    'username' => (string) $b['username'],
                    'name'     => (string) $b['name'],
                ] : null,
            ];
        }

        usort($list, fn($a, $b) => strcmp($a['userid'], $b['userid']));
        return json_ok(['list' => $list, 'total' => count($list)]);
    }

    /** POST /admin/wecom/bind 绑定后台账户 */
    public function bind(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.write')) {
            return $deny;
        }
        $adminId = (int) $request->post('admin_id', 0);
        $userid = trim((string) $request->post('wecom_userid', ''));
        if ($adminId <= 0 || $userid === '') {
            return json_fail(422, '请选择账户与企微成员');
        }

        $admin = Db::name('admins')->where('id', $adminId)->find();
        if (!$admin) {
            return json_fail(404, '账户不存在');
        }
        if (!$this->canManageBinding($request, $admin)) {
            return json_fail(403, '只有超级管理员可以操作其他账户的企业微信绑定');
        }

        $occupied = Db::name('admins')
            ->where('wecom_userid', $userid)
            ->where('id', '<>', $adminId)
            ->find();
        if ($occupied) {
            return json_fail(422, '该企业微信成员已绑定账户「' . $occupied['username'] . '」');
        }

        $name = '';
        try {
            $info = (new Client('app'))->getUser($userid);
            $name = (string) ($info['name'] ?? '');
            if ((int) ($info['status'] ?? 1) === 5) {
                return json_fail(422, '该成员已退出企业，不能绑定');
            }
        } catch (\Throwable $e) {
            return json_fail(422, '企业微信成员不存在或接口不可用：' . $e->getMessage());
        }

        Db::name('admins')->where('id', $adminId)->update([
            'wecom_userid'   => $userid,
            'wecom_name'     => mb_substr($name, 0, 50),
            'wecom_status'   => 1,
            'wecom_bound_at' => date('Y-m-d H:i:s'),
            'wecom_synced_at' => date('Y-m-d H:i:s'),
        ]);

        AuditLog::write($request, 'wecom.bind', '绑定企业微信账户', [
            'admin_id'     => $adminId,
            'wecom_userid' => $userid,
        ], ['category' => 'admin', 'target_type' => 'admin', 'target_id' => $adminId]);

        return json_ok(['admin_id' => $adminId, 'wecom_userid' => $userid, 'wecom_name' => $name]);
    }

    /** POST /admin/wecom/unbind 解除绑定 */
    public function unbind(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.write')) {
            return $deny;
        }
        $adminId = (int) $request->post('admin_id', 0);
        if ($adminId <= 0) {
            return json_fail(422, '缺少账户 ID');
        }
        $admin = Db::name('admins')->where('id', $adminId)->field('id,is_super,wecom_userid')->find();
        if (!$admin) {
            return json_fail(404, '账户不存在');
        }
        if (!$this->canManageBinding($request, $admin)) {
            return json_fail(403, '只有超级管理员可以操作其他账户的企业微信绑定');
        }

        $old = (string) ($admin['wecom_userid'] ?? '');
        Db::name('admins')->where('id', $adminId)->update([
            'wecom_userid'    => null,
            'wecom_name'      => null,
            'wecom_status'    => 0,
            'wecom_bound_at'  => null,
            'wecom_synced_at' => date('Y-m-d H:i:s'),
        ]);

        AuditLog::write($request, 'wecom.unbind', '解除企业微信绑定', [
            'admin_id'     => $adminId,
            'wecom_userid' => $old,
        ], ['category' => 'admin', 'target_type' => 'admin', 'target_id' => $adminId]);

        return json_ok(['admin_id' => $adminId]);
    }

    /** GET /admin/wecom/myContactWay 当前账户的活码 */
    public function myContactWay(Request $request)
    {
        $row = Db::name('wecom_contact_ways')
            ->where('admin_id', (int) $request->adminId)
            ->where('status', 1)
            ->order('id', 'desc')
            ->find();
        return json_ok([
            'ready' => Config::contactsReady(),
            'row'   => $row ? [
                'id'        => (int) $row['id'],
                'state'     => (string) $row['state_short'],
                'qr_code'   => (string) $row['qr_code'],
                'add_count' => (int) $row['add_count'],
                'created_at' => (string) $row['created_at'],
            ] : null,
        ]);
    }

    /** POST /admin/wecom/contactWay 为当前账户生成/获取活码 */
    public function contactWay(Request $request)
    {
        try {
            $way = \app\service\wecom\ContactWay::ensureForAdmin(
                (int) $request->adminId,
                (int) $request->post('channel_id', 0) ?: null,
                trim((string) $request->post('name', ''))
            );
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
        AuditLog::write($request, 'wecom.contact_way', '创建企业微信客户活码', [
            'state' => $way['state'],
        ], ['category' => 'customer', 'target_type' => 'admin', 'target_id' => (int) $request->adminId]);
        return json_ok($way);
    }

    /**
     * 是否允许操作目标账户的企微绑定
     *
     * 超管可管理全部；普通 admin.write 只能操作自己的绑定，
     * 防止把攻击者企微绑到超管后通过 OAuth 接管超管。
     */
    private function canManageBinding(Request $request, array $target): bool
    {
        if (!empty($request->isSuper)) {
            return true;
        }
        return (int) ($target['id'] ?? 0) === (int) $request->adminId;
    }

    private function loginUrl(): string
    {
        $base = Config::siteBase();
        return ($base !== '' ? $base : '') . '/manage/login';
    }

    /** 侧边栏只允许跳回 /wecom/ 内部 */
    private function safeSidebarRedirect(string $path): string
    {
        if ($path === '' || !str_starts_with($path, '/wecom/') || str_starts_with($path, '//')) {
            return '/wecom/';
        }
        return $path;
    }

    /** 只允许跳回管理端内部路径，防止开放重定向 */
    private function safeRedirect(string $path): string
    {
        if ($path === '' || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return '/manage/';
        }
        if (!preg_match('#^/manage(/|$)#', $path) && !preg_match('#^/login#', $path)) {
            return '/manage/';
        }
        return $path;
    }
}
