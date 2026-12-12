<?php
declare(strict_types=1);

/**
 * HaoTeam OMS 安装引导
 *
 * 独立于框架运行：此时数据库尚未配置，走 ThinkPHP 引导会直接抛异常。
 * 流程：协议 → 环境检测 → 数据库配置 → 自动建库建表 → 设置管理员 → 完成
 *
 * 安全：安装完成后写入 install/install.lock，再次访问直接拒绝，
 *      避免被重复安装清空数据。
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');

define('ROOT_PATH', dirname(__DIR__, 2));
define('LOCK_FILE', ROOT_PATH . '/install/install.lock');
define('ENV_FILE', ROOT_PATH . '/.env');
define('SQL_FILE', ROOT_PATH . '/install/HaoTeamOms.sql');
define('LICENSE_CENTER', 'https://omslicense.haokajituan.com');

session_start();

/* ---------------------------------------------------------------- 工具函数 */

function h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function is_installed(): bool
{
    return is_file(LOCK_FILE);
}

/** 逐项输出环境检测结果 */
function env_checks(): array
{
    $checks = [];

    // PHP 版本：项目最低要求 8.2
    $phpOk = version_compare(PHP_VERSION, '8.2.0', '>=');
    $checks[] = [
        'name'  => 'PHP 版本',
        'need'  => '>= 8.2',
        'value' => PHP_VERSION,
        'ok'    => $phpOk,
    ];

    // 必需扩展
    $exts = [
        'pdo'       => 'PDO',
        'pdo_mysql' => 'PDO MySQL',
        'mbstring'  => 'Multibyte String',
        'json'      => 'JSON',
        'openssl'   => 'OpenSSL',
        'curl'      => 'cURL',
        'fileinfo'  => 'Fileinfo',
        'session'   => 'Session',
    ];
    foreach ($exts as $ext => $label) {
        $checks[] = [
            'name'  => "扩展 {$label}",
            'need'  => '必需',
            'value' => extension_loaded($ext) ? '已安装' : '未安装',
            'ok'    => extension_loaded($ext),
        ];
    }

    // 目录可写
    $dirs = [
        'runtime'          => ROOT_PATH . '/runtime',
        'public/storage'   => ROOT_PATH . '/public/storage',
        'install'          => ROOT_PATH . '/install',
        '根目录（写 .env）' => ROOT_PATH,
    ];
    foreach ($dirs as $label => $path) {
        $writable = is_dir($path) ? is_writable($path) : (is_writable(dirname($path)) && @mkdir($path, 0755, true));
        $checks[] = [
            'name'  => "目录可写：{$label}",
            'need'  => '可写',
            'value' => $writable ? '可写' : '不可写',
            'ok'    => (bool) $writable,
        ];
    }

    // 必要文件
    $files = [
        '建表脚本 install/HaoTeamOms.sql' => SQL_FILE,
        '依赖 vendor/autoload.php'   => ROOT_PATH . '/vendor/autoload.php',
    ];
    foreach ($files as $label => $file) {
        $checks[] = [
            'name'  => $label,
            'need'  => '存在',
            'value' => is_file($file) ? '存在' : '缺失',
            'ok'    => is_file($file),
        ];
    }

    return $checks;
}

function env_passed(array $checks): bool
{
    foreach ($checks as $c) {
        if (!$c['ok']) return false;
    }
    return true;
}

/** 生成随机密钥（十六进制） */
function rand_key(int $bytes = 32): string
{
    return bin2hex(random_bytes($bytes));
}

/** 写 .env（TP8 扁平键必须大写且在所有 [section] 之前） */
function write_env(array $db): bool
{
    $tpl = <<<ENV
APP_DEBUG = false
DB_TYPE = mysql
DB_HOST = {$db['host']}
DB_NAME = {$db['name']}
DB_USER = {$db['user']}
DB_PASS = {$db['pass']}
DB_PORT = {$db['port']}
DB_CHARSET = utf8mb4

[JWT]
KEY = {$db['jwt_key']}
TTL = 86400

[CRYPT]
IDCARD_AES_KEY = {$db['aes_key']}
IDCARD_HMAC_KEY = {$db['hmac_key']}

[LICENSE]
CODE = {$db['license_no']}
DOMAIN = {$db['license_domain']}
CENTER = {$db['license_center']}
ENV;

    return (bool) @file_put_contents(ENV_FILE, $tpl . "\n", LOCK_EX);
}

