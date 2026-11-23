<?php
declare(strict_types=1);

namespace app\service\notify\channels;

use app\service\http\HttpClient;
use app\service\notify\NotifierInterface;
use app\service\notify\Push;

/**
 * Webhook 通道
 *
 * 四种格式，本质都是 POST JSON，只是消息体结构不同：
 *   raw       原样发我方结构，自建服务用
 *   wecom     企业微信群机器人
 *   dingtalk  钉钉群机器人
 *   feishu    飞书群机器人
 *
 * 成功判定不能只看 HTTP 200：
 *   企业微信 {"errcode":0} / 钉钉 {"errcode":0} / 飞书 {"code":0}
 *   非 0 都算失败（常见是 key 失效、被限流、关键词不匹配）
 */
final class Webhook implements NotifierInterface
{
    /** 支持的格式 → 展示名 */
    public const FORMATS = [
        'wecom'    => '企业微信',
        'dingtalk' => '钉钉',
        'feishu'   => '飞书',
        'raw'      => '自建 Webhook',
    ];

    public function code(): string
    {
        return 'webhook';
    }

    public function label(): string
    {
        return 'Webhook';
    }

    public function ready(): bool
    {
        return true;   // 目标为空时不投递，由调用方判断
    }

    public function send(Push $push, array $target): array
    {
        $url = trim((string) ($target['url'] ?? ''));
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return ['ok' => false, 'http_code' => null, 'response' => '', 'error' => 'Webhook 地址为空或非法'];
        }

        $format = (string) ($target['format'] ?? 'raw');
        $body = $this->buildBody($push, $format);

        try {
            $res = HttpClient::postJson($url, $body, 10);
        } catch (\Throwable $e) {
            return ['ok' => false, 'http_code' => null, 'response' => '', 'error' => $e->getMessage()];
        }

        $httpCode = (int) ($res['http_code'] ?? 0);
        $raw = (string) ($res['body'] ?? '');
        $decoded = json_decode($raw, true);

        // HTTP 层失败
        if ($httpCode < 200 || $httpCode >= 300) {
            return [
                'ok' => false,
                'http_code' => $httpCode,
                'response' => mb_substr($raw, 0, 500),
                'error' => "HTTP {$httpCode}",
            ];
        }

        // 各家业务码
        $bizOk = $this->bizOk($format, $decoded);
        if (!$bizOk) {
            $msg = $this->bizError($format, $decoded) ?: '上游返回失败';
            return [
                'ok' => false,
                'http_code' => $httpCode,
                'response' => mb_substr($raw, 0, 500),
                'error' => mb_substr($msg, 0, 200),
            ];
        }

        return ['ok' => true, 'http_code' => $httpCode, 'response' => mb_substr($raw, 0, 500), 'error' => ''];
    }

    /** 按格式组装消息体 */
    private function buildBody(Push $push, string $format): array
    {
        $title = $push->icon() . ' ' . $push->title;
        $content = $push->content;

        return match ($format) {
            'wecom' => [
                'msgtype' => 'markdown',
                'markdown' => [
                    'content' => $this->toMarkdown($title, $content),
                ],
            ],
            'dingtalk' => [
                'msgtype' => 'markdown',
                'markdown' => [
                    'title' => $title,
                    'text' => $this->toMarkdown($title, $content),
                ],
            ],
            'feishu' => [
                'msg_type' => 'text',
                'content' => ['text' => $title . "\n" . $content],
            ],
            // raw：自建服务，给结构化数据方便程序处理
            default => [
                'event'     => $push->event,
                'level'     => $push->level,
                'title'     => $title,
                'content'   => $content,
                'order_no'  => $push->orderNo,
                'timestamp' => date('Y-m-d H:i:s'),
                'payload'   => $push->payload,
            ],
        };
    }

    /** 标题加粗 + 正文逐行引用，适配 markdown 类机器人 */
    private function toMarkdown(string $title, string $content): string
    {
        $lines = ['**' . $title . '**'];
        foreach (explode("\n", $content) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $lines[] = '> ' . $line;
        }
        return implode("\n", $lines);
    }

    /** 业务成功判定 */
    private function bizOk(string $format, mixed $decoded): bool
    {
        if (!is_array($decoded)) {
            // 自建服务常返回纯文本 "ok"
            return $format === 'raw';
        }
        return match ($format) {
            'wecom'    => (int) ($decoded['errcode'] ?? -1) === 0,
            'dingtalk' => (int) ($decoded['errcode'] ?? -1) === 0,
            'feishu'   => (int) ($decoded['code'] ?? $decoded['StatusCode'] ?? -1) === 0,
            default    => true,
        };
    }

    /** 业务错误信息 */
    private function bizError(string $format, mixed $decoded): string
    {
        if (!is_array($decoded)) {
            return '';
        }
        return (string) (
            $decoded['errmsg']
            ?? $decoded['msg']
            ?? $decoded['message']
            ?? $decoded['StatusMessage']
            ?? ''
        );
    }
}
