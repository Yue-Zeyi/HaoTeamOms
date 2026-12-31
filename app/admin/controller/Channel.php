<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\Rbac;
use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\http\ChannelHttpException;
use think\facade\Db;
use think\Request;

/**
 * 渠道管理
 */
class Channel extends BaseController
{
    /** GET /admin/channel/list */
    public function list(Request $request)
    {
        $adminId = (int) $request->adminId;
        $canViewChannel = !empty($request->isSuper) || Rbac::can($adminId, 'channel.view');
        if (!$canViewChannel) {
            // 只有产品导入权限的账号：仅返回导入弹窗所需的精简渠道列表，不暴露凭证/回调/统计
            if (empty($request->isSuper) && !Rbac::can($adminId, 'product.import')) {
                return json_fail(403, '没有查看上游渠道的权限');
            }
            $rows = Db::name('channels')->order('id', 'asc')
                ->field('id, name, code, status')->select()->toArray();
            foreach ($rows as &$r) {
                $r['id'] = (int) $r['id'];
                $r['status'] = (int) $r['status'];
                $r['capabilities'] = ChannelManager::capabilitiesOfChannel((int) $r['id']);
            }
            unset($r);
            return json_ok(['list' => $rows, 'total' => count($rows)]);
        }
        // 回调 token 视为凭证：只有能编辑渠道的人才能看到完整地址
        $canManageCallback = !empty($request->isSuper)
            || Rbac::can((int) $request->adminId, 'channel.write');

        // 整页批量统计，避免每个渠道 4 条 SQL
        $productCounts = [];
        foreach (Db::name('products')->whereNotNull('channel_id')
            ->field('channel_id, COUNT(*) AS n')->group('channel_id')->select()->toArray() as $r) {
            $productCounts[(int) $r['channel_id']] = (int) $r['n'];
        }
        $orderCounts = [];
        foreach (Db::name('orders')->whereNotNull('channel_id')
            ->field('channel_id, COUNT(*) AS n')->group('channel_id')->select()->toArray() as $r) {
            $orderCounts[(int) $r['channel_id']] = (int) $r['n'];
        }
        $since = date('Y-m-d H:i:s', time() - 7 * 86400);
        $callCounts = [];
        foreach (Db::name('channel_logs')->where('created_at', '>=', $since)
            ->field('channel_id, COUNT(*) AS n')->group('channel_id')->select()->toArray() as $r) {
            $callCounts[(int) $r['channel_id']] = (int) $r['n'];
        }
        $lastLogs = [];
        $lastSub = Db::name('channel_logs')->field('MAX(id)')->group('channel_id')->buildSql();
        foreach (Db::name('channel_logs')->whereRaw('id IN ' . $lastSub)
            ->field('channel_id, created_at, direction, api_path')->select()->toArray() as $r) {
            $lastLogs[(int) $r['channel_id']] = $r;
        }
        $adapters = \app\service\channel\ChannelManager::adaptersWithSchema();

        $rows = Db::name('channels')->order('id', 'asc')->select()->each(function (&$row) use ($canManageCallback, $productCounts, $orderCounts, $callCounts, $lastLogs, $adapters) {
            $code  = (string) $row['code'];
            $creds = ChannelManager::decodeCredentials($row);
            $schema = ChannelManager::schemaOf($code);

            // 回传脱敏后的凭证（secret 类脱敏；非 secret 明文回显供编辑）
            $maskedCreds = [];
            foreach ($schema as $field) {
                $key = $field['key'];
                $val = $creds[$key] ?? '';
                if (!empty($field['secret'])) {
                    $maskedCreds[$key] = $val !== '' ? $this->maskKey((string) $val) : '';
                    $maskedCreds[$key . '_set'] = $val !== ''; // 前端据此显示"已配置"
                } else {
                    $maskedCreds[$key] = $val;
                }
            }
            $row['credentials_masked'] = $maskedCreds;
            $row['schema'] = $schema;
            unset($row['credentials']);

            $row['product_count'] = $productCounts[(int) $row['id']] ?? 0;
            $row['order_count']   = $orderCounts[(int) $row['id']] ?? 0;
            $caps = ChannelManager::capabilitiesOf($code);
            $row['capabilities'] = $caps;
            $fullToken = (string) ($row['callback_token'] ?? '');
            $row['callback_locked'] = !$canManageCallback && $fullToken !== '';
            if ($canManageCallback) {
                $row['callback_url'] = ($fullToken !== '' && !empty($caps[ChannelInterface::CAP_CALLBACK_ORDER]))
                    ? '/callback/channel/' . $fullToken . '/order' : null;
                $row['product_callback_url'] = (!empty($caps[ChannelInterface::CAP_CALLBACK_PRODUCT]) && $fullToken !== '')
                    ? '/callback/channel/' . $fullToken . '/product' : null;
            } else {
                // 无编辑权限：不返回完整 token/地址，只保留可读前缀供识别
                $row['callback_url'] = null;
                $row['product_callback_url'] = null;
                $row['callback_token'] = $fullToken !== '' ? substr($fullToken, 0, 6) . '******' : null;
            }

            // 适配器展示名
            $adapterName = '';
            foreach ($adapters as $a) {
                if ($a['code'] === $code) { $adapterName = $a['name']; break; }
            }
            $row['adapter_name'] = $adapterName ?: $code;

            // 凭证是否完整（按 schema 必填项判断）
            $credsReady = true;
            foreach ($schema as $field) {
                if (!empty($field['required']) && (($creds[$field['key']] ?? '') === '')) {
                    $credsReady = false;
                    break;
                }
            }
            $row['credentials_ready'] = $credsReady;

            // 最近一次调用（出站/入站都算）
            $lastLog = $lastLogs[(int) $row['id']] ?? [];
            $row['last_call_at'] = $lastLog['created_at'] ?? null;
            $row['last_call_path'] = $lastLog['api_path'] ?? null;
            $row['last_call_direction'] = $lastLog['direction'] ?? null;

            // 近 7 天调用量
            $row['calls_7d'] = $callCounts[(int) $row['id']] ?? 0;

            return $row;
        });
        // 统计（转数组后计算，避免 Collection 方法差异）
        $arr = $rows->toArray();
        $stats = [
            'total'     => count($arr),
            'enabled'   => 0,
            'disabled'  => 0,
            'products'  => 0,
            'orders'    => 0,
            'not_ready' => 0,
        ];
        foreach ($arr as $r) {
            if ((int) $r['status'] === 1) {
                $stats['enabled']++;
            } else {
                $stats['disabled']++;
            }
            $stats['products'] += (int) $r['product_count'];
            $stats['orders']   += (int) $r['order_count'];
            if (empty($r['credentials_ready'])) {
                $stats['not_ready']++;
            }
        }

        return json_ok([
            'list'     => $rows,
            'adapters' => ChannelManager::adaptersWithSchema(),
            'stats'    => $stats,
        ]);
    }

