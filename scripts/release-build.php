<?php
declare(strict_types=1);

/**
 * 发布构建（确定性产物）
 *
 * 用法（项目根目录）：
 *   php scripts/release-build.php 1.0.9 --build=20261201 --changelog-file=/tmp/changelog.txt
 *
 * 作用：
 *   1. 清理上一版残留的 SPA 产物（避免历史 chunk 被打进更新包）
 *   2. 以 pnpm 锁文件安装依赖并重新构建 H5 / 管理端
 *   3. 校验 index.html 引用的 assets 全部存在
 *   4. 调用 make-update-package.php 生成更新包并做安全检查
 *
 * 可选参数：
 *   --skip-install   跳过 pnpm install（本机 node_modules 已就绪时使用）
 *   --skip-package   只清理并构建，不生成更新包
 *   --changelog=...  直接传更新日志
 */

$root = dirname(__DIR__);
$args = array_slice($argv ?? [], 1);
$version = '';
$build = date('Ymd');
$changelog = '';
$changelogFile = '';
$skipInstall = false;
$skipPackage = false;

foreach ($args as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        fwrite(stdoutStream(), usage());
        exit(0);
    }
    if ($arg === '--skip-install') {
        $skipInstall = true;
        continue;
    }
    if ($arg === '--skip-package') {
        $skipPackage = true;
        continue;
    }
    if (str_starts_with($arg, '--build=')) {
        $build = preg_replace('/[^0-9]/', '', substr($arg, 8)) ?: date('Ymd');
        continue;
    }
    if (str_starts_with($arg, '--changelog-file=')) {
        $changelogFile = substr($arg, 17);
        continue;
    }
    if (str_starts_with($arg, '--changelog=')) {
        $changelog = substr($arg, 12);
        continue;
    }
    if ($version === '' && !str_starts_with($arg, '--')) {
        $version = ltrim(trim($arg), 'vV');
    }
}

if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
    fwrite(stderrStream(), usage());
    exit(1);
}
if ($changelogFile !== '') {
    if (!is_file($changelogFile)) {
        fail("更新日志文件不存在: {$changelogFile}");
    }
    $changelog = trim((string) file_get_contents($changelogFile));
}
if ($changelog === '') {
    $changelog = "版本 {$version} 更新";
}

try {
    out("== 清理旧构建产物 ==");
    cleanupGenerated($root);

    if (!$skipInstall) {
        out("== 安装前端依赖（pnpm --frozen-lockfile） ==");
        // HUSKY=0：管理端 prepare 会执行 husky install；在打包机/子目录环境下没有 .git 会失败
        run(['env', 'HUSKY=0', 'pnpm', 'install', '--frozen-lockfile'], $root . '/web/h5', 'H5 依赖安装');
        run(['env', 'HUSKY=0', 'pnpm', 'install', '--frozen-lockfile'], $root . '/web/admin', '管理端依赖安装');
        run(['env', 'HUSKY=0', 'pnpm', 'install', '--frozen-lockfile'], $root . '/web/wecom', '企微侧边栏依赖安装');
    } else {
        out("== 跳过依赖安装（--skip-install） ==");
    }

    out("== 构建 H5 ==");
    run(['pnpm', 'run', 'build'], $root . '/web/h5', 'H5 构建');
    out("== 构建管理端 ==");
    run(['pnpm', 'run', 'build'], $root . '/web/admin', '管理端构建');
    out("== 构建企微侧边栏 ==");
    run(['pnpm', 'run', 'build'], $root . '/web/wecom', '企微侧边栏构建');

    out("== 构建移动端 ==");
    // 移动端依赖走 npm（web/mobile/node_modules）；缺依赖时构建会直接报错
    run(['npm', 'run', 'build'], $root . '/web/mobile', '移动端构建');

    out("== 校验构建产物 ==");
    $siteAssets = validateIndex($root . '/public/site/index.html', $root . '/public/site', '/site/assets/');
    $manageAssets = validateIndex($root . '/public/manage/index.html', $root . '/public/manage', '/manage/assets/');
    $wecomAssets = validateIndex($root . '/public/wecom/index.html', $root . '/public/wecom', '/wecom/assets/');
    $mAssets = validateIndex($root . '/public/m/index.html', $root . '/public/m', '/m/assets/');
    if (!is_file($root . '/public/index.html')) {
        throw new RuntimeException('public/index.html 未生成（H5 postbuild 未执行？）');
    }
    out("  H5 入口引用 {$siteAssets} 个资源");
    out("  管理端入口引用 {$manageAssets} 个资源");
    out("  企微侧边栏入口引用 {$wecomAssets} 个资源");
    out("  移动端入口引用 {$mAssets} 个资源");

    if ($skipPackage) {
        out("== 已跳过更新包生成（--skip-package） ==");
        out("发布构建完成。");
        exit(0);
    }

    out("== 生成更新包 ==");
    $packageArgs = [
        PHP_BINARY,
        $root . '/scripts/make-update-package.php',
        $version,
        '--build=' . $build,
        '--changelog=' . $changelog,
    ];
    run($packageArgs, $root, '更新包生成');

    $zipPath = $root . '/version/update/HaoTeamOMS_update_v' . $version . '_' . $build . '.zip';
    if (!is_file($zipPath)) {
        throw new RuntimeException('更新包未生成: ' . $zipPath);
    }
    validatePackage($zipPath, $version);

    $size = (int) filesize($zipPath);
    $sha = hash_file('sha256', $zipPath);
    out("");
    out("发布构建完成：");
    out("  更新包: {$zipPath}");
    out("  大小: " . round($size / 1048576, 2) . " MB");
    out("  SHA256: {$sha}");
} catch (Throwable $e) {
    fail($e->getMessage());
}

