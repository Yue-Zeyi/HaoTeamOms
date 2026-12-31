<?php
declare(strict_types=1);

namespace app\service;

use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\storage\Manager as StorageManager;
use app\service\storage\PhotoAsset;
use RuntimeException;
use think\facade\Db;
use think\facade\Log;
use think\file\UploadedFile;

/**
 * 订单材料照片：修改、客户链接、临时照片转正
 *
 * 设计原则（与业务确认过）：
 *   1. 本地保存永远优先成功，上游同步是「尽力而为」，失败不回滚本地
 *   2. 无渠道 / 渠道不支持补传 → 只改本地并明确告知，不再 422 拦住
 *   3. 临时照片可能在本地或云端，两种都要能读回来
 *   4. 客户链接只能操作照片，不能查看订单其他字段或旧证件照
 */
final class OrderPhotoService
{
    public const LABELS = [
        'idcard_front' => '身份证人像面',
        'idcard_back'  => '身份证国徽面',
        'idcard_hand'  => '手持身份证',
        'photo4'       => '补充材料',
    ];

    /** 客户链接默认有效期（天） */
    public const LINK_DAYS = 7;

    /** 单张照片上限，与 H5 下单一致 */
    public const MAX_BYTES = 8 * 1024 * 1024;

    private const ALLOW_EXT = ['jpg', 'jpeg', 'png', 'webp'];

    /** @var array<string, array{label:string,hint:string,demo:string,uploaded:bool,required:bool}>|null */
    private static ?array $demoCache = null;