    /**
     * POST /admin/channel/save 新增或编辑（同一适配器可配多个账户）
     * body: {id?, code, name, status, credentials:{按 schema 的键值}}
     *
     * credentials 的敏感字段留空 = 不修改（沿用已存的）
     */
    public function save(Request $request)
    {
        $data = $request->only(['id', 'code', 'name', 'status', 'credentials']);

        $rules = [
            'code' => 'require|alphaDash|max:30',
            'name' => 'require|max:50',
        ];
        try {
            validate($rules)->check($data);
        } catch (\think\exception\ValidateException $e) {
            return json_fail(422, $e->getError());
        }
        $code = (string) $data['code'];
        if (!ChannelManager::isSupported($code)) {
            return json_fail(422, '不支持的渠道代码: ' . $code . '，可选: ' . implode('/', ChannelManager::supportedCodes()));
        }

        $id = (int) ($data['id'] ?? 0);
        $isNew = $id <= 0;

        // 账户名查重（同一适配器下账户名不可重复，避免混淆）
        $nameDup = Db::name('channels')
            ->where('code', $code)
            ->where('name', (string) $data['name'])
            ->when($id > 0, fn($q) => $q->where('id', '<>', $id))
            ->count();
        if ($nameDup > 0) {
            return json_fail(422, '同一渠道下已存在同名账户');
        }

        // 合并凭证：编辑时敏感字段留空则沿用旧值
        $incoming = is_array($data['credentials'] ?? null) ? $data['credentials'] : [];
        $existing = [];
        if ($id > 0) {
            $old = Db::name('channels')->where('id', $id)->find();
            if (!$old) {
                return json_fail(404, '渠道账户不存在');
            }
            $existing = ChannelManager::decodeCredentials($old);
        }
        $secretKeys = ChannelManager::secretKeysOf($code);
        $merged = [];
        foreach ($incoming as $k => $v) {
            // 敏感字段传空 = 不改
            if (in_array($k, $secretKeys, true) && ($v === '' || $v === null)) {
                if (isset($existing[$k])) {
                    $merged[$k] = $existing[$k];
                }
                continue;
            }
            $merged[$k] = $v;
        }
        // 保留旧值里本次表单没提交的键（如切换版本时）
        foreach ($existing as $k => $v) {
            if (!array_key_exists($k, $merged) && !array_key_exists($k, $incoming)) {
                $merged[$k] = $v;
            }
        }
        $creds = ChannelManager::normalizeCredentials($code, $merged);

        // 必填校验
        $errors = ChannelManager::validateCredentials($code, $creds);
        if ($errors !== []) {
            return json_fail(422, implode('；', $errors));
        }

        $row = [
            'code'        => $code,
            'name'        => (string) $data['name'],
            'status'      => (int) ($data['status'] ?? 1),
            'credentials' => ChannelManager::encodeCredentials($creds),
        ];

        if ($id > 0) {
            Db::name('channels')->where('id', $id)->update($row);
        } else {
            $row['callback_token'] = ChannelManager::genCallbackToken();
            $id = (int) Db::name('channels')->insertGetId($row);
        }

        $channel = Db::name('channels')->where('id', $id)->find();
        \app\service\AuditLog::write($request, $isNew ? 'channel.create' : 'channel.update',
            $isNew ? '新增渠道账户' : '编辑渠道账户', [
                'name' => (string) $row['name'], 'code' => $code,
                'callback_url' => '/callback/channel/' . ($channel['callback_token'] ?? '') . '/order',
            ], ['category' => 'channel', 'target_type' => 'channel', 'target_id' => $id]);

        $caps = ChannelManager::capabilitiesOf($code);
        $resp = [
            'id'             => $id,
            'callback_token' => $channel['callback_token'],
            'callback_url'   => !empty($caps[ChannelInterface::CAP_CALLBACK_ORDER])
                ? '/callback/channel/' . $channel['callback_token'] . '/order' : null,
        ];
        if (!empty($caps[ChannelInterface::CAP_CALLBACK_PRODUCT])) {
            $resp['product_callback_url'] = '/callback/channel/' . $channel['callback_token'] . '/product';
        }
        return json_ok($resp);
    }

