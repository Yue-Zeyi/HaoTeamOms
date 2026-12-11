<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Env;

/**
 * 授权校验（客户侧）
 *
 * 授权中心签发 RSA-SHA256 签名的 license 文本，本地用公钥验签；
 * 域名按「精确主机名」比对（保留 www 与子域名层级），到期即拦截。
 *
 * 文件：
 *   runtime/license/license.txt  授权中心返回的签名文本
 *   runtime/license/state.json   最近一次心跳结果（吊销/域名不符等）
 *
 * 拦截范围（由调用方执行）：
 *   - 管理端登录与所有管理端接口
 *   - C 端新订单提交
 * 不拦截：C 端浏览/查询/支付、支付与渠道回调、定时任务心跳。
 */
final class License
{
    public const CENTER_DEFAULT = 'https://omslicense.haokajituan.com';

    /** @var array|null 单请求内缓存 */
    private static ?array $memo = null;

    public static function licenseNo(): string
    {
        return strtoupper(trim((string) Env::get('license.code', '')));
    }

    public static function configuredDomain(): string
    {
        return self::normalizeDomain((string) Env::get('license.domain', ''));
    }

    public static function center(): string
    {
        $url = trim((string) Env::get('license.center', ''));
        return rtrim($url !== '' ? $url : self::CENTER_DEFAULT, '/');
    }

    public static function dataDir(): string
    {
        $dir = root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'license';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    public static function licenseFile(): string
    {
        return self::dataDir() . DIRECTORY_SEPARATOR . 'license.txt';
    }

    public static function stateFile(): string
    {
        return self::dataDir() . DIRECTORY_SEPARATOR . 'state.json';
    }

    /** 当前请求的精确主机名；CLI 用配置域名 */
    public static function currentDomain(): string
    {
        if (PHP_SAPI !== 'cli') {
            try {
                $host = (string) request()->host();
                if ($host !== '') {
                    return self::normalizeDomain($host);
                }
            } catch (\Throwable) {
                // 容器未就绪时退回配置
            }
        }
        return self::configuredDomain();
    }

    public static function normalizeDomain(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (str_contains($raw, '://')) {
            $host = (string) (parse_url($raw, PHP_URL_HOST) ?: '');
        } else {
            $host = (string) preg_split('/[\/?#]/', $raw)[0];
        }
        $host = strtolower(rtrim(trim($host), '.'));
        if (preg_match('/^([^:]+):\d+$/', $host, $m)) {
            $host = strtolower($m[1]);
        }
        if ($host !== '' && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $host = $ascii;
            }
        }
        return $host;
    }

    public static function publicKey(): string
    {
        return (string) (config('license.public_key') ?? '');
    }

    /** 验签；失败返回 null */
    public static function verifyText(string $text): ?array
    {
        $outer = json_decode($text, true);
        if (!is_array($outer) || !isset($outer['data'], $outer['signature'])) {
            return null;
        }
        $json = base64_decode((string) $outer['data'], true);
        $signature = base64_decode((string) $outer['signature'], true);
        if ($json === false || $signature === false) {
            return null;
        }
        $key = openssl_pkey_get_public(self::publicKey());
        if ($key === false) {
            return null;
        }
        if (openssl_verify($json, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }
        $payload = json_decode($json, true);
        return is_array($payload) ? $payload : null;
    }

    public static function readPayload(): ?array
    {
        $file = self::licenseFile();
        if (!is_file($file)) {
            return null;
        }
        $text = (string) file_get_contents($file);
        return $text !== '' ? self::verifyText($text) : null;
    }

    /** @return array{blocked:bool,reason:string,message:string,payload:?array,expires_at:string,days_left:int,domain:string,license_no:string} */
    public static function status(): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $no = self::licenseNo();
        $payload = self::readPayload();
        $domain = self::currentDomain();
        $state = self::readState();

        $result = [
            'blocked' => false,
            'reason' => '',
            'message' => '',
            'payload' => $payload,
            'expires_at' => '',
            'days_left' => 0,
            'domain' => $domain,
            'license_no' => $no,
        ];

        if ($no === '') {
            return self::$memo = self::blockedResult($result, 'unlicensed', '系统未授权，请填写授权编号完成激活');
        }
        if ($payload === null) {
            return self::$memo = self::blockedResult($result, 'invalid_license', '授权文件缺失或签名无效，请重新激活');
        }
        if ((string) ($payload['license_no'] ?? '') !== $no) {
            return self::$memo = self::blockedResult($result, 'license_mismatch', '授权编号与授权文件不一致');
        }

        $result['expires_at'] = (string) ($payload['expires_at'] ?? '');
        $result['days_left'] = self::daysLeft($result['expires_at']);

        if (!empty($state['blocked'])) {
            $reason = (string) ($state['reason'] ?? 'revoked');
            $message = (string) ($state['message'] ?? '授权状态异常，请联系授权方');
            return self::$memo = self::blockedResult($result, $reason, $message);
        }

        if ($domain === '') {
            return self::$memo = self::blockedResult($result, 'domain_missing', '无法识别当前访问域名');
        }
        $licensedDomain = (string) ($payload['domain'] ?? '');
        if ($licensedDomain === '' || !hash_equals($licensedDomain, $domain)) {
            return self::$memo = self::blockedResult(
                $result,
                'domain_mismatch',
                '当前域名（' . $domain . '）与授权域名（' . $licensedDomain . '）不一致'
            );
        }
        if (strtotime($result['expires_at']) <= self::now()) {
            return self::$memo = self::blockedResult($result, 'expired', '授权已于 ' . $result['expires_at'] . ' 到期，请续费后再登录');
        }

        $result['message'] = '授权正常';
        return self::$memo = $result;
    }

