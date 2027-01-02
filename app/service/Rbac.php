<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;

/**
 * 权限点字典与判定
 *
 * 设计：**不设角色表**，按用户直接绑定权限点（admin_permissions）。
 * 超级管理员（admins.is_super = 1）绕过所有权限校验。
 *
 * ⚠️ 新增功能模块时必须同步在此登记权限点（AGENTS.md「权限点同步准则」）：
 *    1) 在 self::PERMISSIONS 里加 `模块.动作` 与中文标签
 *    2) 在 AdminRbac::MAP 里登记写操作接口 → 权限点
 *    3) 前端路由 meta.permission 填上对应 view 权限点
 *    4) 老用户需要补授权时，用 `power` 页勾选或执行 scripts/grant-permission.php
 */
class Rbac
{
    /**
     * 全部权限点
     * 结构：权限点 => [group 模块名, label 中文动作, high 高危(红色标记)]
     *
     * 顺序即前端渲染顺序，按左侧菜单顺序排列。
     */
    public const PERMISSIONS = [
        // 数据概览
        'dashboard.view'        => ['group' => '数据概览', 'label' => '查看数据概览（仅自己推广的数据）', 'high' => false],
        'dashboard.view.all'    => ['group' => '数据概览', 'label' => '查看全站数据概览', 'high' => true],
        'visit.view'            => ['group' => '数据概览', 'label' => '查看访问统计（仅自己店铺）', 'high' => false],
        'visit.view.all'        => ['group' => '数据概览', 'label' => '查看全站访问统计', 'high' => true],

        // 账户管理
        'admin.view'            => ['group' => '账户管理', 'label' => '查看账户列表', 'high' => false],
        'admin.write'           => ['group' => '账户管理', 'label' => '新增/编辑账户、重置密码', 'high' => true],

        // 产品管理
        'product.view'          => ['group' => '产品管理', 'label' => '查看产品', 'high' => false],
        'product.write'         => ['group' => '产品管理', 'label' => '新增/编辑产品、上下架', 'high' => false],
        'product.del'           => ['group' => '产品管理', 'label' => '删除产品', 'high' => true],
        'product.import'        => ['group' => '产品管理', 'label' => '从上游导入产品', 'high' => false],
        'product.sync'          => ['group' => '产品管理', 'label' => '手动同步上游商品（同步下架/立即同步）', 'high' => true],
        'product.commission_view' => ['group' => '产品管理', 'label' => '查看商品佣金与结算规则（列表/详情/规格/导入/排序/筛选/侧边栏）', 'high' => true, 'field' => true],
        'product.api_pricing_view' => ['group' => '产品管理', 'label' => '查看开放 API 价格与佣金', 'high' => true, 'field' => true],
        'product.upstream_info_view' => ['group' => '产品管理', 'label' => '查看上游渠道/编码/备注/原始数据', 'high' => false, 'field' => true],

        // 开放 API
        'openapi.view'          => ['group' => '开放 API', 'label' => '查看 API 配置、调用日志与回调记录', 'high' => false],
        'openapi.manage'        => ['group' => '开放 API', 'label' => '管理 API 配置、密钥与回调重发', 'high' => true],
        'openapi.balance'       => ['group' => '开放 API', 'label' => '调整销售渠道 API 余额', 'high' => true],

        // 数据导出
        'export.view'           => ['group' => '数据导出', 'label' => '查看数据导出中心与导出记录', 'high' => false],
        'export.create'         => ['group' => '数据导出', 'label' => '创建/下载/删除自己的导出任务', 'high' => false],
        'export.pii_full'       => ['group' => '数据导出', 'label' => '导出明文客户信息（姓名/手机号/详细地址）', 'high' => true],

        // 订单管理
        'order.view'            => ['group' => '订单管理', 'label' => '查看订单（仅自己推广的）', 'high' => false],
        'order.view.all'        => ['group' => '订单管理', 'label' => '查看全系统订单（不限归属）', 'high' => true],
        'order.edit'            => ['group' => '订单管理', 'label' => '编辑订单信息', 'high' => false],
        'order.commission'      => ['group' => '订单管理', 'label' => '修改订单佣金', 'high' => true],
        'order.note'            => ['group' => '订单管理', 'label' => '填写内部备注', 'high' => false],
        'order.push'            => ['group' => '订单管理', 'label' => '推送/重推上游', 'high' => false],
        'order.cancel'          => ['group' => '订单管理', 'label' => '取消订单', 'high' => true],
        'order.express'         => ['group' => '订单管理', 'label' => '填写物流单号', 'high' => false],
        'order.activate'        => ['group' => '订单管理', 'label' => '标记已激活', 'high' => false],
        'order.settle'          => ['group' => '订单管理', 'label' => '置为已结算并完成订单', 'high' => true],
        'order.resend_photo'    => ['group' => '订单管理', 'label' => '修改/补传照片', 'high' => false],
        'order.idcard.reveal'   => ['group' => '订单管理', 'label' => '查看身份证明文', 'high' => true],
        'order.refund'          => ['group' => '订单管理', 'label' => '发起退款', 'high' => true],
        'order.export'          => ['group' => '数据导出', 'label' => '导出订单（旧版兼容，等同数据导出查看+创建）', 'high' => false],
        'order.blacklist'       => ['group' => '订单管理', 'label' => '从订单拉黑客户', 'high' => false],
        'order.archive'         => ['group' => '订单管理', 'label' => '归档/恢复订单', 'high' => false],
        'order.purge'           => ['group' => '订单管理', 'label' => '彻底删除订单（不可恢复）', 'high' => true],
        'order.commission_view' => ['group' => '订单管理', 'label' => '查看订单佣金与佣金统计（列表/详情/导出/看板）', 'high' => true, 'field' => true],
        'order.finance_view'    => ['group' => '订单管理', 'label' => '查看订单财务信息（支付/首充/退款/财务状态）', 'high' => true, 'field' => true],

        // 客户管理
        'customer.view'         => ['group' => '企微客户', 'label' => '查看客户（仅自己服务/推广的）', 'high' => false],
        'customer.view.all'     => ['group' => '企微客户', 'label' => '查看全部客户', 'high' => true],
        'customer.edit'         => ['group' => '企微客户', 'label' => '编辑客户资料/备注', 'high' => false],
        'customer.tags'         => ['group' => '企微客户', 'label' => '管理客户标签', 'high' => false],
        'customer.bind'         => ['group' => '企微客户', 'label' => '绑定/解绑历史订单', 'high' => false],
        'customer.transfer'     => ['group' => '企微客户', 'label' => '转交客户', 'high' => true],
        'customer.merge'        => ['group' => '企微客户', 'label' => '合并重复客户', 'high' => true],
        'customer.link'         => ['group' => '企微客户', 'label' => '生成客户专属下单链接', 'high' => false],
        'wecom.sidebar'         => ['group' => '企微客户', 'label' => '使用企业微信聊天侧边栏', 'high' => false],

        // 客服跟进
        'follow.view'           => ['group' => '客服跟进', 'label' => '查看客服工作台', 'high' => false],
        'follow.handle'         => ['group' => '客服跟进', 'label' => '处理跟进任务、认领/完成/延后', 'high' => false],
        'follow.assign'         => ['group' => '客服跟进', 'label' => '分配/转交跟进任务', 'high' => false],
        'follow.skip'           => ['group' => '客服跟进', 'label' => '跳过跟进节点', 'high' => true],
        'follow.force'          => ['group' => '客服跟进', 'label' => '强行完成/提前结束流程', 'high' => true],
        'follow.node'           => ['group' => '客服跟进', 'label' => '管理节点库', 'high' => false],
        'follow.flow'           => ['group' => '客服跟进', 'label' => '配置/发布跟进流程', 'high' => true],
        'follow.view.all'       => ['group' => '客服跟进', 'label' => '查看全部员工跟进任务', 'high' => true],
        'follow.report'         => ['group' => '客服跟进', 'label' => '查看跟进报表', 'high' => false],

        // 销售渠道
        'sales.view'            => ['group' => '销售渠道', 'label' => '查看销售渠道（仅自己）', 'high' => false],
        'sales.view.all'        => ['group' => '销售渠道', 'label' => '查看所有人的销售渠道', 'high' => true],
        'sales.write'           => ['group' => '销售渠道', 'label' => '新增/编辑渠道、启停', 'high' => false],
        'sales.del'             => ['group' => '销售渠道', 'label' => '删除销售渠道', 'high' => true],

        // 渠道管理（上游）
        'channel.view'          => ['group' => '渠道管理', 'label' => '查看上游渠道', 'high' => false],
        'channel.write'         => ['group' => '渠道管理', 'label' => '新增/编辑渠道、启停', 'high' => true],
        'channel.del'           => ['group' => '渠道管理', 'label' => '删除上游渠道', 'high' => true],
        'channel.test'          => ['group' => '渠道管理', 'label' => '连通测试', 'high' => false],
        'channel.log'           => ['group' => '渠道管理', 'label' => '查看上游请求日志', 'high' => false],
        'channel.log_sensitive' => ['group' => '渠道管理', 'label' => '查看上游日志原始报文（开启调试模式）', 'high' => true],

        // 系统日志
        'log.view'              => ['group' => '系统日志', 'label' => '查看全部系统日志', 'high' => false],
        'log.audit'             => ['group' => '系统日志', 'label' => '查看操作日志', 'high' => false],
        'log.apizes'            => ['group' => '系统日志', 'label' => '查看 ApiZes 日志', 'high' => false],
        'log.channel'           => ['group' => '系统日志', 'label' => '查看上游请求日志', 'high' => false],
        'log.verify'            => ['group' => '系统日志', 'label' => '查看验证记录', 'high' => false],

        // 风控管理
        'risk.view'             => ['group' => '风控管理', 'label' => '查看黑名单', 'high' => false],
        'risk.write'            => ['group' => '风控管理', 'label' => '新增/编辑/解除黑名单', 'high' => false],
        'risk.hits'             => ['group' => '风控管理', 'label' => '查看风控命中记录', 'high' => false],

        // 系统设置
        'setting.view'          => ['group' => '系统设置', 'label' => '查看系统设置', 'high' => false],
        'setting.site'          => ['group' => '系统设置', 'label' => '修改基础信息/品牌展示', 'high' => false],
        'setting.api'           => ['group' => '系统设置', 'label' => '修改接口服务（ApiZes/AI/物流订阅）', 'high' => false],
        'setting.pay'           => ['group' => '系统设置', 'label' => '修改支付配置与支付密钥', 'high' => true],
        'setting.wechat'        => ['group' => '系统设置', 'label' => '修改微信配置（公众号/分享）', 'high' => true],
        'setting.wecom'         => ['group' => '系统设置', 'label' => '修改企业微信配置（应用/回调/客户联系）', 'high' => true],
        'wecom.sync'            => ['group' => '系统设置', 'label' => '同步企业微信成员与客户', 'high' => true],
        'setting.risk'          => ['group' => '系统设置', 'label' => '修改风控规则', 'high' => false],
        'setting.security'      => ['group' => '系统设置', 'label' => '修改安全防护/短信/查单策略', 'high' => true],
        'setting.storage'       => ['group' => '系统设置', 'label' => '修改存储配置与存储凭证', 'high' => true],
        'setting.cleanup'       => ['group' => '系统设置', 'label' => '数据清理配置与执行', 'high' => true],
        'setting.write'         => ['group' => '系统设置', 'label' => '修改全部系统设置（兼容旧权限）', 'high' => true],
        'notify.view'           => ['group' => '系统设置', 'label' => '查看通知日志', 'high' => false],
        'notify.admin'          => ['group' => '系统设置', 'label' => '配置全局通知通道与默认订阅', 'high' => true],
        'system.info'           => ['group' => '系统设置', 'label' => '查看系统信息（版本/服务器/环境）', 'high' => true],
        'system.update'         => ['group' => '系统设置', 'label' => '在线更新（检查/升级/回滚）', 'high' => true],
    ];

