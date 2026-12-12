<?php
declare(strict_types=1);

namespace app\service\wecom;

use think\facade\Db;

/**
 * 企业微信标签同步（P1）
 *
 * 拉取企微企业标签库 → wecom_tag_map；外部联系人的 follow_user.tags
 * 通过映射写入 customer_tags(tag_type=wecom)。
 */
final class TagSync
{
    /**
     * 拉取企业标签库并写入映射
     *
     * @return array{groups:int,tags:int}
     */
    public static function pull(): array
    {
        $res = (new Client('contacts'))->post('/cgi-bin/externalcontact/get_corp_tag_list', []);
        $groups = (array) ($res['tag_group'] ?? []);
        $now = date('Y-m-d H:i:s');
        $count = 0;
        foreach ($groups as $group) {
            $groupName = trim((string) ($group['group_name'] ?? ''));
            foreach ((array) ($group['tag'] ?? []) as $tag) {
                $id = trim((string) ($tag['id'] ?? ''));
                $name = trim((string) ($tag['name'] ?? ''));
                if ($id === '' || $name === '') {
                    continue;
                }
                // 同名标签用「分组-标签」区分，避免映射互相覆盖
                $local = $name;
                $dup = Db::name('wecom_tag_map')
                    ->where('local_tag', $name)
                    ->where('wecom_tag_id', '<>', $id)
                    ->count();
                if ($dup > 0 && $groupName !== '') {
                    $local = mb_substr($groupName . '-' . $name, 0, 50);
                }
                $row = Db::name('wecom_tag_map')->where('wecom_tag_id', $id)->find();
                if ($row) {
                    Db::name('wecom_tag_map')->where('id', (int) $row['id'])->update([
                        'local_tag' => $local,
                        'status' => 1,
                        'synced_at' => $now,
                    ]);
                } else {
                    Db::name('wecom_tag_map')->insert([
                        'wecom_tag_id' => $id,
                        'local_tag' => $local,
                        'status' => 1,
                        'synced_at' => $now,
                    ]);
                }
                $count++;
            }
        }
        return ['groups' => count($groups), 'tags' => $count];
    }

    /**
     * 把外部联系人的企微标签 ID 写入客户标签
     *
     * @param string[] $tagIds
     */
    public static function applyToCustomer(int $customerId, array $tagIds): void
    {
        if ($customerId <= 0) {
            return;
        }
        $tagIds = array_values(array_unique(array_filter(array_map('strval', $tagIds))));
        $names = [];
        if ($tagIds !== []) {
            $rows = Db::name('wecom_tag_map')->whereIn('wecom_tag_id', $tagIds)->where('status', 1)
                ->column('local_tag', 'wecom_tag_id');
            foreach ($tagIds as $id) {
                $name = trim((string) ($rows[$id] ?? ''));
                if ($name !== '') {
                    $names[$name] = true;
                }
            }
        }

        Db::name('customer_tags')->where('customer_id', $customerId)->where('tag_type', 'wecom')->delete();
        if ($names === []) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        foreach (array_keys($names) as $name) {
            $exists = Db::name('customer_tags')->where('customer_id', $customerId)->where('tag', $name)->find();
            if ($exists) {
                continue;
            }
            Db::name('customer_tags')->insert([
                'customer_id' => $customerId,
                'tag' => mb_substr((string) $name, 0, 50),
                'tag_type' => 'wecom',
                'created_at' => $now,
            ]);
        }
    }
}