    private static function blockedResult(array $result, string $reason, string $message): array
    {
        $result['blocked'] = true;
        $result['reason'] = $reason;
        $result['message'] = $message;
        return $result;
    }

    public static function blocked(): bool
    {
        return self::status()['blocked'];
    }

    public static function message(): string
    {
        return self::status()['message'];
    }

    public static function daysLeft(string $expiresAt): int
    {
        if ($expiresAt === '') {
            return 0;
        }
        $diff = strtotime($expiresAt) - self::now();
        return max(0, (int) ceil($diff / 86400));
    }

    /**
     * 当前时间 + 授权中心返回的服务端偏移（防本机时间回拨）。
     * 只有偏差超过 1 小时才纠正，避免网络/时区噪声影响正常判断。
     */
    public static function now(): int
    {
        $state = self::readState();
        return time() + (int) ($state['server_offset'] ?? 0);
    }

    private static function serverOffset(array $payload): int
    {
        $issued = strtotime((string) ($payload['issued_at'] ?? ''));
        if ($issued === false || $issued <= 0) {
            return 0;
        }
        $offset = $issued - time();
        return abs($offset) > 3600 ? $offset : 0;
    }

    /**
     * 调授权中心激活（安装向导 / CLI 使用）。
     *
     * @return array{ok:bool,msg:string,license?:string,payload?:array}
     */
    public static function activate(string $licenseNo, string $domain, int $timeout = 8, ?string $center = null): array
    {
        return self::request('/api/activate', $licenseNo, $domain, $timeout, true, $center);
    }

    /**
     * 心跳：成功则覆盖本地授权文件与状态；业务拒绝（吊销/到期/域名不符）写状态拦截；
     * 网络异常不改变现有状态（继续按本地签名文件判断）。
     *
     * @return array{ok:bool,msg:string,offline?:bool,payload?:array}
     */
    public static function heartbeat(int $timeout = 5): array
    {
        return self::request('/api/heartbeat', self::licenseNo(), self::currentDomain(), $timeout, false);
    }

    /** 距上次心跳超过 $ttl 秒才刷新，失败静默；本地已拦截时每次都尝试（续费后即时恢复） */
    public static function refreshIfStale(int $ttl = 21600, int $timeout = 3): void
    {
        if (self::licenseNo() === '') {
            return;
        }
        $state = self::readState();
        $last = (int) ($state['checked_at'] ?? 0);
        $blocked = self::status()['blocked'];
        if (!$blocked && $last > 0 && time() - $last < $ttl) {
            return;
        }
        self::$memo = null;
        self::heartbeat($timeout);
    }

