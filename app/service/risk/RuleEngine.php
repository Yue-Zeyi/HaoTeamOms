<?php
declare(strict_types=1);

namespace app\service\risk;

use think\facade\Db;

/**
 * 风控规则引擎
 *
 * 配置存在 settings.order_limit_rules，两种格式都支持：
 *   旧（扁平）：{enabled, phone_per_day:3, idcard_per_day:2, ip_per_hour:5, ip_per_day:10}
 *   新（规则列表）：{enabled, match:"any", rules:[ Rule, ... ]}
 *
 * 旧格式会在 load() 时自动转换成等价的 4 条规则，前端统一按新格式编辑。
 * 一旦后台保存过新格式，旧键就不再出现。
 */
final class RuleEngine
{
    /** 规则间组合方式 */
    public const MATCH_ANY = 'any';   // 任一命中即触发（默认）
    public const MATCH_ALL = 'all';   // 全部命中才触发

    /**
     * 读取配置并归一化成 {enabled, match, rules: Rule[]}
     *
     * @return array{enabled:bool, match:string, rules:Rule[]}
     */
    public static function load(): array
    {
        $raw = Db::name('settings')->where('s_key', 'order_limit_rules')->value('s_value');
        $cfg = is_string($raw) && $raw !== '' ? (json_decode($raw, true) ?: []) : [];
        return self::normalize(is_array($cfg) ? $cfg : []);
    }

    /**
     * 归一化任意格式的配置
     *
     * @return array{enabled:bool, match:string, rules:Rule[]}
     */
    public static function normalize(array $cfg): array
    {
        $enabled = (bool) ($cfg['enabled'] ?? true);
        $match = (string) ($cfg['match'] ?? self::MATCH_ANY);
        if (!in_array($match, [self::MATCH_ANY, self::MATCH_ALL], true)) {
            $match = self::MATCH_ANY;
        }

        // 新格式：有 rules 数组
        if (isset($cfg['rules']) && is_array($cfg['rules'])) {
            $rules = [];
            foreach ($cfg['rules'] as $i => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rules[] = Rule::fromArray($row, 'r' . $i);
            }
            return ['enabled' => $enabled, 'match' => $match, 'rules' => $rules];
        }

        // 旧格式：扁平键
        return [
            'enabled' => $enabled,
            'match'   => self::MATCH_ANY,
            'rules'   => self::migrateLegacy($cfg),
        ];
    }

    /**
     * 旧扁平格式 → 规则列表
     *
     * 旧代码里的语义是「每日」「每小时」的自然日/自然小时。
     * 转换后用滑动窗口，行为略有差异但更严格（无跨天边界漏洞），
     * 这是有意的：旧实现在 23:59 和 00:01 之间可以翻倍下单。
     */
    public static function migrateLegacy(array $cfg): array
    {
        $map = [
            'phone_per_day'  => ['dimension' => 'phone',  'window' => ['value' => 1, 'unit' => 'day'],  'name' => '同一手机号每日限购'],
            'idcard_per_day' => ['dimension' => 'idcard', 'window' => ['value' => 1, 'unit' => 'day'],  'name' => '同一身份证每日限购'],
            'ip_per_hour'    => ['dimension' => 'ip',     'window' => ['value' => 1, 'unit' => 'hour'], 'name' => '同一 IP 每小时限购'],
            'ip_per_day'     => ['dimension' => 'ip',     'window' => ['value' => 1, 'unit' => 'day'],  'name' => '同一 IP 每日限购'],
        ];

        $rules = [];
        foreach ($map as $key => $meta) {
            $threshold = (int) ($cfg[$key] ?? 0);
            if ($threshold <= 0) {
                continue;
            }
            $rules[] = Rule::fromArray([
                'id'           => 'legacy_' . $key,
                'name'         => $meta['name'],
                'dimension'    => $meta['dimension'],
                'dimension2'   => '',
                'window'       => $meta['window'],
                'threshold'    => $threshold,
                // 旧实现是 COUNT(*) 全部订单；这里改成「有效单」，
                // 让用户失败重试不再被误伤（这正是本次重构要解决的问题之一）
                'count_status' => Rule::DEFAULT_COUNT_STATUS,
                'count_pay'    => 'all',
                'action'       => 'reject',
                'enabled'      => true,
            ]);
        }
        return $rules;
    }

    /**
     * 逐条判定
     *
     * 判定完成后按「动作严重度」取最严格的一条（reject > sms > captcha > log）。
     * 不能取「第一个命中」——否则运营把宽松规则排在前面，严格规则就被绕过了。
     *
     * @param array $ctx 下单上下文（键与 orders 列同名 + product_id）
     * @return array{hit:bool, action:string, reason:string, rule:?Rule, count:int}
     */
    public static function check(array $ctx): array
    {
        $pass = ['hit' => false, 'action' => '', 'reason' => '', 'rule' => null, 'count' => 0];

        $cfg = self::load();
        if (!$cfg['enabled'] || $cfg['rules'] === []) {
            return $pass;
        }

        $enabledCount = self::countEnabled($cfg['rules']);
        $hits = [];
        foreach ($cfg['rules'] as $rule) {
            if (!$rule->enabled) {
                continue;
            }
            $count = self::countFor($rule, $ctx);
            if ($count === null || $count < $rule->threshold) {
                continue;
            }
            $hits[] = ['rule' => $rule, 'count' => $count];
        }

        if ($hits === []) {
            return $pass;
        }

        // all 模式：必须「所有启用的规则都命中」才算触发
        if ($cfg['match'] === self::MATCH_ALL && count($hits) < $enabledCount) {
            return $pass;
        }

        // 取动作最严格的一条（同严重度时取命中计数超出阈值最多的，更有说服力）
        usort($hits, function ($a, $b) {
            $rankCmp = self::actionRank($b['rule']->action) <=> self::actionRank($a['rule']->action);
            if ($rankCmp !== 0) {
                return $rankCmp;
            }
            return ($b['count'] - $b['rule']->threshold) <=> ($a['count'] - $a['rule']->threshold);
        });
        $top = $hits[0];

        return [
            'hit'    => true,
            'action' => $top['rule']->action,
            'reason' => self::reasonOf($top['rule']),
            'rule'   => $top['rule'],
            'count'  => $top['count'],
        ];
    }

