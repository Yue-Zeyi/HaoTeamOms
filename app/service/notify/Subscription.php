<?php
declare(strict_types=1);

namespace app\service\notify;

use think\facade\Db;

/**
 * 订阅解析：三层配置合并
 *
 *   第一层 全局默认（settings.notify_config.defaults）——超管配，新用户继承
 *   第二层 个人覆盖（admins.notify_config.subscriptions）——用户自己配
 *
 * 合并规则：个人配了就用个人的，没配就落到全局默认。
 * use_default=true 时完全忽略个人 subscriptions，直接用全局默认。
 */
final class Subscription
{
    /**
     * 取某用户对某事件的有效订阅
     *
     * @return array{enabled:bool, channels:string[], level:int}
     */
    public static function forUser(array $admin, string $event): array
    {
        // 系统级事件可用性优先：管理员关闭后，员工无论怎么配都不生效
        if (!Manager::eventAvailable($event)) {
            return ['enabled' => false, 'channels' => [], 'level' => Event::levelOf($event)];
        }

        $global = (array) (Manager::config()['defaults'][$event] ?? []);
        $fallback = [
            'enabled'  => (bool) ($global['enabled'] ?? false),
            'channels' => (array) ($global['channels'] ?? []),
            'level'    => (int) ($global['level'] ?? Event::levelOf($event)),
        ];

        $personal = self::personalConfig($admin);
        // 用默认：完全继承全局
        if (!empty($personal['use_default'])) {
            return self::filterAllowed($fallback, $admin);
        }

        $sub = $personal['subscriptions'][$event] ?? null;
        if (!is_array($sub)) {
            return self::filterAllowed($fallback, $admin);
        }

        return self::filterAllowed([
            'enabled'  => (bool) ($sub['enabled'] ?? $fallback['enabled']),
            'channels' => isset($sub['channels']) && is_array($sub['channels'])
                ? array_values(array_unique(array_map('strval', $sub['channels'])))
                : $fallback['channels'],
            'level'    => max(1, min(3, (int) ($sub['level'] ?? $fallback['level']))),
        ], $admin);
    }

    /**
     * 过滤掉该用户没权限使用的通道
     *
     * 关键：共享 webhook 的 shared=false 时只给超管用；
     * 个人 webhook 只属于自己（在 personalConfig 里已隔离）。
     */
    private static function filterAllowed(array $sub, array $admin): array
    {
        $isSuper = (int) ($admin['is_super'] ?? 0) === 1;
        $allowed = [];

        foreach ($sub['channels'] as $ch) {
            if ($ch === 'site') {
                if (Manager::channelAvailable('site')) {
                    $allowed[] = 'site';
                }
                continue;
            }
            if ($ch === 'mail') {
                if (Manager::channelAvailable('mail') && Manager::channel('mail')?->ready()) {
                    $allowed[] = 'mail';
                }
                continue;
            }
            if ($ch === 'wecom_app') {
                // 只有已绑定且状态正常的企微成员才保留该通道
                if (Manager::channelAvailable('wecom_app')
                    && Manager::channel('wecom_app')?->ready()
                    && trim((string) ($admin['wecom_userid'] ?? '')) !== ''
                    && (int) ($admin['wecom_status'] ?? 0) !== 2) {
                    $allowed[] = 'wecom_app';
                }
                continue;
            }
            if (!Manager::channelAvailable('webhook')) {
                continue;
            }
            // webhook：可能是全局共享目标 id，也可能是个人目标 id
            $shared = Manager::webhookById($ch);
            if ($shared !== null) {
                if ($shared['shared'] || $isSuper) {
                    $allowed[] = $ch;
                }
                continue;
            }
            // 个人 webhook
            foreach (self::personalWebhooks($admin) as $pw) {
                if ($pw['id'] === $ch && $pw['enabled']) {
                    $allowed[] = $ch;
                    break;
                }
            }
        }

        $sub['channels'] = array_values(array_unique($allowed));
        return $sub;
    }

    /** 个人通知配置（JSON） */
    public static function personalConfig(array $admin): array
    {
        $raw = $admin['notify_config'] ?? null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        return is_array($raw) ? $raw : [];
    }

