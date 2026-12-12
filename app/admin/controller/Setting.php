<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\Rbac;
use think\facade\Db;
use think\Request;

/**
 * 系统设置（KV）
 * 展示类配置键白名单：新增展示项先在此登记（AGENTS.md 品牌可配置原则）
 */
class Setting extends BaseController
{
    /** 允许后台写入的配置键 */
    public const ALLOW_KEYS = [
        'apizes_config',
        'express_subscribe_config',
        'ai_config',
        'address_parse_config',
        'pay_config',
        'wechat_config',
        'wecom_config',
        'site_url',
        'site_name',
        'site_logo',
        'site_contact',
        'site_service_qr',
        'h5_notice',
        'h5_footer',
        'h5_banner',
        'h5_slogan',
        // ICP 备案号（登录页与后台页脚展示，点击跳转工信部备案系统）
        'site_icp',
        // 材料示例图：三照为系统统一配置；自定义照片配的是系统默认（产品可单独覆盖）
        'photo_demo',
        'order_limit_rules',
        'order_query_config',
        'sms_config',
        'login_protect',
        'auth_config',
        'storage_config',
    ];

    /** 敏感字段路径：返回前端时统一打码，保存时留空/保留掩码表示不修改 */
    private const SECRET_PATHS = [
        'apizes_config' => [
            ['secret_key'],
        ],
        'express_subscribe_config' => [
            ['app_secret'],
        ],
        'ai_config' => [
            ['api_key'],
        ],
        'address_parse_config' => [
            ['baidu_secret_key'],
        ],
        'pay_config' => [
            ['alipay', 'private_key'],
            ['wxpay', 'api_key'],
            ['wxpay', 'api_v3_key'],
            ['wxpay', 'private_key'],
            ['wxpay', 'app_secret'],
            ['epay', 'key'],
            ['epay', 'private_key'],
        ],
        'wechat_config' => [
            ['app_secret'],
        ],
        'wecom_config' => [
            ['app_secret'],
            ['callback_token'],
            ['encoding_aes_key'],
        ],
        'login_protect' => [
            ['providers', 'geetest', 'captcha_key'],
            ['providers', 'aliyun', 'access_key_secret'],
            ['providers', 'tencent', 'app_secret_key'],
            ['providers', 'tencent', 'secret_key'],
        ],
    ];

    /** 掩码固定值：前端回传该值视为不修改 */
    private const SECRET_MASK = '********';

    /**
     * 配置键 → 所需权限点
     *
     * setting.write 是旧版总权限，Rbac::of() 会展开为全部 setting.*，因此旧账号不受影响；
     * 新账号可以只分配某个细分权限，例如只允许改支付配置。
     */
    private static function permissionsForKey(string $key): array
    {
        if ($key === 'pay_config') return ['setting.pay'];
        if ($key === 'wechat_config') return ['setting.wechat'];
        if ($key === 'wecom_config') return ['setting.wecom'];
        if ($key === 'storage_config') return ['setting.storage'];
        if ($key === 'login_protect') return ['setting.security'];
        if ($key === 'auth_config') return ['setting.security'];
        if ($key === 'sms_config') return ['setting.api', 'setting.security'];
        if ($key === 'order_limit_rules') return ['setting.risk'];
        if ($key === 'order_query_config') return ['setting.security'];
        if (in_array($key, ['apizes_config', 'express_subscribe_config', 'ai_config', 'address_parse_config'], true)) {
            return ['setting.api'];
        }
        return ['setting.site'];
    }

    /** GET /admin/setting/all */
    public function all(Request $request)
    {
        $adminId = (int) $request->adminId;
        $allVisible = Rbac::canAny($adminId, ['setting.view', 'setting.write']);
        $keys = $allVisible
            ? self::ALLOW_KEYS
            : array_values(array_filter(
                self::ALLOW_KEYS,
                fn (string $key): bool => Rbac::canAny($adminId, self::permissionsForKey($key))
            ));
        if ($keys === [] && !Rbac::canAny($adminId, [
            'system.info', 'system.update', 'notify.admin', 'setting.cleanup',
        ])) {
            return json_fail(403, '没有该操作权限，请联系管理员开通');
        }
        $rows  = $keys === [] ? [] : Db::name('settings')->whereIn('s_key', $keys)->column('s_value', 's_key');
        $config = [];
        foreach ($keys as $key) {
            $stored  = isset($rows[$key]) ? (json_decode($rows[$key], true) ?? '') : null;
            $default = $this->defaultOf($key);
            // 数组类配置与默认值深度合并，保证新增子键有默认值
            if (is_array($default)) {
                $config[$key] = is_array($stored) ? array_replace_recursive($default, $stored) : $default;
                // 存储凭证里的 secret 字段必须脱敏返回，且标记「已配置」供前端提示
                if ($key === 'storage_config') {
                    $config[$key] = $this->maskStorageConfig($config[$key]);
                }
            } else {
                $config[$key] = $stored ?? $default;
            }
            if ($key === 'site_url' && is_string($config[$key])) {
                $config[$key] = \app\service\SettingService::siteRoot($config[$key]);
            }
            if (isset(self::SECRET_PATHS[$key]) && is_array($config[$key])) {
                $config[$key] = $this->maskSecrets($key, $config[$key]);
            }
        }
        return json_ok($config);
    }

