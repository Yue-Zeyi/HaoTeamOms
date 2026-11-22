<?php
namespace app\admin\controller;

use app\BaseController;
use Firebase\JWT\JWT;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Env;
use think\facade\Validate;
use think\Request;

/**
 * 管理员登录
 */
class Login extends BaseController
{
    /** POST /admin/login/login */
    public function login(Request $request)
    {
        $data = $request->only(['username', 'password']);
        validate([
            'username' => 'require',
            'password' => 'require',
        ])->check($data) ?: throw new ValidateException('账号与密码不能为空');

        $admin = Db::name('admins')
            ->where('username', $data['username'])
            ->where('status', 1)
            ->find();
        if (!$admin || !password_verify($data['password'], $admin['password_hash'])) {
            // 审计：登录失败（不记密码）
            \app\service\AuditLog::warn($request, 'auth.login_fail', '管理员登录失败', [
                'username' => (string) ($data['username'] ?? ''),
                'reason'   => $admin ? '密码错误' : '账号不存在或已禁用',
            ], [
                'category'   => 'auth',
                'admin_name' => (string) ($data['username'] ?? ''),
                'level'      => 2,
            ]);
            return json_fail(1001, '账号或密码错误');
        }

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

        $ttl    = (int) Env::get('jwt.ttl', 86400);
        $now    = time();
        $token  = JWT::encode([
            'sub'      => $admin['id'],
            'username' => $admin['username'],
            // token_version：改密/禁用/改权限时 +1，旧 Token 立即失效
            'tv'       => (int) ($admin['token_version'] ?? 0),
            'iat'      => $now,
            'exp'      => $now + $ttl,
        ], (string) Env::get('jwt.key', ''), 'HS256');

        return json_ok([
            'token'       => $token,
            'name'        => $admin['name'],
            'username'    => $admin['username'],
            'is_super'    => (int) ($admin['is_super'] ?? 0) === 1,
            'permissions' => \app\service\Rbac::of((int) $admin['id']),
        ]);
    }

    /** GET /admin/login/me（当前登录管理员信息 + 权限点） */
    public function me(Request $request)
    {
        $admin = Db::name('admins')
            ->field('id, username, name, role, is_super, last_login_at, last_login_ip')
            ->where('id', $request->adminId)
            ->find();
        if (!$admin) {
            return json_fail(401, '账号不存在');
        }
        $admin['is_super']    = (int) $admin['is_super'] === 1;
        $admin['permissions'] = \app\service\Rbac::of((int) $admin['id']);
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
