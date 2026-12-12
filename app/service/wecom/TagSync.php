<?php
declare(strict_types=1);

namespace app\service\wecom;

use RuntimeException;
use think\facade\Cache;
use think\facade\Db;

/**
 * 企业微信客户标签同步
 *
 * 三个动作要分清：
 *   1. pull()               拉取企微标签库 → wecom_tag_map（只同步标签定义，不动客户）
 *   2. applyToCustomer()    企微客户身上的标签 ID → 本地 customer_tags(tag_type=wecom)
 *   3. pushCustomerTags()   本地手工标签 → 企微客户（自动创建缺失标签 + mark_tag）
 */
final class TagSync
{
    /** 本地新建标签默认放到这个企微分组（优先跟随系统名称） */
    private const LOCAL_GROUP = 'HaoTeam OMS';

    private static function localGroupName(): string
    {
        $name = trim((string) \app\service\SettingService::get('site_name', ''));
        return $name !== '' ? mb_substr($name, 0, 20) : self::LOCAL_GROUP;
    }

    /** 当前请求内复用企微标签库，避免反复请求 */
    private static ?array $corpTags = null;

    /** 本请求是否已经尝试过自动补拉标签库，避免批量同步时反复请求 */
    private static bool $pullAttempted = false;

    /**
     * 拉取企业标签库并写入映射
     *
     * @return array{groups:int,tags:int}
     */
    public static function pull(): array
    {
        $groups = self::corpTags(true);
        $now = date('Y-m-d H:i:s');
        $count = 0;
        $seen = [];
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
                self::saveMap($id, $local, $now);
                $seen[] = $id;
                $count++;
            }
        }

        // 企微已删除的标签：保留映射但置为停用，历史数据仍可追溯
        if ($seen !== []) {
            Db::name('wecom_tag_map')
                ->whereNotIn('wecom_tag_id', $seen)
                ->where('status', 1)
                ->update(['status' => 0, 'synced_at' => $now]);
        } else {
            Db::name('wecom_tag_map')->where('status', 1)->update(['status' => 0, 'synced_at' => $now]);
        }

        return ['groups' => count($groups), 'tags' => $count];
    }

    /**
     * 企微标签库 + 本地映射 + 使用客户数
     *
     * @return array{groups:int,tags:int,mapped:int,list:array<int,array<string,mixed>>}
     */
    public static function library(bool $refresh = false): array
    {
        $groups = self::corpTags($refresh);
        $mapRows = Db::name('wecom_tag_map')->select()->toArray();
        $map = [];
        foreach ($mapRows as $row) {
            $map[(string) $row['wecom_tag_id']] = $row;
        }
        $countRows = Db::name('customer_tags')
            ->field('tag, COUNT(DISTINCT customer_id) AS cnt')
            ->group('tag')
            ->select()
            ->toArray();
        $counts = [];
        foreach ($countRows as $row) {
            $counts[(string) $row['tag']] = (int) $row['cnt'];
        }

        $list = [];
        $mapped = 0;
        foreach ($groups as $group) {
            $groupName = trim((string) ($group['group_name'] ?? ''));
            foreach ((array) ($group['tag'] ?? []) as $tag) {
                $id = trim((string) ($tag['id'] ?? ''));
                $name = trim((string) ($tag['name'] ?? ''));
                if ($id === '' || $name === '') {
                    continue;
                }
                $row = $map[$id] ?? null;
                $local = $row ? (string) $row['local_tag'] : $name;
                $status = $row ? (int) $row['status'] : 0;
                if ($status === 1) {
                    $mapped++;
                }
                $list[] = [
                    'wecom_tag_id' => $id,
                    'group_name' => $groupName,
                    'name' => $name,
                    'local_tag' => $local,
                    'status' => $status,
                    'customer_count' => $counts[$local] ?? 0,
                ];
            }
        }
        return [
            'groups' => count($groups),
            'tags' => count($list),
            'mapped' => $mapped,
            'list' => $list,
        ];
    }

    /**
     * 把外部联系人的企微标签 ID 写入客户标签
     *
     * @param string[] $tagIds
     * @return bool 是否成功完成映射（标签库未拉取且自动拉取失败时返回 false）
     */
    public static function applyToCustomer(int $customerId, array $tagIds): bool
    {
        if ($customerId <= 0) {
            return false;
        }
        $tagIds = self::normalizeTagIds($tagIds);
        $names = self::namesByIds($tagIds);

        // 标签库还没拉取时自动拉一次；拉取失败就不要删旧标签，避免误清空
        if ($tagIds !== [] && $names === [] && !self::$pullAttempted) {
            self::$pullAttempted = true;
            try {
                self::pull();
                $names = self::namesByIds($tagIds);
            } catch (\Throwable) {
                return false;
            }
        }
        if ($tagIds !== [] && $names === []) {
            return false;
        }

        Db::name('customer_tags')->where('customer_id', $customerId)->where('tag_type', 'wecom')->delete();
        if ($names === []) {
            return true;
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
        return true;
    }

    /**
     * 本地手工标签写入企微
     *
     * 只处理手工标签：新增的补齐到企微，删掉的从企微移除；
     * 企微里其它系统/员工直接加的标签不会被误删。
     *
     * @param string[] $oldTags 修改前的手工标签
     * @param string[] $newTags 修改后的手工标签
     * @return array{ok:bool,skipped?:bool,msg:string,userid?:string,added?:int,removed?:int}
     */
    public static function pushCustomerTags(int $customerId, array $oldTags, array $newTags, int $operatorAdminId = 0): array
    {
        $cfg = Config::all();
        if (!Config::contactsReady() || !$cfg['tag_sync_enabled']) {
            return ['ok' => false, 'skipped' => true, 'msg' => '企业微信客户联系未启用或标签同步未开启'];
        }
        $customer = Db::name('customers')->where('id', $customerId)->find();
        if (!$customer) {
            return ['ok' => false, 'skipped' => true, 'msg' => '客户不存在'];
        }
        $external = trim((string) ($customer['external_userid'] ?? ''));
        if ($external === '') {
            return ['ok' => false, 'skipped' => true, 'msg' => '该客户不是企微客户，无法同步标签'];
        }
        $corp = trim((string) ($customer['corp_id'] ?? ''));
        if ($corp !== '' && $corp !== (string) $cfg['corp_id']) {
            return ['ok' => false, 'skipped' => true, 'msg' => '客户不属于当前企业微信'];
        }

        try {
            $ctx = self::context($customer, $operatorAdminId);
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => '读取企微客户失败：' . $e->getMessage()];
        }
        if ($ctx === null) {
            return ['ok' => false, 'skipped' => true, 'msg' => '客户尚未建立企微好友关系'];
        }

        $oldTags = self::normalizeTags($oldTags);
        $newTags = self::normalizeTags($newTags);
        $current = $ctx['tags'];
        $addIds = [];
        $removeIds = [];

        // 所有当前手工标签都尝试补齐，兼容“标签早就有了，只是没同步过”的存量客户
        foreach ($newTags as $name) {
            try {
                $id = self::ensureTagId($name);
            } catch (\Throwable $e) {
                return ['ok' => false, 'msg' => '创建企微标签失败：' . $e->getMessage(), 'added' => 0, 'removed' => 0];
            }
            if ($id !== '' && !in_array($id, $current, true)) {
                $addIds[] = $id;
            }
        }
        // 只移除这次本地明确删掉的标签，保留企微侧其它标签
        foreach (array_diff($oldTags, $newTags) as $name) {
            $id = self::tagIdByName($name);
            if ($id !== '' && in_array($id, $current, true)) {
                $removeIds[] = $id;
            }
        }
        $addIds = array_values(array_unique($addIds));
        $removeIds = array_values(array_unique($removeIds));

        if ($addIds === [] && $removeIds === []) {
            return ['ok' => true, 'msg' => '企微标签已是最新', 'userid' => $ctx['userid'], 'added' => 0, 'removed' => 0];
        }

        $payload = [
            'userid' => $ctx['userid'],
            'external_userid' => $ctx['external_userid'],
        ];
        if ($addIds !== []) {
            $payload['add_tag'] = $addIds;
        }
        if ($removeIds !== []) {
            $payload['remove_tag'] = $removeIds;
        }
        try {
            (new Client('contacts'))->markTag($payload);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'msg' => '写入企微失败：' . $e->getMessage(),
                'added' => count($addIds),
                'removed' => count($removeIds),
            ];
        }

        return [
            'ok' => true,
            'msg' => '已同步到企微',
            'userid' => $ctx['userid'],
            'added' => count($addIds),
            'removed' => count($removeIds),
        ];
    }

    /**
     * 从企微拉取单个客户的标签并回写本地
     *
     * @return array{ok:bool,skipped?:bool,msg:string,tags?:int,cached?:bool}
     */
    public static function pullCustomer(int $customerId, bool $force = false): array
    {
        $cfg = Config::all();
        if (!Config::contactsReady() || !$cfg['tag_sync_enabled']) {
            return ['ok' => false, 'skipped' => true, 'msg' => '企业微信客户联系未启用或标签同步未开启'];
        }
        $customer = Db::name('customers')->where('id', $customerId)->find();
        if (!$customer) {
            return ['ok' => false, 'skipped' => true, 'msg' => '客户不存在'];
        }
        $external = trim((string) ($customer['external_userid'] ?? ''));
        if ($external === '') {
            return ['ok' => false, 'skipped' => true, 'msg' => '该客户不是企微客户'];
        }

        $cache = Cache::store('file');
        $key = 'wecom:tags:customer:' . $customerId;
        if (!$force && $cache->get($key)) {
            return ['ok' => true, 'msg' => '刚刚已同步', 'tags' => 0, 'cached' => true];
        }

        try {
            $res = (new Client('contacts'))->getExternalContact($external);
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => '读取企微客户失败：' . $e->getMessage()];
        }
        $tagIds = [];
        foreach ((array) ($res['follow_user'] ?? []) as $follow) {
            $tagIds = array_merge($tagIds, (array) ($follow['tags'] ?? []));
        }
        $tagIds = self::normalizeTagIds($tagIds);
        $ok = self::applyToCustomer($customerId, $tagIds);
        if (!$ok) {
            return ['ok' => false, 'msg' => '标签库尚未同步，请先拉取企微标签库'];
        }
        $cache->set($key, 1, 60);
        return ['ok' => true, 'msg' => '已从企微同步标签', 'tags' => count($tagIds)];
    }

    /** 按 external_userid 拉取并回写标签 */
    public static function pullCustomerByExternal(string $external): array
    {
        $external = trim($external);
        if ($external === '') {
            return ['ok' => false, 'skipped' => true, 'msg' => '缺少外部联系人 ID'];
        }
        $corp = (string) Config::all()['corp_id'];
        $customer = Db::name('customers')->where('corp_id', $corp)->where('external_userid', $external)->find();
        if (!$customer) {
            return ['ok' => false, 'skipped' => true, 'msg' => '客户档案不存在'];
        }
        return self::pullCustomer((int) $customer['id'], true);
    }

    /** @param string[] $tagIds */
    private static function namesByIds(array $tagIds): array
    {
        $names = [];
        if ($tagIds === []) {
            return $names;
        }
        $rows = Db::name('wecom_tag_map')->whereIn('wecom_tag_id', $tagIds)->where('status', 1)
            ->column('local_tag', 'wecom_tag_id');
        foreach ($tagIds as $id) {
            $name = trim((string) ($rows[$id] ?? ''));
            if ($name !== '') {
                $names[$name] = true;
            }
        }
        return $names;
    }

    /** @param mixed[] $ids @return string[] */
    public static function normalizeTagIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (!is_scalar($id)) {
                continue;
            }
            $id = trim((string) $id);
            if ($id !== '') {
                $out[$id] = $id;
            }
        }
        return array_values($out);
    }

    /** @return string[] */
    private static function normalizeTags(array $tags): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn($v) => mb_substr(trim((string) $v), 0, 50),
            $tags
        ), static fn($v) => $v !== '')));
    }

    /** 当前企微标签库（请求内缓存） */
    private static function corpTags(bool $refresh = false): array
    {
        if (!$refresh && self::$corpTags !== null) {
            return self::$corpTags;
        }
        $res = (new Client('contacts'))->post('/cgi-bin/externalcontact/get_corp_tag_list', []);
        self::$corpTags = (array) ($res['tag_group'] ?? []);
        return self::$corpTags;
    }

    /**
     * 解析客户在企微里的实际跟进成员和当前标签
     *
     * @return array{external_userid:string,userid:string,tags:string[]}|null
     */
    private static function context(array $customer, int $operatorAdminId): ?array
    {
        $external = trim((string) ($customer['external_userid'] ?? ''));
        if ($external === '') {
            return null;
        }
        $res = (new Client('contacts'))->getExternalContact($external);
        $follows = (array) ($res['follow_user'] ?? []);
        if ($follows === []) {
            return null;
        }

        $candidates = [];
        $serviceId = (int) ($customer['service_admin_id'] ?? 0);
        if ($serviceId > 0) {
            $uid = trim((string) Db::name('admins')->where('id', $serviceId)->value('wecom_userid'));
            if ($uid !== '') {
                $candidates[] = $uid;
            }
        }
        if ($operatorAdminId > 0) {
            $uid = trim((string) Db::name('admins')->where('id', $operatorAdminId)->value('wecom_userid'));
            if ($uid !== '') {
                $candidates[] = $uid;
            }
        }

        $byUser = [];
        foreach ($follows as $follow) {
            $uid = trim((string) ($follow['userid'] ?? ''));
            if ($uid === '') {
                continue;
            }
            $byUser[$uid] = self::normalizeTagIds((array) ($follow['tags'] ?? []));
        }
        if ($byUser === []) {
            return null;
        }

        $userid = '';
        foreach (array_unique($candidates) as $uid) {
            if (isset($byUser[$uid])) {
                $userid = $uid;
                break;
            }
        }
        if ($userid === '') {
            $userid = (string) array_key_first($byUser);
        }
        return [
            'external_userid' => $external,
            'userid' => $userid,
            'tags' => $byUser[$userid] ?? [],
        ];
    }

    private static function tagIdByName(string $name): string
    {
        $row = Db::name('wecom_tag_map')
            ->where('local_tag', $name)
            ->where('status', 1)
            ->order('id', 'asc')
            ->find();
        return $row ? (string) $row['wecom_tag_id'] : '';
    }

    /** 本地标签名 → 企微标签 ID；不存在则在企微创建 */
    private static function ensureTagId(string $name): string
    {
        $id = self::tagIdByName($name);
        if ($id !== '') {
            return $id;
        }

        $groups = self::corpTags();
        $groupName = self::localGroupName();
        $groupId = '';
        foreach ($groups as $group) {
            if (trim((string) ($group['group_name'] ?? '')) === $groupName) {
                $groupId = trim((string) ($group['group_id'] ?? ''));
                break;
            }
        }
        // 先按名称找现成标签，避免重复创建
        foreach ($groups as $group) {
            foreach ((array) ($group['tag'] ?? []) as $tag) {
                if (trim((string) ($tag['name'] ?? '')) === $name) {
                    $tid = trim((string) ($tag['id'] ?? ''));
                    if ($tid !== '') {
                        self::saveMap($tid, $name);
                        return $tid;
                    }
                }
            }
        }

        $payload = $groupId !== ''
            ? ['group_id' => $groupId, 'tag' => [['name' => $name]]]
            : ['group_name' => $groupName, 'tag' => [['name' => $name]]];
        $res = (new Client('contacts'))->addCorpTag($payload);
        $tagGroup = (array) ($res['tag_group'] ?? []);
        $tagId = '';
        if ($tagGroup !== []) {
            $tags = (array) ($tagGroup[0]['tag'] ?? []);
            if ($tags !== []) {
                $tagId = trim((string) ($tags[0]['id'] ?? ''));
            }
        }

        if ($tagId === '') {
            // 可能因同名已存在而失败，刷新标签库再找一次
            self::$corpTags = null;
            foreach (self::corpTags(true) as $group) {
                foreach ((array) ($group['tag'] ?? []) as $tag) {
                    if (trim((string) ($tag['name'] ?? '')) === $name) {
                        $tagId = trim((string) ($tag['id'] ?? ''));
                        break 2;
                    }
                }
            }
        }
        if ($tagId === '') {
            throw new RuntimeException('企微没有返回标签 ID');
        }
        self::saveMap($tagId, $name);
        self::$corpTags = null;
        return $tagId;
    }

    private static function saveMap(string $id, string $name, string $now = ''): void
    {
        $now = $now !== '' ? $now : date('Y-m-d H:i:s');
        $row = Db::name('wecom_tag_map')->where('wecom_tag_id', $id)->find();
        if ($row) {
            Db::name('wecom_tag_map')->where('id', (int) $row['id'])->update([
                'local_tag' => mb_substr($name, 0, 50),
                'status' => 1,
                'synced_at' => $now,
            ]);
            return;
        }
        Db::name('wecom_tag_map')->insert([
            'wecom_tag_id' => $id,
            'local_tag' => mb_substr($name, 0, 50),
            'status' => 1,
            'synced_at' => $now,
        ]);
    }
}
