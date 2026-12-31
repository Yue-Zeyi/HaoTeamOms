<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\FieldPermission;
use app\service\notify\Dispatch;
use app\service\notify\Event;
use app\service\notify\Manager;
use app\service\notify\NotificationLink;
use app\service\notify\RecipientResolver;
use app\service\notify\Subscription;
use app\service\Rbac;
use app\service\SettingService;
use think\facade\Db;
use think\Request;

/**
 * 消息通知
 *
 * 三组接口：
 *   1. 全局配置（超管）：通道 + 全局默认订阅 + 报表
 *   2. 个人配置（自助）：自己的 webhook + 事件订阅
 *   3. 通知记录：列表 + 详情 + 重发 + 未读
 */
class Notify extends BaseController
{
    /** 员工端只返回系统允许使用的事件 */
    private static function availableEvents(): array
    {
        $groups = Event::groups();
        foreach ($groups as &$group) {
            $group['items'] = array_values(array_filter(
                $group['items'],
                static fn($item) => Manager::eventAvailable((string) $item['value'])
            ));
        }
        unset($group);
        return array_values(array_filter($groups, static fn($group) => $group['items'] !== []));
    }

    // ------------------------------------------------------------------
    // 元数据
    // ------------------------------------------------------------------

    /** GET /admin/notify/meta 事件目录 + 通道 + 格式选项 */
    public function meta()
    {
        return json_ok([
            'events'   => Event::groups(),
            'channels' => Manager::options(),
            'formats'  => array_map(
                fn($k, $v) => ['value' => $k, 'label' => $v],
                array_keys(\app\service\notify\channels\Webhook::FORMATS),
                array_values(\app\service\notify\channels\Webhook::FORMATS)
            ),
        ]);
    }

    // ------------------------------------------------------------------
    // 全局配置
    // ------------------------------------------------------------------

    /** GET /admin/notify/config 全局配置（密钥脱敏） */
    public function config(Request $request)
    {
        if ($deny = Rbac::guard($request, 'notify.admin')) {
            return $deny;
        }

        $cfg = Manager::config();

        // webhook url / secret 脱敏
        foreach ($cfg['channels']['webhook'] as &$w) {
            $w['url'] = RecipientResolver::maskUrl((string) $w['url']);
            $w['url_set'] = true;
            $w['secret_set'] = (string) ($w['secret'] ?? '') !== '';
            unset($w['secret']);
        }
        unset($w);

        // 邮件密码脱敏
        $mail = $cfg['channels']['mail'] ?? [];
        if (!empty($mail['password'])) {
            $mail['password'] = RecipientResolver::maskSecret((string) $mail['password']);
            $mail['password_set'] = true;
        }

        return json_ok([
            'enabled'  => $cfg['enabled'],
            'webhooks' => $cfg['channels']['webhook'],
            'mail'     => $mail,
            'defaults' => $cfg['defaults'],
            'availability' => $cfg['availability'],
        ]);
    }

