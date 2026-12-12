<?php
declare(strict_types=1);

namespace app\service\customer;

use app\service\SettingService;
use app\service\ShopCode;
use RuntimeException;
use think\facade\Db;

/**
 * 客户档案服务
 *
 * 客户来源：
 *   1. 企业微信外部联系人回调（主）
 *   2. 专属链接进入后下单（link）
 *   3. 下单手机号唯一匹配已有客户（phone）
 */
final class CustomerService
{
    public const MATCH_UNMATCHED = 'unmatched';
    public const MATCH_PENDING   = 'pending';
    public const MATCH_AUTO      = 'auto';
    public const MATCH_MANUAL    = 'manual';
    public const MATCH_LINK      = 'link';

    /** 手机号归一化：只留数字；13 位且以 86 开头时去掉国家码 */
    public static function normalizePhone(string $phone): string
    {
        $p = preg_replace('/\D/', '', $phone) ?? '';
        if (strlen($p) === 13 && str_starts_with($p, '86')) {
            $p = substr($p, 2);
        }
        return $p;
    }

    /** 从身份证推算年龄（仅用于客户画像，不写入订单） */
    public static function ageFromIdcard(string $idcard): ?int
    {
        if (strlen($idcard) !== 18) {
            return null;
        }
        $birth = substr($idcard, 6, 8);
        if (!preg_match('/^\d{8}$/', $birth)) {
            return null;
        }
        $y = (int) substr($birth, 0, 4);
        $m = (int) substr($birth, 4, 2);
        $d = (int) substr($birth, 6, 2);
        if (!checkdate($m, $d, $y)) {
            return null;
        }
        $age = (int) date('Y') - $y;
        if ((int) date('md') < $m * 100 + $d) {
            $age--;
        }
        return $age >= 0 && $age <= 120 ? $age : null;
    }

    /**
     * 企业微信外部联系人 upsert
     *
     * @param array $data corp_id/external_userid/name/avatar/gender/remark/unionid
     *                    service_admin_id/source_channel_id/source_state/source_type
     * @return int customer_id
     */
    public static function upsertWecom(array $data): int
    {
        $corp = self::safeString($data['corp_id'] ?? '', 64);
        $external = self::safeString($data['external_userid'] ?? '', 64);
        if ($external === '') {
            throw new RuntimeException('缺少外部联系人 ID');
        }

        $now = date('Y-m-d H:i:s');
        $existing = Db::name('customers')
            ->where('corp_id', $corp)
            ->where('external_userid', $external)
            ->find();

        $fields = [
            'name'              => self::safeString($data['name'] ?? '', 100),
            'avatar'            => self::safeString($data['avatar'] ?? '', 500),
            'gender'            => max(0, min(2, is_scalar($data['gender'] ?? 0) ? (int) $data['gender'] : 0)),
            'staff_remark'      => self::safeString($data['remark'] ?? '', 100),
            'unionid'           => self::safeString($data['unionid'] ?? '', 64),
            'last_active_at'    => $now,
        ];

        if ($existing) {
            $id = (int) $existing['id'];
            // 只覆盖有值的字段，避免同步接口偶尔缺字段把已有资料清空
            $update = [];
            foreach ($fields as $k => $v) {
                if ($v !== '' && $v !== null && $v !== 0) {
                    $update[$k] = $v;
                }
            }
            $update['updated_at'] = $now;
            if (empty($existing['wecom_added_at'])) {
                $update['wecom_added_at'] = self::safeString($data['wecom_added_at'] ?? '', 19) ?: $now;
            }
            if (empty($existing['source_state']) && !empty($data['source_state'])) {
                $update['source_state'] = self::safeString($data['source_state'], 64);
            }
            if (empty($existing['source_channel_id']) && !empty($data['source_channel_id'])) {
                $update['source_channel_id'] = is_scalar($data['source_channel_id']) ? (int) $data['source_channel_id'] : null;
            }
            if (empty($existing['source_type']) && !empty($data['source_type'])) {
                $update['source_type'] = self::safeString($data['source_type'], 20);
            }
            if (empty($existing['service_admin_id']) && !empty($data['service_admin_id'])) {
                $update['service_admin_id'] = is_scalar($data['service_admin_id']) ? (int) $data['service_admin_id'] : null;
            }
            Db::name('customers')->where('id', $id)->update($update);
        } else {
            $id = (int) Db::name('customers')->insertGetId(array_merge($fields, [
                'corp_id'          => $corp,
                'external_userid'  => $external,
                'service_admin_id' => !empty($data['service_admin_id']) && is_scalar($data['service_admin_id'])
                    ? (int) $data['service_admin_id'] : null,
                'promo_admin_id'   => null,
                'source_channel_id' => !empty($data['source_channel_id']) && is_scalar($data['source_channel_id'])
                    ? (int) $data['source_channel_id'] : null,
                'source_state'     => self::safeString($data['source_state'] ?? '', 64) ?: null,
                'source_type'      => self::safeString($data['source_type'] ?? 'contact_way', 20) ?: 'contact_way',
                'status'           => 1,
                'wecom_added_at'   => self::safeString($data['wecom_added_at'] ?? '', 19) ?: $now,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]));
        }

        $relationAdmin = is_scalar($data['service_admin_id'] ?? 0) ? (int) $data['service_admin_id'] : 0;
        if ($relationAdmin > 0) {
            self::upsertStaff($id, $relationAdmin, self::safeString($data['relation_type'] ?? 'adder', 20) ?: 'adder', $now);
        }

        return $id;
    }

