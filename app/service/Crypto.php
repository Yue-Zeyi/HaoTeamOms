<?php
namespace app\service;

use think\facade\Env;

/**
 * 身份证加解密服务
 * 规则（见 docs/design/数据表设计.md 决策 1）：
 * - 密文列 receiver_idcard_cipher：AES-256-GCM，存储格式 iv(12B) + tag(16B) + 密文
 * - 哈希列 receiver_idcard_hash：HMAC-SHA256 hex，用于查重与黑名单比对
 * - 密钥均在 .env [CRYPT] 段，不入库不入码
 */
class Crypto
{
    /** 加密：返回二进制密文（含 IV 与 TAG） */
    public static function encryptIdcard(string $plain): string
    {
        $key    = self::aesKey();
        $iv     = random_bytes(12);
        $tag    = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) {
            throw new \RuntimeException('idcard encrypt failed');
        }
        return $iv . $tag . $cipher;
    }

    /** 解密二进制密文 */
    public static function decryptIdcard(string $packed): string
    {
        $key = self::aesKey();
        $iv  = substr($packed, 0, 12);
        $tag = substr($packed, 12, 16);
        $cipher = substr($packed, 28);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new \RuntimeException('idcard decrypt failed');
        }
        return $plain;
    }

    /** HMAC-SHA256 哈希（查重/黑名单比对） */
    public static function idcardHash(string $plain): string
    {
        return hash_hmac('sha256', $plain, (string) Env::get('crypt.idcard_hmac_key', ''));
    }

    private static function aesKey(): string
    {
        return hash('sha256', (string) Env::get('crypt.idcard_aes_key', ''), true);
    }
}
