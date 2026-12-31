<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;
use think\facade\Env;
use think\Request;

/**
 * 渠道日志受控调试模式
 *
 * 日常 channel_logs 始终写脱敏版本；管理员显式开启调试模式后，
 * 指定渠道/全部渠道在有效期内额外保存一份加密的原始请求/响应到 channel_log_debug，
 * 仅具备 channel.log_sensitive 权限的账号可查看，每次查看写审计日志；原始数据 24 小时自动过期。
 *
 * base64 照片永不落原文，只保留大小与哈希摘要，避免撑爆数据库和扩大泄漏面。
 */
final class ChannelLogDebug
{
    public const SETTING_KEY = 'channel_log_debug_session';
    public const RETENTION_HOURS = 24;
    public const MAX_TEXT_BYTES = 524288; // 单段调试原文上限 512KB

    /** 当前有效的调试会话（过期自动视为未开启） */
    public static function activeSession(): ?array
    {
        $raw = SettingService::get(self::SETTING_KEY, null);
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw) || empty($raw['enabled'])) {
            return null;
        }
        $expiresTs = (int) ($raw['expires_ts'] ?? 0);
        if ($expiresTs <= time()) {
            return null;
        }
        return [
            'channel_id'   => max(0, (int) ($raw['channel_id'] ?? 0)),
            'expires_ts'   => $expiresTs,
            'expires_at'   => (string) ($raw['expires_at'] ?? date('Y-m-d H:i:s', $expiresTs)),
            'reason'       => (string) ($raw['reason'] ?? ''),
            'operator_id'  => (int) ($raw['operator_id'] ?? 0),
            'operator_name'=> (string) ($raw['operator_name'] ?? ''),
            'started_at'   => (string) ($raw['started_at'] ?? ''),
        ];
    }

    public static function isActiveForChannel(?int $channelId): bool
    {
        $session = self::activeSession();
        if ($session === null) {
            return false;
        }
        if ($session['channel_id'] === 0) {
            return true;
        }
        return $channelId !== null && (int) $channelId === $session['channel_id'];
    }

    /** 开启调试模式 */
    public static function start(int $channelId, int $minutes, string $reason, Request $request): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) < 2) {
            throw new \RuntimeException('请填写调试原因（至少 2 个字）');
        }
        if (mb_strlen($reason) > 200) {
            $reason = mb_substr($reason, 0, 200);
        }
        $channelId = max(0, $channelId);
        if ($channelId > 0 && !Db::name('channels')->where('id', $channelId)->count()) {
            throw new \RuntimeException('指定的渠道账户不存在');
        }
        $minutes = (int) $minutes;
        if (!in_array($minutes, [10, 30, 60, 120], true)) {
            throw new \RuntimeException('调试时长仅支持 10 / 30 / 60 / 120 分钟');
        }
        $now = time();
        $session = [
            'enabled'       => true,
            'channel_id'    => $channelId,
            'minutes'       => $minutes,
            'expires_ts'    => $now + $minutes * 60,
            'expires_at'    => date('Y-m-d H:i:s', $now + $minutes * 60),
            'reason'        => $reason,
            'operator_id'   => (int) $request->adminId,
            'operator_name' => (string) $request->adminName,
            'started_at'    => date('Y-m-d H:i:s', $now),
        ];
        SettingService::set(self::SETTING_KEY, $session);
        self::cleanupExpired();
        AuditLog::write($request, 'log.channel_debug_start', '开启渠道日志调试模式', [
            'channel_id' => $channelId,
            'minutes'    => $minutes,
            'reason'     => $reason,
            'expires_at' => $session['expires_at'],
        ], ['category' => 'channel', 'target_type' => 'channel', 'target_id' => $channelId ?: null, 'level' => 2]);
        return self::status($request);
    }

    public static function stop(?Request $request = null, string $reason = '手动关闭'): array
    {
        $old = self::activeSession();
        SettingService::set(self::SETTING_KEY, [
            'enabled'       => false,
            'expires_ts'    => 0,
            'expires_at'    => '',
        ]);
        if ($request !== null) {
            AuditLog::write($request, 'log.channel_debug_stop', '关闭渠道日志调试模式', [
                'channel_id' => $old['channel_id'] ?? 0,
                'reason'     => $reason,
            ], ['category' => 'channel', 'target_type' => 'channel', 'level' => 2]);
        }
        return self::status($request);
    }

    /** 调试模式状态（含当前账号是否有权查看敏感原文） */
    public static function status(?Request $request = null): array
    {
        $session = self::activeSession();
        $channelName = '';
        if ($session !== null && $session['channel_id'] > 0) {
            $channelName = (string) (Db::name('channels')->where('id', $session['channel_id'])->value('name') ?? '');
        }
        $canView = false;
        if ($request !== null) {
            $canView = !empty($request->isSuper) || Rbac::can((int) $request->adminId, 'channel.log_sensitive');
        }
        return [
            'active'             => $session !== null,
            'channel_id'         => $session['channel_id'] ?? 0,
            'channel_name'       => $channelName,
            'expires_at'         => $session['expires_at'] ?? '',
            'remaining_seconds'  => $session ? max(0, $session['expires_ts'] - time()) : 0,
            'reason'             => $session['reason'] ?? '',
            'operator_name'      => $session['operator_name'] ?? '',
            'started_at'         => $session['started_at'] ?? '',
            'can_view_sensitive' => $canView,
        ];
    }

    /**
     * 保存一份调试原文（仅在调试模式有效且匹配渠道时写入；失败静默不影响业务）
     */
    public static function capture(
        int $logId,
        ?int $channelId,
        string $apiPath,
        mixed $requestRaw,
        mixed $responseRaw
    ): void {
        try {
            if ($logId <= 0 || !self::isActiveForChannel($channelId)) {
                return;
            }
            $req = self::toDebugText($requestRaw);
            $resp = self::toDebugText($responseRaw);
            $reqEnc = self::encrypt($req);
            $respEnc = self::encrypt($resp);
            $expiresAt = date('Y-m-d H:i:s', time() + self::RETENTION_HOURS * 3600);
            Db::name('channel_log_debug')->insert([
                'log_id'       => $logId,
                'channel_id'   => $channelId,
                'api_path'     => mb_substr($apiPath, 0, 100),
                'request_enc'  => $reqEnc,
                'response_enc' => $respEnc,
                'expires_at'   => $expiresAt,
                'created_at'   => date('Y-m-d H:i:s'),
            ]);
            // 低概率清理过期调试原文；start/status 里也会主动清理
            if (random_int(1, 100) === 1) {
                self::cleanupExpired();
            }
        } catch (\Throwable $e) {
            // 调试记录失败不能影响主业务
            try {
                \think\facade\Log::warning('[channel_log_debug] capture failed: ' . $e->getMessage());
            } catch (\Throwable) {
            }
        }
    }

    /** 读取并解密某条日志的调试原文（需调用方提前校验权限）；没有记录或已过期返回 null */
    public static function payload(int $logId): ?array
    {
        $row = Db::name('channel_log_debug')
            ->where('log_id', $logId)
            ->where('expires_at', '>', date('Y-m-d H:i:s'))
            ->find();
        if (!$row) {
            return null;
        }
        $request = self::decrypt((string) ($row['request_enc'] ?? ''));
        $response = self::decrypt((string) ($row['response_enc'] ?? ''));
        return [
            'log_id'     => $logId,
            'request'    => self::decodeJsonMaybe($request),
            'response'   => self::decodeJsonMaybe($response),
            'expires_at' => (string) $row['expires_at'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    public static function cleanupExpired(): void
    {
        try {
            Db::name('channel_log_debug')
                ->where('expires_at', '<=', date('Y-m-d H:i:s'))
                ->limit(500)
                ->delete();
        } catch (\Throwable) {
        }
    }

    /* ---------------- 原始报文预处理 ---------------- */

    private static function toDebugText(mixed $value): string
    {
        $safe = self::sanitize($value);
        if (is_string($safe)) {
            $text = $safe;
        } else {
            $text = json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($text)) {
                $text = '[无法序列化]';
            }
        }
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            $text = substr($text, 0, self::MAX_TEXT_BYTES) . '...[truncated total=' . strlen($text) . ']';
        }
        return $text;
    }

    /**
     * 调试原文只去除超大 base64 图片内容（替换为大小 + 哈希摘要），不脱敏普通字段
     */
    private static function sanitize(mixed $value, string $key = '', int $depth = 0): mixed
    {
        if ($depth > 12) {
            return '[depth limit]';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::sanitize($v, (string) $k, $depth + 1);
            }
            return $out;
        }
        if (is_object($value)) {
            if ($value instanceof \app\service\storage\PhotoAsset) {
                return '[image multipart]';
            }
            if (method_exists($value, '__toString')) {
                $value = (string) $value;
            } else {
                return '[object]';
            }
        }
        if (!is_string($value)) {
            return $value;
        }

        $keyLower = strtolower($key);
        $isImageKey = (bool) preg_match('/head_?image|back_?image|front_?image|yzt_?image|custom_?image|face|id_back|zhenren|hand|photo\d?|photos|image|img|pic|upload_base/i', $keyLower);
        // data:image base64：无论字段名都替换为摘要（避免图片原文落库）
        if (str_starts_with(strtolower(ltrim($value)), 'data:image')) {
            return self::imageSummary($value);
        }
        // 图片字段的超长疑似 base64（无 data: 前缀）
        if ($isImageKey && strlen($value) > 1000 && preg_match('/^[A-Za-z0-9+\/=\r\n]+$/', $value)) {
            return self::imageSummary('data:image/jpeg;base64,' . preg_replace('/\s+/', '', $value));
        }
        // 普通字符串里内嵌的 data:image base64
        if (str_contains($value, 'data:image/')) {
            return preg_replace_callback(
                '/data:image\/[a-z0-9.+-]+;base64,[A-Za-z0-9+\/=]+/i',
                static fn(array $m): string => self::imageSummary($m[0]),
                $value
            ) ?? $value;
        }
        return $value;
    }

    private static function imageSummary(string $dataUri): string
    {
        $mime = 'image/jpeg';
        if (preg_match('/^data:(image\/[a-z0-9.+-]+);base64,/i', $dataUri, $m)) {
            $mime = strtolower($m[1]);
        }
        $b64 = preg_replace('/^data:image\/[^;]+;base64,/i', '', $dataUri) ?? '';
        $b64 = preg_replace('/\s+/', '', $b64) ?? '';
        $binary = base64_decode($b64, true);
        $size = is_string($binary) ? strlen($binary) : (int) floor(strlen($b64) * 3 / 4);
        $hash = is_string($binary) ? substr(hash('sha256', $binary), 0, 16) : substr(hash('sha256', $b64), 0, 16);
        $kb = round($size / 1024, 1);
        return "[image {$mime} {$kb}KB sha256:{$hash}]";
    }

    /* ---------------- 加密存储 ---------------- */

    private static function key(): string
    {
        $base = (string) Env::get('jwt.key', '');
        if ($base === '') {
            throw new \RuntimeException('JWT.KEY 未配置，无法保存调试原文');
        }
        return hash_hmac('sha256', 'channel-log-debug-v1', $base, true);
    }

    private static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('调试原文加密失败');
        }
        return 'v1:' . base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($cipher);
    }

    private static function decrypt(string $encoded): string
    {
        $parts = explode(':', $encoded);
        if (count($parts) !== 4 || $parts[0] !== 'v1') {
            return '';
        }
        $iv = base64_decode($parts[1], true);
        $tag = base64_decode($parts[2], true);
        $cipher = base64_decode($parts[3], true);
        if (!is_string($iv) || !is_string($tag) || !is_string($cipher)) {
            return '';
        }
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return is_string($plain) ? $plain : '';
    }

    private static function decodeJsonMaybe(string $text): mixed
    {
        if ($text === '') {
            return '';
        }
        $trim = ltrim($text);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return $text;
    }
}
