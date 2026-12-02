<?php
declare(strict_types=1);

namespace app\middleware;

use app\service\Rbac;
use think\exception\HttpResponseException;
use think\Request;
use think\Response;

/**
 * 管理端权限校验（挂在 AdminAuth 之后）
 *
 * 只拦「写操作/高危动作」——列表类 GET 由控制器内 `Rbac::guard()` 判定 view 权限，
 * 避免把几十个 list 接口都堆进映射表。
 *
 * ⚠️ 新增写接口时必须在此登记（AGENTS.md「权限点同步准则」），
 *    未登记的接口默认**仅需登录**即可调用。
 */
class AdminRbac
{
    /**
     * 接口动作（小写）→ 权限点
     * 键为 pathinfo 末段，值为 Rbac::PERMISSIONS 中的权限点。
     */
    private const MAP = [
        // 账户管理
        'admin/save'            => 'admin.write',
        'admin/del'             => 'admin.write',
        'admin/status'          => 'admin.write',
        'admin/resetpassword'   => 'admin.write',
        'admin/permissions'     => 'admin.write',

        // 产品
        'product/save'          => 'product.write',
        'product/clone'         => 'product.write',
        'product/top'           => 'product.write',
        'product/status'        => 'product.write',
        'product/batchstatus'   => 'product.write',
        'product/del'           => 'product.del',
        'product/batchdel'      => 'product.del',
        'product/import'        => 'product.import',

        // 订单
        'order/update'          => 'order.edit',
        'order/note'            => 'order.note',
        'order/push'            => 'order.push',
        'order/cancel'          => 'order.cancel',
        'order/setexpress'      => 'order.express',
        'order/markactivated'   => 'order.activate',
        'order/uploadphoto'     => 'order.resend_photo',
        'order/resendphotos'    => 'order.resend_photo',
        'order/photolink'       => 'order.resend_photo',
        'order/queryupstream'   => 'order.push',
        'order/confirmupstream' => 'order.push',
        'order/checkonline'     => 'order.view',
        'order/checkexpress'    => 'order.view',
        'order/querypay'        => 'order.view',
        'order/batchpush'       => 'order.push',
        'order/batchnote'       => 'order.note',
        'order/batchreassign'   => 'follow.assign',
        'order/batchupdatestatus' => 'order.edit',
        'order/batcharchive'    => 'order.archive',
        'order/batchunarchive'  => 'order.archive',
        'order/purgepreview'    => 'order.purge',
        'order/batchpurge'      => 'order.purge',
        'order/refund'          => 'order.refund',
        'order/export'          => 'order.export',
        'order/blacklist'       => 'order.blacklist',
        'refund/approve'        => 'order.refund',
        'refund/reject'         => 'order.refund',

        // 客服跟进
        'follow/claim'          => 'follow.handle',
        'follow/complete'       => 'follow.handle',
        'follow/defer'          => 'follow.handle',
        'follow/skip'           => 'follow.skip',
        'follow/force'          => 'follow.force',
        'follow/reassign'       => 'follow.assign',
        'follow/start'          => 'follow.flow',
        'follow/flowsave'       => 'follow.flow',
        'follow/flowpublish'    => 'follow.flow',
        'follow/flowarchive'    => 'follow.flow',
        'follow/nodesave'       => 'follow.node',
        'follow/nodedelete'     => 'follow.node',

        // 销售渠道
        'sales/save'            => 'sales.write',
        'sales/status'          => 'sales.write',
        'sales/del'             => 'sales.del',

        // 上游渠道
        'channel/save'          => 'channel.write',
        'channel/status'        => 'channel.write',
        'channel/test'          => 'channel.test',
        'channel/del'           => 'channel.del',

        // 风控
        'blacklist/add'         => 'risk.write',
        'blacklist/edit'        => 'risk.write',
        'blacklist/fromorder'   => 'risk.write',
        'blacklist/toggle'      => 'risk.write',
        'blacklist/del'         => 'risk.write',

        // 系统设置
        'setting/testapizes'    => 'setting.api',
        'system/updateupgrade'  => 'system.update',
        'system/updaterollback' => 'system.update',
        'system/updateunlock'  => 'system.update',
        'storage/test'          => 'setting.storage',
        'storage/orphans'       => 'setting.storage',
        'cleanup/saveconfig'    => 'setting.cleanup',
        'cleanup/run'           => 'setting.cleanup',

        // 通知
        'notify/saveconfig'     => 'notify.admin',
        'notify/test'           => 'notify.admin',
        'notify/saveuser'       => 'notify.admin',
        'notify/retry'          => 'notify.admin',
    ];

    public function handle(Request $request, \Closure $next): Response
    {
        // 超管绕过
        if (!empty($request->isSuper)) {
            return $next($request);
        }

        $path = strtolower(trim($request->pathinfo(), '/'));
        // 去掉应用前缀后匹配
        $action = preg_replace('#^admin/#', '', $path);
        $permission = self::MAP[$action] ?? null;

        if ($permission !== null && !Rbac::can((int) $request->adminId, $permission)) {
            \app\service\AuditLog::warn($request, 'rbac.denied', '权限不足被拦截', [
                'permission' => $permission,
                'path'       => $path,
            ], ['category' => 'system']);
            throw new HttpResponseException(json_fail(403, '没有该操作权限，请联系管理员开通'));
        }

        return $next($request);
    }
}
