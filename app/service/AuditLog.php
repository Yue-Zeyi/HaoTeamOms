<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;
use think\Request;

/**
 * 系统操作日志（审计）
 *
 * 与 channel_logs 的区别：
 *   channel_logs → 上游接口的请求/响应原文（排查对接问题）
 *   audit_logs   → 人在后台做了什么（谁在什么时候改了哪条数据）
 *
 * 分类：
 *   auth     登录/登出/改密
 *   admin    管理员管理
 *   order    订单操作（编辑/推送/取消/退款/填物流）
 *   product  产品操作（新建/编辑/上下架/导入）
 *   channel  渠道操作（新建/编辑/删除/测试）
 *   pay      支付相关（发起/回调/退款）
 *   risk     风控（拉黑/解黑/规则变更）
 *   setting  系统配置变更
 *   system   定时任务/异常等系统行为
 */
class AuditLog
{
    public const CATEGORIES = [
        'auth'    => '登录认证',
        'admin'   => '管理员',
        'order'   => '订单',
        'product' => '产品',
        'channel' => '渠道',
        'pay'     => '支付',
        'risk'    => '风控',
        'setting' => '系统配置',
        'system'  => '系统',
    ];

    public const LEVELS = [
        1 => '信息',
        2 => '警告',
        3 => '错误',
    ];

    /** 敏感字段：写入日志前打码 */
    private const SENSITIVE_KEYS = [
        'password', 'old_password', 'new_password', 'confirm_password',
        'password_hash', 'api_key', 'secret', 'secret_key', 'private_key',
        'api_token', 'token', 'secret_id', 'key', 'receiver_idcard', 'idcard',
        'receiver_name', 'receiver_phone', 'receiver_province', 'receiver_city',
        'receiver_district', 'receiver_address', 'express_no', 'select_number',
    ];

    /**
     * 写一条审计日志（失败静默，绝不影响主流程）
     *
     * @param Request|null $request 用于取 IP/UA/adminId
     * @param string $action 动作标识，如 order.push
     * @param string $title  中文标题
     * @param array  $detail 明细（自动脱敏）
     * @param array  $ctx    ['target_type','target_id','order_no','level','category','admin_id','admin_name']
     */
    public static function write(
        ?Request $request,
        string $action,
        string $title,
        array $detail = [],
        array $ctx = []
    ): void {
        try {
            $category = $ctx['category'] ?? self::guessCategory($action);
            $adminId = $ctx['admin_id'] ?? ($request?->adminId ?? null);
            $adminName = $ctx['admin_name'] ?? ($request?->adminName ?? null);

            Db::name('audit_logs')->insert([
                'category'    => $category,
                'action'      => mb_substr($action, 0, 50),
                'title'       => mb_substr($title, 0, 100),
                'detail'      => $detail === [] ? null : json_encode(
                    self::mask($detail),
                    JSON_UNESCAPED_UNICODE
                ),
                'admin_id'    => $adminId ? (int) $adminId : null,
                'admin_name'  => $adminName ? mb_substr((string) $adminName, 0, 50) : null,
                'target_type' => $ctx['target_type'] ?? null,
                'target_id'   => isset($ctx['target_id']) ? (int) $ctx['target_id'] : null,
                'order_no'    => isset($ctx['order_no']) ? mb_substr((string) $ctx['order_no'], 0, 32) : null,
                'ip'          => $request?->ip(),
                'ua'          => $request ? mb_substr((string) $request->header('user-agent', ''), 0, 255) : null,
                'level'       => (int) ($ctx['level'] ?? 1),
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // 审计日志失败不能影响业务
        }
    }

    /** 便捷方法：错误级 */
    public static function error(?Request $request, string $action, string $title, array $detail = [], array $ctx = []): void
    {
        self::write($request, $action, $title, $detail, $ctx + ['level' => 3]);
    }

    /** 便捷方法：警告级 */
    public static function warn(?Request $request, string $action, string $title, array $detail = [], array $ctx = []): void
    {
        self::write($request, $action, $title, $detail, $ctx + ['level' => 2]);
    }

    /** 无请求上下文（定时任务等） */
    public static function system(string $action, string $title, array $detail = [], array $ctx = []): void
    {
        self::write(null, $action, $title, $detail, $ctx + ['category' => 'system', 'admin_name' => 'system']);
    }

    /** 由 action 前缀猜分类 */
    private static function guessCategory(string $action): string
    {
        $prefix = explode('.', $action, 2)[0];
        return isset(self::CATEGORIES[$prefix]) ? $prefix : 'system';
    }

    /** 递归脱敏 */
    public static function mask(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::mask($v);
                continue;
            }
            $lower = strtolower((string) $k);
            foreach (self::SENSITIVE_KEYS as $sk) {
                if ($lower === $sk || str_ends_with($lower, '_' . $sk)) {
                    $data[$k] = is_string($v) && $v !== '' ? '***' : $v;
                    break;
                }
            }
        }
        return $data;
    }
}
