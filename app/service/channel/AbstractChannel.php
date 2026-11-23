<?php
declare(strict_types=1);

namespace app\service\channel;

use app\service\http\ChannelHttpException;
use app\service\http\HttpClient;
use app\service\storage\PhotoAsset;
use think\facade\Cache;
use think\facade\Db;

/**
 * 渠道适配器基类：出站请求 + 全量日志 + 限频
 *
 * 凭证模型：channels.credentials 存该账户的全部对接参数（JSON）。
 * 每个适配器用 credentialsSchema() 声明自己需要哪些字段，
 * 后台表单按 schema 动态渲染，适配器内用 cred('key') 取值。
 */
abstract class AbstractChannel implements ChannelInterface
{
    /**
     * @param array $credentials 该账户的完整凭证（来自 channels.credentials）
     */
    public function __construct(
        protected readonly int $channelId,
        protected readonly string $code,
        protected readonly array $credentials = [],
    ) {
    }

    /** 渠道账户 ID（channels.id） */
    public function channelId(): int
    {
        return $this->channelId;
    }

    /**
     * 照片提交方式，默认「传 URL」
     *
     * 绝大多数上游接受照片外链，所以默认实现即可；
     * 172 覆盖为 base64、极团覆盖为 multipart。
     */
    public function photoMode(): string
    {
        return 'url';
    }

    /**
     * 单独上传照片，默认不支持
     *
     * 只有提供了「独立照片上传接口」的上游才需要覆盖（如极团 getimg）。
     * 随提单一起传文件的场景也不需要实现本方法。
     */
    public function uploadPhoto(PhotoAsset $photo, string $orderNumber = ''): string
    {
        throw new ChannelHttpException('该渠道不支持单独上传照片');
    }

    /** 读取凭证字段（带默认值） */
    protected function cred(string $key, mixed $default = ''): mixed
    {
        $v = $this->credentials[$key] ?? null;
        return ($v === null || $v === '') ? $default : $v;
    }

    /** 上游接口基础地址（凭证里的 base_url，缺失时用适配器默认值） */
    protected function baseUrl(): string
    {
        return rtrim((string) $this->cred('base_url', static::defaultBaseUrl()), '/');
    }

    /** 各适配器的默认 base_url（凭证未填时兜底） */
    protected static function defaultBaseUrl(): string
    {
        return '';
    }

    /**
     * 统一 POST：自动携带渠道参数由子类拼装，全量请求/响应落 channel_logs
     *
     * @return array{code: int, msg: string, result: mixed} 上游 JSON 信封
     * @throws ChannelHttpException 网络层失败
     */
    protected function post(string $apiPath, array $payload): array
    {
        $logged = ['http_code' => 0, 'body' => '', 'cost_ms' => 0];
        try {
            $logged = HttpClient::postJson($this->baseUrl() . $apiPath, $payload);
        } catch (ChannelHttpException $e) {
            $logged['http_code'] = -1;
            $logged['body']      = $e->getMessage();
            $logged['cost_ms']   = $e->getCostMs();
            $this->logOutbound($apiPath, $payload, $logged);
            throw $e;
        }
        $this->logOutbound($apiPath, $payload, $logged);

        $decoded = json_decode($logged['body'], true);
        if (!is_array($decoded)) {
            throw new ChannelHttpException("上游响应非 JSON: " . mb_substr($logged['body'], 0, 200));
        }
        return $decoded;
    }

    /** 出站日志（失败静默，不影响主流程） */
    protected function logOutbound(string $apiPath, array $payload, array $result): void
    {
        try {
            Db::name('channel_logs')->insert([
                'channel_id' => $this->channelId ?: null,
                'direction'  => 1,
                'api_path'   => $apiPath,
                'request'    => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'response'   => json_encode(['http_code' => $result['http_code'], 'body' => $result['body']], JSON_UNESCAPED_UNICODE),
                'cost_ms'    => $result['cost_ms'] ?: null,
            ]);
        } catch (\Throwable) {
        }
    }

    /**
     * 固定窗口限频（上游 10 次/分钟一类限制）
     *
     * @throws ChannelHttpException 超出限频时抛出，不发起真实请求
     */
    protected function throttle(string $key, int $max, int $windowSeconds): void
    {
        $bucket = 'rl:' . $this->code . ':' . $key . ':' . intdiv(time(), $windowSeconds);
        $count  = (int) Cache::store('file')->get($bucket, 0);
        if ($count >= $max) {
            throw new ChannelHttpException("上游限频：该接口每 {$windowSeconds} 秒最多 {$max} 次，请稍后重试");
        }
        Cache::store('file')->set($bucket, $count + 1, $windowSeconds);
    }
}
