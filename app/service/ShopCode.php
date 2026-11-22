<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;

/**
 * 用户店铺标识码（专属推广链接的第一个参数）
 *
 * 设计要点（与「销售渠道」是两个完全独立的维度）：
 *   用户表 admins.shop_code   → 链接里 ?u=s1      谁推广的
 *   销售渠道 sales_channels   → 链接里 ?c=xhs001  用哪个渠道推广的
 *
 * 两者可任意组合：
 *   ?u=s1&c=xhs001  推广员 A 用小红书渠道
 *   ?u=s1           推广员 A 只分享自己的默认店铺链接（无渠道）
 *   ?c=xhs001       公共投放链接（无归属人）
 *
 * 不再为每个用户创建一条 sales_channels 记录 —— 那是把两个独立维度
 * 硬塞进一张表，既污染渠道列表，也让「删除用户要处理渠道」变得复杂。
 */
class ShopCode
{
    /** 生成规则：s + adminId（如 s1、s2），永不复用 */
    private const PREFIX = 's';

    /**
     * 确保某用户有店铺标识码（幂等）
     */
    public static function ensure(int $adminId): string
    {
        $code = (string) Db::name('admins')->where('id', $adminId)->value('shop_code');
        if ($code !== '') {
            return $code;
        }
        $code = self::uniqueCode($adminId);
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
     * 解析 ?u= 参数 → 用户信息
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

    /** 唯一 code：s{adminId}，被占则加序号 */
    private static function uniqueCode(int $adminId): string
    {
        $base = self::PREFIX . $adminId;
        if (!Db::name('admins')->where('shop_code', $base)->count()) {
            return $base;
        }
        for ($i = 2; $i <= 99; $i++) {
            $code = $base . '-' . $i;
            if (!Db::name('admins')->where('shop_code', $code)->count()) {
                return $code;
            }
        }
        return $base . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
    }
}