    /** 内存缓存：一次请求内只查一次 */
    private static array $cache = [];

    /** 取某管理员的权限点列表 */
    public static function of(int $adminId): array
    {
        if (isset(self::$cache[$adminId])) {
            return self::$cache[$adminId];
        }
        $isSuper = (int) Db::name('admins')->where('id', $adminId)->value('is_super');
        if ($isSuper === 1) {
            // 超管：返回全部已知权限点，前端勾选界面才能全亮
            return self::$cache[$adminId] = array_keys(self::PERMISSIONS);
        }
        $list = Db::name('admin_permissions')
            ->where('admin_id', $adminId)
            ->column('permission');
        // 过滤掉已不存在的权限点（代码删了某项能力后残留的授权）
        $list = array_values(array_filter($list, fn($p) => isset(self::PERMISSIONS[$p])));

        /**
         * 兼容与管理权限展开：
         * - setting.write 是旧版权限，继续代表全部设置项；
         * - log.view 继续代表全部日志 Tab；
         * - 只分配某个细项时，自动补上页面入口 setting.view / log.view；
         * - notify.admin 自动补 notify.view，避免配置管理员看不到通知日志。
         */
        $expand = static function (string $prefix) use (&$list): void {
            foreach (array_keys(self::PERMISSIONS) as $permission) {
                if (str_starts_with($permission, $prefix)) {
                    $list[] = $permission;
                }
            }
        };
        if (in_array('setting.write', $list, true)) {
            $expand('setting.');
        }
        if (in_array('log.view', $list, true)) {
            $expand('log.');
            $list[] = 'notify.view';
        }
        foreach (array_keys(self::PERMISSIONS) as $permission) {
            if (str_starts_with($permission, 'log.') && in_array($permission, $list, true)) {
                $list[] = 'log.view';
            }
        }
        if (in_array('notify.admin', $list, true)) {
            $list[] = 'notify.view';
        }
        // 旧版 order.export 兼容为数据导出查看 + 创建；创建权限隐含查看
        if (in_array('order.export', $list, true)) {
            $list[] = 'export.view';
            $list[] = 'export.create';
        }
        if (in_array('export.create', $list, true)) {
            $list[] = 'export.view';
        }
        if (in_array('export.pii_full', $list, true)) {
            $list[] = 'export.view';
            $list[] = 'export.create';
        }
        if (in_array('openapi.manage', $list, true) || in_array('openapi.balance', $list, true)) {
            $list[] = 'openapi.view';
        }
        // 修改佣金/退款/结算必然需要查看对应字段
        if (in_array('order.commission', $list, true)) {
            $list[] = 'order.commission_view';
        }
        if (in_array('order.refund', $list, true) || in_array('order.settle', $list, true)) {
            $list[] = 'order.finance_view';
        }
        // 上游导入必须使用上游产品编码，自动附带上游信息查看权限
        if (in_array('product.import', $list, true)) {
            $list[] = 'product.upstream_info_view';
        }
        // 有更新权限必然需要查看当前版本/环境；不能只给升级按钮不给系统信息
        if (in_array('system.update', $list, true)) {
            $list[] = 'system.info';
        }
        // 「查看全部」必须隐含「查看」：否则只分配 xxx.view.all 时连页面入口都进不去
        foreach (['dashboard', 'visit', 'order', 'customer', 'follow', 'sales'] as $prefix) {
            if (in_array($prefix . '.view.all', $list, true)) {
                $list[] = $prefix . '.view';
            }
        }
        return self::$cache[$adminId] = array_values(array_unique($list));
    }

