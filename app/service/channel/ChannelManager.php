<?php
declare(strict_types=1);

namespace app\service\channel;

use app\service\channel\gantanhao\GantanhaoChannel;
use app\service\channel\haokeyun\HaokeyunChannel;
use app\service\channel\haomazhijia\HaomazhijiaChannel;
use app\service\channel\haoka172\Haoka172Channel;
use app\service\channel\haoteam\HaoteamChannel;
use app\service\channel\guangmeng\GuangmengChannel;
use app\service\channel\haoyi\HaoyiChannel;
use app\service\channel\jituan\JituanChannel;
use app\service\channel\kaye\KayeChannel;
use app\service\channel\tianhaocheng\TianhaochengChannel;
use app\service\channel\yunhaoka\YunhaokaChannel;
use InvalidArgumentException;
use think\facade\Db;

/**
 * 渠道适配器工厂：按 channels 表记录实例化对应适配器
 * 新增上游：实现 ChannelInterface + 在此注册映射即可，业务层零改动
 */
class ChannelManager
{
    /** 适配器注册表：code → 实现类 */
    private const ADAPTERS = [
        'kaye'      => KayeChannel::class,
        'guangmeng' => GuangmengChannel::class,
        'haoyi'     => HaoyiChannel::class,
        'gantanhao' => GantanhaoChannel::class,
        'haoka172'  => Haoka172Channel::class,
        'jituan'    => JituanChannel::class,
        'yunhaoka'  => YunhaokaChannel::class,
        'tianhaocheng' => TianhaochengChannel::class,
        'haokeyun'  => HaokeyunChannel::class,
        'haomazhijia' => HaomazhijiaChannel::class,
        'haoteam'   => HaoteamChannel::class,
    ];

    public static function isSupported(string $code): bool
    {
        return isset(self::ADAPTERS[$code]);
    }

    /** 支持的适配器代码列表（渠道管理表单用） */
    public static function supportedCodes(): array
    {
        return array_keys(self::ADAPTERS);
    }

    /** 由 channels 表行记录构建适配器实例 */
    public static function make(array $channel): ChannelInterface
    {
        $code = (string) ($channel['code'] ?? '');
        $cls  = self::ADAPTERS[$code] ?? throw new InvalidArgumentException("未知渠道适配器: {$code}");

        return new $cls(
            (int) ($channel['id'] ?? 0),
            $code,
            self::decodeCredentials($channel),
        );
    }

    /** 渠道凭证（channels.credentials JSON，按适配器 schema 存；新数据加密） */
    public static function decodeCredentials(array $channel): array
    {
        $creds = $channel['credentials'] ?? null;
        if (is_string($creds)) {
            $decoded = json_decode($creds, true);
            if (is_array($decoded) && isset($decoded['__enc']) && is_string($decoded['__enc'])) {
                $plain = \app\service\Crypto::decryptString($decoded['__enc']);
                $decoded = $plain !== null ? (json_decode($plain, true) ?: []) : [];
            }
            $creds = is_array($decoded) ? $decoded : [];
        }
        return is_array($creds) ? $creds : [];
    }