    /** POST /admin/channel/del（产品引用时拒绝） */
    public function del(Request $request)
    {
        $id = (int) $request->post('id', 0);
        $channel = Db::name('channels')->where('id', $id)->find();
        if (!$channel) {
            return json_fail(404, '渠道账户不存在');
        }
        $used = Db::name('products')->where('channel_id', $id)->count();
        if ($used > 0) {
            return json_fail(422, "该渠道下有 {$used} 个产品引用，禁止删除");
        }
        $name = (string) $channel['name'];
        Db::name('channels')->where('id', $id)->delete();
        \app\service\AuditLog::write($request, 'channel.delete', '删除渠道账户', ['name' => $name],
            ['category' => 'channel', 'target_type' => 'channel', 'target_id' => $id, 'level' => 2]);
        return json_ok();
    }

    /**
     * POST /admin/channel/rotateToken  轮换回调 token
     *
     * 旧地址立即失效，需要到上游重新配置回调地址。
     */
    public function rotateToken(Request $request)
    {
        if ($deny = Rbac::guard($request, 'channel.write')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        $channel = Db::name('channels')->where('id', $id)->field('id, name, code, callback_token')->find();
        if (!$channel) {
            return json_fail(404, '渠道账户不存在');
        }
        $token = ChannelManager::genCallbackToken();
        Db::name('channels')->where('id', $id)->update([
            'callback_token' => $token,
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);
        $caps = ChannelManager::capabilitiesOf((string) $channel['code']);
        $orderUrl = !empty($caps[ChannelInterface::CAP_CALLBACK_ORDER])
            ? '/callback/channel/' . $token . '/order' : null;
        $productUrl = !empty($caps[ChannelInterface::CAP_CALLBACK_PRODUCT])
            ? '/callback/channel/' . $token . '/product' : null;

        \app\service\AuditLog::write($request, 'channel.rotate_token', '轮换渠道回调 token', [
            'name' => (string) $channel['name'],
        ], ['category' => 'channel', 'target_type' => 'channel', 'target_id' => $id, 'level' => 2]);

        return json_ok([
            'callback_token'       => $token,
            'callback_url'         => $orderUrl,
            'product_callback_url' => $productUrl,
            'msg'                  => '回调地址已轮换，请到上游重新配置',
        ]);
    }

    /**
     * POST /admin/channel/test  连通测试（真实请求上游：查询1个产品）
     * body: id
     */
    public function test(Request $request)
    {
        $id  = (int) $request->post('id', 0);
        try {
            $channel = ChannelManager::makeById($id);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        }

        if (!ChannelManager::capable($id, ChannelInterface::CAP_CATALOG)) {
            return json_ok([
                'ok'      => false,
                'cost_ms' => 0,
                'msg'     => '该渠道未提供商品列表接口，无法通过商品接口测试连接',
            ]);
        }

        $start = microtime(true);
        try {
            $res = $channel->queryProducts(1, 1);
            $cost = (int) round((microtime(true) - $start) * 1000);
            return json_ok([
                'ok'         => true,
                'cost_ms'    => $cost,
                'product_total' => $res['total'],
                'msg'        => "连接正常，上游在售产品 {$res['total']} 个",
            ]);
        } catch (ChannelHttpException $e) {
            $cost = (int) round((microtime(true) - $start) * 1000);
            return json_ok([
                'ok'      => false,
                'cost_ms' => $cost,
                'msg'     => '连接失败: ' . $e->getMessage(),
            ]);
        }
    }

    /** api_key 脱敏：前4后4 */
    private function maskKey(string $key): string
    {
        $len = mb_strlen($key);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }
        return mb_substr($key, 0, 4) . str_repeat('*', $len - 8) . mb_substr($key, -4);
    }

    /** POST /admin/channel/status  body: {id, status}  列表内开关直接切换 */
    public function status(Request $request)
    {
        $id  = (int) $request->post('id', 0);
        $status = (int) $request->post('status', 0);
        if (!in_array($status, [0, 1], true)) {
            return json_fail(422, 'status 仅支持 0停用 1启用');
        }
        $row = Db::name('channels')->where('id', $id)->field('id, name')->find();
        if (!$row) {
            return json_fail(404, '渠道账户不存在');
        }
        Db::name('channels')->where('id', $id)->update(['status' => $status]);
        \app\service\AuditLog::write($request, 'channel.status',
            $status === 1 ? '启用渠道账户' : '停用渠道账户',
            ['name' => (string) $row['name']],
            ['category' => 'channel', 'target_type' => 'channel', 'target_id' => $id]);
        return json_ok();
    }
}
