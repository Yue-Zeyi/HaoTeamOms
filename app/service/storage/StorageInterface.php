<?php
declare(strict_types=1);

namespace app\service\storage;

/**
 * 对象存储适配器统一接口
 *
 * 设计原则（重要）：
 *   1. put() 返回「可直接访问的完整 URL」，调用方存这个 URL 即可
 *   2. 本地驱动返回相对路径 /storage/xxx，云端驱动返回 https://cdn/xxx
 *   3. 切换驱动时不删除 local 的 public/storage 目录，历史 URL 永久有效
 *
 * 与渠道适配器、验证码适配器同一套模式：新增厂商只写适配器 + 登记 Manager::PROVIDERS。
 */
interface StorageInterface
{
    public static function code(): string;

    public static function label(): string;

    /**
     * 后台配置字段声明（动态渲染表单）
     * 每项：['key','label','type'(text|password|select),'required','secret','hint','default']
     */
    public static function schema(): array;

    public function __construct(array $cfg = []);

    /** 配置是否完整（缺关键项时 Manager 回退 local） */
    public function ready(): bool;

    /**
     * 上传
     *
     * @param string $key    存储键，如 products/20261123/abc.jpg（不带前导斜杠）
     * @param string $binary 文件二进制
     * @param string $mime   MIME 类型
     * @return string 可直接访问的完整 URL（本地驱动返回 /storage/{key}）
     */
    public function put(string $key, string $binary, string $mime): string;

    /** 读取二进制（不存在返回 null） */
    public function get(string $key): ?string;

    public function delete(string $key): void;

    public function exists(string $key): bool;

    /** 公开访问 URL（本地返回 /storage/{key}，云端返回完整 https） */
    public function url(string $key): string;

    /**
     * 测试连接：上传一个 1 字节探针再删除
     * @return array{ok: bool, msg: string}
     */
    public function test(): array;
}
