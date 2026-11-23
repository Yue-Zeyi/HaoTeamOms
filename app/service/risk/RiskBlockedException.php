<?php
declare(strict_types=1);

namespace app\service\risk;

use RuntimeException;

/**
 * 风控拦截异常
 *
 * 携带 action 与命中记录 id，让 C 端控制器能按动作返回不同状态码：
 *   reject  → 422（业务拒绝）
 *   captcha → 428（需要人机验证，前端据此弹验证）
 *   sms     → 428（需要短信验证）
 *
 * 继承 RuntimeException，未捕获时按普通业务错误处理（不会 500）。
 */
class RiskBlockedException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $action = 'reject',
        public readonly string $rule = '',
        public readonly int $hitId = 0,
    ) {
        parent::__construct($message);
    }
}
