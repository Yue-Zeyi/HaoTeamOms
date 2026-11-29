<?php
declare(strict_types=1);

namespace app\service\follow;

use think\facade\Db;

/** 跟进操作日志 */
final class FollowLog
{
    public static function write(
        int $instanceId,
        int $orderId,
        ?int $runId,
        string $nodeKey,
        string $actionType,
        ?int $operatorId,
        string $operatorName,
        array $content = []
    ): void {
        try {
            Db::name('order_follow_logs')->insert([
                'instance_id'   => $instanceId,
                'run_id'        => $runId,
                'order_id'      => $orderId,
                'node_key'      => mb_substr($nodeKey, 0, 64),
                'action_type'   => mb_substr($actionType, 0, 30),
                'operator_id'   => $operatorId,
                'operator_name' => mb_substr($operatorName, 0, 50),
                'content'       => $content === [] ? null : json_encode($content, JSON_UNESCAPED_UNICODE),
                'created_at'    => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // 日志失败不影响主流程
        }
    }
}
