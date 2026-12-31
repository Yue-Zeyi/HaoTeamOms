<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\LoginGuard;
use app\service\OrderService;
use app\service\FieldPermission;
use app\service\Rbac;
use think\facade\Db;
use think\Request;

/**
 * 账户管理（管理员/员工账号 + 权限点绑定）
 *
 * 权限模型：不设角色表，按账户直接绑定权限点（admin_permissions）
 * 安全约束：
 *   - 不能删除/停用自己
 *   - 系统必须保留至少一个超级管理员
 *   - 改密码/禁用/改权限 → token_version +1，旧 Token 立即失效
 */
class Admin extends BaseController
{
    /** GET /admin/admin/list 账户列表 */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.view')) {
            return $deny;
        }

        // 存量/初始管理员可能没有店铺标识码：进列表时幂等补齐，避免「店铺链接」列为空
        \app\service\ShopCode::ensureAll();

        $keyword = trim((string) $request->get('keyword', ''));
        $query = Db::name('admins')->field(
            'id, username, name, is_super, status, shop_code, wecom_userid, wecom_name, wecom_status, last_login_at, last_login_ip, created_at'
        );
        if ($keyword !== '') {
            $query->where('username|name', 'like', "%{$keyword}%");
        }

        // 店铺标识码：模糊匹配（运营常只记得后缀，如 s1）
        $shopCode = trim((string) $request->get('shopCode', ''));
        if ($shopCode !== '') {
            $query->whereLike('shop_code', "%{$shopCode}%");
        }

        // 启用状态：1 启用 / 0 停用；空 = 全部
        $status = $request->get('status', '');
        if ($status !== '' && $status !== null) {
            $query->where('status', (int) $status);
        }

        $page     = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        $total    = (clone $query)->count();
        $rows     = $query->order('id', 'asc')->page($page, $pageSize)->select()->toArray();

        // 一次性取全部授权，避免 N+1
        $ids = array_column($rows, 'id');
        $permMap = [];
        if ($ids) {
            $all = Db::name('admin_permissions')
                ->whereIn('admin_id', $ids)
                ->field('admin_id, permission')
                ->select()->toArray();
            foreach ($all as $a) {
                $permMap[(int) $a['admin_id']][] = (string) $a['permission'];
            }
        }

        // 运营数据：按推广用户聚合（一次分组查询，避免 N+1）
        $monthStart = date('Y-m-01 00:00:00');
        $totalMap = [];
        $monthMap = [];
        if ($ids) {
            $agg = Db::name('orders')
                ->whereIn('promo_user_id', $ids)
                ->field('promo_user_id AS uid, COUNT(*) AS cnt, '
                    . OrderService::commissionSumSql() . ' AS comm, '
                    . 'COUNT(DISTINCT receiver_phone) AS cust')
                ->group('uid')->select()->toArray();
            foreach ($agg as $a) {
                $totalMap[(int) $a['uid']] = [
                    'orders' => (int) $a['cnt'],
                    'commission' => round((float) $a['comm'], 2),
                    'customers' => (int) $a['cust'],
                ];
            }
            $aggM = Db::name('orders')
                ->whereIn('promo_user_id', $ids)
                ->where('created_at', '>=', $monthStart)
                ->field('promo_user_id AS uid, COUNT(*) AS cnt, '
                    . OrderService::commissionSumSql() . ' AS comm')
                ->group('uid')->select()->toArray();
            foreach ($aggM as $a) {
                $monthMap[(int) $a['uid']] = [
                    'orders' => (int) $a['cnt'],
                    'commission' => round((float) $a['comm'], 2),
                ];
            }
        }

        // 渠道数（该用户名下的销售渠道）
        $channelMap = [];
        if ($ids) {
            $chAgg = Db::name('sales_channels')
                ->whereIn('owner_id', $ids)
                ->field('owner_id AS uid, COUNT(*) AS cnt')
                ->group('uid')->select()->toArray();
            foreach ($chAgg as $a) {
                $channelMap[(int) $a['uid']] = (int) $a['cnt'];
            }
        }

        // 工作进度：按当前负责人聚合跟进节点（人工节点）
        $followMap = [];
        $followNow = date('Y-m-d H:i:s');
        if ($ids) {
            $fAgg = Db::name('order_follow_runs')
                ->whereIn('assignee_id', $ids)
                ->where('node_type', 'manual')
                ->field(
                    'assignee_id AS uid, SUM(CASE WHEN status IN (0,1,2,3,4) THEN 1 ELSE 0 END) AS total,'
                    . ' SUM(CASE WHEN status IN (3,4) THEN 1 ELSE 0 END) AS done,'
                    . ' SUM(CASE WHEN status IN (0,1,2) THEN 1 ELSE 0 END) AS pending,'
                    . " SUM(CASE WHEN status IN (0,1,2) AND ((status=2 AND next_at < '{$followNow}') OR (status<>2 AND due_at < '{$followNow}')) THEN 1 ELSE 0 END) AS overdue"
                )
                ->group('uid')->select()->toArray();
            foreach ($fAgg as $a) {
                $followMap[(int) $a['uid']] = [
                    'total'   => (int) $a['total'],
                    'done'    => (int) $a['done'],
                    'pending' => (int) $a['pending'],
                    'overdue' => (int) $a['overdue'],
                ];
            }
        }

        $loginGuard = new LoginGuard();

        foreach ($rows as &$r) {
            $r['id']           = (int) $r['id'];
            $r['is_super']     = (int) $r['is_super'] === 1;
            $r['status']       = (int) $r['status'];
            $r['shop_code']    = (string) ($r['shop_code'] ?? '');
            $r['permissions']  = $r['is_super'] ? array_keys(Rbac::PERMISSIONS) : ($permMap[$r['id']] ?? []);
            $r['perm_count']   = count($r['permissions']);
            // 登录防护：账号可能因连续密码错误被临时锁定，后台可直接解锁
            $lock = $loginGuard->lockStatus((string) $r['username'], (string) ($r['last_login_ip'] ?? ''));
            $r['locked']       = $lock['locked'];
            $r['lock_remain']  = $lock['remain'];
            $r['lock_minutes'] = $lock['minutes'];
            // 运营数据
            $r['order_count']      = $totalMap[$r['id']]['orders'] ?? 0;
            $r['commission_total'] = $totalMap[$r['id']]['commission'] ?? 0;
            $r['customer_count']   = $totalMap[$r['id']]['customers'] ?? 0;
            $r['month_orders']     = $monthMap[$r['id']]['orders'] ?? 0;
            $r['month_commission'] = $monthMap[$r['id']]['commission'] ?? 0;
            $r['channel_count']    = $channelMap[$r['id']] ?? 0;
            // 工作进度（跟进任务口径）
            $r['follow_total']     = $followMap[$r['id']]['total'] ?? 0;
            $r['follow_done']      = $followMap[$r['id']]['done'] ?? 0;
            $r['follow_pending']   = $followMap[$r['id']]['pending'] ?? 0;
            $r['follow_overdue']   = $followMap[$r['id']]['overdue'] ?? 0;
        }

        // 顶部统计
        $stats = [
            'users'          => (int) Db::name('admins')->count(),
            'enabled'        => (int) Db::name('admins')->where('status', 1)->count(),
            'month_orders'   => (int) Db::name('orders')
                ->whereNotNull('promo_user_id')->where('created_at', '>=', $monthStart)->count(),
            'month_commission' => round((float) Db::name('orders')
                ->whereNotNull('promo_user_id')
                ->where('pay_status', 1)
                ->where('created_at', '>=', $monthStart)
                ->whereNotIn('status', OrderService::COMMISSION_EXCLUDE_STATUS)
                ->sum('commission'), 2),
        ];

        FieldPermission::sanitizeOrderPayload($rows, (int) $request->adminId);
        FieldPermission::sanitizeOrderPayload($stats, (int) $request->adminId);
        return json_ok([
            'list'  => $rows,
            'total' => $total,
            'page'  => $page,
            'stats' => $stats,
            // 前端渲染分组勾选框用的权限字典
            'groups' => Rbac::groups(),
        ]);
    }

    /** GET /admin/admin/detail?id= 单个账户（编辑回填） */
    public function detail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.view')) {
            return $deny;
        }
        $id = (int) $request->get('id', 0);
        $row = Db::name('admins')
            ->field('id, username, name, is_super, status, shop_code, shop_config, wecom_userid, wecom_name, wecom_status, wecom_bound_at, last_login_at, last_login_ip, created_at')
            ->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '账户不存在');
        }
        $row['is_super']    = (int) $row['is_super'] === 1;
        $row['permissions'] = $row['is_super'] ? array_keys(Rbac::PERMISSIONS) : Rbac::of($id);
        $row['shop_config'] = is_string($row['shop_config'])
            ? (json_decode($row['shop_config'], true) ?: [])
            : (is_array($row['shop_config'] ?? null) ? $row['shop_config'] : []);
        $row['shop_baseline'] = $this->shopBaseline();
        return json_ok($row);
    }

    /**
     * GET /admin/admin/performance?id=&start=&end=&dimension=day|month
     * 单账户业绩分析（推广业绩 + 跟进业绩）
     */
    public function performance(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.view')) {
            return $deny;
        }
        $id = (int) $request->get('id', 0);
        if ($id <= 0 || !Db::name('admins')->where('id', $id)->value('id')) {
            return json_fail(404, '账户不存在');
        }
        try {
            $data = \app\service\admin\AdminPerformance::report(
                $id,
                (string) $request->get('start', ''),
                (string) $request->get('end', ''),
                (string) $request->get('dimension', 'day'),
            );
        } catch (\RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }
        FieldPermission::sanitizeOrderPayload($data, (int) $request->adminId);
        return json_ok($data);
    }

    /**
     * GET /admin/admin/myShop
     * 当前登录账户自己的店铺设置（不要求 admin.view，任何账户都能改自己的）
     */
    public function myShop(Request $request)
    {
        $adminId = (int) $request->adminId;
        $row = Db::name('admins')->where('id', $adminId)
            ->field('id, username, name, shop_code, shop_config')->find();
        if (!$row) {
            return json_fail(404, '账户不存在');
        }
        $row['shop_code'] = \app\service\ShopCode::ensure($adminId);
        $row['shop_config'] = is_string($row['shop_config'])
            ? (json_decode($row['shop_config'], true) ?: [])
            : (is_array($row['shop_config'] ?? null) ? $row['shop_config'] : []);
        $row['shop_baseline'] = $this->shopBaseline();
        $siteUrl = \app\service\SettingService::get('site_url', '');
        $row['site_url'] = is_string($siteUrl) && trim($siteUrl) !== ''
            ? \app\service\SettingService::siteRoot($siteUrl)
            : '';
        return json_ok($row);
    }

    /** POST /admin/admin/saveMyShop  只改当前账户自己的 shop_config */
    public function saveMyShop(Request $request)
    {
        $adminId = (int) $request->adminId;
        $input = (array) $request->post('shop_config', []);
        $row = Db::name('admins')->where('id', $adminId)->field('id, shop_config')->find();
        if (!$row) {
            return json_fail(404, '账户不存在');
        }
        $normalized = $this->normalizeShopConfig($input);
        Db::name('admins')->where('id', $adminId)->update([
            'shop_config' => $normalized,
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        $oldCfg = is_string($row['shop_config'] ?? null)
            ? (json_decode((string) $row['shop_config'], true) ?: [])
            : (array) ($row['shop_config'] ?? []);
        $oldUrls = \app\service\ImageGc::extractUrls($oldCfg);
        $newUrls = \app\service\ImageGc::extractUrls($input);
        $stale = array_diff($oldUrls, $newUrls);
        if ($stale !== []) {
            \app\service\ImageGc::deleteMany($stale, '店铺设置自助保存 #' . $adminId);
        }

        AuditLog::write($request, 'admin.shop_save', '更新我的店铺设置', [
            'fields' => array_keys($input),
        ], ['category' => 'admin', 'target_type' => 'admin', 'target_id' => $adminId]);

        $saved = $normalized ? (json_decode($normalized, true) ?: []) : [];
        return json_ok(['shop_config' => $saved]);
    }

    /** 主系统店铺基线（前端 placeholder 用） */
    private function shopBaseline(): array
    {
        $rows = Db::name('settings')
            ->whereIn('s_key', \app\h5\controller\Config::OVERRIDABLE)
            ->column('s_value', 's_key');
        $baseline = [];
        foreach (\app\h5\controller\Config::OVERRIDABLE as $k) {
            $baseline[$k] = isset($rows[$k]) ? (json_decode($rows[$k], true) ?? '') : '';
        }
        return $baseline;
    }

    /**
     * POST /admin/admin/save 新建/编辑
     * body: {id?, username, name, password?, is_super, status, permissions[]}
     */
    public function save(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.write')) {
            return $deny;
        }

        $id       = (int) $request->post('id', 0);
        $username = trim((string) $request->post('username', ''));
        $name     = trim((string) $request->post('name', ''));
        $password = (string) $request->post('password', '');
        $isSuper  = (int) $request->post('is_super', 0) === 1 ? 1 : 0;
        $status   = (int) $request->post('status', 1) === 1 ? 1 : 0;
        $perms    = $this->cleanPermissions((array) $request->post('permissions', []));
        $shopCode = strtolower(trim((string) $request->post('shop_code', '')));
        $shopConfig = (array) $request->post('shop_config', []);

        // 只有超管可以创建超管，或把普通账号提升为超管
        if ($isSuper === 1 && empty($request->isSuper)) {
            return json_fail(403, '只有超级管理员可以设置超级管理员');
        }
        // 非超管只能授予自己已经拥有的权限，防止自我提权
        if (!$isSuper && !$this->canGrantPermissions($request, $perms)) {
            return json_fail(403, '不能授予自己未拥有的权限');
        }

        if ($name === '') {
            return json_fail(422, '请填写显示名');
        }
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{2,29}$/', $username)) {
            return json_fail(422, '登录名需字母开头，3-30 位字母/数字/下划线');
        }

        // 新建
        if ($id === 0) {
            if ($password === '') {
                return json_fail(422, '请设置初始密码');
            }
            if ($msg = $this->validatePassword($password)) {
                return json_fail(422, $msg);
            }
            if (Db::name('admins')->where('username', $username)->count() > 0) {
                return json_fail(422, '登录名已存在');
            }
            if ($shopCode !== '') {
                if (!preg_match('/^[a-z0-9_-]{2,16}$/', $shopCode)) {
                    return json_fail(422, '店铺标识码只能是小写字母、数字、下划线、短横线，2-16 位');
                }
                if (Db::name('admins')->where('shop_code', $shopCode)->count() > 0) {
                    return json_fail(422, "店铺标识码 {$shopCode} 已被占用");
                }
            }
            $newId = (int) Db::name('admins')->insertGetId([
                'username'      => $username,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'name'          => $name,
                'is_super'      => $isSuper,
                'status'        => $status,
                'shop_code'     => $shopCode !== '' ? $shopCode : null,
                'shop_config'   => $this->normalizeShopConfig($shopConfig),
                'token_version' => 0,
                'created_at'    => date('Y-m-d H:i:s'),
            ]);
            if (!$isSuper) {
                Rbac::sync($newId, $perms);
            }
            // 未指定时自动生成店铺标识码（店铺路径 /site/s/{shop} 用）
            \app\service\ShopCode::ensure($newId);
            AuditLog::write($request, 'admin.create', '新增账户', [
                'username' => $username, 'name' => $name,
                'is_super' => $isSuper, 'perm_count' => count($perms),
            ], ['category' => 'admin', 'target_type' => 'admin', 'target_id' => $newId]);

            return json_ok(['id' => $newId]);
        }

        // 编辑
        $row = Db::name('admins')->where('id', $id)
            ->field('id, username, name, is_super, status, shop_code, shop_config')->find();
        if (!$row) {
            return json_fail(404, '账户不存在');
        }
        $isSelf = $id === (int) $request->adminId;
        $isTargetSuper = (int) $row['is_super'] === 1;

        // 超管账号只能由超管编辑；is_super 标记也只能由超管改动
        if ($isTargetSuper && empty($request->isSuper)) {
            return json_fail(403, '只有超级管理员可以修改超级管理员账号');
        }
        if ($isSuper !== (int) $row['is_super'] && empty($request->isSuper)) {
            return json_fail(403, '只有超级管理员可以变更超管标记');
        }
        // 非超管不能编辑拥有更高（或不可比较）权限的账号，防止通过改密/禁用接管高权限账号
        if (!$isSelf && !$this->canManageAccount($request, $id)) {
            return json_fail(403, '无权管理权限高于自己的账户');
        }
        // 非超管修改自己时，不允许改自己的权限集合（防止自我提权）
        // 前端提交的是 admin_permissions 原始权限，这里也必须按原始集合比较，不能用 Rbac::of 展开后的集合
        if ($isSelf && empty($request->isSuper) && !$isSuper) {
            $before = Db::name('admin_permissions')->where('admin_id', $id)->column('permission');
            $before = array_values(array_unique(array_map('strval', $before)));
            sort($before);
            $after = array_values(array_intersect(array_map('strval', $perms), array_keys(Rbac::PERMISSIONS)));
            sort($after);
            if ($before !== $after) {
                return json_fail(403, '不能修改自己的权限，请联系超级管理员');
            }
        }
        // 非超管只能把「自己已有的权限」分配给他人
        if (!$isSuper && !$this->canGrantPermissions($request, $perms, Rbac::of($id))) {
            return json_fail(403, '不能授予自己未拥有的权限');
        }

        // 唯一超管保护：取消自己的超管、或降级最后一个超管 → 拒绝
        if ((int) $row['is_super'] === 1 && $isSuper === 0) {
            if ($isSelf) {
                return json_fail(422, '不能取消自己的超级管理员身份');
            }
            if (Db::name('admins')->where('is_super', 1)->count() <= 1) {
                return json_fail(422, '系统必须保留至少一个超级管理员');
            }
        }
        // 不能停用自己
        if ($isSelf && $status === 0) {
            return json_fail(422, '不能停用自己的账号');
        }
        // 登录名不可改（避免审计日志对不上），如确需改名请新建
        if ($username !== (string) $row['username']) {
            return json_fail(422, '登录名不可修改');
        }

        // 店铺标识码：允许修改（已发出的旧链接会失效，需提示运营）
        if ($shopCode !== '' && $shopCode !== (string) ($row['shop_code'] ?? '')) {
            if (!preg_match('/^[a-z0-9_-]{2,16}$/', $shopCode)) {
                return json_fail(422, '店铺标识码只能是小写字母、数字、下划线、短横线，2-16 位');
            }
            if (Db::name('admins')->where('shop_code', $shopCode)->where('id', '<>', $id)->count() > 0) {
                return json_fail(422, "店铺标识码 {$shopCode} 已被占用");
            }
        }

        $update = [
            'name'        => $name,
            'is_super'    => $isSuper,
            'status'      => $status,
            'shop_config' => $this->normalizeShopConfig($shopConfig),
        ];
        if ($shopCode !== '') {
            $update['shop_code'] = $shopCode;
        }
        // 换了密码 / 改了超管标记 / 改了启停 → 让旧 Token 失效
        $bumpToken = false;
        if ($password !== '') {
            if ($msg = $this->validatePassword($password)) {
                return json_fail(422, $msg);
            }
            $update['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            $bumpToken = true;
        }
        if ($isSuper !== (int) $row['is_super'] || $status !== (int) $row['status']) {
            $bumpToken = true;
        }
        if ($bumpToken) {
            $update['token_version'] = Db::raw('token_version + 1');
        }
        $update['updated_at'] = date('Y-m-d H:i:s');
        Db::name('admins')->where('id', $id)->update($update);
        // 存量账号可能没有店铺标识码：留空保存时补一个随机码，避免店铺入口永久缺失
        if ($shopCode === '' && (string) ($row['shop_code'] ?? '') === '') {
            \app\service\ShopCode::ensure($id);
        }

        /**
         * 店铺装修换图后清理旧文件（logo / 客服二维码）
         *
         * 必须在 update 之后：referenced() 会查 admins.shop_config，
         * 旧值还在库里时会命中自己。
         */
        $oldShopCfg = is_string($row['shop_config'] ?? null)
            ? (json_decode($row['shop_config'], true) ?: [])
            : (array) ($row['shop_config'] ?? []);
        $oldUrls = \app\service\ImageGc::extractUrls($oldShopCfg);
        $newUrls = \app\service\ImageGc::extractUrls($shopConfig);
        $stale = array_diff($oldUrls, $newUrls);
        if ($stale !== []) {
            \app\service\ImageGc::deleteMany($stale, '店铺装修换图 #' . $id);
        }

        // 权限变更也要让 Token 失效（前端菜单需要刷新）
        if (!$isSuper) {
            $before = Rbac::of($id);
            sort($before);
            $after = array_values(array_intersect(array_map('strval', $perms), array_keys(Rbac::PERMISSIONS)));
            sort($after);
            if ($before !== $after) {
                Rbac::sync($id, $perms);
                Db::name('admins')->where('id', $id)->update([
                    'token_version' => Db::raw('token_version + 1'),
                ]);
            }
        } elseif ((int) $row['is_super'] === 0) {
            // 升级为超管时清掉多余授权
            Db::name('admin_permissions')->where('admin_id', $id)->delete();
        }
        Rbac::flush($id);

        AuditLog::write($request, 'admin.update', '修改账户', [
            'username' => $username, 'is_super' => $isSuper, 'status' => $status,
            'password_reset' => $password !== '',
            'perm_count' => $isSuper ? count(Rbac::PERMISSIONS) : count($perms),
        ], ['category' => 'admin', 'target_type' => 'admin', 'target_id' => $id]);

        return json_ok(['id' => $id]);
    }

    /** POST /admin/admin/status 启停（禁用后旧 Token 立即失效） */
    public function status(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.write')) {
            return $deny;
        }
        $id     = (int) $request->post('id', 0);
        $status = (int) $request->post('status', 0);
        if (!in_array($status, [0, 1], true)) {
            return json_fail(422, 'status 仅支持 1启用 0禁用');
        }
        if ($id === (int) $request->adminId) {
            return json_fail(422, '不能停用自己的账号');
        }
        $row = Db::name('admins')->where('id', $id)->field('id, username, is_super, status')->find();
        if (!$row) {
            return json_fail(404, '账户不存在');
        }
        if ((int) $row['is_super'] === 1 && empty($request->isSuper)) {
            return json_fail(403, '只有超级管理员可以启用/禁用超级管理员账号');
        }
        if (!$this->canManageAccount($request, $id)) {
            return json_fail(403, '无权管理权限高于自己的账户');
        }
        if ((int) $row['is_super'] === 1 && $status === 0) {
            if (Db::name('admins')->where('is_super', 1)->where('status', 1)->count() <= 1) {
                return json_fail(422, '系统必须保留至少一个启用的超级管理员');
            }
        }

        Db::name('admins')->where('id', $id)->update([
            'status'        => $status,
            'token_version' => Db::raw('token_version + 1'),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
        AuditLog::write($request, 'admin.status', $status === 1 ? '启用账户' : '禁用账户', [
            'username' => $row['username'],
            'status'   => $status,
        ], ['category' => 'admin', 'target_type' => 'admin', 'target_id' => $id]);

        return json_ok();
    }

    /** POST /admin/admin/unlock 解除登录失败锁定（不改密码、不改账号状态） */
    public function unlock(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.write')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        $row = Db::name('admins')->where('id', $id)->field('id, username, is_super, last_login_ip')->find();
        if (!$row) {
            return json_fail(404, '账户不存在');
        }
        if (!$this->canManageAccount($request, $id)) {
            return json_fail(403, '无权管理权限高于自己的账户');
        }

        $guard = new LoginGuard();
        $before = $guard->lockStatus((string) $row['username'], (string) ($row['last_login_ip'] ?? ''));
        $guard->unlock((string) $row['username'], (string) ($row['last_login_ip'] ?? ''));

        AuditLog::write($request, 'admin.unlock', '解除账户登录锁定', [
            'username' => (string) $row['username'],
            'locked'   => $before['locked'],
            'remain'   => $before['remain'],
        ], ['category' => 'admin', 'target_type' => 'admin', 'target_id' => $id]);

        return json_ok(['msg' => '已解除登录锁定']);
    }

    /** POST /admin/admin/resetPassword 重置他人密码 */
    public function resetPassword(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.write')) {
            return $deny;
        }
        $id  = (int) $request->post('id', 0);
        $pwd = (string) $request->post('password', '');
        if ($msg = $this->validatePassword($pwd)) {
            return json_fail(422, $msg);
        }
        $row = Db::name('admins')->where('id', $id)->field('id, username, is_super')->find();
        if (!$row) {
            return json_fail(404, '账户不存在');
        }
        if ((int) $row['is_super'] === 1 && empty($request->isSuper)) {
            return json_fail(403, '只有超级管理员可以重置超级管理员密码');
        }
        if ($id !== (int) $request->adminId && !$this->canManageAccount($request, $id)) {
            return json_fail(403, '无权管理权限高于自己的账户');
        }

        Db::name('admins')->where('id', $id)->update([
            'password_hash' => password_hash($pwd, PASSWORD_DEFAULT),
            'token_version' => Db::raw('token_version + 1'),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
        AuditLog::write($request, 'admin.reset_password', '重置账户密码', [
            'username' => $row['username'],
        ], ['category' => 'admin', 'target_type' => 'admin', 'target_id' => $id]);

        return json_ok(['msg' => '密码已重置，该账户需重新登录']);
    }

    /** POST /admin/admin/del 删除账户 */
    public function del(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.write')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        if ($id === (int) $request->adminId) {
            return json_fail(422, '不能删除自己的账号');
        }
        $row = Db::name('admins')->where('id', $id)->field('id, username, is_super')->find();
        if (!$row) {
            return json_fail(404, '账户不存在');
        }
        if ((int) $row['is_super'] === 1 && empty($request->isSuper)) {
            return json_fail(403, '只有超级管理员可以删除超级管理员账号');
        }
        if (!$this->canManageAccount($request, $id)) {
            return json_fail(403, '无权管理权限高于自己的账户');
        }
        // 有历史推广订单的账户保留归属快照，只能禁用，不能删除
        if (Db::name('orders')->where('promo_user_id', $id)->count() > 0) {
            return json_fail(422, '该账户有历史订单，只能禁用，不能删除');
        }
        if ((int) $row['is_super'] === 1 && Db::name('admins')->where('is_super', 1)->count() <= 1) {
            return json_fail(422, '系统必须保留至少一个超级管理员');
        }

        Db::transaction(function () use ($id) {
            Db::name('admin_permissions')->where('admin_id', $id)->delete();
            Db::name('admins')->where('id', $id)->delete();
        });
        AuditLog::write($request, 'admin.delete', '删除账户', [
            'username' => $row['username'],
        ], ['category' => 'admin', 'target_type' => 'admin', 'target_id' => $id]);

        return json_ok();
    }

    /** POST /admin/admin/permissions 单独保存权限（编辑抽屉即时保存用） */
    public function permissions(Request $request)
    {
        if ($deny = Rbac::guard($request, 'admin.write')) {
            return $deny;
        }
        $id    = (int) $request->post('id', 0);
        $perms = $this->cleanPermissions((array) $request->post('permissions', []));
        if ($id === (int) $request->adminId) {
            return json_fail(422, '不能修改自己的权限，请联系超级管理员');
        }
        $row = Db::name('admins')->where('id', $id)->field('id, username, is_super')->find();
        if (!$row) {
            return json_fail(404, '账户不存在');
        }
        if ((int) $row['is_super'] === 1) {
            return json_fail(422, '超级管理员拥有全部权限，无需单独配置');
        }
        if (!$this->canManageAccount($request, $id)) {
            return json_fail(403, '无权管理权限高于自己的账户');
        }
        if (!$this->canGrantPermissions($request, $perms, Rbac::of($id))) {
            return json_fail(403, '不能授予自己未拥有的权限');
        }

        Rbac::sync($id, $perms);
        Db::name('admins')->where('id', $id)->update([
            'token_version' => Db::raw('token_version + 1'),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);
        AuditLog::write($request, 'admin.permissions', '调整账户权限', [
            'username' => $row['username'],
            'count'    => count($perms),
            'list'     => array_values($perms),
        ], ['category' => 'admin', 'target_type' => 'admin', 'target_id' => $id]);

        return json_ok();
    }

    /**
     * 当前操作者能否管理目标账号（编辑/禁用/重置密码/删除/调整权限）。
     *
     * 规则：超管放行；否则目标不能是超管，且目标账号当前权限必须是操作者权限的子集，
     * 防止仅有 admin.write 的普通管理员接管更高权限的非超管账号。
     */
    private function canManageAccount(Request $request, int $targetId): bool
    {
        if (!empty($request->isSuper)) {
            return true;
        }
        $target = Db::name('admins')->where('id', $targetId)->field('id, is_super')->find();
        if (!$target) {
            return false;
        }
        if ((int) $target['is_super'] === 1) {
            return false;
        }
        $targetPerms = Rbac::of($targetId);
        $ownPerms = Rbac::of((int) $request->adminId);
        return array_diff($targetPerms, $ownPerms) === [];
    }

    /**
     * 过滤为合法权限点，避免前端塞入未知键
     * @param array<int,mixed> $perms
     * @return array<int,string>
     */
    private function cleanPermissions(array $perms): array
    {
        $valid = array_keys(Rbac::PERMISSIONS);
        return array_values(array_unique(array_intersect(
            array_map('strval', $perms),
            $valid
        )));
    }

    /**
     * 非超管只能新增自己已拥有的权限，防止「给自己加权限」的横向提权。
     * 目标账号已有但操作者没有的权限可以保留，不要求操作者重新授予。
     *
     * @param array<int,string> $perms
     * @param array<int,string> $existing
     */
    private function canGrantPermissions(Request $request, array $perms, array $existing = []): bool
    {
        if (!empty($request->isSuper)) {
            return true;
        }
        $own = Rbac::of((int) $request->adminId);
        $added = array_diff($perms, $existing);
        return array_diff($added, $own) === [];
    }

    /**
     * 清洗店铺展示配置：只允许白名单键，空值存 null（表示回落主系统）
     * 只存账户真正填了的项，避免冗余
     */
    private function normalizeShopConfig(array $input): ?string
    {
        $allowed = \app\h5\controller\Config::OVERRIDABLE;
        $out = [];
        foreach ($allowed as $k) {
            $v = $input[$k] ?? null;
            if (is_string($v)) {
                $v = trim($v);
            }
            if ($v !== null && $v !== '') {
                $out[$k] = $v;
            }
        }
        return $out === [] ? null : json_encode($out, JSON_UNESCAPED_UNICODE);
    }

    /** 密码强度校验（与其他入口一致） */
    private function validatePassword(string $pwd): ?string
    {
        if (mb_strlen($pwd) < 8) {
            return '密码至少 8 位';
        }
        if (!preg_match('/[A-Za-z]/', $pwd) || !preg_match('/\d/', $pwd)) {
            return '密码需同时包含字母和数字';
        }
        return null;
    }
}