    /** POST /admin/notify/saveConfig 保存全局配置 */
    public function saveConfig(Request $request)
    {
        if ($deny = Rbac::guard($request, 'notify.admin')) {
            return $deny;
        }

        $in = $request->post();
        $old = Manager::config();

        // ---- webhook 目标 ----
        // 未提交 webhooks 视为「不修改」，不能用空数组把已有目标全删掉
        $webhooks = (array) ($old['channels']['webhook'] ?? []);
        $seen = [];
        if (array_key_exists('webhooks', $in)) {
            $webhooks = [];
            foreach ((array) ($in['webhooks'] ?? []) as $w) {
                if (!is_array($w)) {
                    continue;
                }
                $id = trim((string) ($w['id'] ?? ''));
                if ($id === '' || isset($seen[$id])) {
                    $id = 'w_' . bin2hex(random_bytes(4));
                }
                $seen[$id] = true;

                $url = trim((string) ($w['url'] ?? ''));
                // 传掩码或空 → 保留旧值
                if ($url === '' || str_contains($url, '***')) {
                    $oldUrl = '';
                    foreach ($old['channels']['webhook'] as $ow) {
                        if ($ow['id'] === $id) {
                            $oldUrl = (string) $ow['url'];
                            break;
                        }
                    }
                    $url = $oldUrl;
                }
                if ($url !== '' && !preg_match('#^https?://#i', $url)) {
                    return json_fail(422, 'Webhook 地址需以 http:// 或 https:// 开头');
                }

                // 签名密钥：前端不展示该字段，传空/掩码表示沿用旧值
                $secret = trim((string) ($w['secret'] ?? ''));
                if ($secret === '' || str_contains($secret, '***')) {
                    foreach ($old['channels']['webhook'] as $ow) {
                        if ($ow['id'] === $id) {
                            $secret = (string) ($ow['secret'] ?? '');
                            break;
                        }
                    }
                }

                $webhooks[] = [
                    'id'      => $id,
                    'name'    => mb_substr(trim((string) ($w['name'] ?? '')), 0, 40) ?: '未命名',
                    'url'     => $url,
                    'format'  => isset(\app\service\notify\channels\Webhook::FORMATS[(string) ($w['format'] ?? '')])
                        ? (string) $w['format'] : 'wecom',
                    'secret'  => $secret,
                    'shared'  => (bool) ($w['shared'] ?? true),
                    'enabled' => (bool) ($w['enabled'] ?? true),
                ];
            }
        }

        // ---- 邮件 ----
        // 只存「怎么发」（SMTP 凭证），不存「发给谁」——收件人是每个用户自己的 notify_email
        $oldMail = $old['channels']['mail'] ?? [];
        $mailIn = is_array($in['mail'] ?? null) ? $in['mail'] : null;
        if ($mailIn === null) {
            // 未提交 mail 视为「不修改」，避免加载失败/旧前端把 SMTP 配置清空
            $mail = $oldMail;
        } else {
            $pick = static fn(string $key, mixed $default = null) => array_key_exists($key, $mailIn)
                ? $mailIn[$key] : ($oldMail[$key] ?? $default);
            $password = trim((string) ($mailIn['password'] ?? ''));
            if ($password === '' || str_contains($password, '***')) {
                $password = (string) ($oldMail['password'] ?? '');
            }
            $mail = [
                'enabled'   => (bool) $pick('enabled', false),
                'host'      => trim((string) $pick('host', '')),
                'port'      => max(1, min(65535, (int) $pick('port', 465))),
                'secure'    => in_array((string) $pick('secure', 'ssl'), ['ssl', 'tls', 'none'], true)
                    ? (string) $pick('secure', 'ssl') : 'ssl',
                'username'  => trim((string) $pick('username', '')),
                'password'  => $password,
                'from_name' => mb_substr(trim((string) $pick('from_name', '')), 0, 50),
                'timeout'   => max(5, min(60, (int) $pick('timeout', 15))),
            ];
        }

        // ---- 默认订阅 ----
        // 新版系统设置不再编辑默认订阅；前端不传 defaults 时保留旧值。
        // 通道可能是固定通道（site/mail/wecom_app），也可能是具体 webhook 目标 id。
        if (is_array($in['defaults'] ?? null)) {
            $webhookIds = array_column($webhooks, 'id');
            $defaults = [];
            foreach (Event::CATALOG as $code => $meta) {
                $row = is_array($in['defaults'][$code] ?? null) ? $in['defaults'][$code] : [];
                $channels = array_values(array_unique(array_filter(
                    array_map('strval', (array) ($row['channels'] ?? [])),
                    fn($c) => isset(Manager::LABELS[$c]) || in_array($c, $webhookIds, true)
                )));
                $defaults[$code] = [
                    'enabled'  => (bool) ($row['enabled'] ?? $meta['defaultOn']),
                    'channels' => $channels,
                    'level'    => max(1, min(3, (int) ($row['level'] ?? $meta['level']))),
                ];
            }
        } else {
            $defaults = (array) ($old['defaults'] ?? Event::defaults());
        }

        // ---- 系统可用性 ----
        if (is_array($in['availability'] ?? null)) {
            $inAvail = $in['availability'];
            $oldAvail = (array) ($old['availability'] ?? []);
            $inEvents = is_array($inAvail['events'] ?? null) ? $inAvail['events'] : null;
            $inChannels = is_array($inAvail['channels'] ?? null) ? $inAvail['channels'] : null;
            $availability = ['events' => [], 'channels' => []];
            foreach (Event::CATALOG as $code => $meta) {
                // 未提交的键保留旧值；不能因为前端漏传就把已关闭的事件重新打开
                $availability['events'][$code] = $inEvents !== null && array_key_exists($code, $inEvents)
                    ? (bool) $inEvents[$code]
                    : (bool) ($oldAvail['events'][$code] ?? true);
            }
            foreach (array_keys(Manager::LABELS) as $code) {
                $availability['channels'][$code] = $inChannels !== null && array_key_exists($code, $inChannels)
                    ? (bool) $inChannels[$code]
                    : (bool) ($oldAvail['channels'][$code] ?? true);
            }
        } else {
            // 旧版前端不传 availability：保留现有可用性，不能重置为全开
            $availability = (array) ($old['availability'] ?? Manager::defaults()['availability']);
        }

        $cfg = [
            'enabled'  => array_key_exists('enabled', $in)
                ? (bool) $in['enabled']
                : (bool) ($old['enabled'] ?? true),
            'channels' => ['webhook' => $webhooks, 'mail' => $mail],
            'defaults' => $defaults,
            'availability' => $availability,
            'reports'  => (array) ($old['reports'] ?? []),
        ];

        SettingService::set('notify_config', $cfg);
        return json_ok();
    }