function usage(): string
{
    return <<<TXT
用法: php scripts/release-build.php <x.y.z> [--build=YYYYMMDD] [--changelog="..."] [--changelog-file=path] [--skip-install] [--skip-package]

TXT;
}

function out(string $message): void
{
    fwrite(stdoutStream(), $message . PHP_EOL);
}

function fail(string $message): never
{
    fwrite(stderrStream(), "发布构建失败: {$message}" . PHP_EOL);
    exit(1);
}

/** CLI 有 STDOUT，Web 调试时回退到 php://output */
function stdoutStream()
{
    return defined('STDOUT') ? STDOUT : fopen('php://output', 'w');
}

function stderrStream()
{
    return defined('STDERR') ? STDERR : fopen('php://output', 'w');
}

/** 删除上一版 SPA 产物；只清生成目录/文件，不触碰其它 public 资源 */
function cleanupGenerated(string $root): void
{
    $paths = [
        $root . '/public/manage/assets',
        $root . '/public/manage/index.html',
        $root . '/public/manage/index.php',
        $root . '/public/site/assets',
        $root . '/public/site/index.html',
        $root . '/public/wecom/assets',
        $root . '/public/wecom/index.html',
        $root . '/public/m/assets',
        $root . '/public/m/index.html',
        $root . '/public/index.html',
    ];
    foreach ($paths as $path) {
        if (is_dir($path)) {
            removeDirectory($path);
            out('  删除目录 ' . relative($root, $path));
        } elseif (is_file($path)) {
            @unlink($path);
            out('  删除文件 ' . relative($root, $path));
        }
    }
}

function removeDirectory(string $dir): void
{
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        if ($file->isDir()) {
            @rmdir((string) $file->getPathname());
        } else {
            @unlink((string) $file->getPathname());
        }
    }
    @rmdir($dir);
}

function relative(string $root, string $path): string
{
    return ltrim(str_replace('\\', '/', substr($path, strlen(rtrim($root, '/\\')))), '/');
}

/**
 * 校验 index.html 引用的 assets 文件都存在
 *
 * @return int 引用的资源数量
 */
function validateIndex(string $indexFile, string $publicDir, string $urlPrefix): int
{
    if (!is_file($indexFile)) {
        throw new RuntimeException('入口文件不存在: ' . $indexFile);
    }
    $html = (string) file_get_contents($indexFile);
    if (!preg_match_all('~(?:src|href)="' . preg_quote($urlPrefix, '~') . '([^"]+)"~', $html, $matches)) {
        throw new RuntimeException('入口文件没有引用任何 assets: ' . $indexFile);
    }
    $assets = array_values(array_unique($matches[1]));
    if ($assets === []) {
        throw new RuntimeException('入口文件没有引用任何 assets: ' . $indexFile);
    }
    foreach ($assets as $asset) {
        $file = $publicDir . '/assets/' . $asset;
        if (!is_file($file)) {
            throw new RuntimeException('入口引用的资源不存在: ' . $file);
        }
    }
    return count($assets);
}

