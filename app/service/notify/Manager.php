<?php
declare(strict_types=1);

namespace app\service\notify;

use app\service\notify\channels\Mail;
use app\service\notify\channels\Site;
use app\service\notify\channels\WecomApp;
use app\service\notify\channels\Webhook;
use app\service\SettingService;

/**
 * 通知通道管理器
 *
 * 新增通道只改两处：实现 NotifierInterface + 在 CHANNELS 登记。
 * 前端下拉由 options() 与 configSchema() 动态渲染，无需改动。
 */
final class Manager
{
    /** 通道实例缓存 */
    private static array $instances = [];

    /** 通道清单（顺序即前端展示顺序） */
    public const CHANNELS = [
        'site'      => Site::class,
        'webhook'   => Webhook::class,
        'mail'      => Mail::class,
        'wecom_app' => WecomApp::class,
    ];

    /** 通道 → 展示名 */
    public const LABELS = [
        'site'      => '站内信',
        'webhook'   => 'Webhook',
        'mail'      => '邮件',
        'wecom_app' => '企业微信',
    ];

    /** 取通道实例 */
    public static function channel(string $code): ?NotifierInterface
    {
        if (isset(self::$instances[$code])) {
            return self::$instances[$code];
        }
        $class = self::CHANNELS[$code] ?? null;
        if ($class === null) {
            return null;
        }
        return self::$instances[$code] = new $class();
    }

    /** 通道下拉（前端用） */
    public static function options(bool $onlyAvailable = false): array
    {
        $out = [];
        foreach (self::LABELS as $code => $label) {
            $available = self::channelAvailable($code);
            if ($onlyAvailable && !$available) {
                continue;
            }
            $ch = self::channel($code);
            $out[] = [
                'value'     => $code,
                'label'     => $label,
                'ready'     => $ch ? $ch->ready() : false,
                'available' => $available,
            ];
        }
        return $out;
    }

    /** 系统是否允许员工使用某事件 */
    public static function eventAvailable(string $event): bool
    {
        $avail = self::config()['availability']['events'] ?? [];
        return (bool) ($avail[$event] ?? true);
    }

    /** 系统是否允许员工使用某通道 */
    public static function channelAvailable(string $channel): bool
    {
        $avail = self::config()['availability']['channels'] ?? [];
        return (bool) ($avail[$channel] ?? true);
    }

