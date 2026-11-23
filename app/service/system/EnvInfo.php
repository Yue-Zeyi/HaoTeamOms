<?php
declare(strict_types=1);

namespace app\service\system;

use think\facade\Db;

/**
 * 运行环境信息
 *
 * 敏感项（数据库名、绝对路径、内核版本）由控制器按 reveal 参数决定是否输出，
 * 本类只负责采集，不做权限判断——保持单一职责，也方便将来别处复用。
 */
final class EnvInfo
{
    /** 必需扩展：缺了装不起来 */
    public const REQUIRED_EXTENSIONS = [
        'pdo_mysql' => 'MySQL 连接',
        'mbstring'  => '中文字符串处理',
        'openssl'   => '加密 / HTTPS / 支付签名',
        'fileinfo'  => '上传文件类型检测',
        'json'      => '接口数据交换',
    ];

    /** 推荐扩展：缺了功能受限 */
    public const RECOMMENDED_EXTENSIONS = [
        'curl'     => 'HTTP 请求（已改用 Guzzle，仍需 cURL 驱动）',
        'gd'       => '图片处理',
        'zip'      => '压缩包处理',
        'intl'     => '国际化',
        'bcmath'   => '高精度计算',
        'sodium'   => '现代加密（身份证 AES-GCM）',
    ];

    /** PHP 运行环境 */
    public static function php(): array
    {
        return [
            'version'    => PHP_VERSION,
            'sapi'       => PHP_SAPI,
            'timezone'   => date_default_timezone_get(),
            'limits'     => [
                'memory_limit'       => (string) ini_get('memory_limit'),
                'max_execution_time' => (string) ini_get('max_execution_time'),
                'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
                'post_max_size'      => (string) ini_get('post_max_size'),
            ],
        ];
    }

    /** 扩展检测：返回 [已装, 缺失] */
    public static function extensions(): array
    {
        $check = function (array $map): array {
            $ok = [];
            $missing = [];
            foreach ($map as $ext => $desc) {
                // json 在 PHP 8 内置，get_loaded_extensions 有时不含，必须用 extension_loaded
                if (extension_loaded($ext)) {
                    $ok[] = ['name' => $ext, 'desc' => $desc];
                } else {
                    $missing[] = ['name' => $ext, 'desc' => $desc];
                }
            }
            return [$ok, $missing];
        };

        [$reqOk, $reqMissing] = $check(self::REQUIRED_EXTENSIONS);
        [$recOk, $recMissing] = $check(self::RECOMMENDED_EXTENSIONS);

        return [
            'required'      => $reqOk,
            'requiredMissing' => $reqMissing,
            'recommended'   => $recOk,
            'recommendedMissing' => $recMissing,
            'healthy'       => $reqMissing === [],
        ];
    }

    /** MySQL 版本与数据库概况 */
    public static function database(): array
    {
        $out = [
            'version' => '',
            'name'    => '',
            'tables'  => 0,
            'size'    => 0,
            'sizeText' => '-',
            'charset' => '',
        ];

        try {
            $out['version'] = (string) Db::query('SELECT VERSION() AS v')[0]['v'];
        } catch (\Throwable) {
        }

        try {
            $row = Db::query(
                'SELECT DATABASE() AS db, COUNT(*) AS t,
                        COALESCE(SUM(data_length + index_length), 0) AS s
                 FROM information_schema.TABLES
                 WHERE table_schema = DATABASE()'
            )[0] ?? [];
            $out['name'] = (string) ($row['db'] ?? '');
            $out['tables'] = (int) ($row['t'] ?? 0);
            $out['size'] = (int) ($row['s'] ?? 0);
            $out['sizeText'] = ServerInfo::bytes($out['size']);
        } catch (\Throwable) {
        }

        try {
            $charset = Db::query('SELECT @@character_set_database AS c')[0]['c'] ?? '';
            $out['charset'] = (string) $charset;
        } catch (\Throwable) {
        }

        return $out;
    }

    /** Web 服务器（来自 SERVER_SOFTWARE，CLI 下为空） */
    public static function webServer(): string
    {
        $sw = (string) ($_SERVER['SERVER_SOFTWARE'] ?? '');
        if ($sw === '' && PHP_SAPI === 'cli') {
            return 'CLI';
        }
        return $sw !== '' ? $sw : '未知';
    }

    /** 框架版本 */
    public static function framework(): array
    {
        return [
            'name'    => 'ThinkPHP',
            'version' => \think\App::VERSION,
            'phpMin'  => '8.0',
        ];
    }

    /** 当前请求的内存占用（不是全站，只是这一个请求） */
    public static function requestMemory(): array
    {
        $used = memory_get_usage(true);
        $peak = memory_get_peak_usage(true);
        $limitRaw = (string) ini_get('memory_limit');
        return [
            'used'      => ServerInfo::bytes($used),
            'peak'      => ServerInfo::bytes($peak),
            'limit'     => $limitRaw,
            'usedBytes' => $used,
        ];
    }
}
