<?php
declare(strict_types=1);

/**
 * 生成在线更新全量包 + manifest.json
 *
 * 用法（项目根目录）：
 *   php scripts/make-update-package.php 1.1.0 --build=20261201 --changelog="本次更新内容"
 *
 * 产物：
 *   version/update/HaoTeamOMS_update_v1.1.0_20261201.zip
 *   version/manifest.json
 *
 * 规则与 jtiot 一致：全量运行时包，不含 .env / runtime / 用户上传图片 / web 源码。
 */

$root = dirname(__DIR__);
$args = array_slice($argv ?? [], 1);
$version = '';
$build = date('Ymd');
$changelog = '';
$changelogFile = '';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--build=')) {
        $build = preg_replace('/[^0-9]/', '', substr($arg, 8)) ?: date('Ymd');
    } elseif (str_starts_with($arg, '--changelog-file=')) {
        $changelogFile = substr($arg, 17);
    } elseif (str_starts_with($arg, '--changelog=')) {
        $changelog = substr($arg, 12);
    } elseif ($version === '' && !str_starts_with($arg, '--')) {
        $version = ltrim(trim($arg), 'vV');
    }
}
if ($changelogFile !== '') {
    if (!is_file($changelogFile)) {
        fwrite(STDERR, "更新日志文件不存在: {$changelogFile}\n");
        exit(1);
    }
    $changelog = trim((string) file_get_contents($changelogFile));
}
if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
    fwrite(STDERR, "用法: php scripts/make-update-package.php <x.y.z> [--build=YYYYMMDD] [--changelog=\"...\"] [--changelog-file=path]\n");
    exit(1);
}
$changelog = $changelog !== '' ? $changelog : "版本 {$version} 更新";

$versionDir = $root . '/version';
@mkdir($versionDir, 0755, true);
// 更新包统一放子目录，manifest 仍在 version/ 根（按类型分类后保持整洁）
$zipDir = $versionDir . '/update';
@mkdir($zipDir, 0755, true);
// 防止自检/调试临时脚本被打进公开更新包
$tempScripts = glob($root . '/public/_*') ?: [];
if ($tempScripts !== []) {
    fwrite(STDERR, "public 下存在临时脚本，请先删除再打包：\n  " . implode("\n  ", $tempScripts) . "\n");
    exit(1);
}
$zipName = "HaoTeamOMS_update_v{$version}_{$build}.zip";
$zipPath = $zipDir . '/' . $zipName;
$stage = rtrim(sys_get_temp_dir(), '/\\') . '/haoteam_update_' . $version . '_' . getmypid();
rrmdir($stage);
@mkdir($stage, 0755, true);

/** 复制运行时目录，跳过受保护路径 */
$copyTree = static function (string $src, string $dst, string $prefix = '') use (&$copyTree): void {
    if (!is_dir($src)) {
        return;
    }
    if (!is_dir($dst) && !@mkdir($dst, 0755, true)) {
        throw new RuntimeException('目录创建失败: ' . $dst);
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $file) {
        $rel = str_replace('\\', '/', substr((string) $file->getPathname(), strlen(rtrim($src, '/\\')) + 1));
        $fullRel = ltrim($prefix . '/' . $rel, '/');
        if (skipPath($fullRel)) {
            continue;
        }
        $target = $dst . '/' . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if ($file->isDir()) {
            if (!is_dir($target) && !@mkdir($target, 0755, true)) {
                throw new RuntimeException('目录创建失败: ' . $fullRel);
            }
            continue;
        }
        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
            throw new RuntimeException('目录创建失败: ' . dirname($fullRel));
        }
        if (!@copy((string) $file->getPathname(), $target)) {
            throw new RuntimeException('文件复制失败: ' . $fullRel);
        }
    }
};

$skipTop = ['runtime', 'web', 'docs', 'version', 'gui-test-screenshots', '.git', 'node_modules', '.zcode'];
$protected = [
    '.env', 'install/install.lock',
    'public/storage/products', 'public/storage/photos', 'public/storage/photos_tmp',
];

