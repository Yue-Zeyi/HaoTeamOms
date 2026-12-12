<?php
declare(strict_types=1);

namespace app\service\wecom;

use app\service\http\HttpFactory;
use RuntimeException;
use think\facade\Cache;

/**
 * 企业微信 access_token
 *
 * 应用凭证和客户联系凭证各一套，缓存到过期前 2 分钟。
 * 两套 token 的接口域相同（qyapi.weixin.qq.com）。
 */
final class Token
{
    private const API = 'https://qyapi.weixin.qq.com';

    /** @param 'app'|'contacts' $type */
    public static function get(string $type = 'app', bool $force = false): string
    {
        $cfg = Config::all();
        // 新版客户联系不再单独下发 Secret：统一使用自建应用 Secret，
        // 应用需在「客户联系 → 权限配置 → 可调用接口的应用」中配置。
        $secret = (string) $cfg['app_secret'];
        $corpId = $cfg['corp_id'];

        if ($corpId === '' || $secret === '') {
            throw new RuntimeException($type === 'contacts'
                ? '企业微信客户联系未配置：请在「客户联系 → 权限配置 → 可调用接口的应用」配置自建应用'
                : '企业微信 CorpID / AppSecret 未配置');
        }

        $cache = Cache::store('file');
        $key = 'wecom:token:' . md5($corpId . '|' . $type . '|' . $secret);
        if (!$force) {
            $cached = $cache->get($key);
            if (is_array($cached) && !empty($cached['token']) && (int) ($cached['expire'] ?? 0) > time() + 120) {
                return (string) $cached['token'];
            }
        }

        try {
            $resp = HttpFactory::client()->get(self::API . '/cgi-bin/gettoken', [
                'timeout' => 10,
                'query'   => ['corpid' => $corpId, 'corpsecret' => $secret],
            ]);
        } catch (\Throwable $e) {
            throw new RuntimeException('企业微信 access_token 请求失败：' . $e->getMessage());
        }

        $body = json_decode((string) $resp->getBody(), true);
        $token = is_array($body) ? (string) ($body['access_token'] ?? '') : '';
        if ($token === '') {
            $msg = is_array($body) ? (string) ($body['errmsg'] ?? '未知错误') : '返回异常';
            $code = is_array($body) ? (int) ($body['errcode'] ?? -1) : -1;
            throw new RuntimeException("企业微信 access_token 获取失败（{$code}）：{$msg}");
        }

        $expire = time() + max(300, (int) ($body['expires_in'] ?? 7200));
        $cache->set($key, ['token' => $token, 'expire' => $expire], max(300, $expire - time() - 120));
        return $token;
    }

    /** 清除缓存（改密/换应用后调用） */
    public static function flush(): void
    {
        $cache = Cache::store('file');
        $cfg = Config::all();
        foreach (['app', 'contacts'] as $type) {
            $cache->delete('wecom:token:' . md5($cfg['corp_id'] . '|' . $type . '|' . (string) $cfg['app_secret']));
        }
    }
}
