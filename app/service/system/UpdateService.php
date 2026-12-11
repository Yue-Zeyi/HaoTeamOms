<?php
declare(strict_types=1);

namespace app\service\system;

use app\service\http\HttpFactory;
use app\service\License;
use think\facade\Db;

/**
 * 在线更新（授权中心统一发版）
 *
 * 链路：
 *   授权中心 /api/update/check（带 license_no + domain）
 *   → 验签更新 manifest → 下载全量 zip（COS 签名地址）
 *   → sha256 → 备份代码+数据库 → 全量覆盖
 *   → 执行全部 database/update_*.sql → 清缓存 → 写版本
 *
 * 约束：
 *   - 1.3.2 起不再支持静态更新源，更新唯一入口是授权中心
 *   - 不使用 exec / mysqldump / composer
 *   - 不建迁移状态表：database/update_*.sql 必须幂等，每次升级全部执行
 *   - .env、runtime、install/install.lock、用户上传照片永不覆盖
 */
final class UpdateService
{
    /** 维护锁最长存活时间：超时视为进程异常退出，避免 C 端永久 503 */
    public const LOCK_TTL = 1800;
    /** 代码备份/全量覆盖时排除的顶层目录 */
    private const SKIP_TOP = [
        'runtime', 'node_modules', '.git', 'web', 'docs', 'version',
        'gui-test-screenshots', '.zcode',
    ];

    /** 全量覆盖时禁止写入的路径（相对项目根，或相对 public/install 源目录） */
    private const PROTECTED = [
        '.env',
        'install.lock',
        'install/install.lock',
        'storage/products',
        'storage/photos',
        'storage/photos_tmp',
        'public/storage/products',
        'public/storage/photos',
        'public/storage/photos_tmp',
    ];

    /** 授权中心地址（与心跳使用同一个 CENTER 配置） */
    public static function centerUrl(): string
    {
        return License::center();
    }

    /** 当前授权身份；未配置授权时直接拒绝更新 */
    private static function identity(): array
    {
        $no = License::licenseNo();
        $domain = License::currentDomain();
        if ($no === '' || $domain === '') {
            throw new \RuntimeException('系统尚未授权，无法检查更新');
        }
        return [$no, $domain];
    }

    public static function lockPath(): string
    {
        return root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'update.lock';
    }

    private static function workDir(): string
    {
        return self::ensureDir(root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'update');
    }

    private static function backupDir(): string
    {
        return self::ensureDir(root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'backup_update');
    }

    private static function packagePath(): string
    {
        return self::workDir() . DIRECTORY_SEPARATOR . 'package.zip';
    }

    private static function logFile(): string
    {
        return self::workDir() . DIRECTORY_SEPARATOR . 'update.log';
    }

    public static function recentLog(int $lines = 80): array
    {
        $file = self::logFile();
        return is_file($file)
            ? array_slice(file($file, FILE_IGNORE_NEW_LINES) ?: [], -$lines)
            : [];
    }

