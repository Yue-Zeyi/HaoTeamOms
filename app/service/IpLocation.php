<?php
declare(strict_types=1);

namespace app\service;

use app\service\http\HttpFactory;
use think\facade\Cache;
use think\Request;
use Throwable;

/**
 * 基于来访网络 IP 的城市级定位（仅用于 C 端默认收货地推荐）
 *
 * - 只返回省/市名称（与 regions.json 的国标名称一致），不返回 IP
 * - 私有/回环 IP 直接跳过；外部接口超时或失败静默返回 null
 * - 按 IP 缓存 24 小时，避免高频调用外部服务
 */
final class IpLocation
{
    private const CACHE_TTL = 86400;
    private const FAIL_TTL = 600;

    /** 从请求中取一个公网 IP（兼容常见反代头；定位不是鉴权，以可用为先） */
    public static function clientIp(Request $request): string
    {
        $candidates = [];
        foreach (['x-forwarded-for', 'x-real-ip', 'cf-connecting-ip'] as $header) {
            $raw = (string) $request->header($header, '');
            if ($raw !== '') {
                foreach (explode(',', $raw) as $part) {
                    $candidates[] = trim($part);
                }
            }
        }
        $candidates[] = (string) $request->ip();
        foreach ($candidates as $ip) {
            if (self::isPublicIp($ip)) {
                return $ip;
            }
        }
        return '';
    }

    public static function locateRequest(Request $request): ?array
    {
        $ip = self::clientIp($request);
        return $ip === '' ? null : self::locate($ip);
    }

    public static function locate(string $ip): ?array
    {
        if (!self::isPublicIp($ip)) {
            return null;
        }
        $key = 'ip:loc:' . md5($ip);
        $cached = Cache::store('file')->get($key);
        if (is_array($cached)) {
            return ($cached['province'] ?? '') !== '' ? $cached : null;
        }

        $result = self::query($ip);
        if ($result !== null) {
            Cache::store('file')->set($key, $result, self::CACHE_TTL);
            return $result;
        }
        Cache::store('file')->set($key, ['province' => '', 'city' => ''], self::FAIL_TTL);
        return null;
    }

    private static function query(string $ip): ?array
    {
        $loc = self::queryPconline($ip);
        if ($loc !== null) {
            return $loc;
        }
        return self::queryIpApi($ip);
    }

    /** 国内接口（主）：直接返回国标省/市编码，速度快且支持 GBK 中文 */
    private static function queryPconline(string $ip): ?array
    {
        try {
            $resp = HttpFactory::client()->get('https://whois.pconline.com.cn/ipJson.jsp', [
                'query' => ['ip' => $ip, 'json' => 'true'],
                'timeout' => 4,
                'connect_timeout' => 2,
            ]);
            if ($resp->getStatusCode() !== 200) {
                return null;
            }
            $body = trim((string) $resp->getBody());
            if ($body === '') {
                return null;
            }
            if (!mb_check_encoding($body, 'UTF-8')) {
                $body = (string) mb_convert_encoding($body, 'UTF-8', 'GBK');
            }
            $data = json_decode($body, true);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($data) || !empty($data['err'])) {
            return null;
        }
        $pcode = Region::normalize((string) ($data['proCode'] ?? ''));
        if ($pcode === '' || Region::level($pcode) !== 1) {
            return null;
        }
        $provinceName = Region::name($pcode);
        if (in_array($pcode, ['110000', '120000', '310000', '500000'], true)) {
            return ['province' => $provinceName, 'city' => ''];
        }
        $ccode = Region::normalize((string) ($data['cityCode'] ?? ''));
        $cityName = '';
        if ($ccode !== '' && Region::level($ccode) === 2 && Region::parent($ccode) === $pcode) {
            $cityName = Region::name($ccode);
        } elseif (!empty($data['city'])) {
            $cityRaw = trim((string) $data['city']);
            $matched = Region::codeByName($cityRaw, 2, $pcode);
            if ($matched !== '') {
                $cityName = Region::name($matched);
            }
        }
        return ['province' => $provinceName, 'city' => $cityName];
    }

    /** 海外接口（备用） */
    private static function queryIpApi(string $ip): ?array
    {
        try {
            $resp = HttpFactory::client()->get('http://ip-api.com/json/' . rawurlencode($ip), [
                'query' => ['lang' => 'zh-CN', 'fields' => 'status,country,regionName,city'],
                'timeout' => 3,
                'connect_timeout' => 2,
            ]);
            $data = json_decode((string) $resp->getBody(), true);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($data) || ($data['status'] ?? '') !== 'success') {
            return null;
        }
        $country = trim((string) ($data['country'] ?? ''));
        if ($country !== '中国' && stripos($country, 'china') === false) {
            return null;
        }

        $provinceRaw = trim((string) ($data['regionName'] ?? ''));
        $cityRaw = trim((string) ($data['city'] ?? ''));
        if ($provinceRaw === '') {
            return null;
        }

        $pcode = Region::codeByName($provinceRaw, 1);
        if ($pcode === '') {
            $pcode = Region::codeByShortName(Region::shortName($provinceRaw), 1);
        }
        if ($pcode === '') {
            return null;
        }
        $provinceName = Region::name($pcode);
        if (in_array($pcode, ['110000', '120000', '310000', '500000'], true)) {
            return ['province' => $provinceName, 'city' => ''];
        }

        $cityName = '';
        if ($cityRaw !== '') {
            $ccode = Region::codeByName($cityRaw, 2, $pcode);
            if ($ccode === '') {
                $cityShort = Region::shortName($cityRaw);
                foreach (Region::cities($pcode) as $code) {
                    $name = Region::name((string) $code);
                    if ($name === $cityRaw
                        || Region::shortName($name) === $cityShort
                        || str_contains($cityRaw, $name)
                        || str_contains($name, $cityRaw)
                    ) {
                        $ccode = (string) $code;
                        break;
                    }
                }
            }
            if ($ccode !== '') {
                $cityName = Region::name($ccode);
            }
        }

        return ['province' => $provinceName, 'city' => $cityName];
    }

    private static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
