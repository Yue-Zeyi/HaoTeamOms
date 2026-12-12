<?php
declare(strict_types=1);

namespace app\service\risk;

use InvalidArgumentException;

/**
 * 单条风控规则
 *
 * 结构（存在 settings.order_limit_rules.rules[]）：
 *   {
 *     "id": "r_a1b2c3d4",
 *     "name": "同号半小时限购",
 *     "dimension": "phone",
 *     "dimension2": "",                 // 组合的第二维度，空=不组合
 *     "window": {"value": 30, "unit": "minute"},
 *     "threshold": 3,
 *     "count_status": [1,2,3],          // 参与计数的订单主状态
 *     "count_pay": "all",               // all / paid / unpaid
 *     "action": "reject",               // reject / captcha / sms / log
 *     "enabled": true
 *   }
 */
final class Rule
{
    /** 订单主状态（与 orders.status 一致） */
    public const STATUS_LABELS = [
        1 => '待处理',
        2 => '已提交',
        3 => '已完成',
        4 => '订单失败',
        5 => '异常',
    ];

    /** 参与计数的默认状态：只算「有效单」，失败/异常不计 */
    public const DEFAULT_COUNT_STATUS = [1, 2, 3];

    /** 支付口径 */
    public const PAY_MODES = [
        'all'    => '全部',
        'paid'   => '仅已支付',
        'unpaid' => '仅未支付',
    ];

    /** 动作 */
    public const ACTIONS = [
        'reject'  => ['label' => '直接拒绝',     'hint' => 'C 端弹出提示，不允许下单'],
        'captcha' => ['label' => '要求人机验证', 'hint' => '用户需通过一次无感验证才能继续'],
        'log'     => ['label' => '仅记录不拦截', 'hint' => '只写命中记录，下单照常进行'],
    ];