/** 更新包不能包含运行时敏感文件，且 version.json 必须与目标版本一致 */
function validatePackage(string $zipPath, string $version): void
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new RuntimeException('无法打开更新包校验: ' . $zipPath);
    }
    try {
        $forbidden = [
            '.env',
            'install/install.lock',
        ];
        $prefixes = [
            'runtime/',
            'web/',
            'docs/',
            'public/_',
            'public/storage/products/',
            'public/storage/photos/',
            'public/storage/photos_tmp/',
        ];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if (in_array($name, $forbidden, true)) {
                throw new RuntimeException('更新包包含禁止文件: ' . $name);
            }
            foreach ($prefixes as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    throw new RuntimeException('更新包包含禁止目录: ' . $name);
                }
            }
            if (str_starts_with($name, 'public/storage/')) {
                $allowed = $name === 'public/storage/regions.json'
                    || $name === 'public/storage/.gitkeep'
                    || str_starts_with($name, 'public/storage/brand/')
                    || preg_match('#^public/storage/poster/[^/]*-default\.png$#i', $name) === 1;
                if (!$allowed) {
                    throw new RuntimeException('更新包包含用户上传文件: ' . $name);
                }
            }
        }
        $metaRaw = $zip->getFromName('version.json');
        $meta = is_string($metaRaw) ? json_decode($metaRaw, true) : null;
        if (!is_array($meta) || (string) ($meta['version'] ?? '') !== $version) {
            throw new RuntimeException('更新包 version.json 版本不一致');
        }
    } finally {
        $zip->close();
    }
}

/** 以数组命令执行，避免 shell 拼接；工作目录由 cwd 指定 */
function run(array $command, string $cwd, string $label): void
{
    if (!is_dir($cwd)) {
        throw new RuntimeException($label . '：工作目录不存在 ' . $cwd);
    }
    // proc_open 的数组命令不会像 shell 一样搜索 PATH，这里先解析成绝对路径
    $command[0] = resolveCommand($command[0]);
    $outFile = (string) tempnam(sys_get_temp_dir(), 'release-out-');
    $errFile = (string) tempnam(sys_get_temp_dir(), 'release-err-');
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $outFile, 'w'],
        2 => ['file', $errFile, 'w'],
    ];
    $proc = proc_open($command, $descriptors, $pipes, $cwd);
    if (!is_resource($proc)) {
        @unlink($outFile);
        @unlink($errFile);
        throw new RuntimeException($label . '：无法启动进程');
    }
    fclose($pipes[0]);
    $code = proc_close($proc);
    $out = (string) @file_get_contents($outFile);
    $err = (string) @file_get_contents($errFile);
    @unlink($outFile);
    @unlink($errFile);
    if ($out !== '') {
        fwrite(stdoutStream(), $out);
    }
    if ($err !== '') {
        fwrite(stderrStream(), $err);
    }
    if ($code !== 0) {
        throw new RuntimeException($label . '失败（exit ' . $code . '）');
    }
}

/** 将命令名解析为绝对路径（兼容 CLI PATH 与常见 Homebrew/local bin） */
function resolveCommand(string $name): string
{
    if (str_contains($name, '/') || str_starts_with($name, '\\')) {
        return $name;
    }
    $dirs = array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH')));
    $home = (string) getenv('HOME');
    foreach (['/usr/local/bin', '/opt/homebrew/bin', '/usr/bin', '/bin', $home . '/.local/bin'] as $dir) {
        if ($dir !== '') {
            $dirs[] = $dir;
        }
    }
    foreach (array_unique($dirs) as $dir) {
        $path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
        if (is_file($path) && is_executable($path)) {
            return $path;
        }
    }
    throw new RuntimeException('找不到可执行命令：' . $name . '（请检查 PATH）');
}
