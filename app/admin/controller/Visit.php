<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\Rbac;
use app\service\VisitStat;
use think\Request;
use think\Response\Json;

/**
 * 访问统计（数据概览 → 经营数据右上角抽屉）
 *
 * 权限：
 *   visit.view       仅看自己店铺的访问数据
 *   visit.view.all   看全站访问数据（高危）
 *
 * 数据来自 visit_daily_stats 日聚合表，不读订单表、不依赖 Redis / Nginx。
 */
class Visit extends BaseController
{
    /** GET /admin/visit/overview?start=YYYY-MM-DD&end=YYYY-MM-DD */
    public function overview(Request $request)
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }

        [$start, $end] = VisitStat::range($request->get('start'), $request->get('end'));
        $all = $this->canAll($request);
        $type = $all ? 'total' : 'shop_user';
        $id = $all ? 0 : (int) $request->adminId;

        return json_ok([
            'scope'   => $all ? 'all' : 'own',
            'start'   => $start,
            'end'     => $end,
            'summary' => VisitStat::summary($type, $id, $start, $end),
            'trend'   => VisitStat::trend($type, $id, $start, $end),
        ]);
    }

    /** GET /admin/visit/dimensions?type=product|shop_user|channel&start=&end=&keyword=&sort=&order=&page=&pageSize= */
    public function dimensions(Request $request)
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }

        $all = $this->canAll($request);
        $type = strtolower(trim((string) $request->get('type', 'product')));
        if (!in_array($type, ['product', 'shop_user', 'channel'], true)) {
            return json_fail(422, '统计维度不正确');
        }
        // 没有全站权限时只能看自己的店铺，不能通过改 type 看产品/渠道全局数据
        if (!$all && $type !== 'shop_user') {
            return json_fail(403, '只能查看自己店铺的访问数据');
        }

        [$start, $end] = VisitStat::range($request->get('start'), $request->get('end'));
        $keyword = mb_substr(trim((string) $request->get('keyword', '')), 0, 50);
        $sort = (string) $request->get('sort', 'visits');
        $order = (string) $request->get('order', 'desc');
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(5, (int) $request->get('pageSize', 10)));
        $ownId = $all ? 0 : (int) $request->adminId;

        return json_ok(VisitStat::dimensions(
            $type,
            $start,
            $end,
            $keyword,
            $sort,
            $order,
            $page,
            $pageSize,
            $ownId
        ));
    }

    /** 是否有全站数据权限 */
    private function canAll(Request $request): bool
    {
        if (!empty($request->isSuper)) {
            return true;
        }
        return Rbac::can((int) $request->adminId, 'visit.view.all');
    }

    /** visit.view 或 visit.view.all 任一即可进入 */
    private function guard(Request $request): ?Json
    {
        if (!empty($request->isSuper)) {
            return null;
        }
        if (Rbac::canAny((int) $request->adminId, ['visit.view', 'visit.view.all'])) {
            return null;
        }
        \app\service\AuditLog::warn($request, 'rbac.denied', '权限不足被拦截', [
            'permission' => 'visit.view',
            'path'       => $request->pathinfo(),
        ], ['category' => 'system']);
        return json_fail(403, '没有访问统计权限，请联系管理员开通');
    }
}
