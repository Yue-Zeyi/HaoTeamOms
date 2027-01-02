<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\Rbac;
use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\http\ChannelHttpException;
use app\service\product\ProductSyncService;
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
                $r['auto_publish'] = 0;
                $r['auto_restore'] = 0;
                $r['has_catalog'] = false;
                $r['capabilities'] = ChannelManager::capabilitiesOfChannel((int) $r['id']);
                $r['has_catalog'] = !empty($r['capabilities'][ChannelInterface::CAP_CATALOG]);
            }
            unset($r);
            return json_ok(['list' => $rows, 'total' => count($rows)]);
        }
        // 回调 token 视为凭证：只有能编辑渠道的人才能看到完整地址
        $canManageCallback = !empty($request->isSuper)
            || Rbac::can((int) $request->adminId, 'channel.write');

        // 整页批量统计，避免每个渠道 4 条 SQL
        $productCounts = [];
        $productStats = [];
        foreach (Db::name('products')->whereNotNull('channel_id')
            ->field('channel_id, COUNT(*) AS total, SUM(status = 1) AS on_sale, SUM(status = 2) AS off_sale, SUM(status = 0) AS draft')
            ->group('channel_id')->select()->toArray() as $r) {
            $cid = (int) $r['channel_id'];
            $productCounts[$cid] = (int) $r['total'];
            $productStats[$cid] = [
                'on_sale'  => (int) $r['on_sale'],
                'off_sale' => (int) $r['off_sale'],
                'draft'    => (int) $r['draft'],
            ];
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
        try {
            $latestSyncs = ProductSyncService::latestTasksByChannels(Db::name('channels')->column('id'));
        } catch (\Throwable) {
            // 升级脚本尚未执行时不影响渠道列表基础功能
            $latestSyncs = [];
        }

        $rows = Db::name('channels')->order('id', 'asc')->select()->each(function (&$row) use ($canManageCallback, $productCounts, $productStats, $orderCounts, $callCounts, $lastLogs, $adapters, $latestSyncs) {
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
            $stat = $productStats[(int) $row['id']] ?? ['on_sale' => 0, 'off_sale' => 0, 'draft' => 0];
            $row['on_sale_count'] = $stat['on_sale'];
            $row['off_sale_count'] = $stat['off_sale'];
            $row['draft_count'] = $stat['draft'];
            $row['order_count']   = $orderCounts[(int) $row['id']] ?? 0;
            $caps = ChannelManager::capabilitiesOf($code);
            $row['capabilities'] = $caps;
            $row['has_catalog'] = !empty($caps[ChannelInterface::CAP_CATALOG]);
            $row['auto_publish'] = (int) ($row['auto_publish'] ?? 0);
            $row['auto_restore'] = (int) ($row['auto_restore'] ?? 0);
            $row['last_sync_task'] = $latestSyncs[(int) $row['id']] ?? null;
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
        $data = $request->only(['id', 'code', 'name', 'status', 'credentials', 'auto_publish', 'auto_restore']);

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
        $oldChannel = null;
        if ($id > 0) {
            $old = Db::name('channels')->where('id', $id)->find();
            if (!$old) {
                return json_fail(404, '渠道账户不存在');
            }
            $oldChannel = $old;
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

        $caps = ChannelManager::capabilitiesOf($code);
        $hasCatalog = !empty($caps[ChannelInterface::CAP_CATALOG]);
        $autoPublish = array_key_exists('auto_publish', $data)
            ? ((int) $data['auto_publish'] === 1 ? 1 : 0)
            : (int) ($oldChannel['auto_publish'] ?? 0);
        $autoRestore = array_key_exists('auto_restore', $data)
            ? ((int) $data['auto_restore'] === 1 ? 1 : 0)
            : (int) ($oldChannel['auto_restore'] ?? 0);
        if (!$hasCatalog) {
            $autoPublish = 0;
            $autoRestore = 0;
        }
        if ($autoPublish !== 1) {
            $autoRestore = 0;
        }

        $row = [
            'code'        => $code,
            'name'        => (string) $data['name'],
            'status'      => (int) ($data['status'] ?? 1),
            'auto_publish' => $autoPublish,
            'auto_restore' => $autoRestore,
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
                'auto_publish' => $autoPublish,
                'auto_restore' => $autoRestore,
                'callback_url' => '/callback/channel/' . ($channel['callback_token'] ?? '') . '/order',
            ], ['category' => 'channel', 'target_type' => 'channel', 'target_id' => $id]);

        $resp = [
            'id'             => $id,
            'callback_token' => $channel['callback_token'],
            'auto_publish'   => $autoPublish,
            'auto_restore'   => $autoRestore,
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

    /**
     * POST /admin/channel/syncConfig 修改渠道级商品同步开关
     * body: {id, auto_publish?, auto_restore?}
     *
     * 开关按渠道账户独立存储；仅支持有商品列表能力的适配器。
     * auto_restore 依赖 auto_publish，关闭自动上架时恢复上架自动置 0。
     */
    public function syncConfig(Request $request)
    {
        if ($deny = Rbac::guard($request, 'channel.write')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        $row = Db::name('channels')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '渠道账户不存在');
        }
        $caps = ChannelManager::capabilitiesOf((string) $row['code']);
        if (empty($caps[ChannelInterface::CAP_CATALOG])) {
            return json_fail(422, '该渠道适配器没有商品列表接口，不支持商品自动同步');
        }

        $rawPublish = $request->post('auto_publish', null);
        $autoPublish = $rawPublish === null
            ? (int) ($row['auto_publish'] ?? 0)
            : ((int) $rawPublish === 1 ? 1 : 0);
        $rawRestore = $request->post('auto_restore', null);
        $autoRestore = $rawRestore === null
            ? (int) ($row['auto_restore'] ?? 0)
            : ((int) $rawRestore === 1 ? 1 : 0);
        if ($autoPublish !== 1) {
            $autoRestore = 0;
        }
        if ($autoPublish === 1) {
            $credErrors = ChannelManager::validateCredentials(
                (string) $row['code'],
                ChannelManager::decodeCredentials($row)
            );
            if ($credErrors !== []) {
                return json_fail(422, '请先补全渠道凭证：' . implode('；', $credErrors));
            }
        }

        Db::name('channels')->where('id', $id)->update([
            'auto_publish' => $autoPublish,
            'auto_restore' => $autoRestore,
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);
        \app\service\AuditLog::write($request, 'channel.sync_config', '修改渠道商品同步开关', [
            'name'         => (string) $row['name'],
            'channel_id'   => $id,
            'auto_publish' => $autoPublish,
            'auto_restore' => $autoRestore,
        ], ['category' => 'channel', 'target_type' => 'channel', 'target_id' => $id]);

        return json_ok([
            'id'           => $id,
            'auto_publish' => $autoPublish,
            'auto_restore' => $autoRestore,
        ]);
    }

    /**
     * POST /admin/channel/syncOffline  手动同步下架
     *
     * 拉取上游在售商品列表，完整比对后下架本地不在在售列表中的产品；
     * 不导入新商品、不恢复下架商品、不受渠道自动上架开关影响。
     */
    public function syncOffline(Request $request)
    {
        if ($deny = Rbac::guard($request, 'product.sync')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        try {
            $task = ProductSyncService::createTask($id, 'manual_offline', null, (int) $request->adminId);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        } catch (\Throwable $e) {
            return json_fail(500, '创建同步下架任务失败：' . $e->getMessage());
        }
        $channelName = (string) (Db::name('channels')->where('id', $id)->value('name') ?? '');
        \app\service\AuditLog::write($request, 'product.sync_offline_start', '发起手动同步下架', [
            'task_id'    => (int) $task['id'],
            'channel_id' => $id,
            'channel'    => $channelName,
        ], ['category' => 'product', 'target_type' => 'channel', 'target_id' => $id]);
        ProductSyncService::dispatchAsync((int) $task['id'], 20);
        return json_ok(['task' => ProductSyncService::formatTask($task)], '同步下架任务已开始');
    }

    /** GET /admin/channel/syncTask?id= 或 ?channel_id= 查询同步任务进度 */
    public function syncTask(Request $request)
    {
        if ($deny = Rbac::guard($request, 'product.sync')) {
            return $deny;
        }
        ProductSyncService::resetStaleTasks();
        $id = (int) $request->get('id', 0);
        if ($id > 0) {
            $task = ProductSyncService::findTask($id);
            if (!$task) {
                return json_fail(404, '同步任务不存在');
            }
        } else {
            $task = ProductSyncService::findActiveTask((int) $request->get('channel_id', 0));
            if (!$task) {
                $task = ProductSyncService::findLatestByChannel((int) $request->get('channel_id', 0));
            }
        }
        if ($task && (int) $task['status'] === ProductSyncService::TASK_QUEUED) {
            $updatedAt = strtotime((string) ($task['updated_at'] ?? '')) ?: 0;
            if ($updatedAt <= 0 || time() - $updatedAt >= 20) {
                ProductSyncService::dispatchAsync((int) $task['id'], 20);
            }
        }
        return json_ok(['task' => $task ? ProductSyncService::formatTask($task) : null]);
    }

    /** POST /admin/channel/syncTaskCancel 取消同步任务（扫描未完成时不会执行下架） */
    public function syncTaskCancel(Request $request)
    {
        if ($deny = Rbac::guard($request, 'product.sync')) {
            return $deny;
        }
        $id = (int) $request->post('id', 0);
        try {
            $task = ProductSyncService::cancelTask($id, (int) $request->adminId);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        } catch (\Throwable $e) {
            return json_fail(500, '取消同步任务失败：' . $e->getMessage());
        }
        \app\service\AuditLog::write($request, 'product.sync_cancel', '取消商品同步任务', [
            'task_id' => $id,
        ], ['category' => 'product', 'target_type' => 'channel', 'target_id' => (int) $task['channel_id']]);
        return json_ok(['task' => ProductSyncService::formatTask($task)], '已取消同步任务');
    }
}
