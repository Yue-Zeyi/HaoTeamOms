<?php
declare(strict_types=1);

namespace app\service\wecom;

use app\service\ShopCode;
use RuntimeException;
use think\facade\Db;

/**
 * 企业微信「联系我」活码
 *
 * 一个员工一个活码，state 是本系统的短码；客户扫码添加后，
 * change_external_contact 回调里的 State 可反查员工与销售渠道。
 */
final class ContactWay
{
    /**
     * 为员工创建活码（已存在则直接返回）
     *
     * @return array{id:int,state:string,qr_code:string,config_id:string}
     */
    public static function ensureForAdmin(int $adminId, ?int $channelId = null, string $name = ''): array
    {
        if (!Config::contactsReady()) {
            throw new RuntimeException('企业微信客户联系未启用或 Secret 未配置');
        }
        $admin = Db::name('admins')->where('id', $adminId)->find();
        if (!$admin || (int) $admin['status'] !== 1) {
            throw new RuntimeException('账户不存在或已停用');
        }
        $userid = trim((string) ($admin['wecom_userid'] ?? ''));
        if ($userid === '' || (int) ($admin['wecom_status'] ?? 0) === 2) {
            throw new RuntimeException('该账户尚未绑定企业微信成员');
        }

        $shop = (string) ($admin['shop_code'] ?? '');
        if ($shop === '') {
            $shop = ShopCode::ensure($adminId);
        }

        $existing = Db::name('wecom_contact_ways')
            ->where('admin_id', $adminId)
            ->where('status', 1)
            ->where(function ($q) use ($channelId) {
                if ($channelId) {
                    $q->where('channel_id', $channelId);
                } else {
                    $q->whereNull('channel_id')->whereOr('channel_id', 0);
                }
            })
            ->find();
        if ($existing) {
            $existingQr = (string) ($existing['qr_code'] ?? '');
            // 旧版本用 scene=1 创建（小程序场景）不会返回 qr_code；
            // 或曾用 qrImg?key= 拼过错误二维码。这两类记录直接作废，重新建 scene=2 的活码。
            $invalidQr = $existingQr === ''
                || str_contains($existingQr, 'open.work.weixin.qq.com/wwopen/sso/qrImg');
            if (!$invalidQr) {
                return [
                    'id'        => (int) $existing['id'],
                    'state'     => (string) $existing['state_short'],
                    'qr_code'   => $existingQr,
                    'config_id' => trim((string) ($existing['config_id'] ?? '')),
                ];
            }
            Db::name('wecom_contact_ways')->where('id', (int) $existing['id'])->update([
                'status' => 0,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $state = 'cw_' . bin2hex(random_bytes(6));
        $payload = [
            'type'        => 1,
            'scene'       => 2,
            'skip_verify' => true,
            'state'       => $state,
            'user'        => [$userid],
            'remark'      => mb_substr($name !== '' ? $name : ('客户添加 ' . ($admin['name'] ?: $admin['username'])), 0, 30),
        ];
        $res = (new Client('contacts'))->createContactWay($payload);
        $configId = trim((string) ($res['config_id'] ?? ''));
        $qr = trim((string) ($res['qr_code'] ?? ''));
        if ($configId === '') {
            throw new RuntimeException('企业微信未返回活码 config_id，请检查客户联系接口权限');
        }
        // 官方文档：qr_code 仅在 scene=2（通过二维码联系）时返回
        if ($qr === '') {
            throw new RuntimeException('企业微信未返回活码二维码，请确认接口使用 scene=2 且客户联系权限正常');
        }

        $now = date('Y-m-d H:i:s');
        $id = (int) Db::name('wecom_contact_ways')->insertGetId([
            'admin_id'    => $adminId,
            'shop_code'   => $shop,
            'channel_id'  => $channelId ?: null,
            'state_short' => $state,
            'config_id'   => $configId,
            'qr_code'     => $qr,
            'name'        => mb_substr($name, 0, 100) ?: null,
            'type'        => 1,
            'status'      => 1,
            'add_count'   => 0,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        return ['id' => $id, 'state' => $state, 'qr_code' => $qr, 'config_id' => $configId];
    }
}
