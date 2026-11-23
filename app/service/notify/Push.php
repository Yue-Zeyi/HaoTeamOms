<?php
declare(strict_types=1);

namespace app\service\notify;

/**
 * 待发送的通知内容
 *
 * 一条事件只渲染一次，多个收件人共用同一份 Push，
 * 避免 N 个收件人就渲染 N 次模板。
 */
final class Push
{
    public function __construct(
        public readonly string $event,
        public readonly string $title,
        public readonly string $content,
        public readonly int $level = 1,
        public readonly ?string $orderNo = null,
        public readonly array $payload = [],
    ) {
    }

    /** 纯文本（邮件/站内信用） */
    public function text(): string
    {
        $lines = [$this->title, str_repeat('─', 24), $this->content];
        if ($this->orderNo !== null && $this->orderNo !== '') {
            $lines[] = '订单号：' . $this->orderNo;
        }
        return implode("\n", $lines);
    }

    /** 级别图标 */
    public function icon(): string
    {
        return match ($this->level) {
            3 => '🚨',
            2 => '⚠️',
            default => '📌',
        };
    }
}