    /** POST /admin/notify/test 测试推送 body: {channel, target_id?} */
    public function test(Request $request)
    {
        if ($deny = Rbac::guard($request, 'notify.admin')) {
            return $deny;
        }

        $channel = (string) $request->post('channel', 'webhook');
        $targetId = (string) $request->post('target_id', '');
        if (!Manager::channelAvailable($channel)) {
            return json_fail(422, '该通道已被管理员关闭');
        }

        $push = new \app\service\notify\Push(
            'test',
            '测试消息',
            "这是一条来自「系统设置 → 消息通知」的测试消息。\n"
            . "收到说明通道配置正确，发送时间：" . date('Y-m-d H:i:s'),
            1,
            null,
            []
        );

        $notifier = Manager::channel($channel);
        if ($notifier === null) {
            return json_fail(422, '未知通道');
        }
        if (!$notifier->ready()) {
            return json_fail(422, '该通道配置不完整，请先填写并保存');
        }

        $target = [];
        if ($channel === 'webhook') {
            $w = Manager::webhookById($targetId);
            if ($w === null) {
                return json_fail(422, '未找到该 Webhook 目标，请先保存');
            }
            $target = $w;
        } elseif ($channel === 'mail') {
            // 测试邮件发给「当前登录人自己的邮箱」，因为邮件收件人是按人配置的
            $me = Db::name('admins')->where('id', (int) $request->adminId)->find();
            $myMail = trim((string) ($me['notify_email'] ?? ''));
            if ($myMail === '') {
                return json_fail(422, '你的账号还没填通知邮箱，请先在「通知设置」里填写');
            }
            $target = ['to' => [$myMail]];
        } elseif ($channel === 'wecom_app') {
            // 测试企微应用消息：发给当前登录人，必须已绑定企微成员
            $me = Db::name('admins')->where('id', (int) $request->adminId)->find();
            $userid = trim((string) ($me['wecom_userid'] ?? ''));
            if ($userid === '' || (int) ($me['wecom_status'] ?? 0) === 2) {
                return json_fail(422, '你的账号还没绑定企业微信成员，请先到「企业微信 → 同步成员 / 绑定账户」绑定');
            }
            $base = \app\service\wecom\Config::siteBase();
            if ($base === '') {
                return json_fail(422, '站点地址未配置，企微消息无法生成跳转链接');
            }
            $target = [
                'admin_id'     => (int) $request->adminId,
                'wecom_userid' => $userid,
                'link'         => NotificationLink::wecomDeepLink($base, '/dashboard/index'),
            ];
        }

        $res = $notifier->send($push, $target);
        if (empty($res['ok'])) {
            return json_fail(422, '发送失败：' . ($res['error'] ?: '未知原因'));
        }
        return json_ok(['msg' => '发送成功']);
    }

    // ------------------------------------------------------------------
    // 个人配置
    // ------------------------------------------------------------------

