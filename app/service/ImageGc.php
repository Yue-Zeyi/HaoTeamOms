<?php
declare(strict_types=1);

namespace app\service;

use app\service\storage\Manager as StorageManager;
use think\facade\Db;
use think\facade\Log;

/**
 * 孤儿图片清理（防止存储无限增长）
 *
 * 核心难点：**不能只看「这个字段换了」，还要确认没有别的记录还在用同一个文件**。
 * 场景举例：
 *   - 两个产品共用一张封面图 → 删产品 A 不能删图
 *   - 用户把 A 产品的封面图复制到 B 产品 → 同理
 *   - 订单快照里存了产品图 → 订单还在就不能删
 *
 * 所以删除前一律走 `referenced()` 做全库引用检查。
 *
 * 覆盖的图片字段：
 *   产品：cover_img
 *   订单：photos{key}.file
 *   用户：shop_config{site_logo, site_service_qr}
 *   设置：site_logo / site_service_qr / poster_config{shop_bg, product_bg}
 *   海报模板：bg_image
 *
 * 安全策略：
 *   1. 只删除「已无任何业务引用」的文件；云端文件仅删除属于当前存储域名/桶的对象
 *   2. 系统内置资源（brand/logo.png、poster/*-default.png）永不删除
 *   3. 所有删除写 audit_logs，可追溯
 */
class ImageGc
{
    /** 系统内置资源，任何情况下都不删 */
    private const PROTECTED = [
        '/storage/brand/logo.png',
        '/storage/poster/shop-default.png',
        '/storage/poster/product-default.png',
        // 三照示例图（随仓库提供，C 端下单页的拍摄样板）
        '/storage/brand/demo/idcard-front.jpg',
        '/storage/brand/demo/idcard-back.jpg',
        '/storage/brand/demo/idcard-hand.jpg',
    ];

    /**
     * 删除单个文件（若已无引用）
     *
     * @param string|null $url 存储里存的地址（/storage/xxx 或 https://cdn/xxx）
     * @param string      $reason 删除原因（写审计日志）
     * @return bool 是否真的删除了
     */
    public static function deleteIfOrphan(?string $url, string $reason = ''): bool
    {
        $url = trim((string) $url);
        if ($url === '' || in_array($url, self::PROTECTED, true)) {
            return false;
        }

        if (self::referenced($url)) {
            return false;
        }

        // 本地 /storage 文件
        if (str_starts_with($url, '/storage/')) {
            $abs = self::safeLocalStoragePath($url);
            if ($abs === null || !is_file($abs)) {
                return false;
            }
            $size = (int) filesize($abs);
            if (!@unlink($abs)) {
                Log::warning("[image-gc] 删除失败 {$url}（{$reason}）");
                return false;
            }
            self::pruneEmptyDir(dirname($abs));
            AuditLog::system('system.image_gc', '清理孤儿图片', [
                'url'    => $url,
                'size'   => $size,
                'reason' => $reason,
            ], ['category' => 'system', 'level' => 1]);
            return true;
        }

        // 云端文件：只允许删除当前驱动域名/桶内的对象
        if (preg_match('#^https?://#i', $url) && StorageManager::canDeleteUrl($url)) {
            if (!StorageManager::deleteByUrl($url)) {
                Log::warning("[image-gc] 云端删除失败 {$url}（{$reason}）");
                return false;
            }
            AuditLog::system('system.image_gc', '清理孤儿图片', [
                'url'    => $url,
                'size'   => 0,
                'reason' => $reason,
            ], ['category' => 'system', 'level' => 1]);
            return true;
        }

        return false;
    }