    /** 个人 webhook 目标列表 */
    public static function personalWebhooks(array $admin): array
    {
        $cfg = self::personalConfig($admin);
        $out = [];
        foreach ((array) ($cfg['personal_webhooks'] ?? []) as $w) {
            if (!is_array($w)) {
                continue;
            }
            $id = trim((string) ($w['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $out[] = [
                'id'      => $id,
                'name'    => mb_substr(trim((string) ($w['name'] ?? '')), 0, 40) ?: '我的机器人',
                'url'     => trim((string) ($w['url'] ?? '')),
                'format'  => isset(\app\service\notify\channels\Webhook::FORMATS[(string) ($w['format'] ?? '')])
                    ? (string) $w['format'] : 'wecom',
                'secret'  => (string) ($w['secret'] ?? ''),
                'shared'  => false,
                'enabled' => (bool) ($w['enabled'] ?? true),
            ];
        }
        return $out;
    }

    /** 按 id 找个人 webhook */
    public static function personalWebhookById(array $admin, string $id): ?array
    {
        foreach (self::personalWebhooks($admin) as $w) {
            if ($w['id'] === $id) {
                return $w;
            }
        }
        return null;
    }

    /** 保存个人配置（入库前做基本清洗） */
    public static function savePersonal(int $adminId, array $incoming): array
    {
        $oldAdmin = Db::name('admins')->where('id', $adminId)->find();
        $oldPersonal = $oldAdmin ? self::personalConfig($oldAdmin) : [];
        $oldSubs = is_array($oldPersonal['subscriptions'] ?? null) ? $oldPersonal['subscriptions'] : [];
        $useDefault = array_key_exists('use_default', $incoming)
            ? (bool) $incoming['use_default']
            : (bool) ($oldPersonal['use_default'] ?? false);

        // 通知邮箱存在 admins.notify_email（单独列，不进 JSON）
        // 未提交该字段时保留旧邮箱，避免代配接口/旧前端把邮箱清空
        $mail = array_key_exists('notify_email', $incoming)
            ? trim((string) $incoming['notify_email'])
            : trim((string) ($oldAdmin['notify_email'] ?? ''));
        if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('通知邮箱格式不正确');
        }

        $webhooks = [];
        $seen = [];
        $oldSecrets = $oldAdmin ? array_column(self::personalWebhooks($oldAdmin), 'secret', 'id') : [];
        foreach ((array) ($incoming['personal_webhooks'] ?? []) as $w) {
            if (!is_array($w)) {
                continue;
            }
            $url = trim((string) ($w['url'] ?? ''));
            if (!preg_match('#^https?://#i', $url)) {
                continue;
            }
            $id = trim((string) ($w['id'] ?? ''));
            if ($id === '' || isset($seen[$id])) {
                $id = 'pw_' . bin2hex(random_bytes(4));
            }
            $seen[$id] = true;
            $secret = trim((string) ($w['secret'] ?? ''));
            if ($secret === '' || str_contains($secret, '***')) {
                $secret = (string) ($oldSecrets[$id] ?? '');
            }
            $webhooks[] = [
                'id'      => $id,
                'name'    => mb_substr(trim((string) ($w['name'] ?? '')), 0, 40) ?: '我的机器人',
                'url'     => $url,
                'format'  => isset(\app\service\notify\channels\Webhook::FORMATS[(string) ($w['format'] ?? '')])
                    ? (string) $w['format'] : 'wecom',
                'secret'  => $secret,
                'enabled' => (bool) ($w['enabled'] ?? true),
            ];
        }
        if (!array_key_exists('personal_webhooks', $incoming)) {
            $webhooks = (array) ($oldPersonal['personal_webhooks'] ?? []);
        }

        $subs = [];
        foreach ((array) ($incoming['subscriptions'] ?? []) as $event => $row) {
            $event = (string) $event;
            if (!Event::exists($event) || !is_array($row)) {
                continue;
            }
            // 管理员关闭的事件：保留员工原配置，重新开启后自动恢复
            if (!Manager::eventAvailable($event)) {
                if (isset($oldSubs[$event]) && is_array($oldSubs[$event])) {
                    $subs[$event] = $oldSubs[$event];
                }
                continue;
            }
            $channels = array_values(array_unique(array_filter(
                array_map('strval', (array) ($row['channels'] ?? [])),
                static function ($c): bool {
                    if ($c === '') {
                        return false;
                    }
                    if (isset(Manager::LABELS[$c])) {
                        return Manager::channelAvailable($c);
                    }
                    // webhook 目标 id：整个 webhook 通道关闭时一并丢弃
                    return Manager::channelAvailable('webhook');
                }
            )));
            // 管理员关闭的通道：保留员工原来的选择，重新开启后恢复
            $oldRow = isset($oldSubs[$event]) && is_array($oldSubs[$event]) ? $oldSubs[$event] : [];
            foreach ((array) ($oldRow['channels'] ?? []) as $oldCh) {
                $oldCh = trim((string) $oldCh);
                if ($oldCh === '' || in_array($oldCh, $channels, true)) {
                    continue;
                }
                $available = isset(Manager::LABELS[$oldCh])
                    ? Manager::channelAvailable($oldCh)
                    : Manager::channelAvailable('webhook');
                if (!$available) {
                    $channels[] = $oldCh;
                }
            }
            $subs[$event] = [
                'enabled'  => (bool) ($row['enabled'] ?? false),
                'channels' => array_values(array_unique($channels)),
                'level'    => max(1, min(3, (int) ($row['level'] ?? Event::levelOf($event)))),
            ];
        }

        // 前端不会提交被管理员隐藏的事件；把旧配置原样保留，重新开启后恢复
        foreach ($oldSubs as $event => $oldRow) {
            $event = (string) $event;
            if (isset($subs[$event]) || !is_array($oldRow) || !Event::exists($event)) {
                continue;
            }
            if (!Manager::eventAvailable($event)) {
                $subs[$event] = $oldRow;
            }
        }
        if (!array_key_exists('subscriptions', $incoming)) {
            $subs = $oldSubs;
        }

        $cfg = [
            'use_default'       => $useDefault,
            'personal_webhooks' => $webhooks,
            'subscriptions'     => $subs,
        ];

        Db::name('admins')->where('id', $adminId)->update([
            'notify_config' => json_encode($cfg, JSON_UNESCAPED_UNICODE),
            'notify_email'  => $mail === '' ? null : $mail,
        ]);

        return $cfg;
    }
}
