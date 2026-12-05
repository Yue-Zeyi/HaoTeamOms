<?php
declare(strict_types=1);

namespace app\service\http;

use think\facade\Env;

/**
 * 出站 URL 安全校验（SSRF 防护）
 *
 * 只允许 http/https，并拒绝回环、私网、链路本地、保留地址。
 * 如果确实需要访问内网（例如本地开发/自建 Webhook），在 .env 配置：
 *   HTTP_ALLOW_PRIVATE_HOSTS = 127.0.0.1,localhost,internal.example
 */
final class UrlGuard
{
    /** @var array<string,bool> 同一请求内缓存 host 校验结果，避免重复 DNS */
    private static array $hostCache = [];

    public static function assert(string $url): void
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['host'])) {
            throw new \InvalidArgumentException('URL 不合法');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('只允许 http/https 地址');
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));
        if ($host === '') {
            throw new \InvalidArgumentException('URL 不合法');
        }
        if (array_key_exists($host, self::$hostCache)) {
            if (self::$hostCache[$host]) {
                return;
            }
            throw new \InvalidArgumentException('不允许访问本机/内网地址');
        }

        try {
            self::validateHost($host);
            self::$hostCache[$host] = true;
        } catch (\Throwable $e) {
            self::$hostCache[$host] = false;
            throw $e;
        }
    }

    private static function validateHost(string $host): void
    {
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            self::rejectUnlessAllowed($host);
            return;
        }

        $allow = self::allowedHosts();
        if (in_array($host, $allow, true)) {
            return;
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $resolved = @gethostbynamel($host);
            if (is_array($resolved)) {
                $ips = $resolved;
            }
            // gethostbynamel 只返回 IPv4，补一次 AAAA
            if ($ips === []) {
                $records = @dns_get_record($host, DNS_AAAA);
                if (is_array($records)) {
                    foreach ($records as $r) {
                        if (!empty($r['ipv6'])) {
                            $ips[] = (string) $r['ipv6'];
                        }
                    }
                }
            }
        }
        if ($ips === []) {
            throw new \InvalidArgumentException('域名无法解析');
        }

        foreach ($ips as $ip) {
            if (self::isPrivateIp($ip)) {
                throw new \InvalidArgumentException('不允许访问内网地址');
            }
        }
    }

    private static function rejectUnlessAllowed(string $host): void
    {
        $allow = self::allowedHosts();
        if (in_array($host, $allow, true)) {
            return;
        }
        throw new \InvalidArgumentException('不允许访问本机/内网地址');
    }

    /** @return array<int,string> */
    private static function allowedHosts(): array
    {
        $raw = (string) Env::get('http.allow_private_hosts', '');
        if ($raw === '') {
            return [];
        }
        return array_values(array_filter(array_map(
            static fn (string $v): string => strtolower(trim($v)),
            explode(',', $raw)
        )));
    }

    private static function isPrivateIp(string $ip): bool
    {
        // IPv4 映射的 IPv6 先还原
        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $ip = substr($ip, 7);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long === false) {
                return true;
            }
            $ranges = [
                ['0.0.0.0', '0.255.255.255'],
                ['10.0.0.0', '10.255.255.255'],
                ['100.64.0.0', '100.127.255.255'],
                ['127.0.0.0', '127.255.255.255'],
                ['169.254.0.0', '169.254.255.255'],
                ['172.16.0.0', '172.31.255.255'],
                ['192.0.0.0', '192.0.0.255'],
                ['192.0.2.0', '192.0.2.255'],
                ['192.168.0.0', '192.168.255.255'],
                ['198.18.0.0', '198.19.255.255'],
                ['198.51.100.0', '198.51.100.255'],
                ['203.0.113.0', '203.0.113.255'],
                ['224.0.0.0', '239.255.255.255'],
                ['240.0.0.0', '255.255.255.255'],
            ];
            foreach ($ranges as [$start, $end]) {
                if ($long >= ip2long($start) && $long <= ip2long($end)) {
                    return true;
                }
            }
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $ip = strtolower($ip);
            return $ip === '::1'
                || $ip === '::'
                || str_starts_with($ip, 'fc')
                || str_starts_with($ip, 'fd')
                || str_starts_with($ip, 'fe80:')
                || str_starts_with($ip, 'ff');
        }

        return true;
    }
}
