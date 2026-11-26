<?php
declare(strict_types=1);

namespace app\service\system;

/**
 * 版本信息
 *
 * 唯一事实源：项目根目录 version.json。
 * 更新包、安装包、关于系统都读同一个文件，避免 config/app.php 与页面各写一份。
 */
final class VersionService
{
    public static function path(): string
    {
        return root_path() . 'version.json';
    }

    /** @return array{version:string,build:string,channel:string,product:string,applied_at:string,applied_method:string} */
    public static function current(): array
    {
        $default = [
            'version'        => '1.0.0',
            'build'          => '',
            'channel'        => 'stable',
            'product'        => 'HaoTeamOMS',
            'applied_at'     => '',
            'applied_method' => 'package',
        ];
        if (!is_file(self::path())) {
            return $default;
        }
        $data = json_decode((string) @file_get_contents(self::path()), true);
        return is_array($data) ? array_merge($default, $data) : $default;
    }

    public static function version(): string
    {
        return (string) self::current()['version'];
    }

    /** 写入升级后的版本信息（保留 package 中的 build/channel） */
    public static function write(string $version, string $build = '', string $channel = 'stable', string $method = 'update'): void
    {
        $data = self::current();
        $data['version']        = $version;
        $data['build']          = $build !== '' ? $build : date('Ymd');
        $data['channel']        = $channel !== '' ? $channel : 'stable';
        $data['applied_at']     = date('Y-m-d H:i:s');
        $data['applied_method'] = $method;
        @file_put_contents(
            self::path(),
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL,
            LOCK_EX
        );
    }

    /** 语义化版本比较：candidate 是否比 current 新 */
    public static function newerThan(string $candidate, string $current): bool
    {
        return version_compare(self::normalize($candidate), self::normalize($current), '>');
    }

    private static function normalize(string $v): string
    {
        $v = ltrim(trim($v), 'vV');
        $v = explode('-', $v, 2)[0];
        return $v !== '' ? $v : '0.0.0';
    }
}
