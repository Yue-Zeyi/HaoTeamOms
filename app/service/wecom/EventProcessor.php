<?php
declare(strict_types=1);

namespace app\service\wecom;

use app\service\customer\CustomerService;
use think\facade\Db;
use think\facade\Log;

/**
 * 企业微信明文字典事件处理器
 *
 * 回调接收（已验签/解密）与失败重放共用同一份业务逻辑。
 */
final class EventProcessor
{
    /**
     * 重放处理失败的事件（processed=2）
     *
     * @return array{ok:int,failed:int,total:int}
     */
    public static function retryFailed(int $limit = 50, int $id = 0): array
    {
        $q = Db::name('wecom_events')->where('processed', 2);
        if ($id > 0) {
            $q->where('id', $id);
        }
        $rows = $q->order('id', 'asc')->limit(max(1, $limit))->select()->toArray();
        $ok = 0;
        $failed = 0;
        foreach ($rows as $row) {
            $event = json_decode((string) ($row['raw'] ?? ''), true);
            if (!is_array($event) || $event === []) {
                $failed++;
                Db::name('wecom_events')->where('id', (int) $row['id'])->update([
                    'error' => 'raw 不是有效 JSON，无法重放',
                    'processed_at' => date('Y-m-d H:i:s'),
                ]);
                continue;
            }
            try {
                self::apply($event);
                Db::name('wecom_events')->where('id', (int) $row['id'])->update([
                    'processed' => 1,
                    'processed_at' => date('Y-m-d H:i:s'),
                    'error' => null,
                ]);
                $ok++;
            } catch (\Throwable $e) {
                $failed++;
                Db::name('wecom_events')->where('id', (int) $row['id'])->update([
                    'processed_at' => date('Y-m-d H:i:s'),
                    'error' => mb_substr($e->getMessage(), 0, 500),
                ]);
            }
        }
        return ['ok' => $ok, 'failed' => $failed, 'total' => count($rows)];
    }

    public static function apply(array $event): void
    {
        $type = (string) ($event['Event'] ?? '');
        if ($type === 'change_contact') {
            self::applyContactChange($event);
            return;
        }
        if ($type === 'change_external_contact') {
            self::applyExternalContact($event);
            return;
        }
        // 企微标签库新增/修改/删除：整体重拉一次映射，保证标签 ID 能翻译成中文名
        if ($type === 'change_external_tag') {
            try {
                TagSync::pull();
            } catch (\Throwable $e) {
                Log::warning('[wecom] 标签库回调同步失败：' . $e->getMessage());
            }
        }
    }

    /** 通讯录变更：同步已绑定账号的姓名/失效状态 */
    private static function applyContactChange(array $event): void
    {
        $change = (string) ($event['ChangeType'] ?? '');
        $userid = (string) ($event['UserID'] ?? '');
        if ($userid === '') {
            return;
        }
        $admin = Db::name('admins')->where('wecom_userid', $userid)->find();
        if (!$admin) {
            return;
        }
        if ($change === 'delete_user') {
            Db::name('admins')->where('id', (int) $admin['id'])->update([
                'wecom_status'    => 2,
                'wecom_synced_at' => date('Y-m-d H:i:s'),
            ]);
            return;
        }
        if (in_array($change, ['create_user', 'update_user'], true)) {
            Db::name('admins')->where('id', (int) $admin['id'])->update([
                'wecom_name'      => mb_substr((string) ($event['Name'] ?? $admin['wecom_name'] ?? ''), 0, 50),
                'wecom_status'    => 1,
                'wecom_synced_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    /** 外部联系人添加/删除 */
    private static function applyExternalContact(array $event): void
    {
        $change = (string) ($event['ChangeType'] ?? '');
        $external = (string) ($event['ExternalUserID'] ?? '');
        $userid = (string) ($event['UserID'] ?? '');
        $state = (string) ($event['State'] ?? '');
        if ($external === '') {
            return;
        }

        // 客户资料/标签在企微侧被编辑时，按单客户回拉一次
        if (in_array($change, ['edit_external_contact', 'update_external_contact'], true)) {
            try {
                TagSync::pullCustomerByExternal($external);
            } catch (\Throwable $e) {
                Log::warning('[wecom] 客户标签回拉失败：' . $e->getMessage());
            }
            return;
        }

        $corp = (string) Config::all()['corp_id'];
        $admin = $userid !== ''
            ? Db::name('admins')->where('wecom_userid', $userid)->field('id,wecom_userid,name')->find()
            : null;
        $way = $state !== ''
            ? Db::name('wecom_contact_ways')->where('state_short', $state)->find()
            : null;
        if ($way) {
            $admin = $admin ?: Db::name('admins')->where('id', (int) $way['admin_id'])->field('id,wecom_userid,name')->find();
        }

        $customer = Db::name('customers')
            ->where('corp_id', $corp)
            ->where('external_userid', $external)
            ->find();

        if (in_array($change, ['del_external_contact', 'del_follow_user'], true)) {
            if ($customer && $admin) {
                CustomerService::removeStaff((int) $customer['id'], (int) $admin['id'], true);
            }
            return;
        }
        if (!in_array($change, ['add_external_contact', 'add_follow_user'], true)) {
            return;
        }

        $data = [
            'corp_id'          => $corp,
            'external_userid'  => $external,
            'name'             => (string) ($customer['name'] ?? ''),
            'avatar'           => (string) ($customer['avatar'] ?? ''),
            'gender'           => (int) ($customer['gender'] ?? 0),
            'service_admin_id' => $admin ? (int) $admin['id'] : 0,
            'source_channel_id' => $way ? (int) ($way['channel_id'] ?? 0) : 0,
            'source_state'     => $state,
            'source_type'      => $way ? 'contact_way' : 'manual',
            'wecom_added_at'   => date('Y-m-d H:i:s'),
            'relation_type'    => 'adder',
        ];

        if (Config::contactsReady()) {
            try {
                $res = (new Client('contacts'))->getExternalContact($external);
                $ext = (array) ($res['external_contact'] ?? []);
                if ($ext !== []) {
                    $data['name'] = (string) ($ext['name'] ?? $data['name']);
                    $data['avatar'] = (string) ($ext['avatar'] ?? $data['avatar']);
                    $data['gender'] = (int) ($ext['gender'] ?? $data['gender']);
                    $data['unionid'] = (string) ($ext['unionid'] ?? '');
                }
                $follow = (array) ($res['follow_user'] ?? []);
                if ($follow !== []) {
                    $first = (array) ($follow[0] ?? []);
                    $data['remark'] = (string) ($first['remark'] ?? '');
                    $data['wecom_tags'] = TagSync::normalizeTagIds((array) ($first['tags'] ?? []));
                }
            } catch (\Throwable $e) {
                Log::warning('[wecom] 拉取外部联系人详情失败：' . $e->getMessage());
            }
        }

        $customerId = CustomerService::upsertWecom($data);
        if (Config::all()['tag_sync_enabled'] && !empty($data['wecom_tags'])) {
            try {
                TagSync::applyToCustomer($customerId, (array) $data['wecom_tags']);
            } catch (\Throwable $e) {
                Log::warning('[wecom] 客户标签同步失败：' . $e->getMessage());
            }
        }
        if ($way) {
            Db::name('wecom_contact_ways')->where('id', (int) $way['id'])->inc('add_count')->update();
        }
    }
}