/** 域名规范化（与授权中心一致：小写、去端口/路径/末尾点，保留 www 与子域名层级） */
function license_domain(string $raw): string
{
    $host = trim($raw);
    if (str_contains($host, '://')) {
        $host = (string) (parse_url($host, PHP_URL_HOST) ?: '');
    } else {
        $host = (string) preg_split('/[\/?#]/', $host)[0];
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

/**
 * 调用授权中心激活。
 *
 * @return array{ok:bool,msg:string,license?:string}
 */
function license_activate(string $no, string $domain): array
{
    $no = strtoupper(trim($no));
    $domain = license_domain($domain);
    if ($no === '' || $domain === '') {
        return ['ok' => false, 'msg' => '授权编号与授权域名不能为空'];
    }
    if (!preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) {
        return ['ok' => false, 'msg' => '授权域名格式不正确（只填主机名，如 oms.example.com）'];
    }

    $payload = json_encode(['license_no' => $no, 'domain' => $domain], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ch = curl_init(rtrim(LICENSE_CENTER, '/') . '/api/activate');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $body = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false || $body === '') {
        return ['ok' => false, 'msg' => '无法连接授权中心：' . ($error !== '' ? $error : 'HTTP ' . $status)];
    }
    $json = json_decode((string) $body, true);
    if (!is_array($json)) {
        return ['ok' => false, 'msg' => '授权中心返回异常（HTTP ' . $status . '）'];
    }
    if ((int) ($json['code'] ?? -1) !== 0) {
        return ['ok' => false, 'msg' => (string) ($json['msg'] ?? '授权校验失败')];
    }
    $license = (string) ($json['data']['license'] ?? '');
    if ($license === '') {
        return ['ok' => false, 'msg' => '授权中心未返回授权文件'];
    }
    return ['ok' => true, 'msg' => '授权校验通过', 'license' => $license];
}

/**
 * 建库并导入建表脚本
 * @return array{ok: bool, msg: string, steps: string[]}
 */
function install_database(array $db): array
{
    $steps = [];
    $dsnBase = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], (int) $db['port']);

    try {
        $pdo = new PDO($dsnBase, $db['user'], $db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 10,
        ]);
    } catch (Throwable $e) {
        return ['ok' => false, 'msg' => '数据库连接失败：' . $e->getMessage(), 'steps' => $steps];
    }

    // 1. 建库
    $dbName = $db['name'];
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $dbName)) {
        return ['ok' => false, 'msg' => '数据库名只能包含字母、数字、下划线', 'steps' => $steps];
    }
    try {
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $steps[] = "创建数据库 {$dbName}";
    } catch (Throwable $e) {
        return ['ok' => false, 'msg' => '创建数据库失败：' . $e->getMessage(), 'steps' => $steps];
    }

    $pdo->exec("USE `{$dbName}`");

    // 2. 防覆盖：已有业务表则拒绝
    $existing = $pdo->query("SHOW TABLES LIKE 'orders'")->fetchAll();
    if ($existing) {
        return [
            'ok'    => false,
            'msg'   => '该数据库中已存在 orders 表，为避免清空数据已停止安装。请换一个库名或先手动备份删除。',
            'steps' => $steps,
        ];
    }

    // 3. 导入建表脚本
    if (!is_file(SQL_FILE)) {
        return ['ok' => false, 'msg' => '找不到建表脚本 install/HaoTeamOms.sql', 'steps' => $steps];
    }
    $sql = (string) file_get_contents(SQL_FILE);
    if (trim($sql) === '') {
        return ['ok' => false, 'msg' => '建表脚本内容为空', 'steps' => $steps];
    }

    try {
        // 按分号切分（脚本内无存储过程/触发器，切分安全）
        $statements = preg_split('/;\s*[\r\n]+/', $sql) ?: [];
        $done = 0;
        foreach ($statements as $stmt) {
            // 注意：不能因为「段首是注释」就跳过 —— 建表脚本里每条 CREATE TABLE
            // 前面都有 -- 分隔注释，按段首判断会把所有建表语句一起丢掉。
            // 正确做法：逐行剥掉注释行，再看剩下的是否为空。
            $lines = array_filter(
                explode("\n", trim($stmt)),
                fn($l) => trim($l) !== '' && !str_starts_with(trim($l), '--')
            );
            $clean = trim(implode("\n", $lines));
            if ($clean === '') continue;
            $pdo->exec($clean);
            $done++;
        }
        $steps[] = "导入建表脚本（{$done} 条语句）";
    } catch (Throwable $e) {
        return ['ok' => false, 'msg' => '导入建表脚本失败：' . $e->getMessage(), 'steps' => $steps];
    }

    // 4. 校验
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $steps[] = '共创建 ' . count($tables) . ' 张表';
    if (!in_array('admins', $tables, true) || !in_array('orders', $tables, true)) {
        return ['ok' => false, 'msg' => '建表结果异常，缺少核心表', 'steps' => $steps];
    }

    // 5. 写入默认 logo（若脚本未带）
    try {
        $logo = '/storage/brand/logo.png';
        $exists = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE s_key = 'site_logo'");
        $exists->execute();
        if ((int) $exists->fetchColumn() === 0) {
            $ins = $pdo->prepare("INSERT INTO settings (s_key, s_value) VALUES ('site_logo', ?)");
            $ins->execute([json_encode($logo, JSON_UNESCAPED_UNICODE)]);
            $steps[] = '写入默认 Logo';
        }
    } catch (Throwable $e) {
        // 非致命
    }

    // 6. 站点地址：取当前访问域名，避免新装后分享/回调地址仍是 127.0.0.1
    $origin = detect_origin();
    if ($origin !== '') {
        try {
            $exists = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE s_key = 'site_url'");
            $exists->execute();
            if ((int) $exists->fetchColumn() === 0) {
                $ins = $pdo->prepare("INSERT INTO settings (s_key, s_value) VALUES ('site_url', ?)");
                $ins->execute([json_encode($origin, JSON_UNESCAPED_UNICODE)]);
                $steps[] = '写入站点地址 ' . $origin;
            }
        } catch (Throwable $e) {
            // 非致命
        }
    }

    return ['ok' => true, 'msg' => '数据库安装完成', 'steps' => $steps];
}

