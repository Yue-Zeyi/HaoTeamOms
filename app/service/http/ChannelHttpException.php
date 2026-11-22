<?php
declare(strict_types=1);

namespace app\service\http;

use RuntimeException;

/**
 * 渠道请求失败异常（携带耗时供日志记录）
 */
class ChannelHttpException extends RuntimeException
{
    public function __construct(string $message, private readonly int $costMs = 0)
    {
        parent::__construct($message);
    }

    public function getCostMs(): int
    {
        return $this->costMs;
    }
}
