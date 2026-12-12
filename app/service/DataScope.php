<?php
declare(strict_types=1);

namespace app\service;

use think\Request;
use think\facade\Db;

/**
 * 数据范围（行级权限）
 *
 * 现有两类：
 *   1. 订单：`order.view` 只能看「自己推广的」订单；`order.view.all` 看全系统
 *   2. 销售渠道：`sales.view` 只能看自己的；`sales.view.all` 看全部
 *
 * 判定原则：
 *   - 超管（is_super）不限
 *   - 有对应 .view.all 权限 → 不限
 *   - 否则只限 promo_user_id = 当前 adminId
 *
 * 注意：订单的「归属」按 promo_user_id（店铺路径 /site/s/{shop} 解析出的推广用户快照），
 * 不按销售渠道的 owner_id —— 渠道换负责人不影响历史订单归属。
 */
class DataScope
{
    /** 订单是否可看全部 */
    public static function orderAll(Request $request): bool
    {
        return !empty($request->isSuper)
            || Rbac::can((int) $request->adminId, 'order.view.all');
    }

    /** 数据概览是否可看全站 */
    public static function dashboardAll(Request $request): bool
    {
        return !empty($request->isSuper)
            || Rbac::can((int) $request->adminId, 'dashboard.view.all');
    }

    /** 销售渠道是否可看全部 */
    public static function salesAll(Request $request): bool
    {
        return !empty($request->isSuper)
            || Rbac::can((int) $request->adminId, 'sales.view.all');
    }

    /** 客户是否可看全部 */
    public static function customerAll(Request $request): bool
    {
        return !empty($request->isSuper)
            || Rbac::can((int) $request->adminId, 'customer.view.all');
    }

    /**
     * 客户列表数据范围：服务人 / 推广人 / 在职关系，三者任一命中即可见
     *
     * @param mixed $query
     * @param string $alias customers 表别名
     */
    public static function applyCustomer($query, Request $request, string $alias = 'c'): void
    {
        if (self::customerAll($request)) {
            return;
        }
        $adminId = (int) $request->adminId;
        $query->whereRaw(
            "({$alias}.service_admin_id = ? OR {$alias}.promo_admin_id = ? OR EXISTS ("
            . "SELECT 1 FROM customer_staff cs WHERE cs.customer_id = {$alias}.id AND cs.admin_id = ? AND cs.status = 1))",
            [$adminId, $adminId, $adminId]
        );
    }

    /** 当前用户能否操作某客户 */
    public static function canAccessCustomer(int $customerId, Request $request): bool
    {
        if (self::customerAll($request)) {
            return true;
        }
        $adminId = (int) $request->adminId;
        $row = Db::name('customers')->where('id', $customerId)->field('service_admin_id,promo_admin_id')->find();
        if (!$row) {
            return false;
        }
        if ((int) $row['service_admin_id'] === $adminId || (int) $row['promo_admin_id'] === $adminId) {
            return true;
        }
        return (bool) Db::name('customer_staff')
            ->where('customer_id', $customerId)
            ->where('admin_id', $adminId)
            ->where('status', 1)
            ->find();
    }

    /**
     * 给订单查询加数据范围条件
     * @param mixed $query ThinkORM 查询对象
     */
    public static function applyOrder($query, Request $request): void
    {
        if (self::orderAll($request)) {
            return;
        }
        $query->where('promo_user_id', (int) $request->adminId);
    }

    /** 给数据概览的订单查询加范围（与订单列表同口径，超管/看全部权限不限） */
    public static function applyDashboard($query, Request $request): void
    {
        if (self::dashboardAll($request)) {
            return;
        }
        $query->where('promo_user_id', (int) $request->adminId);
    }

    /**
     * 给销售渠道查询加数据范围条件
     */
    public static function applySales($query, Request $request): void
    {
        if (self::salesAll($request)) {
            return;
        }
        $query->where('owner_id', (int) $request->adminId);
    }

    /** 当前用户能否操作某订单（越权返回 false） */
    public static function canAccessOrder(int $orderId, Request $request): bool
    {
        if (self::orderAll($request)) {
            return true;
        }
        $own = (int) Db::name('orders')
            ->where('id', $orderId)
            ->where('promo_user_id', (int) $request->adminId)
            ->value('promo_user_id') === (int) $request->adminId;
        if ($own) {
            return true;
        }

        // 客服跟进：有跟进权限且该订单有分配给自己的活跃任务（或公共池任务）时允许查看
        if (Rbac::can((int) $request->adminId, 'follow.handle')) {
            try {
                $exists = Db::name('order_follow_runs')->alias('r')
                    ->join('order_follow_instances i', 'i.id = r.instance_id')
                    ->where('r.order_id', $orderId)
                    ->where('i.status', 1)
                    ->where(function ($q) use ($request) {
                        $q->where('r.assignee_id', (int) $request->adminId)
                            ->whereOr(function ($q2) {
                                $q2->whereNull('r.assignee_id');
                            });
                    })
                    ->count();
                if ($exists > 0) {
                    return true;
                }
            } catch (\Throwable) {
                // 跟进表未建时不影响原有订单权限
            }
        }
        return false;
    }

    /** 当前用户能否操作某销售渠道 */
    public static function canAccessSales(int $salesId, Request $request): bool
    {
        if (self::salesAll($request)) {
            return true;
        }
        $owner = Db::name('sales_channels')->where('id', $salesId)->value('owner_id');
        return $owner !== null && (int) $owner === (int) $request->adminId;
    }
}