    /** 企微接口偶尔返回数组/对象，统一转成安全字符串 */
    private static function safeString(mixed $value, int $limit = 0): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $text = trim((string) $value);
        return $limit > 0 ? mb_substr($text, 0, $limit) : $text;
    }

    public static function upsertStaff(int $customerId, int $adminId, string $relation = 'service', string $addedAt = ''): void
    {
        if ($customerId <= 0 || $adminId <= 0) {
            return;
        }
        $now = $addedAt !== '' ? $addedAt : date('Y-m-d H:i:s');
        $row = Db::name('customer_staff')
            ->where('customer_id', $customerId)
            ->where('admin_id', $adminId)
            ->find();
        if ($row) {
            Db::name('customer_staff')->where('id', (int) $row['id'])->update([
                'status'     => 1,
                'deleted_at' => null,
            ]);
            return;
        }
        Db::name('customer_staff')->insert([
            'customer_id'   => $customerId,
            'admin_id'      => $adminId,
            'relation_type' => $relation ?: 'service',
            'is_primary'    => 1,
            'added_at'      => $now,
            'status'        => 1,
        ]);
    }

    /** 员工删除外部联系人后，解除关系并顺延服务人 */
    public static function removeStaff(int $customerId, int $adminId, bool $externalDeleted = false): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('customer_staff')
            ->where('customer_id', $customerId)
            ->where('admin_id', $adminId)
            ->update(['status' => 0, 'deleted_at' => $now]);

        $customer = Db::name('customers')->where('id', $customerId)->find();
        if (!$customer) {
            return;
        }

        $update = ['last_active_at' => $now, 'updated_at' => $now];
        if ((int) ($customer['service_admin_id'] ?? 0) === $adminId) {
            $next = Db::name('customer_staff')
                ->where('customer_id', $customerId)
                ->where('status', 1)
                ->order('is_primary', 'desc')
                ->order('id', 'asc')
                ->value('admin_id');
            $update['service_admin_id'] = $next ? (int) $next : null;
        }
        if ($externalDeleted) {
            $active = Db::name('customer_staff')
                ->where('customer_id', $customerId)
                ->where('status', 1)
                ->count();
            // 客户把员工删了不等于客户档案删除；保留档案，仅标记最近状态
            if ($active === 0) {
                $update['status'] = 1;
            }
        }
        Db::name('customers')->where('id', $customerId)->update($update);
    }

    /**
     * 下单时决定客户关联方式
     *
     * @return array{customer_id:?int,service_admin_id:?int,service_admin_name:?string,customer_match_status:string,customer_link_source:?string,customer_phone_mismatch:int,attribution_conflict:int}
     */
    public static function matchForOrder(
        string $phone,
        int $promoUserId = 0,
        int $customerId = 0,
        int $customerAdminId = 0
    ): array {
        $norm = self::normalizePhone($phone);
        $out = [
            'customer_id'             => null,
            'service_admin_id'        => null,
            'service_admin_name'      => null,
            'customer_match_status'   => self::MATCH_UNMATCHED,
            'customer_link_source'    => null,
            'customer_phone_mismatch' => 0,
            'attribution_conflict'    => 0,
            '_customer_primary_phone' => '',
        ];

        $customer = null;
        if ($customerId > 0) {
            $customer = Db::name('customers')->where('id', $customerId)->where('status', 1)->find();
            if ($customer) {
                $out['customer_match_status'] = self::MATCH_LINK;
                $out['customer_link_source'] = 'link';
                $out['service_admin_id'] = (int) ($customer['service_admin_id'] ?? 0) ?: ($customerAdminId ?: null);
                $out['_customer_primary_phone'] = (string) ($customer['primary_phone'] ?? '');
                if ($out['_customer_primary_phone'] !== ''
                    && self::normalizePhone($out['_customer_primary_phone']) !== $norm) {
                    $out['customer_phone_mismatch'] = 1;
                }
            }
        }

        $autoLink = (bool) (\app\service\wecom\Config::all()['auto_link_enabled'] ?? true);
        if (!$customer && $autoLink) {
            $rows = Db::name('customer_phones')->alias('p')
                ->join('customers c', 'c.id = p.customer_id')
                ->where('p.phone_normalized', $norm)
                ->where('c.status', 1)
                ->field('c.id,c.service_admin_id,c.primary_phone')
                ->select()->toArray();
            $unique = [];
            foreach ($rows as $r) {
                $unique[(int) $r['id']] = $r;
            }
            if (count($unique) === 1) {
                $customer = array_values($unique)[0];
                $out['customer_match_status'] = self::MATCH_AUTO;
                $out['customer_link_source'] = 'phone';
            } elseif (count($unique) > 1) {
                $out['customer_match_status'] = self::MATCH_PENDING;
                $out['customer_link_source'] = 'phone';
            }
        }

        if ($customer) {
            $out['customer_id'] = (int) $customer['id'];
            $out['service_admin_id'] = (int) ($customer['service_admin_id'] ?? 0) ?: $out['service_admin_id'];
            if ($out['service_admin_id']) {
                $adm = Db::name('admins')->where('id', (int) $out['service_admin_id'])->field('name,username')->find();
                $out['service_admin_name'] = $adm ? (string) ($adm['name'] ?: $adm['username']) : null;
            }
            if ($promoUserId > 0 && $out['service_admin_id'] > 0 && $promoUserId !== (int) $out['service_admin_id']) {
                $out['attribution_conflict'] = 1;
            }
        }

        return $out;
    }

    /** 订单落库后补手机号、统计、首次关联时间 */
    public static function afterOrderCreated(int $orderId, array $order, ?array $match = null): void
    {
        $customerId = (int) ($order['customer_id'] ?? 0);
        if ($customerId <= 0) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $phone = self::normalizePhone((string) ($order['receiver_phone'] ?? ''));
        if ($phone !== '') {
            self::addPhone($customerId, $phone, 'order', false);
        }

        $customer = Db::name('customers')->where('id', $customerId)->field('primary_phone,service_admin_id')->find();
        $set = [
            'last_active_at' => $now,
            'updated_at'     => $now,
        ];
        if ($customer && empty($customer['primary_phone']) && $phone !== '') {
            $set['primary_phone'] = $phone;
        }
        $amount = ((int) ($order['pay_status'] ?? 0) === 1) ? (float) ($order['pay_amount'] ?? 0) : 0;
        Db::name('customers')->where('id', $customerId)->update(array_merge($set, [
            'order_count'      => Db::raw('order_count + 1'),
            'order_amount'     => Db::raw('order_amount + ' . $amount),
            'order_commission' => Db::raw('order_commission + ' . (float) ($order['commission'] ?? 0)),
            'last_order_at'    => $now,
        ]));

        if (!empty($match['service_admin_id']) && $customer && empty($customer['service_admin_id'])) {
            Db::name('customers')->where('id', $customerId)->update([
                'service_admin_id' => (int) $match['service_admin_id'],
            ]);
        }
        if (!empty($order['customer_link_source'])) {
            Db::name('orders')->where('id', $orderId)->update([
                'customer_linked_at' => $now,
            ]);
        }
        self::syncAutoTags($customerId);
    }

    /** 客户手机号唯一索引防重复；source 只记第一次来源 */
    public static function addPhone(int $customerId, string $phone, string $source, bool $primary = false): void
    {
        $norm = self::normalizePhone($phone);
        if ($customerId <= 0 || $norm === '') {
            return;
        }
        $exists = Db::name('customer_phones')
            ->where('customer_id', $customerId)
            ->where('phone_normalized', $norm)
            ->find();
        if ($exists) {
            return;
        }
        Db::name('customer_phones')->insert([
            'customer_id'      => $customerId,
            'phone'            => $phone,
            'phone_normalized' => $norm,
            'source'           => $source,
            'is_primary'       => $primary ? 1 : 0,
            'created_at'       => date('Y-m-d H:i:s'),
        ]);
        if ($primary) {
            Db::name('customers')->where('id', $customerId)->where(function ($q) {
                $q->whereNull('primary_phone')->whereOr('primary_phone', '');
            })->update(['primary_phone' => $norm]);
        }
    }

    /** 重新汇总客户订单统计（详情页/定时修复用） */
    public static function refreshStats(int $customerId): void
    {
        $row = Db::name('orders')
            ->where('customer_id', $customerId)
            ->field("COUNT(*) AS cnt, SUM(CASE WHEN pay_status = 1 THEN pay_amount ELSE 0 END) AS amount, SUM(COALESCE(commission, 0)) AS commission, MAX(created_at) AS last_at")
            ->find();
        Db::name('customers')->where('id', $customerId)->update([
            'order_count'      => (int) ($row['cnt'] ?? 0),
            'order_amount'     => (float) ($row['amount'] ?? 0),
            'order_commission' => (float) ($row['commission'] ?? 0),
            'last_order_at'    => $row['last_at'] ?? null,
        ]);
    }

    /**
     * 自动标签：最近订单的省/市、成交状态、销售渠道
     *
     * 只维护 tag_type=auto，不碰手工/企微标签；同名标签已存在时跳过。
     */
    public static function syncAutoTags(int $customerId): void
    {
        if ($customerId <= 0) {
            return;
        }
        $latest = Db::name('orders')->where('customer_id', $customerId)
            ->field('receiver_province,receiver_city,promo_channel_name,pay_status,status')
            ->order('id', 'desc')->find();
        $tags = [];
        if ($latest) {
            if (!empty($latest['receiver_province'])) $tags[] = (string) $latest['receiver_province'];
            if (!empty($latest['receiver_city'])) $tags[] = (string) $latest['receiver_city'];
            if (!empty($latest['promo_channel_name'])) $tags[] = (string) $latest['promo_channel_name'];
        }
        $paid = Db::name('orders')->where('customer_id', $customerId)->where('pay_status', 1)->count();
        $tags[] = $paid > 0 ? '已成交' : '待成交';
        $tags = array_values(array_unique(array_filter(array_map(
            fn($v) => mb_substr(trim((string) $v), 0, 50),
            $tags
        ))));

        Db::name('customer_tags')->where('customer_id', $customerId)->where('tag_type', 'auto')->delete();
        $now = date('Y-m-d H:i:s');
        foreach ($tags as $tag) {
            $exists = Db::name('customer_tags')->where('customer_id', $customerId)->where('tag', $tag)->find();
            if ($exists) {
                continue;
            }
            Db::name('customer_tags')->insert([
                'customer_id' => $customerId,
                'tag' => $tag,
                'tag_type' => 'auto',
                'created_at' => $now,
            ]);
        }
    }

    /** 首次拿到身份证时补客户年龄（只补空值，不覆盖人工修改） */
    public static function maybeSetAge(int $customerId, string $idcard): void
    {
        if ($customerId <= 0) {
            return;
        }
        $age = self::ageFromIdcard($idcard);
        if ($age === null) {
            return;
        }
        Db::name('customers')->where('id', $customerId)->where(function ($q) {
            $q->whereNull('age')->whereOr('age', 0);
        })->update(['age' => $age]);
    }

    /**
     * 生成专属下单链接
     *
     * @return array{url:string,path:string,token:string,expires_at:string}
     */
    public static function createLink(int $customerId, int $adminId, ?int $productId = null, int $days = 7): array
    {
        $customer = Db::name('customers')->where('id', $customerId)->where('status', 1)->find();
        if (!$customer) {
            throw new RuntimeException('客户不存在或已停用');
        }
        $admin = Db::name('admins')->where('id', $adminId)->field('id,shop_code,status')->find();
        if (!$admin || (int) $admin['status'] !== 1) {
            throw new RuntimeException('账户不存在或已停用');
        }
        $shop = (string) ($admin['shop_code'] ?? '');
        if ($shop === '') {
            $shop = ShopCode::ensure($adminId);
        }

        $days = max(1, min(30, $days));
        $token = bin2hex(random_bytes(24));
        $exp = time() + $days * 86400;
        Db::name('wecom_link_tokens')->insert([
            'token_hash'  => hash('sha256', $token),
            'customer_id' => $customerId,
            'admin_id'    => $adminId,
            'shop_code'   => $shop,
            'product_id'  => $productId ?: null,
            'expires_at'  => date('Y-m-d H:i:s', $exp),
            'used_count'  => 0,
            'created_at'  => date('Y-m-d H:i:s'),
        ]);

        $path = '/site/s/' . rawurlencode($shop);
        if ($productId) {
            $path .= '/product/' . (int) $productId;
        }
        $path .= '?wct=' . $token;
        $base = rtrim((string) SettingService::get('site_url', ''), '/');
        return [
            'url'        => ($base !== '' ? $base : '') . $path,
            'path'       => $path,
            'token'      => $token,
            'expires_at' => date('Y-m-d H:i:s', $exp),
        ];
    }

    /**
     * 校验专属链接 token（H5 入口用）
     *
     * @return array{customer_id:int,admin_id:int,shop:string,name:string}|null
     */
    public static function resolveLinkToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '' || !preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        $row = Db::name('wecom_link_tokens')
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>=', date('Y-m-d H:i:s'))
            ->find();
        if (!$row) {
            return null;
        }
        $customer = Db::name('customers')->where('id', (int) $row['customer_id'])->where('status', 1)->find();
        if (!$customer) {
            return null;
        }
        Db::name('wecom_link_tokens')->where('id', (int) $row['id'])->inc('used_count')->update();
        Db::name('customers')->where('id', (int) $customer['id'])->update([
            'last_active_at' => date('Y-m-d H:i:s'),
        ]);
        return [
            'customer_id' => (int) $customer['id'],
            'admin_id'    => (int) $row['admin_id'],
            'shop'        => (string) $row['shop_code'],
            'name'        => (string) ($customer['name'] ?? ''),
        ];
    }
}
