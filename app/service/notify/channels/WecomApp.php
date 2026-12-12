<?php
declare(strict_types=1);

namespace app\service\notify\channels;

use app\service\notify\NotifierInterface;
use app\service\notify\Push;
use app\service\wecom\Client;
use app\service\wecom\Config;
use think\facade\Db;

/**
 * 企业微信应用消息
 *
 * 消息形态固定为 textcard：标题 + 摘要 + 深链（点开直达订单/跟进/退款页）。
 * 发送对象是「已绑定企微成员」的后台账户，不是客户。
 */
final class WecomApp implements NotifierInterface
{
    public function code(): string
    {
        return 'wecom_app';
    }

    public function label(): string
    {
        return '企业微信';
    }

    public function ready(): bool
    {
        $cfg = Config::all();
        return Config::ready() && $cfg['app_message_enabled'];
    }

    public function send(Push $push, array $target): array
    {
        $adminId = (int) ($target['admin_id'] ?? 0);
        $userid = trim((string) ($target['wecom_userid'] ?? ''));
        $link = trim((string) ($target['link'] ?? ''));
        if ($adminId <= 0 || $userid === '') {
            return ['ok' => false, 'http_code' => null, 'response' => '', 'error' => '企微成员未绑定'];
        }
        if ($link === '') {
            return ['ok' => false, 'http_code' => null, 'response' => '', 'error' => '深链地址为空'];
        }

        $now = date('Y-m-d H:i:s');
        $id = (int) Db::name('wecom_messages')->insertGetId([
            'admin_id'   => $adminId,
            'event'      => $push->event,
            'title'      => mb_substr($push->title, 0, 200),
            'content'    => $push->content,
            'link'       => mb_substr($link, 0, 500),
            'status'     => 0,
            'attempts'   => 0,
            'created_at' => $now,
        ]);

        $description = htmlspecialchars($push->content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $description = str_replace(["\r\n", "\n"], '<br/>', $description);
        // 企微 textcard.description 上限 512 字节（中文按 UTF-8 约 3 字节/字）
        $description = mb_strcut($description, 0, 480, 'UTF-8') . (mb_strlen($description) > 160 ? '…' : '');

        try {
            $res = (new Client('app'))->sendAppMessage([
                'touser'  => $userid,
                'msgtype' => 'textcard',
                'textcard' => [
                    'title'       => mb_strcut($push->title, 0, 100, 'UTF-8'),
                    'description' => $description,
                    'url'         => $link,
                    'btntxt'      => '查看详情',
                ],
            ]);
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
            Db::name('wecom_messages')->where('id', $id)->update([
                'status'   => 2,
                'attempts' => 1,
                'error'    => $error,
            ]);
            return ['ok' => false, 'http_code' => null, 'response' => '', 'error' => $error];
        }

        // 企微对不可见成员返回 errcode=0 但 invaliduser 非空，按失败处理
        $invalid = trim((string) ($res['invaliduser'] ?? ''));
        if ($invalid !== '') {
            Db::name('wecom_messages')->where('id', $id)->update([
                'status'   => 2,
                'attempts' => 1,
                'error'    => '无效成员：' . mb_substr($invalid, 0, 100),
            ]);
            return ['ok' => false, 'http_code' => 200, 'response' => json_encode($res, JSON_UNESCAPED_UNICODE) ?: '', 'error' => '成员无效或不在应用可见范围'];
        }

        Db::name('wecom_messages')->where('id', $id)->update([
            'msgid'    => mb_substr((string) ($res['msgid'] ?? ''), 0, 100),
            'status'   => 1,
            'attempts' => 1,
            'sent_at'  => date('Y-m-d H:i:s'),
            'error'    => null,
        ]);

        return [
            'ok'        => true,
            'http_code' => 200,
            'response'  => mb_substr(json_encode($res, JSON_UNESCAPED_UNICODE) ?: 'ok', 0, 500),
            'error'     => '',
        ];
    }
}