/** 当前访问源（http(s)://host[:port]），用于初始化 site_url */
function detect_origin(): string
{
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '' || !preg_match('/^[A-Za-z0-9\.\-:\[\]]+$/', $host)) {
        return '';
    }
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    return ($https ? 'https' : 'http') . '://' . $host;
}

/** 写入管理员账号 */
function set_admin_password(string $password): array
{
    // 重新读 .env 建连（此时已写入）
    $env = parse_env();
    if (!$env) return [false, '读取 .env 失败'];
    try {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $env['DB_HOST'], (int) $env['DB_PORT'], $env['DB_NAME']
        );
        $pdo = new PDO($dsn, $env['DB_USER'], $env['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("UPDATE admins SET password_hash = ? WHERE username = 'admin'");
        $stmt->execute([$hash]);
        return [$stmt->rowCount() === 1, '管理员密码已设置'];
    } catch (Throwable $e) {
        return [false, '设置管理员密码失败：' . $e->getMessage()];
    }
}

/** 极简 .env 解析（只取扁平的 KEY = VALUE） */
function parse_env(): array
{
    if (!is_file(ENV_FILE)) return [];
    $out = [];
    foreach (file(ENV_FILE, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '[') || str_starts_with($line, '#')) continue;
        $pos = strpos($line, '=');
        if ($pos === false) continue;
        $k = trim(substr($line, 0, $pos));
        $v = trim(substr($line, $pos + 1), " \t\n\r\0\x0B\"'");
        $out[$k] = $v;
    }
    return $out;
}

