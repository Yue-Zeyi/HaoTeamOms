<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\h5\ShopSession;
use app\service\ShopCode;
use think\facade\Db;
use think\Request;

/**
 * C 端店铺入口验证
 *
 * GET /h5/entry/verify?shop=xxx&channel=yyy
 * 前端路径 /site/s/{shop} 与 /site/s/{shop}/c/{channel} 调用。
 */
class Entry extends BaseController
{
    public function verify(Request $request)
    {
        $shop = strtolower(trim((string) $request->param('shop', '')));
        $channel = strtolower(trim((string) $request->param('channel', '')));

        if ($shop === '' || !preg_match('/^[a-z0-9_-]{1,16}$/', $shop)) {
            return json_fail(403, '请通过店铺专属链接进入');
        }

        $owner = ShopCode::resolve($shop);
        if (!$owner['id']) {
            return json_fail(403, '店铺入口无效或已失效');
        }

        $channelCode = '';
        if ($channel !== '' && preg_match('/^[a-z0-9_-]{1,32}$/', $channel)) {
            $row = Db::name('sales_channels')
                ->where('code', $channel)
                ->field('id, status, owner_id')
                ->find();
            // 渠道必须启用；有负责人的渠道只能挂在该负责人自己的店铺下，
            // 防止把别人名下渠道拼到本店链接上抢业绩（owner_id 为空的公共渠道不限）
            $channelOwner = $row && $row['owner_id'] !== null ? (int) $row['owner_id'] : 0;
            if ($row && (int) $row['status'] === 1 && ($channelOwner === 0 || $channelOwner === (int) $owner['id'])) {
                $channelCode = $channel;
            }
        }

        [$token, $exp] = ShopSession::issue($shop, $channelCode);
        $response = json_ok([
            'shop' => $shop,
            'channel' => $channelCode,
            'owner_name' => $owner['name'],
            'owner_code' => $owner['code'],
            'expires_at' => date('Y-m-d H:i:s', $exp),
        ], '入口验证成功');
        // 带 Set-Cookie 的入口响应不可缓存，否则浏览器/代理可能复用旧响应而不建立会话
        $response->header(['Cache-Control' => 'no-store, private']);
        ShopSession::attachCookie($response, $request, $token, $exp);
        return $response;
    }
}
