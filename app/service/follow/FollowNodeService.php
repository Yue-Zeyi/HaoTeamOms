<?php
declare(strict_types=1);

namespace app\service\follow;

use think\facade\Db;

/** 跟进节点库：可复用节点（动作/表单/等待条件） */
final class FollowNodeService
{
    public const TYPES = ['manual', 'wait', 'auto', 'condition'];
    public const TYPE_LABELS = [
        'manual' => '人工节点',
        'wait' => '等待节点',
        'auto' => '自动节点',
        'condition' => '条件节点',
    ];

    public static function list(array $filters = []): array
    {
        $query = Db::name('follow_nodes');
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->whereLike('title', "%{$keyword}%");
        }
        $type = trim((string) ($filters['node_type'] ?? ''));
        if ($type !== '') {
            $query->where('node_type', $type);
        }
        $status = $filters['status'] ?? '';
        if ($status !== '' && $status !== null) {
            $query->where('status', (int) $status);
        }
        $rows = $query->order('id', 'desc')->select()->toArray();
        foreach ($rows as &$row) {
            $row = self::decodeRow($row);
        }
        unset($row);
        return $rows;
    }

    public static function detail(int $id): array
    {
        $row = Db::name('follow_nodes')->where('id', $id)->find();
        if (!$row) {
            throw new \RuntimeException('节点不存在');
        }
        return self::decodeRow($row);
    }

    public static function save(array $data, int $adminId): int
    {
        $id = (int) ($data['id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new \RuntimeException('节点名称不能为空');
        }
        $type = (string) ($data['node_type'] ?? 'manual');
        if (!in_array($type, self::TYPES, true)) {
            throw new \RuntimeException('节点类型不支持');
        }
        $assigneeType = (string) ($data['assignee_type'] ?? 'order_owner');
        if (!in_array($assigneeType, ['order_owner', 'specific_admin', 'pool'], true)) {
            $assigneeType = 'order_owner';
        }
        $payload = [
            'title'         => mb_substr($title, 0, 100),
            'node_type'     => $type,
            'description'   => mb_substr(trim((string) ($data['description'] ?? '')), 0, 500),
            'assignee_type' => $assigneeType,
            'assignee_id'   => (int) ($data['assignee_id'] ?? 0) ?: null,
            'sla_minutes'   => max(0, (int) ($data['sla_minutes'] ?? 0)),
            'allow_skip'    => !empty($data['allow_skip']) ? 1 : 0,
            'actions'       => self::jsonField($data['actions'] ?? []),
            'fields'        => self::jsonField($data['fields'] ?? []),
            'wait'          => self::jsonField($data['wait'] ?? null),
            'auto'          => self::jsonField($data['auto'] ?? null),
            'status'        => isset($data['status']) ? ((int) $data['status'] === 1 ? 1 : 0) : 1,
            'updated_at'    => date('Y-m-d H:i:s'),
        ];
        if ($id > 0) {
            if (!Db::name('follow_nodes')->where('id', $id)->count()) {
                throw new \RuntimeException('节点不存在');
            }
            Db::name('follow_nodes')->where('id', $id)->update($payload);
            return $id;
        }
        $payload['created_by'] = $adminId;
        $payload['created_at'] = date('Y-m-d H:i:s');
        return (int) Db::name('follow_nodes')->insertGetId($payload);
    }

    public static function delete(int $id): void
    {
        if (!Db::name('follow_nodes')->where('id', $id)->delete()) {
            throw new \RuntimeException('节点不存在');
        }
    }


    /**
     * 强制把节点最新内容写入所有引用它的流程定义/历史版本
     *
     * 默认保存只改节点库；勾选「强制覆盖旧版本」后调用此方法。
     * 直接改写版本 JSON，因此已发布流程的在途/历史订单会立即使用新节点内容。
     *
     * @return array{flows:int,versions:int,instances:int,runs:int}
     */
    public static function overwriteVersions(int $nodeId): array
    {
        $node = self::detail($nodeId);
        $replacement = [
            'type'          => (string) $node['node_type'],
            'title'         => (string) $node['title'],
            'description'   => (string) ($node['description'] ?? ''),
            'assignee'      => [
                'type'     => (string) ($node['assignee_type'] ?? 'order_owner'),
                'admin_id' => $node['assignee_id'] ? (int) $node['assignee_id'] : null,
            ],
            'sla_minutes'   => (int) ($node['sla_minutes'] ?? 0),
            'allow_skip'    => (int) ($node['allow_skip'] ?? 0),
            'actions'       => $node['actions'] ?: [],
            'fields'        => $node['fields'] ?: [],
            'wait'          => $node['wait'] ?: null,
            'auto'          => $node['auto'] ?: null,
        ];
        $now = date('Y-m-d H:i:s');
        $flowIds = [];
        $versionCount = 0;
        $runCount = 0;
        $instanceIds = [];

        Db::startTrans();
        try {
            $versions = Db::name('follow_flow_versions')
                ->field('id,flow_id,version,definition')
                ->select()->toArray();
            foreach ($versions as $version) {
                $definition = json_decode((string) ($version['definition'] ?? ''), true);
                if (!is_array($definition) || !isset($definition['nodes']) || !is_array($definition['nodes'])) {
                    continue;
                }
                $keys = [];
                $changed = false;
                foreach ($definition['nodes'] as &$n) {
                    if (!is_array($n) || (int) ($n['library_node_id'] ?? 0) !== $nodeId) {
                        continue;
                    }
                    $key = (string) ($n['key'] ?? '');
                    if ($key !== '') {
                        $keys[$key] = true;
                    }
                    $n = array_merge($n, $replacement);
                    $changed = true;
                }
                unset($n);
                if (!$changed) {
                    continue;
                }
                Db::name('follow_flow_versions')->where('id', (int) $version['id'])->update([
                    'definition' => json_encode($definition, JSON_UNESCAPED_UNICODE),
                ]);
                $versionCount++;
                $flowIds[(int) $version['flow_id']] = true;

                $ids = Db::name('order_follow_instances')
                    ->where('flow_id', (int) $version['flow_id'])
                    ->where('flow_version', (int) $version['version'])
                    ->column('id');
                if ($ids === [] || $keys === []) {
                    continue;
                }
                foreach ($ids as $iid) {
                    $instanceIds[(int) $iid] = true;
                }
                foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
                    foreach (array_keys($keys) as $key) {
                        $runCount += (int) Db::name('order_follow_runs')
                            ->whereIn('instance_id', $chunk)
                            ->where('node_key', (string) $key)
                            ->where('node_title', '<>', (string) $replacement['title'])
                            ->update(['node_title' => (string) $replacement['title'], 'updated_at' => $now]);
                    }
                }
            }

            // 草稿也要覆盖，否则下次打开流程编辑器又会看到旧节点
            $flows = Db::name('follow_flows')->field('id,draft_definition')->select()->toArray();
            foreach ($flows as $flow) {
                $definition = json_decode((string) ($flow['draft_definition'] ?? ''), true);
                if (!is_array($definition) || !isset($definition['nodes']) || !is_array($definition['nodes'])) {
                    continue;
                }
                $changed = false;
                foreach ($definition['nodes'] as &$n) {
                    if (!is_array($n) || (int) ($n['library_node_id'] ?? 0) !== $nodeId) {
                        continue;
                    }
                    $n = array_merge($n, $replacement);
                    $changed = true;
                }
                unset($n);
                if (!$changed) {
                    continue;
                }
                Db::name('follow_flows')->where('id', (int) $flow['id'])->update([
                    'draft_definition' => json_encode($definition, JSON_UNESCAPED_UNICODE),
                    'updated_at'       => $now,
                ]);
                $flowIds[(int) $flow['id']] = true;
            }

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        return [
            'flows'      => count($flowIds),
            'versions'   => $versionCount,
            'instances'  => count($instanceIds),
            'runs'       => $runCount,
        ];
    }

    /** 流程编辑器可选节点（启用中） */
    public static function options(): array
    {
        $rows = Db::name('follow_nodes')->where('status', 1)->order('id', 'asc')->select()->toArray();
        foreach ($rows as &$row) {
            $row = self::decodeRow($row);
        }
        unset($row);
        return $rows;
    }

    private static function decodeRow(array $row): array
    {
        foreach (['actions', 'fields', 'wait', 'auto'] as $f) {
            $v = $row[$f] ?? null;
            if (is_string($v) && $v !== '') {
                $decoded = json_decode($v, true);
                $row[$f] = is_array($decoded) ? $decoded : null;
            } elseif (!is_array($v)) {
                $row[$f] = null;
            }
        }
        $row['typeLabel'] = self::TYPE_LABELS[(string) $row['node_type']] ?? $row['node_type'];
        return $row;
    }

    private static function jsonField(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return json_encode($decoded, JSON_UNESCAPED_UNICODE);
            }
            throw new \RuntimeException('JSON 字段格式不正确');
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
