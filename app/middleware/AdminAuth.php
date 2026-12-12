<?php
namespace app\middleware;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use think\exception\HttpResponseException;
use think\Request;
use think\Response\Json;
use think\facade\Db;

/**
 * 管理端 JWT 鉴权中间件（admin 应用全局挂载，登录接口路径豁免）
 *
 * v2（RBAC 落地后）：
 *   - 解析 Token 后**查库**校验账号状态，避免账号被禁用/删除后旧 Token 仍可用
 *   - 校验 token_version：改密/禁用/改权限时 +1，旧 Token 立即失效
 *   - 把 is_super 注入 request，供 AdminRbac 与控制器使用
 */
class AdminAuth
{
    /** 免鉴权路径（小写；多应用模式下 pathinfo 可能剥掉应用前缀，两种形态都放行） */
    private array $allowPaths = [
        'admin/login/login',
        'login/login',
        'admin/login/policy',
        'login/policy',
        // 品牌信息（系统名称/Logo），登录页也要用
        'admin/setting/brand',
        'setting/brand',
        // 人机验证（登录前 / 发短信前就要能取配置、取题目、验票据）
        'admin/captcha/config',
        'captcha/config',
        'admin/captcha/challenge',
        'captcha/challenge',
        'admin/captcha/image',
        'captcha/image',
        'admin/captcha/verify',
        'captcha/verify',
        // 企业微信登录（状态/授权跳转/回调/一次性 exchange）
        'admin/wecom/status',
        'wecom/status',
        'admin/wecom/oauth',
        'wecom/oauth',
        'admin/wecom/qrlogin',
        'wecom/qrlogin',
        'admin/wecom/deeplink',
        'wecom/deeplink',
        'admin/wecom/oauthcallback',
        'wecom/oauthcallback',
        'admin/wecom/sidebaroauth',
        'wecom/sidebaroauth',
        'admin/wecom/sidebaroauthcallback',
        'wecom/sidebaroauthcallback',
        'admin/wecom/bindoauth',
        'wecom/bindoauth',
        'admin/wecom/bindoauthcallback',
        'wecom/bindoauthcallback',
        'admin/wecom/exchange',
        'wecom/exchange',
    ];

    public function handle(Request $request, \Closure $next)
    {
        $path = strtolower(trim($request->pathinfo(), '/'));
        if (in_array($path, $this->allowPaths, true)) {
            return $next($request);
        }

        // 授权到期/吊销/域名不符：已有会话也立即失效（只放行登录接口，由登录控制器返回明确提示）
        if (\app\service\License::blocked()) {
            return json_fail(403, \app\service\License::message(), [
                'license_blocked' => true,
                'reason'          => \app\service\License::status()['reason'],
            ]);
        }

        $token = $request->header('authorization', '');
        if (str_starts_with(strtolower($token), 'bearer ')) {
            $token = trim(substr($token, 7));
        }
        if ($token === '') {
            $token = (string) $request->header('token', '');
        }

        if ($token === '') {
            return $this->unauthorized('未登录');
        }

        try {
            $payload = JWT::decode($token, new Key((string) \think\facade\Env::get('jwt.key', ''), 'HS256'));
        } catch (\Throwable $e) {
            return $this->unauthorized('登录已失效，请重新登录');
        }

        $adminId = (int) ($payload->sub ?? 0);
        if ($adminId <= 0) {
            return $this->unauthorized('登录已失效，请重新登录');
        }

        // 查库：账号状态 + token_version 校验（每次请求一次主键查询，可接受）
        $admin = Db::name('admins')
            ->where('id', $adminId)
            ->field('id, username, name, status, is_super, token_version')
            ->find();

        if (!$admin) {
            return $this->unauthorized('账号不存在，请重新登录');
        }
        if ((int) $admin['status'] !== 1) {
            return $this->unauthorized('账号已被禁用');
        }
        // 升级前签发的旧 Token 没有 tv 字段，按 0 处理
        if ((int) ($payload->tv ?? 0) !== (int) $admin['token_version']) {
            return $this->unauthorized('登录状态已变更，请重新登录');
        }

        // 注入当前管理员信息，控制器通过 request->adminId / adminName 获取
        $request->adminId       = (int) $admin['id'];
        $request->adminName     = (string) $admin['username'];
        $request->adminRealName = (string) $admin['name'];
        $request->isSuper       = (bool) $admin['is_super'];

        return $next($request);
    }

    private function unauthorized(string $msg): Json
    {
        throw new HttpResponseException(json_fail(401, $msg));
    }
}
