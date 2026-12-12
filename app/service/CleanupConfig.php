<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;

/**
 * 数据清理策略配置
 *
 * 所有保留天数都是后台可配项，不硬编码。
 * 存 settings.cleanup_config。
 */
class CleanupConfig
{
    /** 可清理的数据类型 → 展示名 + 说明 */
    public const TYPES = [
        'channel_logs'  => [
            'label' => '渠道日志',
            'desc'  => '与上游的接口请求/响应原文，排查对接问题用',
            'table' => 'channel_logs',
        ],
        'audit_logs'    => [
            'label' => '操作审计日志',
            'desc'  => '管理员操作记录（追责凭证）。错误级（level=3）永不删除',
            'table' => 'audit_logs',
        ],
        'apizes_logs'   => [
            'label' => 'ApiZes 日志',
            'desc'  => '在网/三要素/短信/物流接口调用记录，涉及扣费对账',
            'table' => 'apizes_logs',
        ],
        'order_events'  => [
            'label' => '订单事件',
            'desc'  => '订单状态变更时间线',
            'table' => 'order_events',
        ],
        'order_pushes'  => [
            'label' => '订单推送记录',
            'desc'  => '每次推送上游的版本记录（含 payload）；每单最新一次永不删除',
            'table' => 'order_pushes',
        ],
        'verify_records'=> [
            'label' => '验证记录',
            'desc'  => '短信验证码与三要素核验记录（含手机号明文，按创建时间清理）',
            'table' => 'verify_records',
        ],
        'cleanup_logs'  => [
            'label' => '清理日志',
            'desc'  => '本模块自身的历史清理记录',
            'table' => 'cleanup_logs',
        ],
        'risk_hits'     => [
            'label' => '风控命中记录',
            'desc'  => '订单被风控规则拦截的记录，用于调阈值与排查误伤',
            'table' => 'risk_hits',
        ],
        'notifications' => [
            'label' => '通知记录',
            'desc'  => '每条事件的通知发件箱，含已读状态与重发明细',
            'table' => 'notifications',
        ],
        'notification_deliveries' => [
            'label' => '通知投递明细',
            'desc'  => '各通道的发送结果与重试记录。建议比通知记录短，避免占用过多空间',
            'table' => 'notification_deliveries',
        ],
        'wecom_events' => [
            'label' => '企业微信回调事件',
            'desc'  => '外部联系人添加/删除等回调原文，用于排查与重放',
            'table' => 'wecom_events',
        ],
        'wecom_messages' => [
            'label' => '企业微信应用消息',
            'desc'  => '订单/跟进通知的企微应用消息发送记录',
            'table' => 'wecom_messages',
        ],
    ];

    /** 全部时间/数量项都是可配置的 */
    public static function defaults(): array
    {
        $policies = [];
        // 企微配置里的保留天数作为默认值；后台「数据清理」仍可单独覆盖
        $wecomDays = max(7, min(730, (int) (\app\service\wecom\Config::all()['message_retention_days'] ?? 180)));
        $days = [
            'channel_logs' => 30,
            'audit_logs' => 180,
            'apizes_logs' => 90,
            'order_events' => 365,
            'order_pushes' => 365,
            'verify_records' => 7,
            'cleanup_logs' => 180,
            'risk_hits' => 180,
            'notifications' => 90,
            'notification_deliveries' => 30,
            'wecom_events' => $wecomDays,
            'wecom_messages' => $wecomDays,
        ];
        foreach ($days as $k => $d) {
            $policies[$k] = ['days' => $d, 'enabled' => true];
        }

        return [
            // 定时任务是否允许真正执行（关闭时 data:clean 只做预览）
            'auto_enabled' => false,
            // 单次清理上限（防止一次删太多锁表）
            'batch_limit'  => 500,
            'policies'     => $policies,
            'photo'        => [
                'enabled'          => false,
                'retain_days'      => 90,
                'keep_failed_push' => true,
            ],
            'orphan'       => [
                'enabled' => false,
                // 孤儿文件保护期：只清「修改时间」早于 N 天的文件，
                // 避免刚上传但还没来得及写库的文件被误删
                'retain_days' => 7,
            ],
        ];
    }

