<?php
declare(strict_types=1);

namespace app\service\openapi;

use app\service\Crypto;
use think\facade\Db;
use think\facade\Log;

/**
 * 开放 API 基础服务：权限范围、金额计算、日志脱敏
 */
final class OpenApiHelper
{
    public const SCOPES = [
        'product' => '产品列表/详情',
        'number' => '选号',
        'order' => '提交订单',
        'query' => '订单查询',
        'photo' => '补传照片',
        'balance' => '余额/基础信息',
    ];

    public const ALL_SCOPES = ['product', 'number', 'order', 'photo', 'query', 'balance'];

    public static function scopesOf(array $channel): array
    {
        $raw = $channel['api_scopes'] ?? null;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        $scopes = is_array($raw) ? array_values(array_map('strval', $raw)) : [];
        if ($scopes === []) {
            return ['product', 'number', 'order', 'photo', 'query', 'balance'];
        }
        return array_values(array_intersect($scopes, self::ALL_SCOPES));
    }

    public static function hasScope(array $channel, string $scope): bool
    {
        return in_array($scope, self::scopesOf($channel), true);
    }

    public static function secretOf(array $channel): string
    {
        $cipher = trim((string) ($channel['api_secret_cipher'] ?? ''));
        if ($cipher === '') {
            return '';
        }
        $plain = Crypto::decryptString($cipher);
        return $plain !== null ? $plain : $cipher;
    }

    public static function maskSecret(string $secret): string
    {
        $len = strlen($secret);
        if ($len === 0) return '';
        if ($len <= 8) return str_repeat('*', $len);
        return substr($secret, 0, 4) . str_repeat('*', max(3, $len - 8)) . substr($secret, -4);
    }

    public static function genKey(): string
    {
        do {
            $key = 'ak_' . bin2hex(random_bytes(12));
            $exists = Db::name('open_api_clients')->where('api_key', $key)->count();
        } while ($exists > 0);
        return $key;
    }

    public static function genSecret(): string
    {
        return bin2hex(random_bytes(24));
    }

    public static function logMask(array $data): array
    {
        $drop = [
            'receiver_name', 'receiver_phone', 'receiver_idcard', 'receiver_address',
            'receiver_province', 'receiver_city', 'receiver_district',
            'idcard', 'phone', 'name', 'address', 'photos', 'pcid',
            'api_secret', 'secret', 'password',
        ];
        foreach ($drop as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = '***';
            }
        }
        return $data;
    }

    public static function maskStringJson(string $raw): string
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return mb_substr($raw, 0, 4000);
        }
        $masked = self::logMask($decoded);
        $json = json_encode($masked, JSON_UNESCAPED_UNICODE);
        return $json === false ? '' : mb_substr($json, 0, 4000);
    }

    public static function clientIpMatches(string $ip, string $whitelist): bool
    {
        $items = preg_split('/[\s,]+/', trim($whitelist)) ?: [];
        foreach ($items as $item) {
            $item = trim($item);
            if ($item === '') continue;
            if ($item === $ip) return true;
            if (str_contains($item, '/')) {
                [$subnet, $bits] = explode('/', $item, 2);
                $bits = (int) $bits;
                $ipLong = ip2long($ip);
                $subLong = ip2long($subnet);
                if ($ipLong === false || $subLong === false) continue;
                $mask = $bits === 0 ? 0 : (~((1 << (32 - $bits)) - 1)) & 0xFFFFFFFF;
                if (($ipLong & $mask) === ($subLong & $mask)) return true;
            }
        }
        return false;
    }

    public static function writeLog(array $row): void
    {
        try {
            Db::name('open_api_logs')->insert($row + [
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::error('[openapi] write log failed: ' . $e->getMessage());
        }
    }

    /**
     * 确保开放 API 应用关联的销售渠道存在（自动创建，仅用于订单归因/统计）
     */
    public static function ensureSalesChannel(array $client): array
    {
        $clientId = (int) ($client['id'] ?? 0);
        $channelId = (int) ($client['sales_channel_id'] ?? 0);
        if ($channelId > 0) {
            $sc = Db::name('sales_channels')->where('id', $channelId)->find();
            if ($sc) {
                return $sc;
            }
        }
        $name = mb_substr(trim((string) ($client['name'] ?? '开放API')), 0, 50) ?: '开放API';
        for ($i = 1; $i <= 9999; $i++) {
            $code = 'api' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            if (Db::name('sales_channels')->where('code', $code)->count() === 0) {
                break;
            }
        }
        $now = date('Y-m-d H:i:s');
        $channelId = (int) Db::name('sales_channels')->insertGetId([
            'code'       => $code,
            'name'       => $name,
            'platform'   => '开放API',
            'owner_id'   => null,
            'remark'     => '开放 API 应用自动创建，仅用于订单归因与统计',
            'sort'       => 0,
            'status'     => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($clientId > 0) {
            Db::name('open_api_clients')->where('id', $clientId)->update(['sales_channel_id' => $channelId]);
        }
        $sc = Db::name('sales_channels')->where('id', $channelId)->find();
        return $sc ?: [];
    }

}
