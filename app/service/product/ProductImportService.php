<?php
declare(strict_types=1);

namespace app\service\product;

use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\HtmlSanitizer;
use app\service\ImageStore;
use app\service\ProductType;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 上游产品导入：草稿规范化、入库、全量导入后台任务
 *
 * 全量导入按页扫描上游在售商品，已导入的自动跳过。
 * 任务状态落 product_import_tasks，由请求结束后异步触发 + 每分钟定时任务续跑，
 * 号码之家等有严格限频的上游会在限频时自动让出，下一分钟从当前页继续。
 */
final class ProductImportService
{
    public const TASK_QUEUED  = 0;
    public const TASK_RUNNING = 1;
    public const TASK_DONE    = 2;
    public const TASK_FAILED  = 3;
    public const TASK_CANCEL  = 4;

    public const TASK_STATUS_LABELS = [
        self::TASK_QUEUED  => '排队中',
        self::TASK_RUNNING => '处理中',
        self::TASK_DONE    => '已完成',
        self::TASK_FAILED  => '失败',
        self::TASK_CANCEL  => '已取消',
    ];

    /** 超过该秒数没有进度更新视为中断，重新排队 */
    private const STALE_SECONDS = 180;

    // ------------------------------------------------------------------
    // 全量导入任务
    // ------------------------------------------------------------------

