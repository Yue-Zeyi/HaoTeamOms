<?php
// +----------------------------------------------------------------------
// | 应用设置
// +----------------------------------------------------------------------

/**
 * 版本信息唯一事实源：项目根目录 version.json
 * 这里只做兼容映射，不再手工维护 app_version / app_release。
 */
$versionMeta = [];
$versionFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'version.json';
if (is_file($versionFile)) {
    $decoded = json_decode((string) file_get_contents($versionFile), true);
    if (is_array($decoded)) {
        $versionMeta = $decoded;
    }
}

return [
    // 应用的命名空间
    'app_namespace'    => '',
    // 是否启用路由
    'with_route'       => true,
    // 默认应用
    'default_app'      => 'index',
    // 默认时区
    'default_timezone' => 'Asia/Shanghai',

    /**
     * 系统版本（兼容旧代码读取 config('app.app_version')）
     * 真实来源：项目根目录 version.json
     */
    'app_version'      => (string) ($versionMeta['version'] ?? '1.0.0'),
    'app_release'      => (string) ($versionMeta['build'] ?? ''),

    // 应用映射（自动多应用模式有效）
    'app_map'          => [],
    // 域名绑定（自动多应用模式有效）
    'domain_bind'      => [],
    // 禁止URL访问的应用列表（自动多应用模式有效）
    'deny_app_list'    => [],

    // 异常页面的模板文件
    'exception_tmpl'   => app()->getThinkPath() . 'tpl/think_exception.tpl',

    // 错误显示信息,非调试模式有效
    'error_message'    => '页面错误！请稍后再试～',
    // 显示错误信息
    'show_error_msg'   => false,
];
