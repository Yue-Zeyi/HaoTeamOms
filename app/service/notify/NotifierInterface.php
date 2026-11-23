<?php
declare(strict_types=1);

namespace app\service\notify;

/**
 * 通知通道接口
 *
 * 新增通道（如钉钉专属、企业微信应用消息）只需：
 *   1. 实现本接口
 *   2. 在 Manager::CHANNELS 登记
 * 前端下拉由 Manager::options() 动态渲染，无需改动。
 */
interface NotifierInterface
{
    /** 通道标识：webhook / mail / site */
    public function code(): string;

    /** 展示名 */
    public function label(): string;

    /**
     * 发送一条通知
     *
     * @param Push $push   待发送内容（已渲染好的标题/正文）
     * @param array $target 目标配置：
     *   webhook → {id, name, url, format, secret}
     *   mail    → {to: [email,...]}  （SMTP 凭证从全局配置取）
     *   site    → {admin_id}
     * @return array{ok:bool, http_code:?int, response:string, error:string}
     */
    public function send(Push $push, array $target): array;

    /**
     * 通道是否可用（凭证完整）
     * 不可用时该通道不参与投递，但不影响其它通道。
     */
    public function ready(): bool;
}