    /** 判定单个权限点 */
    public static function can(int $adminId, string $permission): bool
    {
        if ($adminId <= 0) {
            return false;
        }
        return in_array($permission, self::of($adminId), true);
    }

    /** 判定任一权限点 */
    public static function canAny(int $adminId, array $permissions): bool
    {
        $own = self::of($adminId);
        foreach ($permissions as $p) {
            if (in_array($p, $own, true)) {
                return true;
            }
        }
        return false;
    }

    /** 全量字典（前端渲染分组勾选框） */
    public static function groups(): array
    {
        $out = [];
        foreach (self::PERMISSIONS as $code => $meta) {
            $out[$meta['group']][] = [
                'code'  => $code,
                'label' => $meta['label'],
                'high'  => $meta['high'],
                'field' => (bool) ($meta['field'] ?? false),
            ];
        }
        return $out;
    }

    /** 清空缓存（改权限后同请求内需要重新判定时用） */
    public static function flush(?int $adminId = null): void
    {
        if ($adminId === null) {
            self::$cache = [];
        } else {
            unset(self::$cache[$adminId]);
        }
    }

    /** 覆盖写入某管理员的权限（先删后插） */
    public static function sync(int $adminId, array $permissions): void
    {
        $perms = [];
        foreach ($permissions as $p) {
            $p = (string) $p;
            if (isset(self::PERMISSIONS[$p])) {
                $perms[$p] = true;   // 去重
            }
        }
        Db::transaction(static function () use ($adminId, $perms): void {
            Db::name('admin_permissions')->where('admin_id', $adminId)->delete();
            if ($perms) {
                $rows = [];
                $now = date('Y-m-d H:i:s');
                foreach (array_keys($perms) as $p) {
                    $rows[] = ['admin_id' => $adminId, 'permission' => $p, 'created_at' => $now];
                }
                Db::name('admin_permissions')->insertAll($rows);
            }
        });
        self::flush($adminId);
    }

    /**
     * 控制器内联校验：默认拒绝
     * 用法：if ($deny = \app\service\Rbac::guard($request, 'order.view')) return $deny;
     */
    public static function guard(\think\Request $request, string $permission): ?\think\Response\Json
    {
        if (!empty($request->isSuper)) {
            return null;
        }
        if (self::can((int) $request->adminId, $permission)) {
            return null;
        }
        \app\service\AuditLog::warn($request, 'rbac.denied', '权限不足被拦截', [
            'permission' => $permission,
            'path'       => $request->pathinfo(),
        ], ['category' => 'system']);
        return json_fail(403, '没有该操作权限，请联系管理员开通');
    }

    /** 控制器内联校验：满足任一权限点即放行 */
    public static function guardAny(\think\Request $request, array $permissions): ?\think\Response\Json
    {
        if (!empty($request->isSuper)) {
            return null;
        }
        if (self::canAny((int) $request->adminId, $permissions)) {
            return null;
        }
        \app\service\AuditLog::warn($request, 'rbac.denied', '权限不足被拦截', [
            'permission' => implode('|', $permissions),
            'path'       => $request->pathinfo(),
        ], ['category' => 'system']);
        return json_fail(403, '没有该操作权限，请联系管理员开通');
    }
}