    /** 全局通知配置 */
    public static function config(): array
    {
        $cfg = SettingService::get('notify_config', []);
        if (!is_array($cfg) || $cfg === []) {
            $cfg = [];
        }
        $merged = array_replace_recursive(self::defaults(), $cfg);

        // 通道列表按 id 去重，避免前端重复提交产生脏数据
        $webhooks = [];
        $seen = [];
        foreach ((array) ($merged['channels']['webhook'] ?? []) as $w) {
            if (!is_array($w)) {
                continue;
            }
            $id = trim((string) ($w['id'] ?? ''));
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $webhooks[] = [
                'id'      => $id,
                'name'    => mb_substr(trim((string) ($w['name'] ?? '')), 0, 40) ?: '未命名',
                'url'     => trim((string) ($w['url'] ?? '')),
                'format'  => isset(Webhook::FORMATS[(string) ($w['format'] ?? '')])
                    ? (string) $w['format'] : 'wecom',
                'secret'  => (string) ($w['secret'] ?? ''),
                'shared'  => (bool) ($w['shared'] ?? true),
                'enabled' => (bool) ($w['enabled'] ?? true),
            ];
        }
        $merged['channels']['webhook'] = $webhooks;

        // 邮件配置只保留白名单字段：旧版本存过 to/shared（收件人已改为按用户配置），
        // array_replace_recursive 会把它们带出来，必须显式裁剪
        $mailRow = is_array($merged['channels']['mail'] ?? null) ? $merged['channels']['mail'] : [];
        $merged['channels']['mail'] = [
            'enabled'   => (bool) ($mailRow['enabled'] ?? false),
            'host'      => (string) ($mailRow['host'] ?? ''),
            'port'      => (int) ($mailRow['port'] ?? 465),
            'secure'    => in_array(($mailRow['secure'] ?? 'ssl'), ['ssl', 'tls', 'none'], true)
                ? (string) $mailRow['secure'] : 'ssl',
            'username'  => (string) ($mailRow['username'] ?? ''),
            'password'  => (string) ($mailRow['password'] ?? ''),
            'from_name' => (string) ($mailRow['from_name'] ?? ''),
            'timeout'   => max(5, min(60, (int) ($mailRow['timeout'] ?? 15))),
        ];

        // 默认订阅：只保留目录里存在的事件，缺失的用 Event::defaults() 补
        // 通道既可以是固定通道，也可以是具体 webhook 目标 id；只按 LABELS 过滤会把群机器人勾选吃掉
        $webhookIds = array_column($webhooks, 'id');
        $eventDefaults = Event::defaults();
        $outDefaults = [];
        foreach (Event::CATALOG as $code => $meta) {
            $row = $merged['defaults'][$code] ?? [];
            $channels = array_values(array_unique(array_filter(
                array_map('strval', (array) ($row['channels'] ?? [])),
                fn($c) => isset(self::LABELS[$c]) || in_array($c, $webhookIds, true)
            )));
            $outDefaults[$code] = [
                'enabled' => (bool) ($row['enabled'] ?? $meta['defaultOn']),
                /**
                 * 空数组是有意义的状态：「事件启用但没有通道」= 不发。
                 *
                 * 早期版本这里写成 `$channels !== [] ? $channels : ['site']`，
                 * 导致「取消勾选所有通道」存不住，刷新后又变回站内信。
                 * 只有「配置里完全没有这个事件」时才用 Event::defaults() 兜底。
                 */
                'channels' => array_key_exists($code, (array) ($merged['defaults'] ?? []))
                    ? $channels
                    : (array) ($eventDefaults[$code]['channels'] ?? []),
                'level' => max(1, min(3, (int) ($row['level'] ?? $meta['level']))),
            ];
        }
        $merged['defaults'] = $outDefaults;
        $merged['enabled'] = (bool) ($merged['enabled'] ?? true);

        // 系统可用性：默认全部开启；关闭后员工端不显示，也不会投递
        $availability = is_array($merged['availability'] ?? null) ? $merged['availability'] : [];
        $eventAvail = [];
        foreach (array_keys(Event::CATALOG) as $code) {
            $eventAvail[$code] = (bool) ($availability['events'][$code] ?? true);
        }
        $channelAvail = [];
        foreach (array_keys(self::LABELS) as $code) {
            $channelAvail[$code] = (bool) ($availability['channels'][$code] ?? true);
        }
        $merged['availability'] = ['events' => $eventAvail, 'channels' => $channelAvail];

        return $merged;
    }

    /** 默认配置（全新安装 / 首次读取） */
    public static function defaults(): array
    {
        return [
            'enabled'  => true,
            'channels' => [
                'webhook' => [],
                'mail'    => [
                    // 只配「怎么发」，不配「发给谁」——收件人是每个用户自己的邮箱
                    'enabled'   => false,
                    'host'      => '',
                    'port'      => 465,
                    'secure'    => 'ssl',
                    'username'  => '',
                    'password'  => '',
                    'from_name' => '',
                    'timeout'   => 15,
                ],
            ],
            'defaults' => Event::defaults(),
            'availability' => [
                'events'   => array_fill_keys(array_keys(Event::CATALOG), true),
                'channels' => array_fill_keys(array_keys(self::LABELS), true),
            ],
            'reports'  => [],
        ];
    }

    /** 全站是否启用了通知 */
    public static function enabled(): bool
    {
        return (bool) (self::config()['enabled'] ?? false);
    }

    /**
     * 发件人账号（也是 SMTP 登录名）
     *
     * 邮件通道的「发给谁」由每个用户的 admins.notify_email 决定，
     * 这里只提供发件身份。测试邮件需要临时收件人，所以单独留 telegram 参数。
     */
    public static function mailFrom(): string
    {
        $cfg = \app\service\notify\channels\Mail::config();
        return trim((string) ($cfg['username'] ?? ''));
    }

    /**
     * 取可用的 webhook 目标
     *
     * @param bool $sharedOnly true=只要共享通道（普通用户能用的）
     */
    public static function webhookTargets(bool $sharedOnly = false): array
    {
        if (!self::channelAvailable('webhook')) {
            return [];
        }
        $out = [];
        foreach (self::config()['channels']['webhook'] as $w) {
            if (!$w['enabled']) {
                continue;
            }
            if ($sharedOnly && !$w['shared']) {
                continue;
            }
            $out[] = $w;
        }
        return $out;
    }

    /** 按 id 找 webhook 目标 */
    public static function webhookById(string $id): ?array
    {
        foreach (self::config()['channels']['webhook'] as $w) {
            if ($w['id'] === $id) {
                return $w;
            }
        }
        return null;
    }
}