    /** @return array{ok:bool,msg:string,offline?:bool,license?:string,payload?:array} */
    private static function request(string $path, string $licenseNo, string $domain, int $timeout, bool $saveEnv, ?string $center = null): array
    {
        $licenseNo = strtoupper(trim($licenseNo));
        $domain = self::normalizeDomain($domain);
        if ($licenseNo === '' || $domain === '') {
            return ['ok' => false, 'msg' => '授权编号与域名不能为空'];
        }

        $body = ['license_no' => $licenseNo, 'domain' => $domain, 'version' => self::version()];
        $base = rtrim($center !== null ? $center : self::center(), '/');
        try {
            // 授权中心地址来自 .env / 安装向导，不受用户输入控制，不走渠道接口的内网地址限制
            $resp = \app\service\http\HttpFactory::client()->post($base . $path, [
                'timeout' => $timeout,
                'json'    => $body,
                'headers' => ['Accept' => 'application/json'],
            ]);
            $httpCode = $resp->getStatusCode();
            $raw = (string) $resp->getBody();
        } catch (\Throwable $e) {
            return ['ok' => false, 'offline' => true, 'msg' => '授权中心连接失败：' . $e->getMessage()];
        }

        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return ['ok' => false, 'offline' => true, 'msg' => '授权中心返回异常（HTTP ' . $httpCode . '）'];
        }
        $code = (int) ($json['code'] ?? -1);
        if ($code !== 0) {
            $msg = (string) ($json['msg'] ?? '授权校验失败');
            if (in_array($code, [40301, 40302, 40303, 40401], true)) {
                self::writeState([
                    'blocked' => true,
                    'reason' => self::reasonOf($code),
                    'message' => $msg,
                    'checked_at' => time(),
                ]);
                self::$memo = null;
            }
            return ['ok' => false, 'msg' => $msg, 'code' => $code];
        }

        $licenseText = (string) ($json['data']['license'] ?? '');
        $payload = self::verifyText($licenseText);
        if ($payload === null) {
            return ['ok' => false, 'offline' => true, 'msg' => '授权中心返回的授权文件验签失败'];
        }

        self::persist($licenseText, $licenseNo, $domain);
        if ($saveEnv) {
            self::writeEnv($licenseNo, $domain, $base);
        }
        self::writeState([
            'blocked' => false,
            'checked_at' => time(),
            'server_offset' => self::serverOffset($payload),
        ]);
        self::$memo = null;

        return ['ok' => true, 'msg' => '授权校验通过', 'license' => $licenseText, 'payload' => $payload];
    }

    private static function reasonOf(int $code): string
    {
        return match ($code) {
            40301 => 'domain_mismatch',
            40302 => 'expired',
            40303 => 'revoked',
            40401 => 'not_found',
            default => 'invalid',
        };
    }

    public static function persist(string $licenseText, string $licenseNo, string $domain): void
    {
        file_put_contents(self::licenseFile(), $licenseText, LOCK_EX);
        $envFile = root_path() . '.env';
        if (is_file($envFile)) {
            self::writeEnv($licenseNo, $domain);
        }
    }

    /**
     * 写入 / 更新 .env 的 LICENSE 配置（保留其它配置）。
     * 若已有 [LICENSE] 段则替换其 NO/DOMAIN/CENTER；否则追加到文件末尾。
     */
    public static function writeEnv(string $licenseNo, string $domain, ?string $center = null): bool
    {
        $envFile = root_path() . '.env';
        $current = is_file($envFile) ? (string) file_get_contents($envFile) : '';
        $center = $center !== null ? rtrim($center, '/') : self::center();

        // 整段移除旧 [LICENSE]（含其中的键），再在文件末尾追加新段，避免键落到别的段下面
        $lines = preg_split('/\R/', $current) ?: [];
        $kept = [];
        $inLicense = false;
        foreach ($lines as $line) {
            if (preg_match('/^\s*\[(.+)\]\s*$/', $line, $m)) {
                $inLicense = strtoupper(trim($m[1])) === 'LICENSE';
                if ($inLicense) {
                    continue; // 丢弃旧段头
                }
                $kept[] = $line;
                continue;
            }
            if ($inLicense) {
                continue; // 丢弃旧段内容
            }
            $kept[] = $line;
        }

        $kept[] = '';
        $kept[] = '[LICENSE]';
        $kept[] = 'CODE = ' . $licenseNo;
        $kept[] = 'DOMAIN = ' . $domain;
        $kept[] = 'CENTER = ' . $center;

        $text = rtrim(implode("\n", $kept)) . "\n";
        return (bool) @file_put_contents($envFile, $text, LOCK_EX);
    }

    /** @return array<string,mixed> */
    private static function readState(): array
    {
        $file = self::stateFile();
        if (!is_file($file)) {
            return [];
        }
        $json = json_decode((string) file_get_contents($file), true);
        return is_array($json) ? $json : [];
    }

    private static function writeState(array $state): void
    {
        @file_put_contents(self::stateFile(), json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    public static function version(): string
    {
        $file = root_path() . 'version.json';
        if (is_file($file)) {
            $json = json_decode((string) file_get_contents($file), true);
            if (is_array($json) && !empty($json['version'])) {
                return (string) $json['version'];
            }
        }
        return '0.0.0';
    }
}