    /** GET /admin/notify/my 我的通知配置 */
    public function my(Request $request)
    {
        $adminId = (int) $request->adminId;
        $admin = Db::name('admins')->where('id', $adminId)->find();
        if (!$admin) {
            return json_fail(401, '账号不存在');
        }

        $personal = Subscription::personalConfig($admin);
        $global = Manager::config();
        $events = self::availableEvents();
        $webhookAvailable = Manager::channelAvailable('webhook');

        // 每个事件的有效订阅（用于前端展示「默认值是什么」）
        $effective = [];
        foreach (Event::CATALOG as $code => $meta) {
            $effective[$code] = Subscription::forUser($admin, $code);
        }

        return json_ok([
            'use_default'       => (bool) ($personal['use_default'] ?? false),
            'notify_email'      => (string) ($admin['notify_email'] ?? ''),
            // 企微通道可用性：未绑定成员或应用消息未启用时，勾选也不会投递
            'wecom_bound'       => trim((string) ($admin['wecom_userid'] ?? '')) !== ''
                && (int) ($admin['wecom_status'] ?? 0) !== 2,
            'wecom_ready'       => Manager::channelAvailable('wecom_app')
                && (bool) (Manager::channel('wecom_app')?->ready()),
            'webhook_available' => $webhookAvailable,
            'personal_webhooks' => array_map(
                static function (array $w): array {
                    $w['secret_set'] = (string) ($w['secret'] ?? '') !== '';
                    unset($w['secret']);
                    return $w;
                },
                Subscription::personalWebhooks($admin)
            ),
            'shared_webhooks'   => $webhookAvailable ? array_values(array_map(
                static fn($w) => [
                    'id'      => (string) $w['id'],
                    'name'    => (string) $w['name'],
                    'enabled' => (bool) $w['enabled'],
                ],
                array_filter(
                    (array) ($global['channels']['webhook'] ?? []),
                    static fn($w) => !empty($w['shared'])
                )
            )) : [],
            'subscriptions'     => (object) ($personal['subscriptions'] ?? []),
            'effective'         => $effective,
            'global_defaults'   => $global['defaults'],
            'events'            => $events,
            'channels'          => Manager::options(true),
            'formats'           => array_map(
                fn($k, $v) => ['value' => $k, 'label' => $v],
                array_keys(\app\service\notify\channels\Webhook::FORMATS),
                array_values(\app\service\notify\channels\Webhook::FORMATS)
            ),
        ]);
    }

    /** POST /admin/notify/saveMy 保存我的通知配置 */
    public function saveMy(Request $request)
    {
        try {
            $adminId = (int) $request->adminId;
            $cfg = Subscription::savePersonal($adminId, $request->post());
            return json_ok(['config' => $cfg]);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        }
    }

    /** GET /admin/notify/user?id= 超管查看/代配某用户的通知（脱敏） */
    public function user(Request $request)
    {
        if ($deny = Rbac::guard($request, 'notify.admin')) {
            return $deny;
        }
        $id = (int) $request->get('id', 0);
        $admin = Db::name('admins')->where('id', $id)->find();
        if (!$admin) {
            return json_fail(404, '用户不存在');
        }

        $personal = Subscription::personalConfig($admin);
        $effective = [];
        foreach (Event::CATALOG as $code => $meta) {
            $effective[$code] = Subscription::forUser($admin, $code);
        }

        // url 脱敏
        $webhooks = Subscription::personalWebhooks($admin);
        foreach ($webhooks as &$w) {
            $w['url'] = RecipientResolver::maskUrl((string) $w['url']);
            $w['secret_set'] = (string) ($w['secret'] ?? '') !== '';
            unset($w['secret']);
        }
        unset($w);

        return json_ok([
            'use_default'       => (bool) ($personal['use_default'] ?? false),
            'notify_email'      => (string) ($admin['notify_email'] ?? ''),
            'personal_webhooks' => $webhooks,
            'subscriptions'     => (object) ($personal['subscriptions'] ?? []),
            'effective'         => $effective,
            'events'            => self::availableEvents(),
            'channels'          => Manager::options(true),
            'formats'           => array_map(
                fn($k, $v) => ['value' => $k, 'label' => $v],
                array_keys(\app\service\notify\channels\Webhook::FORMATS),
                array_values(\app\service\notify\channels\Webhook::FORMATS)
            ),
        ]);
    }

