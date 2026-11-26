<?php
declare(strict_types=1);

namespace app\service\http;

use GuzzleHttp\Client;
use think\facade\Env;

/**
 * 全局 Guzzle 客户端工厂
 *
 * 全项目共用一个 Client 实例：
 *   - 连接复用：同一域名的请求走同一 TCP 连接（批量推单/批量查单明显更快）
 *   - 统一超时与 CA 配置，避免各适配器各写一套
 *   - http_errors=false：状态码交给业务判断，不让 Guzzle 抛异常打断流程
 *
 * CA 证书仍读 .env 的 http.cainfo（与旧 HttpClient 一致）。
 */
final class HttpFactory
{
    private static ?Client $client = null;

    public static function client(): Client
    {
        return self::$client ??= new Client([
            'timeout'         => 15,
            'connect_timeout' => 5,
            'verify'          => self::verifyOption(),
            'http_errors'     => false,
            'allow_redirects' => ['max' => 3, 'strict' => false],
            'headers'         => [
                'User-Agent' => 'HaoTeamOMS/1.0 (+php-guzzle)',
            ],
        ]);
    }

    /**
     * 测试用：替换客户端（单测注入 MockHandler）
     */
    public static function swap(?Client $client): void
    {
        self::$client = $client;
    }

    /**
     * CA 校验策略
     *
     * 配置了 http.cainfo 且文件存在 → 用它；
     * 否则交给 Guzzle/系统默认（不要设 false，那会关闭证书校验）
     */
    private static function verifyOption(): string|bool
    {
        $ca = (string) Env::get('http.cainfo', '');
        if ($ca !== '' && is_file($ca)) {
            return $ca;
        }
        return true;
    }
}
