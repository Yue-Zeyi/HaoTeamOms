<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\Crypto;
use app\service\openapi\BalanceService;
use app\service\openapi\CallbackService;
use app\service\openapi\OpenApiAnalytics;
use app\service\openapi\OpenApiHelper;
use app\service\openapi\ProductService;
use app\service\Rbac;
use app\service\FieldPermission;
use app\service\SettingService;
use think\facade\Db;
use think\Request;

/**
 * 开放 API 管理：开放 API 应用（独立于销售渠道）、密钥、余额、专属定价、日志与回调
 */
class OpenApi extends BaseController
{
    /** GET /admin/openapi/clients */
    public function clients(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.view')) return $deny;
        $rows = Db::name('open_api_clients')->order('id', 'desc')->select()->toArray();
        $channelIds = array_values(array_unique(array_filter(array_map(static fn($r) => (int) ($r['sales_channel_id'] ?? 0), $rows))));
        $channelMap = $channelIds
            ? Db::name('sales_channels')->whereIn('id', $channelIds)->column('*', 'id')
            : [];
        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->formatClient($r, $channelMap[(int) ($r['sales_channel_id'] ?? 0)] ?? null);
        }
        $today = date('Y-m-d 00:00:00');
        $stats = [
            'clients'           => count($rows),
            'api_enabled'       => count(array_filter($rows, static fn($r) => (int) $r['api_enabled'] === 1)),
            'total_balance'     => round(array_sum(array_map(static fn($r) => (float) $r['api_balance'], $rows)), 2),
            'pending_callbacks' => (int) Db::name('open_api_callbacks')->where('status', 0)->count(),
            'failed_callbacks'  => (int) Db::name('open_api_callbacks')->where('status', 2)->count(),
            'calls_today'       => (int) Db::name('open_api_logs')->where('direction', 1)->where('created_at', '>=', $today)->count(),
            'callbacks_today'   => (int) Db::name('open_api_logs')->where('direction', 2)->where('created_at', '>=', $today)->count(),
        ];
        return json_ok(['list' => $list, 'stats' => $stats, 'scopes' => self::scopeOptions()]);
    }

    /** POST /admin/openapi/clientSave */
    public function clientSave(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.manage')) return $deny;
        $id = (int) $request->post('client_id', 0);
        $name = trim((string) $request->post('name', ''));
        if ($name === '') return json_fail(422, '请填写开放 API 名称');
        if (mb_strlen($name) > 50) return json_fail(422, '名称最多 50 字');

        $dup = Db::name('open_api_clients')->where('name', $name);
        if ($id > 0) $dup->where('id', '<>', $id);
        if ($dup->count() > 0) return json_fail(422, '同名开放 API 已存在');

        $enabled = (int) $request->post('api_enabled', 0) === 1 ? 1 : 0;
        $scopesIn = $request->post('scopes', []);
        if (!is_array($scopesIn)) $scopesIn = [];
        $scopes = array_values(array_intersect(array_map('strval', $scopesIn), OpenApiHelper::ALL_SCOPES));
        if ($enabled === 1 && $scopes === []) {
            return json_fail(422, '开启 API 时至少选择一个接口权限');
        }
        $allowedIps = trim((string) $request->post('allowed_ips', ''));
        $allowedIps = preg_replace("/\r\n?/", "\n", $allowedIps) ?? '';
        if (mb_strlen($allowedIps) > 500) return json_fail(422, 'IP 白名单最多 500 字符');
        $orderUrl = trim((string) $request->post('order_callback_url', ''));
        $productUrl = trim((string) $request->post('product_callback_url', ''));
        foreach (['订单回调地址' => $orderUrl, '商品回调地址' => $productUrl] as $label => $url) {
            if ($url !== '') {
                if (mb_strlen($url) > 255 || !filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
                    return json_fail(422, $label . '必须是 http/https 地址');
                }
            }
        }
        $rate = max(1, min(10000, (int) $request->post('rate_limit', 120)));
        $photoMode = (string) $request->post('photo_mode', 'transfer') === 'direct' ? 'direct' : 'transfer';
        $remark = trim((string) $request->post('remark', ''));
        if (mb_strlen($remark) > 255) $remark = mb_substr($remark, 0, 255);

        $now = date('Y-m-d H:i:s');
        $fields = [
            'name'                     => $name,
            'api_enabled'              => $enabled,
            'api_scopes'               => json_encode($scopes, JSON_UNESCAPED_UNICODE),
            'api_allowed_ips'          => $allowedIps !== '' ? $allowedIps : null,
            'api_order_callback_url'   => $orderUrl !== '' ? $orderUrl : null,
            'api_product_callback_url' => $productUrl !== '' ? $productUrl : null,
            'api_rate_limit'           => $rate,
            'api_photo_mode'           => $photoMode,
            'remark'                   => $remark !== '' ? $remark : null,
            'updated_at'               => $now,
        ];
        $newSecret = '';
        if ($id <= 0) {
            $newSecret = OpenApiHelper::genSecret();
            $fields['api_key'] = OpenApiHelper::genKey();
            $fields['api_secret_cipher'] = Crypto::encryptString($newSecret);
            $fields['api_balance'] = 0;
            $fields['created_at'] = $now;
            $id = (int) Db::name('open_api_clients')->insertGetId($fields);
            $client = Db::name('open_api_clients')->where('id', $id)->find();
            OpenApiHelper::ensureSalesChannel($client ?: ['id' => $id, 'name' => $name]);
        } else {
            $client = Db::name('open_api_clients')->where('id', $id)->find();
            if (!$client) return json_fail(404, '开放 API 应用不存在');
            $sc = OpenApiHelper::ensureSalesChannel($client);
            if (!empty($sc['id'])) {
                $updateSc = ['name' => $name, 'updated_at' => $now];
                if ((string) ($sc['platform'] ?? '') === '' || (string) ($sc['platform'] ?? '') === '开放API') {
                    $updateSc['platform'] = '开放API';
                }
                Db::name('sales_channels')->where('id', (int) $sc['id'])->update($updateSc);
            }
            Db::name('open_api_clients')->where('id', $id)->update($fields);
        }

        AuditLog::write($request, 'openapi.client_save', $id > 0 ? '保存开放 API 应用' : '新增开放 API 应用', [
            'client_id' => $id, 'name' => $name, 'enabled' => $enabled, 'scopes' => $scopes,
            'photo_mode' => $photoMode,
        ], ['category' => 'channel', 'target_type' => 'open_api_client', 'target_id' => $id]);

        $fresh = Db::name('open_api_clients')->where('id', $id)->find();
        $sc = !empty($fresh['sales_channel_id']) ? Db::name('sales_channels')->where('id', (int) $fresh['sales_channel_id'])->find() : null;
        return json_ok([
            'client' => $this->formatClient($fresh, $sc),
            'new_secret' => $newSecret,
        ], $newSecret !== '' ? '已创建，请保存新的 AppSecret' : '已保存');
    }

    /** POST /admin/openapi/rotateKey */
    public function rotateKey(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.manage')) return $deny;
        $id = (int) $request->post('client_id', 0);
        $client = Db::name('open_api_clients')->where('id', $id)->find();
        if (!$client) return json_fail(404, '开放 API 应用不存在');
        $key = OpenApiHelper::genKey();
        $secret = OpenApiHelper::genSecret();
        Db::name('open_api_clients')->where('id', $id)->update([
            'api_key' => $key,
            'api_secret_cipher' => Crypto::encryptString($secret),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        AuditLog::write($request, 'openapi.rotate_key', '重置开放 API 密钥', [
            'client_id' => $id,
        ], ['category' => 'channel', 'target_type' => 'open_api_client', 'target_id' => $id]);
        $fresh = Db::name('open_api_clients')->where('id', $id)->find();
        $sc = !empty($fresh['sales_channel_id']) ? Db::name('sales_channels')->where('id', (int) $fresh['sales_channel_id'])->find() : null;
        return json_ok([
            'api_key' => $key,
            'api_secret' => $secret,
            'client' => $this->formatClient($fresh, $sc),
        ], '密钥已重置，请立即保存新的 AppSecret');
    }

    /** POST /admin/openapi/deleteClient */
    public function deleteClient(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.manage')) return $deny;
        $id = (int) $request->post('id', 0);
        $client = Db::name('open_api_clients')->where('id', $id)->find();
        if (!$client) return json_fail(404, '开放 API 应用不存在');
        $used = Db::name('orders')->where('open_api_client_id', $id)->count();
        if ($used > 0) {
            return json_fail(422, "该开放 API 应用已产生 {$used} 笔订单，禁止删除，可停用 API");
        }
        $scId = (int) ($client['sales_channel_id'] ?? 0);
        if ($scId > 0) {
            $scUsed = Db::name('orders')->where('promo_channel_id', $scId)->count();
            if ($scUsed > 0) {
                return json_fail(422, "关联销售渠道已产生 {$scUsed} 笔订单，禁止删除，可停用 API");
            }
        }
        Db::name('open_api_product_prices')->where('client_id', $id)->delete();
        Db::name('open_api_clients')->where('id', $id)->delete();
        if ($scId > 0) {
            Db::name('sales_channels')->where('id', $scId)->delete();
        }
        AuditLog::write($request, 'openapi.client_delete', '删除开放 API 应用', [
            'client_id' => $id, 'name' => $client['name'],
        ], ['category' => 'channel', 'target_type' => 'open_api_client', 'target_id' => $id]);
        return json_ok(['id' => $id], '已删除');
    }

    /** POST /admin/openapi/balanceAdjust */
    public function balanceAdjust(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.balance')) return $deny;
        $id = (int) $request->post('client_id', 0);
        $amount = round((float) $request->post('amount', 0), 2);
        $type = (string) $request->post('type', 'recharge') === 'manual_adjust' ? 'manual_adjust' : 'recharge';
        if ($type === 'recharge' && $amount <= 0) {
            return json_fail(422, '充值金额必须大于 0');
        }
        $remark = trim((string) $request->post('remark', ''));
        $res = BalanceService::adjust($id, $amount, $type, (string) ($request->adminName ?? 'admin'), (int) $request->adminId, $remark);
        if (!$res['ok']) return json_fail(422, $res['msg']);
        AuditLog::write($request, 'openapi.balance_adjust', $type === 'recharge' ? '开放 API 应用充值' : '开放 API 余额调整', [
            'client_id' => $id, 'amount' => $amount, 'remark' => $remark,
        ], ['category' => 'channel', 'target_type' => 'open_api_client', 'target_id' => $id]);
        return json_ok(['balance' => $res['balance']], '余额已更新');
    }

    /** GET /admin/openapi/balanceLogs */
    public function balanceLogs(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.view')) return $deny;
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        $clientId = (int) $request->get('client_id', 0);
        $q = Db::name('open_api_balance_logs');
        if ($clientId > 0) $q->where('client_id', $clientId);
        $total = (int) (clone $q)->count();
        $rows = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        $names = Db::name('open_api_clients')->column('name', 'id');
        foreach ($rows as &$r) {
            $r['client_name'] = (string) ($names[(int) $r['client_id']] ?? ('#' . $r['client_id']));
            $r['type_text'] = [
                'recharge' => '平台充值', 'order_deduct' => '下单扣款',
                'order_refund' => '订单退回', 'manual_adjust' => '人工调整',
            ][$r['type']] ?? $r['type'];
        }
        unset($r);
        return json_ok(['list' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /admin/openapi/clientProducts */
    public function clientProducts(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.view')) return $deny;
        $clientId = (int) $request->get('client_id', 0);
        $client = Db::name('open_api_clients')->where('id', $clientId)->find();
        if (!$client) return json_fail(404, '开放 API 应用不存在');
        $products = Db::name('products')->where('openapi_enabled', 1)->order('id', 'desc')->select()->toArray();
        $overrides = [];
        foreach (Db::name('open_api_product_prices')->where('client_id', $clientId)->select()->toArray() as $o) {
            $overrides[(int) $o['product_id']] = $o;
        }
        $list = [];
        foreach ($products as $p) {
            $eff = ProductService::effectivePricing($client, $p);
            $ov = $overrides[(int) $p['id']] ?? null;
            $list[] = [
                'product_id'       => (int) $p['id'],
                'title'            => (string) $p['title'],
                'status'           => (int) $p['status'],
                'status_text'      => [0 => '草稿', 1 => '上架', 2 => '下架'][(int) $p['status']] ?? '',
                'openapi_price'    => $p['openapi_price'] !== null ? (float) $p['openapi_price'] : null,
                'openapi_commission' => $p['openapi_commission'] !== null ? (float) $p['openapi_commission'] : null,
                'override_price'   => $ov && $ov['api_price'] !== null ? (float) $ov['api_price'] : null,
                'override_commission' => $ov && $ov['api_commission'] !== null ? (float) $ov['api_commission'] : null,
                'effective_price'  => $eff['api_price'],
                'effective_commission' => $eff['api_commission'],
            ];
        }
        FieldPermission::sanitizeApiPricingPayload($list, (int) $request->adminId);
        return json_ok(['list' => $list, 'client' => ['id' => (int) $client['id'], 'name' => $client['name']]]);
    }

    /** POST /admin/openapi/clientPricing */
    public function clientPricing(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.manage')) return $deny;
        if ($deny = Rbac::guard($request, 'product.api_pricing_view')) return $deny;
        $clientId = (int) $request->post('client_id', 0);
        $client = Db::name('open_api_clients')->where('id', $clientId)->find();
        if (!$client) return json_fail(404, '开放 API 应用不存在');
        $items = $request->post('items', []);
        if (!is_array($items)) return json_fail(422, '参数格式不正确');
        $now = date('Y-m-d H:i:s');
        $saved = 0;
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $productId = (int) ($item['product_id'] ?? 0);
            if ($productId <= 0) continue;
            if (!Db::name('products')->where('id', $productId)->where('openapi_enabled', 1)->count()) continue;
            $priceRaw = $item['api_price'] ?? null;
            $commRaw = $item['api_commission'] ?? null;
            $price = ($priceRaw === null || $priceRaw === '') ? null : round((float) $priceRaw, 2);
            $comm = ($commRaw === null || $commRaw === '') ? null : round((float) $commRaw, 2);
            if (($price !== null && $price < 0) || ($comm !== null && $comm < 0)) {
                return json_fail(422, '价格/佣金不能为负数');
            }
            $existing = Db::name('open_api_product_prices')
                ->where('client_id', $clientId)->where('product_id', $productId)->find();
            if ($price === null && $comm === null) {
                if ($existing) {
                    Db::name('open_api_product_prices')->where('id', (int) $existing['id'])->delete();
                }
                continue;
            }
            if ($existing) {
                Db::name('open_api_product_prices')->where('id', (int) $existing['id'])->update([
                    'api_price' => $price,
                    'api_commission' => $comm,
                    'updated_at' => $now,
                ]);
            } else {
                Db::name('open_api_product_prices')->insert([
                    'client_id' => $clientId,
                    'product_id' => $productId,
                    'api_price' => $price,
                    'api_commission' => $comm,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $saved++;
        }
        AuditLog::write($request, 'openapi.client_pricing', '设置开放 API 应用专属价格', [
            'client_id' => $clientId, 'count' => $saved,
        ], ['category' => 'channel', 'target_type' => 'open_api_client', 'target_id' => $clientId]);
        return json_ok(['saved' => $saved], '专属价格已保存');
    }

    /** GET /admin/openapi/logs */
    public function logs(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.view')) return $deny;
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        $q = Db::name('open_api_logs');
        $clientId = (int) $request->get('client_id', 0);
        if ($clientId > 0) $q->where('client_id', $clientId);
        $direction = (int) $request->get('direction', 0);
        if (in_array($direction, [1, 2], true)) $q->where('direction', $direction);
        $status = (string) $request->get('status', '');
        if ($status === '0' || $status === '1') $q->where('status', (int) $status);
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') $q->whereLike('endpoint', "%{$keyword}%");
        $total = (int) (clone $q)->count();
        $rows = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        $names = Db::name('open_api_clients')->column('name', 'id');
        foreach ($rows as &$r) {
            $r['client_name'] = $r['client_id'] ? (string) ($names[(int) $r['client_id']] ?? ('#' . $r['client_id'])) : '未鉴权/未知';
            $r['direction_text'] = (int) $r['direction'] === 2 ? '出站回调' : '入站请求';
        }
        unset($r);
        return json_ok(['list' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /admin/openapi/callbacks */
    public function callbacks(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.view')) return $deny;
        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(100, max(1, (int) $request->get('pageSize', 20)));
        $q = Db::name('open_api_callbacks');
        $clientId = (int) $request->get('client_id', 0);
        if ($clientId > 0) $q->where('client_id', $clientId);
        $status = (string) $request->get('status', '');
        if (in_array($status, ['0', '1', '2'], true)) $q->where('status', (int) $status);
        $total = (int) (clone $q)->count();
        $rows = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        $names = Db::name('open_api_clients')->column('name', 'id');
        foreach ($rows as &$r) {
            $r['client_name'] = (string) ($names[(int) $r['client_id']] ?? ('#' . $r['client_id']));
            $r['status_text'] = [0 => '待发送', 1 => '成功', 2 => '失败'][(int) $r['status']] ?? '';
        }
        unset($r);
        return json_ok(['list' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
    }

    /** POST /admin/openapi/callbackResend */
    public function callbackResend(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.manage')) return $deny;
        $id = (int) $request->post('id', 0);
        if (!CallbackService::resend($id)) return json_fail(404, '回调记录不存在');
        AuditLog::write($request, 'openapi.callback_resend', '重发 API 回调', [
            'callback_id' => $id,
        ], ['category' => 'channel', 'target_type' => 'open_api_callback', 'target_id' => $id]);
        return json_ok([], '已重新加入回调队列');
    }

    /** GET /admin/openapi/analytics?id=&start=&end=&dimension=day|month 单个开放 API 应用数据分析 */
    public function analytics(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.view')) return $deny;
        $id = (int) $request->get('id', 0);
        if ($id <= 0 || !Db::name('open_api_clients')->where('id', $id)->value('id')) {
            return json_fail(404, '开放 API 应用不存在');
        }
        try {
            $data = OpenApiAnalytics::report(
                $id,
                (string) $request->get('start', ''),
                (string) $request->get('end', ''),
                (string) $request->get('dimension', 'day')
            );
        } catch (\RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }
        FieldPermission::sanitizeOrderPayload($data, (int) $request->adminId);
        return json_ok($data);
    }

    /** GET /admin/openapi/docConfig */
    public function docConfig(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.view')) return $deny;
        $root = rtrim((string) (SettingService::get('site_url', '') ?: $request->domain()), '/');
        $root = SettingService::siteRoot($root);
        $password = (string) SettingService::get('openapi_doc_password', 'HaoTeam2026');
        $canManage = !empty($request->isSuper) || Rbac::can((int) $request->adminId, 'openapi.manage');
        return json_ok([
            'doc_url'  => $root . '/openapi/doc',
            // 自定义文档密码仅开放 API 管理权限可见；默认密码本身不变
            'password' => $canManage ? $password : '',
            'password_set' => $password !== '',
        ]);
    }

    /** POST /admin/openapi/saveDocPassword */
    public function saveDocPassword(Request $request)
    {
        if ($deny = Rbac::guard($request, 'openapi.manage')) return $deny;
        $password = trim((string) $request->post('password', ''));
        if (strlen($password) < 6 || strlen($password) > 64) {
            return json_fail(422, '文档访问密码长度需为 6-64 位');
        }
        SettingService::set('openapi_doc_password', $password);
        AuditLog::write($request, 'openapi.doc_password', '修改开放 API 文档访问密码', [], ['category' => 'setting']);
        return json_ok([], '文档访问密码已更新');
    }

    private function formatClient(array $r, ?array $sc): array
    {
        $scopes = OpenApiHelper::scopesOf($r);
        return [
            'id'                     => (int) $r['id'],
            'name'                   => (string) $r['name'],
            'sales_channel_id'       => $r['sales_channel_id'] !== null ? (int) $r['sales_channel_id'] : null,
            'sales_channel_code'     => (string) ($sc['code'] ?? ''),
            'sales_channel_name'     => (string) ($sc['name'] ?? ''),
            'api_enabled'            => (int) ($r['api_enabled'] ?? 0),
            'api_key'                => (string) ($r['api_key'] ?? ''),
            'api_secret_set'         => (string) ($r['api_secret_cipher'] ?? '') !== '',
            'scopes'                 => $scopes,
            'allowed_ips'            => (string) ($r['api_allowed_ips'] ?? ''),
            'order_callback_url'     => (string) ($r['api_order_callback_url'] ?? ''),
            'product_callback_url'   => (string) ($r['api_product_callback_url'] ?? ''),
            'rate_limit'             => (int) ($r['api_rate_limit'] ?? 120),
            'photo_mode'             => (string) ($r['api_photo_mode'] ?? 'transfer'),
            'api_balance'            => number_format((float) ($r['api_balance'] ?? 0), 2, '.', ''),
            'api_last_used_at'       => (string) ($r['api_last_used_at'] ?? ''),
            'remark'                 => (string) ($r['remark'] ?? ''),
        ];
    }

    private static function scopeOptions(): array
    {
        return [
            ['value' => 'product', 'label' => '产品列表/详情'],
            ['value' => 'number', 'label' => '选号'],
            ['value' => 'order', 'label' => '提交订单'],
            ['value' => 'query', 'label' => '订单查询'],
            ['value' => 'photo', 'label' => '补传照片'],
            ['value' => 'balance', 'label' => '余额/基础信息'],
        ];
    }
}