    /** 凭证落库：加密成 JSON 包装；密钥缺失时回退明文，保证可用 */
    public static function encodeCredentials(array $creds): string
    {
        $json = json_encode($creds, JSON_UNESCAPED_UNICODE);
        try {
            return json_encode([
                '__enc' => \app\service\Crypto::encryptString($json),
            ], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable) {
            return $json;
        }
    }

    /** 适配器能力清单（未注册返回空数组） */
    public static function capabilitiesOf(string $code): array
    {
        $cls = self::ADAPTERS[$code] ?? null;
        return $cls ? $cls::capabilities() : [];
    }

    /** 按渠道账户 ID 取能力清单 */
    public static function capabilitiesOfChannel(int $channelId): array
    {
        $code = (string) Db::name('channels')->where('id', $channelId)->value('code');
        return $code !== '' ? self::capabilitiesOf($code) : [];
    }

    /** 渠道账户是否具备某项能力（未知能力返回 false） */
    public static function capable(int $channelId, string $capability): bool
    {
        if ($channelId <= 0 || $capability === '') {
            return false;
        }
        $caps = self::capabilitiesOfChannel($channelId);
        return !empty($caps[$capability]);
    }

    public static function schemaOf(string $code): array
    {
        $cls = self::ADAPTERS[$code] ?? null;
        return $cls ? $cls::credentialsSchema() : [];
    }

    /** 全部适配器及其凭证 schema（渠道表单用） */
    public static function adaptersWithSchema(): array
    {
        $out = [];
        foreach (self::ADAPTERS as $code => $cls) {
            $out[] = [
                'code'        => $code,
                'name'        => $cls::adapterName(),
                'description' => $cls::adapterDescription(),
                'credentials' => $cls::credentialsSchema(),
                'capabilities' => $cls::capabilities(),
            ];
        }
        return $out;
    }

    /**
     * 按 schema 校验凭证必填项
     * @return string[] 错误信息列表（空数组表示通过）
     */
    public static function validateCredentials(string $code, array $creds): array
    {
        $errors = [];
        foreach (self::schemaOf($code) as $field) {
            if (empty($field['required'])) {
                continue;
            }
            $val = $creds[$field['key']] ?? null;
            if ($val === null || $val === '' || (is_array($val) && $val === [])) {
                $errors[] = '请填写' . $field['label'];
            }
        }
        return $errors;
    }

    /**
     * 按 schema 过滤凭证键（防止前端塞入无关字段）
     * 空白值用 default 兜底，不写入空串
     */
    public static function normalizeCredentials(string $code, array $creds): array
    {
        $out = [];
        foreach (self::schemaOf($code) as $field) {
            $key = $field['key'];
            $val = $creds[$key] ?? null;
            if ($val === null || $val === '') {
                if (array_key_exists('default', $field) && $field['default'] !== '') {
                    $out[$key] = $field['default'];
                }
                continue;
            }
            $out[$key] = is_string($val) ? trim($val) : $val;
        }
        return $out;
    }

    /** 未填写时会脱敏的敏感字段（编辑时留空表示不修改） */
    public static function secretKeysOf(string $code): array
    {
        $keys = [];
        foreach (self::schemaOf($code) as $field) {
            if (!empty($field['secret'])) {
                $keys[] = $field['key'];
            }
        }
        return $keys;
    }

    /** 按渠道 ID 构建（启用状态校验） */
    public static function makeById(int $channelId): ChannelInterface
    {
        $channel = Db::name('channels')->where('id', $channelId)->where('status', 1)->find()
            ?? throw new InvalidArgumentException("渠道不存在或已停用: #{$channelId}");
        return self::make($channel);
    }

    /**
     * 按渠道代码构建（仅兼容脚本/调试场景）
     *
     * 注意：一个 code 可能有多个账户，此方法只取第一条。
     * 业务代码请用 makeById（订单推送）或 makeByToken（回调）。
     *
     * @deprecated
     */
    public static function makeByCode(string $code): ?ChannelInterface
    {
        if (!self::isSupported($code)) {
            return null;
        }
        $channel = Db::name('channels')->where('code', $code)->where('status', 1)->order('id', 'asc')->find();
        if (!$channel) {
            return null;
        }
        return self::make($channel);
    }

    /**
     * 按回调 token 构建（回调处理用）
     *
     * 一个适配器（code）可对应多个上游账户，每个账户有自己的 api_key 与回调路径。
     * 回调 URL 形如 /callback/channel/{callback_token}/order，用 token 精确定位账户，
     * 再由适配器用自己的 api_key 校验回调合法性。
     */
    public static function makeByToken(string $token): ?ChannelInterface
    {
        if ($token === '') {
            return null;
        }
        // 回调定位账户不要求启用：渠道停用期间已有订单仍可能收到上游回调，
        // 允许更新历史订单；新下单/新推送仍由 makeById 的 status=1 校验拦截
        $channel = Db::name('channels')
            ->where('callback_token', $token)
            ->find();
        if (!$channel || !self::isSupported((string) $channel['code'])) {
            return null;
        }
        return self::make($channel);
    }

    /** 生成唯一回调 token（24 位十六进制，不可猜测） */
    public static function genCallbackToken(): string
    {
        do {
            $token = bin2hex(random_bytes(12));
        } while (Db::name('channels')->where('callback_token', $token)->count() > 0);
        return $token;
    }
}
