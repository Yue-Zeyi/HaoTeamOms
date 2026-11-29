<?php
declare(strict_types=1);

namespace app\service\follow;

use app\service\OrderService;
use think\facade\Db;
use think\facade\Log;

/**
 * 跟进流程运行时
 *
 * 一条实例同一时间只有一个当前节点；人工节点生成 run 待办。
 */
final class FollowEngine
{
    public const INSTANCE_RUNNING = 1;
    public const INSTANCE_DONE = 2;
    public const INSTANCE_CANCELLED = 3;

    public const RUN_PENDING = 0;
    public const RUN_PROCESSING = 1;
    public const RUN_DEFERRED = 2;
    public const RUN_DONE = 3;
    public const RUN_SKIPPED = 4;
    public const RUN_CANCELLED = 5;
    public const RUN_ERROR = 6;

    public const RUN_LABELS = [
        self::RUN_PENDING    => '待处理',
        self::RUN_PROCESSING => '处理中',
        self::RUN_DEFERRED   => '延后处理',
        self::RUN_DONE       => '已完成',
        self::RUN_SKIPPED    => '已跳过',
        self::RUN_CANCELLED  => '已取消',
        self::RUN_ERROR      => '执行失败',
    ];

    /**
     * 订单启动流程
     * @return array{ok:bool,msg:string,instance_id?:int}
     */
    public static function startForOrder(int $orderId, ?int $flowId = null, ?int $operatorId = null, string $operator = 'system'): array
    {
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            return ['ok' => false, 'msg' => '订单不存在'];
        }
        if ($flowId === null || $flowId <= 0) {
            $flowId = (int) Db::name('products')->where('id', (int) $order['product_id'])->value('follow_flow_id');
        }
        if ($flowId <= 0) {
            return ['ok' => false, 'msg' => '产品未绑定跟进流程'];
        }
        $flow = Db::name('follow_flows')->where('id', $flowId)->find();
        if (!$flow) {
            return ['ok' => false, 'msg' => '跟进流程不存在'];
        }
        if ((int) $flow['status'] !== FollowFlowService::STATUS_PUBLISHED || (int) $flow['current_version'] <= 0) {
            return ['ok' => false, 'msg' => '跟进流程尚未发布'];
        }
        $definition = FollowFlowService::versionDefinition($flowId, (int) $flow['current_version']);
        $existing = Db::name('order_follow_instances')->where('order_id', $orderId)->where('flow_id', $flowId)->find();
        if ($existing) {
            return ['ok' => true, 'msg' => '流程已启动', 'instance_id' => (int) $existing['id']];
        }

        $startKey = self::startKey($definition);
        if ($startKey === '') {
            return ['ok' => false, 'msg' => '流程缺少开始节点'];
        }
        $now = date('Y-m-d H:i:s');
        $instanceId = (int) Db::name('order_follow_instances')->insertGetId([
            'order_id'         => $orderId,
            'flow_id'          => $flowId,
            'flow_type'        => (string) ($flow['flow_type'] ?? 'main'),
            'flow_version'     => (int) $flow['current_version'],
            'current_node_key' => $startKey,
            'current_run_id'   => null,
            'status'           => self::INSTANCE_RUNNING,
            'started_at'       => $now,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);
        FollowLog::write($instanceId, $orderId, null, $startKey, 'start', $operatorId, $operator, [
            'flow_id' => $flowId,
            'flow_version' => (int) $flow['current_version'],
        ]);

        try {
            self::enterNode($instanceId, $startKey, $definition);
        } catch (\Throwable $e) {
            Log::error('[follow] start failed order#' . $orderId . ': ' . $e->getMessage());
            return ['ok' => false, 'msg' => '流程启动失败：' . $e->getMessage(), 'instance_id' => $instanceId];
        }
        return ['ok' => true, 'msg' => '流程已启动', 'instance_id' => $instanceId];
    }

