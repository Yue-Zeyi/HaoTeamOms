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
        'admin/unlock'          => 'admin.write',
        'admin/resetpassword'   => 'admin.write',
        'admin/permissions'     => 'admin.write',

        // 产品
        'product/save'          => 'product.write',
        'product/clone'         => 'product.write',
        'product/top'           => 'product.write',
        'product/sortmove'      => 'product.write',
        'product/sortbatch'     => 'product.write',
        'product/sortsave'      => 'product.write',
        'product/sortreorder'   => 'product.write',
        'product/sortrule'      => 'product.write',
        'product/status'        => 'product.write',
        'product/batchstatus'   => 'product.write',
        'product/del'           => 'product.del',
        'product/batchdel'      => 'product.del',
        'product/import'        => 'product.import',
        'product/importall'     => 'product.import',
        'product/importtaskcancel' => 'product.import',
        'product/importtaskretry' => 'product.import',

        // 订单
        'order/update'          => 'order.edit',
        'order/note'            => 'order.note',
        'order/push'            => 'order.push',
        'order/cancel'          => 'order.cancel',
        'order/setexpress'      => 'order.express',
        'order/markactivated'   => 'order.activate',
        'order/settle'          => 'order.settle',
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
        'export/create'         => 'export.create',
        'export/delete'         => 'export.create',
        'export/retry'          => 'export.create',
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

        // 客户管理
        'customer/save'         => 'customer.edit',
        'customer/status'       => 'customer.edit',
        'customer/note'         => 'customer.edit',
        'customer/tags'         => 'customer.tags',
        'customer/pushtags'     => 'customer.tags',
        'customer/transfer'     => 'customer.transfer',
        'customer/merge'        => 'customer.merge',
        'customer/bindorders'   => 'customer.bind',
        'customer/unbindorders' => 'customer.bind',
        'customer/link'         => 'customer.link',

        // 销售渠道
        'openapi/clientsave'     => 'openapi.manage',
        'openapi/rotatekey'      => 'openapi.manage',
        'openapi/deleteclient'   => 'openapi.manage',
        'openapi/clientpricing'  => 'openapi.manage',
        'openapi/callbackresend' => 'openapi.manage',
        'openapi/savedocpassword' => 'openapi.manage',
        'openapi/balanceadjust'  => 'openapi.balance',
        'sales/save'            => 'sales.write',
        'sales/status'          => 'sales.write',
        'sales/del'             => 'sales.del',

        // 上游渠道
        'channel/save'          => 'channel.write',
        'channel/status'        => 'channel.write',
        'channel/syncconfig'    => 'channel.write',
        'channel/syncoffline'   => 'product.sync',
        'channel/synctaskcancel' => 'product.sync',
        'channel/test'          => 'channel.test',
        'channel/del'           => 'channel.del',
        'channel/rotatetoken'   => 'channel.write',
        'log/debugstart'        => 'channel.log_sensitive',
        'log/debugstop'         => 'channel.log_sensitive',

        // 风控
        'blacklist/add'         => 'risk.write',
        'blacklist/edit'        => 'risk.write',
        'blacklist/toggle'      => 'risk.write',
        'blacklist/del'         => 'risk.write',

        // 系统设置
        'setting/testapizes'    => 'setting.api',
        'setting/testaddress'   => 'setting.api',
        'ai/test'               => 'setting.api',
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

        // 企业微信
        'wecom/test'            => 'setting.wecom',
        'wecom/retryevents'     => 'setting.wecom',
        'wecom/synctags'        => 'setting.wecom',
        'wecom/synccustomers'   => 'wecom.sync',
        'wecom/bindticket'      => 'admin.write',
        'wecomsidebar/tags'     => 'customer.tags',
        'wecomsidebar/pushtags' => 'customer.tags',
        'wecomsidebar/synccustomer' => 'wecom.sidebar',
        'wecomsidebar/sendpayload'  => 'customer.link',
        'wecomsidebar/note'     => 'customer.edit',
        'wecomsidebar/transfer' => 'customer.transfer',
        'wecomsidebar/complete' => 'follow.handle',
        'wecomsidebar/defer'    => 'follow.handle',
        'wecomsidebar/link'     => 'customer.link',
        'wecomsidebar/productcard' => 'customer.link',
        'wecom/bind'            => 'admin.write',
        'wecom/unbind'          => 'admin.write',
    ];

    /**
     * 由控制器内部自行鉴权的写接口
     *
     * 这些接口要么按配置 key 逐项校验（setting/save），要么只能操作自己的数据
     * （myShop / 通知 / 海报模板），不能简单映射成单一权限点。
     */
    private const SELF_GUARDED = [
        'login/login',
        'login/changepassword',
        'captcha/config', 'captcha/verify', 'captcha/challenge', 'captcha/image',
        'setting/save', 'setting/secret',
        'notify/savemy', 'notify/read',
        'saved-view/save', 'saved-view/delete', 'saved-view/setdefault',
        'admin/savemyshop',
        'poster_template/save', 'poster_template/del', 'poster_template/setdefault',
        'upload/image', 'upload/batch',
        'ai/generate',
        'share/saveposterconfig',
        'follow/flowvalidate',
        'cleanup/preview',
        // 订单拉黑：允许 order.blacklist 或 risk.write，控制器内做 guardAny
        'blacklist/fromorder',
        // 企微 OAuth 一次性凭证换 JWT（公开接口，本身靠一次性 token 鉴权）
        'wecom/exchange',
        // 只能为自己的账户生成活码
        'wecom/contactway',
    ];

    public function handle(Request $request, \Closure $next): Response
    {
        // 超管绕过
        if (!empty($request->isSuper)) {
            return $next($request);
        }

        $path = strtolower(trim($request->pathinfo(), '/'));
        // 路由允许 .html 后缀，权限表却按物理路径查；不剥后缀会导致
        // /admin/product/save.html 绕过 MAP，配合 _method 覆盖即可执行写操作。
        $path = preg_replace('/\.[a-z0-9]+$/i', '', $path) ?? $path;
        // 多应用模式 pathinfo 可能是 controller/action，也可能仍带 admin/ 前缀
        $action = str_starts_with($path, 'admin/') ? substr($path, 6) : $path;
        $permission = self::MAP[$path] ?? self::MAP[$action] ?? null;

        if ($permission !== null && !Rbac::can((int) $request->adminId, $permission)) {
            \app\service\AuditLog::warn($request, 'rbac.denied', '权限不足被拦截', [
                'permission' => $permission,
                'path'       => $path,
            ], ['category' => 'system']);
            throw new HttpResponseException(json_fail(403, '没有该操作权限，请联系管理员开通'));
        }

        // 默认拒绝：未登记的写接口不再“仅需登录”放行，避免新接口忘登记即越权
        $method = strtoupper($request->method(true));
        if ($permission === null
            && !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)
            && !in_array($path, self::SELF_GUARDED, true)
            && !in_array($action, self::SELF_GUARDED, true)) {
            \app\service\AuditLog::warn($request, 'rbac.unregistered', '未登记的写接口被默认拒绝', [
                'method' => $method,
                'path'   => $path,
            ], ['category' => 'system']);
            throw new HttpResponseException(json_fail(403, '接口未登记权限，已默认拒绝'));
        }

        return $next($request);
    }
}
