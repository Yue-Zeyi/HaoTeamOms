<?php
declare(strict_types=1);

namespace app\service\product;

use app\service\RedirectUrl;
use RuntimeException;
use think\facade\Db;

/**
 * 产品套餐规格（轻量单选规格）
 *
 * 第一版只维护：规格名称、描述、可选上游编码、可选佣金、启停与排序。
 * 规格不单独维护月租/售价/付费周期等资费字段；未配置规格的商品保持原单规格逻辑。
 */
class ProductSpecService
{
    public const MAX_PER_PRODUCT = 100;

    /** 列表（后台详情使用；$onlyActive=true 给 C 端） */
    public static function listByProduct(int $productId, bool $onlyActive = false): array
    {
        if ($productId <= 0) {
            return [];
        }
        $query = Db::name('product_specs')->where('product_id', $productId);
        if ($onlyActive) {
            $query->where('status', 1);
        }
        $rows = $query->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
        return array_map([self::class, 'formatRow'], $rows);
    }

    /** 是否存在任何规格（包括停用） */
    public static function hasAny(int $productId): bool
    {
        return $productId > 0 && Db::name('product_specs')->where('product_id', $productId)->count() > 0;
    }

    /** 取订单可用的规格；商品配置了规格时必须选择且必须是启用状态 */
    public static function findForOrder(int $productId, int $specId): array
    {
        if (!self::hasAny($productId)) {
            if ($specId > 0) {
                throw new RuntimeException('规格不存在或不属于当前商品');
            }
            return [];
        }
        if ($specId <= 0) {
            throw new RuntimeException('请选择套餐规格');
        }
        $row = Db::name('product_specs')
            ->where('id', $specId)
            ->where('product_id', $productId)
            ->find();
        if (!$row) {
            throw new RuntimeException('所选套餐规格不存在或不属于当前商品');
        }
        if ((int) ($row['status'] ?? 0) !== 1) {
            throw new RuntimeException('所选套餐规格已停用，请重新选择');
        }
        return self::formatRow($row);
    }

    /**
     * 规格输入标准化 + 校验
     *
     * @return array<int, array<string, mixed>>
     */
    public static function normalizeInput(mixed $raw, int $productId): array
    {
        if (!is_array($raw)) {
            throw new RuntimeException('规格数据格式不正确');
        }
        if (count($raw) > self::MAX_PER_PRODUCT) {
            throw new RuntimeException('单个商品最多配置 ' . self::MAX_PER_PRODUCT . ' 个规格');
        }

        $existing = [];
        if ($productId > 0) {
            $existing = Db::name('product_specs')
                ->where('product_id', $productId)
                ->column('id,spec_name', 'id');
        }

        $rows = [];
        $seenNames = [];
        $incomingIds = [];
        foreach (array_values($raw) as $index => $item) {
            if (!is_array($item)) {
                throw new RuntimeException('规格数据格式不正确');
            }
            $name = trim((string) ($item['spec_name'] ?? ''));
            if ($name === '') {
                throw new RuntimeException('请填写规格名称');
            }
            if (mb_strlen($name) > 100) {
                throw new RuntimeException('规格名称不能超过 100 个字符');
            }
            $nameKey = mb_strtolower($name, 'UTF-8');
            if (isset($seenNames[$nameKey])) {
                throw new RuntimeException('规格名称不能重复：' . $name);
            }
            $seenNames[$nameKey] = true;

            $desc = trim((string) ($item['spec_desc'] ?? ''));
            if (mb_strlen($desc) > 255) {
                throw new RuntimeException('规格描述不能超过 255 个字符');
            }
            $upstream = trim((string) ($item['upstream_code'] ?? ''));
            if (mb_strlen($upstream) > 100) {
                throw new RuntimeException('规格上游编码不能超过 100 个字符');
            }
            $redirectUrl = RedirectUrl::normalize($item['redirect_url'] ?? '', '规格跳转链接');

            $commissionRaw = $item['commission'] ?? null;
            $commission = null;
            if ($commissionRaw !== null && $commissionRaw !== '') {
                if (!is_numeric($commissionRaw)) {
                    throw new RuntimeException('规格佣金必须是数字');
                }
                $commission = round((float) $commissionRaw, 2);
                if ($commission < 0) {
                    throw new RuntimeException('规格佣金不能小于 0');
                }
            }

            $id = (int) ($item['id'] ?? 0);
            if ($id > 0 && !isset($existing[$id])) {
                throw new RuntimeException('规格不存在或不属于当前商品');
            }
            if ($id > 0) {
                $incomingIds[$id] = true;
            }

            $statusRaw = $item['status'] ?? 1;
            $status = ((int) $statusRaw) === 0 ? 0 : 1;
            $sort = array_key_exists('sort', $item) && $item['sort'] !== null && $item['sort'] !== ''
                ? (int) $item['sort']
                : ($index + 1) * 10;

            $rows[] = [
                'id' => $id > 0 ? $id : 0,
                'product_id' => $productId,
                'spec_name' => $name,
                'spec_desc' => $desc === '' ? null : $desc,
                'upstream_code' => $upstream === '' ? null : $upstream,
                'redirect_url' => $redirectUrl,
                'commission' => $commission,
                'status' => $status,
                'sort' => $sort,
            ];
        }

        // 提前校验被移除的规格是否已被订单引用，避免商品已保存后才发现不能删
        if ($productId > 0) {
            foreach ($existing as $id => $old) {
                if (isset($incomingIds[$id])) {
                    continue;
                }
                $used = Db::name('orders')->where('spec_id', $id)->count();
                if ($used > 0) {
                    throw new RuntimeException('规格「' . (string) $old['spec_name'] . '」已被订单引用，不能删除，只能停用');
                }
            }
        }

        return $rows;
    }

