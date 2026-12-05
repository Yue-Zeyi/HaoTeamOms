<?php
declare(strict_types=1);

namespace app\service;

use app\service\http\HttpFactory;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * OpenAI 兼容的 AI 文案客户端
 *
 * 支持两种接口形态：
 * - chat:      POST {base_url}/chat/completions   （主流中转/兼容服务）
 * - responses: POST {base_url}/responses          （OpenAI Responses API）
 *
 * 配置存 settings.ai_config，密钥按敏感字段脱敏/留空不修改。
 */
class AiClient
{
    /** 默认配置（与后台表单字段一致） */
    public static function defaults(): array
    {
        return [
            'enabled'  => false,
            'base_url' => '',
            'api_key'  => '',
            'model'    => '',
            'format'   => 'chat',
            'timeout'  => 30,
        ];
    }

    public static function config(): array
    {
        $cfg = SettingService::get('ai_config', []);
        return array_merge(self::defaults(), is_array($cfg) ? $cfg : []);
    }

    /** 是否已启用且必填项齐全 */
    public static function ready(): bool
    {
        $c = self::config();
        return !empty($c['enabled'])
            && trim((string) $c['base_url']) !== ''
            && trim((string) $c['api_key']) !== ''
            && trim((string) $c['model']) !== '';
    }

    /**
     * 发起一次对话，返回纯文本
     *
     * @throws RuntimeException 未配置 / 网络失败 / 上游返回错误
     */
    public static function chat(string $system, string $user): string
    {
        $cfg = self::config();
        if (!self::ready()) {
            throw new RuntimeException('AI 接口未启用，请在「系统设置 → 接口服务 → AI 对话接口」中配置');
        }

        $base   = rtrim(trim((string) $cfg['base_url']), '/');
        $format = $cfg['format'] === 'responses' ? 'responses' : 'chat';
        $url    = $base . ($format === 'responses' ? '/responses' : '/chat/completions');
        $model  = trim((string) $cfg['model']);

        $payload = $format === 'responses'
            ? ['model' => $model, 'instructions' => $system, 'input' => $user]
            : [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
                'temperature' => 0.8,
            ];

        try {
            \app\service\http\UrlGuard::assert($url);
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('AI 接口地址不安全：' . $e->getMessage());
        }

        try {
            $resp = HttpFactory::client()->post($url, [
                'timeout' => max(5, (int) $cfg['timeout']),
                'json'    => $payload,
                'headers' => [
                    'Authorization' => 'Bearer ' . trim((string) $cfg['api_key']),
                    'Accept'        => 'application/json',
                ],
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('AI 接口请求失败：' . $e->getMessage());
        }

        $body = json_decode((string) $resp->getBody(), true);
        if (!is_array($body)) {
            throw new RuntimeException('AI 接口返回不是合法 JSON（HTTP ' . $resp->getStatusCode() . '）');
        }

        if ($resp->getStatusCode() >= 400) {
            $msg = $body['error']['message'] ?? $body['message'] ?? ('HTTP ' . $resp->getStatusCode());
            throw new RuntimeException('AI 接口返回错误：' . (string) $msg);
        }

        $text = $format === 'responses'
            ? self::extractResponsesText($body)
            : self::extractChatText($body);

        $text = trim($text);
        if ($text === '') {
            throw new RuntimeException('AI 返回内容为空');
        }
        return $text;
    }

    private static function extractChatText(array $body): string
    {
        $content = $body['choices'][0]['message']['content'] ?? '';
        if (is_string($content)) {
            return $content;
        }
        if (is_array($content)) {
            $parts = [];
            foreach ($content as $part) {
                if (is_string($part)) {
                    $parts[] = $part;
                } elseif (is_array($part) && isset($part['text'])) {
                    $parts[] = (string) $part['text'];
                }
            }
            return implode('', $parts);
        }
        return '';
    }

    private static function extractResponsesText(array $body): string
    {
        if (isset($body['output_text']) && is_string($body['output_text'])) {
            return $body['output_text'];
        }
        $parts = [];
        foreach (($body['output'] ?? []) as $item) {
            foreach (($item['content'] ?? []) as $content) {
                if (isset($content['text']) && is_string($content['text'])) {
                    $parts[] = $content['text'];
                }
            }
        }
        return implode('', $parts);
    }
}
