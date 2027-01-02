<?php
declare(strict_types=1);

namespace app\service\product;

use app\service\AuditLog;
use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\openapi\CallbackService;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 上游商品目录同步任务（渠道级）
 *
 * 触发方式：
 *   auto           定时任务（按该渠道 auto_publish / auto_restore 开关快照执行）
 *   manual_offline 渠道管理「同步下架」：只拉在售目录比对并下架本地多余商品
 *   manual_full    手动完整同步（按渠道开关执行）
 *   callback       商品上架回调发现本地缺失时异步补拉
 *
 * 安全策略：
 *   1. 必须完整扫描上游在售目录后才执行下架；中途失败/限频/取消/空列表绝不改下架状态
 *   2. 上游返回空列表或总数异常时中止，不清空本地商品
 *   3. 只处理本渠道账户的 source_type=2 商品；人工下架/草稿不自动恢复
 *   4. 支持断点续跑：每页进度落库，已扫描编码写任务临时文件，由 schedule:run 每分钟续跑
 */
final class ProductSyncService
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

    public const TRIGGER_LABELS = [
        'auto'           => '定时同步',
        'manual_offline' => '手动同步下架',
        'manual_full'    => '手动完整同步',
        'callback'       => '回调补拉',
    ];

    private const STALE_SECONDS = 180;
    private const RESULT_LIST_LIMIT = 500;
    private const MAX_PAGES = 10000;

    // ------------------------------------------------------------------
    // 任务查询 / 格式化
    // ------------------------------------------------------------------

    public static function findTask(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $task = Db::name('product_sync_tasks')->where('id', $id)->find();
        return $task ?: null;
    }

    public static function findLatestByChannel(int $channelId): ?array
    {
        if ($channelId <= 0) {
            return null;
        }
        $task = Db::name('product_sync_tasks')
            ->where('channel_id', $channelId)
            ->order('id', 'desc')
            ->find();
        return $task ?: null;
    }

    public static function findActiveTask(int $channelId): ?array
    {
        if ($channelId <= 0) {
            return null;
        }
        self::resetStaleTasks();
        $task = Db::name('product_sync_tasks')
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
        $result = self::decodeResult($task['result'] ?? null);

        return [
            'id'              => (int) ($task['id'] ?? 0),
            'channel_id'      => $channelId,
            'channel_name'    => $channelName,
            'trigger_type'    => (string) ($task['trigger_type'] ?? 'auto'),
            'trigger_text'    => self::TRIGGER_LABELS[(string) ($task['trigger_type'] ?? 'auto')] ?? '同步',
            'mode'            => (string) ($task['mode'] ?? 'full'),
            'status'          => $status,
            'status_text'     => self::TASK_STATUS_LABELS[$status] ?? '未知',
            'auto_publish'    => (int) ($task['auto_publish'] ?? 0) === 1,
            'auto_restore'    => (int) ($task['auto_restore'] ?? 0) === 1,
            'page_cursor'     => (int) ($task['page_cursor'] ?? 1),
            'total_pages'     => (int) ($task['total_pages'] ?? 0),
            'total_upstream'  => $total,
            'scanned'         => $scanned,
            'imported'        => (int) ($task['imported'] ?? 0),
            'restored'        => (int) ($task['restored'] ?? 0),
            'offlined'        => (int) ($task['offlined'] ?? 0),
            'skipped'         => (int) ($task['skipped'] ?? 0),
            'failed'          => (int) ($task['failed'] ?? 0),
            'progress'        => $progress,
            'message'         => (string) ($task['message'] ?? ''),
            'last_error'      => (string) ($task['last_error'] ?? ''),
            'result'          => $result,
            'started_at'      => $task['started_at'] ?: null,
            'finished_at'     => $task['finished_at'] ?: null,
            'created_at'      => $task['created_at'] ?? null,
            'updated_at'      => $task['updated_at'] ?? null,
        ];
    }

    /** 渠道列表批量取每个渠道最近一次同步任务 */
    public static function latestTasksByChannels(array $channelIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $channelIds))));
        if ($ids === []) {
            return [];
        }
        $sub = Db::name('product_sync_tasks')
            ->whereIn('channel_id', $ids)
            ->field('MAX(id)')
            ->group('channel_id')
            ->buildSql();
        $rows = Db::name('product_sync_tasks')
            ->whereRaw('id IN ' . $sub)
            ->select()
            ->toArray();
        $out = [];
        foreach ($rows as $row) {
            $formatted = self::formatTask($row);
            // 渠道列表只需摘要；完整导入/下架明细走 syncTask 详情接口
            unset($formatted['result']);
            $out[(int) $row['channel_id']] = $formatted;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // 任务创建
    // ------------------------------------------------------------------

    public static function createTask(
        int $channelId,
        string $triggerType = 'auto',
        ?array $channelRow = null,
        int $adminId = 0
    ): array {
        $triggerType = in_array($triggerType, ['auto', 'manual_offline', 'manual_full', 'callback'], true)
            ? $triggerType : 'auto';
        $mode = $triggerType === 'manual_offline' ? 'offline' : 'full';

        $channel = $channelRow ?: Db::name('channels')->where('id', $channelId)->find();
        if (!$channel) {
            throw new InvalidArgumentException('渠道账户不存在');
        }
        if ((int) $channel['status'] !== 1) {
            throw new InvalidArgumentException('渠道账户已停用，无法执行商品同步');
        }
        $caps = ChannelManager::capabilitiesOf((string) $channel['code']);
        if (empty($caps[ChannelInterface::CAP_CATALOG])) {
            throw new InvalidArgumentException('该渠道适配器不支持商品列表拉取，无法同步');
        }
        $creds = ChannelManager::decodeCredentials($channel);
        $credErrors = ChannelManager::validateCredentials((string) $channel['code'], $creds);
        if ($credErrors !== []) {
            throw new InvalidArgumentException('渠道凭证不完整：' . implode('；', $credErrors));
        }

        self::resetStaleTasks();
        $active = self::findActiveTask($channelId);
        if ($active) {
            throw new InvalidArgumentException('该渠道已有同步任务正在进行，请等待完成');
        }
        if (ProductImportService::findActiveTask($channelId)) {
            throw new InvalidArgumentException('该渠道已有全量导入任务正在进行，请等待完成或先取消');
        }

        $autoPublish = 0;
        $autoRestore = 0;
        if ($mode !== 'offline') {
            $autoPublish = (int) ($channel['auto_publish'] ?? 0) === 1 ? 1 : 0;
            $autoRestore = $autoPublish && (int) ($channel['auto_restore'] ?? 0) === 1 ? 1 : 0;
        }

        $now = date('Y-m-d H:i:s');
        $id = (int) Db::name('product_sync_tasks')->insertGetId([
            'channel_id'   => $channelId,
            'admin_id'     => max(0, $adminId),
            'trigger_type' => $triggerType,
            'mode'         => $mode,
            'status'       => self::TASK_QUEUED,
            'auto_publish' => $autoPublish,
            'auto_restore' => $autoRestore,
            'page_cursor'  => 1,
            'total_pages'  => 0,
            'total_upstream' => 0,
            'scanned'      => 0,
            'imported'     => 0,
            'restored'     => 0,
            'offlined'     => 0,
            'skipped'      => 0,
            'failed'       => 0,
            'created_at'   => $now,
            'updated_at'   => $now,
        ]);
        $task = self::findTask($id);
        if (!$task) {
            throw new RuntimeException('创建商品同步任务失败');
        }
        return $task;
    }

    /**
     * 每日定时：为所有启用的、具备商品列表能力的渠道创建同步任务
     *
     * @return array{created:array,skipped:array}
     */
    public static function enqueueAutoTasks(int $onlyChannelId = 0): array
    {
        $query = Db::name('channels')->where('status', 1)->order('id', 'asc');
        if ($onlyChannelId > 0) {
            $query->where('id', $onlyChannelId);
        }
        $rows = $query->select()->toArray();
        $created = [];
        $skipped = [];
        foreach ($rows as $row) {
            $channelId = (int) $row['id'];
            $caps = ChannelManager::capabilitiesOf((string) $row['code']);
            if (empty($caps[ChannelInterface::CAP_CATALOG])) {
                $skipped[] = ['channel_id' => $channelId, 'name' => (string) $row['name'], 'reason' => '无商品列表接口'];
                continue;
            }
            try {
                $task = self::createTask($channelId, 'auto', $row, 0);
                $created[] = $task;
            } catch (Throwable $e) {
                $skipped[] = ['channel_id' => $channelId, 'name' => (string) $row['name'], 'reason' => $e->getMessage()];
            }
        }
        return ['created' => $created, 'skipped' => $skipped];
    }

    public static function cancelTask(int $taskId, int $adminId = 0): array
    {
        $task = self::findTask($taskId);
        if (!$task) {
            throw new InvalidArgumentException('同步任务不存在');
        }
        $status = (int) $task['status'];
        if (in_array($status, [self::TASK_DONE, self::TASK_FAILED], true)) {
            throw new InvalidArgumentException('任务已结束，无法取消');
        }
        if ($status === self::TASK_CANCEL) {
            return $task;
        }
        $now = date('Y-m-d H:i:s');
        Db::name('product_sync_tasks')
            ->where('id', $taskId)
            ->whereIn('status', [self::TASK_QUEUED, self::TASK_RUNNING])
            ->update([
                'status'      => self::TASK_CANCEL,
                'message'     => '用户已取消同步任务',
                'finished_at' => $now,
                'updated_at'  => $now,
            ]);
        self::cleanupTaskFile($taskId);
        return self::findTask($taskId) ?? $task;
    }

    // ------------------------------------------------------------------
    // 任务执行
    // ------------------------------------------------------------------

    public static function resetStaleTasks(): void
    {
        $before = date('Y-m-d H:i:s', time() - self::STALE_SECONDS);
        Db::name('product_sync_tasks')
            ->where('status', self::TASK_RUNNING)
            ->where('updated_at', '<', $before)
            ->update([
                'status'     => self::TASK_QUEUED,
                'message'    => '任务执行中断，已重新排队',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }

    /** 请求结束后异步跑一小段；未完成由 product:sync-run 每分钟续跑 */
    public static function dispatchAsync(int $taskId, int $maxSeconds = 20): void
    {
        register_shutdown_function(static function () use ($taskId, $maxSeconds): void {
            if (function_exists('fastcgi_finish_request')) {
                try {
                    fastcgi_finish_request();
                } catch (Throwable) {
                }
            }
            ignore_user_abort(true);
            try {
                self::runTask($taskId, $maxSeconds);
            } catch (Throwable $e) {
                Log::error('[product-sync] async task ' . $taskId . ' failed: ' . $e->getMessage());
            }
        });
    }

    public static function runPending(int $limit = 1, int $maxSeconds = 25): int
    {
        self::resetStaleTasks();
        $ids = Db::name('product_sync_tasks')
            ->where('status', self::TASK_QUEUED)
            ->order('updated_at', 'asc')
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

    public static function runTask(int $taskId, int $maxSeconds = 25): void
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
            self::failTask($taskId, '无法创建商品同步任务目录');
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
            Db::name('product_sync_tasks')->where('id', $taskId)->update([
                'status'     => self::TASK_RUNNING,
                'started_at' => $task['started_at'] ?: $now,
                'message'    => null,
                'updated_at' => $now,
            ]);
            if (function_exists('set_time_limit')) {
                @set_time_limit(max(60, $maxSeconds + 30));
            }
            self::executeTask($taskId, $task, $maxSeconds);
        } catch (Throwable $e) {
            self::failTask($taskId, $e->getMessage());
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    private static function executeTask(int $taskId, array $task, int $maxSeconds): void
    {
        $channelId = (int) $task['channel_id'];
        $channelRow = Db::name('channels')->where('id', $channelId)->find();
        if (!$channelRow) {
            self::failTask($taskId, '渠道账户不存在');
            return;
        }
        if ((int) $channelRow['status'] !== 1) {
            self::failTask($taskId, '渠道账户已停用，已中止同步，未下架任何商品');
            return;
        }
        if (!ChannelManager::capable($channelId, ChannelInterface::CAP_CATALOG)) {
            self::failTask($taskId, '该渠道适配器不支持商品列表拉取');
            return;
        }
        try {
            $channel = ChannelManager::make($channelRow);
        } catch (Throwable $e) {
            self::failTask($taskId, $e->getMessage());
            return;
        }

        // 与手动全量导入互斥；若导入任务正在跑，暂缓到下一轮
        if (ProductImportService::findActiveTask($channelId)) {
            self::saveProgress($taskId, [
                'status'  => self::TASK_QUEUED,
                'message' => '该渠道有全量导入任务进行中，等待下一轮继续',
            ], max(1, (int) $task['page_cursor']), (int) $task['total_pages'], (int) $task['total_upstream'],
                (int) $task['scanned'], (int) $task['imported'], (int) $task['restored'], (int) $task['offlined'],
                (int) $task['skipped'], (int) $task['failed'], (string) ($task['last_error'] ?? ''));
            return;
        }

        $isOffline = ($task['mode'] ?? 'full') === 'offline';
        $autoPublish = !$isOffline && (int) ($task['auto_publish'] ?? 0) === 1;
        $autoRestore = $autoPublish && (int) ($task['auto_restore'] ?? 0) === 1;

        $pageCursor = max(1, (int) ($task['page_cursor'] ?? 1));
        $totalPages = max(0, (int) ($task['total_pages'] ?? 0));
        $totalUpstream = max(0, (int) ($task['total_upstream'] ?? 0));
        $scanned = max(0, (int) ($task['scanned'] ?? 0));
        $imported = max(0, (int) ($task['imported'] ?? 0));
        $restored = max(0, (int) ($task['restored'] ?? 0));
        $offlined = max(0, (int) ($task['offlined'] ?? 0));
        $skipped = max(0, (int) ($task['skipped'] ?? 0));
        $failed = max(0, (int) ($task['failed'] ?? 0));
        $lastError = (string) ($task['last_error'] ?? '');
        $result = self::decodeResult($task['result'] ?? null);

        $codeFile = self::codeFilePath($taskId);
        if ($pageCursor > 1 && !is_file($codeFile)) {
            // 运行目录被清理后无法还原已扫描集合，从头扫描，避免错误下架
            $pageCursor = 1;
            $totalPages = 0;
            $totalUpstream = 0;
            $scanned = 0;
        }
        if (!is_file($codeFile)) {
            @file_put_contents($codeFile, '');
        }

        // 加载本地该账户产品映射（号码之家额外按 contractId 兜底匹配）
        $localRows = Db::name('products')
            ->where('channel_id', $channelId)
            ->where('source_type', 2)
            ->field('id,title,channel_product_code,upstream_contract_id,status,auto_down,take_down_time')
            ->select()
            ->toArray();
        $byCode = [];
        $byContract = [];
        foreach ($localRows as $row) {
            $c = trim((string) ($row['channel_product_code'] ?? ''));
            if ($c !== '' && !isset($byCode[$c])) {
                $byCode[$c] = $row;
            }
            $ct = trim((string) ($row['upstream_contract_id'] ?? ''));
            if ($ct !== '' && !isset($byContract[$ct])) {
                $byContract[$ct] = $row;
            }
        }

        $deadline = microtime(true) + max(1, $maxSeconds);
        $completed = false;

        while (!$completed) {
            if (self::isCancelled($taskId)) {
                self::cleanupTaskFile($taskId);
                return;
            }
            if (microtime(true) >= $deadline) {
                self::saveProgress($taskId, [
                    'status'  => self::TASK_QUEUED,
                    'message' => '等待下一轮继续（已扫描 ' . min($scanned, $totalUpstream ?: $scanned) . ' / ' . ($totalUpstream ?: '?') . '）',
                ], $pageCursor, $totalPages, $totalUpstream, $scanned, $imported, $restored, $offlined, $skipped, $failed, $lastError);
                return;
            }

            $page = $pageCursor;
            try {
                // 轻量模式：只拉目录基础行，不逐商品拉详情；新商品需要导入时再 enrich
                $res = $channel->queryProducts($page, 1000, ['isOnSale' => 1, 'light' => 1]);
            } catch (Throwable $e) {
                if (self::isRateLimitError($e)) {
                    self::saveProgress($taskId, [
                        'status'  => self::TASK_QUEUED,
                        'message' => '上游限频，等待下一轮继续（已扫描 ' . $scanned . ' / ' . ($totalUpstream ?: '?') . '）',
                    ], $pageCursor, $totalPages, $totalUpstream, $scanned, $imported, $restored, $offlined, $skipped, $failed, $lastError);
                    return;
                }
                throw new RuntimeException('拉取上游第 ' . $page . ' 页失败：' . $e->getMessage(), 0, $e);
            }

            $list = is_array($res['list'] ?? null) ? array_values($res['list']) : [];
            $total = max(0, (int) ($res['total'] ?? 0));

            if ($page === 1 && $list === []) {
                self::failTask($taskId, '上游返回空商品列表，已中止同步，未下架任何商品');
                return;
            }
            if ($page === 1 && $total <= 0 && $list !== []) {
                self::failTask($taskId, '上游未返回有效商品总数，已中止同步，未下架任何商品');
                return;
            }
            if ($total > 0) {
                $totalUpstream = $total;
            }
            if ($page === 1 || $totalPages <= 0) {
                $totalPages = ($total > 0 && count($list) > 0)
                    ? (int) ceil($total / count($list))
                    : 0;
            }
            if ($list === []) {
                if ($totalPages > 0 && $page <= $totalPages) {
                    throw new RuntimeException('上游第 ' . $page . ' 页返回空列表，扫描不完整，未下架任何商品');
                }
                $completed = true;
                break;
            }

            $seenLines = [];

            foreach ($list as $raw) {
                if (self::isCancelled($taskId)) {
                    self::cleanupTaskFile($taskId);
                    return;
                }
                if (!is_array($raw)) {
                    $failed++;
                    $lastError = '第 ' . $page . ' 页返回了无法识别的产品数据';
                    continue;
                }
                try {
                    $draft = ProductImportService::normalizeDraft($channel->normalizeProduct($raw));
                } catch (Throwable $e) {
                    $failed++;
                    $lastError = '第 ' . $page . ' 页产品解析失败：' . $e->getMessage();
                    continue;
                }
                $code = trim((string) ($draft['channel_product_code'] ?? ''));
                if ($code === '') {
                    $failed++;
                    $lastError = '第 ' . $page . ' 页存在缺少产品编码的记录';
                    continue;
                }
                $contract = trim((string) ($draft['upstream_contract_id'] ?? ''));
                if ($contract === '' && isset($raw['contractId']) && is_scalar($raw['contractId'])) {
                    $contract = trim((string) $raw['contractId']);
                }
                $seenLines[] = $code . "\t" . $contract . "\n";
                $scanned++;

                $local = $byCode[$code] ?? null;
                $matchedByContract = false;
                if ($local === null && $contract !== '' && isset($byContract[$contract])) {
                    $local = $byContract[$contract];
                    $matchedByContract = true;
                }

                if ($local !== null) {
                    $updates = [];
                    $oldCode = (string) ($local['channel_product_code'] ?? '');
                    if ($matchedByContract && $oldCode !== '' && $oldCode !== $code) {
                        // 同一 contractId 下上游换发了新的 itemCode：保持本地记录不重复导入
                        $updates['channel_product_code'] = $code;
                        $local['channel_product_code'] = $code;
                        unset($byCode[$oldCode]);
                        $byCode[$code] = $local;
                        if ($contract !== '') {
                            $byContract[$contract] = $local;
                        }
                    }
                    if ($contract !== '' && trim((string) ($local['upstream_contract_id'] ?? '')) === '') {
                        $updates['upstream_contract_id'] = $contract;
                        $local['upstream_contract_id'] = $contract;
                        $byCode[$code] = $local;
                        $byContract[$contract] = $local;
                    }
                    if ($updates !== []) {
                        $updates['updated_at'] = date('Y-m-d H:i:s');
                        Db::name('products')->where('id', (int) $local['id'])->update($updates);
                    }

                    if ($autoPublish && $autoRestore
                        && (int) $local['status'] === 2 && (int) $local['auto_down'] === 1) {
                        $restoreUpdate = ['status' => 1, 'auto_down' => 0, 'updated_at' => date('Y-m-d H:i:s')];
                        $td = trim((string) ($local['take_down_time'] ?? ''));
                        if ($td !== '' && ($ts = strtotime($td)) !== false && $ts <= time()) {
                            $restoreUpdate['take_down_time'] = null;
                        }
                        $affected = Db::name('products')
                            ->where('id', (int) $local['id'])
                            ->where('status', 2)
                            ->where('auto_down', 1)
                            ->update($restoreUpdate);
                        if ($affected > 0) {
                            $restored++;
                            $local['status'] = 1;
                            $local['auto_down'] = 0;
                            $byCode[$code] = $local;
                            if ($contract !== '') {
                                $byContract[$contract] = $local;
                            }
                            try {
                                CallbackService::enqueueProduct((int) $local['id']);
                            } catch (Throwable) {
                            }
                            self::appendResult($result, 'restored', [
                                'id' => (int) $local['id'],
                                'title' => (string) ($local['title'] ?? ''),
                                'code' => $code,
                            ]);
                        }
                    }
                    continue;
                }

                // 本地不存在：仅完整模式且渠道自动上架开启时导入并上架
                if (!$autoPublish) {
                    $skipped++;
                    continue;
                }
                if (!empty($draft['is_sku'])) {
                    $skipped++;
                    $lastError = $code . '：多规格产品暂不支持，已跳过';
                    continue;
                }
                if (trim((string) ($draft['title'] ?? '')) === '') {
                    $skipped++;
                    $lastError = $code . '：上游产品标题为空，已跳过';
                    continue;
                }

                try {
                    $rawForImport = $channel->enrichProductForImport($raw);
                    $draft = ProductImportService::normalizeDraft($channel->normalizeProduct($rawForImport));
                    if (!empty($draft['is_sku'])) {
                        $skipped++;
                        $lastError = $code . '：多规格产品暂不支持，已跳过';
                        continue;
                    }
                    if (trim((string) ($draft['title'] ?? '')) === '') {
                        $skipped++;
                        $lastError = $code . '：上游产品标题为空，已跳过';
                        continue;
                    }
                    $newId = ProductImportService::insertImportedDraft($draft, $channelId, 1, false);
                    $imported++;
                    $newLocal = [
                        'id' => $newId,
                        'title' => (string) ($draft['title'] ?? ''),
                        'channel_product_code' => $code,
                        'upstream_contract_id' => (string) ($draft['upstream_contract_id'] ?? $contract),
                        'status' => 1,
                        'auto_down' => 0,
                        'take_down_time' => null,
                    ];
                    $byCode[$code] = $newLocal;
                    $newContract = trim((string) ($newLocal['upstream_contract_id'] ?? ''));
                    if ($newContract !== '') {
                        $byContract[$newContract] = $newLocal;
                    }
                    self::appendResult($result, 'imported', [
                        'id' => $newId,
                        'title' => (string) ($draft['title'] ?? ''),
                        'code' => $code,
                    ]);
                } catch (Throwable $e) {
                    $failed++;
                    $lastError = $code . '：导入失败：' . $e->getMessage();
                }
            }

            if ($seenLines !== []) {
                $written = @file_put_contents($codeFile, implode('', $seenLines), FILE_APPEND | LOCK_EX);
                if ($written === false) {
                    throw new RuntimeException('写入扫描记录失败，已中止同步，未下架任何商品');
                }
            }

            if ($totalPages > 0 && $page >= $totalPages) {
                $completed = true;
                $pageCursor = $page;
                break;
            }
            // 若某适配器每页返回数量少于第一页（如末页）按总页数判断；正常页推进
            $pageCursor = $page + 1;
            if ($pageCursor > self::MAX_PAGES) {
                throw new RuntimeException('上游分页超过上限，已中止同步，未下架任何商品');
            }
            self::saveProgress($taskId, [], $pageCursor, $totalPages, $totalUpstream, $scanned, $imported, $restored, $offlined, $skipped, $failed, $lastError);
        }

        if (self::isCancelled($taskId)) {
            self::cleanupTaskFile($taskId);
            return;
        }

        // 读取完整的上游在售编码集合
        $seenCodes = [];
        $seenContracts = [];
        if (is_file($codeFile)) {
            $fh = @fopen($codeFile, 'r');
            if ($fh !== false) {
                while (($line = fgets($fh)) !== false) {
                    $line = trim($line);
                    if ($line === '') {
                        continue;
                    }
                    $parts = explode("\t", $line, 2);
                    $sc = trim((string) $parts[0]);
                    if ($sc !== '') {
                        $seenCodes[$sc] = true;
                    }
                    $sct = trim((string) ($parts[1] ?? ''));
                    if ($sct !== '') {
                        $seenContracts[$sct] = true;
                    }
                }
                fclose($fh);
            }
        }

        $canDown = $failed === 0
            && $totalUpstream > 0
            && $scanned >= $totalUpstream
            && $seenCodes !== [];
        $offlinedBefore = $offlined;

        if ($canDown) {
            $lastId = 0;
            $batchSize = 500;
            $collected = [];
            while (true) {
                $products = Db::name('products')
                    ->where('channel_id', $channelId)
                    ->where('source_type', 2)
                    ->where('status', 1)
                    ->where('id', '>', $lastId)
                    ->field('id,title,channel_product_code,upstream_contract_id')
                    ->order('id', 'asc')
                    ->limit($batchSize)
                    ->select()
                    ->toArray();
                if ($products === []) {
                    break;
                }
                $lastId = (int) end($products)['id'];
                foreach ($products as $p) {
                    $pCode = trim((string) ($p['channel_product_code'] ?? ''));
                    $pContract = trim((string) ($p['upstream_contract_id'] ?? ''));
                    // 两个编码都为空的异常记录不做自动下架，避免误伤
                    if ($pCode === '' && $pContract === '') {
                        continue;
                    }
                    if ($pCode !== '' && isset($seenCodes[$pCode])) {
                        continue;
                    }
                    if ($pContract !== '' && isset($seenContracts[$pContract])) {
                        continue;
                    }
                    $collected[] = $p;
                }
                if (count($products) < $batchSize) {
                    break;
                }
            }

            $now = date('Y-m-d H:i:s');
            foreach ($collected as $p) {
                $affected = Db::name('products')
                    ->where('id', (int) $p['id'])
                    ->where('status', 1)
                    ->update(['status' => 2, 'auto_down' => 1, 'updated_at' => $now]);
                if (!$affected) {
                    continue;
                }
                $offlined++;
                try {
                    CallbackService::enqueueProduct((int) $p['id']);
                } catch (Throwable) {
                }
                self::appendResult($result, 'offlined', [
                    'id' => (int) $p['id'],
                    'title' => (string) ($p['title'] ?? ''),
                    'code' => (string) ($p['channel_product_code'] ?? ''),
                ]);
            }
        }

        $now = date('Y-m-d H:i:s');
        $summary = sprintf(
            '扫描 %d 个（上游在售 %d），导入上架 %d，恢复上架 %d，下架 %d，跳过 %d',
            $scanned,
            $totalUpstream,
            $imported,
            $restored,
            $offlined,
            $skipped
        );
        if ($failed > 0) {
            $summary .= '，失败 ' . $failed . ' 个';
        }
        if (!$canDown) {
            $summary .= '；扫描异常或不完整，本次未执行下架';
        } elseif ($offlined === $offlinedBefore) {
            $summary .= '；无需下架';
        }

        $saved = Db::name('product_sync_tasks')
            ->where('id', $taskId)
            ->where('status', '<>', self::TASK_CANCEL)
            ->update([
                'status'         => self::TASK_DONE,
                'page_cursor'    => $pageCursor,
                'total_pages'    => $totalPages,
                'total_upstream' => $totalUpstream,
                'scanned'        => $scanned,
                'imported'       => $imported,
                'restored'       => $restored,
                'offlined'       => $offlined,
                'skipped'        => $skipped,
                'failed'         => $failed,
                'result'         => $result === [] ? null : json_encode($result, JSON_UNESCAPED_UNICODE),
                'last_error'     => $lastError !== '' ? mb_substr($lastError, 0, 500) : null,
                'message'        => mb_substr($summary, 0, 500),
                'finished_at'    => $now,
                'updated_at'     => $now,
            ]);
        if ((int) $saved === 0) {
            // 任务在收尾前被取消：保留下架结果但不覆盖取消状态
            self::cleanupTaskFile($taskId);
            return;
        }

        // 任务完成审计（有实际动作或手动同步下架时记录）
        if ($imported > 0 || $restored > 0 || $offlined > 0 || $task['trigger_type'] === 'manual_offline') {
            $action = $task['trigger_type'] === 'manual_offline' ? 'product.sync_offline' : 'product.sync';
            $title = $task['trigger_type'] === 'manual_offline' ? '同步上游商品并下架' : '同步上游商品状态';
            $ctx = ['category' => 'product', 'target_type' => 'channel', 'target_id' => $channelId];
            if (!empty($task['admin_id'])) {
                $ctx['admin_id'] = (int) $task['admin_id'];
                $adminName = Db::name('admins')->where('id', (int) $task['admin_id'])->value('username');
                if ($adminName) {
                    $ctx['admin_name'] = (string) $adminName;
                }
            }
            AuditLog::write(null, $action, $title, [
                'task_id' => $taskId,
                'channel_id' => $channelId,
                'channel' => (string) ($channelRow['name'] ?? ''),
                'trigger' => (string) $task['trigger_type'],
                'scanned' => $scanned,
                'total_upstream' => $totalUpstream,
                'imported' => $imported,
                'restored' => $restored,
                'offlined' => $offlined,
                'failed' => $failed,
                'offlined_codes' => array_column($result['offlined'] ?? [], 'code'),
                'imported_codes' => array_column($result['imported'] ?? [], 'code'),
                'restored_codes' => array_column($result['restored'] ?? [], 'code'),
            ], $ctx);
        }

        self::cleanupTaskFile($taskId);
    }

    // ------------------------------------------------------------------
    // 内部工具
    // ------------------------------------------------------------------

    private static function saveProgress(
        int $taskId,
        array $extra,
        int $pageCursor,
        int $totalPages,
        int $totalUpstream,
        int $scanned,
        int $imported,
        int $restored,
        int $offlined,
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
            'restored'       => $restored,
            'offlined'       => $offlined,
            'skipped'        => $skipped,
            'failed'         => $failed,
            'last_error'     => $lastError !== '' ? mb_substr($lastError, 0, 500) : null,
            'updated_at'     => date('Y-m-d H:i:s'),
        ], $extra);
        Db::name('product_sync_tasks')->where('id', $taskId)->update($data);
    }

    private static function failTask(int $taskId, string $message): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('product_sync_tasks')
            ->where('id', $taskId)
            ->whereNotIn('status', [self::TASK_DONE, self::TASK_CANCEL])
            ->update([
                'status'      => self::TASK_FAILED,
                'message'     => mb_substr($message, 0, 500),
                'last_error'  => mb_substr($message, 0, 500),
                'finished_at' => $now,
                'updated_at'  => $now,
            ]);
        self::cleanupTaskFile($taskId);
    }

    private static function isCancelled(int $taskId): bool
    {
        $status = Db::name('product_sync_tasks')->where('id', $taskId)->value('status');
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

    private static function decodeResult(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
    }

    private static function appendResult(array &$result, string $key, array $item): void
    {
        if (!isset($result[$key]) || !is_array($result[$key])) {
            $result[$key] = [];
        }
        if (count($result[$key]) < self::RESULT_LIST_LIMIT) {
            $result[$key][] = $item;
        }
    }

    private static function taskDir(): string
    {
        return rtrim(root_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'runtime'
            . DIRECTORY_SEPARATOR . 'product_sync';
    }

    private static function codeFilePath(int $taskId): string
    {
        return self::taskDir() . DIRECTORY_SEPARATOR . 'task_' . $taskId . '.codes';
    }

    private static function cleanupTaskFile(int $taskId): void
    {
        $file = self::codeFilePath($taskId);
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
