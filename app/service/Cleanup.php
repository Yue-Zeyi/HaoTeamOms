<?php
declare(strict_types=1);

namespace app\service;

use app\service\storage\Manager as StorageManager;
use RuntimeException;
use think\facade\Db;

/**
 * 数据清理执行器
 *
 * 统一处理三类清理：
 *   scope=logs    7 类日志按各自保留天数删除
 *   scope=photo   材料照片（终态订单、超保留期）
 *   scope=orphan  本地无引用图片
 *   scope=all     以上全部（按各自 enabled 开关）
 *
 * 每次执行写 cleanup_logs，含策略快照与各类型明细，可追溯。
 */
class Cleanup
{
    /**
     * 预览：只统计不删除
     *
     * @return array{scopes: array, total: int, freed_bytes: int}
     */
    public static function preview(string $scope = 'all'): array
    {
        $cfg = CleanupConfig::get();
        $out = ['scopes' => [], 'total' => 0, 'freed_bytes' => 0];

        // 日志
        if (in_array($scope, ['all', 'logs'], true)) {
            $rows = [];
            foreach (CleanupConfig::TYPES as $code => $meta) {
                $p = $cfg['policies'][$code];
                $rows[$code] = [
                    'label'   => $meta['label'],
                    'days'    => $p['days'],
                    'enabled' => $p['enabled'],
                    'count'   => $p['enabled'] ? CleanupConfig::countExpired($code, $p['days']) : 0,
                ];
                $out['total'] += $rows[$code]['count'];
            }
            $out['scopes']['logs'] = $rows;
        }

        // 照片
        if (in_array($scope, ['all', 'photo'], true)) {
            $scan = PhotoCleanup::scan(self::photoPolicy($cfg));
            $out['scopes']['photo'] = [
                'enabled' => (bool) $cfg['photo']['enabled'],
                'retain_days' => (int) $cfg['photo']['retain_days'],
                'count'   => count($scan['candidates']),
                'bytes'   => $scan['total_size'],
            ];
            $out['total'] += count($scan['candidates']);
            $out['freed_bytes'] += $scan['total_size'];
        }

        // 孤儿文件
        if (in_array($scope, ['all', 'orphan'], true)) {
            $scan = ImageGc::scanOrphans(false, (int) $cfg['batch_limit'], (int) $cfg['orphan']['retain_days']);
            $bytes = array_sum(array_column($scan['orphans'], 'size'));
            $out['scopes']['orphan'] = [
                'enabled' => (bool) $cfg['orphan']['enabled'],
                'retain_days' => (int) $cfg['orphan']['retain_days'],
                'count'   => count($scan['orphans']),
                'bytes'   => $bytes,
            ];
            $out['total'] += count($scan['orphans']);
            $out['freed_bytes'] += $bytes;
        }

        return $out;
    }

    /**
     * 执行清理
     *
     * @param string $operator 操作人（定时任务传 system）
     * @param bool   $dryRun   只统计不删
     * @param int    $mode     1手动 2定时
     * @param string $scope    logs|photo|orphan|all
     * @return array{deleted:int, freed_bytes:int, failed:int, details:array, cost_ms:int, skipped:array}
     */
    /**
     * @param string $scope      logs|photo|orphan|all
     * @param string $onlyType   仅清理指定的日志类型（scope=logs 时生效，空=按配置全部）
     */
    public static function run(
        string $operator,
        bool $dryRun = false,
        int $mode = 1,
        string $scope = 'all',
        string $onlyType = ''
    ): array {
        $t0 = microtime(true);
        $cfg = CleanupConfig::get();
        $limit = (int) $cfg['batch_limit'];

        $details = [];
        $skipped = [];
        $deleted = 0;
        $freed = 0;
        $failed = 0;

        // ---------- 日志 ----------
        if (in_array($scope, ['all', 'logs'], true)) {
            foreach (CleanupConfig::TYPES as $code => $meta) {
                // 指定了单类型时只处理它（后台「单类清理」按钮用）
                if ($onlyType !== '' && $code !== $onlyType) continue;

                $p = $cfg['policies'][$code];
                if (!$p['enabled']) {
                    $skipped[$code] = '未启用';
                    continue;
                }
                try {
                    $n = self::purgeLogs($code, (int) $p['days'], $limit, $dryRun);
                    $details[$code] = $n;
                    $deleted += $n;
                } catch (\Throwable $e) {
                    $failed++;
                    $details[$code] = 'ERROR: ' . $e->getMessage();
                }
            }
        }

        // ---------- 照片 ----------
        if (in_array($scope, ['all', 'photo'], true)) {
            if (!$cfg['photo']['enabled']) {
                $skipped['photo'] = '未启用';
            } else {
                $sub = PhotoCleanup::run(
                    $operator,
                    $dryRun,
                    $mode,
                    self::photoPolicy($cfg),
                    false // 不单独写日志，统一写 cleanup_logs
                );
                $details['photo'] = $sub['deleted'];
                $deleted += $sub['deleted'];
                $freed += $sub['freed_bytes'];
                $failed += $sub['failed'];
            }
        }

        // ---------- 孤儿文件 ----------
        if (in_array($scope, ['all', 'orphan'], true)) {
            if (!$cfg['orphan']['enabled']) {
                $skipped['orphan'] = '未启用';
            } else {
                $r = ImageGc::scanOrphans(!$dryRun, $limit, (int) $cfg['orphan']['retain_days']);
                $details['orphan'] = $dryRun ? count($r['orphans']) : $r['deleted'];
                $deleted += $details['orphan'];
                $freed += $r['freed_bytes'];
            }
        }

        $costMs = (int) round((microtime(true) - $t0) * 1000);

        $result = [
            'deleted'     => $deleted,
            'freed_bytes' => $freed,
            'failed'      => $failed,
            'details'     => $details,
            'cost_ms'     => $costMs,
            'skipped'     => $skipped,
            'dry_run'     => $dryRun,
        ];

        self::writeLog($operator, $mode, $scope, $cfg, $result);

        return $result;
    }

