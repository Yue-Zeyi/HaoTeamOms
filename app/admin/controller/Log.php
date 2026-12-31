<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\ChannelLogDebug;
use app\service\Rbac;
use think\facade\Db;
use think\Request;

/**
 * 渠道日志（出站请求 / 入站回调全量记录）
 */
class Log extends BaseController
{
    /** GET /admin/log/list 支持按渠道/方向/路径/时间筛选 */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'log.channel')) {
            return $deny;
        }
        $query = Db::name('channel_logs');

        if ($request->get('channelId', '') !== '') {
            $query->where('channel_id', (int) $request->get('channelId'));
        }
        if ($request->get('direction', '') !== '') {
            $query->where('direction', (int) $request->get('direction'));
        }
        $apiPath = trim((string) $request->get('apiPath', ''));
        if ($apiPath !== '') {
            $query->whereLike('api_path', "%{$apiPath}%");
        }
        foreach (['dateStart' => '>=', 'dateEnd' => '<='] as $field => $op) {
            $val = (string) $request->get($field, '');
            if ($val !== '') {
                $query->where('created_at', $op, $field === 'dateEnd' ? $val . ' 23:59:59' : $val . ' 00:00:00');
            }
        }

        $page     = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('pageSize', 20)));

        $total = (clone $query)->count();
        $list = $query->order('id', 'desc')->page($page, $pageSize)->field(
            'id, channel_id, direction, api_path, cost_ms, source_ip, created_at,
             LEFT(CAST(request AS CHAR), 300) AS request_preview,
             LEFT(CAST(response AS CHAR), 300) AS response_preview'
        )->select();

        $channelNames = Db::name('channels')->column('name', 'id');
        $logIds = array_values(array_filter(array_map(static fn ($r) => (int) ($r['id'] ?? 0), $list->toArray())));
        $debugIds = $logIds
            ? Db::name('channel_log_debug')->whereIn('log_id', $logIds)
                ->where('expires_at', '>', date('Y-m-d H:i:s'))->column('log_id')
            : [];
        $debugSet = array_fill_keys(array_map('intval', $debugIds), true);
        $canSensitive = !empty($request->isSuper) || Rbac::can((int) $request->adminId, 'channel.log_sensitive');

        return json_ok([
            'list'  => $list->each(function (&$row) use ($channelNames, $debugSet) {
                $row['channelName'] = $channelNames[$row['channel_id']] ?? '-';
                $row['directionText'] = (int) $row['direction'] === 1 ? '出站请求' : '入站回调';
                $row['hasDebug'] = isset($debugSet[(int) $row['id']]);
                return $row;
            }),
            'total' => $total,
            'page'  => $page,
            'pageSize' => $pageSize,
            'can_view_sensitive' => $canSensitive,
        ]);
    }

    /** GET /admin/log/detail?id= 查看完整请求/响应 */
    public function detail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'log.channel')) {
            return $deny;
        }
        $row = Db::name('channel_logs')->where('id', (int) $request->get('id', 0))->find();
        if (!$row) {
            return json_fail(404, '日志不存在');
        }
        $row['channelName'] = (string) (Db::name('channels')->where('id', $row['channel_id'])->value('name') ?? '-');
        $row['directionText'] = (int) $row['direction'] === 1 ? '出站请求' : '入站回调';
        $row['hasDebug'] = (bool) Db::name('channel_log_debug')
            ->where('log_id', (int) $row['id'])
            ->where('expires_at', '>', date('Y-m-d H:i:s'))
            ->count();
        $row['can_view_sensitive'] = !empty($request->isSuper)
            || Rbac::can((int) $request->adminId, 'channel.log_sensitive');
        return json_ok($row);
    }

    /** GET /admin/log/debugStatus 调试模式状态 */
    public function debugStatus(Request $request)
    {
        if ($deny = Rbac::guard($request, 'log.channel')) {
            return $deny;
        }
        return json_ok(ChannelLogDebug::status($request));
    }

    /** POST /admin/log/debugStart 开启调试模式 */
    public function debugStart(Request $request)
    {
        if ($deny = Rbac::guard($request, 'channel.log_sensitive')) {
            return $deny;
        }
        try {
            $data = ChannelLogDebug::start(
                (int) $request->post('channel_id', 0),
                (int) $request->post('minutes', 30),
                (string) $request->post('reason', ''),
                $request
            );
            return json_ok($data, '调试模式已开启');
        } catch (\RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    /** POST /admin/log/debugStop 关闭调试模式 */
    public function debugStop(Request $request)
    {
        if ($deny = Rbac::guard($request, 'channel.log_sensitive')) {
            return $deny;
        }
        return json_ok(ChannelLogDebug::stop($request), '调试模式已关闭');
    }

    /** GET /admin/log/debugPayload?id= 查看调试原文（需 channel.log_sensitive + 审计） */
    public function debugPayload(Request $request)
    {
        if ($deny = Rbac::guard($request, 'channel.log_sensitive')) {
            return $deny;
        }
        $id = (int) $request->get('id', 0);
        $log = Db::name('channel_logs')->where('id', $id)->field('id, channel_id, api_path')->find();
        if (!$log) {
            return json_fail(404, '日志不存在');
        }
        $payload = ChannelLogDebug::payload($id);
        if ($payload === null) {
            return json_fail(404, '调试原文不存在或已过期');
        }
        $session = ChannelLogDebug::activeSession();
        AuditLog::write($request, 'log.channel_debug_view', '查看渠道日志原始报文', [
            'log_id'     => $id,
            'channel_id' => (int) ($log['channel_id'] ?? 0),
            'api_path'   => (string) ($log['api_path'] ?? ''),
            'reason'     => (string) ($session['reason'] ?? ''),
        ], [
            'category' => 'channel', 'target_type' => 'channel_log', 'target_id' => $id, 'level' => 2,
        ]);
        $payload['log_id'] = $id;
        return json_ok($payload);
    }

    // ==================================================================
    // 系统操作日志（audit_logs）
    // ==================================================================

    /** GET /admin/log/audit 系统操作日志列表 */
    public function audit(Request $request)
    {
        if ($deny = Rbac::guard($request, 'log.audit')) {
            return $deny;
        }
        $query = Db::name('audit_logs');

        // 分类
        $cat = trim((string) $request->get('category', ''));
        if ($cat !== '' && $cat !== 'all') {
            $query->where('category', $cat);
        }
        // 级别
        if ($request->get('level', '') !== '') {
            $query->where('level', (int) $request->get('level'));
        }
        // 操作人
        $adminName = trim((string) $request->get('adminName', ''));
        if ($adminName !== '') {
            $query->whereLike('admin_name', "%{$adminName}%");
        }
        // 动作标识
        $action = trim((string) $request->get('action', ''));
        if ($action !== '') {
            $query->whereLike('action', "%{$action}%");
        }
        // 标题关键词
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('title', "%{$keyword}%")->whereOr('order_no', 'like', "%{$keyword}%");
            });
        }
        // 订单号（精确到单的追踪）
        $orderNo = trim((string) $request->get('orderNo', ''));
        if ($orderNo !== '') {
            $query->where('order_no', $orderNo);
        }
        // 对象
        $targetType = trim((string) $request->get('targetType', ''));
        if ($targetType !== '') {
            $query->where('target_type', $targetType);
        }
        if ($request->get('targetId', '') !== '') {
            $query->where('target_id', (int) $request->get('targetId'));
        }
        // IP
        $ip = trim((string) $request->get('ip', ''));
        if ($ip !== '') {
            $query->whereLike('ip', "%{$ip}%");
        }
        // 时间
        foreach (['dateStart' => '>=', 'dateEnd' => '<='] as $field => $op) {
            $val = (string) $request->get($field, '');
            if ($val !== '') {
                $query->where('created_at', $op, $field === 'dateEnd' ? $val . ' 23:59:59' : $val . ' 00:00:00');
            }
        }

        $page     = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        $total = (clone $query)->count();
        $list = $query->order('id', 'desc')->page($page, $pageSize)->select()->each(function (&$row) {
            $row['categoryText'] = \app\service\AuditLog::CATEGORIES[$row['category']] ?? $row['category'];
            $row['levelText'] = \app\service\AuditLog::LEVELS[(int) $row['level']] ?? '';
            return $row;
        });

        // 各分类计数（用于顶部角标）
        $counts = Db::name('audit_logs')->group('category')->column('COUNT(*) AS n', 'category');

        return json_ok([
            'list'       => $list,
            'total'      => $total,
            'page'       => $page,
            'pageSize'   => $pageSize,
            'categories' => \app\service\AuditLog::CATEGORIES,
            'levels'     => \app\service\AuditLog::LEVELS,
            'counts'     => $counts,
        ]);
    }

    /** GET /admin/log/auditDetail?id= 单条明细 */
    public function auditDetail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'log.audit')) {
            return $deny;
        }
        $row = Db::name('audit_logs')->where('id', (int) $request->get('id', 0))->find();
        if (!$row) {
            return json_fail(404, '日志不存在');
        }
        $row['detail'] = is_string($row['detail']) ? (json_decode($row['detail'], true) ?: null) : $row['detail'];
        $row['categoryText'] = \app\service\AuditLog::CATEGORIES[$row['category']] ?? $row['category'];
        return json_ok($row);
    }

    // ==================================================================
    // ApiZes 接口调用日志（apizes_logs）
    // ==================================================================

    /** GET /admin/log/apizes ApiZes 调用日志 */
    public function apizes(Request $request)
    {
        if ($deny = Rbac::guard($request, 'log.apizes')) {
            return $deny;
        }
        $query = Db::name('apizes_logs');

        $api = trim((string) $request->get('api', ''));
        if ($api !== '' && $api !== 'all') {
            $query->where('api', $api);
        }
        $scene = trim((string) $request->get('scene', ''));
        if ($scene !== '') {
            $query->where('scene', $scene);
        }
        if ($request->get('ok', '') !== '') {
            $query->where('ok', (int) $request->get('ok'));
        }
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('error_msg', "%{$keyword}%")
                  ->whereOr('request', 'like', "%{$keyword}%");
            });
        }
        if ($request->get('orderId', '') !== '') {
            $query->where('order_id', (int) $request->get('orderId'));
        }
        foreach (['dateStart' => '>=', 'dateEnd' => '<='] as $f => $op) {
            $v = (string) $request->get($f, '');
            if ($v !== '') {
                $query->where('created_at', $op, $f === 'dateEnd' ? $v . ' 23:59:59' : $v . ' 00:00:00');
            }
        }

        $page     = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        $total = (clone $query)->count();
        $list = $query->order('id', 'desc')->page($page, $pageSize)->select();

        // 统计（全量，不受筛选影响）：交给数据库聚合，避免把整表读进内存
        $row = Db::name('apizes_logs')->fieldRaw(
            'COUNT(*) AS total,'
            . ' SUM(CASE WHEN ok = 1 THEN 1 ELSE 0 END) AS ok_count,'
            . ' SUM(CASE WHEN ok = 0 OR ok IS NULL THEN 1 ELSE 0 END) AS fail_count,'
            . ' SUM(COALESCE(points, 0)) AS points,'
            . ' AVG(COALESCE(cost_ms, 0)) AS avg_ms'
        )->select()->toArray()[0] ?? [];
        $stats = [
            'total'  => (int) ($row['total'] ?? 0),
            'ok'     => (int) ($row['ok_count'] ?? 0),
            'fail'   => (int) ($row['fail_count'] ?? 0),
            'points' => round((float) ($row['points'] ?? 0), 2),
            'avg_ms' => (int) round((float) ($row['avg_ms'] ?? 0)),
        ];

        return json_ok([
            'list'     => $list,
            'total'    => $total,
            'page'     => $page,
            'pageSize' => $pageSize,
            'stats'    => $stats,
            'apiOptions' => [
                'real_online' => '实时在网',
                'real_three'  => '三要素核验',
                'send_sms'    => '发送短信',
                'express'     => '物流轨迹',
                'balance'     => '余额查询',
            ],
            'sceneOptions' => [
                'verify'       => 'C 端验证',
                'order_query'  => '订单页查询',
                'setting_test' => '后台测试',
            ],
        ]);
    }

    /**
     * GET /admin/log/verify 验证记录（短信验证码 / 三要素核验）
     *
     * 这些数据原先只写不读：raw（上游原始响应）、cost（消耗积分）、
     * biz_id（上游流水号）、result/target（三要素核验结果）在后台没有任何入口。
     */
    public function verify(Request $request)
    {
        if ($deny = Rbac::guard($request, 'log.verify')) {
            return $deny;
        }
        $query = Db::name('verify_records');

        $type = (string) $request->get('type', '');
        if ($type !== '') {
            $query->where('type', (int) $type);
        }
        $mobile = trim((string) $request->get('mobile', ''));
        if ($mobile !== '') {
            $query->whereLike('mobile', "%{$mobile}%");
        }
        if ($request->get('result', '') !== '') {
            $query->where('result', (int) $request->get('result'));
        }
        foreach (['dateStart' => '>=', 'dateEnd' => '<='] as $field => $op) {
            $val = (string) $request->get($field, '');
            if ($val !== '') {
                $query->where('created_at', $op, $field === 'dateEnd' ? $val . ' 23:59:59' : $val . ' 00:00:00');
            }
        }

        $page     = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        $total    = (clone $query)->count();
        $list     = $query->order('id', 'desc')->page($page, $pageSize)
            ->field('id, type, mobile, target, result, ip, expire_at, used_at, created_at')
            ->select()
            ->each(function (&$row) {
                $row['typeText']   = (int) $row['type'] === 1 ? '短信验证码' : '三要素核验';
                $row['resultText'] = $row['result'] === null
                    ? '待验证'
                    : ((int) $row['result'] === 1 ? '通过' : '未通过');
                return $row;
            });

        return json_ok([
            'list'     => $list,
            'total'    => $total,
            'page'     => $page,
            'pageSize' => $pageSize,
        ]);
    }

    /** GET /admin/log/verifyDetail?id= 验证记录详情（含上游原始响应） */
    public function verifyDetail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'log.verify')) {
            return $deny;
        }
        $row = Db::name('verify_records')->where('id', (int) $request->get('id', 0))
            ->field('id, type, mobile, target, result, biz_id, ip, expire_at, used_at, created_at')
            ->find();
        if (!$row) {
            return json_fail(404, '验证记录不存在');
        }
        $row['typeText']   = (int) $row['type'] === 1 ? '短信验证码' : '三要素核验';
        $row['resultText'] = $row['result'] === null
            ? '待验证'
            : ((int) $row['result'] === 1 ? '通过' : '未通过');
        return json_ok($row);
    }
}
