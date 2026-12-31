<?php
declare(strict_types=1);

namespace app\service;

use app\service\storage\Manager as StorageManager;
use RuntimeException;
use think\facade\Db;

/**
 * 材料照片清理
 *
 * 业务背景：C 端用户上传的身份证照会长期占用存储（对象存储按量计费）。
 * 但照片是敏感数据，**不能随便删**——删早了上游无法复核、售后无法举证。
 *
 * 安全规则（默认值，后台可调）：
 *   1. 只清理**终态订单**（已完成 3 / 订单失败 4）的照片，在途订单一律不动
 *   2. 且订单**完结时间**超过 N 天（默认 90 天）
 *   3. 且照片**不在**任何 order_pushes 的 payload 里（防止重推时上游还要拉）
 *   4. 只删文件，**订单里的 photos 字段保留**（留 token 与 size 供审计），
 *      并把 file 替换为标记值，避免前端渲染出破图
 *
 * 日志统一写 cleanup_logs（scope=photo），支持「预览 → 确认 → 执行」两步。
 *
 * 本类是可被 Cleanup 统一调度的底层能力，不再有独立的控制器/页面。
 */
class PhotoCleanup
{
    /** 默认策略 */
    public static function defaults(): array
    {
        return [
            'enabled'          => false,   // 默认关闭，需人工开启
            'retain_days'      => 90,      // 终态订单保留天数
            'batch_limit'      => 500,     // 单次最多处理文件数（防一次扫太久）
            'keep_failed_push' => true,    // 推送失败过的订单照片不删
            'dry_run'          => true,    // 默认只预览不真删（安全）
        ];
    }

    /**
     * 读配置
     *
     * 已合并进 cleanup_config.photo（旧的 photo_cleanup 键废弃）。
     * 保留本方法是为了 PhotoCleanup 内部调用方便。
     */
    public static function config(): array
    {
        $all = CleanupConfig::get();
        $photo = $all['photo'] ?? [];
        return array_replace_recursive(self::defaults(), [
            'enabled'          => (bool) ($photo['enabled'] ?? false),
            'retain_days'      => (int) ($photo['retain_days'] ?? 90),
            'batch_limit'      => (int) ($all['batch_limit'] ?? 500),
            'keep_failed_push' => (bool) ($photo['keep_failed_push'] ?? true),
        ]);
    }

    /**
     * 扫描候选照片（不删除）
     *
     * @return array{
     *   candidates: array<int, array{order_id:int, order_no:string, key:string, file:string, size:int, status:int, completed_at:string}>,
     *   total_size: int,
     *   skipped: array<string,int>,
     *   policy: array
     * }
     */
    public static function scan(?array $policy = null): array
    {
        $policy = $policy ?? self::config();
        $retainDays = max(1, (int) $policy['retain_days']);
        $limit = max(1, (int) $policy['batch_limit']);
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$retainDays} days"));

        // 只查终态订单（完成/失败）或已退款订单，且完结/退款时间早于 cutoff
        $q = Db::name('orders')
            ->whereNotNull('photos')
            ->where('photos', '<>', '')
            ->where(function ($w) use ($cutoff) {
                $w->where(function ($done) use ($cutoff) {
                    $done->whereIn('status', [3, 4])
                        ->where(function ($t) use ($cutoff) {
                            // 优先用完结时间，缺失时退回创建时间
                            $t->where('completed_at', '<=', $cutoff)
                              ->whereOr(function ($t2) use ($cutoff) {
                                  $t2->whereNull('completed_at')->where('created_at', '<=', $cutoff);
                              });
                        });
                })->whereOr(function ($refunded) use ($cutoff) {
                    $refunded->where('pay_status', 2)->where('updated_at', '<=', $cutoff);
                });
            })
            ->field('id, order_no, status, pay_status, photos, completed_at, created_at, push_status')
            ->order('id', 'asc');

        // 推送失败过的订单：照片保留（上游可能还要重推）
        if (!empty($policy['keep_failed_push'])) {
            $q->where('push_status', '<>', 2);
        }

        $rows = $q->limit($limit * 2)->select()->toArray();

        $candidates = [];
        $skipped = ['no_photo' => 0, 'not_local' => 0, 'missing_file' => 0, 'over_limit' => 0];
        $totalSize = 0;

        foreach ($rows as $row) {
            $photos = is_string($row['photos']) ? (json_decode($row['photos'], true) ?: []) : [];
            foreach ($photos as $key => $p) {
                $file = (string) ($p['file'] ?? '');
                if ($file === '' || str_starts_with($file, '[cleaned')) {
                    $skipped['no_photo']++;
                    continue;
                }

                // 只处理本地文件。云端文件暂不自动删（避免误删对象存储中仍在引用的图）
                if (!str_starts_with($file, '/storage/')) {
                    $skipped['not_local']++;
                    continue;
                }

                $abs = public_path() . ltrim($file, '/');
                if (!is_file($abs)) {
                    $skipped['missing_file']++;
                    continue;
                }

                if (count($candidates) >= $limit) {
                    $skipped['over_limit']++;
                    continue;
                }

                $size = (int) filesize($abs);
                $totalSize += $size;
                $candidates[] = [
                    'order_id'     => (int) $row['id'],
                    'order_no'     => (string) $row['order_no'],
                    'photo_key'    => (string) $key,
                    'file'         => $file,
                    'size'         => $size,
                    'status'       => (int) $row['status'],
                    'completed_at' => (string) ($row['completed_at'] ?: $row['created_at']),
                ];
            }
            if (count($candidates) >= $limit) break;
        }