    /**
     * 按类型清理日志
     *
     * 三张表有特殊规则（不是简单按时间删），与 CleanupConfig::countExpired 保持一致。
     */
    private static function purgeLogs(string $code, int $days, int $limit, bool $dryRun): int
    {
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        $table = CleanupConfig::TYPES[$code]['table'];

        $makeQuery = static function () use ($table, $cutoff, $code) {
            $q = Db::name($table)->where('created_at', '<', $cutoff);
            switch ($code) {
                case 'audit_logs':
                    // level=3（错误级）永不删：追责凭证
                    $q->where('level', '<>', 3);
                    break;
                case 'order_pushes':
                    // 每单最新一次推送必须保留（重推要靠它拿 api_order_id）
                    $q->whereRaw(
                        'id NOT IN (SELECT MAX(id) FROM (SELECT MAX(id) AS id FROM `order_pushes` GROUP BY order_id) t)'
                    );
                    break;
            }
            return $q;
        };

        // 单批大小；一次任务内循环删除，避免「每天只删 500 条」追不上增量
        $batch = max(1, min(1000, $limit));
        if ($dryRun) {
            return count($makeQuery()->order('id', 'asc')->limit($batch)->column('id'));
        }

        $deleted = 0;
        $deadline = microtime(true) + 10; // 每类最多跑 10 秒，避免定时任务卡死
        while (microtime(true) < $deadline) {
            $ids = $makeQuery()->order('id', 'asc')->limit($batch)->column('id');
            if ($ids === []) {
                break;
            }
            foreach (array_chunk($ids, 500) as $chunk) {
                $deleted += Db::name($table)->whereIn('id', $chunk)->delete();
            }
            if (count($ids) < $batch) {
                break;
            }
        }
        return $deleted;
    }

    /** 组装照片清理策略（从 cleanup_config.photo 转成 PhotoCleanup 认识的格式） */
    private static function photoPolicy(array $cfg): array
    {
        return [
            'enabled'          => (bool) $cfg['photo']['enabled'],
            'retain_days'      => (int) $cfg['photo']['retain_days'],
            'batch_limit'      => (int) $cfg['batch_limit'],
            'keep_failed_push' => (bool) $cfg['photo']['keep_failed_push'],
        ];
    }

    private static function writeLog(string $operator, int $mode, string $scope, array $cfg, array $result): void
    {
        try {
            $status = $result['failed'] > 0 ? ($result['deleted'] > 0 ? 2 : 3) : 1;
            Db::name('cleanup_logs')->insert([
                'mode'        => $mode,
                'scope'       => $scope,
                'operator'    => mb_substr($operator, 0, 50),
                'policy'      => json_encode($cfg, JSON_UNESCAPED_UNICODE),
                'details'     => json_encode($result['details'], JSON_UNESCAPED_UNICODE),
                'deleted'     => $result['deleted'],
                'freed_bytes' => $result['freed_bytes'],
                'failed'      => $result['failed'],
                'status'      => $status,
                'cost_ms'     => $result['cost_ms'],
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // 日志失败不影响主流程
        }
    }

    /** 清理历史列表 */
    public static function logs(int $page, int $pageSize, string $scope = ''): array
    {
        $q = Db::name('cleanup_logs');
        if ($scope !== '') {
            $q->where('scope', $scope);
        }
        $total = (clone $q)->count();
        $list = $q->order('id', 'desc')->page($page, $pageSize)->select()->toArray();

        foreach ($list as &$r) {
            $r['details'] = is_string($r['details'] ?? null) ? (json_decode($r['details'], true) ?: []) : [];
            $r['policy'] = is_string($r['policy'] ?? null) ? (json_decode($r['policy'], true) ?: []) : [];
        }
        unset($r);

        return ['list' => $list, 'total' => $total];
    }
}