    /**
     * GET /admin/setting/brand  品牌展示信息（免登录）
     * 登录页、navbar、footer 用；只暴露展示类字段
     */
    public function brand()
    {
        $keys = ['site_name', 'site_logo', 'site_url', 'h5_footer', 'site_icp'];
        $rows = Db::name('settings')->whereIn('s_key', $keys)->column('s_value', 's_key');
        $out = [];
        foreach ($keys as $k) {
            $raw = $rows[$k] ?? null;
            $out[$k] = $raw === null ? '' : (json_decode($raw, true) ?? '');
        }
        if (is_string($out['site_url'])) {
            $out['site_url'] = \app\service\SettingService::siteRoot($out['site_url']);
        }
        return json_ok($out);
    }

    /**
     * GET /admin/setting/riskMeta  风控规则元数据
     *
     * 维度 / 时间窗单位 / 订单状态 / 支付口径 / 动作，全部由后端常量提供，
     * 前端下拉直接渲染 —— 新增维度或动作只改这四处常量，前端零改动。
     */
    public function riskMeta()
    {
        $statuses = [];
        foreach (\app\service\risk\Rule::STATUS_LABELS as $code => $label) {
            $statuses[] = [
                'value'     => $code,
                'label'     => $label,
                // 标记默认参与计数的状态，前端可据此高亮「默认口径」
                'isDefault' => in_array($code, \app\service\risk\Rule::DEFAULT_COUNT_STATUS, true),
            ];
        }

        $pays = [];
        foreach (\app\service\risk\Rule::PAY_MODES as $code => $label) {
            $pays[] = ['value' => $code, 'label' => $label];
        }

        $actions = [];
        foreach (\app\service\risk\Rule::ACTIONS as $code => $meta) {
            $actions[] = ['value' => $code, 'label' => $meta['label'], 'hint' => $meta['hint']];
        }

        return json_ok([
            'dimensions'  => \app\service\risk\Dimension::options(),
            'secondary'   => \app\service\risk\Dimension::secondaryOptions(),
            'windows'     => \app\service\risk\Window::options(),
            'statuses'    => $statuses,
            'payModes'    => $pays,
            'actions'     => $actions,
            'matches'     => [
                ['value' => 'any', 'label' => '任一命中即触发'],
                ['value' => 'all', 'label' => '全部命中才触发'],
            ],
            'defaultCountStatus' => \app\service\risk\Rule::DEFAULT_COUNT_STATUS,
        ]);
    }

    /**
     * GET /admin/setting/captchaSchema  人机验证厂商元数据
     *
     * 后台「安全防护」下拉与各厂商表单都由这里生成：
     * 新增厂商只写适配器 + 在 Manager::PROVIDERS 登记，前端零改动。
     */
    public function captchaSchema()
    {
        return json_ok([
            'options' => \app\service\captcha\Manager::options(),
            'schemas' => \app\service\captcha\Manager::schemas(),
            'current' => (string) (\app\service\captcha\Manager::config()['captcha_provider'] ?? 'pow'),
        ]);
    }

    /**
     * GET /admin/setting/storageSchema  存储驱动元数据
     *
     * 后台「存储配置」的下拉与各厂商表单都由这里生成，
     * 新增驱动只写适配器 + 在 Manager::PROVIDERS 登记，前端零改动。
     */
    public function storageSchema()
    {
        return json_ok([
            'options' => \app\service\storage\Manager::options(),
            'schemas' => \app\service\storage\Manager::schemas(),
            'current' => (string) (\app\service\storage\Manager::config()['driver'] ?? 'local'),
        ]);
    }

