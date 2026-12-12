<?php
declare(strict_types=1);

namespace app\middleware;

use app\service\AuditLog;
use think\Request;
use think\Response;

/**
 * 后台写操作自动审计
 *
 * 挂在 /admin 应用上，只在「已鉴权的写请求」时记录：
 *   - 跳过 GET/HEAD/OPTIONS（查询不记）
 *   - 跳过登录（避免记录密码）
 *   - 跳过纯查询类动作（list/detail/export/me/check*）
 *
 * 单条日志只记「谁在什么时候调了哪个接口、改了哪个对象」，
 * 关键业务动作由控制器再补一条带业务语义的日志（标题更友好、明细更全）。
 */
class AdminAudit
{
    /** 不记录的路径后缀（读操作 / 敏感） */
    private const SKIP_ACTIONS = [
        'list', 'detail', 'export', 'me', 'all', 'brand',
        'methods', 'status', 'auditdetail',
        'checkonline', 'checkexpress', 'test', 'testapizes',
        'stats', 'summary', 'daily', 'counts',
        // 登录/改密有专门的手动埋点，避免重复记录
        'login', 'changepassword', 'savemyshop',
    ];

    /** 动作 → 中文标题 */
    private const ACTION_TITLES = [
        'login'          => '登录',
        'logout'         => '登出',
        'changepassword' => '修改密码',
        'save'           => '保存',
        'add'            => '新增',
        'edit'           => '编辑',
        'del'            => '删除',
        'delete'         => '删除',
        'push'           => '推送上游',
        'refund'         => '退款',
        'cancel'         => '取消订单',
        'note'           => '修改备注',
        'setexpress'     => '填写物流',
        'markactivated'  => '标记激活',
        'resendphotos'   => '重传照片',
        'import'         => '导入产品',
        'status'         => '改状态',
        'uploadphoto'    => '上传照片',
        'photolink'      => '获取照片上传链接',
        'upload'         => '上传文件',
        'blacklist'      => '拉黑',
        'remove'         => '解除',
    ];

    public function handle(Request $request, \Closure $next): Response
    {
        $response = $next($request);

        // 只记写操作
        $method = strtoupper($request->method());
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }

        try {
            $path = strtolower(trim($request->pathinfo(), '/'));
            // 去掉应用前缀，取 controller/action
            $segments = explode('/', $path);
            $action = strtolower((string) end($segments));

            if (in_array($action, self::SKIP_ACTIONS, true)) {
                return $response;
            }

            // 登录接口单独处理（不记密码）
            $isLogin = $action === 'login';

            // 只记成功的请求（HTTP 2xx）
            $status = $response->getCode();
            if ($status >= 400) {
                return $response;
            }

            $controller = $segments[count($segments) - 2] ?? '';

            // 业务主键：从请求体里猜
            $body = $request->post();
            $targetId = $body['id'] ?? $body['productId'] ?? $body['orderId'] ?? null;

            AuditLog::write(
                $isLogin ? null : $request,
                $controller . '.' . $action,
                ($isLogin ? '管理员登录' : (self::ACTION_TITLES[$action] ?? $action . ' 操作')) . '：' . $controller,
                $isLogin ? [] : $this->sanitizeBody($body),
                [
                    'category'    => $this->guessCategory($controller),
                    'target_type' => $controller,
                    'target_id'   => $targetId !== null ? (int) $targetId : null,
                    'admin_name'  => $isLogin ? (string) ($body['username'] ?? '') : null,
                ]
            );
        } catch (\Throwable) {
            // 审计失败不影响业务
        }

        return $response;
    }

    /** 请求体脱敏（去掉密码/密钥/大字段） */
    private function sanitizeBody(array $body): array
    {
        $drop = [
            'password', 'old_password', 'new_password', 'confirm_password',
            'api_key', 'secret', 'secret_key', 'private_key', 'public_key',
            'platform_public_key', 'api_token', 'key', 'api_v3_key',
            'receiver_idcard', 'idcard', 'receiver_name', 'receiver_phone',
            'receiver_province', 'receiver_city', 'receiver_district', 'receiver_address',
            'express_no', 'select_number',
            'photos', 'files', 'service_regions',
            'methods', 'pay_config', 'apizes_config', 'sms_config',
        ];
        foreach ($drop as $k) {
            if (array_key_exists($k, $body)) {
                $body[$k] = '***';
            }
        }
        // 递归打码（渠道 credentials / 登录验证密钥等嵌套结构）
        $body = AuditLog::mask($body);
        // 截断过长文本
        foreach ($body as $k => $v) {
            if (is_string($v) && mb_strlen($v) > 200) {
                $body[$k] = mb_substr($v, 0, 200) . '...';
            }
        }
        return $body;
    }

    private function guessCategory(string $controller): string
    {
        return match (strtolower($controller)) {
            'login'   => 'auth',
            'order'   => 'order',
            'product' => 'product',
            'channel' => 'channel',
            'setting' => 'setting',
            'risk', 'blacklist' => 'risk',
            'pay'     => 'pay',
            default   => 'admin',
        };
    }
}
