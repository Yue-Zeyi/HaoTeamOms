<?php
declare(strict_types=1);

namespace app\service\wecom;

use app\service\customer\CustomerService;
use think\facade\Db;

/**
 * 企业微信客户同步（回调丢失时的兜底）
 *
 * 按员工拉取 external_userid 列表，再逐个取详情写入 customers。
 * 企微接口有频率限制，命令支持 --limit 与 --dry-run。
 */
final class ContactSync
{
    /**
     * @return array{admins:int,seen:int,created:int,updated:int,failed:int,skipped:int,messages:array<int,string>}
     */
    public static function run(int $onlyAdmin = 0, int $limit = 100, bool $dryRun = false): array
    {
        $out = ['admins' => 0, 'seen' => 0, 'created' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => 0, 'messages' => []];
        if (!Config::contactsReady()) {
            $out['messages'][] = '企业微信客户联系未启用或 Secret 未配置';
            return $out;
        }

        $q = Db::name('admins')
            ->where('status', 1)
            ->whereNotNull('wecom_userid')
            ->where('wecom_userid', '<>', '')
            ->where('wecom_status', '<>', 2);
        if ($onlyAdmin > 0) {
            $q->where('id', $onlyAdmin);
        }
        $admins = $q->field('id,name,username,wecom_userid,shop_code')->select()->toArray();
        if ($admins === []) {
            $out['messages'][] = '没有已绑定企业微信的启用账户';
            return $out;
        }

        $client = new Client('contacts');
        $corp = (string) Config::all()['corp_id'];
        $now = date('Y-m-d H:i:s');

        // 先取「配置了客户联系功能的成员」，不在这个列表里的成员调用
        // externalcontact/list 会返回 84061（not external contact）。
        $followUsers = [];
        $followChecked = false;
        try {
            $followUsers = $client->getFollowUserList();
            $followChecked = true;
        } catch (\Throwable $e) {
            $out['messages'][] = '获取客户联系成员列表失败，改为逐个成员尝试：' . $e->getMessage();
        }
        if ($followChecked && $followUsers === []) {
            $out['messages'][] = '当前企业没有配置客户联系功能的成员，未同步任何客户';
            return $out;
        }

        foreach ($admins as $admin) {
            $adminId = (int) $admin['id'];
            $userid = (string) $admin['wecom_userid'];
            $out['admins']++;
            if ($followChecked && !in_array($userid, $followUsers, true)) {
                $out['skipped']++;
                $out['messages'][] = "#{$adminId} {$userid} 不在客户联系成员范围，已跳过";
                continue;
            }
            try {
                $list = $client->get('/cgi-bin/externalcontact/list', ['userid' => $userid]);
                $ids = (array) ($list['external_userid'] ?? []);
            } catch (\Throwable $e) {
                $out['failed']++;
                $hint = str_contains($e->getMessage(), '84061')
                    ? '（该成员未开通客户联系功能，请在企微「客户联系 → 权限配置 → 成员范围」中添加）'
                    : '';
                $out['messages'][] = "#{$adminId} {$userid} 拉取客户列表失败：{$e->getMessage()}{$hint}";
                continue;
            }

            foreach (array_slice($ids, 0, max(1, $limit)) as $external) {
                $external = (string) $external;
                if ($external === '') {
                    continue;
                }
                $out['seen']++;
                $exists = Db::name('customers')->where('corp_id', $corp)->where('external_userid', $external)->find();
                if ($dryRun) {
                    $out['messages'][] = ($exists ? 'would_update' : 'would_create') . " {$external}";
                    continue;
                }
                try {
                    $res = $client->getExternalContact($external);
                    $ext = (array) ($res['external_contact'] ?? []);
                    $follows = (array) ($res['follow_user'] ?? []);
                    $first = [];
                    foreach ($follows as $f) {
                        if ((string) ($f['userid'] ?? '') === $userid) {
                            $first = (array) $f;
                            break;
                        }
                    }
                    if ($first === [] && $follows !== []) {
                        $first = (array) $follows[0];
                    }

                    $customerId = CustomerService::upsertWecom([
                        'corp_id'           => $corp,
                        'external_userid'   => $external,
                        'name'              => (string) ($ext['name'] ?? ''),
                        'avatar'            => (string) ($ext['avatar'] ?? ''),
                        'gender'            => (int) ($ext['gender'] ?? 0),
                        'unionid'           => (string) ($ext['unionid'] ?? ''),
                        'remark'            => (string) ($first['remark'] ?? ''),
                        'service_admin_id'  => $adminId,
                        'source_state'      => (string) ($first['state'] ?? ''),
                        'source_type'       => 'import',
                        'wecom_added_at'    => !empty($first['createtime'])
                            ? date('Y-m-d H:i:s', (int) $first['createtime']) : $now,
                        'relation_type'     => 'adder',
                    ]);
                    if (Config::all()['tag_sync_enabled']) {
                        TagSync::applyToCustomer($customerId, (array) ($first['tags'] ?? []));
                    }
                    if ($exists) $out['updated']++; else $out['created']++;
                } catch (\Throwable $e) {
                    $out['failed']++;
                    $out['messages'][] = "{$external} 同步失败：{$e->getMessage()}";
                }
            }
        }

        return $out;
    }
}
