<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\Rbac;
use think\facade\Db;
use think\Request;

/**
 * 风控命中记录
 *
 * 数据由 RiskService / RuleEngine 在每次命中时写入 risk_hits。
 * 这里只做查询与统计，不提供删除接口 —— 命中记录是审计凭证，
 * 需要清理时走「系统设置 → 数据清理」（与其它日志统一生命周期）。
 */
class RiskHit extends BaseController
{
    /** GET /admin/risk_hit/list 命中记录列表 */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'risk.hits')) {
            return $deny;
        }

        [$page, $pageSize] = $this->pageParams($request);

        $q = Db::name('risk_hits');

        // 筛选
        if (($v = trim((string) $request->get('ruleId', ''))) !== '') {
            $q->where('rule_id', $v);
        }
        if (($v = trim((string) $request->get('dimension', ''))) !== '') {
            $q->where('dimension', 'like', '%' . $v . '%');
        }
        if (($v = (int) $request->get('action', 0)) > 0) {
            $q->where('action', $v);
        }
        if (($v = trim((string) $request->get('keyword', ''))) !== '') {
            $q->where(function ($w) use ($v) {
                $w->whereLike('dimension_value', "%{$v}%")
                  ->whereOr('order_no', 'like', "%{$v}%")
                  ->whereOr('rule_name', 'like', "%{$v}%");
            });
        }
        $range = $this->dateRange($request);
        if ($range !== null) {
            $q->whereBetween('created_at', $range);
        }

        $total = (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();

        $actionTexts = [1 => '拒绝', 2 => '人机验证', 3 => '短信验证', 4 => '仅记录'];
        foreach ($list as &$r) {
            $r['actionText'] = $actionTexts[(int) $r['action']] ?? '-';
            $r['orderNo'] = $r['order_no'] ?: '';
            $r['dimensionValue'] = $r['dimension_value'];
        }
        unset($r);

        return json_ok(["list" => $list, "total" => $total, "stats" => $this->buildStats()]);
    }

    /** GET /admin/risk_hit/stats 命中统计（概览卡） */
    public function stats(Request $request)
    {
        if ($deny = Rbac::guard($request, 'risk.hits')) {
            return $deny;
        }
        return json_ok($this->buildStats());
    }

    /**
     * 汇总统计
     *
     * 口径：今日 / 近 7 天 / 总计，按动作与规则各分一组。
     */
    private function buildStats(): array
    {
        $today = date('Y-m-d 00:00:00');
        $week  = date('Y-m-d H:i:s', strtotime('-7 days'));

        $count = fn(string $since) => (int) Db::name('risk_hits')
            ->where('created_at', '>=', $since)->count();

        // 按动作分布（近 7 天）
        $byAction = Db::name('risk_hits')
            ->where('created_at', '>=', $week)
            ->field('action, COUNT(*) AS c')
            ->group('action')
            ->select()->toArray();
        $actionMap = [];
        $actionTexts = [1 => '拒绝', 2 => '人机验证', 3 => '短信验证', 4 => '仅记录'];
        foreach ($byAction as $r) {
            $actionMap[] = [
                'action' => (int) $r['action'],
                'text'   => $actionTexts[(int) $r['action']] ?? '-',
                'count'  => (int) $r['c'],
            ];
        }

        // 按规则分布 TOP 5（近 7 天）—— 用来看哪条规则最活跃
        $byRule = Db::name('risk_hits')
            ->where('created_at', '>=', $week)
            ->field('rule_id, rule_name, COUNT(*) AS c')
            ->group('rule_id, rule_name')
            ->order('c', 'desc')
            ->limit(5)
            ->select()->toArray();

        // 放行率：log 动作最终下单成功的比例
        $logTotal = (int) Db::name('risk_hits')->where('action', 4)->where('created_at', '>=', $week)->count();
        $logConverted = (int) Db::name('risk_hits')->where('action', 4)
            ->where('created_at', '>=', $week)->whereNotNull('order_id')->count();

        return [
            'today'  => $count($today),
            'week'   => $count($week),
            'total'  => (int) Db::name('risk_hits')->count(),
            'byAction' => $actionMap,
            'byRule'   => array_map(fn($r) => [
                'ruleId'   => $r['rule_id'],
                'ruleName' => $r['rule_name'],
                'count'    => (int) $r['c'],
            ], $byRule),
            'logTotal'     => $logTotal,
            'logConverted' => $logConverted,
        ];
    }

    /** 分页参数 */
    private function pageParams(Request $request): array
    {
        $page = max(1, (int) $request->get('page', 1));
        $size = (int) $request->get('pageSize', 20);
        $size = max(1, min(200, $size));
        return [$page, $size];
    }

    /** 时间区间：[start, end] 或 null */
    private function dateRange(Request $request): ?array
    {
        $s = trim((string) $request->get('startDate', ''));
        $e = trim((string) $request->get('endDate', ''));
        if ($s === '' && $e === '') {
            return null;
        }
        return [
            $s !== '' ? $s . ' 00:00:00' : '1970-01-01 00:00:00',
            $e !== '' ? $e . ' 23:59:59' : date('Y-m-d 23:59:59'),
        ];
    }
}
