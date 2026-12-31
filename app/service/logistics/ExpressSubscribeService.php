<?php
declare(strict_types=1);

namespace app\service\logistics;

use app\service\http\ChannelHttpException;
use app\service\http\HttpClient;
use app\service\OrderService;
use app\service\SettingService;
use think\facade\Db;
use think\facade\Log;

/**
 * 物流轨迹订阅（聚美智数）
 *
 * 订阅接口是“按运单号”计费，回调里带回完整轨迹；本系统按 express_no 唯一，
 * 一个运单号只订阅一次，同一运单的多笔订单共享同一份轨迹。
 */
class ExpressSubscribeService
{
    public const KEY = 'express_subscribe_config';

    public const STATUS_PENDING = 0;
    public const STATUS_SUBSCRIBED = 1;
    public const STATUS_FAILED = 2;
    public const STATUS_DONE = 3;
    public const STATUS_CALLBACK_ONLY = 4;

    /** 主状态中文 */
    public const MAIN_LABELS = [
        'WAIT_ACCEPT' => '待揽收',
        'ACCEPT'      => '已揽收',
        'TRANSPORT'   => '运输中',
        'DELIVERING'  => '派件中',
        'AGENT_SIGN'  => '已代签收',
        'SIGN'        => '已签收',
        'FAILED'      => '包裹异常',
    ];

    /** 子状态中文（异常类优先展示） */
    public const SUB_LABELS = [
        'RECEIVE'              => '接单中',
        'ACCEPT'               => '已揽收',
        'TRANSPORT'            => '运输中',
        'ON_THE_WAY'           => '在途中',
        'SEND_ON'              => '转寄中',
        'ARRIVE_CITY'          => '到达目的城市',
        'DELIVERING'           => '派件中',
        'STA_INBOUND'          => '已入柜/驿站',
        'AGENT_SIGN'           => '已代签收',
        'SIGN'                 => '已签收',
        'STA_SIGN'             => '已取件',
        'RETURN_SIGN'          => '退回签收',
        'FAILED'               => '问题件',
        'TIMEOUT_UNSIGEN'      => '超时未签收',
        'TIMEOUT_NO_UPDATE'    => '超时未更新',
        'REFUSE_SIGN'          => '拒收',
        'DELIVER_ABNORMAL'     => '派件异常',
        'STA_TIMEOUT_UNSIGEN'  => '快递柜超时未取',
        'CONTACT_FAIL'         => '无法联系',
        'OVER_AREA'            => '超区',
        'RETENTION'            => '滞留件',
        'ISSUE'                => '问题件',
        'RETURN'               => '退回件',
        'SEND_NO_MESSAGE'      => '发货无信息',
        'DAMAGE'               => '破损',
    ];

    public static function config(): array
    {
        $raw = (array) SettingService::get(self::KEY, []);
        return [
            'enabled'     => !empty($raw['enabled']),
            'app_id'      => trim((string) ($raw['app_id'] ?? '')),
            'app_secret'  => trim((string) ($raw['app_secret'] ?? '')),
            'base_url'    => rtrim(trim((string) ($raw['base_url'] ?? 'https://api.jumdata.com')), '/') ?: 'https://api.jumdata.com',
            'mobile_mode' => (($raw['mobile_mode'] ?? 'last4') === 'full') ? 'full' : 'last4',
        ];
    }

    public static function callbackUrl(): string
    {
        $site = rtrim((string) SettingService::get('site_url', ''), '/');
        return $site === '' ? '' : $site . '/callback/logistics/jumdata';
    }