    /**
     * 同步商品规格（在商品保存后调用；内部事务保证规格整批成功或失败）
     *
     * 已被订单引用的规格禁止删除，只能停用。
     */
    public static function sync(int $productId, mixed $raw): void
    {
        $rows = self::normalizeInput($raw, $productId);
        $existing = Db::name('product_specs')->where('product_id', $productId)->select()->toArray();
        $existingMap = [];
        foreach ($existing as $row) {
            $existingMap[(int) $row['id']] = $row;
        }
        $incomingIds = [];
        foreach ($rows as $row) {
            if ($row['id'] > 0) {
                $incomingIds[$row['id']] = true;
            }
        }

        Db::startTrans();
        try {
            // 先删除被移除的规格（有订单引用则拒绝）
            foreach ($existingMap as $id => $old) {
                if (isset($incomingIds[$id])) {
                    continue;
                }
                $used = Db::name('orders')->where('spec_id', $id)->count();
                if ($used > 0) {
                    throw new RuntimeException('规格「' . (string) $old['spec_name'] . '」已被订单引用，不能删除，只能停用');
                }
                Db::name('product_specs')->where('id', $id)->where('product_id', $productId)->delete();
            }

            $now = date('Y-m-d H:i:s');
            // 先把待更新的已有规格临时改名，避免「A/B 改名互换」撞唯一键
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                if ($id > 0) {
                    Db::name('product_specs')
                        ->where('id', $id)
                        ->where('product_id', $productId)
                        ->update([
                            'spec_name' => '__tmp_spec_' . $id . '_' . substr(md5(uniqid('', true)), 0, 8),
                            'updated_at' => $now,
                        ]);
                }
            }
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                unset($row['id'], $row['product_id']);
                $row['updated_at'] = $now;
                if ($id > 0) {
                    Db::name('product_specs')
                        ->where('id', $id)
                        ->where('product_id', $productId)
                        ->update($row);
                } else {
                    $row['product_id'] = $productId;
                    $row['created_at'] = $now;
                    Db::name('product_specs')->insert($row);
                }
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if ($e instanceof RuntimeException) {
                throw $e;
            }
            if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), '1062')) {
                throw new RuntimeException('规格名称不能重复');
            }
            throw $e;
        }
    }

    /** 克隆商品时复制规格（不需要订单引用校验，因为新商品无订单） */
    public static function cloneForProduct(int $sourceProductId, int $targetProductId): void
    {
        $rows = Db::name('product_specs')
            ->where('product_id', $sourceProductId)
            ->order('sort', 'asc')->order('id', 'asc')
            ->select()->toArray();
        if ($rows === []) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        foreach ($rows as $row) {
            Db::name('product_specs')->insert([
                'product_id' => $targetProductId,
                'spec_name' => (string) $row['spec_name'],
                'spec_desc' => $row['spec_desc'] !== null ? (string) $row['spec_desc'] : null,
                'upstream_code' => $row['upstream_code'] !== null ? (string) $row['upstream_code'] : null,
                'redirect_url' => $row['redirect_url'] !== null ? (string) $row['redirect_url'] : null,
                'commission' => $row['commission'],
                'status' => (int) $row['status'],
                'sort' => (int) $row['sort'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /** 单行输出标准化 */
    private static function formatRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'product_id' => (int) $row['product_id'],
            'spec_name' => (string) $row['spec_name'],
            'spec_desc' => $row['spec_desc'] !== null ? (string) $row['spec_desc'] : null,
            'upstream_code' => $row['upstream_code'] !== null ? (string) $row['upstream_code'] : null,
            'redirect_url' => $row['redirect_url'] !== null ? (string) $row['redirect_url'] : null,
            'commission' => $row['commission'] !== null ? (float) $row['commission'] : null,
            'status' => (int) $row['status'],
            'sort' => (int) $row['sort'],
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }
}
