<?php
namespace app\admin\controller;

use app\BaseController;
use app\service\AuthPolicy;
use app\service\captcha\Manager as CaptchaManager;
use app\service\captcha\Ticket;
use app\service\LoginGuard;
use Firebase\JWT\JWT;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Env;
use think\facade\Validate;
use think\Request;

/**
 * 管理员登录
 *
 * 防爆破三层（配置见 settings.login_protect，后台可调）：
 *   1. 连续失败 >= max_fail（默认 5）→ 锁定 lock_minutes（默认 15 分钟）
 *   2. 连续失败 >= captcha_after（默认 3）→ 后续登录必须过人机验证
 *   3. 同 IP 窗口内失败 >= ip_max_fail（默认 20）→ 该 IP 熔断
 *
 * 时序攻击防护：账号不存在时也跑一次 password_verify（对 dummy hash），
 * 让「账号不存在」与「密码错误」的响应耗时一致，避免被用来枚举用户名。
 */

/**
 * 管理员登录
 */
class Login extends BaseController
{
    /** 时序攻击用的占位 hash（成本与真实 bcrypt 一致） */
    private const DUMMY_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    /** POST /admin/login/login */
    public function login(Request $request)
    {
        // 授权校验：续费后登录时自动拉取最新授权；到期/吊销则拒绝登录
        \app\service\License::refreshIfStale();
        if (\app\service\License::blocked()) {
            return json_fail(403, \app\service\License::message(), [
                'license_blocked' => true,
                'reason'          => \app\service\License::status()['reason'],
            ]);
        }

        $data = $request->only(['username', 'password']);
        validate([
            'username' => 'require',
            'password' => 'require',
        ])->check($data) ?: throw new ValidateException('账号与密码不能为空');

        $username = (string) $data['username'];
        $ip       = (string) $request->ip();
        $guard    = new LoginGuard();

        // ── 前置检查：锁定 / IP 熔断 / 是否需要人机验证
        $pre = $guard->check($username, $ip);
        if ($pre['blocked']) {
            \app\service\AuditLog::write($request, 'auth.login_locked', '登录被拦截（锁定或IP熔断）', [
                'username' => $username,
                'reason'   => $pre['msg'],
                'remain'   => $pre['remain'],
            ], [
                'category'   => 'auth',
                'admin_name' => $username,
                'level'      => 3,
            ]);
            return json_fail(429, $pre['msg'], ['remain' => $pre['remain']]);
        }

        // ── 需要人机验证时：必须带有效票据（前置校验签发的一次性 token）
        if ($pre['need_captcha']) {
            $token = (string) $request->post('captcha_token', '');
            if (!Ticket::consume($token)) {
                return json_fail(428, '请先完成人机验证', [
                    'need_captcha' => true,
                    'remain_fail'  => $guard->remainAttempts($username),
                ]);
            }
        }

        $admin = Db::name('admins')
            ->where('username', $username)
            ->where('status', 1)
            ->find();

        // 无论账号是否存在都跑一次 verify，抹平时序差异
        $passwordOk = password_verify(
            (string) $data['password'],
            (string) ($admin['password_hash'] ?? self::DUMMY_HASH)
        );

        if (!$admin || !$passwordOk) {
            $fail = $guard->fail($username, $ip);

            // 审计：登录失败（不记密码）
            \app\service\AuditLog::warn($request, 'auth.login_fail', $fail['locked'] ? '管理员登录失败（已锁定）' : '管理员登录失败', [
                'username'   => $username,
                'reason'     => $admin ? '密码错误' : '账号不存在或已禁用',
                'fail_count' => $fail['fail_count'],
                'locked'     => $fail['locked'],
            ], [
                'category'   => 'auth',
                'admin_name' => $username,
                'level'      => $fail['locked'] ? 3 : 2,
            ]);

            $remain = max(0, $guard->remainAttempts($username));
            $captchaCfg = CaptchaManager::config();
            $needCaptcha = (string) ($captchaCfg['captcha_provider'] ?? 'pow') !== 'none'
                && $pre['fail_count'] + 1 >= (int) ($captchaCfg['captcha_after'] ?? 3);
            return json_fail(1001, '账号或密码错误', [
                'remain_fail'  => $remain,
                'need_captcha' => $needCaptcha,
                'locked'       => $fail['locked'],
            ]);
        }

        // 登录成功：清空该账号失败计数
        $guard->success($username, $ip);

        Db::name('admins')->where('id', $admin['id'])->update([
            'last_login_at' => date('Y-m-d H:i:s'),
            'last_login_ip' => $request->ip(),
        ]);

        // 审计：登录成功
        \app\service\AuditLog::write($request, 'auth.login_success', '管理员登录成功', [
            'username' => (string) $admin['username'],
            'name'     => (string) $admin['name'],
        ], [
            'category'    => 'auth',
            'admin_id'    => (int) $admin['id'],
            'admin_name'  => (string) $admin['username'],
            'target_type' => 'admin',
            'target_id'   => (int) $admin['id'],
        ]);

        $remember = (bool) $request->post('remember', false);
        $ttlInfo = AuthPolicy::ttlFor($remember);
        $ttl = $ttlInfo['seconds'];
        $now = time();
        $token = JWT::encode([
            'sub'      => $admin['id'],
            'username' => $admin['username'],
            // token_version：改密/禁用/改权限时 +1，旧 Token 立即失效
            'tv'       => (int) ($admin['token_version'] ?? 0),
            // 登录类型：1 = 免登录（仅用于审计/排查，不参与鉴权）
            'rm'       => $ttlInfo['remember'] ? 1 : 0,
            'iat'      => $now,
            'exp'      => $now + $ttl,
        ], (string) Env::get('jwt.key', ''), 'HS256');

        return json_ok([
            'token'       => $token,
            'name'        => $admin['name'],
            'username'    => $admin['username'],
            'is_super'    => (int) ($admin['is_super'] ?? 0) === 1,
            'permissions' => \app\service\Rbac::of((int) $admin['id']),
            'remember'    => $ttlInfo['remember'],
            'expires_in'  => $ttl,
            'expires_at'  => date('Y-m-d H:i:s', $now + $ttl),
        ]);
    }

