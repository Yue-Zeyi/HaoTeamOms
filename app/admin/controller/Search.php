<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\DataScope;
use app\service\OrderService;
use app\service\Rbac;
use think\facade\Cache;
use think\facade\Db;
use think\Request;

/**
 * 管理端全局快速搜索
 *
 * 只返回当前账号有权限、且在数据范围内的结果；每组最多 5 条。
 */
class Search extends BaseController
{
    /** GET /admin/search/quick?keyword= */
    public function quick(Request $request)
    {
        $keyword = trim((string) $request->get('keyword', ''));
        if (mb_strlen($keyword) < 2) {
            return json_ok(['groups' => [], 'keyword' => $keyword]);
        }
        if (mb_strlen($keyword) > 50) {
            $keyword = mb_substr($keyword, 0, 50);
        }

        // 简单限流：每账号每分钟 60 次
        $cacheKey = 'admin_search:' . (int) $request->adminId . ':' . intdiv(time(), 60);
        $count = (int) Cache::store('file')->get($cacheKey, 0);
        if ($count >= 60) {
            return json_fail(429, '搜索过于频繁，请稍后再试');
        }
        Cache::store('file')->set($cacheKey, $count + 1, 60);

        $groups = [];
        $adminId = (int) $request->adminId;
        $isSuper = !empty($request->isSuper);

        // ---- 订单 ----
        if ($isSuper || Rbac::can($adminId, 'order.view')) {
            $q = Db::name('orders')->alias('o')
                ->field('o.id,o.order_no,o.receiver_name,o.receiver_phone,o.status,o.product_snapshot,o.created_at');
            DataScope::applyOrder($q, $request);
            $canUpstream = $isSuper || \app\service\FieldPermission::canUpstreamInfo($adminId);
            $q->where(function ($w) use ($keyword, $canUpstream) {
                $w->where('o.order_no', $keyword)
                    ->whereOr('o.receiver_phone', $keyword)
                    ->whereOr('o.iccid', $keyword)
                    ->whereOr('o.express_no', $keyword)
                    ->whereOr('o.receiver_name', 'like', '%' . $keyword . '%');
                if ($canUpstream) {
                    $w->whereOr('o.channel_order_no', $keyword);
                }
            });
            $rows = $q->order('o.id', 'desc')->limit(5)->select()->toArray();
            $items = [];
            foreach ($rows as $row) {
                $snapshot = is_string($row['product_snapshot'] ?? null)
                    ? (json_decode((string) $row['product_snapshot'], true) ?: []) : [];
                $items[] = [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['order_no'] . ' · ' . (string) ($row['receiver_name'] ?: '未命名'),
                    'subtitle' => trim(implode(' · ', array_filter([
                        (string) ($snapshot['title'] ?? ''),
                        OrderService::STATUS_LABELS[(int) $row['status']] ?? '',
                        mask_phone((string) ($row['receiver_phone'] ?? '')),
                    ]))),
                    'url' => '/orders/list?orderNo=' . rawurlencode((string) $row['order_no']),
                ];
            }
            if ($items !== []) {
                $groups[] = ['type' => 'order', 'label' => '订单', 'items' => $items];
            }
        }

        // ---- 客户 ----
        if ($isSuper || Rbac::can($adminId, 'customer.view')) {
            $q = Db::name('customers')->alias('c')
                ->field('c.id,c.name,c.primary_phone,c.external_userid,c.status,c.source_type');
            DataScope::applyCustomer($q, $request, 'c');
            $q->where(function ($w) use ($keyword) {
                $w->whereLike('c.name', '%' . $keyword . '%')
                    ->whereOr('c.primary_phone', $keyword)
                    ->whereOr('c.external_userid', 'like', '%' . $keyword . '%');
            });
            $rows = $q->order('c.id', 'desc')->limit(5)->select()->toArray();
            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'id' => (int) $row['id'],
                    'title' => (string) ($row['name'] ?: '未命名客户'),
                    'subtitle' => trim(implode(' · ', array_filter([
                        mask_phone((string) ($row['primary_phone'] ?? '')),
                        (string) ($row['external_userid'] ?? ''),
                    ]))),
                    'url' => '/customers/list?customer_id=' . (int) $row['id'],
                ];
            }
            if ($items !== []) {
                $groups[] = ['type' => 'customer', 'label' => '客户', 'items' => $items];
            }
        }

        // ---- 产品 ----
        if ($isSuper || Rbac::can($adminId, 'product.view')) {
            $canUpstream = $isSuper || \app\service\FieldPermission::canUpstreamInfo($adminId);
            $fields = 'id,title,cover_img,status,operator,monthly_fee';
            if ($canUpstream) {
                $fields .= ',channel_product_code';
            }
            $q = Db::name('products')
                ->field($fields)
                ->where(function ($w) use ($keyword, $canUpstream) {
                    $w->whereLike('title', '%' . $keyword . '%');
                    if ($canUpstream) {
                        $w->whereOr('channel_product_code', 'like', '%' . $keyword . '%');
                    }
                });
            $rows = $q->order('id', 'desc')->limit(5)->select()->toArray();
            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['title'],
                    'subtitle' => trim(implode(' · ', array_filter([
                        $canUpstream ? (string) ($row['channel_product_code'] ?? '') : '',
                        (string) ($row['monthly_fee'] ?? '') !== '' ? '月租 ' . $row['monthly_fee'] : '',
                        $row['status'] == 1 ? '上架中' : '未上架',
                    ]))),
                    'url' => '/products/list?keyword=' . rawurlencode((string) $row['title']),
                ];
            }
            if ($items !== []) {
                $groups[] = ['type' => 'product', 'label' => '产品', 'items' => $items];
            }
        }

        // ---- 渠道 ----
        if ($isSuper || Rbac::can($adminId, 'channel.view')) {
            $q = Db::name('channels')
                ->field('id,name,code,status')
                ->where(function ($w) use ($keyword) {
                    $w->whereLike('name', '%' . $keyword . '%')
                        ->whereOr('code', 'like', '%' . $keyword . '%');
                });
            $rows = $q->order('id', 'desc')->limit(5)->select()->toArray();
            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['name'],
                    'subtitle' => (string) $row['code'] . ' · ' . ($row['status'] == 1 ? '启用' : '停用'),
                    'url' => '/channels/list?keyword=' . rawurlencode((string) $row['name']),
                ];
            }
            if ($items !== []) {
                $groups[] = ['type' => 'channel', 'label' => '渠道', 'items' => $items];
            }
        }

        return json_ok(['groups' => $groups, 'keyword' => $keyword]);
    }
}