    /** POST /admin/setting/save  body: {key1: value1, ...} */
    public function save(Request $request)
    {
        $data = $request->post();
        if (!is_array($data) || $data === []) {
            return json_fail(422, '没有需要保存的配置');
        }

        /**
         * 先全量校验/规整，再统一落库。
         *
         * 旧实现边校验边写：如果 site_name 合法、后面的 pay_config 非法，
         * 会先保存 site_name 再返回 422，前端看到失败但配置已被部分修改。
         */
        $normalized = [];
        foreach ($data as $key => $value) {
            if (!in_array($key, self::ALLOW_KEYS, true)) {
                return json_fail(422, "不允许的配置键: {$key}");
            }
            if (!Rbac::canAny((int) $request->adminId, self::permissionsForKey($key))) {
                return json_fail(403, '没有权限修改该设置项');
            }
            if (in_array($key, ['order_limit_rules', 'order_query_config', 'apizes_config', 'express_subscribe_config', 'ai_config', 'address_parse_config', 'pay_config', 'wechat_config', 'wecom_config', 'sms_config', 'login_protect', 'auth_config', 'storage_config'], true) && !is_array($value)) {
                return json_fail(422, "{$key} 必须为对象");
            }
            // 敏感字段：空值或固定掩码「********」一律视为不修改
            if (isset(self::SECRET_PATHS[$key])) {
                $existingRaw = Db::name('settings')->where('s_key', $key)->value('s_value');
                $existing = is_string($existingRaw)
                    ? (json_decode($existingRaw, true) ?: [])
                    : (is_array($existingRaw) ? $existingRaw : []);
                $value = $this->mergeSecrets($key, $value, $existing);
            }
            // 存储凭证：secret 字段传空表示「不修改」，用库里旧值合并
            if ($key === 'storage_config') {
                $value = $this->mergeStorageSecrets($value);
            }
            if ($key === 'address_parse_config') {
                $value = [
                    'enabled' => !empty($value['enabled']),
                    'mode' => ($value['mode'] ?? '') === 'baidu_first' ? 'baidu_first' : 'rule_first',
                    'baidu_api_key' => trim((string) ($value['baidu_api_key'] ?? '')),
                    'baidu_secret_key' => trim((string) ($value['baidu_secret_key'] ?? '')),
                    'timeout' => max(2, min(15, (int) ($value['timeout'] ?? 5))),
                    'daily_limit' => max(0, min(1000000, (int) ($value['daily_limit'] ?? 0))),
                    'fallback_rules' => !empty($value['fallback_rules']),
                ];
                if ($value['enabled'] && ($value['baidu_api_key'] === '' || $value['baidu_secret_key'] === '')) {
                    return json_fail(422, '启用地址智能识别时必须填写百度 API Key 和 Secret Key');
                }
            }
            if ($key === 'apizes_config') {
                if (!empty($value['enabled'])) {
                    foreach (['base_url', 'uid', 'secret_key'] as $f) {
                        if (empty($value[$f])) {
                            return json_fail(422, "启用 ApiZes 时必须填写 {$f}");
                        }
                    }
                }
                // 过滤未知键，避免误存
                $value = array_intersect_key($value, array_flip(['enabled', 'base_url', 'uid', 'secret_key', 'sign_type', 'timeout']));
            }
            if ($key === 'express_subscribe_config') {
                $value = [
                    'enabled'     => !empty($value['enabled']),
                    'app_id'      => trim((string) ($value['app_id'] ?? '')),
                    'app_secret'  => trim((string) ($value['app_secret'] ?? '')),
                    'base_url'    => rtrim(trim((string) ($value['base_url'] ?? 'https://api.jumdata.com')), '/'),
                    'mobile_mode' => ($value['mobile_mode'] ?? 'last4') === 'full' ? 'full' : 'last4',
                ];
                if ($value['base_url'] === '') {
                    $value['base_url'] = 'https://api.jumdata.com';
                }
                if (!preg_match('#^https?://[^\s/]+#i', $value['base_url'])) {
                    return json_fail(422, '物流订阅接口地址必须是 http/https URL');
                }
                if ($value['enabled'] && ($value['app_id'] === '' || $value['app_secret'] === '')) {
                    return json_fail(422, '启用物流订阅时必须填写 appId 和 appSecret');
                }
            }
            if ($key === 'ai_config') {
                if (!empty($value['enabled'])) {
                    foreach (['base_url', 'api_key', 'model'] as $f) {
                        if (empty($value[$f])) {
                            return json_fail(422, "启用 AI 接口时必须填写 {$f}");
                        }
                    }
                }
                $value = array_intersect_key($value, array_flip([
                    'enabled', 'base_url', 'api_key', 'model', 'format', 'timeout',
                    'reasoning_mode', 'max_tokens',
                    'h5_enabled', 'h5_greeting', 'h5_daily_limit', 'h5_ip_daily_limit',
                    'h5_max_turns', 'h5_max_products',
                ]));
                $value['format'] = ($value['format'] ?? 'chat') === 'responses' ? 'responses' : 'chat';
                $value['timeout'] = min(120, max(5, (int) ($value['timeout'] ?? 30)));
                $reasoningMode = (string) ($value['reasoning_mode'] ?? 'auto');
                $value['reasoning_mode'] = in_array($reasoningMode, ['auto', 'standard', 'reasoning'], true)
                    ? $reasoningMode
                    : 'auto';
                $value['max_tokens'] = max(0, min(128000, (int) ($value['max_tokens'] ?? 0)));
                if ($value['reasoning_mode'] === 'reasoning' && $value['max_tokens'] > 0 && $value['max_tokens'] < 1500) {
                    return json_fail(422, '推理模型的最大输出 tokens 建议不低于 1500');
                }
                $value['h5_enabled'] = !empty($value['h5_enabled']);
                $value['h5_greeting'] = mb_substr(trim((string) ($value['h5_greeting'] ?? '')), 0, 200);
                $value['h5_daily_limit'] = max(1, min(5000, (int) ($value['h5_daily_limit'] ?? 200)));
                $value['h5_ip_daily_limit'] = max(1, min(500, (int) ($value['h5_ip_daily_limit'] ?? 30)));
                $value['h5_max_turns'] = max(2, min(20, (int) ($value['h5_max_turns'] ?? 10)));
                $value['h5_max_products'] = max(1, min(5, (int) ($value['h5_max_products'] ?? 3)));
            }
            if ($key === 'wecom_config') {
                $value = [
                    'enabled'                => !empty($value['enabled']),
                    'corp_id'                => trim((string) ($value['corp_id'] ?? '')),
                    'agent_id'               => trim((string) ($value['agent_id'] ?? '')),
                    'app_secret'             => trim((string) ($value['app_secret'] ?? '')),
                    'callback_token'         => trim((string) ($value['callback_token'] ?? '')),
                    'encoding_aes_key'       => trim((string) ($value['encoding_aes_key'] ?? '')),
                    'trusted_domain'         => trim((string) ($value['trusted_domain'] ?? '')),
                    'oauth_enabled'          => !empty($value['oauth_enabled']),
                    'app_message_enabled'    => !empty($value['app_message_enabled']),
                    'contact_enabled'        => !empty($value['contact_enabled']),
                    'force_service_qr'       => !empty($value['force_service_qr']),
                    'sidebar_enabled'        => !empty($value['sidebar_enabled']),
                    'auto_link_enabled'      => !empty($value['auto_link_enabled']),
                    'attribution_mode'       => in_array(($value['attribution_mode'] ?? ''), ['combined', 'split'], true)
                        ? (string) $value['attribution_mode'] : 'combined',
                    'tag_sync_enabled'       => !empty($value['tag_sync_enabled']),
                    'message_retention_days' => max(7, min(730, (int) ($value['message_retention_days'] ?? 180))),
                ];
                if ($value['enabled']) {
                    foreach ([
                        'corp_id'     => '企业 ID（CorpID）',
                        'agent_id'    => '应用 AgentID',
                        'app_secret'  => '应用 Secret',
                    ] as $f => $label) {
                        if ($value[$f] === '') {
                            return json_fail(422, "启用企业微信时必须填写{$label}");
                        }
                    }
                }
                if ($value['callback_token'] !== '' || $value['encoding_aes_key'] !== '') {
                    if ($value['callback_token'] === '' || $value['encoding_aes_key'] === '') {
                        return json_fail(422, '回调 Token 与 EncodingAESKey 必须同时填写');
                    }
                    if (strlen($value['encoding_aes_key']) !== 43) {
                        return json_fail(422, 'EncodingAESKey 必须是 43 位字符串');
                    }
                }
                if ($value['trusted_domain'] !== '') {
                    $host = preg_replace('#^https?://#i', '', $value['trusted_domain']);
                    $host = rtrim((string) $host, '/');
                    if ($host === '' || !preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $host)) {
                        return json_fail(422, '可信域名格式不正确（例如 oms.example.com）');
                    }
                    $value['trusted_domain'] = $host;
                }
            }
            if ($key === 'pay_config') {
                try {
                    $value = $this->normalizePayConfig($value);
                } catch (\InvalidArgumentException $e) {
                    return json_fail(422, $e->getMessage());
                }
            }
            if ($key === 'order_limit_rules') {
                try {
                    $value = $this->normalizeRiskRules($value);
                } catch (\InvalidArgumentException $e) {
                    return json_fail(422, $e->getMessage());
                }
            }
            if ($key === 'sms_config') {
                $value = array_intersect_key($value, array_flip([
                    'provider', 'sign_name', 'template_code', 'code_length', 'expire_seconds', 'daily_limit',
                    'ip_daily_limit', 'daily_total_limit',
                ]));
            }
            if ($key === 'order_query_config') {
                $days = (int) ($value['token_days'] ?? 30);
                $value = [
                    'enabled'    => !empty($value['enabled']),
                    'token_days' => $days >= 1 && $days <= 365 ? $days : 30,
                ];
            }
            if ($key === 'site_url' && is_string($value)) {
                $value = \app\service\SettingService::siteRoot($value);
            }
            $normalized[$key] = $value;
        }

