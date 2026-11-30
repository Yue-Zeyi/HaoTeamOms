<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;

/**
 * 用户店铺标识码（C 端店铺路径的第一个参数）
 *
 * 设计要点（与「销售渠道」是两个完全独立的维度）：
 *   admins.shop_code          → 路径 /site/s/{shop}         谁推广的
 *   sales_channels.code       → 路径 .../c/{channel}        用哪个渠道推广的
 *
 * 两者可任意组合：
 *   /site/s/s1/c/xhs001  推广员 A 用小红书渠道
 *   /site/s/s1           推广员 A 只分享自己的默认店铺链接（无渠道）
 *   /site/s/公共码/c/xhs001  公共投放链接（无归属人时用系统公共入口）
 *
 * 不再为每个用户创建一条 sales_channels 记录 —— 那是把两个独立维度
 * 硬塞进一张表，既污染渠道列表，也让「删除用户要处理渠道」变得复杂。
 *
 * 新账号未配置时自动生成 10 位随机码，避免 s1/s2 被顺序枚举。
 */
class ShopCode
{
    /** 随机码字符集：去掉 0/O、1/l/I 等易混淆字符 */
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /**
     * 确保某用户有店铺标识码（幂等）
     */
    public static function ensure(int $adminId): string
    {
        $code = (string) Db::name('admins')->where('id', $adminId)->value('shop_code');
        if ($code !== '') {
            return $code;
        }
        $code = self::uniqueCode();
        Db::name('admins')->where('id', $adminId)->update(['shop_code' => $code]);
        return $code;
    }

    /** 批量为存量用户补齐（升级脚本用） */
    public static function ensureAll(): int
    {
        $ids = Db::name('admins')->whereNull('shop_code')->column('id');
        foreach ($ids as $id) {
            self::ensure((int) $id);
        }
        return count($ids);
    }

    /**
     * 解析路径中的 shop_code → 用户信息
     *
     * @return array{id:?int, name:?string, code:?string} 未匹配时全部 null
     */
    public static function resolve(string $rawCode): array
    {
        $code = strtolower(trim($rawCode));
        if ($code === '' || !preg_match('/^[a-z0-9_-]{1,16}$/', $code)) {
            return ['id' => null, 'name' => null, 'code' => null];
        }
        $row = Db::name('admins')
            ->where('shop_code', $code)
            ->field('id, name, username, shop_code, status')
            ->find();
        // 用户不存在或已禁用 → 不归属（避免离职/停用账号继续计业绩）
        if (!$row || (int) $row['status'] !== 1) {
            return ['id' => null, 'name' => null, 'code' => null];
        }
        return [
            'id'   => (int) $row['id'],
            'name' => (string) ($row['name'] ?: $row['username']),
            'code' => (string) $row['shop_code'],
        ];
    }

    /** 生成 10 位随机唯一码（不复用顺序 ID，避免 s1/s2 被枚举） */
    private static function uniqueCode(): string
    {
        for ($try = 0; $try < 20; $try++) {
            $code = '';
            $max = strlen(self::ALPHABET) - 1;
            for ($i = 0; $i < 10; $i++) {
                $code .= self::ALPHABET[random_int(0, $max)];
            }
            if (!Db::name('admins')->where('shop_code', $code)->count()) {
                return $code;
            }
        }
        throw new \RuntimeException('店铺标识码生成失败，请重试');
    }
}
