<?php
declare(strict_types=1);

namespace app\service\notify;

/**
 * 通知事件目录
 *
 *   订单 5：新订单 / 已发货 / 已激活 / 订单异常 / 新退款申请
 *   跟进 2：任务分配 / 任务逾期
 *   渠道 1：推送故障
 *   报表 1：经营日报
 *
 * 「新订单」默认关闭：后台右下角已有独立的新订单卡片（所有有订单查看权限的人都会收到），
 * 这里只作为可选通知（例如给客服群机器人或员工企微再推一条），不默认开启以避免重复打扰。
 *
 * 砍掉的事件与理由（避免以后有人想加回来）：
 *   - 支付成功：与新订单重复，免费单本身直接已支付
 *   - 推送成功：流程中间步骤，成功是常态
 *   - 已完成：恒等于「已发货且已激活」，由激活触发，再发一条是重复
 *   - 后台直接退款：操作人自己知道；客户申请退款单独用 order.refund_request
 *   - 风控拦截：已有独立命中记录页与统计，再推一遍是重复信息
 *   - 回调账户不匹配：改为渠道层统一告警（channel_down 已覆盖异常）
 *   - 产品被上游下架：回调/同步任务已自动下架，不需要再人工操作
 *   - 产品上架：运营自己操作的结果，只有上游「下架」才是意外信号
 *
 * 事件常量是唯一事实来源：前端勾选框由 /admin/notify/meta 动态渲染。
 */
final class Event
{
    /** 事件目录：code => [label, group, defaultOn, level, channels?, hint] */
    public const CATALOG = [
        'order.created' => [
            'label'     => '新订单',
            'group'     => '订单',
            'defaultOn' => false,
            'level'     => 1,
            'channels'  => [],
            'hint'      => '客户在 C 端提交新订单（下单即提醒；默认关闭，避免与右下角新订单卡片重复）',
        ],
        'order.shipped' => [
            'label'     => '已发货',
            'group'     => '订单',
            'defaultOn' => true,
            'level'     => 1,
            'hint'      => '上游返回物流单号、订单首次变为已发货',
        ],
        'order.activated' => [
            'label'     => '已激活',
            'group'     => '订单',
            'defaultOn' => true,
            'level'     => 2,
            'hint'      => '号码被上游激活（佣金可结算的关键节点）',
        ],
        'order.problem' => [
            'label'     => '订单异常',
            'group'     => '订单',
            'defaultOn' => true,
            'level'     => 2,
            'hint'      => '推送上游失败 / 订单失败 / 订单异常，需要人工处理',
        ],
        'order.refund_request' => [
            'label'     => '新退款申请',
            'group'     => '订单',
            'defaultOn' => true,
            'level'     => 2,
            'channels'  => ['site'],
            'hint'      => '客户在 C 端提交退款申请，需要后台审核',
        ],
        'follow.task_assigned' => [
            'label'     => '新跟进任务',
            'group'     => '客服跟进',
            'defaultOn' => true,
            'level'     => 2,
            'channels'  => ['site'],
            'hint'      => '有新的订单跟进任务分配给你或进入公共池',
        ],
        'follow.task_overdue' => [
            'label'     => '跟进任务逾期',
            'group'     => '客服跟进',
            'defaultOn' => true,
            'level'     => 3,
            'channels'  => ['site'],
            'hint'      => '跟进任务超过节点截止时间仍未完成',
        ],
        'system.channel_down' => [
            'label'     => '渠道推送故障',
            'group'     => '渠道',
            'defaultOn' => true,
            'level'     => 3,
            'hint'      => '某渠道连续推送失败（连不通上游 / 凭证失效等基础设施问题）',
        ],
        'report.daily' => [
            'label'     => '经营日报',
            'group'     => '报表',
            'defaultOn' => false,
            'level'     => 1,
            'hint'      => '按设定时间汇总前一日经营数据（订单量 / 收款 / 佣金 / 转化）',
        ],
    ];

    /** 事件 → 默认级别 */
    public static function levelOf(string $event): int
    {
        return (int) (self::CATALOG[$event]['level'] ?? 1);
    }

    public static function exists(string $event): bool
    {
        return isset(self::CATALOG[$event]);
    }

    /** 事件下拉（按分组，前端用） */
    public static function groups(): array
    {
        $groups = [];
        foreach (self::CATALOG as $code => $meta) {
            $groups[$meta['group']][] = [
                'value'     => $code,
                'label'     => $meta['label'],
                'defaultOn' => $meta['defaultOn'],
                'level'     => $meta['level'],
                'hint'      => $meta['hint'],
            ];
        }
        $out = [];
        foreach ($groups as $name => $items) {
            $out[] = ['group' => $name, 'items' => $items];
        }
        return $out;
    }

    /** 扁平事件列表 */
    public static function flat(): array
    {
        $out = [];
        foreach (self::CATALOG as $code => $meta) {
            $out[] = ['value' => $code] + $meta;
        }
        return $out;
    }

    /**
     * 默认订阅
     *
     * 「新订单」默认关闭（defaultOn=false），因为右下角已有独立的新订单卡片；
     * 需要额外推送的人可在系统默认或个人通知设置里单独开启。
     * 其余事件默认不进站内信，避免未读数一直涨。
     *
     * 所以 enabled 与 channels 是两件事：
     *   enabled  事件是否参与投递
     *   channels 投递到哪些通道（空数组 = 事件开着但没选通道，等于不发）
     */
    public static function defaults(): array
    {
        $out = [];
        foreach (self::CATALOG as $code => $meta) {
            $out[$code] = [
                'enabled'  => $meta['defaultOn'],
                'channels' => (array) ($meta['channels'] ?? []),
                'level'    => $meta['level'],
            ];
        }
        return $out;
    }
}