    private static function log(string $message): void
    {
        @file_put_contents(
            self::logFile(),
            sprintf('[%s] %s', date('m-d H:i:s'), $message) . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }

    // ==================== 检查更新 ====================

    /**
     * 向授权中心检查更新（只读）
     *
     * @return array<string,mixed>
     */
    public static function check(): array
    {
        $current = VersionService::version();
        [$licenseNo, $domain] = self::identity();
        $center = rtrim(self::centerUrl(), '/');
        $out = [
            'current'           => $current,
            'center_url'        => $center,
            'has_new'           => false,
            'latest'            => null,
            'history'           => [],
            'backup'            => self::backupInfo(),
            'message'           => '',
            '_download_url'     => '',
        ];

        try {
            $resp = HttpFactory::client()->post($center . '/api/update/check', [
                'timeout' => 12,
                'json' => [
                    'license_no' => $licenseNo,
                    'domain' => $domain,
                    'current_version' => $current,
                    'php_version' => PHP_VERSION,
                    'channel' => 'stable',
                ],
                'headers' => ['Accept' => 'application/json'],
            ]);
            $raw = (string) $resp->getBody();
        } catch (\Throwable $e) {
            throw new \RuntimeException('授权中心连接失败：' . $e->getMessage());
        }
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            throw new \RuntimeException('授权中心返回异常');
        }
        if ((int) ($json['code'] ?? -1) !== 0) {
            throw new \RuntimeException((string) ($json['msg'] ?? '检查更新失败'));
        }
        $data = (array) ($json['data'] ?? []);
        if (empty($data['has_update'])) {
            $out['message'] = (string) ($data['message'] ?? '已是最新版本');
            $out['history'] = self::changelogHistory();
            return $out;
        }

        $manifest = (array) ($data['manifest'] ?? []);
        $payload = self::verifyManifest($manifest);
        $version = (string) ($payload['version'] ?? '');
        if ($version === '' || empty($payload['file']) || empty($payload['sha256'])) {
            throw new \RuntimeException('更新 manifest 缺少必要字段');
        }
        if (!VersionService::newerThan($version, $current)) {
            $out['message'] = '已是最新版本';
            $out['history'] = self::changelogHistory();
            return $out;
        }
        $phpMin = (string) ($payload['php_min'] ?? '');
        $phpMax = (string) ($payload['php_max'] ?? '');
        $phpShort = implode('.', array_slice(explode('.', PHP_VERSION), 0, 2));
        if ($phpMin !== '' && version_compare($phpShort, $phpMin, '<')) {
            throw new \RuntimeException("新版本要求 PHP >= {$phpMin}，当前为 " . PHP_VERSION);
        }
        if ($phpMax !== '' && version_compare($phpShort, $phpMax, '>')) {
            throw new \RuntimeException("新版本仅支持 PHP <= {$phpMax}，当前为 " . PHP_VERSION);
        }
        $out['latest'] = [
            'version'     => $version,
            'build'       => (string) ($payload['build'] ?? ''),
            'channel'     => (string) ($payload['channel'] ?? 'stable'),
            'changelog'   => (string) ($payload['changelog'] ?? ''),
            'released_at' => (string) ($payload['published_at'] ?? ''),
            'file'        => (string) $payload['file'],
            'size'        => (int) ($payload['size'] ?? 0),
            'sha256'      => (string) $payload['sha256'],
            'min_version' => (string) ($payload['min_version'] ?? ''),
            'php_min'     => (string) ($payload['php_min'] ?? ''),
            'php_max'     => (string) ($payload['php_max'] ?? ''),
        ];
        $download = (array) ($data['download'] ?? []);
        $out['_download_url'] = (string) ($download['url'] ?? '');
        if ($out['_download_url'] === '') {
            throw new \RuntimeException('授权中心未返回下载地址');
        }
        $out['has_new'] = true;
        $out['history'] = self::mergeHistory([], self::changelogHistory());
        return $out;
    }

