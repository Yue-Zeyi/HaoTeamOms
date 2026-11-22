<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\Rbac;
use app\service\Crypto;
use app\service\OrderService;
use app\service\RiskService;
use think\facade\Db;
use think\Request;

/**
 * 黑名单管理（手机号 / 身份证 / IP）
 * 规则：手机号与 IP 存明文；身份证只存 HMAC 哈希 + 打码展示，明文入库前即丢弃
 */
class Blacklist extends BaseController
{
    private const TYPE_LABELS = [1 => '手机号', 2 => '身份证', 3 => 'IP'];

    /** GET /admin/blacklist/list */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'risk.view')) {
            return $deny;
        }
        $query = Db::name('blacklists');

        $type = (string) $request->get('type', '');
        if ($type !== '') {
            $query->where('type', (int) $type);
        }
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('value_masked', "%{$keyword}%")
                  ->whereOr('reason', 'like', "%{$keyword}%");
            });
        }
        $status = (string) $request->get('status', '');
        if ($status !== '') {
            $query->where('status', (int) $status);
        }

        $page     = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('pageSize', 15)));

        $total = (clone $query)->count();
        $rows = $query->order('id', 'desc')->page($page, $pageSize)->select()->each(function (&$row) {
            $row['typeText'] = self::TYPE_LABELS[(int) $row['type']] ?? '未知';
            unset($row['value']); // 原始值不外传，只给打码值
            return $row;
        });

        // 统计（不受筛选影响，用于顶部卡片与角标）
        $all = Db::name('blacklists')->field('type, status')->select()->toArray();
        $stats = ['total' => count($all), 'active' => 0, 'released' => 0, 'phone' => 0, 'idcard' => 0, 'ip' => 0];
        foreach ($all as $b) {
            if ((int) $b['status'] === 1) { $stats['active']++; } else { $stats['released']++; }
            match ((int) $b['type']) {
                1 => $stats['phone']++,
                2 => $stats['idcard']++,
                3 => $stats['ip']++,
                default => null,
            };
        }

        return json_ok([
            'list' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize,
            'stats' => $stats,
        ]);
    }

    /** POST /admin/blacklist/add  body: {type, value, reason} */
    public function add(Request $request)
    {
        $type   = (int) $request->post('type', 0);
        $value  = trim((string) $request->post('value', ''));
        $reason = mb_substr(trim((string) $request->post('reason', '')), 0, 255);

        if (!in_array($type, [1, 2, 3], true)) {
            return json_fail(422, '类型不合法');
        }
        if ($value === '') {
            return json_fail(422, '内容不能为空');
        }

        // 按类型校验并归一
        if ($type === 1) {
            $value = preg_replace('/\D/', '', $value);
            if (!preg_match('/^1\d{10}$/', $value)) {
                return json_fail(422, '手机号格式不正确');
            }
            $stored = $value;
            $masked = mask_phone($value);
        } elseif ($type === 2) {
            $value = strtoupper(preg_replace('/\s/u', '', $value));
            if (!OrderService::isValidIdcard($value)) {
                return json_fail(422, '身份证号格式不正确');
            }
            // 只存哈希，明文不落库
            $stored = Crypto::idcardHash($value);
            $masked = mask_idcard($value);
        } else {
            if (filter_var($value, FILTER_VALIDATE_IP) === false) {
                return json_fail(422, 'IP 格式不正确');
            }
            $stored = $value;
            $masked = $value;
        }

        $exists = Db::name('blacklists')->where('type', $type)->where('value', $stored)->where('status', 1)->count();
        if ($exists) {
            return json_fail(422, '该' . self::TYPE_LABELS[$type] . '已在黑名单中');
        }

        $id = (int) Db::name('blacklists')->insertGetId([
            'type'         => $type,
            'value'        => $stored,
            'value_masked' => $masked,
            'reason'       => $reason ?: null,
            'operator'     => (string) $request->adminName,
            'status'       => 1,
        ]);
        // 注意：这里必须用 $type（本方法变量），早期误写成 $data['type'] 直接抛 500，
        // 表现为「黑名单新增接口不可用」——记录插入成功但响应 500
        \app\service\AuditLog::write($request, 'risk.blacklist_add', '加入黑名单', [
            'type' => $type, 'masked' => $masked, 'reason' => $reason,
        ], ['category' => 'risk', 'target_type' => 'blacklist', 'target_id' => $id, 'level' => 2]);
        return json_ok(['id' => $id, 'masked' => $masked]);
    }

    /** POST /admin/blacklist/toggle  body: {id, status}  1生效 0解除 */
    public function toggle(Request $request)
    {
        $id     = (int) $request->post('id', 0);
        $status = (int) $request->post('status', 0);
        if (!in_array($status, [0, 1], true)) {
            return json_fail(422, '状态不合法');
        }
        $row = Db::name('blacklists')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '记录不存在');
        }
        Db::name('blacklists')->where('id', $id)->update(['status' => $status]);
        \app\service\AuditLog::write($request, 'risk.blacklist_toggle',
            $status === 1 ? '恢复黑名单生效' : '解除黑名单', [
                'masked' => (string) ($row['value_masked'] ?? ''),
            ], ['category' => 'risk', 'target_type' => 'blacklist', 'target_id' => $id]);
        return json_ok();
    }

    /** POST /admin/blacklist/del */
    public function del(Request $request)
    {
        $id = (int) $request->post('id', 0);
        $masked = (string) Db::name('blacklists')->where('id', $id)->value('value_masked');
        Db::name('blacklists')->where('id', $id)->delete();
        \app\service\AuditLog::write($request, 'risk.blacklist_del', '删除黑名单记录', [
            'masked' => $masked,
        ], ['category' => 'risk', 'target_type' => 'blacklist', 'target_id' => $id, 'level' => 2]);
        return json_ok();
    }

    /**
     * POST /admin/blacklist/fromOrder  从订单一键拉黑客户（手机号 / 身份证）
     * body: {orderId, target: phone|idcard}
     */
    public function fromOrder(Request $request)
    {
        $orderId = (int) $request->post('orderId', 0);
        $target  = (string) $request->post('target', 'phone');
        $reason  = mb_substr(trim((string) $request->post('reason', '订单风控拉黑')), 0, 255);

        $order = Db::name('orders')->where('id', $orderId)->find();
        if (!$order) {
            return json_fail(404, '订单不存在');
        }

        if ($target === 'phone') {
            $value  = (string) $order['receiver_phone'];
            $stored = $value;
            $masked = mask_phone($value);
            $type   = 1;
        } else {
            if (empty($order['receiver_idcard_hash'])) {
                return json_fail(422, '该订单无证件信息');
            }
            $type   = 2;
            $stored = (string) $order['receiver_idcard_hash'];
            $plain  = Crypto::decryptIdcard((string) $order['receiver_idcard_cipher']);
            $masked = mask_idcard($plain);
        }

        $exists = Db::name('blacklists')->where('type', $type)->where('value', $stored)->where('status', 1)->count();
        if ($exists) {
            return json_fail(422, '已在黑名单中');
        }

        Db::name('blacklists')->insert([
            'type' => $type, 'value' => $stored, 'value_masked' => $masked,
            'reason' => $reason, 'operator' => (string) $request->adminName, 'status' => 1,
        ]);
        OrderService::addEvent($orderId, 'manual', '已拉黑客户' . self::TYPE_LABELS[$type] . '：' . $masked, null, (string) $request->adminName);
        return json_ok(['masked' => $masked]);
    }
}
