<?php
declare(strict_types=1);

namespace app\service\follow;

use app\service\DataScope;
use app\service\FieldPermission;
use app\service\OrderService;
use app\service\pay\PayService;
use app\service\Rbac;
use think\facade\Db;
use think\Request;

/**
 * 客服工作台查询：KPI、任务队列、订单流程详情、未配置流程
 */
final class FollowQueryService
{
    public static function canAll(Request $request): bool
    {
        return !empty($request->isSuper) || Rbac::can((int) $request->adminId, 'follow.view.all');
    }

    public static function stats(Request $request): array
    {
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d 00:00:00');
        $base = self::baseRunQuery($request);
        self::applyScope($base, $request, 'all');
        $out = [
            'current'      => self::countBucket(clone $base, 'current', $now, $today),
            'deferred'     => self::countBucket(clone $base, 'deferred', $now, $today),
            'overdue'      => self::countBucket(clone $base, 'overdue', $now, $today),
            'unassigned'   => self::countBucket(clone $base, 'unassigned', $now, $today),
            'completed'    => self::countBucket(clone $base, 'completed', $now, $today),
            'unconfigured' => 0,
        ];
        if (self::canManageUnconfigured($request)) {
            $out['unconfigured'] = self::unconfiguredQuery($request)->count();
        }
        return $out;
    }