    /** 动作 → risk_hits.action 数值 */
    public const ACTION_CODES = ['reject' => 1, 'captcha' => 2, 'sms' => 3, 'log' => 4];

    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $dimension,
        public readonly string $dimension2,
        public readonly array $window,
        public readonly int $threshold,
        public readonly array $countStatus,
        public readonly string $countPay,
        public readonly string $action,
        public readonly bool $enabled,
    ) {
    }

    /** 从数组构造（宽松模式，用于读取配置） */
    public static function fromArray(array $row, string $fallbackId = ''): self
    {
        $window = Window::normalize(
            $row['window']['value'] ?? 1,
            $row['window']['unit'] ?? 'day'
        );

        $statuses = $row['count_status'] ?? self::DEFAULT_COUNT_STATUS;
        if (!is_array($statuses)) {
            $statuses = self::DEFAULT_COUNT_STATUS;
        }
        $statuses = array_values(array_unique(array_filter(
            array_map('intval', $statuses),
            fn($s) => isset(self::STATUS_LABELS[$s])
        )));
        // 空数组会导致「永远不计数」，视为配置错误，回退默认
        if ($statuses === []) {
            $statuses = self::DEFAULT_COUNT_STATUS;
        }

        $countPay = (string) ($row['count_pay'] ?? 'all');
        if (!isset(self::PAY_MODES[$countPay])) {
            $countPay = 'all';
        }

        $action = (string) ($row['action'] ?? 'reject');
        // 旧配置的「短信验证」没有对应实现，统一降级为人机验证，避免死路拦截
        if ($action === 'sms') {
            $action = 'captcha';
        }
        if (!isset(self::ACTIONS[$action])) {
            $action = 'reject';
        }

        $dimension = (string) ($row['dimension'] ?? 'phone');
        if (!Dimension::isValid($dimension)) {
            $dimension = 'phone';
        }

        $dimension2 = (string) ($row['dimension2'] ?? '');
        if (!Dimension::isValidSecondary($dimension2) || $dimension2 === $dimension) {
            $dimension2 = '';
        }

        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            $id = $fallbackId !== '' ? $fallbackId : self::genId();
        }

        return new self(
            $id,
            mb_substr(trim((string) ($row['name'] ?? '')), 0, 50) ?: '未命名规则',
            $dimension,
            $dimension2,
            $window,
            max(1, min(99999, (int) ($row['threshold'] ?? 1))),
            $statuses,
            $countPay,
            $action,
            (bool) ($row['enabled'] ?? true),
        );
    }

    /** 严格校验（保存时用，非法抛异常） */
    public static function assert(array $row): void
    {
        $name = trim((string) ($row['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('规则名称不能为空');
        }
        if (mb_strlen($name) > 50) {
            throw new InvalidArgumentException('规则名称不能超过 50 字');
        }
        $dim = (string) ($row['dimension'] ?? '');
        if (!Dimension::isValid($dim)) {
            throw new InvalidArgumentException('监测维度不合法');
        }
        $dim2 = (string) ($row['dimension2'] ?? '');
        if (!Dimension::isValidSecondary($dim2)) {
            throw new InvalidArgumentException('组合维度不合法');
        }
        if ($dim2 !== '' && $dim2 === $dim) {
            throw new InvalidArgumentException('组合维度不能与主维度相同');
        }
        Window::assert($row['window']['value'] ?? null, $row['window']['unit'] ?? null);

        $t = (int) ($row['threshold'] ?? 0);
        if ($t < 1 || $t > 99999) {
            throw new InvalidArgumentException('阈值需在 1-99999 之间');
        }

        $statuses = $row['count_status'] ?? [];
        if (!is_array($statuses) || $statuses === []) {
            throw new InvalidArgumentException('请至少勾选一种参与计数的订单状态');
        }
        foreach ($statuses as $s) {
            if (!isset(self::STATUS_LABELS[(int) $s])) {
                throw new InvalidArgumentException('订单状态取值不合法');
            }
        }

        $pay = (string) ($row['count_pay'] ?? '');
        if (!isset(self::PAY_MODES[$pay])) {
            throw new InvalidArgumentException('支付口径不合法');
        }
        $action = (string) ($row['action'] ?? '');
        if (!isset(self::ACTIONS[$action])) {
            throw new InvalidArgumentException('触发动作不合法');
        }
    }

    public static function genId(): string
    {
        return 'r_' . bin2hex(random_bytes(4));
    }

    /** 转成存储格式 */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'name'         => $this->name,
            'dimension'    => $this->dimension,
            'dimension2'   => $this->dimension2,
            'window'       => $this->window,
            'threshold'    => $this->threshold,
            'count_status' => $this->countStatus,
            'count_pay'    => $this->countPay,
            'action'       => $this->action,
            'enabled'      => $this->enabled,
        ];
    }

    /** 给前端列表用的摘要行 */
    public function toRow(): array
    {
        return [
            'id'          => $this->id,
            'name'        => $this->name,
            'dimension'   => $this->dimension,
            'dimension2'  => $this->dimension2,
            'dimensionText' => Dimension::comboLabel($this->dimension, $this->dimension2),
            'window'      => $this->window,
            'windowText'  => Window::text($this->window),
            'threshold'   => $this->threshold,
            'count_status' => $this->countStatus,
            'countText'   => $this->countText(),
            'count_pay'   => $this->countPay,
            'action'      => $this->action,
            'actionText'  => self::ACTIONS[$this->action]['label'] ?? $this->action,
            'enabled'     => $this->enabled,
        ];
    }

    /** 计数口径的可读文案，如「待处理/已提交/已完成」 */
    private function countText(): string
    {
        $names = [];
        foreach ($this->countStatus as $s) {
            $names[] = self::STATUS_LABELS[$s] ?? (string) $s;
        }
        $pay = $this->countPay === 'all' ? '' : '·' . (self::PAY_MODES[$this->countPay] ?? '');
        return implode('/', $names) . $pay;
    }
}
