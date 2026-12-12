<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\DataScope;
use app\service\follow\FollowEngine;
use app\service\follow\FollowFlowService;
use app\service\follow\FollowQueryService;
use app\service\follow\FollowNodeService;
use app\service\Rbac;
use think\facade\Db;
use think\Request;

/**
 * 客服工作台与跟进流程配置
 */
class Follow extends BaseController
{
    /** GET /admin/follow/stats */
    public function stats(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.view')) {
            return $deny;
        }
        return json_ok(FollowQueryService::stats($request));
    }

    /** GET /admin/follow/tasks */
    public function tasks(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.view')) {
            return $deny;
        }
        return json_ok(FollowQueryService::tasks($request));
    }

    /** GET /admin/follow/detail?order_id= */
    public function detail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.view')) {
            return $deny;
        }
        try {
            $data = FollowQueryService::detail((int) $request->get('order_id', 0), $request);
            return json_ok($data);
        } catch (\Throwable $e) {
            return json_fail(403, $e->getMessage());
        }
    }

    /** GET /admin/follow/unconfigured */
    public function unconfigured(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.flow')) {
            return $deny;
        }
        return json_ok(FollowQueryService::unconfigured($request));
    }

    /** POST /admin/follow/start {order_id, flow_id?} */
    public function start(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.flow')) {
            return $deny;
        }
        $orderId = (int) $request->post('order_id', 0);
        $flowId = (int) $request->post('flow_id', 0);
        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }
        if (!DataScope::canAccessOrder($orderId, $request)) {
            return json_fail(403, '无权操作该订单');
        }
        if (!in_array((int) $order['status'], [1, 2, 5], true)) {
            return json_fail(422, '只有待处理/已提交/异常订单可以启动跟进');
        }
        $res = FollowEngine::startForOrder($orderId, $flowId ?: null, (int) $request->adminId, (string) $request->adminName);
        if (!$res['ok']) {
            return json_fail(422, $res['msg']);
        }
        AuditLog::write($request, 'follow.start', '启动订单跟进流程', [
            'flow_id' => $flowId,
            'instance_id' => $res['instance_id'] ?? 0,
        ], [
            'category' => 'order',
            'target_type' => 'order',
            'target_id' => $orderId,
            'order_no' => (string) $order['order_no'],
        ]);
        return json_ok(['msg' => $res['msg'], 'instance_id' => $res['instance_id'] ?? 0]);
    }

    /** POST /admin/follow/claim {run_id} */
    public function claim(Request $request)
    {
        $run = $this->runOrFail((int) $request->post('run_id', 0));
        if ($run instanceof \think\Response\Json) {
            return $run;
        }
        $res = FollowEngine::claim((int) $run['id'], (int) $request->adminId, (string) $request->adminName);
        $this->auditRun($request, $run, 'follow.claim', '认领跟进任务', $res);
        return $res['ok'] ? json_ok(null, $res['msg']) : json_fail(422, $res['msg']);
    }

    /** POST /admin/follow/complete {run_id, result} */
    public function complete(Request $request)
    {
        $run = $this->runOrFail((int) $request->post('run_id', 0));
        if ($run instanceof \think\Response\Json) {
            return $run;
        }
        $result = $request->post('result', []);
        if (is_string($result)) {
            $decoded = json_decode($result, true);
            $result = is_array($decoded) ? $decoded : [];
        }
        $res = FollowEngine::complete(
            (int) $run['id'],
            is_array($result) ? $result : [],
            (int) $request->adminId,
            (string) $request->adminName
        );
        $this->auditRun($request, $run, 'follow.complete', $res['ok'] ? '完成跟进节点' : '完成跟进节点失败', $res);
        return $res['ok'] ? json_ok(null, $res['msg']) : json_fail(422, $res['msg']);
    }

    /** POST /admin/follow/force {run_id, reason} */
    public function force(Request $request)
    {
        $run = $this->runOrFail((int) $request->post('run_id', 0));
        if ($run instanceof \think\Response\Json) {
            return $run;
        }
        $reason = trim((string) $request->post('reason', ''));
        if ($reason === '') {
            return json_fail(422, '请填写强行完成原因');
        }
        $res = FollowEngine::complete(
            (int) $run['id'],
            [],
            (int) $request->adminId,
            (string) $request->adminName,
            true,
            $reason
        );
        $this->auditRun($request, $run, 'follow.force', '强行完成跟进节点', $res + ['reason' => $reason]);
        return $res['ok'] ? json_ok(null, $res['msg']) : json_fail(422, $res['msg']);
    }

    /** POST /admin/follow/skip {run_id, reason} */
    public function skip(Request $request)
    {
        $run = $this->runOrFail((int) $request->post('run_id', 0));
        if ($run instanceof \think\Response\Json) {
            return $run;
        }
        $reason = trim((string) $request->post('reason', ''));
        $res = FollowEngine::skip((int) $run['id'], $reason, (int) $request->adminId, (string) $request->adminName);
        $this->auditRun($request, $run, 'follow.skip', '跳过跟进节点', $res + ['reason' => $reason]);
        return $res['ok'] ? json_ok(null, $res['msg']) : json_fail(422, $res['msg']);
    }

    /** POST /admin/follow/defer {run_id, next_at, reason?} */
    public function defer(Request $request)
    {
        $run = $this->runOrFail((int) $request->post('run_id', 0));
        if ($run instanceof \think\Response\Json) {
            return $run;
        }
        $res = FollowEngine::defer(
            (int) $run['id'],
            (string) $request->post('next_at', ''),
            (string) $request->post('reason', ''),
            (int) $request->adminId,
            (string) $request->adminName
        );
        $this->auditRun($request, $run, 'follow.defer', '延后跟进任务', $res);
        return $res['ok'] ? json_ok(null, $res['msg']) : json_fail(422, $res['msg']);
    }

    /** POST /admin/follow/reassign {run_id, admin_id} */
    public function reassign(Request $request)
    {
        $run = $this->runOrFail((int) $request->post('run_id', 0));
        if ($run instanceof \think\Response\Json) {
            return $run;
        }
        $res = FollowEngine::reassign(
            (int) $run['id'],
            (int) $request->post('admin_id', 0),
            (int) $request->adminId,
            (string) $request->adminName
        );
        $this->auditRun($request, $run, 'follow.reassign', '转交跟进任务', $res + ['admin_id' => (int) $request->post('admin_id', 0)]);
        return $res['ok'] ? json_ok(null, $res['msg']) : json_fail(422, $res['msg']);
    }


    /** GET /admin/follow/nodeList */
    public function nodeList(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.node')) {
            return $deny;
        }
        return json_ok(['list' => FollowNodeService::list($request->get())]);
    }

    /** GET /admin/follow/nodeDetail?id= */
    public function nodeDetail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.node')) {
            return $deny;
        }
        try {
            return json_ok(FollowNodeService::detail((int) $request->get('id', 0)));
        } catch (\Throwable $e) {
            return json_fail(404, $e->getMessage());
        }
    }

    /** GET /admin/follow/nodeOptions */
    public function nodeOptions(Request $request)
    {
        // 流程配置需要选节点；节点库管理员与流程配置管理员都可读取
        if (!Rbac::canAny((int) $request->adminId, ['follow.node', 'follow.flow'])) {
            return json_fail(403, '没有该操作权限，请联系管理员开通');
        }
        return json_ok(['list' => FollowNodeService::options()]);
    }

    /** POST /admin/follow/nodeSave */
    public function nodeSave(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.node')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        $force = (bool) $request->post('force_overwrite', false);
        try {
            $old = $id > 0 ? FollowNodeService::detail($id) : null;
            if ($force && $old !== null
                && (string) $old['node_type'] !== (string) $request->post('node_type', 'manual')
            ) {
                return json_fail(422, '节点类型变更不能强制覆盖，请新建节点后再替换流程');
            }
            $id = FollowNodeService::save($request->post(), (int) $request->adminId);
            $overwrite = null;
            if ($force && $id > 0) {
                $overwrite = FollowNodeService::overwriteVersions($id);
            }
            AuditLog::write(
                $request,
                'follow.node_save',
                $force ? '强制保存跟进节点并覆盖旧版本' : '保存跟进节点',
                ['node_id' => $id, 'force' => $force, 'overwrite' => $overwrite],
                ['category' => 'system', 'target_type' => 'follow_node', 'target_id' => $id]
            );
            return json_ok(['id' => $id, 'overwrite' => $overwrite], $force ? '节点已保存并覆盖旧版本' : '节点已保存');
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    /** POST /admin/follow/nodeDelete */
    public function nodeDelete(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.node')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        try {
            FollowNodeService::delete($id);
            AuditLog::write($request, 'follow.node_delete', '删除跟进节点', ['node_id' => $id], [
                'category' => 'system', 'target_type' => 'follow_node', 'target_id' => $id,
            ]);
            return json_ok(null, '已删除');
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // 流程配置
    // ------------------------------------------------------------------

    /** GET /admin/follow/flowList */
    public function flowList(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.flow')) {
            return $deny;
        }
        return json_ok(['list' => FollowFlowService::list($request->get())]);
    }

    /** GET /admin/follow/flowDetail?id= */
    public function flowDetail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.flow')) {
            return $deny;
        }
        try {
            return json_ok(FollowFlowService::detail((int) $request->get('id', 0)));
        } catch (\Throwable $e) {
            return json_fail(404, $e->getMessage());
        }
    }

    /** GET /admin/follow/flowOptions 产品绑定用 */
    public function flowOptions(Request $request)
    {
        if (!Rbac::canAny((int) $request->adminId, ['follow.flow', 'product.write', 'product.view'])) {
            return json_fail(403, '无权查看流程列表');
        }
        return json_ok(['list' => FollowFlowService::options()]);
    }

    /** GET /admin/follow/flowVersions?id= */
    public function flowVersions(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.flow')) {
            return $deny;
        }
        $id = (int) $request->get('id', 0);
        return json_ok([
            'list' => Db::name('follow_flow_versions')->where('flow_id', $id)
                ->field('id,version,note,published_by,published_at')->order('version', 'desc')->select()->toArray(),
        ]);
    }

    /** POST /admin/follow/flowSave */
    public function flowSave(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.flow')) {
            return $deny;
        }
        $data = $request->post();
        try {
            $id = FollowFlowService::save($data, (int) $request->adminId);
            return json_ok(['id' => $id], '已保存');
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    /** POST /admin/follow/flowValidate */
    public function flowValidate(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.flow')) {
            return $deny;
        }
        $definition = $request->post('definition', []);
        if (is_string($definition)) {
            $definition = json_decode($definition, true) ?: [];
        }
        $errors = FollowFlowService::validateDefinition(is_array($definition) ? $definition : []);
        return json_ok(['errors' => $errors, 'ok' => $errors === []]);
    }

    /** POST /admin/follow/flowPublish */
    public function flowPublish(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.flow')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        try {
            $res = FollowFlowService::publish($id, (int) $request->adminId, (string) $request->post('note', ''));
            AuditLog::write($request, 'follow.flow_publish', '发布跟进流程', [
                'flow_id' => $id, 'version' => $res['version'],
            ], [
                'category' => 'system', 'target_type' => 'follow_flow', 'target_id' => $id,
            ]);
            return json_ok($res, '已发布版本 v' . $res['version']);
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    /** POST /admin/follow/flowArchive */
    public function flowArchive(Request $request)
    {
        if ($deny = Rbac::guard($request, 'follow.flow')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        try {
            FollowFlowService::archive($id);
            AuditLog::write($request, 'follow.flow_archive', '归档跟进流程', ['flow_id' => $id], [
                'category' => 'system', 'target_type' => 'follow_flow', 'target_id' => $id,
            ]);
            return json_ok(null, '已归档');
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    // ------------------------------------------------------------------

    /** @return array|\think\Response\Json */
    private function runOrFail(int $runId)
    {
        if ($runId <= 0) {
            return json_fail(422, '缺少任务 ID');
        }
        $run = Db::name('order_follow_runs')->where('id', $runId)->find();
        if (!$run) {
            return json_fail(404, '任务不存在');
        }
        if (!DataScope::canAccessOrder((int) $run['order_id'], request())) {
            return json_fail(403, '无权操作该跟进任务');
        }
        return $run;
    }

    private function auditRun(Request $request, array $run, string $action, string $title, array $res): void
    {
        $order = Db::name('orders')->where('id', (int) $run['order_id'])->find();
        AuditLog::write($request, $action, $title, [
            'run_id' => (int) $run['id'],
            'node_key' => (string) $run['node_key'],
            'ok' => (bool) ($res['ok'] ?? false),
            'msg' => (string) ($res['msg'] ?? ''),
        ], [
            'category' => 'order',
            'target_type' => 'order',
            'target_id' => (int) $run['order_id'],
            'order_no' => (string) ($order['order_no'] ?? ''),
            'level' => !empty($res['ok']) ? 1 : 2,
        ]);
    }
}
