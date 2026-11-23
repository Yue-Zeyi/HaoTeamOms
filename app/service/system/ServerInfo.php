<?php
declare(strict_types=1);

namespace app\service\system;

/**
 * 服务器资源采集
 *
 * 兼容三种环境，取不到就返回 null（前端显示「不可用」，不显示 0 误导）：
 *   Linux  → /proc/meminfo、/proc/loadavg
 *   macOS  → sysctl（开发机就是 macOS）
 *   其它   → null
 *
 * ⚠️ 容器 / OpenVZ 老版本里 /proc/meminfo 可能是宿主机数据，数值偏大。
 * 这里不做纠正（无法可靠判断），只在字段上标注来源，让人自己判断。
 */
final class ServerInfo
{
    /** 操作系统描述 */
    public static function os(): array
    {
        return [
            'family' => PHP_OS_FAMILY,                 // Linux / Darwin / Windows
            'name'   => php_uname('s'),
            'release' => php_uname('r'),               // 内核版本（敏感，控制器里按 reveal 决定是否输出）
            'machine' => php_uname('m'),
            'hostname' => gethostname() ?: '',
        ];
    }

    /**
     * 内存
     *
     * @return array{total:int, used:int, available:int, percent:float, source:string}|null
     */
    public static function memory(): ?array
    {
        return PHP_OS_FAMILY === 'Darwin' ? self::memoryMac() : self::memoryLinux();
    }

    private static function memoryLinux(): ?array
    {
        $file = '/proc/meminfo';
        if (!is_readable($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        if (!preg_match('/MemTotal:\s+(\d+)\s*kB/i', $raw, $m1)) {
            return null;
        }
        $total = (int) $m1[1] * 1024;

        // MemAvailable 是内核 3.14+ 才有；老内核退化为 Free+Buffers+Cached
        if (preg_match('/MemAvailable:\s+(\d+)\s*kB/i', $raw, $m2)) {
            $available = (int) $m2[1] * 1024;
        } else {
            $free = preg_match('/MemFree:\s+(\d+)\s*kB/i', $raw, $f) ? (int) $f[1] * 1024 : 0;
            $buf = preg_match('/Buffers:\s+(\d+)\s*kB/i', $raw, $b) ? (int) $b[1] * 1024 : 0;
            $cache = preg_match('/^Cached:\s+(\d+)\s*kB/im', $raw, $c) ? (int) $c[1] * 1024 : 0;
            $available = $free + $buf + $cache;
        }

        $used = max(0, $total - $available);
        return [
            'total'     => $total,
            'used'      => $used,
            'available' => $available,
            'percent'   => $total > 0 ? round($used / $total * 100, 1) : 0.0,
            'source'    => 'proc',
        ];
    }

    /**
     * macOS：sysctl 的 hw.memsize 只能拿总量，没有「已用」的可靠来源
     *
     * 用 vm_stat 算：wired + active + compressed 近似「已用」，
     * 与「活动监视器」的「已使用内存」口径接近但不完全一致。
     */
    private static function memoryMac(): ?array
    {
        $totalRaw = @shell_exec('sysctl -n hw.memsize 2>/dev/null');
        $total = (int) trim((string) $totalRaw);
        if ($total <= 0) {
            return null;
        }

        $vm = @shell_exec('vm_stat 2>/dev/null');
        if (!is_string($vm) || $vm === '') {
            return null;
        }
        // 页大小（vm_stat 首行 "Mach Virtual Memory Statistics: (page size of 16384 bytes)"）
        $pageSize = 4096;
        if (preg_match('/page size of (\d+) bytes/', $vm, $pm)) {
            $pageSize = (int) $pm[1];
        }
        $grab = function (string $key) use ($vm): int {
            return preg_match('/' . preg_quote($key, '/') . ':\s+(\d+)/', $vm, $m)
                ? (int) $m[1] : 0;
        };
        $usedPages = $grab('Pages wired down')
            + $grab('Pages active')
            + $grab('Pages occupied by compressor');
        $used = $usedPages * $pageSize;

        $available = max(0, $total - $used);
        return [
            'total'     => $total,
            'used'      => $used,
            'available' => $available,
            'percent'   => $total > 0 ? round($used / $total * 100, 1) : 0.0,
            'source'    => 'vm_stat',
        ];
    }

    /**
     * 磁盘（按指定目录所在分区）
     *
     * @return array{total:int, used:int, free:int, percent:float}|null
     */
    public static function disk(string $path): ?array
    {
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        if ($total === false || $free === false || $total <= 0) {
            return null;
        }
        $total = (int) $total;
        $free = (int) $free;
        $used = max(0, $total - $free);
        return [
            'total'   => $total,
            'used'    => $used,
            'free'    => $free,
            'percent' => round($used / $total * 100, 1),
        ];
    }

    /** CPU 核数 */
    public static function cpuCores(): ?int
    {
        if (PHP_OS_FAMILY === 'Darwin') {
            $n = (int) trim((string) @shell_exec('sysctl -n hw.ncpu 2>/dev/null'));
            return $n > 0 ? $n : null;
        }
        if (is_readable('/proc/cpuinfo')) {
            $raw = (string) @file_get_contents('/proc/cpuinfo');
            $n = preg_match_all('/^processor\s*:/mi', $raw);
            return $n > 0 ? $n : null;
        }
        return null;
    }

    /**
     * 系统负载（1 / 5 / 15 分钟）
     *
     * @return array{1:float, 5:float, 15:float}|null
     */
    public static function load(): ?array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return null;
        }
        if (function_exists('sys_getloadavg')) {
            $avg = @sys_getloadavg();
            if (is_array($avg) && count($avg) >= 3) {
                return [
                    '1' => round((float) $avg[0], 2),
                    '5' => round((float) $avg[1], 2),
                    '15' => round((float) $avg[2], 2),
                ];
            }
        }
        return null;
    }

    /** 系统已运行时长（秒），取不到返回 null */
    public static function uptime(): ?int
    {
        if (PHP_OS_FAMILY === 'Darwin') {
            // kern.boottime: { sec = 1700000000, usec = 0 } ...
            $raw = (string) @shell_exec('sysctl -n kern.boottime 2>/dev/null');
            if (preg_match('/sec\s*=\s*(\d+)/', $raw, $m)) {
                $up = time() - (int) $m[1];
                return $up > 0 ? $up : null;
            }
            return null;
        }
        if (is_readable('/proc/uptime')) {
            $raw = (string) @file_get_contents('/proc/uptime');
            $parts = explode(' ', trim($raw));
            $up = (int) round((float) ($parts[0] ?? 0));
            return $up > 0 ? $up : null;
        }
        return null;
    }

    /** 字节数格式化（后端统一算好，前端直接展示） */
    public static function bytes(int $b): string
    {
        if ($b < 1024) {
            return $b . ' B';
        }
        if ($b < 1048576) {
            return round($b / 1024, 1) . ' KB';
        }
        if ($b < 1073741824) {
            return round($b / 1048576, 1) . ' MB';
        }
        return round($b / 1073741824, 2) . ' GB';
    }

    /** 秒数 → 「12 天 3 小时」 */
    public static function duration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '-';
        }
        $d = intdiv($seconds, 86400);
        $h = intdiv($seconds % 86400, 3600);
        $m = intdiv($seconds % 3600, 60);
        if ($d > 0) {
            return "{$d} 天 {$h} 小时";
        }
        if ($h > 0) {
            return "{$h} 小时 {$m} 分";
        }
        return "{$m} 分";
    }
}
