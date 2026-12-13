<?php
declare(strict_types=1);

namespace app\service\customer;

use app\service\notify\NotificationLink;
use app\service\notify\Push;
use app\service\notify\channels\WecomApp;
use app\service\wecom\Config;
use think\facade\Db;

/**
 * 客户转交通知（企微应用消息）
 *
 * 直接发给新旧服务人，避免他们不知道客户已经转走/转来。
 * 未绑定企微或企微未启用时静默跳过，不影响转交。
 */
final class CustomerNotify
{
    public static function transfer(int $customerId, int $oldAdminId, int $newAdminId): void
    {
        if (!Config::ready()
            || !\app\service\notify\Manager::enabled()
            || !\app\service\notify\Manager::channelAvailable('wecom_app')) {
            return;
        }
        $customer = Db::name('customers')->where('id', $customerId)->find();
        if (!$customer) {
            return;
        }
        $base = Config::siteBase();
        if ($base === '') {
            return;
        }
        $link = NotificationLink::wecomDeepLink($base, '/customers/list?customer_id=' . $customerId);
        $newName = self::adminName($newAdminId);
        $push = new Push(
            'customer.transfer',
            '客户转交：' . ($customer['name'] ?: '未命名客户'),
            '客户：' . ($customer['name'] ?: '未命名客户') . "\n"
            . '新服务人：' . $newName . "\n"
            . '请到「企微客户」查看客户资料与订单。',
            1,
            null,
            []
        );

        foreach (array_unique([$oldAdminId, $newAdminId]) as $adminId) {
            if ($adminId <= 0) {
                continue;
            }
            $admin = Db::name('admins')->where('id', $adminId)->where('status', 1)->find();
            $userid = trim((string) ($admin['wecom_userid'] ?? ''));
            if (!$admin || $userid === '' || (int) ($admin['wecom_status'] ?? 0) === 2) {
                continue;
            }
            try {
                (new WecomApp())->send($push, [
                    'admin_id'     => $adminId,
                    'wecom_userid' => $userid,
                    'link'         => $link,
                ]);
            } catch (\Throwable) {
                // 单条通知失败不影响转交
            }
        }
    }

    private static function adminName(int $adminId): string
    {
        if ($adminId <= 0) {
            return '未分配';
        }
        $admin = Db::name('admins')->where('id', $adminId)->field('name,username')->find();
        return $admin ? (string) ($admin['name'] ?: $admin['username']) : '未知';
    }
}
