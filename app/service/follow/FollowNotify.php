<?php
declare(strict_types=1);

namespace app\service\follow;

use app\service\notify\NotifyService;
use think\facade\Cache;
use think\facade\Db;

/** 跟进任务通知 */
final class FollowNotify
{
    public static function assigned(array $order, int $runId, array $node): void
    {
        $run = Db::name('order_follow_runs')->where('id', $runId)->find();
        if (!$run) {
            return;
        }
        $assignee = (int) ($run['assignee_id'] ?? 0);
        $extra = [
            'follow_node' => (string) ($node['title'] ?? $run['node_title'] ?? ''),
            'follow_due'  => (string) ($run['due_at'] ?? '未设置'),
        ];
        // 公共池任务通知主管；已分配任务只通知负责人
        $managers = $assignee > 0 ? [] : self::managerIds();
        NotifyService::followEvent($order, 'follow.task_assigned', $extra, $assignee, $managers);
    }

    public static function overdue(array $order, array $run): void
    {
        $runId = (int) ($run['id'] ?? 0);
        if ($runId <= 0) {
            return;
        }
        $cacheKey = 'follow_overdue:' . $runId;
        if (Cache::store('file')->get($cacheKey)) {
            return;
        }
        Cache::store('file')->set($cacheKey, 1, 6 * 3600);
        $extra = [
            'follow_node' => (string) ($run['node_title'] ?? ''),
            'follow_due'  => (string) ($run['due_at'] ?? ''),
        ];
        $assignee = (int) ($run['assignee_id'] ?? 0);
        NotifyService::followEvent($order, 'follow.task_overdue', $extra, $assignee, self::managerIds());
    }

    /** 主管：超管 + 能看全部跟进任务的人 */
    public static function managerIds(): array
    {
        $ids = Db::name('admins')->where('status', 1)->where('is_super', 1)->column('id');
        $perms = Db::name('admin_permissions')->where('permission', 'follow.view.all')->column('admin_id');
        return array_values(array_unique(array_filter(array_map('intval', array_merge($ids, $perms)))));
    }
}
