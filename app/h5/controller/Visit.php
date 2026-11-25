<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\VisitStat;
use think\facade\Log;
use think\Request;

/**
 * C 端页面访问上报（免登录）
 *
 * 前端按路由切换收集事件，批量 POST JSON：
 *   {"events":[{"p":"home","f":"","pid":0,"u":"s1","c":"xhs001","t":1764...}]}
 *
 * 只做日聚合，不落明细；接口始终返回 2xx 业务信封，避免 sendBeacon 报错干扰页面。
 */
class Visit extends BaseController
{
    public function report(Request $request)
    {
        $raw = $request->getContent();
        if (strlen($raw) > 65536) {
            return json_ok(['accepted' => 0], 'ignored');
        }

        $payload = json_decode($raw, true);
        $events = is_array($payload) ? ($payload['events'] ?? null) : null;
        if (!is_array($events) || !$events) {
            return json_ok(['accepted' => 0], 'ignored');
        }

        if (!VisitStat::allowReport((string) $request->ip())) {
            return json_ok(['accepted' => 0], 'ignored');
        }

        try {
            $accepted = VisitStat::report($events);
        } catch (\Throwable $e) {
            // 统计失败不能影响用户浏览；写错误日志便于排查
            Log::error('[visit] 上报失败：' . $e->getMessage());
            $accepted = 0;
        }

        return json_ok(['accepted' => $accepted]);
    }
}