    /** POST /admin/notify/saveUser 超管代配某用户的通知 */
    public function saveUser(Request $request)
    {
        if ($deny = Rbac::guard($request, 'notify.admin')) {
            return $deny;
        }
        $id = (int) $request->post('admin_id', 0);
        if ($id <= 0 || !Db::name('admins')->where('id', $id)->find()) {
            return json_fail(404, '用户不存在');
        }

        $in = $request->post();
        // 掩码 URL 视为不修改
        $old = Subscription::personalWebhooks(Db::name('admins')->where('id', $id)->find());
        $webhooks = [];
        foreach ((array) ($in['personal_webhooks'] ?? []) as $w) {
            if (!is_array($w)) {
                continue;
            }
            $url = trim((string) ($w['url'] ?? ''));
            $wid = trim((string) ($w['id'] ?? ''));
            if ($url === '' || str_contains($url, '***')) {
                foreach ($old as $ow) {
                    if ($ow['id'] === $wid) {
                        $url = (string) $ow['url'];
                        break;
                    }
                }
            }
            if (!preg_match('#^https?://#i', $url)) {
                continue;
            }
            $webhooks[] = ['url' => $url] + $w;
        }
        $in['personal_webhooks'] = $webhooks;

        try {
            $cfg = Subscription::savePersonal($id, $in);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        }
        return json_ok(['config' => $cfg]);
    }

    // ------------------------------------------------------------------
    // 通知记录
    // ------------------------------------------------------------------