    /**
     * 把 /storage/xxx 解析成真实路径，并强制限制在 public/storage 之内。
     *
     * 任何 ../、反斜杠、空字节或符号链接逃逸都返回 null，防止
     * /storage/../../.env 被当成图片删除。
     */
    private static function safeLocalStoragePath(string $url): ?string
    {
        if (str_contains($url, '..') || str_contains($url, '\\') || str_contains($url, "\0")) {
            return null;
        }
        $storageRoot = realpath(public_path() . 'storage');
        $abs = realpath(public_path() . ltrim($url, '/'));
        if ($storageRoot === false || $abs === false) {
            return null;
        }
        $storageRoot = rtrim($storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($abs, $storageRoot) ? $abs : null;
    }

    /**
     * 批量删除（逐个检查引用）
     *
     * @param array<int, string|null> $urls
     * @return int 实际删除数量
     */
    public static function deleteMany(array $urls, string $reason = ''): int
    {
        $n = 0;
        foreach (array_unique(array_filter($urls)) as $u) {
            if (self::deleteIfOrphan((string) $u, $reason)) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * 检查文件是否仍被任何记录引用
     *
     * 用 LIKE 做包含匹配而不是等值——因为同一个 URL 可能出现在 JSON 数组/对象里，
     * 直接查字段等值会漏掉。LIKE 有索引失效的代价，但这是**删除前**的最后一道防线，
     * 宁可慢一点也不能误删。
     */
    public static function referenced(string $url): bool
    {
        // 1) 产品封面 / 自定义照片示例图
        if (Db::name('products')
            ->where('cover_img', $url)
            ->whereOr('photo4_demo', $url)
            ->count() > 0) {
            return true;
        }

        // 1.1) 产品富文本里的图片（详情图文 / 激活说明 / 发货说明）
        if (Db::name('products')
            ->whereLike('detail_content', '%' . self::likeEscape($url) . '%')
            ->whereOr('activation_desc', 'like', '%' . self::likeEscape($url) . '%')
            ->whereOr('delivery_desc', 'like', '%' . self::likeEscape($url) . '%')
            ->whereOr('popup_content', 'like', '%' . self::likeEscape($url) . '%')
            ->count() > 0) {
            return true;
        }

        // 2) 订单照片快照（photos 是 JSON）
        if (Db::name('orders')
            ->where('photos', 'like', '%' . self::likeEscape($url) . '%')
            ->count() > 0) {
            return true;
        }

        // 2.1) 订单产品快照里的封面图（历史订单详情仍会展示）
        if (Db::name('orders')
            ->where('product_snapshot', 'like', '%' . self::likeEscape($url) . '%')
            ->count() > 0) {
            return true;
        }

        // 3) 用户店铺装修（shop_config 是 JSON，含 site_logo / site_service_qr）
        if (Db::name('admins')
            ->where('shop_config', 'like', '%' . self::likeEscape($url) . '%')
            ->count() > 0) {
            return true;
        }

        // 4) 海报模板底图
        if (Db::name('poster_templates')
            ->where('bg_image', $url)
            ->count() > 0) {
            return true;
        }

        // 5) 系统设置里的图片项（site_logo / site_service_qr / poster_config / photo_demo）
        //    photo_demo 是三照示例图配置，漏了它会把示例图当孤儿删掉
        if (Db::name('settings')
            ->whereIn('s_key', ['site_logo', 'site_service_qr', 'poster_config', 'photo_demo'])
            ->where('s_value', 'like', '%' . self::likeEscape($url) . '%')
            ->count() > 0) {
            return true;
        }

        return false;
    }

    /**
     * 产品保存时对比新旧图片，清理不再被引用的
     *
     * @param array|null $old 旧记录（新增时传 null）
     * @param array      $new 新记录
     * @return int 清理数量
     */
    public static function gcProductImages(?array $old, array $new): int
    {
        if ($old === null) {
            // 新增：无需清理
            return 0;
        }

        $stale = [];

        // 封面 / 自定义照片示例图
        foreach (['cover_img', 'photo4_demo'] as $field) {
            $oldVal = (string) ($old[$field] ?? '');
            $newVal = (string) ($new[$field] ?? '');
            if ($oldVal !== '' && $oldVal !== $newVal) {
                $stale[] = $oldVal;
            }
        }

        // 富文本里的图片：旧文里有、新文里没有的才算废弃。
        // 注意 detail_content 是 HTML 字符串，必须用 extractUrlsFromText 解析内部 URL，
        // 直接 extractUrls 只会判断整个 HTML 是否以 http 开头，永远提不到图片。
        foreach (['detail_content', 'activation_desc', 'delivery_desc'] as $field) {
            $oldUrls = self::extractUrlsFromText((string) ($old[$field] ?? ''));
            $newUrls = array_flip(self::extractUrlsFromText((string) ($new[$field] ?? '')));
            foreach ($oldUrls as $url) {
                if (!isset($newUrls[$url])) {
                    $stale[] = $url;
                }
            }
        }

        return self::deleteMany($stale, '产品图片变更');
    }

    /**
     * 删除产品时清理其图片
     *
     * ⚠️ 调用时机：**必须先删数据库记录，再调这个方法**。
     *   因为 referenced() 会查 products 表——记录还在时会命中自己，导致图片永远删不掉。
     */
    public static function gcDeletedProduct(array $product): int
    {
        $urls = [];
        foreach (['cover_img', 'photo4_demo'] as $field) {
            $v = (string) ($product[$field] ?? '');
            if ($v !== '') $urls[] = $v;
        }
        foreach (['detail_content', 'activation_desc', 'delivery_desc'] as $field) {
            $urls = array_merge($urls, self::extractUrls((string) ($product[$field] ?? '')));
        }
        return self::deleteMany(array_values(array_unique($urls)), '删除产品 #' . ($product['id'] ?? ''));
    }

    /**
     * 彻底删除订单时清理其材料照片
     *
     * ⚠️ 调用时机：必须先删除 orders 记录，否则 referenced() 会命中自己。
     *
     * @param array $order 删除前的订单行（需含 photos / order_no）
     */
    public static function gcDeletedOrder(array $order): int
    {
        $photos = $order['photos'] ?? [];
        if (is_string($photos)) {
            $photos = json_decode($photos, true) ?: [];
        }
        if (!is_array($photos)) {
            return 0;
        }
        $reason = '彻底删除订单 ' . (string) ($order['order_no'] ?? ('#' . ($order['id'] ?? '')));
        $urls = [];
        foreach ($photos as $photo) {
            if (is_array($photo) && !empty($photo['file'])) {
                $urls[] = (string) $photo['file'];
            }
        }

        $deleted = 0;
        foreach (array_values(array_unique($urls)) as $url) {
            $url = trim($url);
            if ($url === '' || in_array($url, self::PROTECTED, true) || self::referenced($url)) {
                continue;
            }
            if (str_starts_with($url, '/storage/')) {
                if (self::deleteIfOrphan($url, $reason)) {
                    $deleted++;
                }
                continue;
            }
            if (preg_match('#^https?://#i', $url)) {
                if (StorageManager::deleteByUrl($url)) {
                    $deleted++;
                    AuditLog::system('system.image_gc', '清理订单云端图片', [
                        'url' => $url,
                        'reason' => $reason,
                    ], ['category' => 'system', 'level' => 1]);
                }
            }
        }
        return $deleted;
    }

    /**
     * 设置/装修保存时对比新旧值
     *
     * @param array $oldPairs ['字段名' => 旧值]
     * @param array $newPairs ['字段名' => 新值]
     */
    public static function gcSettingImages(array $oldPairs, array $newPairs, string $reason = '系统设置图片变更'): int
    {
        $stale = [];
        foreach ($newPairs as $k => $newVal) {
            $oldVal = (string) ($oldPairs[$k] ?? '');
            $newVal = (string) $newVal;
            if ($oldVal !== '' && $oldVal !== $newVal) {
                $stale[] = $oldVal;
            }
        }
        return self::deleteMany($stale, $reason);
    }

    /** 递归提取任意结构里的 /storage/ 或 http URL（用于 JSON 配置对比） */
    public static function extractUrls(mixed $data): array
    {
        $out = [];
        $walk = function ($node) use (&$walk, &$out) {
            if (is_string($node)) {
                if (str_starts_with($node, '/storage/') || preg_match('#^https?://#i', $node)) {
                    $out[] = $node;
                }
                return;
            }
            if (is_array($node)) {
                foreach ($node as $v) $walk($v);
            }
        };
        $walk($data);
        return array_values(array_unique($out));
    }

    /** 从富文本/JSON 字符串中提取 URL（用于孤儿扫描的一次性引用集合） */
    private static function extractUrlsFromText(string $text): array
    {
        if ($text === '' || (!str_contains($text, '/storage/') && !str_contains($text, 'http'))) {
            return [];
        }
        preg_match_all('#(?:https?://[^\s"\'<>]+|/storage/[^\s"\'<>]+)#i', $text, $m);
        $out = [];
        foreach ($m[0] ?? [] as $url) {
            $out[] = rtrim($url, '.,;)]}>\'"');
        }
        return array_values(array_unique(array_filter($out)));
    }

    /**
     * 一次性收集全库图片引用，供孤儿扫描使用。
     *
     * 旧实现每个文件跑 6-7 条 LIKE 查询，1 万个文件就是 6 万条 SQL；
     * 这里按表分批读取，把 URL 收进内存集合，扫描时只做 O(1) 判断。
     *
     * @return array<string,true>
     */
    private static function collectReferencedUrls(): array
    {
        $set = [];
        $add = static function ($value) use (&$set): void {
            foreach (self::extractUrls($value) as $url) {
                $set[$url] = true;
            }
            if (is_string($value)) {
                foreach (self::extractUrlsFromText($value) as $url) {
                    $set[$url] = true;
                }
            }
        };

        $productFields = 'cover_img,photo4_demo,detail_content,activation_desc,delivery_desc,popup_content';
        foreach (Db::name('products')->field($productFields)->select()->toArray() as $row) {
            foreach ($row as $value) $add($value);
        }

        $lastId = 0;
        while (true) {
            $rows = Db::name('orders')->where('id', '>', $lastId)
                ->field('id,photos,product_snapshot')
                ->order('id', 'asc')->limit(500)->select()->toArray();
            if ($rows === []) break;
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                $add($row['photos'] ?? null);
                $add($row['product_snapshot'] ?? null);
            }
        }

        foreach (Db::name('admins')->whereNotNull('shop_config')->field('shop_config')->select()->toArray() as $row) {
            $add($row['shop_config']);
        }
        foreach (Db::name('poster_templates')->field('bg_image')->select()->toArray() as $row) {
            $add($row['bg_image']);
        }
        foreach (Db::name('settings')->whereIn('s_key', ['site_logo', 'site_service_qr', 'poster_config', 'photo_demo'])
            ->field('s_value')->select()->toArray() as $row) {
            $add($row['s_value']);
        }

        return $set;
    }

    /**
     * 扫描本地存储中的孤儿文件（历史遗留兜底）
     *
     * 只扫描 public/storage 下的业务目录（products / photos / photos_tmp / poster），
     * 逐个用 referenced() 判断是否还有人引用。
     *
     * @param bool $execute true=真删，false=只返回列表
     * @param int  $limit   单次最多处理文件数
     * @return array{scanned:int, orphans:array, deleted:int, freed_bytes:int}
     */
    /**
     * @param bool $execute      true=真删
     * @param int  $limit        单次上限
     * @param int  $retainDays   保护期：只清「修改时间」早于 N 天的文件
     *                           避免刚上传但还没写库的文件被误删
     */
    public static function scanOrphans(bool $execute = false, int $limit = 2000, int $retainDays = 7): array
    {
        $scenes = ['products', 'photos', 'photos_tmp', 'poster'];
        $scanned = 0;
        $deleted = 0;
        $freed = 0;
        $orphans = [];
        $referenced = self::collectReferencedUrls();

        foreach ($scenes as $scene) {
            $dir = public_path() . 'storage/' . $scene;
            if (!is_dir($dir)) continue;

            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                /** @var \SplFileInfo $file */
                if (!$file->isFile()) continue;
                if ($scanned >= $limit) break 2;
                $scanned++;

                $abs = $file->getPathname();
                /**
                 * 拼成数据库里存的格式 /storage/{scene}/...
                 *
                 * 注意不能写 '/storage/' . str_replace(public_path(),'', $abs)，
                 * 因为 $abs 里已经含 storage/ 段，会变成 /storage/storage/...
                 */
                $rel = ltrim(str_replace(public_path(), '', $abs), '/');   // storage/products/x.png
                $url = '/' . $rel;

                if (in_array($url, self::PROTECTED, true)) continue;

                // 保护期：刚上传的文件可能还没来得及写库，不能当孤儿删
                if ($retainDays > 0 && $file->getMTime() > time() - $retainDays * 86400) {
                    continue;
                }

                if (isset($referenced[$url])) continue;

                $size = (int) $file->getSize();
                $orphans[] = ['url' => $url, 'size' => $size, 'mtime' => date('Y-m-d H:i', $file->getMTime())];

                if ($execute) {
                    if (@unlink($abs)) {
                        $deleted++;
                        $freed += $size;
                        self::pruneEmptyDir(dirname($abs));
                    }
                }
            }
        }

        if ($execute && $deleted > 0) {
            AuditLog::system('system.image_gc_scan', '扫描清理孤儿图片', [
                'scanned' => $scanned, 'deleted' => $deleted, 'freed' => $freed,
            ], ['category' => 'system', 'level' => 1]);
        }

        // 按体积倒序，运营更容易发现大文件
        usort($orphans, fn($a, $b) => $b['size'] <=> $a['size']);

        return [
            'scanned'     => $scanned,
            'orphans'     => $orphans,
            'deleted'     => $deleted,
            'freed_bytes' => $freed,
        ];
    }

    /* ---------------- 内部工具 ---------------- */

    /** JSON 字段可能是字符串也可能是数组 */
    private static function toArray(mixed $v): array
    {
        if (is_array($v)) return array_values(array_filter($v, 'is_string'));
        if (is_string($v) && $v !== '') {
            $d = json_decode($v, true);
            return is_array($d) ? array_values(array_filter($d, 'is_string')) : [];
        }
        return [];
    }

    /** LIKE 里的 % _ \ 需要转义 */
    private static function likeEscape(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }

    /** 删除空目录（只往上删一层，且必须是 storage 子目录） */
    private static function pruneEmptyDir(string $dir): void
    {
        $storageRoot = realpath(public_path() . 'storage');
        $real = realpath($dir);
        if ($storageRoot === false || $real === false) return;
        // 不允许删到 storage 根本身
        if (!str_starts_with($real, $storageRoot) || $real === $storageRoot) return;
        // 只删空目录
        if (@rmdir($real)) {
            // 顺带看上一级（如 products/20261123 → products）
            $parent = dirname($real);
            if ($parent !== $storageRoot && str_starts_with($parent, $storageRoot)) {
                @rmdir($parent);
            }
        }
    }
}
