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
    /** @var array 最近一次调用的元信息（不含密钥与正文） */
    private static array $lastMeta = [];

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
            'reasoning_mode' => 'auto',
            'max_tokens'     => 0,
            'h5_enabled'       => false,
            'h5_greeting'      => '告诉我你的预算、主要用途和收货地，我帮你筛 1-3 张合适的卡。',
            'h5_daily_limit'   => 200,
            'h5_ip_daily_limit'=> 30,
            'h5_max_turns'     => 10,
            'h5_max_products'  => 3,
        ];
    }

    /** 最近一次调用的 token / 推理元信息，供后台测试与排障 */
    public static function lastMeta(): array
    {
        return self::$lastMeta;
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
    public static function chat(string $system, string $user, array $options = []): string
    {
        $cfg = self::config();
        if (!self::ready()) {
            throw new RuntimeException('AI 接口未启用，请在「系统设置 → 接口服务 → AI 对话接口」中配置');
        }

        $base   = rtrim(trim((string) $cfg['base_url']), '/');
        $format = $cfg['format'] === 'responses' ? 'responses' : 'chat';
        $url    = $base . ($format === 'responses' ? '/responses' : '/chat/completions');
        $model  = trim((string) $cfg['model']);
        $temperature = max(0.0, min(1.5, (float) ($options['temperature'] ?? 0.8)));

        // 推理模型的思考过程也占用输出 tokens；按模型类型预留预算，避免思考完没有正文
        $reasoningModeRaw = $cfg['reasoning_mode'] ?? 'auto';
        $reasoningMode = is_scalar($reasoningModeRaw) ? (string) $reasoningModeRaw : 'auto';
        if (!in_array($reasoningMode, ['auto', 'standard', 'reasoning'], true)) {
            $reasoningMode = 'auto';
        }
        $budget = match ($reasoningMode) {
            'standard'  => 2000,
            'reasoning' => 16000,
            default     => 8000,
        };
        $configuredRaw = $cfg['max_tokens'] ?? 0;
        $configuredMax = is_scalar($configuredRaw) ? max(0, min(128000, (int) $configuredRaw)) : 0;
        $maxTokens = max(0, min(128000, (int) ($options['max_tokens'] ?? ($configuredMax > 0 ? $configuredMax : $budget))));

        self::$lastMeta = [
            'format'            => $format,
            'model'             => $model,
            'reasoning_mode'    => $reasoningMode,
            'max_tokens'        => $maxTokens,
            'finish_reason'     => '',
            'prompt_tokens'     => 0,
            'completion_tokens' => 0,
            'reasoning_tokens'  => 0,
            'had_reasoning'     => false,
            'content_chars'     => 0,
        ];

        $payload = $format === 'responses'
            ? ['model' => $model, 'instructions' => $system, 'input' => $user]
            : [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
                'temperature' => $temperature,
            ];
        if ($maxTokens > 0) {
            $payload[$format === 'responses' ? 'max_output_tokens' : 'max_tokens'] = $maxTokens;
        }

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

        $meta = $format === 'responses' ? self::responsesMeta($body) : self::chatMeta($body);
        self::$lastMeta = array_merge(self::$lastMeta, $meta);

        $text = $format === 'responses'
            ? self::extractResponsesText($body)
            : self::extractChatText($body);

        $text = trim($text);
        self::$lastMeta['content_chars'] = mb_strlen($text);
        if ($text === '') {
            if (($meta['finish_reason'] ?? '') === 'length') {
                throw new RuntimeException('AI 输出被截断：max_tokens 不足，请提高「最大输出 tokens」');
            }
            if (!empty($meta['had_reasoning'])) {
                throw new RuntimeException('模型只返回了推理过程，未返回正文；请提高「最大输出 tokens」或切换为普通模型');
            }
            throw new RuntimeException('AI 返回内容为空');
        }
        return $text;
    }

    /** 提取 chat/completions 的 token 与推理信息，不读取推理正文 */
    private static function chatMeta(array $body): array
    {
        $choice = is_array($body['choices'][0] ?? null) ? $body['choices'][0] : [];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $usage = is_array($body['usage'] ?? null) ? $body['usage'] : [];
        $details = is_array($usage['completion_tokens_details'] ?? null) ? $usage['completion_tokens_details'] : [];
        $reasoningTokens = (int) ($details['reasoning_tokens'] ?? 0);
        $hadReasoning = $reasoningTokens > 0;
        foreach (['reasoning_content', 'reasoning'] as $key) {
            if (isset($message[$key]) && is_string($message[$key]) && trim($message[$key]) !== '') {
                $hadReasoning = true;
            }
        }
        return [
            'finish_reason'     => (string) ($choice['finish_reason'] ?? ''),
            'prompt_tokens'     => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'reasoning_tokens'  => $reasoningTokens,
            'had_reasoning'     => $hadReasoning,
        ];
    }

    /** 提取 responses 接口的 token 与推理信息 */
    private static function responsesMeta(array $body): array
    {
        $usage = is_array($body['usage'] ?? null) ? $body['usage'] : [];
        $details = is_array($usage['output_tokens_details'] ?? null) ? $usage['output_tokens_details'] : [];
        if ($details === [] && is_array($usage['completion_tokens_details'] ?? null)) {
            $details = $usage['completion_tokens_details'];
        }
        $reasoningTokens = (int) ($details['reasoning_tokens'] ?? 0);
        return [
            'finish_reason'     => (string) ($body['status'] ?? ''),
            'prompt_tokens'     => (int) ($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0),
            'reasoning_tokens'  => $reasoningTokens,
            'had_reasoning'     => $reasoningTokens > 0,
        ];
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