/**
 * 检测「已有站点配置」并阻止网页重装。
 *
 * 仅靠 install.lock 不够：锁文件被误删/未生成时，攻击者可以把安装向导
 * 指向自己的 MySQL，改写 .env 后接管站点。这里反向读取当前 .env：
 *   - 当前库已有 orders 表 → 视为已安装，自动补锁并拒绝安装；
 *   - 当前库连不上 → 也拒绝安装（避免借安装向导改写配置）；
 *   - 当前库可连但没有 orders → 视为空库/半安装，允许继续。
 *
 * @return string|null 非 null 表示拒绝安装的原因
 */
function existing_install_reason(): ?string
{
    if (!is_file(ENV_FILE)) {
        return null;
    }
    $env = parse_env();
    $dbName = trim((string) ($env['DB_NAME'] ?? ''));
    if ($dbName === '') {
        return null;
    }

    $host = trim((string) ($env['DB_HOST'] ?? '127.0.0.1'));
    $port = (int) ($env['DB_PORT'] ?? 3306);
    $user = (string) ($env['DB_USER'] ?? '');
    $pass = (string) ($env['DB_PASS'] ?? '');

    try {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port),
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2]
        );
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ? LIMIT 1');
        $stmt->execute([$dbName, 'orders']);
        if ($stmt->fetchColumn()) {
            // 锁丢失但站点确实已安装：自动补锁，后续请求直接走 locked 分支
            if (!is_file(LOCK_FILE)) {
                @file_put_contents(
                    LOCK_FILE,
                    "detected_existing_install=" . date('Y-m-d H:i:s') . "\n",
                    LOCK_EX
                );
            }
            return '检测到当前数据库已存在业务表，系统已安装，安装向导已自动锁定。';
        }
    } catch (Throwable $e) {
        return '检测到根目录已有 .env 数据库配置，但当前数据库无法连接。为防止配置被覆盖，已禁止通过网页重新安装。';
    }

    return null;
}

/* ---------------------------------------------------------------- 路由分发 */

$step = (string) ($_GET['step'] ?? 'index');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$errors = [];
$notice = '';
$lockMessage = '';

// 已安装：任何步骤都直接拒绝（除查看完成页）
if ($step !== 'done' && ($reason = existing_install_reason()) !== null) {
    $lockMessage = $reason;
    $step = 'locked';
}
if (is_installed() && $step !== 'done') {
    $step = 'locked';
    if ($lockMessage === '') {
        $lockMessage = '系统已安装完成。为保护数据安全，安装向导已锁定。';
    }
}

