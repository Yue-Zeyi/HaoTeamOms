<?php
declare(strict_types=1);

namespace app\callback\controller;

use app\BaseController;
use app\service\wecom\Crypto;
use think\facade\Db;
use think\facade\Log;
use think\Request;

/**
 * 企业微信回调接收端
 *
 * GET  /callback/wecom  配置回调 URL 时的 echostr 验证
 * POST /callback/wecom  事件推送（XML + AES 加密）
 *
 * 约定：先落库 wecom_events，再处理；重复推送按 event_key 幂等。
 * 应答：HTTP 200 + "success"（企业微信要求，非 JSON）。
 */
class Wecom extends BaseController
{
    /** GET：URL 验证 */
    public function index(Request $request)
    {
        if ($request->isGet()) {
            return $this->verifyUrl($request);
        }
        if (!$request->isPost()) {
            return $this->text('success');
        }
        return $this->handleEvent($request);
    }

    private function verifyUrl(Request $request): \think\Response
    {
        $signature = (string) $request->get('msg_signature', '');
        $timestamp = (string) $request->get('timestamp', '');
        $nonce = (string) $request->get('nonce', '');
        $echostr = (string) $request->get('echostr', '');

        try {
            $crypto = Crypto::fromConfig();
            if ($signature === '' || !$crypto->verify($signature, $timestamp, $nonce, $echostr)) {
                return $this->text('invalid signature', 403);
            }
            return $this->text($crypto->decrypt($echostr));
        } catch (\Throwable $e) {
            Log::warning('[wecom] URL 验证失败：' . $e->getMessage());
            return $this->text('invalid', 403);
        }
    }

    private function handleEvent(Request $request): \think\Response
    {
        $signature = (string) $request->get('msg_signature', '');
        $timestamp = (string) $request->get('timestamp', '');
        $nonce = (string) $request->get('nonce', '');
        $raw = (string) $request->getContent();

        // 企业微信推送的是 XML，Encrypt 在 CDATA 里
        if (!preg_match('/<Encrypt><!\[CDATA\[(.*?)\]\]><\/Encrypt>/s', $raw, $m)) {
            // 兼容非 CDATA 形式
            if (!preg_match('/<Encrypt>(.*?)<\/Encrypt>/s', $raw, $m)) {
                return $this->text('success');
            }
        }
        $encrypt = trim($m[1]);

        try {
            $crypto = Crypto::fromConfig();
            if ($signature === '' || !$crypto->verify($signature, $timestamp, $nonce, $encrypt)) {
                return $this->text('invalid signature', 403);
            }
            $plain = $crypto->decrypt($encrypt);
        } catch (\Throwable $e) {
            Log::warning('[wecom] 回调解密失败：' . $e->getMessage());
            return $this->text('success');
        }

        $event = $this->parseXml($plain);
        $key = $this->eventKey($event, $plain);
        $now = date('Y-m-d H:i:s');

        try {
            $exists = Db::name('wecom_events')->where('event_key', $key)->find();
            if (!$exists) {
                Db::name('wecom_events')->insert([
                    'event_key'       => $key,
                    'event_type'      => (string) ($event['Event'] ?? $event['MsgType'] ?? 'unknown'),
                    'change_type'     => (string) ($event['ChangeType'] ?? ''),
                    'external_userid' => (string) ($event['ExternalUserID'] ?? ''),
                    'userid'          => (string) ($event['UserID'] ?? $event['FromUserName'] ?? ''),
                    'state'           => (string) ($event['State'] ?? ''),
                    'raw'             => json_encode($event, JSON_UNESCAPED_UNICODE) ?: null,
                    'processed'       => 0,
                    'created_at'      => $now,
                ]);
            }
        } catch (\Throwable $e) {
            // 落库失败也回 success，避免企业微信重试风暴；错误进日志
            Log::error('[wecom] 事件落库失败：' . $e->getMessage());
            return $this->text('success');
        }

        try {
            $this->apply($event);
            Db::name('wecom_events')->where('event_key', $key)->update([
                'processed'    => 1,
                'processed_at' => $now,
                'error'        => null,
            ]);
        } catch (\Throwable $e) {
            Db::name('wecom_events')->where('event_key', $key)->update([
                'processed'    => 2,
                'processed_at' => $now,
                'error'        => mb_substr($e->getMessage(), 0, 500),
            ]);
            Log::error('[wecom] 事件处理失败：' . $e->getMessage());
        }

        return $this->text('success');
    }

    /** 回调业务处理（与失败重放共用 EventProcessor） */
    private function apply(array $event): void
    {
        \app\service\wecom\EventProcessor::apply($event);
    }

    private function text(string $body, int $code = 200): \think\Response
    {
        return response($body, $code, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** 解析回调 XML（明文） */
    private function parseXml(string $xml): array
    {
        if (function_exists('simplexml_load_string')) {
            $prev = libxml_use_internal_errors(true);
            $obj = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA);
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            if ($obj !== false) {
                return json_decode(json_encode($obj, JSON_UNESCAPED_UNICODE) ?: '{}', true) ?: [];
            }
        }

        // 无 SimpleXML 时的兜底：只取一层标签
        $out = [];
        if (preg_match_all('/<(\w+)>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?<\/\1>/s', $xml, $m, PREG_SET_ORDER)) {
            foreach ($m as $row) {
                $out[$row[1]] = trim($row[2]);
            }
        }
        return $out;
    }

    /** 幂等键：优先 MsgId，事件用关键字段拼接 */
    private function eventKey(array $event, string $plain): string
    {
        $msgId = trim((string) ($event['MsgId'] ?? ''));
        if ($msgId !== '') {
            return 'msg_' . $msgId;
        }
        return 'evt_' . sha1(implode('|', [
            (string) ($event['Event'] ?? ''),
            (string) ($event['ChangeType'] ?? ''),
            (string) ($event['UserID'] ?? $event['FromUserName'] ?? ''),
            (string) ($event['ExternalUserID'] ?? ''),
            (string) ($event['CreateTime'] ?? ''),
            (string) ($event['State'] ?? ''),
        ]) . '|' . substr($plain, 0, 200));
    }
}