    /** 校验授权中心签名的更新 manifest，返回 payload */
    private static function verifyManifest(array $manifest): array
    {
        $payloadB64 = (string) ($manifest['payload'] ?? '');
        $signatureB64 = (string) ($manifest['signature'] ?? '');
        if ($payloadB64 === '' || $signatureB64 === '') {
            throw new \RuntimeException('更新 manifest 未签名');
        }
        $payload = base64_decode($payloadB64, true);
        $signature = base64_decode($signatureB64, true);
        if ($payload === false || $signature === false) {
            throw new \RuntimeException('更新 manifest 编码错误');
        }
        $publicKey = (string) (config('update.public_key') ?? '');
        if ($publicKey === '') {
            throw new \RuntimeException('缺少更新验签公钥');
        }
        $key = openssl_pkey_get_public($publicKey);
        if ($key === false || openssl_verify($payload, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new \RuntimeException('更新包签名校验失败，已中止');
        }
        $data = json_decode($payload, true);
        if (!is_array($data)) {
            throw new \RuntimeException('更新 manifest 内容无效');
        }
        $expectKey = (string) (config('update.key_id') ?? '');
        if ($expectKey !== '' && (string) ($data['key_id'] ?? '') !== $expectKey) {
            throw new \RuntimeException('更新签名密钥不匹配');
        }
        return $data;
    }

    /** 合并多个更新日志列表，按版本号去重并倒序 */
    private static function mergeHistory(array ...$lists): array
    {
        $seen = [];
        $out = [];
        foreach ($lists as $list) {
            foreach ($list as $row) {
                if (!is_array($row) || empty($row['version'])) {
                    continue;
                }
                $v = (string) $row['version'];
                if (isset($seen[$v])) {
                    continue;
                }
                $seen[$v] = true;
                $out[] = [
                    'version'     => $v,
                    'build'       => (string) ($row['build'] ?? ''),
                    'released_at' => (string) ($row['released_at'] ?? ''),
                    'changelog'   => (string) ($row['changelog'] ?? ''),
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => version_compare($b['version'], $a['version']));
        return array_slice($out, 0, 30);
    }

    // ==================== 升级 ====================

    /**
     * 一键升级
     *
     * @return array{version:string,previous:string,backup:?array,sql_warnings:array<int,string>}
     */
    public static function upgrade(): array
    {
        @set_time_limit(0);
        @ignore_user_abort(true);

        $pkg = self::packagePath();
        $work = self::workDir();
        $extract = $work . DIRECTORY_SEPARATOR . 'extract';
        $current = VersionService::version();
        $hasSql = false;
        $backupMade = false;

        self::writeLock('upgrade');
        try {
            $info = self::check();
            if (empty($info['latest'])) {
                throw new \RuntimeException((string) ($info['message'] ?: '更新源没有可用版本'));
            }
            if (empty($info['has_new'])) {
                throw new \RuntimeException('当前已是最新版本');
            }

            $latest = $info['latest'];
            $url = (string) ($info['_download_url'] ?? '');
            if ($url === '') {
                throw new \RuntimeException('授权中心未返回下载地址');
            }
            $expectSha = strtolower((string) ($latest['sha256'] ?? ''));

            if (is_file($pkg)) {
                @unlink($pkg);
            }
            self::log('下载更新包: ' . $url);
            self::httpDownload($url, $pkg);
            if ($expectSha !== '') {
                $real = strtolower((string) hash_file('sha256', $pkg));
                if (!hash_equals($expectSha, $real)) {
                    throw new \RuntimeException('更新包 sha256 校验失败，可能下载不完整');
                }
                self::log('sha256 校验通过');
            }

            self::rrmdir($extract);
            self::extractZip($pkg, $extract);
            $root = self::findRoot($extract);
            $meta = self::packageMeta($root);
            $target = (string) ($meta['version'] ?? '');
            if ($target === '') {
                throw new \RuntimeException('更新包缺少 version.json');
            }
            if (!VersionService::newerThan($target, $current) && $target !== $current) {
                throw new \RuntimeException("目标版本 {$target} 低于当前版本 {$current}");
            }

            $sqlFiles = glob($root . '/database/update_*.sql') ?: [];
            $hasSql = $sqlFiles !== [];

            self::log("开始升级: {$current} → {$target}（全量覆盖）");
            $backup = self::backup($hasSql);
            $backupMade = true;

            self::log('覆盖程序文件');
            self::copyPayload($root);

            $sqlWarnings = self::runUpdateSql($sqlFiles);
            if ($sqlWarnings !== []) {
                foreach ($sqlWarnings as $w) {
                    self::log('数据结构更新警告: ' . $w);
                }
            }

            self::clearCaches();
            self::fixPerms(root_path());
            VersionService::write(
                $target,
                (string) ($meta['build'] ?? ''),
                (string) ($meta['channel'] ?? 'stable'),
                'update'
            );
            self::mergeChangelog($root . '/changelog.json', $target, (string) ($meta['build'] ?? ''), (string) ($meta['changelog'] ?? ''));

            self::rrmdir($extract);
            @unlink($pkg);
            @unlink(self::lockPath());
            self::log("已升级到 {$target}");

            return [
                'version'      => $target,
                'previous'     => $current,
                'backup'       => $backup ?: self::backupInfo(),
                'sql_warnings' => $sqlWarnings,
            ];
        } catch (\Throwable $e) {
            self::log('升级失败: ' . $e->getMessage());
            if ($backupMade) {
                try {
                    self::restoreCodeBackup();
                    self::fixPerms(root_path());
                    self::clearCaches();
                    self::log('已自动恢复升级前代码');
                } catch (\Throwable $re) {
                    self::log('自动恢复代码失败: ' . $re->getMessage());
                }
            }
            self::rrmdir($extract);
            @unlink($pkg);
            @unlink(self::lockPath());
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /** 当前维护锁状态（过期锁视为不存在） */
    public static function lockInfo(): array
    {
        $file = self::lockPath();
        if (!is_file($file)) {
            return ['active' => false, 'action' => '', 'at' => '', 'age' => 0];
        }
        $raw = trim((string) @file_get_contents($file));
        $parts = explode('|', $raw, 2);
        $action = $parts[0] ?? '';
        $at = $parts[1] ?? '';
        $ts = $at !== '' ? strtotime($at) : (int) @filemtime($file);
        $age = $ts ? max(0, time() - $ts) : 0;
        $active = $age <= self::LOCK_TTL;
        if (!$active) {
            // 过期锁是异常退出的残留：直接清掉，避免维护态永远不结束
            @unlink($file);
        }
        return ['active' => $active, 'action' => $action, 'at' => $at, 'age' => $active ? $age : 0];
    }

    public static function isLocked(): bool
    {
        return (bool) (self::lockInfo()['active'] ?? false);
    }

    /** 后台手动解除维护模式（升级过程中请勿调用） */
    public static function clearLock(): void
    {
        $file = self::lockPath();
        if (is_file($file)) {
            @unlink($file);
            self::log('维护锁已被手动解除');
        }
    }

    private static function writeLock(string $action): void
    {
        $file = self::lockPath();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($file, $action . '|' . date('Y-m-d H:i:s'), LOCK_EX);
    }

    // ==================== 下载/解压 ====================

    private static function httpDownload(string $url, string $to): void
    {
        self::assertHttpUrl($url);
        $dir = dirname($to);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            throw new \RuntimeException('更新目录不可写，请检查 runtime 权限');
        }
        $resp = HttpFactory::client()->get($url, [
            'timeout'         => 300,
            'connect_timeout' => 5,
            'sink'            => $to,
        ]);
        $code = $resp->getStatusCode();
        if ($code >= 400 || !is_file($to)) {
            @unlink($to);
            throw new \RuntimeException("更新包下载失败: HTTP {$code}");
        }
    }

    private static function assertHttpUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
            throw new \RuntimeException('下载地址必须是 http/https URL');
        }
    }

    private static function extractZip(string $zip, string $to): void
    {
        $za = new \ZipArchive();
        if ($za->open($zip) !== true) {
            throw new \RuntimeException('更新包无法解压（zip 损坏？）');
        }
        for ($i = 0; $i < $za->numFiles; $i++) {
            $name = (string) $za->getNameIndex($i);
            $norm = str_replace('\\', '/', $name);
            if ($norm === '' || str_starts_with($norm, '/') || str_contains($norm, '../') || str_contains($norm, '..\\')) {
                $za->close();
                throw new \RuntimeException('更新包包含非法路径: ' . $name);
            }
        }
        if (!is_dir($to) && !@mkdir($to, 0755, true)) {
            $za->close();
            throw new \RuntimeException('解压目录不可写');
        }
        if (!$za->extractTo($to)) {
            $za->close();
            throw new \RuntimeException('更新包解压失败');
        }
        $za->close();
    }

    private static function findRoot(string $work): string
    {
        if (is_file($work . '/version.json') && is_dir($work . '/app')) {
            return $work;
        }
        foreach (glob($work . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (is_file($dir . '/version.json') && is_dir($dir . '/app')) {
                return (string) $dir;
            }
        }
        throw new \RuntimeException('更新包结构不正确：根目录缺少 version.json 与 app/');
    }

    private static function packageMeta(string $root): array
    {
        $file = $root . '/version.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) ? $data : [];
    }

    // ==================== 备份 ====================

    /** @return array<string,mixed> */
    private static function backup(bool $needDb): array
    {
        $base = self::backupDir();
        foreach (scandir($base) ?: [] as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $p = $base . DIRECTORY_SEPARATOR . $n;
            is_dir($p) ? self::rrmdir($p) : @unlink($p);
        }

        $dir = self::ensureDir($base . DIRECTORY_SEPARATOR . 'last');
        $hasDb = false;
        try {
            self::dumpDb($dir . DIRECTORY_SEPARATOR . 'db.sql');
            $hasDb = true;
            self::log('数据库备份完成: ' . round((int) @filesize($dir . '/db.sql') / 1024) . ' KB');
        } catch (\Throwable $e) {
            self::log('数据库备份失败: ' . $e->getMessage());
            if ($needDb) {
                throw new \RuntimeException('数据库备份失败，已中止升级：' . $e->getMessage());
            }
        }

        self::backupCode($dir . DIRECTORY_SEPARATOR . 'code.zip');
        $meta = [
            'version'    => VersionService::version(),
            'created_at' => date('Y-m-d H:i:s'),
            'has_db'     => $hasDb,
        ];
        @file_put_contents($dir . DIRECTORY_SEPARATOR . 'meta.json', json_encode($meta, JSON_UNESCAPED_UNICODE));
        return self::backupInfo() ?? [];
    }

    private static function backupCode(string $zipFile): void
    {
        $za = new \ZipArchive();
        if ($za->open($zipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('无法创建程序备份（runtime 不可写？）');
        }
        $root = rtrim(root_path(), DIRECTORY_SEPARATOR);
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        $count = 0;
        foreach ($it as $file) {
            $path = (string) $file->getPathname();
            $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));
            if (self::skipForBackup($rel)) {
                continue;
            }
            $za->addFile($path, $rel);
            $count++;
        }
        $za->close();
        if ($count === 0) {
            throw new \RuntimeException('程序备份为空');
        }
        self::log('程序备份完成: ' . $count . ' 个文件');
    }

    private static function skipForBackup(string $rel): bool
    {
        $top = strtolower(explode('/', $rel)[0] ?? '');
        if (in_array($top, self::SKIP_TOP, true)) {
            return true;
        }
        if ($rel === '.env' || $rel === 'install/install.lock') {
            return true;
        }
        foreach (self::PROTECTED as $p) {
            if ($rel === $p || str_starts_with($rel, $p . '/')) {
                return true;
            }
        }
        return false;
    }

    private static function dumpDb(string $file): void
    {
        $pdo = self::pdo();
        $fh = fopen($file, 'wb');
        if ($fh === false) {
            throw new \RuntimeException('数据库备份文件写入失败');
        }
        try {
            fwrite($fh, '-- HaoTeam OMS update backup ' . date('Y-m-d H:i:s') . "\n");
            fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
            $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_NUM);
            $names = [];
            foreach ($tables as $row) {
                $name = (string) ($row[0] ?? '');
                if ($name !== '') {
                    $names[] = $name;
                }
            }
            // 读锁保证备份期间没有写入，避免「备份到一半表结构/数据变了」
            $locked = false;
            try {
                if ($names !== []) {
                    try {
                        $locks = array_map(static fn ($n) => '`' . str_replace('`', '``', $n) . '` READ', $names);
                        $pdo->exec('LOCK TABLES ' . implode(', ', $locks));
                        $locked = true;
                    } catch (\Throwable $e) {
                        // 部分虚拟主机数据库账号没有 LOCK TABLES 权限：退回无锁备份，不阻断升级
                        self::log('数据库备份无法加读锁，改为无锁备份: ' . $e->getMessage());
                    }
                }
                foreach ($names as $table) {
                    $q = '`' . str_replace('`', '``', $table) . '`';
                    $create = $pdo->query('SHOW CREATE TABLE ' . $q)->fetch(\PDO::FETCH_ASSOC);
                    $ddl = (string) ($create['Create Table'] ?? '');
                    fwrite($fh, "DROP TABLE IF EXISTS {$q};\n{$ddl};\n");
                    $rows = $pdo->query('SELECT * FROM ' . $q);
                    while ($r = $rows->fetch(\PDO::FETCH_ASSOC)) {
                        $cols = array_keys($r);
                        $vals = [];
                        foreach ($r as $v) {
                            $vals[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
                        }
                        fwrite($fh, 'INSERT INTO ' . $q . ' (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $vals) . ");\n");
                    }
                }
            } finally {
                if ($locked) {
                    $pdo->exec('UNLOCK TABLES');
                }
            }
            fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        } finally {
            fclose($fh);
        }
    }

    /** @return array<string,mixed>|null */
    public static function backupInfo(): ?array
    {
        $dir = rtrim(root_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . 'runtime' . DIRECTORY_SEPARATOR . 'backup_update' . DIRECTORY_SEPARATOR . 'last';
        if (!is_dir($dir)) {
            return null;
        }
        $metaFile = $dir . DIRECTORY_SEPARATOR . 'meta.json';
        if (!is_file($metaFile)) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($metaFile), true);
        if (!is_array($meta)) {
            return null;
        }
        $size = 0;
        foreach (['code.zip', 'db.sql'] as $n) {
            if (is_file($dir . DIRECTORY_SEPARATOR . $n)) {
                $size += (int) filesize($dir . DIRECTORY_SEPARATOR . $n);
            }
        }
        $meta['size_mb'] = round($size / 1048576, 1);
        return $meta;
    }

    // ==================== 覆盖 ====================

    private static function copyPayload(string $root): void
    {
        $dirs = ['app', 'config', 'extend', 'install', 'route', 'vendor', 'public', 'database'];
        foreach ($dirs as $dir) {
            $src = $root . DIRECTORY_SEPARATOR . $dir;
            if (!is_dir($src)) {
                continue;
            }
            self::copyTree($src, root_path() . $dir);
        }

        foreach (['think', 'composer.json', 'composer.lock', 'version.json'] as $file) {
            $src = $root . DIRECTORY_SEPARATOR . $file;
            if (is_file($src)) {
                $dst = root_path() . $file;
                if (!is_dir(dirname($dst))) {
                    @mkdir(dirname($dst), 0755, true);
                }
                if (!@copy($src, $dst)) {
                    throw new \RuntimeException('文件写入失败: ' . $file);
                }
            }
        }
    }

    private static function copyTree(string $src, string $dst): void
    {
        $src = rtrim($src, DIRECTORY_SEPARATOR);
        $dst = rtrim($dst, DIRECTORY_SEPARATOR);
        if (!is_dir($dst) && !@mkdir($dst, 0755, true)) {
            throw new \RuntimeException('目录创建失败: ' . $dst);
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $file) {
            $rel = str_replace('\\', '/', substr((string) $file->getPathname(), strlen($src) + 1));
            if (self::isProtected($rel)) {
                continue;
            }
            $target = $dst . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if ($file->isDir()) {
                if (!is_dir($target) && !@mkdir($target, 0755, true)) {
                    throw new \RuntimeException('目录创建失败: ' . $rel);
                }
                continue;
            }
            $parent = dirname($target);
            if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
                throw new \RuntimeException('目录创建失败: ' . $rel);
            }
            if (!@copy((string) $file->getPathname(), $target)) {
                throw new \RuntimeException('文件写入失败: ' . $rel);
            }
        }
    }

    private static function isProtected(string $rel): bool
    {
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        foreach (self::PROTECTED as $p) {
            if ($rel === $p || str_starts_with($rel, $p . '/')) {
                return true;
            }
        }
        return false;
    }

    // ==================== 数据库更新 ====================

    /** @return array<int,string> */
    private static function runUpdateSql(array $files): array
    {
        $warnings = [];
        $files = array_values(array_filter($files, 'is_file'));
        usort($files, static function (string $a, string $b): int {
            return version_compare(self::sqlVersion($a), self::sqlVersion($b));
        });
        foreach ($files as $file) {
            try {
                self::execSqlFile($file);
                self::log('数据结构更新: ' . basename($file));
            } catch (\Throwable $e) {
                $warnings[] = basename($file) . ': ' . mb_substr($e->getMessage(), 0, 200);
            }
        }
        return $warnings;
    }

    private static function sqlVersion(string $file): string
    {
        $name = basename($file);
        if (preg_match('/update_v?([0-9]+(?:\.[0-9]+)*)/i', $name, $m)) {
            return $m[1];
        }
        return $name;
    }

    private static function execSqlFile(string $file): void
    {
        $pdo = self::ddlPdo();
        $raw = (string) file_get_contents($file);
        $statements = preg_split('/;\s*[\r\n]+/', $raw) ?: [];
        foreach ($statements as $stmt) {
            $lines = array_values(array_filter(
                explode("\n", (string) $stmt),
                static fn (string $line): bool => trim($line) !== '' && !str_starts_with(ltrim($line), '--')
            ));
            $sql = trim(implode("\n", $lines));
            if ($sql === '') {
                continue;
            }
            try {
                // 用 query + closeCursor 而不是 exec：SET @sql=(SELECT ...) 可能带结果集，
                // 不消费会在下一条语句触发 MySQL 2014（unbuffered queries active）。
                $stmt = $pdo->query($sql);
                if ($stmt instanceof \PDOStatement) {
                    $stmt->closeCursor();
                }
            } catch (\Throwable $e) {
                $msg = $e->getMessage();
                if (str_contains($msg, 'already exists') || str_contains($msg, 'Duplicate')) {
                    continue;
                }
                throw new \RuntimeException($msg, 0, $e);
            }
        }
    }

    private static function ddlPdo(): \PDO
    {
        $user = (string) (env('DB_DDL_USER') ?: env('update.DB_DDL_USER') ?: '');
        $pass = (string) (env('DB_DDL_PASS') ?: env('update.DB_DDL_PASS') ?: '');
        if ($user !== '') {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                (string) env('DB_HOST', '127.0.0.1'),
                (string) env('DB_PORT', '3306'),
                (string) env('DB_NAME', ''),
                (string) env('DB_CHARSET', 'utf8mb4')
            );
            return new \PDO($dsn, $user, $pass, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 10,
                \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
            ]);
        }
        $pdo = self::pdo();
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    /** 取一个可用的 PDO（TP 的 getPdo() 在未执行过查询时会返回 false） */
    private static function pdo(): \PDO
    {
        try {
            $conn = Db::connect();
            $pdo = $conn->getPdo();
            if (!$pdo instanceof \PDO) {
                $pdo = $conn->connect();
            }
            if (!$pdo instanceof \PDO) {
                throw new \RuntimeException('数据库连接不可用');
            }
            // TP 的 cursor 查询会临时把连接切到无缓冲模式，这里强制恢复，
            // 否则执行 SET @sql=(SELECT ...) 后下一条 PREPARE 会报 2014。
            try {
                $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            } catch (\Throwable) {
            }
            return $pdo;
        } catch (\Throwable $e) {
            throw new \RuntimeException('数据库连接不可用: ' . $e->getMessage(), 0, $e);
        }
    }

    // ==================== 回滚 ====================

    /** 仅恢复代码（升级中途失败时自动调用） */
    private static function restoreCodeBackup(): void
    {
        $code = self::backupDir() . DIRECTORY_SEPARATOR . 'last' . DIRECTORY_SEPARATOR . 'code.zip';
        if (!is_file($code)) {
            return;
        }
        $za = new \ZipArchive();
        if ($za->open($code) !== true) {
            throw new \RuntimeException('备份程序包损坏');
        }
        if (!$za->extractTo(root_path())) {
            $za->close();
            throw new \RuntimeException('备份解压失败');
        }
        $za->close();
    }

    /** @return array{rolled_back_to:string,db_restored:bool} */
    public static function rollback(): array
    {
        @set_time_limit(0);
        $dir = self::backupDir() . DIRECTORY_SEPARATOR . 'last';
        $code = $dir . DIRECTORY_SEPARATOR . 'code.zip';
        if (!is_file($code)) {
            throw new \RuntimeException('没有可用的升级前备份');
        }
        self::writeLock('rollback');
        try {
            $meta = is_file($dir . '/meta.json') ? (json_decode((string) file_get_contents($dir . '/meta.json'), true) ?: []) : [];
            $za = new \ZipArchive();
            if ($za->open($code) !== true) {
                throw new \RuntimeException('备份程序包损坏');
            }
            if (!$za->extractTo(root_path())) {
                $za->close();
                throw new \RuntimeException('备份解压失败，请检查目录权限');
            }
            $za->close();

            $dbRestored = false;
            $dbErrors = [];
            if (is_file($dir . '/db.sql')) {
                try {
                    $pdo = self::pdo();
                    $ok = 0;
                    foreach (preg_split('/;\s*[\r\n]+/', (string) file_get_contents($dir . '/db.sql')) ?: [] as $st) {
                        $st = trim((string) $st);
                        if ($st === '') {
                            continue;
                        }
                        try {
                            $pdo->exec($st);
                            $ok++;
                        } catch (\Throwable $e) {
                            // 单条失败不阻断整体回滚，但必须记录，不能静默
                            if (count($dbErrors) < 20) {
                                $dbErrors[] = mb_substr($e->getMessage(), 0, 200);
                            }
                            self::log('数据库回滚语句失败: ' . $e->getMessage());
                        }
                    }
                    $dbRestored = $ok > 0;
                } catch (\Throwable $e) {
                    $dbErrors[] = mb_substr($e->getMessage(), 0, 200);
                    self::log('数据库回滚失败: ' . $e->getMessage());
                }
            }

            self::clearCaches();
            self::fixPerms(root_path());
            $version = VersionService::version();
            @unlink(self::lockPath());
            self::log('已回滚到 ' . $version);
            return ['rolled_back_to' => $version, 'db_restored' => $dbRestored, 'db_errors' => $dbErrors];
        } catch (\Throwable $e) {
            @unlink(self::lockPath());
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    // ==================== 日志 ====================

    public static function changelogHistory(): array
    {
        $file = root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'update' . DIRECTORY_SEPARATOR . 'history.json';
        $list = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        if (!is_array($list)) {
            return [];
        }
        usort($list, static fn (array $a, array $b): int => version_compare(
            (string) ($b['version'] ?? '0'),
            (string) ($a['version'] ?? '0')
        ));
        return $list;
    }

    private static function mergeChangelog(string $file, string $version, string $build, string $fallback): void
    {
        if (!is_file($file)) {
            return;
        }
        $raw = (string) file_get_contents($file);
        $data = json_decode($raw, true);
        $items = is_array($data) ? $data : [];
        if ($items === [] && trim($raw) !== '') {
            $items = [['version' => $version, 'build' => $build, 'changelog' => $fallback]];
        }
        $history = self::changelogHistory();
        $seen = [];
        foreach ($history as $h) {
            $seen[(string) ($h['version'] ?? '')] = true;
        }
        foreach ($items as $item) {
            if (!is_array($item) || empty($item['version']) || isset($seen[(string) $item['version']])) {
                continue;
            }
            $history[] = [
                'version'     => (string) $item['version'],
                'build'       => (string) ($item['build'] ?? ''),
                'released_at' => (string) ($item['released_at'] ?? $item['date'] ?? ''),
                'changelog'   => (string) ($item['changelog'] ?? ''),
            ];
        }
        $historyFile = root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'update' . DIRECTORY_SEPARATOR . 'history.json';
        $dir = dirname($historyFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents(
            $historyFile,
            json_encode($history, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }

    // ==================== 工具 ====================

    private static function clearCaches(): void
    {
        $cache = root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'cache';
        if (is_dir($cache)) {
            self::rrmdir($cache);
            if (!is_dir($cache)) {
                @mkdir($cache, 0755, true);
            }
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    /** 修复覆盖后文件权限，避免 PHP-FPM 读不到新文件 */
    private static function fixPerms(string $base): void
    {
        if (!function_exists('chmod') || !is_dir($base)) {
            return;
        }
        // 只修复更新会覆盖的运行时代码目录；绝不能遍历 web/node_modules/.git 等开发目录，
        // 否则会把 node_modules/.bin、husky 钩子的可执行位改掉（本地实测构建直接 Permission denied）。
        $allowedTop = ['app', 'config', 'extend', 'install', 'route', 'public', 'vendor', 'database', 'think', 'composer.json', 'composer.lock', 'version.json'];
        $root = rtrim($base, DIRECTORY_SEPARATOR);
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $file) {
            $path = (string) $file->getPathname();
            $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));
            $top = strtolower(explode('/', $rel)[0] ?? '');
            if (!in_array($top, $allowedTop, true)) {
                continue;
            }
            // 只补读/执行权限，不能把原有 0755 覆盖成 0644（否则 husky / 脚本会失去执行位）
            $old = @fileperms($path);
            $mode = $old !== false ? ($old & 0777) : 0;
            @chmod($path, $mode | ($file->isDir() ? 0755 : 0644));
        }
    }

    private static function ensureDir(string $dir): string
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('目录不可写: ' . $dir);
        }
        return rtrim($dir, DIRECTORY_SEPARATOR);
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir((string) $file->getPathname()) : @unlink((string) $file->getPathname());
        }
        @rmdir($dir);
    }
}