    /** 回调地址必须是公网地址，否则聚美订阅成功也收不到推送 */
    public static function isPublicCallbackUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || $host === 'localhost' || $host === '127.0.0.1' || $host === '0.0.0.0' || $host === '::1') {
            return false;
        }
        if (preg_match('/^(10\.|192\.168\.|169\.254\.|127\.)/', $host)) {
            return false;
        }
        if (preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $host)) {
            return false;
        }
        return str_starts_with($url, 'http://') || str_starts_with($url, 'https://');
    }

    /** 给列表行附加订阅状态字段 */
    public static function decorate(?array $row): array
    {
        if (!$row) {
            return [];
        }
        $main = strtoupper(trim((string) ($row['logistics_status'] ?? '')));
        $sub  = strtoupper(trim((string) ($row['sub_status'] ?? '')));
        $status = (int) ($row['status'] ?? 0);
        $label = self::statusLabel($main, $sub, (string) ($row['logistics_status_desc'] ?? ''));
        if ($label === '') {
            $label = match ($status) {
                self::STATUS_FAILED => '订阅失败',
                self::STATUS_SUBSCRIBED, self::STATUS_DONE => '已订阅',
                self::STATUS_CALLBACK_ONLY => '物流更新',
                default => '待订阅',
            };
        }
        $row['statusText'] = $label;
        $row['statusColor'] = self::statusColor($main, $status);
        $row['updatedAt'] = (string) ($row['last_callback_at'] ?: $row['last_event_at'] ?: $row['subscribed_at'] ?: '');
        $row['details'] = is_string($row['details'] ?? null)
            ? (json_decode((string) $row['details'], true) ?: [])
            : (is_array($row['details'] ?? null) ? $row['details'] : []);
        return $row;
    }

    /** 批量取运单订阅状态 */
    public static function mapByExpressNos(array $expressNos): array
    {
        $nos = array_values(array_unique(array_filter(array_map(
            static fn ($v) => trim((string) $v), $expressNos
        ))));
        if ($nos === []) {
            return [];
        }
        try {
            $rows = Db::name('logistics_subscriptions')->whereIn('express_no', $nos)->select()->toArray();
        } catch (\Throwable) {
            // 未执行更新脚本（缺表）时不能拖垮订单列表
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['express_no']] = self::decorate($row);
        }
        return $out;
    }

    /** 填写/变更物流单号后调用；失败只记录，不影响订单主流程 */
    public static function ensureForOrder(int $orderId): array
    {
        $cfg = self::config();
        if (!$cfg['enabled']) {
            return ['ok' => false, 'skipped' => true, 'msg' => '物流订阅未启用'];
        }
        $order = Db::name('orders')
            ->where('id', $orderId)
            ->field('id, order_no, express_no, express_company, receiver_phone')
            ->find();
        if (!$order) {
            return ['ok' => false, 'msg' => '订单不存在'];
        }
        $no = trim((string) ($order['express_no'] ?? ''));
        if ($no === '') {
            return ['ok' => false, 'skipped' => true, 'msg' => '没有物流单号'];
        }
        $existing = self::findByExpressNo($no);
        if ($existing && in_array((int) $existing['status'], [
            self::STATUS_SUBSCRIBED, self::STATUS_DONE, self::STATUS_CALLBACK_ONLY,
        ], true)) {
            return ['ok' => true, 'skipped' => true, 'msg' => '该运单已订阅'];
        }
        if ($existing && (int) $existing['status'] === self::STATUS_FAILED) {
            // 失败后 10 分钟内不重试（避免反复消耗接口）；超过后可重试，
            // 便于修正站点域名/密钥后重新触发订阅
            $lastTry = strtotime((string) ($existing['updated_at'] ?? ''));
            if ($lastTry && $lastTry > time() - 600) {
                return ['ok' => false, 'skipped' => true, 'msg' => (string) ($existing['error_msg'] ?: '订阅失败')];
            }
        }
        if ($cfg['app_id'] === '' || $cfg['app_secret'] === '') {
            return ['ok' => false, 'msg' => '物流订阅 appId/appSecret 未配置'];
        }
        $callback = self::callbackUrl();
        if (!self::isPublicCallbackUrl($callback)) {
            self::saveFailure($no, $order, '站点域名不是公网地址，无法接收物流回调');
            return ['ok' => false, 'msg' => '站点域名不是公网地址，无法接收物流回调'];
        }

        $lockName = 'esub:' . md5($no);
        if (!self::acquireLock($lockName)) {
            return ['ok' => false, 'skipped' => true, 'msg' => '该运单正在订阅中'];
        }
        try {
            // 先落待订阅行，失败也有迹可查
            if (!$existing) {
                try {
                    Db::name('logistics_subscriptions')->insert([
                        'express_no'      => $no,
                        'express_company' => (string) ($order['express_company'] ?? ''),
                        'status'          => self::STATUS_PENDING,
                        'first_order_id'  => $orderId,
                        'created_at'      => date('Y-m-d H:i:s'),
                        'updated_at'      => date('Y-m-d H:i:s'),
                    ]);
                } catch (\Throwable) {
                    // 并发下可能已被另一个请求插入；继续走锁内查询
                }
            }
            $timestamp = (string) round(microtime(true) * 1000);
            $phone = preg_replace('/\D/', '', (string) ($order['receiver_phone'] ?? ''));
            $mobile = $cfg['mobile_mode'] === 'full'
                ? $phone
                : ($phone !== '' ? substr($phone, -4) : '');
            $params = [
                'appId'       => $cfg['app_id'],
                'timestamp'   => $timestamp,
                'sign'        => hash('sha256', $cfg['app_id'] . $cfg['app_secret'] . $timestamp),
                'productCode' => 'express_subscribe',
                'number'      => $no,
                'callBackUrl' => $callback,
            ];
            if ($mobile !== '') {
                $params['mobile'] = $mobile;
            }
            $res = HttpClient::postForm($cfg['base_url'] . '/express/logistics/subscribe', $params, 8);
            $json = json_decode((string) $res['body'], true);
            $code = is_array($json) ? (int) ($json['code'] ?? 0) : 0;
            $msg = is_array($json) ? (string) ($json['msg'] ?? '') : mb_substr((string) $res['body'], 0, 100);
            self::log('subscribe', $no, $params, is_array($json) ? $json : $res['body'], $res['http_code'], (int) $res['cost_ms']);

            if ($code === 200) {
                Db::name('logistics_subscriptions')->where('express_no', $no)->update([
                    'task_no'           => (string) ($json['taskNo'] ?? ''),
                    'status'            => self::STATUS_SUBSCRIBED,
                    'mobile_masked'     => $phone !== '' ? mask_phone($phone) : null,
                    'subscribed_at'     => date('Y-m-d H:i:s'),
                    'error_msg'         => null,
                    'updated_at'        => date('Y-m-d H:i:s'),
                ]);
                return ['ok' => true, 'msg' => '物流轨迹订阅成功'];
            }
            $error = '订阅失败：' . $msg;
            self::saveFailure($no, $order, $error, $mobile);
            return ['ok' => false, 'msg' => $error];
        } catch (ChannelHttpException $e) {
            self::saveFailure($no, $order, '订阅请求失败：' . $e->getMessage());
            return ['ok' => false, 'msg' => '订阅请求失败：' . $e->getMessage()];
        } catch (\Throwable $e) {
            self::saveFailure($no, $order, '订阅异常：' . $e->getMessage());
            Log::error('[logistics_subscribe] ' . $no . ': ' . $e->getMessage());
            return ['ok' => false, 'msg' => '订阅异常：' . $e->getMessage()];
        } finally {
            self::releaseLock($lockName);
        }
    }

    /** 手动查询成功后，把结果写入已存在的订阅缓存 */
    public static function cacheManualQuery(array $order, array $data): void
    {
        $no = trim((string) ($order['express_no'] ?? ''));
        if ($no === '') {
            return;
        }
        $row = self::findByExpressNo($no);
        if (!$row) {
            return;
        }
        $traces = [];
        foreach ((array) ($data['traces'] ?? []) as $t) {
            $time = (string) ($t['time'] ?? $t['ftime'] ?? $t['datetime'] ?? '');
            $context = (string) ($t['context'] ?? $t['status'] ?? $t['desc'] ?? '');
            if ($time !== '' || $context !== '') {
                $traces[] = ['time' => $time, 'context' => $context];
            }
        }
        $update = ['updated_at' => date('Y-m-d H:i:s')];
        $existingDetails = is_string($row['details'] ?? null)
            ? (json_decode((string) $row['details'], true) ?: [])
            : (is_array($row['details'] ?? null) ? $row['details'] : []);
        // 订阅回调的轨迹带状态/子状态，信息更全；只在还没有回调轨迹时用实时查询兜底
        if ($traces !== [] && $existingDetails === []) {
            $update['details'] = json_encode($traces, JSON_UNESCAPED_UNICODE);
            $update['last_event_at'] = date('Y-m-d H:i:s');
        }
        if (!empty($data['company'])) {
            $update['express_company'] = mb_substr((string) $data['company'], 0, 50);
        }
        if (!empty($data['logo'])) {
            $update['logo'] = mb_substr((string) $data['logo'], 0, 255);
        }
        Db::name('logistics_subscriptions')->where('id', (int) $row['id'])->update($update);
    }

    /** 处理聚美回调（已验签后调用） */
    public static function applyCallback(array $payload): array
    {
        $no = trim((string) ($payload['number'] ?? ''));
        if ($no === '') {
            throw new \RuntimeException('缺少运单号');
        }
        $details = [];
        foreach ((array) ($payload['details'] ?? []) as $d) {
            if (!is_array($d)) {
                continue;
            }
            $rawTime = (int) ($d['time'] ?? 0);
            $ts = $rawTime > 100000000000 ? intdiv($rawTime, 1000) : $rawTime;
            $details[] = [
                '_ts'        => $ts,
                'time'       => $ts > 0 ? date('Y-m-d H:i:s', $ts) : '',
                'context'    => (string) ($d['desc'] ?? ''),
                'status'     => (string) ($d['logisticsStatus'] ?? ''),
                'sub_status' => (string) ($d['subLogisticsStatus'] ?? ''),
                'area'       => (string) ($d['areaName'] ?? ''),
            ];
        }
        usort($details, static fn ($a, $b) => ($b['_ts'] ?? 0) <=> ($a['_ts'] ?? 0));
        $latest = $details[0] ?? [];
        foreach ($details as &$d) {
            unset($d['_ts']);
        }
        unset($d);

        $main = strtoupper(trim((string) ($payload['logisticsStatus'] ?? ($latest['status'] ?? ''))));
        $sub  = strtoupper(trim((string) ($payload['subLogisticsStatus'] ?? ($latest['sub_status'] ?? ''))));
        $desc = (string) ($payload['logisticsStatusDesc'] ?? ($latest['context'] ?? ''));
        $label = self::statusLabel($main, $sub, $desc);
        $row = self::findByExpressNo($no);
        $oldSignature = $row
            ? ((string) ($row['logistics_status'] ?? '') . '|' . (string) ($row['sub_status'] ?? '') . '|' . (string) ($row['logistics_status_desc'] ?? ''))
            : '';
        $newSignature = $main . '|' . $sub . '|' . $desc;

        $status = self::STATUS_CALLBACK_ONLY;
        if ($row) {
            $status = (int) $row['status'];
        }
        if (in_array($main, ['SIGN', 'AGENT_SIGN'], true) || $sub === 'RETURN_SIGN') {
            $status = self::STATUS_DONE;
        } elseif (!in_array($status, [self::STATUS_DONE, self::STATUS_CALLBACK_ONLY], true)) {
            // 收到回调即证明轨迹已在跟踪：失败/待订阅状态升级为已订阅；
            // 已签收（DONE）不因迟到的运输类回调回退
            $status = self::STATUS_SUBSCRIBED;
        }

        $update = [
            'express_code'          => mb_substr(strtoupper((string) ($payload['expressCode'] ?? '')), 0, 20) ?: null,
            'status'                => $status,
            'logistics_status'      => $main !== '' ? $main : null,
            'sub_status'            => $sub !== '' ? $sub : null,
            'logistics_status_desc' => $desc !== '' ? mb_substr($desc, 0, 100) : null,
            'details'               => $details !== [] ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
            'callback_count'        => Db::raw('callback_count + 1'),
            'last_callback_at'      => date('Y-m-d H:i:s'),
            'last_event_at'         => $latest['time'] ?? date('Y-m-d H:i:s'),
            'error_msg'             => null,
            'updated_at'            => date('Y-m-d H:i:s'),
        ];
        if ($row) {
            Db::name('logistics_subscriptions')->where('id', (int) $row['id'])->update($update);
        } else {
            $update['express_no'] = $no;
            $update['created_at'] = date('Y-m-d H:i:s');
            $update['callback_count'] = 1;
            Db::name('logistics_subscriptions')->insert($update);
        }

        if ($oldSignature !== $newSignature) {
            $orderIds = Db::name('orders')->where('express_no', $no)->column('id');
            foreach ($orderIds as $oid) {
                OrderService::addEvent((int) $oid, 'express', '物流更新：' . ($label ?: '轨迹已更新'), [
                    'status'     => $main,
                    'sub_status' => $sub,
                    'desc'       => $desc,
                    'time'       => (string) ($latest['time'] ?? ''),
                ], 'logistics');
            }
        }
        return ['ok' => true, 'label' => $label, 'details' => $details];
    }

    public static function findByExpressNo(string $no): ?array
    {
        try {
            $row = Db::name('logistics_subscriptions')->where('express_no', $no)->find();
            return $row ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** 状态标签（异常类优先使用子状态） */
    public static function statusLabel(string $main, string $sub, string $desc = ''): string
    {
        $main = strtoupper(trim($main));
        $sub  = strtoupper(trim($sub));
        if ($main === 'FAILED') {
            return self::SUB_LABELS[$sub] ?? '包裹异常';
        }
        if ($main === 'SIGN' && isset(self::SUB_LABELS[$sub]) && $sub !== 'SIGN') {
            return self::SUB_LABELS[$sub];
        }
        if ($main === 'DELIVERING' && $sub === 'STA_INBOUND') {
            return '已入柜/驿站';
        }
        return self::MAIN_LABELS[$main] ?? self::SUB_LABELS[$sub] ?? $desc;
    }

    public static function statusColor(string $main, int $status = 0): string
    {
        if ($status === self::STATUS_FAILED) {
            return 'red';
        }
        return match (strtoupper($main)) {
            'FAILED'     => 'red',
            'SIGN', 'AGENT_SIGN' => 'green',
            'DELIVERING' => 'orangered',
            'TRANSPORT'  => 'arcoblue',
            'ACCEPT'     => 'cyan',
            'WAIT_ACCEPT'=> 'gray',
            default      => $status === self::STATUS_SUBSCRIBED ? 'arcoblue' : 'gray',
        };
    }

    private static function saveFailure(string $no, array $order, string $msg, string $mobile = ''): void
    {
        $data = [
            'express_no'      => $no,
            'express_company' => (string) ($order['express_company'] ?? ''),
            'status'          => self::STATUS_FAILED,
            'mobile_masked'   => $mobile !== '' ? mask_phone($mobile) : null,
            'error_msg'       => mb_substr($msg, 0, 255),
            'first_order_id'  => (int) ($order['id'] ?? 0) ?: null,
            'updated_at'      => date('Y-m-d H:i:s'),
        ];
        try {
            if (self::findByExpressNo($no)) {
                Db::name('logistics_subscriptions')->where('express_no', $no)->update($data);
            } else {
                $data['created_at'] = date('Y-m-d H:i:s');
                Db::name('logistics_subscriptions')->insert($data);
            }
        } catch (\Throwable $e) {
            Log::error('[logistics_subscribe] saveFailure ' . $no . ': ' . $e->getMessage());
        }
    }

    private static function acquireLock(string $name): bool
    {
        try {
            $rows = Db::query('SELECT GET_LOCK(?, 3) AS l', [$name]);
            return (int) ($rows[0]['l'] ?? 0) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function releaseLock(string $name): void
    {
        try {
            Db::query('SELECT RELEASE_LOCK(?)', [$name]);
        } catch (\Throwable) {
        }
    }

    private static function log(string $api, string $no, array $params, mixed $response, int $httpCode, int $costMs): void
    {
        try {
            $logId = (int) Db::name('channel_logs')->insertGetId([
                'channel_id' => null,
                'direction'  => 1,
                'api_path'   => '/express/logistics/subscribe',
                'request'    => json_encode($params, JSON_UNESCAPED_UNICODE),
                'response'   => json_encode($response, JSON_UNESCAPED_UNICODE),
                'cost_ms'    => $costMs,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            \app\service\ChannelLogDebug::capture($logId, null, '/express/logistics/subscribe', $params, $response);
        } catch (\Throwable) {
            // 日志失败不影响订阅
        }
    }
}