        foreach ($normalized as $key => $value) {
            // 保存前先取旧值，用于换图后的孤儿文件清理
            $oldRaw = Db::name('settings')->where('s_key', $key)->value('s_value');

            // 存库统一 JSON 编码，REPLACE INTO 按 s_key 唯一键 upsert
            Db::name('settings')->replace(true)->insert([
                's_key'   => $key,
                's_value' => json_encode($value, JSON_UNESCAPED_UNICODE),
            ]);

            /**
             * 图片类配置换图后清理旧文件（logo / 客服二维码 / 海报底图）
             *
             * 用「提取所有 URL 后求差集」的方式，不依赖具体字段结构——
             * poster_config 是嵌套对象，逐个字段比对容易漏。
             * 新值里仍存在的 URL 会被 referenced() 拦住，不会误删。
             */
            if (in_array($key, ['site_logo', 'site_service_qr', 'poster_config'], true) && $oldRaw !== null) {
                self::gcSettingImageChange($key, $oldRaw, $value);
            }
        }
        \app\service\SettingService::flush();
        if (isset($normalized['wecom_config'])) {
            // 换了应用/密钥后旧 token 立即失效
            \app\service\wecom\Token::flush();
        }

        // 审计：记录改了哪些配置键（值已在中间件层脱敏，这里只记键名）
        \app\service\AuditLog::write($request, 'setting.save', '修改系统配置', [
            'keys' => array_keys($data),
        ], ['category' => 'setting', 'target_type' => 'setting']);

