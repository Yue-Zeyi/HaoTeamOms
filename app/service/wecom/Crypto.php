<?php
declare(strict_types=1);

namespace app\service\wecom;

use RuntimeException;

/**
 * 企业微信回调加解密（WXBizMsgCrypt 的等价实现）
 *
 * - 签名：sha1(sort([token, timestamp, nonce, encrypt]))
 * - 加密：AES-256-CBC，key = base64_decode(EncodingAESKey . '=')，IV = key 前 16 字节
 * - 明文结构：random(16) + msg_len(4 字节网络序) + msg + receiveid
 * - 填充：PKCS#7，块大小 32
 */
final class Crypto
{
    private string $token;

    private string $aesKey;

    private string $receiveId;

    public function __construct(string $token, string $encodingAesKey, string $receiveId)
    {
        $this->token = $token;
        // 兼容 URL-safe 变体（部分渠道会把 +/ 换成 -_）
        $this->aesKey = base64_decode(strtr($encodingAesKey, '-_', '+/') . '=', true) ?: '';
        $this->receiveId = $receiveId;

        if (strlen($this->aesKey) !== 32) {
            throw new RuntimeException('企业微信 EncodingAESKey 无效（应为 43 位）');
        }
    }

    /** 用当前配置构造；未配置完整时抛异常 */
    public static function fromConfig(): self
    {
        $cfg = Config::all();
        if (!Config::callbackReady()) {
            throw new RuntimeException('企业微信回调未配置（CorpID / Token / EncodingAESKey）');
        }
        return new self($cfg['callback_token'], $cfg['encoding_aes_key'], $cfg['corp_id']);
    }

    public function signature(string $timestamp, string $nonce, string $encrypt): string
    {
        $arr = [$this->token, $timestamp, $nonce, $encrypt];
        sort($arr, SORT_STRING);
        return sha1(implode('', $arr));
    }

    public function verify(string $signature, string $timestamp, string $nonce, string $encrypt): bool
    {
        return hash_equals($this->signature($timestamp, $nonce, $encrypt), $signature);
    }

    /** 解密明文（已校验 receiveid） */
    public function decrypt(string $encrypt): string
    {
        $cipher = base64_decode($encrypt, true);
        if ($cipher === false || $cipher === '') {
            throw new RuntimeException('企业微信回调密文无效');
        }
        $iv = substr($this->aesKey, 0, 16);
        $plain = openssl_decrypt($cipher, 'AES-256-CBC', $this->aesKey, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        if ($plain === false) {
            throw new RuntimeException('企业微信回调解密失败');
        }

        $plain = self::pkcs7Decode($plain, 32);
        if (strlen($plain) < 20) {
            throw new RuntimeException('企业微信回调明文过短');
        }

        $msgLen = unpack('N', substr($plain, 16, 4))[1] ?? 0;
        $msg = substr($plain, 20, (int) $msgLen);
        $receiveId = substr($plain, 20 + (int) $msgLen);

        if ($this->receiveId !== '' && !hash_equals($this->receiveId, $receiveId)) {
            throw new RuntimeException('企业微信回调 CorpID 不匹配');
        }
        return $msg;
    }

    /** 加密（仅测试/主动构造回包时用） */
    public function encrypt(string $msg): string
    {
        $random = random_bytes(16);
        $plain = $random . pack('N', strlen($msg)) . $msg . $this->receiveId;
        $plain = self::pkcs7Encode($plain, 32);
        $iv = substr($this->aesKey, 0, 16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', $this->aesKey, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        if ($cipher === false) {
            throw new RuntimeException('企业微信回包加密失败');
        }
        return base64_encode($cipher);
    }

    private static function pkcs7Encode(string $text, int $blockSize): string
    {
        $pad = $blockSize - (strlen($text) % $blockSize);
        return $text . str_repeat(chr($pad), $pad);
    }

    private static function pkcs7Decode(string $text, int $blockSize): string
    {
        if ($text === '') {
            return '';
        }
        $pad = ord(substr($text, -1));
        if ($pad < 1 || $pad > $blockSize || $pad > strlen($text)) {
            throw new RuntimeException('企业微信回调填充无效');
        }
        return substr($text, 0, -$pad);
    }
}