    /** GET /admin/login/policy 登录页公开策略（免登录开关/天数） */
    public function policy()
    {
        return json_ok(AuthPolicy::publicConfig());
    }

    /** GET /admin/login/me（当前登录管理员信息 + 权限点） */
    public function me(Request $request)
    {
        $admin = Db::name('admins')
            ->field('id, username, name, is_super, last_login_at, last_login_ip')
            ->where('id', $request->adminId)
            ->find();
        if (!$admin) {
            return json_fail(401, '账号不存在');
        }
        $admin['is_super']    = (int) $admin['is_super'] === 1;
        $admin['permissions'] = \app\service\Rbac::of((int) $admin['id']);
        // 客户管理依赖企微「客户联系」能力（启用 + 凭证 + 客户联系开关）
        $admin['wecom_customer_enabled'] = \app\service\wecom\Config::contactsReady();
        return json_ok($admin);
    }

    /**
     * POST /admin/login/changePassword
     * body: {old_password, new_password, confirm_password}
     * 修改当前登录管理员的密码
     */
    public function changePassword(Request $request)
    {
        $old  = (string) $request->post('old_password', '');
        $new  = (string) $request->post('new_password', '');
        $conf = (string) $request->post('confirm_password', '');

        if ($old === '' || $new === '') {
            return json_fail(422, '请填写原密码与新密码');
        }
        if ($new !== $conf) {
            return json_fail(422, '两次输入的新密码不一致');
        }
        if (mb_strlen($new) < 8) {
            return json_fail(422, '新密码至少 8 位');
        }
        if (!preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) {
            return json_fail(422, '新密码需同时包含字母和数字');
        }
        if ($new === $old) {
            return json_fail(422, '新密码不能与原密码相同');
        }

        $admin = Db::name('admins')->where('id', (int) $request->adminId)->find();
        if (!$admin) {
            return json_fail(404, '管理员不存在');
        }
        if (!password_verify($old, (string) $admin['password_hash'])) {
            return json_fail(422, '原密码不正确');
        }

        // 改密同时 token_version +1：旧 Token 立即失效，强制重新登录
        Db::name('admins')->where('id', (int) $admin['id'])->update([
            'password_hash' => password_hash($new, PASSWORD_DEFAULT),
            'token_version' => Db::raw('token_version + 1'),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);

        \app\service\AuditLog::write($request, 'admin.change_password', '修改密码', [
            'admin_id' => (int) $admin['id'],
            'username' => (string) $admin['username'],
        ]);

        return json_ok(['msg' => '密码已修改，请重新登录']);
    }
}
