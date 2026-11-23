<?php
declare(strict_types=1);

namespace app\service\notify;

use think\facade\Db;

/**
 * 渠道健康状态机
 *
 * 目的：区分「业务失败」（这单本身有问题）和「渠道故障」（连不通上游 / 凭证失效），
 * 只在后者连续发生时告警，避免正常业务波动造成误报。
 *
 * 判定用「连续失败次数」而不是「时间窗内失败数」：
 *   失败-成功-失败-失败-成功  → 不告警（偶发，正常）
 *   失败-失败-失败            → 告警（连续 3 次，一定有问题）
 *
 * 后者在上游变慢时容易误报（10 分钟内本就有几单业务失败），所以不用。
 *
 * 状态存 settings.notify_channel_health，不建表：
 * 这是「当前状态」不是历史记录，历史在 channel_logs / order_pushes 里都有。
 */
final class ChannelHealth
{
    /** 连续失败多少次触发告警 */
    public const FAIL_THRESHOLD = 3;

    /** 这些错误特征属于「基础设施故障」，不是业务失败 */
    private const INFRA_PATTERNS = [
        'cURL error',
        'Could not resolve host',
        'Connection refused',
        'Connection timed out',
        'Operation timed out',
        'SSL certificate',
        'SSL connect',
        '请求失败',
        '响应非 JSON',
        '上游响应非 JSON',
        'HTTP 5',
    ];

    /**
     * 判断是否属于渠道故障
     *
     * @param string   $error    上游返回的错误文本
     * @param int|null $httpCode HTTP 状态码（0/null 表示连不上）
     */
    public static function isInfraFailure(string $error, ?int $httpCode = null): bool
    {
        // 连不上（无状态码）或 5xx → 一定是故障
        if ($httpCode === null || $httpCode === 0 || $httpCode >= 500) {
            return true;
        }
        // 401/403：凭证失效或权限被改，属于配置故障
        if ($httpCode === 401 || $httpCode === 403) {
            return true;
        }
        foreach (self::INFRA_PATTERNS as $p) {
            if (stripos($error, $p) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * 记录一次推送失败
     *
     * @return bool true=本次触发告警（调用方据此发通知）
     */
    public static function recordFailure(int $channelId, string $error, ?int $httpCode = null): bool
    {
        if ($channelId <= 0) {
            return false;   // 纯本地产品，无渠道
        }
        // 业务失败不计入渠道健康（不是渠道的锅）
        if (!self::isInfraFailure($error, $httpCode)) {
            return false;
        }

        $state = self::state();
        $row = $state[$channelId] ?? [
            'fail_streak' => 0,
            'alerted'     => false,
            'first_fail_at' => '',
            'last_error'  => '',
        ];

        $row['fail_streak'] = (int) $row['fail_streak'] + 1;
        $row['last_error'] = mb_substr($error, 0, 200);
        if ($row['fail_streak'] === 1) {
            $row['first_fail_at'] = date('Y-m-d H:i:s');
        }

        $shouldAlert = false;
        if ($row['fail_streak'] >= self::FAIL_THRESHOLD && empty($row['alerted'])) {
            $row['alerted'] = true;
            $row['alerted_at'] = date('Y-m-d H:i:s');
            $shouldAlert = true;
        }

        $state[$channelId] = $row;
        self::save($state);

        return $shouldAlert;
    }

    /**
     * 记录一次推送成功：清零连续失败计数
     *
     * 故意不发「已恢复」通知——恢复是预期结果，
     * 运营需要知道的是「出故障了」，恢复后看后台状态即可。
     */
    public static function recordSuccess(int $channelId): void
    {
        if ($channelId <= 0) {
            return;
        }
        $state = self::state();
        if (!isset($state[$channelId])) {
            return;
        }
        // 已告警过的要保留「曾经故障」痕迹，只清计数与告警位
        unset($state[$channelId]);
        self::save($state);
    }

    /** 当前处于告警态的渠道 id 列表 */
    public static function alertedChannels(): array
    {
        $out = [];
        foreach (self::state() as $cid => $row) {
            if (!empty($row['alerted'])) {
                $out[] = (int) $cid;
            }
        }
        return $out;
    }

    /** 某渠道的健康状态（后台展示用） */
    public static function statusOf(int $channelId): array
    {
        $row = self::state()[$channelId] ?? null;
        if ($row === null || (int) ($row['fail_streak'] ?? 0) === 0) {
            return ['healthy' => true, 'fail_streak' => 0, 'alerted' => false];
        }
        return [
            'healthy'     => false,
            'fail_streak' => (int) $row['fail_streak'],
            'alerted'     => (bool) ($row['alerted'] ?? false),
            'firstFailAt' => (string) ($row['first_fail_at'] ?? ''),
            'lastError'   => (string) ($row['last_error'] ?? ''),
        ];
    }

    /** 人工重置（故障排除后手动清状态） */
    public static function reset(int $channelId): void
    {
        $state = self::state();
        unset($state[$channelId]);
        self::save($state);
    }

    // ------------------------------------------------------------------

    private static function state(): array
    {
        $raw = Db::name('settings')->where('s_key', 'notify_channel_health')->value('s_value');
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        return is_array($decoded) ? $decoded : [];
    }

    private static function save(array $state): void
    {
        Db::name('settings')->replace(true)->insert([
            's_key'   => 'notify_channel_health',
            's_value' => json_encode($state, JSON_UNESCAPED_UNICODE),
        ]);
    }
}