function skipPath(string $rel): bool
{
    global $skipTop, $protected;
    $top = strtolower(explode('/', $rel)[0] ?? '');
    if (in_array($top, $skipTop, true)) {
        return true;
    }
    foreach ($protected as $p) {
        if ($rel === $p || str_starts_with($rel, $p . '/')) {
            return true;
        }
    }
    // 只打包系统内置 storage 资源，用户上传的 editor/poster/photos 一律排除
    if (str_starts_with($rel, 'public/storage/')) {
        if ($rel === 'public/storage/regions.json' || $rel === 'public/storage/.gitkeep') {
            return false;
        }
        if (str_starts_with($rel, 'public/storage/brand/')) {
            return false;
        }
        if (preg_match('#^public/storage/poster/[^/]*-default\.png$#i', $rel)) {
            return false;
        }
        return true;
    }
    return false;
}

try {
    foreach (['app', 'config', 'extend', 'install', 'route', 'vendor', 'public', 'database'] as $dir) {
        $copyTree($root . '/' . $dir, $stage . '/' . $dir, $dir);
    }
    foreach (['think', 'composer.json', 'composer.lock'] as $file) {
        if (is_file($root . '/' . $file)) {
            @copy($root . '/' . $file, $stage . '/' . $file);
        }
    }

    // 目标版本
    $meta = [
        'version'        => $version,
        'build'          => $build,
        'channel'        => 'stable',
        'product'        => 'HaoTeamOMS',
        'applied_at'     => '',
        'applied_method' => 'package',
    ];
    file_put_contents(
        $stage . '/version.json',
        json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL
    );

    // 更新日志：把历史一起放进包里，升级后并入本地 history
    $manifestFile = $versionDir . '/manifest.json';
    $manifest = is_file($manifestFile) ? (json_decode((string) file_get_contents($manifestFile), true) ?: []) : [];
    $history = [];
    if (is_array($manifest['latest'] ?? null) && !empty($manifest['latest']['version'])) {
        $history[] = $manifest['latest'];
    }
    foreach ((array) ($manifest['history'] ?? []) as $h) {
        if (is_array($h) && !empty($h['version'])) {
            $history[] = $h;
        }
    }
    $seen = [];
    $history = array_values(array_filter($history, static function ($h) use (&$seen, $version): bool {
        $v = (string) ($h['version'] ?? '');
        // 同版本重新打包时不要把上一版 manifest 里的同版本记录再并入历史
        if ($v === '' || $v === $version || isset($seen[$v])) return false;
        $seen[$v] = true;
        return true;
    }));
    $release = [
        'version'     => $version,
        'build'       => $build,
        'channel'     => 'stable',
        'changelog'   => $changelog,
        'released_at' => date('Y-m-d H:i:s'),
    ];
    $packageHistory = array_merge([$release], $history);
    file_put_contents(
        $stage . '/changelog.json',
        json_encode($packageHistory, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL
    );

    // 打包
    if (is_file($zipPath)) {
        @unlink($zipPath);
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('无法创建 ' . $zipPath);
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($it as $file) {
        $path = (string) $file->getPathname();
        $rel = str_replace('\\', '/', substr($path, strlen($stage) + 1));
        $zip->addFile($path, $rel);
    }
    $zip->close();

    $sha = hash_file('sha256', $zipPath);
    $size = (int) filesize($zipPath);
    $latest = $release + [
        'file'   => $zipName,
        'size'   => $size,
        'sha256' => $sha,
    ];
    $newManifest = [
        'latest'  => $latest,
        'history' => $history,
    ];
    file_put_contents(
        $manifestFile,
        json_encode($newManifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL
    );

    // 同步仓库根的 version.json：打包即代表本机已是该版本，
    // 否则站点「关于系统」与后台显示的版本会一直停在上一版。
    $rootMeta = [
        'version'        => $version,
        'build'          => $build,
        'channel'        => (string) ($release['channel'] ?? 'stable'),
        'product'        => 'HaoTeamOMS',
        'applied_at'     => '',
        'applied_method' => 'package',
    ];
    file_put_contents(
        $root . '/version.json',
        json_encode($rootMeta, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL
    );

    fwrite(STDOUT, "已生成:\n  {$zipPath}\n  {$manifestFile}\n");
    fwrite(STDOUT, "版本: {$version} ({$build})\n大小: " . round($size / 1048576, 2) . " MB\nSHA256: {$sha}\n");
    fwrite(STDOUT, "请把 zip 与 manifest.json 一起上传到更新源目录。\n");
} catch (Throwable $e) {
    fwrite(STDERR, '打包失败: ' . $e->getMessage() . PHP_EOL);
    exit(1);
} finally {
    rrmdir($stage);
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() ? @rmdir((string) $f->getPathname()) : @unlink((string) $f->getPathname());
    }
    @rmdir($dir);
}
