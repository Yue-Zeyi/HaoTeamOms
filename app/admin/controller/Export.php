<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\DataScope;
use app\service\OrderService;
use app\service\Rbac;
use app\service\export\OrderExportService;
use app\service\export\StreamFileResponse;
use InvalidArgumentException;
use think\facade\Db;
use think\Request;

/**
 * 数据导出中心：统一创建异步导出任务、查看历史、下载与删除
 */
class Export extends BaseController
{
    private const STATUS_LABELS = [0 => '排队中', 1 => '处理中', 2 => '已完成', 3 => '失败'];

    /** GET /admin/export/meta 元数据与权限能力 */
    public function meta(Request $request)
    {
        if ($deny = Rbac::guard($request, 'export.view')) {
            return $deny;
        }
        return json_ok(OrderExportService::meta((int) $request->adminId));
    }

    /** POST /admin/export/create 创建导出任务 */
    public function create(Request $request)
    {
        if ($deny = Rbac::guard($request, 'export.create')) {
            return $deny;
        }
        $adminId = (int) $request->adminId;
        $allScope = DataScope::orderAll($request);
        try {
            $input = OrderExportService::normalizeInput($request->post(), $adminId, $allScope);
        } catch (InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        }

        $now = date('Y-m-d H:i:s');
        $filtersJson = json_encode($input['filters'], JSON_UNESCAPED_UNICODE);
        $columnsJson = json_encode($input['columns'], JSON_UNESCAPED_UNICODE);
        if ($filtersJson === false || $columnsJson === false) {
            return json_fail(422, '筛选条件格式不正确');
        }
        if (strlen($filtersJson) > 60000) {
            return json_fail(422, '筛选条件过大，请减少筛选字段');
        }

        $id = (int) Db::name('export_tasks')->insertGetId([
            'admin_id'      => $adminId,
            'object'        => 'order',
            'format'        => $input['format'],
            'time_field'    => $input['time_field'],
            'preset'        => $input['preset'],
            'range_start'   => $input['start_at'],
            'range_end'     => $input['end_at'],
            'filters_json'  => $filtersJson,
            'columns_json'  => $columnsJson,
            'summary_dim'   => $input['summary_dim'],
            'masked'        => $input['masked'],
            'scope_all'     => $allScope ? 1 : 0,
            'status'        => 0,
            'total_rows'    => 0,
            'file_size'     => 0,
            'summary_file_size' => 0,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        $task = Db::name('export_tasks')->where('id', $id)->find();
        AuditLog::write($request, 'export.create', '创建数据导出任务', [
            'task_id'       => $id,
            'format'        => $input['format'],
            'time_field'    => $input['time_field'],
            'preset'        => $input['preset'],
            'range_start'   => $input['start_at'],
            'range_end'     => $input['end_at'],
            'masked'        => $input['masked'],
            'summary_dim'   => $input['summary_dim'],
            'columns_count' => count($input['columns']),
            'filter_keys'   => array_keys($input['filters']),
        ], ['category' => 'order', 'target_type' => 'export_task', 'target_id' => $id]);

        // 响应返回后再真正执行；定时任务 export:run 每分钟兜底
        OrderExportService::dispatchAsync($id);

        return json_ok($this->formatTask($task ?: []), '导出任务已创建');
    }

    /** GET /admin/export/list 导出历史 */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'export.view')) {
            return $deny;
        }
        $adminId = (int) $request->adminId;
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));

        $query = Db::name('export_tasks')->where('admin_id', $adminId);
        $status = $request->get('status', '');
        if ($status !== '' && $status !== null && in_array((int) $status, [0, 1, 2, 3], true)) {
            $query->where('status', (int) $status);
        }
        $total = (int) (clone $query)->count();
        $rows = $query->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        $list = array_map(fn(array $row): array => $this->formatTask($row), $rows);
        return json_ok([
            'list'     => $list,
            'total'    => $total,
            'page'     => $page,
            'pageSize' => $pageSize,
            'stats'    => $this->taskStats($adminId),
        ]);
    }

    /** 当前账号的导出概览数据（不受记录列表筛选影响） */
    private function taskStats(int $adminId): array
    {
        $row = Db::name('export_tasks')
            ->where('admin_id', $adminId)
            ->field(
                'COUNT(*) AS tasks, '
                . 'SUM(CASE WHEN status = 2 THEN 1 ELSE 0 END) AS completed, '
                . 'SUM(CASE WHEN status IN (0,1) THEN 1 ELSE 0 END) AS running, '
                . 'SUM(CASE WHEN status = 3 THEN 1 ELSE 0 END) AS failed, '
                . 'SUM(CASE WHEN status = 2 THEN total_rows ELSE 0 END) AS exported_rows, '
                . 'SUM(CASE WHEN status = 2 THEN file_size + summary_file_size ELSE 0 END) AS exported_bytes'
            )
            ->find();
        $monthTasks = (int) Db::name('export_tasks')
            ->where('admin_id', $adminId)
            ->where('created_at', '>=', date('Y-m-01 00:00:00'))
            ->count();
        return [
            'tasks'       => (int) ($row['tasks'] ?? 0),
            'completed'   => (int) ($row['completed'] ?? 0),
            'running'     => (int) ($row['running'] ?? 0),
            'failed'      => (int) ($row['failed'] ?? 0),
            'rows'        => (int) ($row['exported_rows'] ?? 0),
            'bytes'       => (int) ($row['exported_bytes'] ?? 0),
            'month_tasks' => $monthTasks,
        ];
    }

    /** GET /admin/export/detail?id= 单个任务状态（轮询用） */
    public function detail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'export.view')) {
            return $deny;
        }
        $task = $this->findOwnTask((int) $request->get('id', 0), (int) $request->adminId);
        if (!$task) {
            return json_fail(404, '导出任务不存在');
        }
        return json_ok($this->formatTask($task));
    }

    /** GET /admin/export/download?id=&type=detail|summary 下载导出文件 */
    public function download(Request $request)
    {
        if ($deny = Rbac::guard($request, 'export.view')) {
            return $deny;
        }
        $task = $this->findOwnTask((int) $request->get('id', 0), (int) $request->adminId);
        if (!$task) {
            return json_fail(404, '导出任务不存在');
        }
        if ((int) $task['status'] !== 2) {
            return json_fail(422, '导出任务尚未完成');
        }
        $type = trim((string) $request->get('type', 'detail'));
        if ($type === 'summary') {
            $stored = (string) ($task['summary_file_path'] ?? '');
            $downloadName = (string) ($task['summary_file_name'] ?? '');
            if ($stored === '') {
                return json_fail(404, '该任务没有汇总文件');
            }
        } else {
            $stored = (string) ($task['file_path'] ?? '');
            $downloadName = (string) ($task['file_name'] ?? '');
        }
        $path = $this->safeTaskFile($stored);
        if ($path === null || !is_file($path)) {
            return json_fail(404, '导出文件已被清理，请重新导出');
        }

        AuditLog::write($request, 'export.download', '下载数据导出文件', [
            'task_id' => (int) $task['id'],
            'type'    => $type,
            'format'  => (string) ($task['format'] ?? 'csv'),
            'rows'    => (int) $task['total_rows'],
            'masked'  => (int) $task['masked'],
        ], ['category' => 'order', 'target_type' => 'export_task', 'target_id' => (int) $task['id']]);

        $format = strtolower((string) ($task['format'] ?? 'csv'));
        $mime = $format === 'xlsx'
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv; charset=UTF-8';
        return new StreamFileResponse($path, $downloadName, $mime);
    }

    /** POST /admin/export/delete {id} */
    public function delete(Request $request)
    {
        if ($deny = Rbac::guard($request, 'export.create')) {
            return $deny;
        }
        $task = $this->findOwnTask((int) $request->post('id', 0), (int) $request->adminId);
        if (!$task) {
            return json_fail(404, '导出任务不存在');
        }
        if ((int) $task['status'] === 1) {
            return json_fail(422, '导出任务正在处理中，暂不能删除');
        }
        foreach ([$task['file_path'] ?? '', $task['summary_file_path'] ?? ''] as $stored) {
            $path = $this->safeTaskFile((string) $stored);
            if ($path !== null && is_file($path)) {
                @unlink($path);
            }
        }
        Db::name('export_tasks')->where('id', (int) $task['id'])->where('admin_id', (int) $request->adminId)->delete();
        AuditLog::write($request, 'export.delete', '删除数据导出记录', [
            'task_id' => (int) $task['id'],
            'rows'    => (int) $task['total_rows'],
        ], ['category' => 'order', 'target_type' => 'export_task', 'target_id' => (int) $task['id']]);
        return json_ok(['id' => (int) $task['id']], '已删除');
    }

    /** POST /admin/export/retry {id} 重试失败任务 */
    public function retry(Request $request)
    {
        if ($deny = Rbac::guard($request, 'export.create')) {
            return $deny;
        }
        $task = $this->findOwnTask((int) $request->post('id', 0), (int) $request->adminId);
        if (!$task) {
            return json_fail(404, '导出任务不存在');
        }
        if ((int) $task['status'] !== 3) {
            return json_fail(422, '只有失败的任务可以重试');
        }
        $now = date('Y-m-d H:i:s');
        Db::name('export_tasks')->where('id', (int) $task['id'])->update([
            'status'            => 0,
            'total_rows'        => 0,
            'file_name'         => null,
            'file_path'         => null,
            'file_size'         => 0,
            'summary_file_name' => null,
            'summary_file_path' => null,
            'summary_file_size' => 0,
            'error_msg'         => null,
            'started_at'        => null,
            'finished_at'       => null,
            'updated_at'        => $now,
        ]);
        AuditLog::write($request, 'export.retry', '重试数据导出任务', [
            'task_id' => (int) $task['id'],
        ], ['category' => 'order', 'target_type' => 'export_task', 'target_id' => (int) $task['id']]);
        OrderExportService::dispatchAsync((int) $task['id']);
        $fresh = Db::name('export_tasks')->where('id', (int) $task['id'])->find();
        return json_ok($this->formatTask($fresh ?: []), '已重新排队');
    }

    private function findOwnTask(int $id, int $adminId): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $task = Db::name('export_tasks')->where('id', $id)->where('admin_id', $adminId)->find();
        return $task ?: null;
    }

    private function safeTaskFile(string $stored): ?string
    {
        $stored = trim($stored);
        if ($stored === '' || basename($stored) !== $stored || !preg_match('/^[A-Za-z0-9._-]+$/', $stored)) {
            return null;
        }
        return OrderExportService::exportDir() . DIRECTORY_SEPARATOR . $stored;
    }

    private function formatTask(array $r): array
    {
        if ($r === []) {
            return [];
        }
        $filters = json_decode((string) ($r['filters_json'] ?? '{}'), true);
        if (!is_array($filters)) {
            $filters = [];
        }
        $columns = json_decode((string) ($r['columns_json'] ?? '[]'), true);
        if (!is_array($columns)) {
            $columns = [];
        }
        $timeField = (string) ($r['time_field'] ?? 'created_at');
        $preset = (string) ($r['preset'] ?? 'custom');
        $summaryDim = (string) ($r['summary_dim'] ?? 'none');
        $status = (int) ($r['status'] ?? 0);
        $rangeStart = (string) ($r['range_start'] ?? '');
        $rangeEnd = (string) ($r['range_end'] ?? '');
        if ($rangeStart !== '' || $rangeEnd !== '') {
            $rangeText = ($rangeStart !== '' ? substr($rangeStart, 0, 10) : '不限')
                . ' ~ ' . ($rangeEnd !== '' ? substr($rangeEnd, 0, 10) : '不限');
        } else {
            $rangeText = '不限时间';
        }
        return [
            'id'                => (int) ($r['id'] ?? 0),
            'object'            => (string) ($r['object'] ?? 'order'),
            'object_label'      => '订单',
            'time_field'        => $timeField,
            'time_field_label'  => OrderExportService::TIME_FIELDS[$timeField] ?? $timeField,
            'preset'            => $preset,
            'preset_label'      => OrderExportService::PRESETS[$preset] ?? $preset,
            'range_start'       => $rangeStart !== '' ? $rangeStart : null,
            'range_end'         => $rangeEnd !== '' ? $rangeEnd : null,
            'range_text'        => $rangeText,
            'filters'           => $filters,
            'columns'           => $columns,
            'columns_count'     => count($columns),
            'summary_dim'       => $summaryDim,
            'summary_dim_label' => OrderExportService::SUMMARY_DIMS[$summaryDim] ?? $summaryDim,
            'masked'            => (int) ($r['masked'] ?? 1),
            'format'            => (string) (($r['format'] ?? '') !== '' ? $r['format'] : 'csv'),
            'status'            => $status,
            'status_text'       => self::STATUS_LABELS[$status] ?? '未知',
            'total_rows'        => (int) ($r['total_rows'] ?? 0),
            'file_name'         => (string) ($r['file_name'] ?? ''),
            'file_size'         => (int) ($r['file_size'] ?? 0),
            'has_summary'       => (string) ($r['summary_file_path'] ?? '') !== '',
            'summary_file_name' => (string) ($r['summary_file_name'] ?? ''),
            'summary_file_size' => (int) ($r['summary_file_size'] ?? 0),
            'error_msg'         => (string) ($r['error_msg'] ?? ''),
            'started_at'        => (string) ($r['started_at'] ?? ''),
            'finished_at'       => (string) ($r['finished_at'] ?? ''),
            'created_at'        => (string) ($r['created_at'] ?? ''),
            'updated_at'        => (string) ($r['updated_at'] ?? ''),
        ];
    }
}
