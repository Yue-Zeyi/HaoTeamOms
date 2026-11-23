<?php
declare(strict_types=1);

namespace app\service\notify;

/**
 * 通知事件目录
 *
 * 只有 7 个事件，刻意从简：
 *   订单 4：新订单 / 已发货 / 已激活 / 订单异常
 *   产品 1：被上游下架
 *   渠道 1：推送故障
 *   报表 1：经营日报
 *
 * 砍掉的事件与理由（避免以后有人想加回来）：
 *   - 支付成功：并入「新订单」，免费单本身直接已支付，单独通知会重复
 *   - 推送成功：流程中间步骤，成功是常态
 *   - 已完成：恒等于「已发货且已激活」，由激活触发，再发一条是重复
 *   - 退款：只能后台人工操作，操作人自己知道
 *   - 风控拦截：已有独立命中记录页与统计，再推一遍是重复信息
 *   - 回调账户不匹配：改为渠道层统一告警（channel_down 已覆盖异常）
 *   - 产品上架：运营自己操作的结果，只有上游「下架」才是意外信号
 *
 * 事件常量是唯一事实来源：前端勾选框由 /admin/notify/meta 动态渲染。
 */
final class Event
{
    /** 事件目录：code => [label, group, defaultOn, level, hint] */
    public const CATALOG = [
        'order.created' => [
            'label'     => '新订单',
            'group'     => '订单',
            'defaultOn' => true,
            'level'     => 1,
            'hint'      => '客户提交订单并通过支付（免费单直接触发）',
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
        'product.offline' => [
            'label'     => '产品被上游下架',
            'group'     => '产品',
            'defaultOn' => true,
            'level'     => 2,
            'hint'      => '上游回调把产品标记为下架，建议及时下架避免产生异常单',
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

    /** 默认订阅：事件 => {enabled, channels, level} */
    public static function defaults(): array
    {
        $out = [];
        foreach (self::CATALOG as $code => $meta) {
            $out[$code] = [
                'enabled'  => $meta['defaultOn'],
                'channels' => $meta['defaultOn'] ? ['site'] : [],
                'level'    => $meta['level'],
            ];
        }
        return $out;
    }
}
