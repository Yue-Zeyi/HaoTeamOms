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
    /** 默认：全部能力关闭；子类按实际支持情况覆盖 */
    public static function capabilities(): array
    {
        return [
            ChannelInterface::CAP_CATALOG             => false,
            ChannelInterface::CAP_CATALOG_SKU         => false,
            ChannelInterface::CAP_PRODUCT_SYNC        => false,
            ChannelInterface::CAP_NUMBERS             => false,
            ChannelInterface::CAP_NUMBERS_META        => false,
            ChannelInterface::CAP_SUBMIT              => false,
            ChannelInterface::CAP_SUBMIT_SKU          => false,
            ChannelInterface::CAP_SUBMIT_NUMBER_META  => false,
            ChannelInterface::CAP_SUBMIT_CALLBACK_URL => false,
            ChannelInterface::CAP_CALLBACK_ORDER      => false,
            ChannelInterface::CAP_CALLBACK_PRODUCT    => false,
            ChannelInterface::CAP_QUERY               => false,
            ChannelInterface::CAP_PHOTOS_RESEND       => false,
            ChannelInterface::CAP_PHOTOS_UPLOAD       => false,
            ChannelInterface::CAP_PHOTOS_INLINE       => false,
            'callback_ack'      => 'OK',
            'callback_ping_ack' => '',
            'photos_mode'       => 'url',
            'query_batch'       => 0,
            'extensions'        => [
                'balance' => false, 'blacklist' => false, 'cancel' => false,
                'copywriting' => false, 'sms' => false,
            ],
        ];
    }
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

    /** 查单使用的单号类型：默认我方 api_order_id */
    public function queryKey(): string
    {
        return 'api_order_id';
    }

    /**
     * 同步任务轻量列表模式不拉逐商品详情；默认原样返回即可
     * 需要额外详情/配置的适配器（广梦云/号易）覆盖本方法。
     */
    public function enrichProductForImport(array $raw): array
    {
        return $raw;
    }

    /** 主动查询在售商品编码，默认不支持 */
    public function productCodesOnSale(): array
    {
        throw new ChannelHttpException('该渠道不支持商品状态同步');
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

    /**
     * 上游产品导入筛选（各适配器共用）
     *
     * keyword 匹配产品标题 / 副标题 / 上游编码；operator 匹配标准化运营商。
     * 部分上游没有 operator 字段（如号氪云），从标题里的「移动/联通/电信/广电」兜底识别。
     */
    protected static function matchesProductFilters(array $product, array $filters): bool
    {        $keyword = mb_strtolower(trim((string) ($filters['keyword'] ?? '')));
        if ($keyword !== '') {
            $haystack = mb_strtolower(implode(' ', array_filter([
                (string) ($product['title'] ?? ''),
                (string) ($product['subtitle'] ?? ''),
                (string) ($product['channel_product_code'] ?? ''),
                (string) ($product['location_desc'] ?? ''),
            ], static fn ($v) => trim($v) !== '')));
            if (!str_contains($haystack, $keyword)) {
                return false;
            }
        }

        $operator = strtolower(trim((string) ($filters['operator'] ?? '')));
        if ($operator !== '') {
            $actual = strtolower((string) ($product['operator'] ?? ''));
            if ($actual !== $operator) {
                if ($actual !== '') {
                    return false;
                }
                $labels = ['mobile' => '移动', 'unicom' => '联通', 'telecom' => '电信', 'broadcast' => '广电'];
                $label = $labels[$operator] ?? '';
                if ($label === '') {
                    return false;
                }
                $text = (string) ($product['title'] ?? '') . ' ' . (string) ($product['subtitle'] ?? '');
                if (!str_contains($text, $label)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * 对上游原始商品列表应用 keyword/operator 筛选
     *
     * @param array<int,array> $rows      上游原始行
     * @param array            $filters   包含 keyword/operator
     * @param callable         $normalize 原始行 → 标准化字段（至少含 title/subtitle/channel_product_code/operator）
     */
    protected static function filterProductRows(array $rows, array $filters, callable $normalize): array
    {
        if (trim((string) ($filters['keyword'] ?? '')) === '' && trim((string) ($filters['operator'] ?? '')) === '') {
            return $rows;
        }
        return array_values(array_filter(
            $rows,
            static fn ($raw) => is_array($raw) && self::matchesProductFilters((array) $normalize($raw), $filters)
        ));
    }

    /**
     * 敏感字段脱敏（日志用）
     *
     * 渠道日志会被后台「系统日志 → 上游日志」展示，不能存明文身份证/手机号/凭证。
     */
    public static function maskSensitive(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::maskSensitive($v);
                continue;
            }
            if (!is_string($v) || $v === '') {
                continue;
            }
            $key = strtolower((string) $k);
            // 字符串形式的 JSON 先把内部字段递归脱敏再序列化回去
            $trim = ltrim($v);
            if (($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) && strlen($v) <= 500000) {
                $decoded = json_decode($v, true);
                if (is_array($decoded)) {
                    $data[$k] = json_encode(
                        self::maskSensitive($decoded),
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    );
                    continue;
                }
            }
            // base64 图片 / 证件照相关字段：日志只保留占位符
            if (str_starts_with(strtolower($v), 'data:image')
                || (preg_match('/head_?image|back_?image|front_?image|yzt_?image|custom_?image|face_?url|back_?url|hand_?url|id_?back|zhenren|photo4|^photos?$|^img$|^pic$/i', $key)
                    && (strlen($v) > 500 || preg_match('#^(https?://|/storage/)#i', $v)))
            ) {
                $data[$k] = '[image]';
                continue;
            }
            if (preg_match('/api_?key|apipwd|secret|token|sign|password|app_?id|access_?key|authorization/i', $key)) {
                $data[$k] = '***';
            } elseif (preg_match('/id_?card|id_?num|certid|certno|cus_?idno|idno|^card$|identity/i', $key)
                || preg_match('/^\d{17}[\dXx]$/', $v)
            ) {
                $data[$k] = strlen($v) >= 8 ? substr($v, 0, 4) . str_repeat('*', 10) . substr($v, -4) : '***';
            } elseif (preg_match('/phone|mobile|moblie|^number$|buyer/i', $key)
                || preg_match('/^1[3-9]\d{9}$/', $v)
            ) {
                $data[$k] = strlen($v) >= 7 ? substr($v, 0, 3) . '****' . substr($v, -4) : '***';
            } elseif (str_contains($key, 'address')) {
                $data[$k] = mb_substr($v, 0, 6) . '***';
            } elseif (preg_match('/name|consignee|contact/i', $key)
                && !preg_match('/product|goods|shop|channel|template|file|image|scene|package|plan|company/i', $key)
            ) {
                $data[$k] = mb_substr($v, 0, 1) . str_repeat('*', max(1, mb_strlen($v) - 1));
            }
        }
        return $data;
    }

    /** 出站日志（失败静默，不影响主流程） */
    protected function logOutbound(string $apiPath, array $payload, array $result): void
    {
        try {
            $body = (string) ($result['body'] ?? '');
            $originalBody = $body;
            $bodyLen = strlen($body);
            // 商品目录等接口可能返回 200KB+；日志只保留前 16KB，避免 channel_logs 被撑爆
            if ($bodyLen > 16384) {
                $body = substr($body, 0, 16384) . '...[truncated total=' . $bodyLen . ']';
            }
            // 上游响应同样可能含姓名/手机号/身份证/地址，先按结构脱敏
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $body = json_encode(self::maskSensitive($decoded), JSON_UNESCAPED_UNICODE) ?: $body;
            } else {
                $body = preg_replace('/data:image\/[a-z+]+;base64,[A-Za-z0-9+\/=]+/i', '[image]', $body) ?? $body;
                $body = preg_replace('/1[3-9]\d{9}/', '138****0000', $body) ?? $body;
                $body = preg_replace('/\b\d{17}[\dXx]\b/u', '******************', $body) ?? $body;
            }
            $requestJson = json_encode(self::maskSensitive($payload), JSON_UNESCAPED_UNICODE);
            if (is_string($requestJson) && strlen($requestJson) > 16384) {
                $requestJson = substr($requestJson, 0, 16384) . '...[truncated]';
            }
            $logId = (int) Db::name('channel_logs')->insertGetId([
                'channel_id' => $this->channelId ?: null,
                'direction'  => 1,
                'api_path'   => $apiPath,
                'request'    => $requestJson,
                'response'   => json_encode([
                    'http_code' => $result['http_code'],
                    'body'      => $body,
                    'body_len'  => $bodyLen,
                ], JSON_UNESCAPED_UNICODE),
                'cost_ms'    => $result['cost_ms'] ?: null,
            ]);
            \app\service\ChannelLogDebug::capture(
                $logId,
                $this->channelId ?: null,
                $apiPath,
                $payload,
                ['http_code' => $result['http_code'], 'body' => $originalBody, 'body_len' => $bodyLen]
            );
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
        $bucket = 'rl:ch' . $this->channelId . ':' . $this->code . ':' . $key . ':' . intdiv(time(), $windowSeconds);
        $cache = Cache::store('file');
        // inc 为原子自增，避免先读后写在高并发下突破上游限频；首次创建时补上过期时间
        $count = (int) $cache->inc($bucket, 1);
        if ($count <= 0) {
            $count = (int) $cache->get($bucket, 0) + 1;
            $cache->set($bucket, $count, $windowSeconds);
        } elseif ($count === 1) {
            $cache->set($bucket, 1, $windowSeconds);
        }
        if ($count > $max) {
            throw new ChannelHttpException("上游限频：该接口每 {$windowSeconds} 秒最多 {$max} 次，请稍后重试");
        }
    }
}