    public static function tasks(Request $request): array
    {
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d 00:00:00');
        $query = self::baseRunQuery($request)
            ->field('r.*, i.flow_id, i.flow_version, i.status AS instance_status, '
                . 'f.name AS flow_name, f.flow_type, '
                . 'o.order_no, o.receiver_name, o.receiver_phone, o.receiver_province, o.receiver_city, '
                . 'o.receiver_district, o.receiver_address, o.admin_note, o.status AS order_status, '
                . 'o.pay_status, o.pay_amount, o.pay_method, o.product_id, o.product_snapshot, o.created_at AS order_created_at')
            ->join('follow_flows f', 'f.id = i.flow_id', 'left');

        $bucket = (string) $request->get('bucket', 'current');
        self::applyScope($query, $request, 'mine');
        if ((string) $request->get('scope', 'mine') === 'mine' && $bucket === 'unassigned') {
            // 公共池桶本身就是未分配任务，不叠加「我的」条件（由 applyBucket 处理）
        }

        self::applyBucket($query, $bucket, $now, $today);

        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $like = "%{$keyword}%";
            $query->where(function ($q) use ($like) {
                $q->whereLike('o.order_no', $like)
                    ->whereOr('o.receiver_name', 'like', $like)
                    ->whereOr('o.receiver_phone', 'like', $like)
                    ->whereOr('r.node_title', 'like', $like);
            });
        }
        $productId = (int) $request->get('productId', 0);
        if ($productId > 0) {
            $query->where('o.product_id', $productId);
        }

        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('pageSize', 20)));
        $total = (clone $query)->count();
        $rows = $query->order('r.id', 'asc')->page($page, $pageSize)->select()->toArray();

        $adminIds = array_values(array_unique(array_filter(array_column($rows, 'assignee_id'))));
        $adminNames = [];
        if ($adminIds !== []) {
            foreach (Db::name('admins')->whereIn('id', $adminIds)->field('id,name,username')->select()->toArray() as $admin) {
                $adminNames[(int) $admin['id']] = $admin;
            }
        }
        $list = [];
        foreach ($rows as $row) {
            $snapshot = is_string($row['product_snapshot'] ?? null)
                ? (json_decode((string) $row['product_snapshot'], true) ?: [])
                : [];
            unset($row['product_snapshot']);
            $row['product_title'] = (string) ($snapshot['title'] ?? '');
            $row['spec_name'] = (string) ($snapshot['spec_name'] ?? '');
            $row['spec_desc'] = (string) ($snapshot['spec_desc'] ?? '');
            $row['receiver_phone_masked'] = mask_phone((string) ($row['receiver_phone'] ?? ''));
            $row['orderStatusText'] = OrderService::STATUS_LABELS[(int) $row['order_status']] ?? '';
            $row['payMethodText'] = PayService::methodLabel((string) ($row['pay_method'] ?? ''));
            $row['assignee_name'] = self::adminName($row['assignee_id'] ?? null, $adminNames);
            $row['bucket'] = self::bucketOf($row, $now, $today);
            $row['runStatusText'] = FollowEngine::RUN_LABELS[(int) $row['status']] ?? '';
            $row['result'] = is_string($row['result'] ?? null)
                ? (json_decode((string) $row['result'], true) ?: [])
                : ($row['result'] ?? []);
            $list[] = $row;
        }

        FieldPermission::sanitizeOrderPayload($list, (int) $request->adminId);
        return ['list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize];
    }

    public static function detail(int $orderId, Request $request): array
    {
        if (!DataScope::canAccessOrder($orderId, $request)
            && !self::canAccessFollowOrder($orderId, $request)) {
            throw new \RuntimeException('无权查看该订单');
        }
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            throw new \RuntimeException('订单不存在');
        }
        $snapshot = is_string($order['product_snapshot'] ?? null)
            ? (json_decode((string) $order['product_snapshot'], true) ?: [])
            : [];
        $orderOut = [
            'id' => (int) $order['id'],
            'order_no' => (string) $order['order_no'],
            'status' => (int) $order['status'],
            'statusText' => OrderService::STATUS_LABELS[(int) $order['status']] ?? '',
            'receiver_name' => (string) $order['receiver_name'],
            'receiver_phone' => (string) $order['receiver_phone'],
            'receiver_phone_masked' => mask_phone((string) $order['receiver_phone']),
            'region' => trim((string) $order['receiver_province'] . $order['receiver_city'] . $order['receiver_district']),
            'receiver_address' => (string) $order['receiver_address'],
            'select_number' => (string) ($order['select_number'] ?? ''),
            'express_company' => (string) ($order['express_company'] ?? ''),
            'express_no' => (string) ($order['express_no'] ?? ''),
            'pay_status' => (int) ($order['pay_status'] ?? 0),
            'pay_amount' => (float) ($order['pay_amount'] ?? 0),
            'payMethodText' => PayService::methodLabel((string) ($order['pay_method'] ?? '')),
            'pay_time' => (string) ($order['pay_time'] ?? ''),
            'admin_note' => (string) ($order['admin_note'] ?? ''),
            'product_id' => (int) $order['product_id'],
            'product_title' => (string) ($snapshot['title'] ?? ''),
            'spec_name' => (string) ($order['spec_name'] ?? $snapshot['spec_name'] ?? ''),
            'spec_desc' => (string) ($order['spec_desc'] ?? $snapshot['spec_desc'] ?? ''),
            'created_at' => (string) $order['created_at'],
        ];
        FieldPermission::sanitizeOrderPayload($orderOut, (int) $request->adminId);

        $instances = Db::name('order_follow_instances')->where('order_id', $orderId)->order('id', 'asc')->select()->toArray();
        $flows = [];
        foreach ($instances as $instance) {
            $flow = Db::name('follow_flows')->where('id', (int) $instance['flow_id'])->find();
            try {
                $definition = FollowFlowService::versionDefinition((int) $instance['flow_id'], (int) $instance['flow_version']);
            } catch (\Throwable) {
                $definition = ['nodes' => [], 'edges' => []];
            }
            $runs = Db::name('order_follow_runs')->where('instance_id', (int) $instance['id'])->order('id', 'asc')->select()->toArray();
            $byKey = [];
            foreach ($runs as $run) {
                $byKey[$run['node_key']] = $run;
            }
            $steps = [];
            foreach ((array) ($definition['nodes'] ?? []) as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $key = (string) ($node['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $type = (string) ($node['type'] ?? '');
                if (in_array($type, ['start', 'end'], true)) {
                    continue;
                }
                $run = $byKey[$key] ?? null;
                $state = 'pending';
                if ($run) {
                    $st = (int) $run['status'];
                    if ($st === FollowEngine::RUN_DONE) $state = 'done';
                    elseif ($st === FollowEngine::RUN_SKIPPED) $state = 'skipped';
                    elseif ($st === FollowEngine::RUN_ERROR) $state = 'error';
                    elseif ($st === FollowEngine::RUN_DEFERRED) $state = 'deferred';
                    elseif ($st === FollowEngine::RUN_PROCESSING) $state = 'processing';
                }
                if ((int) $instance['status'] === FollowEngine::INSTANCE_RUNNING
                    && (string) $instance['current_node_key'] === $key
                ) {
                    $state = $state === 'pending' ? 'current' : $state;
                }
                if ($state === 'pending' && $instance['current_node_key'] === $key) {
                    $state = 'current';
                }
                $steps[] = [
                    'key' => $key,
                    'title' => (string) ($node['title'] ?? $key),
                    'type' => $type,
                    'state' => $state,
                    'runStatus' => $run ? (int) $run['status'] : null,
                    'runStatusText' => $run ? (FollowEngine::RUN_LABELS[(int) $run['status']] ?? '') : '',
                    'due_at' => (string) ($run['due_at'] ?? ''),
                    'next_at' => (string) ($run['next_at'] ?? ''),
                    'result' => $run && is_string($run['result'] ?? null)
                        ? (json_decode((string) $run['result'], true) ?: [])
                        : ($run['result'] ?? []),
                ];
            }
            $currentRun = null;
            if ((int) $instance['current_run_id'] > 0) {
                $currentRun = Db::name('order_follow_runs')->where('id', (int) $instance['current_run_id'])->find();
            }
            $node = null;
            if ($currentRun) {
                $node = FollowEngine::nodeOfPublic($definition, (string) $currentRun['node_key']);
            }
            $flows[] = [
                'id' => (int) $instance['id'],
                'flow_id' => (int) $instance['flow_id'],
                'flow_name' => (string) ($flow['name'] ?? ''),
                'flow_type' => (string) ($instance['flow_type'] ?? 'main'),
                'flow_version' => (int) $instance['flow_version'],
                'status' => (int) $instance['status'],
                'statusText' => [1 => '运行中', 2 => '已完成', 3 => '已取消'][(int) $instance['status']] ?? '',
                'current_node_key' => (string) ($instance['current_node_key'] ?? ''),
                'current_node_title' => $currentRun ? (string) ($currentRun['node_title'] ?? '') : '',
                'current_run' => $currentRun,
                'current_node' => $node,
                'steps' => $steps,
            ];
        }

        $logs = Db::name('order_follow_logs')->where('order_id', $orderId)->order('id', 'desc')->limit(100)->select()->toArray();
        foreach ($logs as &$log) {
            $log['content'] = is_string($log['content'] ?? null)
                ? (json_decode((string) $log['content'], true) ?: [])
                : ($log['content'] ?? []);
        }
        unset($log);

        $result = ['order' => $orderOut, 'flows' => $flows, 'logs' => $logs];
        FieldPermission::sanitizeOrderPayload($result, (int) $request->adminId);
        return $result;
    }

    /**
     * 仅跟进查看权限（follow.view / follow.view.all）的用户也能打开任务详情：
     * 只要该订单存在分配给当前用户或公共池的跟进任务即可。
     */
    private static function canAccessFollowOrder(int $orderId, Request $request): bool
    {
        if ($orderId <= 0) {
            return false;
        }
        if (self::canAll($request)) {
            return true;
        }
        $adminId = (int) $request->adminId;
        return (bool) Db::name('order_follow_runs')->alias('r')
            ->join('order_follow_instances i', 'i.id = r.instance_id')
            ->where('r.order_id', $orderId)
            ->where(function ($q) use ($adminId) {
                $q->where('r.assignee_id', $adminId)->whereOr('r.assignee_id', null);
            })
            ->count();
    }

    public static function unconfigured(Request $request): array
    {
        $query = self::unconfiguredQuery($request);
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $like = "%{$keyword}%";
            $query->where(function ($q) use ($like) {
                $q->whereLike('o.order_no', $like)
                    ->whereOr('o.receiver_name', 'like', $like)
                    ->whereOr('o.receiver_phone', 'like', $like);
            });
        }
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('pageSize', 20)));
        $total = (clone $query)->count();
        $rows = $query->field('o.id,o.order_no,o.receiver_name,o.receiver_phone,o.product_id,o.product_snapshot,o.status,o.created_at')
            ->order('o.id', 'desc')->page($page, $pageSize)->select()->toArray();
        foreach ($rows as &$row) {
            $snapshot = is_string($row['product_snapshot'] ?? null)
                ? (json_decode((string) $row['product_snapshot'], true) ?: [])
                : [];
            unset($row['product_snapshot']);
            $row['product_title'] = (string) ($snapshot['title'] ?? '');
            $row['receiver_phone_masked'] = mask_phone((string) ($row['receiver_phone'] ?? ''));
            $row['statusText'] = OrderService::STATUS_LABELS[(int) $row['status']] ?? '';
        }
        unset($row);
        return ['list' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize];
    }

    public static function canManageUnconfigured(Request $request): bool
    {
        return !empty($request->isSuper) || Rbac::can((int) $request->adminId, 'follow.flow');
    }

    /**
     * scope=mine 时限制为当前客服任务（主管仅看自己；普通客服含公共池）
     * stats 未传 scope 时按 all 处理，tasks 未传 scope 时默认 mine
     */
    private static function applyScope($query, Request $request, string $default): void
    {
        $scope = (string) $request->get('scope', $default);
        if ($scope !== 'mine') {
            return;
        }
        $adminId = (int) $request->adminId;
        if (self::canAll($request)) {
            $query->where('r.assignee_id', $adminId);
            return;
        }
        // 普通客服的「我的任务」包含公共池，否则无法认领
        $query->where(function ($q) use ($adminId) {
            $q->where('r.assignee_id', $adminId)
                ->whereOr(function ($q2) {
                    $q2->whereNull('r.assignee_id');
                });
        });
    }

    private static function baseRunQuery(Request $request)
    {
        $query = Db::name('order_follow_runs')->alias('r')
            ->join('order_follow_instances i', 'i.id = r.instance_id')
            ->join('orders o', 'o.id = r.order_id')
            ->where('r.node_type', 'manual');
        if (!self::canAll($request)) {
            $adminId = (int) $request->adminId;
            $query->where(function ($q) use ($adminId) {
                $q->where('r.assignee_id', $adminId)->whereOr('r.assignee_id', null);
            });
        }
        return $query;
    }

    private static function unconfiguredQuery(Request $request)
    {
        $query = Db::name('orders')->alias('o')
            ->whereIn('o.status', [1, 2, 5])
            ->whereRaw('NOT EXISTS (SELECT 1 FROM order_follow_instances i WHERE i.order_id = o.id)');
        if (!self::canAll($request)) {
            $query->where('o.promo_user_id', (int) $request->adminId);
        }
        return $query;
    }

    private static function countBucket($query, string $bucket, string $now, string $today): int
    {
        self::applyBucket($query, $bucket, $now, $today);
        return $query->count();
    }

    private static function applyBucket($query, string $bucket, string $now, string $today): void
    {
        switch ($bucket) {
            case 'current':
                $query->whereIn('r.status', [FollowEngine::RUN_PENDING, FollowEngine::RUN_PROCESSING])
                    ->whereNotNull('r.assignee_id')
                    ->where(function ($q) use ($now) {
                        $q->whereNull('r.due_at')->whereOr('r.due_at', '>=', $now);
                    });
                break;
            case 'deferred':
                $query->where('r.status', FollowEngine::RUN_DEFERRED)
                    ->where('r.next_at', '>', $now);
                break;
            case 'overdue':
                $query->where(function ($q) use ($now) {
                    $q->whereIn('r.status', [FollowEngine::RUN_PENDING, FollowEngine::RUN_PROCESSING])
                        ->where('r.due_at', '<', $now);
                    $q->whereOr(function ($q2) use ($now) {
                        $q2->where('r.status', FollowEngine::RUN_DEFERRED)->where('r.next_at', '<', $now);
                    });
                });
                break;
            case 'unassigned':
                $query->whereNull('r.assignee_id')
                    ->whereIn('r.status', [FollowEngine::RUN_PENDING, FollowEngine::RUN_PROCESSING, FollowEngine::RUN_DEFERRED]);
                break;
            case 'completed':
                // 同一订单今天完成多个节点时，只保留最新一条，避免任务队列出现重复订单
                $query->whereIn('r.status', [FollowEngine::RUN_DONE, FollowEngine::RUN_SKIPPED])
                    ->where('r.completed_at', '>=', $today)
                    ->whereRaw(
                        'r.id = (SELECT MAX(r2.id) FROM order_follow_runs r2'
                        . ' WHERE r2.order_id = r.order_id AND r2.node_type = \'manual\''
                        . ' AND r2.status IN (3, 4) AND r2.completed_at >= ?)',
                        [$today]
                    );
                break;
            case 'all':
            default:
                break;
        }
    }

    private static function bucketOf(array $row, string $now, string $today): string
    {
        $status = (int) ($row['status'] ?? 0);
        if ($status === FollowEngine::RUN_DEFERRED && (string) ($row['next_at'] ?? '') > $now) {
            return 'deferred';
        }
        $due = $status === FollowEngine::RUN_DEFERRED
            ? (string) ($row['next_at'] ?? '')
            : (string) ($row['due_at'] ?? '');
        if (in_array($status, [FollowEngine::RUN_PENDING, FollowEngine::RUN_PROCESSING, FollowEngine::RUN_DEFERRED], true)
            && $due !== '' && $due < $now
        ) {
            return 'overdue';
        }
        if (in_array($status, [FollowEngine::RUN_DONE, FollowEngine::RUN_SKIPPED], true)
            && (string) ($row['completed_at'] ?? '') >= $today
        ) {
            return 'completed';
        }
        if (empty($row['assignee_id'])) {
            return 'unassigned';
        }
        return 'current';
    }

    private static function adminName($id, array $names): string
    {
        $id = (int) $id;
        if ($id <= 0) {
            return '公共池';
        }
        $row = $names[$id] ?? null;
        if (is_array($row)) {
            $real = trim((string) ($row['name'] ?? ''));
            $user = trim((string) ($row['username'] ?? ''));
            return $real !== '' ? $real : ($user !== '' ? $user : '#' . $id);
        }
        return '#' . $id;
    }
}