    public static function createTask(int $channelId, int $adminId, int $importStatus, bool $transferImages): array
    {
        if (!in_array($importStatus, [0, 1, 2], true)) {
            $importStatus = 0;
        }
        self::resetStaleTasks();
        $active = Db::name('product_import_tasks')
            ->where('channel_id', $channelId)
            ->whereIn('status', [self::TASK_QUEUED, self::TASK_RUNNING])
            ->order('id', 'desc')
            ->find();
        if ($active) {
            throw new InvalidArgumentException('该渠道已有全量导入任务正在进行，请等待完成或先取消');
        }
        try {
            if (ProductSyncService::findActiveTask($channelId)) {
                throw new InvalidArgumentException('该渠道正在执行商品同步任务，请等待完成或先取消同步任务');
            }
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable) {
            // 老版本尚未执行升级脚本时，不阻塞原有导入功能
        }

        $now = date('Y-m-d H:i:s');
        $id = (int) Db::name('product_import_tasks')->insertGetId([
            'channel_id'      => $channelId,
            'admin_id'        => $adminId,
            'status'          => self::TASK_QUEUED,
            'import_status'   => $importStatus,
            'transfer_images' => $transferImages ? 1 : 0,
            'page_cursor'     => 1,
            'total_pages'     => 0,
            'total_upstream'  => 0,
            'scanned'         => 0,
            'imported'        => 0,
            'skipped'         => 0,
            'failed'          => 0,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $task = self::findTask($id);
        if (!$task) {
            throw new RuntimeException('创建全量导入任务失败');
        }
        return $task;
    }

    public static function findTask(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $task = Db::name('product_import_tasks')->where('id', $id)->find();
        return $task ?: null;
    }

    /** 某个渠道当前进行中的任务（不含已完成/失败/取消） */
    public static function findActiveTask(int $channelId): ?array
    {
        if ($channelId <= 0) {
            return null;
        }
        self::resetStaleTasks();
        $task = Db::name('product_import_tasks')
            ->where('channel_id', $channelId)
            ->whereIn('status', [self::TASK_QUEUED, self::TASK_RUNNING])
            ->order('id', 'desc')
            ->find();
        return $task ?: null;
    }

    public static function formatTask(array $task): array
    {
        if ($task === []) {
            return [];
        }
        $status = (int) ($task['status'] ?? self::TASK_QUEUED);
        $total = (int) ($task['total_upstream'] ?? 0);
        $scanned = (int) ($task['scanned'] ?? 0);
        if ($total > 0) {
            $scanned = min($scanned, $total);
        }
        $progress = $status === self::TASK_DONE
            ? 100
            : ($total > 0 ? (int) min(99, floor($scanned / $total * 100)) : 0);
        $channelId = (int) ($task['channel_id'] ?? 0);
        $channelName = $channelId > 0
            ? (string) (Db::name('channels')->where('id', $channelId)->value('name') ?? '')
            : '';

        return [
            'id'              => (int) ($task['id'] ?? 0),
            'channel_id'      => $channelId,
            'channel_name'    => $channelName,
            'status'          => $status,
            'status_text'     => self::TASK_STATUS_LABELS[$status] ?? '未知',
            'import_status'   => (int) ($task['import_status'] ?? 0),
            'transfer_images' => (int) ($task['transfer_images'] ?? 1) === 1,
            'page_cursor'     => (int) ($task['page_cursor'] ?? 1),
            'total_pages'     => (int) ($task['total_pages'] ?? 0),
            'total_upstream'  => $total,
            'scanned'         => $scanned,
            'imported'        => (int) ($task['imported'] ?? 0),
            'skipped'         => (int) ($task['skipped'] ?? 0),
            'failed'          => (int) ($task['failed'] ?? 0),
            'progress'        => $progress,
            'message'         => (string) ($task['message'] ?? ''),
            'last_error'      => (string) ($task['last_error'] ?? ''),
            'started_at'      => $task['started_at'] ?: null,
            'finished_at'     => $task['finished_at'] ?: null,
            'created_at'      => $task['created_at'] ?? null,
            'updated_at'      => $task['updated_at'] ?? null,
        ];
    }

    public static function cancelTask(int $taskId, int $adminId): array
    {
        $task = self::findTask($taskId);
        if (!$task) {
            throw new InvalidArgumentException('导入任务不存在');
        }
        $status = (int) $task['status'];
        if (in_array($status, [self::TASK_DONE, self::TASK_FAILED], true)) {
            throw new InvalidArgumentException('任务已结束，无法取消');
        }
        if ($status === self::TASK_CANCEL) {
            return $task;
        }
        $now = date('Y-m-d H:i:s');
        Db::name('product_import_tasks')
            ->where('id', $taskId)
            ->whereIn('status', [self::TASK_QUEUED, self::TASK_RUNNING])
            ->update([
                'status'      => self::TASK_CANCEL,
                'message'     => '用户已取消任务',
                'finished_at' => $now,
                'updated_at'  => $now,
            ]);
        return self::findTask($taskId) ?? $task;
    }

    public static function retryTask(int $taskId, int $adminId): array
    {
        $task = self::findTask($taskId);
        if (!$task) {
            throw new InvalidArgumentException('导入任务不存在');
        }
        $status = (int) $task['status'];
        if (!in_array($status, [self::TASK_FAILED, self::TASK_CANCEL], true)) {
            throw new InvalidArgumentException('只有失败或已取消的任务可以继续导入');
        }
        self::resetStaleTasks();
        $active = Db::name('product_import_tasks')
            ->where('channel_id', (int) $task['channel_id'])
            ->whereIn('status', [self::TASK_QUEUED, self::TASK_RUNNING])
            ->where('id', '<>', $taskId)
            ->find();
        if ($active) {
            throw new InvalidArgumentException('该渠道已有其他全量导入任务正在进行');
        }
        $now = date('Y-m-d H:i:s');
        Db::name('product_import_tasks')->where('id', $taskId)->update([
            'status'      => self::TASK_QUEUED,
            'message'     => '已重新排队',
            'last_error'  => null,
            'finished_at' => null,
            'started_at'  => null,
            'updated_at'  => $now,
        ]);
        $fresh = self::findTask($taskId) ?? $task;
        self::dispatchAsync($taskId, 20);
        return $fresh;
    }

    /** 恢复中断的任务（进程崩溃/超时） */
    public static function resetStaleTasks(): void
    {
        try {
            $before = date('Y-m-d H:i:s', time() - self::STALE_SECONDS);
            Db::name('product_import_tasks')
                ->where('status', self::TASK_RUNNING)
                ->where('updated_at', '<', $before)
                ->update([
                    'status'     => self::TASK_QUEUED,
                    'message'    => '上次处理中断，已重新排队',
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
        } catch (Throwable) {
            // 表未创建时静默，避免影响正常导入
        }
    }

    /** 请求结束后异步跑一小段；完成不了的任务由 product:import-run 每分钟续跑 */
    public static function dispatchAsync(int $taskId, int $maxSeconds = 20): void
    {
        register_shutdown_function(static function () use ($taskId, $maxSeconds): void {
            if (function_exists('fastcgi_finish_request')) {
                try {
                    fastcgi_finish_request();
                } catch (Throwable) {
                    // ignore
                }
            }
            ignore_user_abort(true);
            try {
                self::runTask($taskId, $maxSeconds);
            } catch (Throwable $e) {
                Log::error('[product-import] async task ' . $taskId . ' failed: ' . $e->getMessage());
            }
        });
    }

    /** 定时任务入口：恢复中断任务并处理排队任务 */
    public static function runPending(int $limit = 1, int $maxSeconds = 30): int
    {
        self::resetStaleTasks();
        $ids = Db::name('product_import_tasks')
            ->where('status', self::TASK_QUEUED)
            ->order('id', 'asc')
            ->limit(max(1, $limit))
            ->column('id');
        $done = 0;
        foreach ($ids as $id) {
            self::runTask((int) $id, $maxSeconds);
            $done++;
        }
        return $done;
    }

    /**
     * 执行/续跑一个全量导入任务
     *
     * @param int $maxSeconds 本轮最多执行多少秒，到点或上游限频时回到排队状态，下轮续跑
     */
    public static function runTask(int $taskId, int $maxSeconds = 30): void
    {
        $task = self::findTask($taskId);
        if (!$task) {
            return;
        }
        $status = (int) $task['status'];
        if (in_array($status, [self::TASK_DONE, self::TASK_FAILED, self::TASK_CANCEL], true)) {
            return;
        }

        $dir = self::taskDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            self::failTask($taskId, '无法创建导入任务目录');
            return;
        }
        $lockFp = @fopen($dir . DIRECTORY_SEPARATOR . 'task_' . $taskId . '.lock', 'c');
        if ($lockFp === false || !flock($lockFp, LOCK_EX | LOCK_NB)) {
            if ($lockFp !== false) {
                fclose($lockFp);
            }
            return;
        }

        try {
            $task = self::findTask($taskId);
            if (!$task) {
                return;
            }
            $status = (int) $task['status'];
            if (in_array($status, [self::TASK_DONE, self::TASK_FAILED, self::TASK_CANCEL], true)) {
                return;
            }
            $now = date('Y-m-d H:i:s');
            Db::name('product_import_tasks')->where('id', $taskId)->update([
                'status'     => self::TASK_RUNNING,
                'started_at' => $task['started_at'] ?: $now,
                'message'    => null,
                'updated_at' => $now,
            ]);
            if (function_exists('set_time_limit')) {
                @set_time_limit(max(60, $maxSeconds + 30));
            }

            $channelId = (int) $task['channel_id'];
            try {
                $channel = ChannelManager::makeById($channelId);
                if (!ChannelManager::capable($channelId, ChannelInterface::CAP_CATALOG)) {
                    throw new RuntimeException('该渠道不支持产品拉取');
                }
            } catch (Throwable $e) {
                self::failTask($taskId, $e->getMessage());
                return;
            }

            $importStatus = in_array((int) $task['import_status'], [0, 1, 2], true) ? (int) $task['import_status'] : 0;
            $transferImages = (int) $task['transfer_images'] === 1;
            $pageCursor = max(1, (int) $task['page_cursor']);
            $totalUpstream = max(0, (int) $task['total_upstream']);
            $totalPages = max(0, (int) $task['total_pages']);
            $scanned = max(0, (int) $task['scanned']);
            $imported = max(0, (int) $task['imported']);
            $skipped = max(0, (int) $task['skipped']);
            $failed = max(0, (int) $task['failed']);
            $lastError = (string) ($task['last_error'] ?? '');

            $existing = Db::name('products')->where('channel_id', $channelId)->column('channel_product_code');
            $existingMap = array_fill_keys(array_map('strval', $existing), true);

            $deadline = microtime(true) + max(1, $maxSeconds);
            $completed = false;
            $maxPages = 10000;

            while (!$completed) {
                if (self::isCancelled($taskId)) {
                    return;
                }
                if (microtime(true) >= $deadline) {
                    self::saveProgress($taskId, [
                        'status'          => self::TASK_QUEUED,
                        'message'         => '等待下一轮继续（已扫描 ' . min($scanned, $totalUpstream ?: $scanned) . ' / ' . ($totalUpstream ?: '?') . '）',
                    ], $pageCursor, $totalPages, $totalUpstream, $scanned, $imported, $skipped, $failed, $lastError);
                    return;
                }

                $page = $pageCursor;
                try {
                    $res = $channel->queryProducts($page, 1000, ['isOnSale' => 1]);
                } catch (Throwable $e) {
                    if (self::isRateLimitError($e)) {
                        self::saveProgress($taskId, [
                            'status'  => self::TASK_QUEUED,
                            'message' => '上游限频，等待下一轮继续（已扫描 ' . $scanned . ' / ' . ($totalUpstream ?: '?') . '）',
                        ], $pageCursor, $totalPages, $totalUpstream, $scanned, $imported, $skipped, $failed, $lastError);
                        return;
                    }
                    throw new RuntimeException('拉取上游第 ' . $page . ' 页失败：' . $e->getMessage(), 0, $e);
                }

                $list = is_array($res['list'] ?? null) ? array_values($res['list']) : [];
                $total = max(0, (int) ($res['total'] ?? 0));
                if ($total > 0) {
                    $totalUpstream = $total;
                }
                if ($page === 1 || $totalPages <= 0) {
                    $totalPages = $total > 0 && count($list) > 0
                        ? (int) ceil($total / count($list))
                        : 0;
                }
                if ($list === []) {
                    $completed = true;
                    break;
                }

                foreach ($list as $raw) {
                    if (self::isCancelled($taskId)) {
                        return;
                    }
                    // 页面内不再因时间片中断：整页处理完再让出，避免下一轮从同一页头部重复扫描；
                    // 时间片检查放在每页开始前（while 顶部）。

                    $scanned++;
                    if (!is_array($raw)) {
                        $failed++;
                        $lastError = '第 ' . $page . ' 页返回了无法识别的产品数据';
                        self::saveProgress($taskId, [], $page, $totalPages, $totalUpstream, $scanned, $imported, $skipped, $failed, $lastError);
                        continue;
                    }

                    try {
                        $draft = self::normalizeDraft($channel->normalizeProduct($raw));
                    } catch (Throwable $e) {
                        $failed++;
                        $lastError = '第 ' . $page . ' 页产品解析失败：' . $e->getMessage();
                        self::saveProgress($taskId, [], $page, $totalPages, $totalUpstream, $scanned, $imported, $skipped, $failed, $lastError);
                        continue;
                    }

                    $code = trim((string) ($draft['channel_product_code'] ?? ''));
                    if ($code === '') {
                        $skipped++;
                        $lastError = '第 ' . $page . ' 页存在缺少产品编码的记录，已跳过';
                        self::saveProgress($taskId, [], $page, $totalPages, $totalUpstream, $scanned, $imported, $skipped, $failed, $lastError);
                        continue;
                    }
                    if (isset($existingMap[$code]) || self::productExists($channelId, $code)) {
                        $existingMap[$code] = true;
                        $skipped++;
                        self::saveProgress($taskId, [], $page, $totalPages, $totalUpstream, $scanned, $imported, $skipped, $failed, $lastError);
                        continue;
                    }
                    if (!empty($draft['is_sku'])) {
                        $existingMap[$code] = true;
                        $skipped++;
                        $lastError = $code . '：多规格产品暂不支持，已跳过';
                        self::saveProgress($taskId, [], $page, $totalPages, $totalUpstream, $scanned, $imported, $skipped, $failed, $lastError);
                        continue;
                    }
                    if (trim((string) ($draft['title'] ?? '')) === '') {
                        $skipped++;
                        $lastError = $code . '：上游产品标题为空，已跳过';
                        self::saveProgress($taskId, [], $page, $totalPages, $totalUpstream, $scanned, $imported, $skipped, $failed, $lastError);
                        continue;
                    }

                    try {
                        self::insertImportedDraft($draft, $channelId, $importStatus, $transferImages);
                        $imported++;
                        $existingMap[$code] = true;
                    } catch (Throwable $e) {
                        $failed++;
                        $lastError = $code . '：写入失败：' . $e->getMessage();
                    }
                    self::saveProgress($taskId, [], $page, $totalPages, $totalUpstream, $scanned, $imported, $skipped, $failed, $lastError);
                }

                if ($totalPages > 0 && $page >= $totalPages) {
                    $completed = true;
                    break;
                }
                $pageCursor = $page + 1;
                if ($pageCursor > $maxPages) {
                    throw new RuntimeException('上游分页超过上限，已中止');
                }
                self::saveProgress($taskId, [], $pageCursor, $totalPages, $totalUpstream, $scanned, $imported, $skipped, $failed, $lastError);
            }

            if (self::isCancelled($taskId)) {
                return;
            }
            $now = date('Y-m-d H:i:s');
            $summary = sprintf('扫描 %d 个，导入 %d 个，跳过 %d 个', $scanned, $imported, $skipped);
            if ($failed > 0) {
                $summary .= '，失败 ' . $failed . ' 个';
            }
            if ($scanned === 0) {
                $summary = '未发现可导入的在售产品';
            }
            Db::name('product_import_tasks')
                ->where('id', $taskId)
                ->where('status', '<>', self::TASK_CANCEL)
                ->update([
                    'status'          => self::TASK_DONE,
                    'page_cursor'     => $pageCursor,
                    'total_pages'     => $totalPages,
                    'total_upstream'  => $totalUpstream,
                    'scanned'         => $scanned,
                    'imported'        => $imported,
                    'skipped'         => $skipped,
                    'failed'          => $failed,
                    'last_error'      => $lastError !== '' ? mb_substr($lastError, 0, 500) : null,
                    'message'         => $summary,
                    'finished_at'     => $now,
                    'updated_at'      => $now,
                ]);
        } catch (Throwable $e) {
            self::failTask($taskId, $e->getMessage());
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    private static function saveProgress(
        int $taskId,
        array $extra,
        int $pageCursor,
        int $totalPages,
        int $totalUpstream,
        int $scanned,
        int $imported,
        int $skipped,
        int $failed,
        string $lastError
    ): void {
        $data = array_merge([
            'page_cursor'    => $pageCursor,
            'total_pages'    => $totalPages,
            'total_upstream' => $totalUpstream,
            'scanned'        => $scanned,
            'imported'       => $imported,
            'skipped'        => $skipped,
            'failed'         => $failed,
            'last_error'     => $lastError !== '' ? mb_substr($lastError, 0, 500) : null,
        ], $extra);
        $data['updated_at'] = date('Y-m-d H:i:s');
        $query = Db::name('product_import_tasks')->where('id', $taskId);
        // 状态回写时不要覆盖用户已取消（避免与取消操作竞态）
        if (isset($data['status']) && (int) $data['status'] !== self::TASK_CANCEL) {
            $query->where('status', '<>', self::TASK_CANCEL);
        }
        $query->update($data);
    }

    private static function failTask(int $taskId, string $message): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('product_import_tasks')
            ->where('id', $taskId)
            ->where('status', '<>', self::TASK_CANCEL)
            ->update([
                'status'      => self::TASK_FAILED,
                'message'     => '导入失败：' . mb_substr($message, 0, 400),
                'last_error'  => mb_substr($message, 0, 500),
                'finished_at' => $now,
                'updated_at'  => $now,
            ]);
    }

    private static function isCancelled(int $taskId): bool
    {
        $status = Db::name('product_import_tasks')->where('id', $taskId)->value('status');
        return (int) $status === self::TASK_CANCEL;
    }

    private static function isRateLimitError(Throwable $e): bool
    {
        $msg = mb_strtolower($e->getMessage());
        foreach ([
            '限频', '频率', '每分钟最多', '每 60 秒', '每60秒',
            '稍后再试', '稍后重试', '请求过于频繁', '查询过于频繁',
            'too many', 'rate limit', '429',
        ] as $needle) {
            if (str_contains($msg, $needle)) {
                return true;
            }
        }
        return false;
    }

    private static function productExists(int $channelId, string $code): bool
    {
        return Db::name('products')
            ->where('channel_id', $channelId)
            ->where('channel_product_code', $code)
            ->value('id') !== null;
    }

    private static function taskDir(): string
    {
        return rtrim(root_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'runtime'
            . DIRECTORY_SEPARATOR . 'product_import';
    }

    // ------------------------------------------------------------------
    // 草稿规范化与入库（原 Product 控制器内方法，供单条/批量/全量共用）
    // ------------------------------------------------------------------

    /** 根据白名单规模推断后台配置方式：覆盖大部分省份 → 禁发模式 */
    private static function inferRegionMode(mixed $regions): int
    {
        if (is_string($regions)) {
            $regions = json_decode($regions, true) ?: [];
        }
        if (!is_array($regions) || $regions === []) {
            return 2;
        }
        return count($regions) >= 15 ? 2 : 1;
    }

    /** 把标准化草稿写入 products（可选图片转存与富文本拼装） */
    public static function insertImportedDraft(array $draft, int $channelId, int $status, bool $transferImages = false): int
    {
        // 数据库 URL 字段为 VARCHAR(1000)，防止上游超长 URL 触发 1406 截断错误
        foreach (['cover_img', 'photo4_demo', 'detail_img', 'activation_img'] as $urlKey) {
            if (isset($draft[$urlKey]) && is_string($draft[$urlKey]) && mb_strlen($draft[$urlKey]) > 1000) {
                $draft[$urlKey] = mb_substr($draft[$urlKey], 0, 1000);
            }
        }
        // 图片转存（仅开启时；失败回退使用原始 URL，不阻塞导入）
        if ($transferImages) {
            foreach (['cover_img', 'photo4_demo', 'detail_img', 'activation_img'] as $imgKey) {
                if (empty($draft[$imgKey])) {
                    continue;
                }
                try {
                    $draft[$imgKey] = ImageStore::saveFromUrl($draft[$imgKey]);
                } catch (Throwable) {
                    // 单张失败保留原 URL
                }
            }
        }
        // 详情图 → 详情图文（上游没有富文本，只有一张详情图）
        if (empty($draft['detail_content']) && !empty($draft['detail_img'])) {
            $draft['detail_content'] = '<p><img src="'
                . htmlspecialchars((string) $draft['detail_img'], ENT_QUOTES, 'UTF-8')
                . '" style="max-width:100%"></p>';
        }
        // 激活说明图 → 追加到激活说明
        if (!empty($draft['activation_img'])) {
            $draft['activation_desc'] = (string) ($draft['activation_desc'] ?? '')
                . '<p><img src="' . htmlspecialchars((string) $draft['activation_img'], ENT_QUOTES, 'UTF-8')
                . '" style="max-width:100%"></p>';
        }
        // 富文本内联图片转存（号易等上游的详情图文本身是 <img> HTML）
        if ($transferImages) {
            $draft['detail_content']  = self::transferRichImages($draft['detail_content'] ?? null);
            $draft['activation_desc'] = self::transferRichImages($draft['activation_desc'] ?? null);
        }
        // 上游富文本同样不可信：入库前统一白名单净化
        foreach (['activation_desc', 'first_charge_desc', 'delivery_desc', 'detail_content', 'popup_content'] as $richField) {
            if (array_key_exists($richField, $draft) && $draft[$richField] !== null) {
                $draft[$richField] = HtmlSanitizer::clean((string) $draft[$richField]);
            }
        }
        // 首充说明是纯文本，模板角标会从中提取金额
        $draft['first_charge_desc'] = self::normalizePlainText($draft['first_charge_desc'] ?? null, 500);

        $now = date('Y-m-d H:i:s');
        return (int) Db::name('products')->insertGetId([
            'product_type'        => $draft['product_type'],
            'title'               => $draft['title'],
            'subtitle'            => $draft['subtitle'],
            'operator'            => $draft['operator'],
            'supported_operators' => ($draft['product_type'] === ProductType::DEVICE && !empty($draft['supported_operators']))
                ? json_encode(ProductType::normalizeOperators($draft['supported_operators']), JSON_UNESCAPED_UNICODE) : null,
            'cover_img'           => $draft['cover_img'],
            'selling_points'      => json_encode($draft['selling_points'], JSON_UNESCAPED_UNICODE),
            'monthly_fee'         => $draft['monthly_fee'] !== null && $draft['monthly_fee'] !== '' ? (float) $draft['monthly_fee'] : null,
            'data_general'        => $draft['data_general'],
            'data_directional'    => $draft['data_directional'],
            'broadband_rate'      => $draft['broadband_rate'] ?? null,
            'broadband_up_rate'   => $draft['broadband_up_rate'] ?? null,
            'broadband_extra'     => $draft['broadband_extra'] ?? null,
            'broadband_install_cost' => ($draft['broadband_install_cost'] ?? null) !== null && $draft['broadband_install_cost'] !== ''
                ? (float) $draft['broadband_install_cost'] : null,
            'broadband_payment_model' => (int) ($draft['broadband_payment_model'] ?? 0) === 1 ? 1 : 0,
            'is_converged'        => (int) ($draft['is_converged'] ?? 0),
            'voice_minutes'       => $draft['voice_minutes'],
            'contract_period'     => $draft['contract_period'],
            'age_min'             => $draft['age_min'],
            'age_max'             => $draft['age_max'],
            'rebate_type'         => $draft['rebate_type'],
            'settlement_note'     => $draft['settlement_note'],
            'channel_note'        => $draft['channel_note'] ?? null,
            'upstream_commission' => $draft['upstream_commission'],
            'source_type'         => 2,
            'channel_id'          => $channelId,
            'channel_product_code' => $draft['channel_product_code'],
            'upstream_contract_id' => ($draft['upstream_contract_id'] ?? null) !== null
                && trim((string) $draft['upstream_contract_id']) !== ''
                ? trim((string) $draft['upstream_contract_id']) : null,
            'upstream_raw'        => json_encode($draft['upstream_raw'], JSON_UNESCAPED_UNICODE),
            'location_desc'       => $draft['location_desc'],
            'forbidden_regions'   => $draft['forbidden_regions'],
            'delivery_method'     => $draft['delivery_method'],
            'service_regions'     => !empty($draft['service_regions'])
                ? json_encode($draft['service_regions'], JSON_UNESCAPED_UNICODE) : null,
            'region_mode'         => self::inferRegionMode($draft['service_regions'] ?? null),
            'need_select_number'  => $draft['need_select_number'],
            'select_number_code'  => $draft['select_number_code'],
            // 上游要求短信验证 → 自动开启 C 端短信验证（verify_mode=1）；设备无实名/验证
            'verify_mode'         => $draft['product_type'] === ProductType::DEVICE ? 0 : (!empty($draft['need_sms_code']) ? 1 : 0),
            'need_idcard_photos'  => $draft['need_idcard_photos'],
            'need_photo4'         => $draft['need_photo4'],
            'photo4_title'        => $draft['photo4_title'],
            'photo4_prompt'       => $draft['photo4_prompt'],
            'photo4_demo'         => $draft['photo4_demo'],
            'activation_desc'     => $draft['activation_desc'],
            'first_charge_desc'   => $draft['first_charge_desc'],
            'delivery_desc'       => $draft['delivery_desc'],
            'detail_content'      => $draft['detail_content'],
            'tariff_desc'         => self::normalizeTariffDesc($draft['tariff_desc'] ?? null),
            'popup_content'       => $draft['popup_content'] ?? null,
            'take_down_time'      => $draft['take_down_time'],
            'status'              => $status,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);
    }

    /**
     * 富文本内联图片转存
     *
     * 上游详情图文常是 <img src="上游CDN">，直接入库会在上游换图/防盗链后破图。
     * 逐张下载到当前存储驱动；单张失败保留原 URL，不阻塞导入。最多处理 12 张。
     */
    private static function transferRichImages(?string $html): ?string
    {
        if ($html === null || $html === '' || !str_contains($html, '<img')) {
            return $html;
        }
        $count = 0;
        $seen  = [];
        $out = preg_replace_callback(
            '/<img\b[^>]*\bsrc=(["\'])([^"\']+)\1[^>]*>/i',
            function (array $m) use (&$count, &$seen): string {
                if ($count >= 12) {
                    return $m[0];
                }
                $src = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!preg_match('#^https?://#i', $src)) {
                    return $m[0];
                }
                if (isset($seen[$src])) {
                    return str_replace($m[2], $seen[$src], $m[0]);
                }
                try {
                    $new = ImageStore::saveFromUrl($src);
                } catch (Throwable) {
                    return $m[0];
                }
                if ($new === '' || $new === $src) {
                    return $m[0];
                }
                $seen[$src] = htmlspecialchars($new, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $count++;
                return str_replace($m[2], $seen[$src], $m[0]);
            },
            $html
        );
        return $out ?? $html;
    }

    /**
     * 上游草稿补默认值
     *
     * 不同适配器 normalizeProduct() 返回的键并不完全一致（有的没有 age/settlement/
     * location/delivery/photo4 等）。导入前统一补齐，避免「未定义数组键」导致 500。
     */
    public static function normalizeDraft(array $draft): array
    {
        $defaults = [
            'product_type'         => 'sim',
            'title'                => '',
            'subtitle'             => '',
            'operator'             => null,
            'supported_operators'  => [],
            'cover_img'            => '',
            'selling_points'       => [],
            'monthly_fee'          => null,
            'data_general'         => null,
            'data_directional'     => null,
            'broadband_rate'       => null,
            'broadband_up_rate'    => null,
            'broadband_extra'      => null,
            'broadband_install_cost' => null,
            'broadband_payment_model' => 0,
            'is_converged'         => 0,
            'voice_minutes'        => null,
            'contract_period'      => null,
            'age_min'              => null,
            'age_max'              => null,
            'rebate_type'          => null,
            'settlement_note'      => null,
            'channel_note'         => null,
            'upstream_commission'  => null,
            'channel_product_code' => '',
            'upstream_contract_id' => null,
            'is_sku'               => false,
            'upstream_raw'         => [],
            'location_desc'        => null,
            'forbidden_regions'    => null,
            'delivery_method'      => null,
            'service_regions'      => null,
            'need_select_number'   => 0,
            'need_sms_code'        => 0,
            'need_idcard_photos'   => 0,
            'need_photo4'          => 0,
            'photo4_title'         => null,
            'photo4_prompt'        => null,
            'photo4_demo'          => null,
            'select_number_code'   => null,
            'activation_desc'      => null,
            'first_charge_desc'    => null,
            'delivery_desc'        => null,
            'detail_content'       => null,
            'tariff_desc'          => null,
            'popup_content'        => null,
            'detail_img'           => null,
            'activation_img'       => null,
            'take_down_time'       => null,
        ];
        $merged = array_replace($defaults, array_intersect_key($draft, $defaults));
        // 上游宽带草稿兼容：历史适配器把速率放在 data_general、附加说明放在 data_directional
        if ((string) $merged['product_type'] === 'broadband') {
            $merged['need_select_number'] = 0;
            $merged['broadband_payment_model'] = (int) ($merged['broadband_payment_model'] ?? 0) === 1 ? 1 : 0;
            if (trim((string) ($merged['broadband_rate'] ?? '')) === '' && trim((string) ($merged['data_general'] ?? '')) !== '') {
                $merged['broadband_rate'] = $merged['data_general'];
                $merged['data_general'] = null;
            }
            if (trim((string) ($merged['broadband_extra'] ?? '')) === '' && trim((string) ($merged['data_directional'] ?? '')) !== '') {
                $merged['broadband_extra'] = $merged['data_directional'];
                $merged['data_directional'] = null;
            }
        }
        if (!is_array($merged['selling_points'])) {
            $merged['selling_points'] = [];
        }
        if (!is_array($merged['upstream_raw'])) {
            $merged['upstream_raw'] = [];
        }
        if ((string) $merged['product_type'] === ProductType::DEVICE) {
            $merged['operator'] = null;
            $merged['supported_operators'] = ProductType::normalizeOperators($merged['supported_operators'] ?? []);
            $merged['need_select_number'] = 0;
            $merged['need_idcard_photos'] = 0;
            $merged['need_photo4'] = 0;
            $merged['need_sms_code'] = 0;
        }
        return $merged;
    }

    /** 详情模板资费 JSON：兼容历史纯文本，统一清洗后存 JSON */
    public static function normalizeTariffDesc(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }
        $decoded = null;
        if (str_starts_with($raw, '{')) {
            $decoded = json_decode($raw, true);
        }
        if (!is_array($decoded)) {
            $decoded = ['lines' => $raw];
        }
        $clean = static function (mixed $v, int $max): string {
            $text = html_entity_decode(strip_tags((string) $v), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = str_replace(["\r\n", "\r"], "\n", $text);
            $text = trim(preg_replace('/[ \t]+/u', ' ', $text) ?? '');
            return mb_substr($text, 0, $max);
        };
        $lines = static function (mixed $v, int $max) use ($clean): array {
            $items = is_array($v) ? $v : (preg_split('/\r?\n/u', (string) $v) ?: []);
            $out = [];
            foreach ($items as $item) {
                $text = $clean($item, 500);
                if ($text !== '') {
                    $out[] = $text;
                }
                if (count($out) >= $max) {
                    break;
                }
            }
            return $out;
        };
        $out = [
            'original_plan' => $clean($decoded['original_plan'] ?? '', 200),
            'lines'         => $lines($decoded['lines'] ?? '', 20),
            'summary'       => $clean($decoded['summary'] ?? '', 1000),
            'extra_tips'    => $lines($decoded['extra_tips'] ?? '', 10),
        ];
        if ($out['original_plan'] === '' && $out['lines'] === [] && $out['summary'] === '' && $out['extra_tips'] === []) {
            return null;
        }
        return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
    }

    /** 模板资费说明：纯文本、保留换行、去 HTML、最多 3000 字 */
    public static function normalizePlainText(mixed $value, int $max = 3000): ?string
    {
        $text = strip_tags((string) ($value ?? ''));
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = array_map(
            static fn (string $line): string => trim($line),
            explode("\n", $text)
        );
        $lines = array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
        $text = trim(implode("\n", $lines));
        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
