<?php
declare(strict_types=1);

namespace app\service\notify;

/**
 * 消息模板
 *
 * 变量用 {key} 占位，从 payload 取值；取不到时替换成「-」。
 * 不做可视化编辑器（成本高、能改的人少），模板写死在代码里，改文案改这里。
 */
final class Template
{
    /** 事件 → [title, content] */
    public const TEMPLATES = [
        'order.created' => [
            'title'   => '新订单 {order_no}',
            'content' => "产品：{product_name}\n"
                       . "客户：{receiver_name} {receiver_phone}\n"
                       . "地区：{region}\n"
                       . "金额：¥{pay_amount}\n"
                       . "来源：{promoter}\n"
                       . "\n请到「订单管理」查看并跟进。",
        ],
        'order.shipped' => [
            'title'   => '订单 {order_no} 已发货',
            'content' => "产品：{product_name}\n"
                       . "客户：{receiver_name} {receiver_phone}\n"
                       . "物流：{express_company} {express_no}\n"
                       . "来源：{promoter}",
        ],
        'order.activated' => [
            'title'   => '订单 {order_no} 已激活',
            'content' => "产品：{product_name}\n"
                       . "号码：{select_number}\n"
                       . "客户：{receiver_name} {receiver_phone}\n"
                       . "佣金：¥{commission}\n"
                       . "来源：{promoter}",
        ],
        'order.problem' => [
            'title'   => '订单 {order_no} 需要处理',
            'content' => "问题：{problem}\n"
                       . "产品：{product_name}\n"
                       . "客户：{receiver_name} {receiver_phone}\n"
                       . "来源：{promoter}",
        ],
        'order.refund_request' => [
            'title'   => '新退款申请：订单 {order_no}',
            'content' => "退款金额：¥{refund_amount}\n"
                       . "退款原因：{refund_reason}\n"
                       . "产品：{product_name}\n"
                       . "客户：{receiver_name} {receiver_phone}\n"
                       . "来源：{promoter}\n"
                       . "\n请到「订单管理 → 退款申请」审核。",
        ],
        'follow.task_assigned' => [
            'title'   => '新跟进任务：{order_no}',
            'content' => "节点：{follow_node}\n"
                       . "产品：{product_name}\n"
                       . "客户：{receiver_name} {receiver_phone}\n"
                       . "截止：{follow_due}\n"
                       . "来源：{promoter}\n"
                       . "\n请到「客服工作台」处理。",
        ],
        'follow.task_overdue' => [
            'title'   => '跟进任务逾期：{order_no}',
            'content' => "节点：{follow_node}\n"
                       . "产品：{product_name}\n"
                       . "客户：{receiver_name} {receiver_phone}\n"
                       . "截止：{follow_due}\n"
                       . "\n任务已逾期，请尽快处理或转交。",
        ],
        'system.channel_down' => [
            'title'   => '渠道推送故障：{channel_name}',
            'content' => "渠道：{channel_name}\n"
                       . "连续失败：{fail_streak} 次\n"
                       . "最近错误：{last_error}\n"
                       . "首次失败：{first_fail_at}\n"
                       . "\n该渠道订单可能无法推送上游，请检查上游服务状态或渠道凭证。",
        ],
        'report.daily' => [
            'title'   => '{date} 经营日报',
            'content' => "订单：新增 {created} / 支付 {paid} / 推送成功 {pushed}\n"
                       . "收款：¥{pay_amount}\n"
                       . "佣金：预估 ¥{commission}\n"
                       . "交付：已发货 {shipped} / 已激活 {active}\n"
                       . "异常：待处理 {pending} / 推送失败 {push_failed}\n"
                       . "转化：支付率 {pay_rate} / 推送成功率 {push_rate}",
        ],
    ];

    /** 渲染 */
    public static function render(string $event, array $vars): Push
    {
        $tpl = self::TEMPLATES[$event] ?? null;
        if ($tpl === null) {
            return new Push($event, $event, json_encode($vars, JSON_UNESCAPED_UNICODE) ?: '', 1);
        }

        $title = self::replace($tpl['title'], $vars);
        $content = self::replace($tpl['content'], $vars);

        return new Push(
            $event,
            $title,
            $content,
            Event::levelOf($event),
            isset($vars['order_no']) ? (string) $vars['order_no'] : null,
            $vars,
        );
    }

    /** {key} 替换，缺失填空占位 */
    private static function replace(string $text, array $vars): string
    {
        return preg_replace_callback('/\{(\w+)\}/', function ($m) use ($vars) {
            $key = $m[1];
            $v = $vars[$key] ?? null;
            if ($v === null || $v === '') {
                return '-';
            }
            if (is_array($v)) {
                return implode(',', array_map('strval', $v));
            }
            return (string) $v;
        }, $text) ?? $text;
    }
}