    public static function get(): array
    {
        $cfg = SettingService::get('cleanup_config', []);
        if (!is_array($cfg) || $cfg === []) {
            $cfg = [];
        }
        $merged = array_replace_recursive(self::defaults(), $cfg);

        // policies 里的类型可能因版本升级增减，按 TYPES 校正
        $out = [];
        foreach (self::TYPES as $code => $_) {
            $row = $merged['policies'][$code] ?? [];
            $out[$code] = [
                'days'    => max(1, min(3650, (int) ($row['days'] ?? 30))),
                'enabled' => (bool) ($row['enabled'] ?? true),
            ];
        }
        $merged['policies'] = $out;

        $merged['batch_limit'] = max(1, min(10000, (int) $merged['batch_limit']));
        $merged['photo']['retain_days'] = max(1, min(3650, (int) $merged['photo']['retain_days']));
        $merged['orphan']['retain_days'] = max(0, min(365, (int) $merged['orphan']['retain_days']));

        return $merged;
    }

    public static function save(array $incoming): array
    {
        $cfg = self::get();

        $cfg['auto_enabled'] = (bool) ($incoming['auto_enabled'] ?? $cfg['auto_enabled']);
        $cfg['batch_limit']  = max(1, min(10000, (int) ($incoming['batch_limit'] ?? $cfg['batch_limit'])));

        foreach (($incoming['policies'] ?? []) as $code => $row) {
            if (!isset(self::TYPES[$code]) || !is_array($row)) continue;
            if (isset($row['days'])) {
                $cfg['policies'][$code]['days'] = max(1, min(3650, (int) $row['days']));
            }
            if (isset($row['enabled'])) {
                $cfg['policies'][$code]['enabled'] = (bool) $row['enabled'];
            }
        }

        if (isset($incoming['photo']) && is_array($incoming['photo'])) {
            $p = $incoming['photo'];
            if (isset($p['enabled'])) $cfg['photo']['enabled'] = (bool) $p['enabled'];
            if (isset($p['retain_days'])) $cfg['photo']['retain_days'] = max(1, min(3650, (int) $p['retain_days']));
            if (isset($p['keep_failed_push'])) $cfg['photo']['keep_failed_push'] = (bool) $p['keep_failed_push'];
        }

        if (isset($incoming['orphan']) && is_array($incoming['orphan'])) {
            $o = $incoming['orphan'];
            if (isset($o['enabled'])) $cfg['orphan']['enabled'] = (bool) $o['enabled'];
            if (isset($o['retain_days'])) $cfg['orphan']['retain_days'] = max(0, min(365, (int) $o['retain_days']));
        }

        SettingService::set('cleanup_config', $cfg);
        return $cfg;
    }

    /**
     * 各类数据的「可清理条数」预估
     *
     * @return array<string, array{label:string, desc:string, days:int, enabled:bool, count:int}>
     */
    public static function stats(): array
    {
        $cfg = self::get();
        $out = [];

        foreach (self::TYPES as $code => $meta) {
            $row = $cfg['policies'][$code];
            $out[$code] = [
                'label'   => $meta['label'],
                'desc'    => $meta['desc'],
                'days'    => $row['days'],
                'enabled' => $row['enabled'],
                'count'   => self::countExpired($code, $row['days']),
                'total'   => (int) Db::name($meta['table'])->count(),
            ];
        }

        return $out;
    }

    /** 某类型超过保留期的条数（与清理逻辑口径一致） */
    public static function countExpired(string $code, int $days): int
    {
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));

        return match ($code) {
            // 错误级审计永不删
            'audit_logs' => (int) Db::name('audit_logs')
                ->where('created_at', '<', $cutoff)
                ->where('level', '<>', 3)
                ->count(),
            // 每单最新一次推送必须保留
            'order_pushes' => (int) Db::name('order_pushes')
                ->where('created_at', '<', $cutoff)
                ->whereRaw('id NOT IN (SELECT MAX(id) FROM (SELECT MAX(id) AS id FROM `order_pushes` GROUP BY order_id) t)')
                ->count(),
            default => (int) Db::name(self::TYPES[$code]['table'])
                ->where('created_at', '<', $cutoff)
                ->count(),
        };
    }
}
