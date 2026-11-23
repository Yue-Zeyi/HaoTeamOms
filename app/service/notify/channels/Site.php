<?php
declare(strict_types=1);

namespace app\service\notify\channels;

use app\service\notify\NotifierInterface;
use app\service\notify\Push;

/**
 * 站内信通道
 *
 * 不需要发网络请求：投递记录本身就是「消息」，管理端 navbar 铃铛读它。
 *
 * 实现上做两件事：
 *   1. 在 notification_deliveries 里建一条 status=1（已送达）的记录
 *   2. admin_id 指向收件人，is_read 供未读计数
 *
 * 为什么仍然走 NotifierInterface：保持「收件人 + 通道」的统一模型，
 * 分发器不用为站内信写特例分支。
 */
final class Site implements NotifierInterface
{
    public function code(): string
    {
        return 'site';
    }

    public function label(): string
    {
        return '站内信';
    }

    public function ready(): bool
    {
        return true;
    }

    /**
     * 站内信不真正「发送」，由 Dispatch 直接落库。
     * 这里返回成功即可，投递记录由调用方（Dispatch::materialize）创建。
     */
    public function send(Push $push, array $target): array
    {
        return ['ok' => true, 'http_code' => null, 'response' => 'site', 'error' => ''];
    }
}