        return json_ok();
    }

    /**
     * POST /admin/setting/testApizes 测试 ApiZes 连通性（查余额，免费接口）
     */
    public function testApizes()
    {
        try {
            $client = \app\service\SettingService::apiZes('setting_test', 0, (string) request()->adminName);
            $res = $client->balance();
            return json_ok([
                'ok'      => true,
                'balance' => $res['balance'],
                'msg'     => '连接正常，当前积分余额：' . $res['balance'],
            ]);
        } catch (\Throwable $e) {
            return json_ok(['ok' => false, 'msg' => $e->getMessage()]);
        }
    }

    /**
     * POST /admin/setting/secret 查看敏感配置明文
     *
     * 列表接口一律返回掩码，只有主动点「查看」时才按白名单路径换取明文。
     * 必须同时校验设置写权限并写审计，避免密钥被静默读取。
     *
     * body: { key: 'apizes_config', path: ['secret_key'] }
     */
    public function secret(Request $request)
    {
        $key = trim((string) $request->post('key', ''));
        $path = $request->post('path', []);
        if (is_string($path)) {
            $path = array_values(array_filter(explode('.', $path), static fn ($p) => $p !== ''));
        }
        if (!is_array($path) || $path === []) {
            return json_fail(422, '缺少字段路径');
        }
        $path = array_map(static fn ($p) => (string) $p, $path);

        if (!isset(self::SECRET_PATHS[$key])) {
            return json_fail(422, '该配置项不支持查看密钥');
        }
        $allowed = false;
        foreach (self::SECRET_PATHS[$key] as $candidate) {
            if ($candidate === $path) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            return json_fail(422, '该字段不支持查看');
        }
        if (!Rbac::canAny((int) $request->adminId, self::permissionsForKey($key))) {
            return json_fail(403, '没有权限查看该设置项密钥');
        }

        $raw = Db::name('settings')->where('s_key', $key)->value('s_value');
        $cfg = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        $value = $this->getPath($cfg, $path);
        $value = is_string($value) ? $value : '';

        \app\service\AuditLog::write($request, 'setting.secret_view', '查看敏感配置密钥', [
            'key'  => $key,
            'path' => implode('.', $path),
        ], ['category' => 'setting', 'target_type' => 'setting', 'level' => 2]);

        return json_ok(['value' => $value, 'set' => $value !== '']);
    }

    /**
     * 支付配置结构规整
     *
     * 结构：
     *   gateways  = { alipay: ''|'alipay'|'epay', wxpay: ''|'wxpay'|'epay' }   支付方式→网关
     *   alipay    = { 凭证..., methods: {wap:true,...} }                       官方支付宝凭证+能力
     *   wxpay     = { 凭证..., methods: {...} }                                官方微信凭证+能力
     *   epay      = { 凭证... }                                                易支付凭证（无能力勾选）
     *
     * 通道 enabled 由 gateways 反推，不再接受前端传值。
     */
    /** POST /admin/setting/testAddress 测试地址识别（使用已保存的配置） */
    public function testAddress(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.api')) {
            return $deny;
        }
        $text = trim((string) $request->post('text', ''));
        if ($text === '') {
            $text = '张三 13800138000 湖南省长沙市岳麓区麓谷街道xx小区1栋101';
        }
        try {
            $result = \app\service\address\Parser::parse($text);
        } catch (\Throwable $e) {
            return json_fail(422, $e->getMessage());
        }
        return json_ok([
            'ok' => true,
            'result' => $result,
            'baidu_used_today' => \app\service\address\Baidu::usedToday(),
        ]);
    }

    private function normalizePayConfig(array $in): array
    {
        $allowed = [
            'alipay' => ['app_id', 'private_key', 'public_key', 'gateway', 'methods'],
            'wxpay'  => [
                'version', 'app_id', 'mch_id', 'api_key', 'api_v3_key',
                'serial_no', 'private_key', 'platform_public_key', 'methods',
                'app_secret',
            ],
            'epay'   => [
                'version', 'api_base', 'gateway', 'pid', 'key',
                'private_key', 'platform_public_key', 'sub_appid',
            ],
        ];

        // ---- 1. 网关选择 ----
        $gateways = [];
        foreach (array_keys(\app\service\pay\PayCapabilities::CHANNELS) as $pm) {
            $g = (string) ($in['gateways'][$pm] ?? '');
            if ($g === 'off') {
                $g = '';
            }
            // 校验：官方通道只能服务同名支付方式，易支付两者都行
            if ($g !== '' && !in_array($g, ['alipay', 'wxpay', 'epay'], true)) {
                $g = '';
            }
            if ($g !== 'epay' && $g !== '' && $g !== $pm) {
                $g = '';
            }
            $gateways[$pm] = $g;
        }
        $timeout = (int) ($in['order_timeout_minutes'] ?? 15);
        $out = [
            'gateways' => $gateways,
            'order_timeout_minutes' => $timeout >= 1 && $timeout <= 1440 ? $timeout : 15,
        ];

        // ---- 2. 各通道凭证 + 能力 ----
        foreach ($allowed as $provider => $keys) {
            $src = is_array($in[$provider] ?? null) ? $in[$provider] : [];
            $row = [];
            foreach ($keys as $k) {
                if ($k === 'methods') {
                    // 只有官方通道需要能力勾选；易支付不保存
                    if ($provider === 'epay') {
                        continue;
                    }
                    $supported = array_keys(\app\service\pay\PayCapabilities::PROVIDER_SCENES[$provider] ?? []);
                    $picked = is_array($src['methods'] ?? null) ? $src['methods'] : [];
                    $m = [];
                    foreach ($picked as $scene => $on) {
                        if (!in_array($scene, $supported, true)) {
                            continue;
                        }
                        $m[$scene] = (bool) $on;
                    }
                    $row['methods'] = $m;
                    continue;
                }
                if (!array_key_exists($k, $src)) {
                    continue;
                }
                $v = $src[$k];
                $row[$k] = is_bool($v) ? $v : (is_string($v) ? trim($v) : $v);
            }

            $row = array_replace($this->defaultPayChannel($provider), $row);
            // enabled 由网关推导
            $row['enabled'] = in_array($provider, $gateways, true);

            // 被使用的通道校验必填
            if ($row['enabled']) {
                $missing = $this->missingPayFields($provider, $row);
                if ($missing !== []) {
                    throw new \InvalidArgumentException(
                        (\app\service\pay\PayCapabilities::PROVIDER_LABELS[$provider] ?? $provider)
                        . ' 正在使用中，需填写：' . implode('、', $missing)
                    );
                }
                // 官方通道至少要勾一个能力（易支付不需要）
                if ($provider !== 'epay' && empty(array_filter($row['methods'] ?? []))) {
                    throw new \InvalidArgumentException(
                        (\app\service\pay\PayCapabilities::PROVIDER_LABELS[$provider] ?? $provider)
                        . ' 正在使用中，请至少勾选一个支付能力'
                    );
                }
            }
            $out[$provider] = $row;
        }

        return $out;
    }

    /** 通道默认结构 */
    private function defaultPayChannel(string $channel): array
    {
        $defaults = $this->defaultOf('pay_config');
        return (array) ($defaults[$channel] ?? []);
    }

    /**
     * 启用通道时必填字段
     * 按版本区分：易支付 V2 需私钥+平台公钥，V1 只需 key；微信 V3 需 V3 密钥与私钥
     */
    private function missingPayFields(string $channel, array $row): array
    {
        $labels = [
            'app_id' => 'APPID', 'mch_id' => '商户号', 'api_key' => 'API密钥',
            'api_v3_key' => 'APIv3密钥', 'serial_no' => '证书序列号',
            'private_key' => '应用私钥', 'public_key' => '平台公钥',
            'platform_public_key' => '平台公钥', 'pid' => '商户PID', 'key' => '商户密钥',
        ];
        $need = match ($channel) {
            'alipay' => ['app_id', 'private_key', 'public_key'],
            'wxpay'  => ($row['version'] ?? 'v3') === 'v3'
                ? ['app_id', 'mch_id', 'api_v3_key', 'serial_no', 'private_key', 'platform_public_key']
                : ['app_id', 'mch_id', 'api_key'],
            'epay'   => ($row['version'] ?? 'v2') === 'v2'
                ? ['pid', 'private_key', 'platform_public_key']
                : ['pid', 'key'],
            default  => [],
        };
        $missing = [];
        foreach ($need as $f) {
            if (empty($row[$f])) {
                $missing[] = $labels[$f] ?? $f;
            }
        }
        return $missing;
    }

    /** 设置项换图后清理旧图片（新旧 URL 求差集） */
    private static function gcSettingImageChange(string $key, string $oldRaw, mixed $newValue): void
    {
        $oldVal = json_decode($oldRaw, true);
        $oldVal = $oldVal === null ? $oldRaw : $oldVal;

        $oldUrls = \app\service\ImageGc::extractUrls($oldVal);
        $newUrls = \app\service\ImageGc::extractUrls($newValue);

        $stale = array_diff($oldUrls, $newUrls);
        if ($stale !== []) {
            \app\service\ImageGc::deleteMany($stale, "设置项 {$key} 换图");
        }
    }

    /** 按路径读取/写入嵌套数组 */
    private function getPath(array $arr, array $path): mixed
    {
        $cur = $arr;
        foreach ($path as $p) {
            if (!is_array($cur) || !array_key_exists($p, $cur)) {
                return null;
            }
            $cur = $cur[$p];
        }
        return $cur;
    }

    private function setPath(array &$arr, array $path, mixed $value): void
    {
        $ref = &$arr;
        foreach ($path as $i => $p) {
            if ($i === count($path) - 1) {
                $ref[$p] = $value;
                return;
            }
            if (!isset($ref[$p]) || !is_array($ref[$p])) {
                $ref[$p] = [];
            }
            $ref = &$ref[$p];
        }
    }

    /** 输出前把敏感字段替换为固定掩码 */
    private function maskSecrets(string $key, array $cfg): array
    {
        foreach (self::SECRET_PATHS[$key] as $path) {
            $v = $this->getPath($cfg, $path);
            if (is_string($v) && $v !== '') {
                $this->setPath($cfg, $path, self::SECRET_MASK);
            }
        }
        return $cfg;
    }

    /** 保存时用旧值回填空值/掩码，避免把 ******** 写进库 */
    private function mergeSecrets(string $key, array $incoming, array $existing): array
    {
        foreach (self::SECRET_PATHS[$key] as $path) {
            $new = $this->getPath($incoming, $path);
            if ($new === '' || $new === self::SECRET_MASK || $new === null) {
                $old = $this->getPath($existing, $path);
                if ($old !== null && $old !== '') {
                    $this->setPath($incoming, $path, $old);
                }
            }
        }
        return $incoming;
    }

    /**
     * 存储配置脱敏（读取时）
     *
     * secret 字段替换成前后各 4 位的掩码，并附 _set 标记；
     * 前端看到 _set=true 就显示「已配置」，不再明文回显密钥。
     */
    private function maskStorageConfig(array $cfg): array
    {
        $schemas = \app\service\storage\Manager::schemas();
        foreach (($cfg['providers'] ?? []) as $code => $fields) {
            if (!is_array($fields)) continue;
            foreach (($schemas[$code] ?? []) as $field) {
                if (empty($field['secret'])) continue;
                $k = $field['key'];
                $v = (string) ($fields[$k] ?? '');
                $cfg['providers'][$code][$k] = $v !== '' ? $this->maskSecret($v) : '';
                $cfg['providers'][$code][$k . '_set'] = $v !== '';
            }
        }
        return $cfg;
    }

    /**
     * 风控规则归一化（保存时）
     *
     * 前端提交 {enabled, match, rules:[...]}，这里逐条严格校验后统一序列化。
     * 非法输入直接抛错（而不是静默纠正），避免运营以为存了其实没生效。
     *
     * 同时兼容：若前端仍提交旧的扁平格式（老版本缓存等），自动转成规则列表。
     */
    private function normalizeRiskRules(array $in): array
    {
        $normalized = \app\service\risk\RuleEngine::normalize($in);

        $rules = [];
        $seenIds = [];
        foreach ($in['rules'] ?? [] as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            // 严格校验每一条
            \app\service\risk\Rule::assert($row);

            $r = \app\service\risk\Rule::fromArray($row);
            // id 去重（同一份配置里不能有两个相同 id，否则命中记录无法归属）
            if (isset($seenIds[$r->id])) {
                $r = \app\service\risk\Rule::fromArray(['id' => \app\service\risk\Rule::genId()] + $row);
            }
            $seenIds[$r->id] = true;
            $rules[] = $r->toArray();
        }

        // 兼容旧扁平入参：没有 rules 数组但带旧键时，转换后返回新格式
        if ($rules === [] && !isset($in['rules'])) {
            foreach ($normalized['rules'] as $r) {
                $rules[] = $r->toArray();
            }
        }

        return [
            'enabled' => (bool) ($in['enabled'] ?? true),
            'match'   => in_array(($in['match'] ?? 'any'), ['any', 'all'], true) ? $in['match'] : 'any',
            'rules'   => $rules,
        ];
    }

    /**
     * 存储配置合并（保存时）
     *
     * 前端把脱敏值（如 abcd****wxyz）原样回传时，必须识别为「未修改」并保留库里旧值；
     * 或者传空串也表示不改。否则会把掩码当成真实密钥写进库。
     */
    private function mergeStorageSecrets(array $incoming): array
    {
        $schemas = \app\service\storage\Manager::schemas();
        $old = \app\service\SettingService::get('storage_config', []);
        $old = is_array($old) ? $old : [];

        foreach (($incoming['providers'] ?? []) as $code => $fields) {
            if (!is_array($fields)) continue;
            foreach (($schemas[$code] ?? []) as $field) {
                if (empty($field['secret'])) continue;
                $k = $field['key'];
                $newVal = (string) ($fields[$k] ?? '');
                $oldVal = (string) ($old['providers'][$code][$k] ?? '');

                // 空值 或 含掩码星号 且与旧值掩码一致 → 保留旧值
                $isMasked = str_contains($newVal, '*');
                if ($newVal === '' || $isMasked) {
                    $incoming['providers'][$code][$k] = $oldVal;
                }
                // 清掉前端辅助标记，不落库
                unset($incoming['providers'][$code][$k . '_set']);
            }
        }
        return $incoming;
    }

    /** 掩码：保留前 4 后 4 */
    private function maskSecret(string $v): string
    {
        $len = mb_strlen($v);
        if ($len <= 8) return str_repeat('*', max(4, $len));
        return mb_substr($v, 0, 4) . str_repeat('*', $len - 8) . mb_substr($v, -4);
    }

    private function defaultOf(string $key): mixed
    {
        return match ($key) {
            // 登录防护 + 人机验证：默认值集中在 CaptchaManager::defaults()，
            // 避免后台默认值与运行时回退逻辑各写一份导致不一致
            'login_protect' => \app\service\captcha\Manager::defaults(),
            'auth_config' => \app\service\AuthPolicy::defaults(),
            // 存储驱动默认值集中在 StorageManager，避免两处不一致
            'storage_config' => \app\service\storage\Manager::defaults(),
            // 材料示例图默认值集中在 PhotoDemo，前后端与 C 端共用同一份
            'photo_demo' => \app\service\PhotoDemo::defaults(),
            'order_limit_rules' => [
                'enabled' => true,
                'match'   => 'any',
                'rules'   => [
                    [
                        'id' => 'r_phone_day', 'name' => '同一手机号每日限购',
                        'dimension' => 'phone', 'dimension2' => '',
                        'window' => ['value' => 1, 'unit' => 'day'], 'threshold' => 3,
                        'count_status' => [1, 2, 3], 'count_pay' => 'all',
                        'action' => 'reject', 'enabled' => true,
                    ],
                    [
                        'id' => 'r_idcard_day', 'name' => '同一身份证每日限购',
                        'dimension' => 'idcard', 'dimension2' => '',
                        'window' => ['value' => 1, 'unit' => 'day'], 'threshold' => 2,
                        'count_status' => [1, 2, 3], 'count_pay' => 'all',
                        'action' => 'reject', 'enabled' => true,
                    ],
                    [
                        'id' => 'r_ip_hour', 'name' => '同一 IP 每小时限购',
                        'dimension' => 'ip', 'dimension2' => '',
                        'window' => ['value' => 1, 'unit' => 'hour'], 'threshold' => 5,
                        'count_status' => [1, 2, 3], 'count_pay' => 'all',
                        'action' => 'reject', 'enabled' => true,
                    ],
                    [
                        'id' => 'r_ip_day', 'name' => '同一 IP 每日限购',
                        'dimension' => 'ip', 'dimension2' => '',
                        'window' => ['value' => 1, 'unit' => 'day'], 'threshold' => 10,
                        'count_status' => [1, 2, 3], 'count_pay' => 'all',
                        'action' => 'reject', 'enabled' => true,
                    ],
                ],
            ],
            'site_url' => 'http://127.0.0.1:8300',
            'apizes_config' => [
                'enabled' => false, 'base_url' => '', 'uid' => '', 'secret_key' => '',
                'sign_type' => 'hmac-sha256', 'timeout' => 20,
            ],
            'express_subscribe_config' => [
                'enabled' => false, 'app_id' => '', 'app_secret' => '',
                'base_url' => 'https://api.jumdata.com', 'mobile_mode' => 'last4',
            ],
            'ai_config' => [
                'enabled' => false, 'base_url' => '', 'api_key' => '', 'model' => '',
                'format' => 'chat', 'timeout' => 30,
                'reasoning_mode' => 'auto', 'max_tokens' => 0,
                'h5_enabled' => false,
                'h5_greeting' => '告诉我你的预算、主要用途和收货地，我帮你筛 1-3 张合适的卡。',
                'h5_daily_limit' => 200,
                'h5_ip_daily_limit' => 30,
                'h5_max_turns' => 10,
                'h5_max_products' => 3,
            ],
            'address_parse_config' => \app\service\address\Config::defaults(),
            'wechat_config' => \app\service\wechat\Config::defaults(),
            'wecom_config' => \app\service\wecom\Config::defaults(),
            'pay_config' => [
                // 未支付订单的支付窗口（分钟）                'order_timeout_minutes' => 15,
                // 支付方式 → 网关（'' 关闭 / 官方通道 / epay）
                'gateways' => ['alipay' => '', 'wxpay' => ''],
                'alipay'  => [
                    'enabled' => false, 'app_id' => '', 'private_key' => '', 'public_key' => '',
                    'gateway' => 'https://openapi.alipay.com/gateway.do',
                    // 官方通道的能力勾选（电脑优先 page、手机优先 wap、都没勾回退 native）
                    'methods' => ['wap' => true, 'page' => true, 'native' => false, 'jsapi' => false, 'app' => false],
                ],
                'wxpay'   => [
                    'enabled' => false, 'version' => 'v3',
                    'app_id' => '', 'mch_id' => '', 'api_key' => '',
                    'api_v3_key' => '', 'serial_no' => '', 'private_key' => '', 'platform_public_key' => '',
                    'app_secret' => '',
                    'methods' => ['native' => true, 'h5' => true, 'jsapi' => false, 'app' => false],
                ],
                // 易支付无能力勾选：上游按设备自动适配
                'epay'    => [
                    'enabled' => false, 'version' => 'v2',
                    'api_base' => 'https://pay.v8jisu.cn', 'gateway' => '',
                    'pid' => '', 'key' => '', 'private_key' => '', 'platform_public_key' => '',
                    'sub_appid' => '',
                ],
            ],
            'order_query_config' => [
                'enabled'    => \app\service\OrderAccess::smsAvailable(),
                'token_days' => 30,
            ],
            'sms_config' => [
                'provider' => 'apizes', 'sign_name' => '', 'template_code' => '', 'ip_daily_limit' => 20,
                'daily_total_limit' => 500,
                'code_length' => 6, 'expire_seconds' => 300, 'daily_limit' => 5,
            ],
            default => '',
        };
    }
}