if ($isPost) {
    switch ($step) {
        case 'check':
            // 环境检测通过后才能下一步（前端已拦，后端再校验一次）
            if (!env_passed(env_checks())) {
                $errors[] = '环境检测未全部通过，请先解决标记为「不通过」的项目';
                $step = 'check';
            } else {
                header('Location: ?step=db');
                exit;
            }
            break;

        case 'db':
            $host = trim((string) ($_POST['host'] ?? '127.0.0.1'));
            $port = (int) ($_POST['port'] ?? 3306);
            $name = trim((string) ($_POST['name'] ?? ''));
            $user = trim((string) ($_POST['user'] ?? ''));
            $pass = (string) ($_POST['pass'] ?? '');
            $adminPass = (string) ($_POST['admin_pass'] ?? '');
            $licenseNo = strtoupper(trim((string) ($_POST['license_no'] ?? '')));
            $licenseDomain = license_domain((string) ($_POST['license_domain'] ?? ''));

            if ($name === '' || $user === '') {
                $errors[] = '数据库名与用户名不能为空';
            }
            if (strlen($adminPass) < 8 || !preg_match('/[A-Za-z]/', $adminPass) || !preg_match('/\d/', $adminPass)) {
                $errors[] = '管理员密码至少 8 位，且需同时包含字母和数字';
            }
            if ($licenseNo === '' || $licenseDomain === '') {
                $errors[] = '授权编号与授权域名不能为空';
            } elseif (!preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $licenseDomain)) {
                $errors[] = '授权域名格式不正确（只填主机名，如 oms.example.com）';
            }

            if (!$errors) {
                // 先向授权中心激活：失败则不建库、不写 .env，避免留下半安装状态
                $lic = license_activate($licenseNo, $licenseDomain);
                if (!$lic['ok']) {
                    $errors[] = '授权激活失败：' . $lic['msg'];
                }
            }

            if (!$errors) {
                $licenseDir = ROOT_PATH . '/runtime/license';
                if (!is_dir($licenseDir) && !@mkdir($licenseDir, 0755, true)) {
                    $errors[] = '无法创建目录 runtime/license';
                } elseif (@file_put_contents($licenseDir . '/license.txt', (string) $lic['license'], LOCK_EX) === false) {
                    $errors[] = '写入授权文件失败，请检查 runtime 目录写权限';
                }
            }

            if (!$errors) {
                $result = install_database([
                    'host' => $host, 'port' => $port, 'name' => $name,
                    'user' => $user, 'pass' => $pass,
                ]);

                if (!$result['ok']) {
                    $errors[] = $result['msg'];
                    $_SESSION['install_steps'] = $result['steps'];
                } else {
                    // 写 .env
                    $envOk = write_env([
                        'host' => $host, 'port' => $port, 'name' => $name,
                        'user' => $user, 'pass' => $pass,
                        'jwt_key'  => rand_key(32),
                        'aes_key'  => rand_key(32),
                        'hmac_key' => rand_key(32),
                        'license_no' => $licenseNo,
                        'license_domain' => $licenseDomain,
                        'license_center' => LICENSE_CENTER,
                    ]);
                    if (!$envOk) {
                        $errors[] = '写入 .env 失败，请检查根目录写权限';
                    } else {
                        [$okAdmin, $msgAdmin] = set_admin_password($adminPass);
                        if (!$okAdmin) {
                            $errors[] = $msgAdmin;
                        } else {
                            // 全部成功 → 上锁
                            @file_put_contents(
                                LOCK_FILE,
                                "installed_at=" . date('Y-m-d H:i:s') . "\n"
                                . "php=" . PHP_VERSION . "\n"
                                . "license=" . $licenseNo . "\n",
                                LOCK_EX
                            );
                            $_SESSION['install_steps'] = array_merge($result['steps'], [
                                '校验授权（' . $licenseNo . ' · ' . $licenseDomain . '）',
                                '写入 .env 配置',
                                '设置管理员密码',
                                '生成安装锁 install/install.lock',
                            ]);
                            $_SESSION['install_admin'] = 'admin';
                            header('Location: ?step=done');
                            exit;
                        }
                    }
                }
            }
            $step = 'db';
            break;
    }
}

