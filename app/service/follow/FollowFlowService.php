<?php
declare(strict_types=1);

namespace app\service\follow;

use think\facade\Db;

/**
 * 跟进流程定义、版本、发布与校验
 */
final class FollowFlowService
{
    public const STATUS_DRAFT = 0;
    public const STATUS_PUBLISHED = 1;
    public const STATUS_ARCHIVED = 2;

    public const TYPES = ['main', 'after_sale', 'custom'];
    public const NODE_TYPES = ['start', 'manual', 'auto', 'wait', 'condition', 'end'];

    /** 新流程的空白定义（一个开始 + 一个结束） */
    public static function blankDefinition(): array
    {
        return [
            'version' => 1,
            'nodes'   => [
                ['key' => 'start', 'type' => 'start', 'title' => '开始'],
                ['key' => 'end', 'type' => 'end', 'title' => '结束', 'outcome' => 'done'],
            ],
            'edges'   => [
                ['from' => 'start', 'to' => 'end', 'priority' => 1, 'label' => '完成'],
            ],
        ];
    }

    public static function list(array $filters = []): array
    {
        $query = Db::name('follow_flows');
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->whereLike('name', "%{$keyword}%");
        }
        $type = trim((string) ($filters['flow_type'] ?? ''));
        if ($type !== '') {
            $query->where('flow_type', $type);
        }
        $status = $filters['status'] ?? '';
        if ($status !== '' && $status !== null) {
            $query->where('status', (int) $status);
        }
        $rows = $query->order('id', 'desc')->select()->toArray();
        if ($rows === []) {
            return [];
        }
        $flowIds = array_column($rows, 'id');
        $productCounts = Db::name('products')
            ->whereIn('follow_flow_id', $flowIds)
            ->group('follow_flow_id')
            ->column('COUNT(*) AS n', 'follow_flow_id');
        foreach ($rows as &$row) {
            $row['definition'] = self::decode((string) ($row['draft_definition'] ?? ''));
            unset($row['draft_definition']);
            $row['product_count'] = (int) ($productCounts[(int) $row['id']] ?? 0);
            $row['statusText'] = self::statusLabel((int) $row['status']);
        }
        unset($row);
        return $rows;
    }

    public static function detail(int $id, bool $withVersions = true): array
    {
        $row = Db::name('follow_flows')->where('id', $id)->find();
        if (!$row) {
            throw new \RuntimeException('流程不存在');
        }
        $row['definition'] = self::decode((string) ($row['draft_definition'] ?? ''));
        unset($row['draft_definition']);
        $row['statusText'] = self::statusLabel((int) $row['status']);
        $row['product_count'] = (int) Db::name('products')->where('follow_flow_id', $id)->count();
        $row['versions'] = [];
        if ($withVersions) {
            $row['versions'] = Db::name('follow_flow_versions')
                ->where('flow_id', $id)
                ->field('id,version,note,published_by,published_at')
                ->order('version', 'desc')
                ->select()
                ->toArray();
        }
        return $row;
    }

    public static function save(array $data, int $adminId): int
    {
        $id = (int) ($data['id'] ?? 0);
        $definition = $data['definition'] ?? null;
        if (is_string($definition)) {
            $decoded = json_decode($definition, true);
            if (!is_array($decoded)) {
                throw new \RuntimeException('流程定义不是合法 JSON');
            }
            $definition = $decoded;
        }
        if (!is_array($definition)) {
            $definition = self::blankDefinition();
        }

        $payload = [
            'name'             => mb_substr(trim((string) ($data['name'] ?? '')), 0, 100),
            'code'             => trim((string) ($data['code'] ?? '')),
            'flow_type'        => in_array((string) ($data['flow_type'] ?? 'main'), self::TYPES, true)
                ? (string) $data['flow_type'] : 'main',
            'description'      => mb_substr(trim((string) ($data['description'] ?? '')), 0, 500),
            'draft_definition' => json_encode($definition, JSON_UNESCAPED_UNICODE),
            'updated_at'       => date('Y-m-d H:i:s'),
        ];
        if ($payload['name'] === '') {
            throw new \RuntimeException('流程名称不能为空');
        }
        if ($payload['code'] === '') {
            $payload['code'] = null;
        } else {
            $exists = Db::name('follow_flows')->where('code', $payload['code'])
                ->where('id', '<>', $id)->value('id');
            if ($exists) {
                throw new \RuntimeException('流程标识已存在');
            }
        }

        if ($id > 0) {
            if (!Db::name('follow_flows')->where('id', $id)->count()) {
                throw new \RuntimeException('流程不存在');
            }
            Db::name('follow_flows')->where('id', $id)->update($payload);
            return $id;
        }

        $payload['status'] = self::STATUS_DRAFT;
        $payload['current_version'] = 0;
        $payload['created_by'] = $adminId;
        $payload['created_at'] = date('Y-m-d H:i:s');
        return (int) Db::name('follow_flows')->insertGetId($payload);
    }

    /** @return array<int,string> */
    public static function validateDefinition(array $definition): array
    {
        $errors = [];
        $nodes = $definition['nodes'] ?? null;
        $edges = $definition['edges'] ?? null;
        if (!is_array($nodes) || $nodes === []) {
            return ['流程至少需要一个节点'];
        }
        if (count($nodes) > 50) {
            $errors[] = '流程节点不能超过 50 个';
        }
        if (!is_array($edges)) {
            $edges = [];
        }

        $keys = [];
        $starts = 0;
        $ends = 0;
        foreach ($nodes as $i => $node) {
            if (!is_array($node)) {
                $errors[] = '节点 #' . ($i + 1) . ' 格式不正确';
                continue;
            }
            $key = trim((string) ($node['key'] ?? ''));
            $type = (string) ($node['type'] ?? '');
            if ($key === '' || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $key)) {
                $errors[] = '节点 #' . ($i + 1) . ' 的 key 不合法';
                continue;
            }
            if (isset($keys[$key])) {
                $errors[] = "节点 key 重复：{$key}";
            }
            $keys[$key] = $node;
            if (!in_array($type, self::NODE_TYPES, true)) {
                $errors[] = "节点 {$key} 的类型不合法";
            }
            if ($type === 'start') {
                $starts++;
            }
            if ($type === 'end') {
                $ends++;
            }
            if (trim((string) ($node['title'] ?? '')) === '') {
                $errors[] = "节点 {$key} 缺少标题";
            }
            if ($type === 'manual') {
                $actions = $node['actions'] ?? [];
                if (!is_array($actions)) {
                    $errors[] = "节点 {$key} 的动作必须是数组";
                }
                $fields = $node['fields'] ?? [];
                if ($fields && !is_array($fields)) {
                    $errors[] = "节点 {$key} 的字段必是数组";
                }
            }
        }
        if ($starts !== 1) {
            $errors[] = '流程必须有且只有一个开始节点';
        }
        if ($ends < 1) {
            $errors[] = '流程至少需要一个结束节点';
        }

        $out = [];
        $in = [];
        foreach ($edges as $i => $edge) {
            if (!is_array($edge)) {
                $errors[] = '连线 #' . ($i + 1) . ' 格式不正确';
                continue;
            }
            $from = (string) ($edge['from'] ?? '');
            $to = (string) ($edge['to'] ?? '');
            if (!isset($keys[$from])) {
                $errors[] = "连线 #" . ($i + 1) . " 的起点不存在：{$from}";
                continue;
            }
            if (!isset($keys[$to])) {
                $errors[] = "连线 #" . ($i + 1) . " 的终点不存在：{$to}";
                continue;
            }
            $out[$from][] = $to;
            $in[$to][] = $from;
            if (isset($edge['condition']) && $edge['condition'] !== null && !is_array($edge['condition'])) {
                $errors[] = "连线 {$from}→{$to} 的条件格式不正确";
            }
        }

        foreach ($keys as $key => $node) {
            $type = (string) ($node['type'] ?? '');
            if ($type === 'end') {
                continue;
            }
            $targets = $out[$key] ?? [];
            if ($targets === []) {
                $errors[] = "节点 {$key} 没有后续节点";
                continue;
            }
            if (count($targets) > 5) {
                $errors[] = "节点 {$key} 的出边不能超过 5 条";
            }
            $hasDefault = false;
            foreach ($edges as $edge) {
                if ((string) ($edge['from'] ?? '') === $key
                    && (($edge['condition'] ?? null) === null || ($edge['condition'] ?? []) === [])
                ) {
                    $hasDefault = true;
                    break;
                }
            }
            if (!$hasDefault && count($targets) > 1) {
                $errors[] = "节点 {$key} 有多条出边，但缺少默认边";
            }
        }

        // 从 start 开始检查可达性
        $startKey = '';
        foreach ($keys as $key => $node) {
            if (($node['type'] ?? '') === 'start') {
                $startKey = (string) $key;
                break;
            }
        }
        if ($startKey !== '') {
            $seen = [$startKey => true];
            $queue = [$startKey];
            while ($queue) {
                $cur = array_shift($queue);
                foreach ($out[$cur] ?? [] as $to) {
                    if (!isset($seen[$to])) {
                        $seen[$to] = true;
                        $queue[] = $to;
                    }
                }
            }
            foreach ($keys as $key => $node) {
                if (!isset($seen[$key])) {
                    $errors[] = "节点 {$key} 从开始节点不可达";
                }
            }
        }

        return $errors;
    }

    public static function publish(int $id, int $adminId, string $note = ''): array
    {
        $flow = Db::name('follow_flows')->where('id', $id)->find();
        if (!$flow) {
            throw new \RuntimeException('流程不存在');
        }
        $definition = self::decode((string) ($flow['draft_definition'] ?? ''));
        $errors = self::validateDefinition($definition);
        if ($errors !== []) {
            throw new \RuntimeException(implode('；', $errors));
        }
        $version = (int) $flow['current_version'] + 1;
        Db::startTrans();
        try {
            Db::name('follow_flow_versions')->insert([
                'flow_id'      => $id,
                'version'      => $version,
                'definition'   => json_encode($definition, JSON_UNESCAPED_UNICODE),
                'note'         => mb_substr(trim($note), 0, 255),
                'published_by' => $adminId,
                'published_at' => date('Y-m-d H:i:s'),
            ]);
            Db::name('follow_flows')->where('id', $id)->update([
                'status'          => self::STATUS_PUBLISHED,
                'current_version' => $version,
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
        return ['version' => $version, 'definition' => $definition];
    }

    public static function archive(int $id): void
    {
        $flow = Db::name('follow_flows')->where('id', $id)->find();
        if (!$flow) {
            throw new \RuntimeException('流程不存在');
        }
        Db::name('follow_flows')->where('id', $id)->update([
            'status'     => self::STATUS_ARCHIVED,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 产品绑定可选流程 */
    public static function options(): array
    {
        return Db::name('follow_flows')
            ->where('status', self::STATUS_PUBLISHED)
            ->field('id,name,flow_type,current_version')
            ->order('id', 'desc')
            ->select()
            ->toArray();
    }

    public static function versionDefinition(int $flowId, int $version): array
    {
        $row = Db::name('follow_flow_versions')
            ->where('flow_id', $flowId)
            ->where('version', $version)
            ->value('definition');
        if ($row === null) {
            throw new \RuntimeException('流程版本不存在');
        }
        return self::decode((string) $row);
    }

    public static function currentDefinition(int $flowId): array
    {
        $version = (int) Db::name('follow_flows')->where('id', $flowId)->value('current_version');
        if ($version <= 0) {
            throw new \RuntimeException('流程尚未发布');
        }
        return self::versionDefinition($flowId, $version);
    }

    public static function decode(string $json): array
    {
        if (trim($json) === '') {
            return self::blankDefinition();
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : self::blankDefinition();
    }

    public static function statusLabel(int $status): string
    {
        return [0 => '草稿', 1 => '已发布', 2 => '已归档'][$status] ?? '未知';
    }
}