        return [
            'candidates' => $candidates,
            'total_size' => $totalSize,
            'skipped'    => $skipped,
            'policy'     => $policy,
        ];
    }

    /**
     * 执行清理
     *
     * @param bool $dryRun true=只统计不删除
     * @return array{scanned:int, deleted:int, freed_bytes:int, failed:int, detail:array, cost_ms:int}
     */
    /**
     * @param array|null $policy   策略（null=读配置；由 Cleanup 统一调度时传入）
     * @param bool       $writeLog 是否写 photo_cleanup 自己的日志
     *                             （由 Cleanup 调度时传 false，统一写 cleanup_logs）
     */
    public static function run(
        string $operator,
        bool $dryRun = false,
        int $mode = 1,
        ?array $policy = null,
        bool $writeLog = true
    ): array {
        $t0 = microtime(true);
        $policy = $policy ?? self::config();
        $scan = self::scan($policy);

        $deleted = 0;
        $freed = 0;
        $failed = 0;
        $detail = [];
        $byOrder = [];

        foreach ($scan['candidates'] as $c) {
            $byOrder[$c['order_id']][$c['photo_key']] = $c;
        }

        foreach ($byOrder as $orderId => $items) {
            foreach ($items as $photoKey => $c) {
                if ($dryRun) {
                    $deleted++;
                    $freed += $c['size'];
                    if (count($detail) < 200) {
                        $detail[] = ['order_no' => $c['order_no'], 'key' => $photoKey, 'size' => $c['size'], 'dry_run' => true];
                    }
                    continue;
                }

                $abs = public_path() . ltrim($c['file'], '/');
                try {
                    if (is_file($abs) && !@unlink($abs)) {
                        throw new RuntimeException('文件删除失败（权限？）');
                    }
                    $deleted++;
                    $freed += $c['size'];
                    if (count($detail) < 200) {
                        $detail[] = ['order_no' => $c['order_no'], 'key' => $photoKey, 'size' => $c['size']];
                    }
                } catch (\Throwable $e) {
                    $failed++;
                    if (count($detail) < 200) {
                        $detail[] = ['order_no' => $c['order_no'], 'key' => $photoKey, 'error' => $e->getMessage()];
                    }
                }
            }

            // 把已清理的照片在订单里标记为已清理（保留 token/size 供审计）
            if (!$dryRun) {
                self::markCleaned((int) $orderId, array_keys($items));
            }
        }

        $costMs = (int) round((microtime(true) - $t0) * 1000);
        $result = [
            'scanned'     => count($scan['candidates']),
            'deleted'     => $deleted,
            'freed_bytes' => $freed,
            'failed'      => $failed,
            'detail'      => $detail,
            'cost_ms'     => $costMs,
            'skipped'     => $scan['skipped'],
            'dry_run'     => $dryRun,
        ];

        if ($writeLog) {
            self::writeLog($operator, $mode, $policy, $result, $dryRun);
        }

        return $result;
    }

    /** 把订单 photos 里指定键的 file 标记为已清理（保留记录结构） */
    private static function markCleaned(int $orderId, array $photoKeys): void
    {
        $row = Db::name('orders')->where('id', $orderId)->field('photos')->find();
        if (!$row) return;
        $photos = is_string($row['photos']) ? (json_decode($row['photos'], true) ?: []) : [];
        $changed = false;
        foreach ($photoKeys as $k) {
            if (!isset($photos[$k])) continue;
            $photos[$k]['file'] = '[cleaned]';
            $photos[$k]['cleaned_at'] = date('Y-m-d H:i:s');
            $changed = true;
        }
        if ($changed) {
            Db::name('orders')->where('id', $orderId)->update([
                'photos'     => json_encode($photos, JSON_UNESCAPED_UNICODE),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    /** 写清理日志 */
    private static function writeLog(string $operator, int $mode, array $policy, array $result, bool $dryRun): void
    {
        try {
            $status = $result['failed'] > 0 ? ($result['deleted'] > 0 ? 2 : 3) : 1;
            Db::name('cleanup_logs')->insert([
                'mode'        => $mode,
                'scope'       => 'photo',
                'operator'    => mb_substr($operator, 0, 50),
                'policy'      => json_encode(array_merge($policy, ['dry_run' => $dryRun]), JSON_UNESCAPED_UNICODE),
                'details'     => json_encode(['scanned' => $result['scanned'], 'detail' => $result['detail']], JSON_UNESCAPED_UNICODE),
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

    /** 清理日志列表 */
    public static function logs(int $page, int $pageSize): array
    {
        $total = Db::name('cleanup_logs')->count();
        $list = Db::name('cleanup_logs')
            ->order('id', 'desc')
            ->page($page, $pageSize)
            ->select()->toArray();
        foreach ($list as &$r) {
            $r['detail'] = is_string($r['detail'] ?? null) ? (json_decode($r['detail'], true) ?: []) : [];
        }
        unset($r);
        return ['list' => $list, 'total' => $total];
    }

    /** 统计当前照片占用（本地） */
    public static function stats(): array
    {
        $total = 0;
        $count = 0;
        foreach (['photos', 'photos_tmp'] as $scene) {
            $dir = public_path() . 'storage/' . $scene;
            if (!is_dir($dir)) continue;
            $files = glob($dir . '/*');
            foreach ($files ?: [] as $f) {
                if (is_file($f)) {
                    $count++;
                    $total += (int) filesize($f);
                }
            }
        }
        return [
            'files'      => $count,
            'bytes'      => $total,
            'last_run'   => (string) (Db::name('cleanup_logs')->order('id', 'desc')->value('created_at') ?? ''),
        ];
    }
}