    /**
     * 照片要求（按订单快照优先，老订单回退产品表，产品已删则按已有照片推导）
     *
     * 返回给管理端/C 端的统一种类：
     *   [{key,label,required,hint,demo,uploaded}]
     */
    public static function requirements(array $order): array
    {
        $photos = self::decodePhotos($order['photos'] ?? null);
        $snap = self::decodeArray($order['product_snapshot'] ?? null);

        $product = Db::name('products')
            ->where('id', (int) ($order['product_id'] ?? 0))
            ->field('need_idcard_photos,need_photo4,photo4_title,photo4_prompt,photo4_demo')
            ->find() ?: [];

        $hasSnap3 = array_key_exists('need_idcard_photos', $snap);
        $hasSnap4 = array_key_exists('need_photo4', $snap);
        $need3 = $hasSnap3
            ? (int) $snap['need_idcard_photos']
            : (int) ($product['need_idcard_photos'] ?? 0);
        $need4 = $hasSnap4
            ? (int) $snap['need_photo4']
            : (int) ($product['need_photo4'] ?? 0);

        // 产品已删、快照也没有要求的极老订单：把已有照片当成要求，保证能替换
        if (!$hasSnap3 && !$hasSnap4 && $product === [] && $photos !== []) {
            $need3 = count(array_intersect(array_keys($photos), ['idcard_front', 'idcard_back', 'idcard_hand'])) > 0 ? 1 : 0;
            $need4 = isset($photos['photo4']) ? 1 : 0;
        }

        $required = [];
        if ($need3 === 1) {
            $required = ['idcard_front', 'idcard_back', 'idcard_hand'];
        }
        if ($need4 === 1) {
            $required[] = 'photo4';
        }

        $title = trim((string) ($snap['photo4_title'] ?? $product['photo4_title'] ?? ''));
        $prompt = trim((string) ($snap['photo4_prompt'] ?? $product['photo4_prompt'] ?? ''));
        $customDemo = (string) ($snap['photo4_demo'] ?? $product['photo4_demo'] ?? '');
        $demos = self::demos();
        $customDemo = $customDemo !== '' ? StorageManager::resolveUrl($customDemo) : $demos['custom'];

        $meta = [
            'idcard_front' => [
                'label' => self::LABELS['idcard_front'],
                'hint'  => '请拍摄身份证人像面，四角完整、文字清晰',
                'demo'  => $demos['front'],
            ],
            'idcard_back' => [
                'label' => self::LABELS['idcard_back'],
                'hint'  => '请拍摄身份证国徽面，四角完整、文字清晰',
                'demo'  => $demos['back'],
            ],
            'idcard_hand' => [
                'label' => self::LABELS['idcard_hand'],
                'hint'  => '请上传本人手持身份证的正面半身照',
                'demo'  => $demos['hand'],
            ],
            'photo4' => [
                'label' => $title !== '' ? $title : '补充材料',
                'hint'  => $prompt !== '' ? $prompt : '按示例拍摄，确保内容完整清晰',
                'demo'  => $customDemo,
            ],
        ];

        $keys = $required;
        foreach (array_keys($photos) as $key) {
            if (isset($meta[$key]) && !in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        $out = [];
        foreach ($keys as $key) {
            $file = trim((string) ($photos[$key]['file'] ?? ''));
            $out[] = [
                'key'      => $key,
                'label'    => $meta[$key]['label'],
                'required' => in_array($key, $required, true),
                'hint'     => $meta[$key]['hint'],
                'demo'     => $meta[$key]['demo'],
                'uploaded' => $file !== '' && $file !== '[cleaned]',
            ];
        }
        return $out;
    }

    /** 必需的 key 列表 */
    public static function requiredKeys(array $order): array
    {
        return array_values(array_map(
            static fn (array $x): string => (string) $x['key'],
            array_filter(self::requirements($order), static fn (array $x): bool => (bool) $x['required'])
        ));
    }

    /** 订单是否有可编辑/可展示的照片材料 */
    public static function canEdit(array $order): bool
    {
        return self::requirements($order) !== [];
    }

    /**
     * 下单时临时照片转正（保持原有行为：允许四类照片，必传项按产品要求校验）
     */
    public static function materializeForCreate(array $product, array $tokens): array
    {
        $required = self::requiredKeysForProduct($product);
        self::assertRequiredKeys(
            array_keys(array_filter($tokens, static fn ($v): bool => trim((string) $v) !== '')),
            $required
        );
        $photos = self::materializeTokens($tokens, array_keys(self::LABELS));
        self::assertRequired($photos, $required);
        return $photos;
    }

    /** 产品要求的材料 key（与下单校验一致） */
    public static function requiredKeysForProduct(array $product): array
    {
        $required = [];
        if ((int) ($product['need_idcard_photos'] ?? 0) === 1) {
            $required = ['idcard_front', 'idcard_back', 'idcard_hand'];
        }
        if ((int) ($product['need_photo4'] ?? 0) === 1) {
            $required[] = 'photo4';
        }
        return $required;
    }

    /**
     * 重提时按「目标产品」保存材料照片
     *
     * 与 save() 的区别：校验基准是本次选中的产品，而不是订单旧快照。
     * 无新 token 时只校验现有照片是否满足目标产品要求，不写库。
     *
     * @return array{photos:array,changed:string[]}
     */
    public static function saveForProduct(array $order, array $product, array $tokens, string $operator): array
    {
        $orderId = (int) ($order['id'] ?? 0);
        if ($orderId <= 0) {
            throw new RuntimeException('订单不存在');
        }

        $current = self::decodePhotos($order['photos'] ?? null);
        $required = self::requiredKeysForProduct($product);
        $afterKeys = array_merge(
            array_keys($current),
            array_keys(array_filter($tokens, static fn ($v): bool => trim((string) $v) !== ''))
        );
        self::assertRequiredKeys($afterKeys, $required);

        if ($tokens === []) {
            self::assertRequired($current, $required);
            return ['photos' => $current, 'changed' => []];
        }

        $fresh = self::materializeTokens($tokens, array_keys(self::LABELS));
        if ($fresh === []) {
            throw new RuntimeException('没有有效的照片');
        }
        $newPhotos = array_merge($current, $fresh);
        self::assertRequired($newPhotos, $required);

        $changed = array_keys($fresh);
        $stale = [];
        foreach ($changed as $key) {
            $old = trim((string) ($current[$key]['file'] ?? ''));
            if ($old !== '' && $old !== '[cleaned]') {
                $stale[] = $old;
            }
        }

        Db::name('orders')->where('id', $orderId)->update([
            'photos'     => json_encode($newPhotos, JSON_UNESCAPED_UNICODE),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        if ($stale !== []) {
            try {
                ImageGc::deleteMany($stale, "重提修改照片 #{$orderId}");
            } catch (\Throwable $e) {
                Log::error("[order-photo] 重提清理旧照片失败 #{$orderId}: " . $e->getMessage());
            }
        }

        self::event($orderId, 'photo_update', '重提修改照片：' . implode('、', array_map(
            static fn (string $k): string => self::LABELS[$k] ?? $k,
            $changed
        )), ['keys' => $changed], $operator);

        return ['photos' => $newPhotos, 'changed' => $changed];
    }

    /**
     * 临时 token 转正：photos_tmp/{token}.{ext} → photos/{token}.{ext}
     *
     * 本地优先（快），找不到再按当前存储驱动逐个扩展名读（兼容云端临时文件）。
     */
    public static function materializeTokens(array $tokens, ?array $allowedKeys = null): array
    {
        $tmpDir = public_path() . 'storage/photos_tmp';
        $result = [];

        foreach ($tokens as $key => $token) {
            $key = trim((string) $key);
            $token = strtolower(trim((string) $token));
            if ($token === '') {
                continue;
            }
            if (!isset(self::LABELS[$key])) {
                throw new RuntimeException('不支持的照片类型');
            }
            if ($allowedKeys !== null && !in_array($key, $allowedKeys, true)) {
                throw new RuntimeException('该订单不需要' . self::LABELS[$key]);
            }

            if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
                throw new RuntimeException('照片参数无效，请重新上传');
            }

            $tmpFile = '';
            $ext = '';
            $matches = glob($tmpDir . '/' . $token . '.*') ?: [];
            if ($matches !== []) {
                $tmpFile = (string) $matches[0];
                $ext = strtolower(pathinfo($tmpFile, PATHINFO_EXTENSION));
                $binary = (string) file_get_contents($tmpFile);
            } else {
                $binary = '';
                foreach (['jpg', 'jpeg', 'png', 'webp', 'gif'] as $tryExt) {
                    try {
                        $binary = StorageManager::get("photos_tmp/{$token}.{$tryExt}") ?? '';
                    } catch (\Throwable) {
                        $binary = '';
                    }
                    if ($binary !== '') {
                        $ext = $tryExt;
                        break;
                    }
                }
            }

            if ($binary === '') {
                throw new RuntimeException('照片已过期或不存在，请重新上传');
            }
            if (!self::isImageBinary($binary)) {
                throw new RuntimeException('文件不是有效图片');
            }

            $mime = match ($ext) {
                'png'  => 'image/png',
                'webp' => 'image/webp',
                'gif'  => 'image/gif',
                default => 'image/jpeg',
            };

            // 正式照片落到当前配置的驱动（本地或云端）
            $url = StorageManager::put("photos/{$token}.{$ext}", $binary, $mime);
            if ($tmpFile !== '') {
                @unlink($tmpFile);
            }

            $result[$key] = [
                'file'  => $url,
                'token' => $token,
                'size'  => strlen($binary),
            ];
        }
        return $result;
    }

    public static function assertRequired(array $photos, array $required): void
    {
        foreach ($required as $key) {
            $file = trim((string) ($photos[$key]['file'] ?? ''));
            if ($file === '' || $file === '[cleaned]') {
                throw new RuntimeException('请上传' . (self::LABELS[$key] ?? $key));
            }
        }
    }

    /** 仅按 key 列表校验必传项（用于转正前预检，避免缺项时白移动文件） */
    private static function assertRequiredKeys(array $keys, array $required): void
    {
        foreach ($required as $key) {
            if (!in_array($key, $keys, true)) {
                throw new RuntimeException('请上传' . (self::LABELS[$key] ?? $key));
            }
        }
    }

    /**
     * 开放 API：直接用已解析好的照片资源（临时 token / 公网 URL）覆盖保存
     *
     * @param array $order 订单行
     * @param array $fresh key => {file,token,size}
     * @return array{local_saved:bool,upstream_synced:?bool,upstream_msg:string,changed:string[]}
     */
    public static function saveResources(array $order, array $fresh, string $operator): array
    {
        $orderId = (int) ($order['id'] ?? 0);
        if ($orderId <= 0) {
            throw new RuntimeException('订单不存在');
        }
        if ($fresh === []) {
            throw new RuntimeException('请提供需要修改的材料照片');
        }
        $current = self::decodePhotos($order['photos'] ?? null);
        $required = self::requiredKeys($order);
        $newPhotos = array_merge($current, $fresh);
        self::assertRequired($newPhotos, $required);

        $changed = array_keys($fresh);
        $stale = [];
        foreach ($changed as $key) {
            $old = trim((string) ($current[$key]['file'] ?? ''));
            if ($old !== '' && $old !== '[cleaned]') {
                $stale[] = $old;
            }
        }

        Db::name('orders')->where('id', $orderId)->update([
            'photos'     => json_encode($newPhotos, JSON_UNESCAPED_UNICODE),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        if ($stale !== []) {
            try {
                ImageGc::deleteMany($stale, "修改订单照片 #{$orderId}");
            } catch (\Throwable $e) {
                Log::error("[order-photo] 清理旧照片失败 #{$orderId}: " . $e->getMessage());
            }
        }

        self::event($orderId, 'photo_update', '修改照片：' . implode('、', array_map(
            static fn (string $k): string => self::LABELS[$k] ?? $k,
            $changed
        )), ['keys' => $changed], $operator);

        $upstream = self::syncUpstream($order, $newPhotos, $operator);

        return [
            'local_saved'     => true,
            'upstream_synced' => $upstream['synced'],
            'upstream_msg'    => $upstream['msg'],
            'changed'         => $changed,
        ];
    }

    /**
     * 保存照片（管理端 / 客户链接共用）
     *
     * @param array  $order    订单行
     * @param array  $tokens   key => 临时 token
     * @param string $operator 操作人（后台用户名 / 客户）
     * @param bool   $syncOnly 不换图，只用当前照片重试同步上游
     * @return array{local_saved:bool,upstream_synced:?bool,upstream_msg:string,changed:string[]}
     */
    public static function save(array $order, array $tokens, string $operator, bool $syncOnly = false): array
    {
        $orderId = (int) ($order['id'] ?? 0);
        if ($orderId <= 0) {
            throw new RuntimeException('订单不存在');
        }

        $current = self::decodePhotos($order['photos'] ?? null);
        $newPhotos = $current;
        $changed = [];

        if ($syncOnly) {
            if ($newPhotos === []) {
                throw new RuntimeException('订单还没有照片，无法同步上游');
            }
        } else {
            if ($tokens === []) {
                throw new RuntimeException('请先选择要修改的照片');
            }

            // 先按「现有照片 + 本次 token」校验必传项，避免缺项时白转正文件
            $required = self::requiredKeys($order);
            $afterKeys = array_merge(
                array_keys($current),
                array_keys(array_filter($tokens, static fn ($v): bool => trim((string) $v) !== ''))
            );
            self::assertRequiredKeys($afterKeys, $required);

            $fresh = self::materializeTokens($tokens, array_keys(self::LABELS));
            if ($fresh === []) {
                throw new RuntimeException('没有有效的照片');
            }
            $changed = array_keys($fresh);
            $newPhotos = array_merge($current, $fresh);

            // 合并后再校验一次，防止 token 转正失败后被静默跳过
            self::assertRequired($newPhotos, $required);
            $stale = [];
            foreach ($changed as $key) {
                $old = trim((string) ($current[$key]['file'] ?? ''));
                if ($old !== '' && $old !== '[cleaned]') {
                    $stale[] = $old;
                }
            }

            Db::name('orders')->where('id', $orderId)->update([
                'photos'     => json_encode($newPhotos, JSON_UNESCAPED_UNICODE),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            // 必须 DB 更新之后再清理，否则 ImageGc 会命中订单自己
            if ($stale !== []) {
                try {
                    ImageGc::deleteMany($stale, "修改订单照片 #{$orderId}");
                } catch (\Throwable $e) {
                    Log::error("[order-photo] 清理旧照片失败 #{$orderId}: " . $e->getMessage());
                }
            }

            self::event($orderId, 'photo_update', '修改照片：' . implode('、', array_map(
                static fn (string $k): string => self::LABELS[$k] ?? $k,
                $changed
            )), ['keys' => $changed], $operator);
        }

        $upstream = self::syncUpstream($order, $newPhotos, $operator);

        return [
            'local_saved'     => !$syncOnly,
            'upstream_synced' => $upstream['synced'],
            'upstream_msg'    => $upstream['msg'],
            'changed'         => $changed,
        ];
    }

    /** 把当前照片按渠道要求同步上游；任何失败都只返回结果，不抛业务异常 */
    private static function syncUpstream(array $order, array $photos, string $operator): array
    {
        $orderId = (int) ($order['id'] ?? 0);
        $channelId = (int) ($order['channel_id'] ?? 0);
        if ($channelId <= 0) {
            return ['synced' => null, 'msg' => '纯本地订单，无需同步上游'];
        }
        if (!ChannelManager::capable($channelId, ChannelInterface::CAP_PHOTOS_RESEND)) {
            return ['synced' => null, 'msg' => '该渠道不支持补传，照片仅保存在本系统'];
        }

        $target = trim((string) ($order['channel_order_no'] ?? ''));
        if ($target === '') {
            $target = (string) (Db::name('order_pushes')
                ->where('order_id', $orderId)
                ->order('id', 'desc')
                ->value('api_order_id') ?? '');
        }
        if ($target === '') {
            return ['synced' => null, 'msg' => '订单尚未推送上游，无需补传'];
        }

        try {
            $channel = ChannelManager::makeById($channelId);
            $mode = $channel->photoMode();
            $payload = [];
            foreach ($photos as $key => $p) {
                $asset = PhotoAsset::fromStored((string) ($p['file'] ?? ''));
                if ($asset === null) {
                    continue;
                }
                $payload[$key] = match ($mode) {
                    'base64'    => $asset->base64(),
                    'multipart' => $asset,
                    // 本地照片必须走签名 URL（与 OrderService::preparePhotos 一致），
                    // 否则 Nginx 禁止直读 /storage/photos 会导致上游拉图 403
                    default     => \app\service\ImageStore::url(
                        \app\service\MediaGate::url((string) ($p['file'] ?? ''), \app\service\MediaGate::TTL_UPSTREAM)
                    ) ?: $asset->url(),
                };
            }
            if ($payload === []) {
                return ['synced' => false, 'msg' => '没有可同步的照片'];
            }

            $channel->resendPhotos($target, $payload);
            self::event($orderId, 'photo_resend', '照片同步上游成功', [
                'target' => $target,
                'keys'   => array_keys($payload),
            ], $operator);
            return ['synced' => true, 'msg' => '已同步上游'];
        } catch (\Throwable $e) {
            Log::error("[order-photo] 同步上游失败 #{$orderId}: " . $e->getMessage());
            self::event($orderId, 'photo_resend', '照片同步上游失败：' . $e->getMessage(), null, $operator);
            return ['synced' => false, 'msg' => '上游同步失败：' . $e->getMessage()];
        }
    }

    /** 事件写入失败不能反向把已经成功的本地保存变成 500 */
    private static function event(int $orderId, string $type, string $title, ?array $content, string $operator): void
    {
        try {
            OrderService::addEvent($orderId, $type, $title, $content, $operator);
        } catch (\Throwable $e) {
            Log::error("[order-photo] 写订单事件失败 #{$orderId}: " . $e->getMessage());
        }
    }

    /**
     * 生成/获取客户照片上传链接
     *
     * @return array{url:string,token:string,expires_at:string,regenerated:bool}
     */
    public static function issueLink(array $order, bool $regenerate = false, string $fallbackBase = ''): array
    {
        $orderId = (int) ($order['id'] ?? 0);
        if ($orderId <= 0) {
            throw new RuntimeException('订单不存在');
        }

        $token = trim((string) ($order['photo_link_token'] ?? ''));
        $expiresAt = trim((string) ($order['photo_link_expires_at'] ?? ''));
        $active = $token !== ''
            && preg_match('/^[0-9a-f]{32}$/', $token)
            && $expiresAt !== ''
            && strtotime($expiresAt) > time();

        $regenerated = false;
        if (!$active || $regenerate) {
            // token 全局唯一：随机碰撞概率极低，仍做一次查重
            do {
                $token = bin2hex(random_bytes(16));
                $exists = Db::name('orders')->where('photo_link_token', $token)->value('id');
            } while ($exists);

            $expiresAt = date('Y-m-d H:i:s', time() + self::LINK_DAYS * 86400);
            Db::name('orders')->where('id', $orderId)->update([
                'photo_link_token'      => $token,
                'photo_link_expires_at' => $expiresAt,
                'photo_link_last_at'    => null,
                'updated_at'            => date('Y-m-d H:i:s'),
            ]);
            $regenerated = true;
        }

        $base = trim((string) SettingService::get('site_url', ''));
        if ($base === '') {
            $base = $fallbackBase;
        }
        $url = rtrim($base, '/') . '/site/photo/' . $token;

        return [
            'url'         => $url,
            'token'       => $token,
            'expires_at'  => $expiresAt,
            'regenerated' => $regenerated,
        ];
    }

    /** 按 token 找订单（不含过期判断，调用方决定怎么提示） */
    public static function findByToken(string $token): ?array
    {
        $token = strtolower(trim($token));
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return null;
        }
        return Db::name('orders')->where('photo_link_token', $token)->find() ?: null;
    }

    public static function isLinkExpired(array $order): bool
    {
        $expiresAt = trim((string) ($order['photo_link_expires_at'] ?? ''));
        return $expiresAt === '' || strtotime($expiresAt) <= time();
    }

    /** 客户提交成功后累加统计 */
    public static function touchLink(int $orderId): void
    {
        Db::name('orders')->where('id', $orderId)->update([
            'photo_link_last_at' => date('Y-m-d H:i:s'),
            'photo_link_count'   => Db::raw('photo_link_count + 1'),
        ]);
    }

    /**
     * 上传文件校验 + 落临时目录（管理端和 C 端共用）
     *
     * @return array{token:string,preview:string,path:string,size:int}
     */
    public static function storeUploadedFile(UploadedFile $file): array
    {
        if (!$file->isValid()) {
            throw new RuntimeException('请选择照片文件');
        }
        $ext = strtolower($file->getOriginalExtension());
        if (!in_array($ext, self::ALLOW_EXT, true)) {
            throw new RuntimeException('仅支持 JPG/PNG/WebP 图片');
        }
        if ((int) $file->getSize() > self::MAX_BYTES) {
            throw new RuntimeException('照片不能超过 8MB');
        }

        $binary = (string) file_get_contents($file->getPathname());
        if (!self::isImageBinary($binary)) {
            throw new RuntimeException('文件不是有效图片');
        }

        $saved = ImageStore::saveFromBinary(
            $binary,
            'image/' . ($ext === 'jpeg' ? 'jpg' : $ext),
            'photos_tmp'
        );

        return [
            'token'   => pathinfo(basename($saved['path']), PATHINFO_FILENAME),
            'preview' => \app\service\MediaGate::url($saved['path']),
            'path'    => $saved['path'],
            'size'    => $saved['size'],
        ];
    }

    public static function isImageBinary(string $binary): bool
    {
        $head = substr($binary, 0, 12);
        return str_starts_with($head, "\xFF\xD8\xFF")
            || str_starts_with($head, "\x89PNG")
            || (substr($head, 0, 4) === 'RIFF' && substr($binary, 8, 4) === 'WEBP');
    }

    public static function decodePhotos(mixed $photos): array
    {
        if (is_array($photos)) {
            return $photos;
        }
        if (is_object($photos)) {
            return (array) $photos;
        }
        if (is_string($photos) && $photos !== '') {
            $decoded = json_decode($photos, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    private static function decodeArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            return (array) $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /** @return array{front:string,back:string,hand:string,custom:string} */
    private static function demos(): array
    {
        if (self::$demoCache === null) {
            self::$demoCache = PhotoDemo::forClient();
        }
        return self::$demoCache;
    }
}