    /** 进入节点；自动节点/条件节点会继续向下推进 */
    public static function enterNode(int $instanceId, string $nodeKey, ?array $definition = null, int $depth = 0): void
    {
        if ($depth > 50) {
            throw new \RuntimeException('流程流转超过 50 步，可能存在死循环');
        }
        $instance = Db::name('order_follow_instances')->where('id', $instanceId)->find();
        if (!$instance || (int) $instance['status'] !== self::INSTANCE_RUNNING) {
            return;
        }
        $definition ??= FollowFlowService::versionDefinition((int) $instance['flow_id'], (int) $instance['flow_version']);
        $node = self::nodeOf($definition, $nodeKey);
        if ($node === null) {
            throw new \RuntimeException('节点不存在：' . $nodeKey);
        }
        $order = Db::name('orders')->where('id', (int) $instance['order_id'])->find();
        if (!$order) {
            self::cancelInstance($instanceId, '订单不存在', 'system');
            return;
        }

        $visitNo = (int) Db::name('order_follow_runs')
            ->where('instance_id', $instanceId)->where('node_key', $nodeKey)->max('visit_no') + 1;
        $nodeType = (string) ($node['type'] ?? 'manual');
        $now = date('Y-m-d H:i:s');
        $title = mb_substr((string) ($node['title'] ?? $nodeKey), 0, 100);
        $assigneeId = self::resolveAssignee($node, $order);
        $dueAt = self::dueAt($node, $now);
        $base = [
            'instance_id' => $instanceId,
            'order_id'    => (int) $order['id'],
            'node_key'    => $nodeKey,
            'node_title'  => $title,
            'node_type'   => $nodeType,
            'visit_no'    => $visitNo,
            'assignee_id' => $assigneeId,
            'due_at'      => $dueAt,
            'created_at'  => $now,
            'updated_at'  => $now,
        ];

        if ($nodeType === 'end') {
            $runId = (int) Db::name('order_follow_runs')->insertGetId($base + [
                'status' => self::RUN_DONE,
                'started_at' => $now,
                'completed_at' => $now,
            ]);
            Db::name('order_follow_instances')->where('id', $instanceId)->update([
                'current_node_key' => $nodeKey,
                'current_run_id'   => $runId,
                'status'           => self::INSTANCE_DONE,
                'ended_at'         => $now,
                'updated_at'       => $now,
            ]);
            FollowLog::write($instanceId, (int) $order['id'], $runId, $nodeKey, 'end', null, 'system', [
                'outcome' => (string) ($node['outcome'] ?? 'done'),
            ]);
            return;
        }

        if ($nodeType === 'manual') {
            $runId = (int) Db::name('order_follow_runs')->insertGetId($base + [
                'status' => self::RUN_PENDING,
                'started_at' => $now,
            ]);
            Db::name('order_follow_instances')->where('id', $instanceId)->update([
                'current_node_key' => $nodeKey,
                'current_run_id'   => $runId,
                'assignee_id'      => $assigneeId,
                'next_due_at'      => $dueAt,
                'updated_at'       => $now,
            ]);
            FollowLog::write($instanceId, (int) $order['id'], $runId, $nodeKey, 'enter', null, 'system');
            try {
                FollowNotify::assigned($order, $runId, $node);
            } catch (\Throwable $e) {
                Log::error('[follow] notify assigned failed: ' . $e->getMessage());
            }
            return;
        }

        if ($nodeType === 'wait') {
            $runId = (int) Db::name('order_follow_runs')->insertGetId($base + [
                'status' => self::RUN_PROCESSING,
                'started_at' => $now,
            ]);
            Db::name('order_follow_instances')->where('id', $instanceId)->update([
                'current_node_key' => $nodeKey,
                'current_run_id'   => $runId,
                'assignee_id'      => $assigneeId,
                'next_due_at'      => $dueAt,
                'updated_at'       => $now,
            ]);
            FollowLog::write($instanceId, (int) $order['id'], $runId, $nodeKey, 'wait', null, 'system');
            if (self::waitSatisfied($node, $order, [])) {
                self::finishRunAndAdvance($instanceId, $runId, $nodeKey, $definition, [], null, 'system', false);
            }
            return;
        }

        if ($nodeType === 'auto') {
            $runId = (int) Db::name('order_follow_runs')->insertGetId($base + [
                'status' => self::RUN_PROCESSING,
                'started_at' => $now,
            ]);
            Db::name('order_follow_instances')->where('id', $instanceId)->update([
                'current_node_key' => $nodeKey,
                'current_run_id'   => $runId,
                'updated_at'       => $now,
            ]);
            $error = self::runAutoActions($node, $order);
            if ($error !== '') {
                Db::name('order_follow_runs')->where('id', $runId)->update([
                    'status' => self::RUN_ERROR,
                    'error_msg' => mb_substr($error, 0, 500),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                FollowLog::write($instanceId, (int) $order['id'], $runId, $nodeKey, 'error', null, 'system', ['error' => $error]);
                return;
            }
            Db::name('order_follow_runs')->where('id', $runId)->update([
                'status' => self::RUN_DONE,
                'completed_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            self::advance($instanceId, $nodeKey, $definition, $runId, [], null, 'system', $depth + 1);
            return;
        }

        // start / condition：只记录，不产生待办
        $runId = (int) Db::name('order_follow_runs')->insertGetId($base + [
            'status' => self::RUN_DONE,
            'started_at' => $now,
            'completed_at' => $now,
        ]);
        Db::name('order_follow_instances')->where('id', $instanceId)->update([
            'current_node_key' => $nodeKey,
            'current_run_id'   => $runId,
            'updated_at'       => $now,
        ]);
        self::advance($instanceId, $nodeKey, $definition, $runId, [], null, 'system', $depth + 1);
    }

    public static function claim(int $runId, int $adminId, string $adminName): array
    {
        $run = Db::name('order_follow_runs')->where('id', $runId)->find();
        if (!$run) {
            return ['ok' => false, 'msg' => '任务不存在'];
        }
        if ((string) $run['node_type'] !== 'manual') {
            return ['ok' => false, 'msg' => '只有人工节点可以认领'];
        }
        if (!in_array((int) $run['status'], [self::RUN_PENDING, self::RUN_PROCESSING], true)) {
            return ['ok' => false, 'msg' => '当前任务状态不可认领'];
        }
        if ((int) $run['assignee_id'] > 0 && (int) $run['assignee_id'] !== $adminId) {
            return ['ok' => false, 'msg' => '任务已被其他人认领'];
        }
        $now = date('Y-m-d H:i:s');
        Db::name('order_follow_runs')->where('id', $runId)->update([
            'assignee_id'     => $adminId,
            'status'          => self::RUN_PROCESSING,
            'acknowledged_at' => $run['acknowledged_at'] ?: $now,
            'acknowledged_by' => $run['acknowledged_by'] ?: $adminId,
            'updated_at'      => $now,
        ]);
        Db::name('order_follow_instances')->where('id', (int) $run['instance_id'])->update([
            'assignee_id' => $adminId,
            'updated_at'  => $now,
        ]);
        FollowLog::write((int) $run['instance_id'], (int) $run['order_id'], $runId, (string) $run['node_key'], 'claim', $adminId, $adminName);
        return ['ok' => true, 'msg' => '已认领'];
    }

    public static function complete(int $runId, array $result, int $adminId, string $adminName, bool $force = false, string $reason = ''): array
    {
        $run = Db::name('order_follow_runs')->where('id', $runId)->find();
        if (!$run) {
            return ['ok' => false, 'msg' => '任务不存在'];
        }
        if ((string) $run['node_type'] !== 'manual') {
            return ['ok' => false, 'msg' => '只有人工节点可以完成'];
        }
        if (!in_array((int) $run['status'], [self::RUN_PENDING, self::RUN_PROCESSING], true)) {
            return ['ok' => false, 'msg' => '当前任务状态不可完成'];
        }
        $instance = Db::name('order_follow_instances')->where('id', (int) $run['instance_id'])->find();
        if (!$instance) {
            return ['ok' => false, 'msg' => '流程实例不存在'];
        }
        $definition = FollowFlowService::versionDefinition((int) $instance['flow_id'], (int) $instance['flow_version']);
        $node = self::nodeOf($definition, (string) $run['node_key']);
        if ($node === null) {
            return ['ok' => false, 'msg' => '节点定义不存在'];
        }
        if (!$force) {
            $missing = self::missingRequired($node, $result);
            if ($missing !== []) {
                return ['ok' => false, 'msg' => '请先完成：' . implode('、', $missing)];
            }
        }
        $now = date('Y-m-d H:i:s');
        Db::name('order_follow_runs')->where('id', $runId)->update([
            'status'        => self::RUN_DONE,
            'result'        => $result === [] ? null : json_encode($result, JSON_UNESCAPED_UNICODE),
            'completed_at'  => $now,
            'completed_by'  => $adminId,
            'assignee_id'   => $run['assignee_id'] ?: $adminId,
            'force_reason'  => $force ? mb_substr($reason, 0, 255) : $run['force_reason'],
            'updated_at'    => $now,
        ]);
        FollowLog::write((int) $run['instance_id'], (int) $run['order_id'], $runId, (string) $run['node_key'], $force ? 'force' : 'complete', $adminId, $adminName, [
            'result' => $result,
            'reason' => $force ? $reason : '',
        ]);
        self::advance((int) $run['instance_id'], (string) $run['node_key'], $definition, $runId, $result, $adminId, $adminName);
        return ['ok' => true, 'msg' => $force ? '已强行完成' : '节点已完成'];
    }

    public static function skip(int $runId, string $reason, int $adminId, string $adminName): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            return ['ok' => false, 'msg' => '请填写跳过原因'];
        }
        $run = Db::name('order_follow_runs')->where('id', $runId)->find();
        if (!$run) {
            return ['ok' => false, 'msg' => '任务不存在'];
        }
        if (!in_array((int) $run['status'], [self::RUN_PENDING, self::RUN_PROCESSING], true)) {
            return ['ok' => false, 'msg' => '当前任务状态不可跳过'];
        }
        $instance = Db::name('order_follow_instances')->where('id', (int) $run['instance_id'])->find();
        if (!$instance) {
            return ['ok' => false, 'msg' => '流程实例不存在'];
        }
        $definition = FollowFlowService::versionDefinition((int) $instance['flow_id'], (int) $instance['flow_version']);
        $now = date('Y-m-d H:i:s');
        Db::name('order_follow_runs')->where('id', $runId)->update([
            'status'       => self::RUN_SKIPPED,
            'skip_reason'  => mb_substr($reason, 0, 255),
            'completed_at' => $now,
            'completed_by' => $adminId,
            'updated_at'   => $now,
        ]);
        FollowLog::write((int) $run['instance_id'], (int) $run['order_id'], $runId, (string) $run['node_key'], 'skip', $adminId, $adminName, ['reason' => $reason]);
        self::advance((int) $run['instance_id'], (string) $run['node_key'], $definition, $runId, [], $adminId, $adminName);
        return ['ok' => true, 'msg' => '已跳过'];
    }

    public static function defer(int $runId, string $nextAt, string $reason, int $adminId, string $adminName): array
    {
        $ts = strtotime($nextAt);
        if (!$ts || $ts <= time()) {
            return ['ok' => false, 'msg' => '回访时间必须晚于当前时间'];
        }
        $run = Db::name('order_follow_runs')->where('id', $runId)->find();
        if (!$run) {
            return ['ok' => false, 'msg' => '任务不存在'];
        }
        if (!in_array((int) $run['status'], [self::RUN_PENDING, self::RUN_PROCESSING], true)) {
            return ['ok' => false, 'msg' => '当前任务状态不可延后'];
        }
        $at = date('Y-m-d H:i:s', $ts);
        Db::name('order_follow_runs')->where('id', $runId)->update([
            'status'     => self::RUN_DEFERRED,
            'next_at'    => $at,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        Db::name('order_follow_instances')->where('id', (int) $run['instance_id'])->update([
            'next_due_at' => $at,
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        FollowLog::write((int) $run['instance_id'], (int) $run['order_id'], $runId, (string) $run['node_key'], 'defer', $adminId, $adminName, [
            'next_at' => $at,
            'reason'  => $reason,
        ]);
        return ['ok' => true, 'msg' => '已延后回访'];
    }

    public static function reassign(int $runId, int $adminId, int $operatorId, string $operatorName): array
    {
        $run = Db::name('order_follow_runs')->where('id', $runId)->find();
        if (!$run) {
            return ['ok' => false, 'msg' => '任务不存在'];
        }
        if ($adminId > 0 && !Db::name('admins')->where('id', $adminId)->where('status', 1)->count()) {
            return ['ok' => false, 'msg' => '目标员工不存在或已禁用'];
        }
        Db::name('order_follow_runs')->where('id', $runId)->update([
            'assignee_id' => $adminId > 0 ? $adminId : null,
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        Db::name('order_follow_instances')->where('id', (int) $run['instance_id'])->update([
            'assignee_id' => $adminId > 0 ? $adminId : null,
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
        FollowLog::write((int) $run['instance_id'], (int) $run['order_id'], $runId, (string) $run['node_key'], 'reassign', $operatorId, $operatorName, [
            'assignee_id' => $adminId,
        ]);
        return ['ok' => true, 'msg' => $adminId > 0 ? '已转交' : '已移入公共池'];
    }

    /** 每分钟补偿：延后恢复、等待条件、订单终态 */
    public static function tick(): array
    {
        $now = date('Y-m-d H:i:s');
        $resumed = 0;
        $advanced = 0;
        $cancelled = 0;
        $overdue = 0;

        $deferred = Db::name('order_follow_runs')
            ->where('status', self::RUN_DEFERRED)
            ->where('next_at', '<=', $now)
            ->limit(200)->select()->toArray();
        foreach ($deferred as $run) {
            $instance = Db::name('order_follow_instances')->where('id', (int) $run['instance_id'])->find();
            if (!$instance) {
                continue;
            }
            $definition = FollowFlowService::versionDefinition((int) $instance['flow_id'], (int) $instance['flow_version']);
            $node = self::nodeOf($definition, (string) $run['node_key']);
            $due = self::dueAt($node ?? [], $now);
            Db::name('order_follow_runs')->where('id', (int) $run['id'])->update([
                'status' => self::RUN_PENDING,
                'next_at' => null,
                'due_at' => $due,
                'updated_at' => $now,
            ]);
            Db::name('order_follow_instances')->where('id', (int) $instance['id'])->update([
                'next_due_at' => $due,
                'updated_at' => $now,
            ]);
            FollowLog::write((int) $instance['id'], (int) $run['order_id'], (int) $run['id'], (string) $run['node_key'], 'resume', null, 'system');
            $resumed++;
        }

        $waitRuns = Db::name('order_follow_runs')->alias('r')
            ->join('order_follow_instances i', 'i.id = r.instance_id')
            ->where('i.status', self::INSTANCE_RUNNING)
            ->where('r.node_type', 'wait')
            ->where('r.status', self::RUN_PROCESSING)
            ->field('r.*, i.flow_id, i.flow_version')
            ->limit(200)->select()->toArray();
        foreach ($waitRuns as $run) {
            $order = Db::name('orders')->where('id', (int) $run['order_id'])->find();
            if (!$order) {
                continue;
            }
            try {
                $definition = FollowFlowService::versionDefinition((int) $run['flow_id'], (int) $run['flow_version']);
            } catch (\Throwable) {
                continue;
            }
            $node = self::nodeOf($definition, (string) $run['node_key']);
            if ($node && self::waitSatisfied($node, $order, [])) {
                self::finishRunAndAdvance((int) $run['instance_id'], (int) $run['id'], (string) $run['node_key'], $definition, [], null, 'system', false);
                $advanced++;
            }
        }

        $instances = Db::name('order_follow_instances')->alias('i')
            ->join('orders o', 'o.id = i.order_id')
            ->where('i.status', self::INSTANCE_RUNNING)
            ->where(function ($q) {
                $q->where('o.status', 4)->whereOr('o.pay_status', 2);
            })
            ->field('i.id,i.order_id')
            ->limit(200)->select()->toArray();
        foreach ($instances as $ins) {
            self::cancelInstance((int) $ins['id'], '订单已终止或已退款', 'system');
            $cancelled++;
        }

        $overdueRuns = Db::name('order_follow_runs')
            ->where('node_type', 'manual')
            ->where(function ($q) use ($now) {
                $q->whereIn('status', [self::RUN_PENDING, self::RUN_PROCESSING])
                    ->where('due_at', '<', $now);
                $q->whereOr(function ($q2) use ($now) {
                    $q2->where('status', self::RUN_DEFERRED)->where('next_at', '<', $now);
                });
            })
            ->field('id,order_id,node_title,due_at,assignee_id')
            ->limit(200)->select()->toArray();
        foreach ($overdueRuns as $run) {
            $order = Db::name('orders')->where('id', (int) $run['order_id'])->find();
            if (!$order) {
                continue;
            }
            FollowNotify::overdue($order, $run);
            $overdue++;
        }

        return ['resumed' => $resumed, 'advanced' => $advanced, 'cancelled' => $cancelled, 'overdue_notified' => $overdue];
    }

    public static function cancelInstance(int $instanceId, string $reason, string $operator): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('order_follow_instances')->where('id', $instanceId)->update([
            'status' => self::INSTANCE_CANCELLED,
            'current_run_id' => null,
            'ended_at' => $now,
            'updated_at' => $now,
        ]);
        Db::name('order_follow_runs')
            ->where('instance_id', $instanceId)
            ->whereIn('status', [self::RUN_PENDING, self::RUN_PROCESSING, self::RUN_DEFERRED])
            ->update([
                'status' => self::RUN_CANCELLED,
                'updated_at' => $now,
            ]);
        FollowLog::write($instanceId, (int) Db::name('order_follow_instances')->where('id', $instanceId)->value('order_id'), null, '', 'cancel', null, $operator, ['reason' => $reason]);
    }

    // ------------------------------------------------------------------
    // 内部
    // ------------------------------------------------------------------

    private static function advance(
        int $instanceId,
        string $nodeKey,
        array $definition,
        int $runId,
        array $result,
        ?int $operatorId,
        string $operator,
        int $depth = 0
    ): void {
        $instance = Db::name('order_follow_instances')->where('id', $instanceId)->find();
        if (!$instance || (int) $instance['status'] !== self::INSTANCE_RUNNING) {
            return;
        }
        $order = Db::name('orders')->where('id', (int) $instance['order_id'])->find();
        if (!$order) {
            self::cancelInstance($instanceId, '订单不存在', 'system');
            return;
        }
        $next = self::nextNode($definition, $nodeKey, $order, $result);
        if ($next === '') {
            Db::name('order_follow_instances')->where('id', $instanceId)->update([
                'status' => self::INSTANCE_DONE,
                'ended_at' => date('Y-m-d H:i:s'),
                'current_run_id' => null,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            FollowLog::write($instanceId, (int) $order['id'], $runId, $nodeKey, 'finish', $operatorId, $operator);
            return;
        }
        Db::name('order_follow_instances')->where('id', $instanceId)->update([
            'current_run_id' => null,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        self::enterNode($instanceId, $next, $definition, $depth + 1);
    }

    private static function finishRunAndAdvance(
        int $instanceId,
        int $runId,
        string $nodeKey,
        array $definition,
        array $result,
        ?int $operatorId,
        string $operator,
        bool $alreadyDone = false
    ): void {
        if (!$alreadyDone) {
            Db::name('order_follow_runs')->where('id', $runId)->update([
                'status' => self::RUN_DONE,
                'result' => $result === [] ? null : json_encode($result, JSON_UNESCAPED_UNICODE),
                'completed_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }
        self::advance($instanceId, $nodeKey, $definition, $runId, $result, $operatorId, $operator);
    }

    private static function nextNode(array $definition, string $nodeKey, array $order, array $result): string
    {
        $edges = [];
        foreach ((array) ($definition['edges'] ?? []) as $edge) {
            if (is_array($edge) && (string) ($edge['from'] ?? '') === $nodeKey) {
                $edges[] = $edge;
            }
        }
        usort($edges, static fn ($a, $b) => ((int) ($a['priority'] ?? 100)) <=> ((int) ($b['priority'] ?? 100)));
        $ctx = self::context($order, $result);
        foreach ($edges as $edge) {
            $condition = $edge['condition'] ?? null;
            if (FollowCondition::evaluate(is_array($condition) ? $condition : null, $ctx)) {
                return (string) ($edge['to'] ?? '');
            }
        }
        return '';
    }

    private static function waitSatisfied(array $node, array $order, array $result): bool
    {
        $wait = $node['wait'] ?? null;
        if (!is_array($wait) || $wait === []) {
            return false;
        }
        return FollowCondition::evaluate($wait, self::context($order, $result));
    }

    private static function context(array $order, array $result): array
    {
        $product = Db::name('products')->where('id', (int) ($order['product_id'] ?? 0))->find() ?: [];
        $logistics = [];
        $refund = [];
        $no = trim((string) ($order['express_no'] ?? ''));
        if ($no !== '') {
            $row = \app\service\logistics\ExpressSubscribeService::findByExpressNo($no);
            if ($row) {
                $row = \app\service\logistics\ExpressSubscribeService::decorate($row);
                $logistics = [
                    'status' => (string) ($row['logistics_status'] ?? ''),
                    'sub_status' => (string) ($row['sub_status'] ?? ''),
                    'status_text' => (string) ($row['statusText'] ?? ''),
                ];
            }
        }
        $req = \app\service\refund\RefundRequestService::latestByOrder((int) ($order['id'] ?? 0));
        if ($req) {
            $refund = [
                'status' => (string) $req['status'],
                'amount' => (float) $req['amount'],
            ];
        }
        return [
            'order' => $order,
            'product' => $product,
            'run' => ['result' => $result],
            'logistics' => $logistics,
            'refund' => $refund,
            'now' => date('Y-m-d H:i:s'),
        ];
    }

    private static function resolveAssignee(array $node, array $order): ?int
    {
        $rule = $node['assignee'] ?? ['type' => 'order_owner'];
        $type = is_array($rule) ? (string) ($rule['type'] ?? 'order_owner') : 'order_owner';
        if ($type === 'specific_admin') {
            $id = (int) ($rule['admin_id'] ?? 0);
            return $id > 0 ? $id : null;
        }
        if ($type === 'pool') {
            return null;
        }
        return (int) ($order['promo_user_id'] ?? 0) ?: null;
    }

    private static function dueAt(array $node, string $now): ?string
    {
        $minutes = (int) ($node['sla_minutes'] ?? 0);
        if ($minutes <= 0) {
            return null;
        }
        return date('Y-m-d H:i:s', strtotime($now) + $minutes * 60);
    }

    private static function runAutoActions(array $node, array $order): string
    {
        $actions = $node['actions'] ?? [];
        if (!is_array($actions)) {
            return '';
        }
        foreach ($actions as $action) {
            $type = is_array($action) ? (string) ($action['type'] ?? '') : '';
            if ($type === 'order_update') {
                $field = (string) ($action['field'] ?? '');
                $allowed = ['admin_note', 'reject_reason', 'source'];
                if (!in_array($field, $allowed, true)) {
                    return '自动修改字段不允许：' . $field;
                }
                $value = $action['value'] ?? null;
                Db::name('orders')->where('id', (int) $order['id'])->update([
                    $field => $value,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }
        }
        return '';
    }

    /** 缺失的必填字段 */
    private static function missingRequired(array $node, array $result): array
    {
        $fields = [];
        foreach ((array) ($node['fields'] ?? []) as $field) {
            if (is_array($field)) {
                $fields[] = $field;
            }
        }
        foreach ((array) ($node['actions'] ?? []) as $action) {
            if (is_array($action) && ($action['type'] ?? '') === 'form') {
                foreach ((array) ($action['fields'] ?? []) as $field) {
                    if (is_array($field)) {
                        $fields[] = $field;
                    }
                }
            }
        }
        $missing = [];
        foreach ($fields as $field) {
            if (empty($field['required'])) {
                continue;
            }
            $key = (string) ($field['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $value = $result[$key] ?? null;
            if ($value === null || $value === '' || $value === []) {
                $missing[] = (string) ($field['label'] ?? $key);
            }
        }
        return array_values(array_unique($missing));
    }

    /** 供查询层读取节点定义 */
    public static function nodeOfPublic(array $definition, string $key): ?array
    {
        return self::nodeOf($definition, $key);
    }

    private static function nodeOf(array $definition, string $key): ?array
    {
        foreach ((array) ($definition['nodes'] ?? []) as $node) {
            if (is_array($node) && (string) ($node['key'] ?? '') === $key) {
                return $node;
            }
        }
        return null;
    }

    private static function startKey(array $definition): string
    {
        foreach ((array) ($definition['nodes'] ?? []) as $node) {
            if (is_array($node) && (string) ($node['type'] ?? '') === 'start') {
                return (string) ($node['key'] ?? '');
            }
        }
        return '';
    }
}
