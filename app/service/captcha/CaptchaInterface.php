<?php
declare(strict_types=1);

namespace app\service\captcha;

/**
 * 人机验证适配器统一接口
 *
 * 一个 provider = 一个适配器，后台按 settings.login_protect.captcha_provider 选用。
 * 新增厂商只写新适配器 + 在 Manager::PROVIDERS 登记，不改业务层。
 *
 * 设计参照项目的渠道适配器模式（channels.credentialsSchema），
 * 但这里只服务一件事：判断「这次请求是人还是脚本」。
 */
interface CaptchaInterface
{
    /** 适配器标识（与 settings.captcha_provider 对应） */
    public static function code(): string;

    /** 展示名（后台下拉用） */
    public static function label(): string;

    /**
     * 后台配置字段声明（前端按此动态渲染表单）
     *
     * 每项：['key','label','type'(text|password|number|select),'required','secret','hint','default','options']
     */
    public static function schema(): array;

    /**
     * 前端初始化所需参数（不含密钥）
     * 例：极验返回 captcha_id；PoW 返回难度与 challenge
     */
    public function clientConfig(): array;

    /**
     * 服务端校验
     *
     * @param array  $payload 前端回传的凭证（各厂商字段不同，由适配器自行解释）
     * @param string $ip      客户端 IP（部分厂商用于风控加权）
     * @return bool 是否通过
     */
    public function verify(array $payload, string $ip): bool;

    /** 该适配器是否已配置完整（缺密钥时 Manager 会回退到 PoW） */
    public function ready(): bool;
}
