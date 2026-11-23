<?php
declare(strict_types=1);

namespace app\service\notify\channels;

use app\service\notify\NotifierInterface;
use app\service\notify\Push;
use app\service\SettingService;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * 邮件通道（SMTP）
 *
 * 用 PHPMailer 而不是手写 socket：SMTP 的认证、TLS 握手、编码、附件
 * 细节极多，自己写必然出问题（和云存储签名踩过的坑同理）。
 *
 * 常见坑（配置页要提示）：
 *   - QQ/腾讯企业邮用的是「授权码」不是登录密码
 *   - 465 端口配 ssl，587 端口配 tls
 *   - 部分虚拟主机禁用了 fsockopen，会连不上
 */
final class Mail implements NotifierInterface
{
    public function code(): string
    {
        return 'mail';
    }

    public function label(): string
    {
        return '邮件';
    }

    public function ready(): bool
    {
        $cfg = self::config();
        return !empty($cfg['enabled'])
            && trim((string) ($cfg['host'] ?? '')) !== ''
            && trim((string) ($cfg['username'] ?? '')) !== ''
            && trim((string) ($cfg['password'] ?? '')) !== '';
    }

    /** SMTP 配置（全局，不分用户） */
    public static function config(): array
    {
        $cfg = SettingService::get('notify_config', []);
        return is_array($cfg['channels']['mail'] ?? null) ? $cfg['channels']['mail'] : [];
    }

    public function send(Push $push, array $target): array
    {
        if (!$this->ready()) {
            return ['ok' => false, 'http_code' => null, 'response' => '', 'error' => 'SMTP 未配置完整'];
        }

        $to = array_values(array_filter(array_map('trim', (array) ($target['to'] ?? []))));
        if ($to === []) {
            return ['ok' => false, 'http_code' => null, 'response' => '', 'error' => '收件人为空'];
        }
        foreach ($to as $addr) {
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                return ['ok' => false, 'http_code' => null, 'response' => '', 'error' => "收件人非法：{$addr}"];
            }
        }

        $cfg = self::config();

        try {
            $m = new PHPMailer(true);
            $m->isSMTP();
            $m->Host = (string) $cfg['host'];
            $m->Port = (int) ($cfg['port'] ?? 465);
            $m->SMTPAuth = true;
            $m->Username = (string) $cfg['username'];
            $m->Password = (string) $cfg['password'];
            $secure = (string) ($cfg['secure'] ?? 'ssl');
            $m->SMTPSecure = match ($secure) {
                'tls' => PHPMailer::ENCRYPTION_STARTTLS,
                'none' => '',
                default => PHPMailer::ENCRYPTION_SMTPS,
            };
            $m->CharSet = 'UTF-8';
            $m->Timeout = (int) ($cfg['timeout'] ?? 15);
            $m->SMTPDebug = 0;

            $fromName = (string) ($cfg['from_name'] ?? '');
            $m->setFrom((string) $cfg['username'], $fromName !== '' ? $fromName : '系统通知');
            foreach ($to as $addr) {
                $m->addAddress($addr);
            }

            // 纯文本比 HTML 更不容易进垃圾箱，通知类消息不需要排版
            $m->isHTML(false);
            $m->Subject = $push->icon() . ' ' . $push->title;
            $m->Body = $push->text();

            $m->send();
            return [
                'ok' => true,
                'http_code' => null,
                'response' => mb_substr((string) $m->getLastMessageID(), 0, 500),
                'error' => '',
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'http_code' => null,
                'response' => '',
                'error' => mb_substr($e->getMessage(), 0, 250),
            ];
        }
    }
}