    /**
     * 计算某规则当前计数
     *
     * @return int|null null = 该维度在本次请求里取不到值（跳过规则）
     */
    public static function countFor(Rule $rule, array $ctx): ?int
    {
        $value = Dimension::valueOf($rule->dimension, $ctx);
        if ($value === '') {
            return null;
        }
        // 组合维度：第二维度也必须有值
        $value2 = '';
        if ($rule->dimension2 !== '') {
            $value2 = Dimension::valueOf($rule->dimension2, $ctx);
            if ($value2 === '') {
                return null;
            }
        }

        // 每次都必须新建 Query（TP8 Query 有状态，复用会累积条件）
        $q = Db::name('orders')
            ->whereIn('status', $rule->countStatus)
            ->where('created_at', '>=', Window::since($rule->window));

        Dimension::apply($q, $rule->dimension, $value);
        if ($rule->dimension2 !== '') {
            Dimension::apply($q, $rule->dimension2, $value2);
        }

        // 支付口径
        if ($rule->countPay === 'paid') {
            $q->where('pay_status', 1);
        } elseif ($rule->countPay === 'unpaid') {
            $q->where('pay_status', '<>', 1);
        }

        return (int) $q->count();
    }

    /**
     * 写一条命中记录（best-effort，失败不影响下单主流程）
     *
     * @return int 新记录 id，失败返回 0
     */
    public static function recordHit(array $result, array $ctx, ?int $orderId = null, ?string $orderNo = null): int
    {
        if (empty($result['hit']) || !($result['rule'] instanceof Rule)) {
            return 0;
        }
        /** @var Rule $rule */
        $rule = $result['rule'];
        $value = Dimension::valueOf($rule->dimension, $ctx);
        if ($rule->dimension2 !== '') {
            $v2 = Dimension::valueOf($rule->dimension2, $ctx);
            $value = $value . '|' . $v2;
        }

        try {
            return (int) Db::name('risk_hits')->insertGetId([
                'rule_id'         => $rule->id,
                'rule_name'       => $rule->name,
                'dimension'       => Dimension::comboLabel($rule->dimension, $rule->dimension2),
                'dimension_value' => mb_substr(Dimension::mask($rule->dimension, $value), 0, 100),
                'hit_count'       => (int) ($result['count'] ?? 0),
                'threshold'       => $rule->threshold,
                'action'          => Rule::ACTION_CODES[$rule->action] ?? 1,
                'order_id'        => $orderId,
                'order_no'        => $orderNo,
                'ip'              => mb_substr((string) ($ctx['create_ip'] ?? ''), 0, 45),
                'created_at'      => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 记录失败不影响下单主流程，但必须留痕：
            // 否则字段名/方法名写错这类 bug 会被完全吞掉（踩过一次）
            try {
                \think\facade\Log::error('[risk] 命中记录写入失败: ' . $e->getMessage());
            } catch (\Throwable) {
            }
            return 0;
        }
    }

    /** 命中后回填订单号（log 动作放行、订单创建成功后调用） */
    public static function attachOrder(int $hitId, int $orderId, string $orderNo): void
    {
        try {
            Db::name('risk_hits')->where('id', $hitId)->update([
                'order_id' => $orderId,
                'order_no' => $orderNo,
            ]);
        } catch (\Throwable $e) {
            try {
                \think\facade\Log::error('[risk] 命中记录回填订单失败: ' . $e->getMessage());
            } catch (\Throwable) {
            }
        }
    }

    /** 动作严重度排序（越大越严格） */
    private static function actionRank(string $action): int
    {
        return match ($action) {
            'reject'  => 4,
            'sms'     => 3,
            'captcha' => 2,
            'log'     => 1,
            default   => 1,
        };
    }

    private static function countEnabled(array $rules): int
    {
        $n = 0;
        foreach ($rules as $r) {
            if ($r->enabled) {
                $n++;
            }
        }
        return $n;
    }

    /** 拒绝原因文案（给 C 端看的，不暴露规则细节） */
    private static function reasonOf(Rule $rule): string
    {
        return match ($rule->dimension) {
            'phone'   => '该手机号下单过于频繁，请稍后再试',
            'idcard'  => '该证件下单次数已达上限，如有疑问请联系客服',
            'ip'      => '操作过于频繁，请稍后再试',
            'name'    => '该收货人下单次数已达上限，如有疑问请联系客服',
            'address' => '该收货地址下单次数已达上限，如有疑问请联系客服',
            'product' => '该产品下单次数已达上限，请稍后再试',
            default   => '操作过于频繁，请稍后再试',
        };
    }
}