$checks = env_checks();
$passed = env_passed($checks);
$steps = $_SESSION['install_steps'] ?? [];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>安装向导 - HaoTeam OMS</title>
<style>
  * { box-sizing: border-box; }
  body {
    margin: 0; min-height: 100vh; padding: 40px 16px;
    font-family: Inter, -apple-system, "PingFang SC", "Microsoft YaHei", sans-serif;
    color: #1d2129; background: #f4f5f7;
  }
  .wrap { max-width: 820px; margin: 0 auto; }
  .brand { display: flex; align-items: center; gap: 10px; margin-bottom: 24px; }
  .brand img { width: 38px; height: 38px; object-fit: contain; }
  .brand span { font-size: 17px; font-weight: 600; }
  .card { background: #fff; border-radius: 10px; box-shadow: 0 1px 3px rgba(0,0,0,.05); overflow: hidden; }
  .steps { display: flex; padding: 18px 24px; border-bottom: 1px solid #e5e6eb; background: #fafbfc; }
  .steps li { flex: 1; list-style: none; display: flex; align-items: center; gap: 8px; font-size: 13px; color: #86909c; }
  .steps li b {
    display: inline-flex; align-items: center; justify-content: center;
    width: 22px; height: 22px; border-radius: 50%; background: #e5e6eb;
    color: #86909c; font-size: 12px; font-weight: 600;
  }
  .steps li.on { color: #165dff; font-weight: 500; }
  .steps li.on b { background: #165dff; color: #fff; }
  .steps li.done b { background: #00b42a; color: #fff; }
  .body { padding: 24px; }
  h2 { margin: 0 0 16px; font-size: 16px; font-weight: 600; }
  p.lead { margin: 0 0 16px; color: #4e5969; font-size: 13px; line-height: 22px; }
  .agree-box {
    max-height: 300px; overflow-y: auto; padding: 16px;
    background: #f7f8fa; border: 1px solid #e5e6eb; border-radius: 8px;
    font-size: 12.5px; line-height: 22px; color: #4e5969;
  }
  .agree-box h3 { margin: 0 0 10px; font-size: 13px; color: #1d2129; }
  .agree-box h3:not(:first-child) { margin-top: 16px; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th, td { padding: 9px 12px; text-align: left; border-bottom: 1px solid #f2f3f5; }
  th { background: #f7f8fa; color: #4e5969; font-weight: 500; font-size: 12.5px; }
  td.ok { color: #00b42a; }
  td.bad { color: #f53f3f; font-weight: 500; }
  .field { margin-bottom: 14px; }
  .field label { display: block; margin-bottom: 6px; font-size: 13px; color: #4e5969; }
  .field input {
    width: 100%; height: 34px; padding: 0 11px;
    font-size: 13px; color: #1d2129; background: #fff;
    border: 1px solid #d9dbe0; border-radius: 4px; outline: none;
  }
  .field input:focus { border-color: #165dff; }
  .row { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
  .hint { margin-top: 5px; color: #86909c; font-size: 12px; }
  .actions { display: flex; justify-content: space-between; align-items: center; margin-top: 22px; }
  .btn {
    height: 36px; padding: 0 20px; font-size: 13.5px; border: none; border-radius: 4px;
    cursor: pointer; text-decoration: none; display: inline-flex; align-items: center;
  }
  .btn-primary { background: #165dff; color: #fff; }
  .btn-primary:hover { background: #4080ff; }
  .btn-primary:disabled { background: #a9c4ff; cursor: not-allowed; }
  .btn-plain { background: #f2f3f5; color: #4e5969; }
  .btn-plain:hover { background: #e5e6eb; }
  .alert { padding: 11px 14px; margin-bottom: 16px; border-radius: 6px; font-size: 13px; line-height: 20px; }
  .alert-error { color: #cb2634; background: #ffece8; border: 1px solid #fbaca3; }
  .alert-warn { color: #a15c00; background: #fff7e8; border: 1px solid #ffcf8b; }
  .alert-ok { color: #0e6b23; background: #e8ffea; border: 1px solid #aff0b5; }
  ul.done-list { margin: 0; padding: 0; list-style: none; }
  ul.done-list li { padding: 7px 0; font-size: 13px; color: #4e5969; }
  ul.done-list li::before { content: "✓ "; color: #00b42a; font-weight: 700; }
  .checkline { display: flex; align-items: center; gap: 8px; margin-top: 16px; font-size: 13px; }
  .result-box { padding: 20px; text-align: center; }
  .result-box .big { font-size: 42px; line-height: 1; margin-bottom: 12px; }
  code { padding: 1px 5px; background: #f2f3f5; border-radius: 3px; font-size: 12px; }
</style>
</head>
<body>
<div class="wrap">
  <div class="brand">
    <img src="/storage/brand/logo.png" alt="">
    <span>HaoTeam OMS 安装向导</span>
  </div>

  <div class="card">
    <ul class="steps">
      <li class="<?= $step === 'index' ? 'on' : ($step !== 'locked' ? 'done' : '') ?>"><b>1</b>许可协议</li>
      <li class="<?= $step === 'check' ? 'on' : (in_array($step, ['db', 'done'], true) ? 'done' : '') ?>"><b>2</b>环境检测</li>
      <li class="<?= $step === 'db' ? 'on' : ($step === 'done' ? 'done' : '') ?>"><b>3</b>数据库配置</li>
      <li class="<?= $step === 'done' ? 'on' : '' ?>"><b>4</b>安装完成</li>
    </ul>

    <div class="body">
      <?php foreach ($errors as $e): ?>
        <div class="alert alert-error"><?= h($e) ?></div>
      <?php endforeach; ?>

      <?php if ($step === 'locked'): ?>
        <div class="alert alert-warn">
          <?= h($lockMessage !== '' ? $lockMessage : '系统已安装完成。为保护数据安全，安装向导已锁定。') ?>
        </div>
        <p class="lead">
          确需重新安装时，请先完整备份数据库，再删除 <code>install/install.lock</code>；
          如果根目录已有 <code>.env</code> 且指向旧库，还需要先移除 <code>.env</code> 或换一个空库。
          <strong>重新安装会清空目标数据库，请务必先备份。</strong>
        </p>
        <div class="actions">
          <span></span>
          <a class="btn btn-primary" href="/manage/">进入管理后台</a>
        </div>

      <?php elseif ($step === 'index'): ?>
        <h2>软件安装许可协议</h2>
        <div class="agree-box">
          <h3>一、授权范围</h3>
          <p>本软件（HaoTeam OMS——号卡极团订单管理系统，以下简称「本系统」）授予您在自有服务器上部署、使用的非排他性权利。您可以在不限数量的自有域名下部署本系统用于自身业务经营。</p>

          <h3>二、使用限制</h3>
          <p>1. 您不得移除、隐藏本系统及页面中的版权标识后对外销售或分发；<br>
             2. 不得将本系统用于从事违反中华人民共和国法律法规的经营活动，包括但不限于电信诈骗、买卖公民个人信息、虚假实名等；<br>
             3. 号卡业务须遵守运营商及上游渠道的实名制与合规要求。</p>

          <h3>三、数据与隐私</h3>
          <p>本系统将身份证号以 AES 加密存储并附加 HMAC 校验，但<strong>数据安全最终责任由部署方承担</strong>。请务必：定期备份数据库、使用 HTTPS、限制数据库外网访问、妥善保管 <code>.env</code> 中的密钥。</p>

          <h3>四、免责声明</h3>
          <p>本系统按「现状」提供，不对因使用本系统造成的营业中断、数据丢失、第三方索赔承担责任。上游渠道（如卡业联盟）接口变更导致的功能异常，需由部署方自行适配。</p>

          <h3>五、安装须知</h3>
          <p>安装过程会创建数据库并导入初始表结构。若目标数据库已存在业务表，安装程序会拒绝执行以避免覆盖数据。安装完成后会生成 <code>install/install.lock</code> 锁定安装入口。</p>
        </div>

        <label class="checkline">
          <input type="checkbox" id="agree">
          我已阅读并同意上述许可协议
        </label>

        <div class="actions">
          <span></span>
          <button class="btn btn-primary" id="next" disabled onclick="location.href='?step=check'">下一步：环境检测</button>
        </div>
        <script>
          document.getElementById('agree').addEventListener('change', function (e) {
            document.getElementById('next').disabled = !e.target.checked;
          });
        </script>

      <?php elseif ($step === 'check'): ?>
        <h2>运行环境检测</h2>
        <?php if ($passed): ?>
          <div class="alert alert-ok">环境检测全部通过，可以继续安装。</div>
        <?php else: ?>
          <div class="alert alert-error">存在不满足项，请先解决后再继续。</div>
        <?php endif; ?>

        <table>
          <thead>
            <tr><th style="width:42%">检测项</th><th style="width:22%">要求</th><th style="width:22%">当前</th><th>结果</th></tr>
          </thead>
          <tbody>
            <?php foreach ($checks as $c): ?>
              <tr>
                <td><?= h($c['name']) ?></td>
                <td><?= h($c['need']) ?></td>
                <td><?= h($c['value']) ?></td>
                <td class="<?= $c['ok'] ? 'ok' : 'bad' ?>"><?= $c['ok'] ? '通过' : '不通过' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>

        <form method="post" action="?step=check">
          <div class="actions">
            <a class="btn btn-plain" href="?step=index">上一步</a>
            <button class="btn btn-primary" type="submit" <?= $passed ? '' : 'disabled' ?>>下一步：数据库配置</button>
          </div>
        </form>

      <?php elseif ($step === 'db'): ?>
        <h2>数据库与管理员配置</h2>
        <p class="lead">
          填写 MySQL 连接信息，安装程序会自动创建数据库、导入表结构并设置管理员密码。
          若数据库已存在 <code>orders</code> 表，安装将中止以防覆盖数据。
        </p>

        <?php if ($steps): ?>
          <div class="alert alert-warn">
            上次安装过程：<br>
            <?php foreach ($steps as $s): ?>· <?= h($s) ?><br><?php endforeach; ?>
          </div>
        <?php endif; ?>

        <form method="post" action="?step=db">
          <div class="row">
            <div class="field">
              <label>数据库地址</label>
              <input name="host" value="<?= h($_POST['host'] ?? '127.0.0.1') ?>" placeholder="127.0.0.1">
            </div>
            <div class="field">
              <label>端口</label>
              <input name="port" value="<?= h($_POST['port'] ?? '3306') ?>" placeholder="3306">
            </div>
          </div>
          <div class="row">
            <div class="field">
              <label>数据库名</label>
              <input name="name" value="<?= h($_POST['name'] ?? 'haoteamoms') ?>" placeholder="haoteamoms">
              <div class="hint">不存在会自动创建（仅允许字母、数字、下划线）</div>
            </div>
            <div class="field">
              <label>用户名</label>
              <input name="user" value="<?= h($_POST['user'] ?? 'root') ?>" placeholder="root">
            </div>
          </div>
          <div class="field">
            <label>密码</label>
            <input name="pass" type="password" value="" placeholder="数据库密码">
          </div>

          <div class="row">
            <div class="field">
              <label>授权编号</label>
              <input name="license_no" value="<?= h((string) ($_POST['license_no'] ?? '')) ?>" placeholder="HT-XXXX-XXXX-XXXX-XXXX">
              <div class="hint">由授权方提供，安装时自动向授权中心校验</div>
            </div>
            <div class="field">
              <label>授权域名（精确主机名）</label>
              <input name="license_domain" value="<?= h((string) ($_POST['license_domain'] ?? license_domain((string) ($_SERVER['HTTP_HOST'] ?? '')))) ?>" placeholder="oms.example.com">
              <div class="hint">须与授权时登记的域名完全一致；子域名独立授权</div>
            </div>
          </div>

          <div class="field">
            <label>管理员密码（admin 账号）</label>
            <input name="admin_pass" type="password" value="" placeholder="至少 8 位，含字母和数字">
            <div class="hint">默认账号为 <code>admin</code>，请立即设置一个强密码</div>
          </div>

          <div class="actions">
            <a class="btn btn-plain" href="?step=check">上一步</a>
            <button class="btn btn-primary" type="submit">开始安装</button>
          </div>
        </form>

      <?php elseif ($step === 'done'): ?>
        <div class="result-box">
          <div class="big">🎉</div>
          <h2>安装成功</h2>
          <p class="lead">系统已完成初始化，请妥善保管管理员密码。</p>
        </div>

        <?php if ($steps): ?>
          <ul class="done-list">
            <?php foreach ($steps as $s): ?><li><?= h($s) ?></li><?php endforeach; ?>
          </ul>
        <?php endif; ?>

        <div class="alert alert-warn" style="margin-top:20px">
          安全提示：安装入口已锁定。建议删除或重命名 <code>public/install</code> 目录，
          并确认 <code>.env</code> 文件不可通过 Web 访问。
        </div>

        <div class="actions">
          <span></span>
          <a class="btn btn-primary" href="/manage/">进入管理后台</a>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>
</body>
</html>
