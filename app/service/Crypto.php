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

    /** 通用字符串加密（渠道凭证等敏感 JSON 用），返回 base64 */
    public static function encryptString(string $plain): string
    {
        $key = self::aesKey();
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($cipher === false) {
            throw new \RuntimeException('secret encrypt failed');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    /** 通用字符串解密；失败返回 null（调用方回退明文） */
    public static function decryptString(string $packed): ?string
    {
        $raw = base64_decode($packed, true);
        if ($raw === false || strlen($raw) < 28) {
            return null;
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', self::aesKey(), OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? null : $plain;
    }

    /** HMAC-SHA256 哈希（查重/黑名单比对） */
    public static function idcardHash(string $plain): string
    {
        $key = trim((string) Env::get('crypt.idcard_hmac_key', ''));
        if ($key === '') {
            throw new \RuntimeException('身份证 HMAC 密钥未配置，请检查 .env');
        }
        return hash_hmac('sha256', $plain, $key);
    }

    private static function aesKey(): string
    {
        $key = trim((string) Env::get('crypt.idcard_aes_key', ''));
        if ($key === '') {
            throw new \RuntimeException('身份证 AES 密钥未配置，请检查 .env');
        }
        return hash('sha256', $key, true);
    }
}