    /** GET /admin/notify/list 通知日志 */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'notify.view')) {
            return $deny;
        }

        $page = max(1, (int) $request->get('page', 1));
        $pageSize = max(1, min(200, (int) $request->get('pageSize', 20)));

        $q = Db::name('notifications');

        if (($v = trim((string) $request->get('event', ''))) !== '') {
            $q->where('event', $v);
        }
        if (($v = (int) $request->get('dispatch', -1)) >= 0) {
            $q->where('dispatch', $v);
        }
        if (($v = trim((string) $request->get('orderNo', ''))) !== '') {
            $q->whereLike('order_no', "%{$v}%");
        }
        if (($v = trim((string) $request->get('keyword', ''))) !== '') {
            $q->where(function ($w) use ($v) {
                $w->whereLike('title', "%{$v}%")->whereOr('order_no', 'like', "%{$v}%");
            });
        }
        $start = trim((string) $request->get('startDate', ''));
        $end = trim((string) $request->get('endDate', ''));
        if ($start !== '') {
            $q->where('created_at', '>=', $start . ' 00:00:00');
        }
        if ($end !== '') {
            $q->where('created_at', '<=', $end . ' 23:59:59');
        }

        $total = (clone $q)->count();
        $rows = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();

        $dispatchTexts = [0 => '待发', 1 => '发送中', 2 => '全部成功', 3 => '部分失败', 4 => '全部失败', 5 => '已忽略'];
        $eventLabels = [];
        foreach (Event::CATALOG as $code => $meta) {
            $eventLabels[$code] = $meta['label'];
        }

        // 批量取投递记录与收件人姓名，避免每条通知各查一次（N+1）
        $notificationIds = array_values(array_filter(array_map(
            static fn ($r) => (int) ($r['id'] ?? 0),
            $rows
        )));
        $deliveryMap = [];
        if ($notificationIds !== []) {
            foreach (Db::name('notification_deliveries')
                ->whereIn('notification_id', $notificationIds)
                ->field('id,notification_id,channel,target,status,attempts,http_code,error_msg,is_read,admin_id')
                ->select()->toArray() as $d) {
                $deliveryMap[(int) $d['notification_id']][] = $d;
            }
        }
        $adminIds = [];
        foreach ($deliveryMap as $deliveries) {
            foreach ($deliveries as $d) {
                $aid = (int) ($d['admin_id'] ?? 0);
                if ($aid > 0) {
                    $adminIds[$aid] = true;
                }
            }
        }
        $names = $adminIds !== []
            ? Db::name('admins')->whereIn('id', array_keys($adminIds))->column('name', 'id')
            : [];

        foreach ($rows as &$r) {
            $r['eventText'] = $eventLabels[$r['event']] ?? $r['event'];
            $r['link'] = NotificationLink::for(
                (string) $r['event'],
                $r['ref_type'] ?? null,
                isset($r['ref_id']) ? (int) $r['ref_id'] : null,
                (string) ($r['order_no'] ?? '')
            );
            $r['dispatchText'] = $dispatchTexts[(int) $r['dispatch']] ?? '-';
            $r['payload'] = is_string($r['payload'] ?? null) ? (json_decode($r['payload'], true) ?: []) : ($r['payload'] ?? []);
            $r['deliveries'] = $deliveryMap[(int) $r['id']] ?? [];
            foreach ($r['deliveries'] as &$d) {
                unset($d['notification_id']);
                $aid = (int) ($d['admin_id'] ?? 0);
                $d['admin_name'] = $aid > 0 ? (string) ($names[$aid] ?? ('#' . $aid)) : '';
            }
            unset($d);
        }
        unset($r);
        FieldPermission::sanitizeOrderPayload($rows, (int) $request->adminId);

        return json_ok([
            'list'  => $rows,
            'total' => $total,
            'stats' => $this->buildStats(),
        ]);
    }

    /** GET /admin/notify/stats 通知统计 */
    public function stats(Request $request)
    {
        if ($deny = Rbac::guard($request, 'notify.view')) {
            return $deny;
        }
        return json_ok($this->buildStats());
    }

    /** POST /admin/notify/retry 重发 body: {delivery_id} */
    public function retry(Request $request)
    {
        if ($deny = Rbac::guard($request, 'notify.admin')) {
            return $deny;
        }
        $id = (int) $request->post('delivery_id', 0);
        if ($id <= 0) {
            return json_fail(422, '缺少 delivery_id');
        }
        $r = Dispatch::retryDelivery($id);
        return $r['ok'] ? json_ok(['msg' => $r['msg']]) : json_fail(422, $r['msg']);
    }

    // ------------------------------------------------------------------
    // 站内信（navbar 铃铛）
    // ------------------------------------------------------------------

    /** GET /admin/notify/unread 未读数 + 最近 10 条 */
    public function unread(Request $request)
    {
        $adminId = (int) $request->adminId;

        $base = fn() => Db::name('notification_deliveries')
            ->where('channel', 'site')
            ->where('admin_id', $adminId);

        $count = (int) $base()->where('is_read', 0)->count();

        $rows = $base()
            ->alias('d')
            ->join('notifications n', 'n.id = d.notification_id')
            ->field('d.id, d.is_read, d.created_at, n.event, n.title, n.content, n.level, n.order_no, n.ref_type, n.ref_id, n.id AS notification_id')
            ->order('d.id', 'desc')
            ->limit(10)
            ->select()->toArray();

        $eventLabels = [];
        foreach (Event::CATALOG as $code => $meta) {
            $eventLabels[$code] = $meta['label'];
        }
        foreach ($rows as &$r) {
            $r['eventText'] = $eventLabels[$r['event']] ?? $r['event'];
            $r['link'] = NotificationLink::for(
                (string) $r['event'],
                $r['ref_type'] ?? null,
                isset($r['ref_id']) ? (int) $r['ref_id'] : null,
                (string) ($r['order_no'] ?? '')
            );
        }
        unset($r);

        return json_ok(['count' => $count, 'list' => $rows]);
    }

    /** POST /admin/notify/read 标记已读 body: {ids:[]} 或 {all:true} */
    public function read(Request $request)
    {
        $adminId = (int) $request->adminId;

        if ((bool) $request->post('all', false)) {
            Db::name('notification_deliveries')
                ->where('channel', 'site')
                ->where('admin_id', $adminId)
                ->where('is_read', 0)
                ->update(['is_read' => 1]);
            return json_ok();
        }

        $ids = (array) $request->post('ids', []);
        $ids = array_values(array_filter(array_map('intval', $ids), fn($i) => $i > 0));
        if ($ids === []) {
            return json_fail(422, '缺少 ids');
        }
        // 只能标记自己的（admin_id 条件不能省，否则可以标记别人的消息）
        Db::name('notification_deliveries')
            ->where('channel', 'site')
            ->where('admin_id', $adminId)
            ->whereIn('id', $ids)
            ->update(['is_read' => 1]);

        return json_ok();
    }

    // ------------------------------------------------------------------

    /** 汇总统计 */
    private function buildStats(): array
    {
        $today = date('Y-m-d 00:00:00');

        return [
            'today'   => (int) Db::name('notifications')->where('created_at', '>=', $today)->count(),
            'ok'      => (int) Db::name('notification_deliveries')->where('status', 1)->count(),
            'failed'  => (int) Db::name('notification_deliveries')->where('status', 2)->count(),
            'pending' => (int) Db::name('notification_deliveries')->where('status', 0)->count(),
        ];
    }
}
