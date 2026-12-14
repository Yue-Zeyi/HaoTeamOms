<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\Rbac;
use think\facade\Db;
use think\Request;

/**
 * 列表筛选视图（每个管理员自己的常用筛选）
 *
 * 只存筛选条件，不存权限；应用视图后仍走原有 RBAC 与数据范围。
 */
class SavedView extends BaseController
{
    private const MODULES = [
        'order'    => 'order.view',
        'product'  => 'product.view',
        'customer' => 'customer.view',
        'log'      => 'log.view',
        'risk'     => 'risk.view',
    ];

    /** GET /admin/saved-view/list?module=order */
    public function list(Request $request)
    {
        $module = $this->resolveModule((string) $request->get('module', 'order'));
        if ($module === null) {
            return json_fail(422, '不支持的视图模块');
        }
        if ($deny = Rbac::guard($request, self::MODULES[$module])) {
            return $deny;
        }
        $rows = Db::name('admin_saved_views')
            ->where('admin_id', (int) $request->adminId)
            ->where('module', $module)
            ->order('is_default', 'desc')
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()->toArray();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['is_default'] = (int) $row['is_default'];
            $row['sort'] = (int) $row['sort'];
            $row['query'] = $this->decodeQuery($row['query_json'] ?? null);
            unset($row['query_json']);
        }
        unset($row);
        return json_ok(['list' => $rows]);
    }

    /** POST /admin/saved-view/save {id?, module, name, query, is_default?} */
    public function save(Request $request)
    {
        $module = $this->resolveModule((string) $request->post('module', 'order'));
        if ($module === null) {
            return json_fail(422, '不支持的视图模块');
        }
        if ($deny = Rbac::guard($request, self::MODULES[$module])) {
            return $deny;
        }

        $adminId = (int) $request->adminId;
        $id = (int) $request->post('id', 0);
        $name = trim((string) $request->post('name', ''));
        if ($name === '') {
            return json_fail(422, '请输入视图名称');
        }
        if (mb_strlen($name) > 30) {
            return json_fail(422, '视图名称最多 30 个字');
        }
        $query = $request->post('query', []);
        if (!is_array($query)) {
            return json_fail(422, '筛选条件格式不正确');
        }
        $queryJson = json_encode($query, JSON_UNESCAPED_UNICODE);
        if ($queryJson === false || strlen($queryJson) > 20000) {
            return json_fail(422, '筛选条件过大，请减少筛选字段');
        }

        $dupe = Db::name('admin_saved_views')
            ->where('admin_id', $adminId)
            ->where('module', $module)
            ->where('name', $name)
            ->when($id > 0, fn($q) => $q->where('id', '<>', $id))
            ->find();
        if ($dupe) {
            return json_fail(422, '视图名称已存在');
        }

        $isDefault = (int) $request->post('is_default', 0) === 1 ? 1 : 0;
        $now = date('Y-m-d H:i:s');

        if ($id > 0) {
            $row = Db::name('admin_saved_views')
                ->where('id', $id)->where('admin_id', $adminId)->where('module', $module)->find();
            if (!$row) {
                return json_fail(404, '视图不存在');
            }
            Db::name('admin_saved_views')->where('id', $id)->update([
                'name' => $name,
                'query_json' => $queryJson,
                'is_default' => $isDefault,
                'updated_at' => $now,
            ]);
        } else {
            $count = Db::name('admin_saved_views')
                ->where('admin_id', $adminId)->where('module', $module)->count();
            if ($count >= 20) {
                return json_fail(422, '每个模块最多保存 20 个视图');
            }
            $maxSort = (int) Db::name('admin_saved_views')
                ->where('admin_id', $adminId)->where('module', $module)->max('sort');
            $id = (int) Db::name('admin_saved_views')->insertGetId([
                'admin_id' => $adminId,
                'module' => $module,
                'name' => $name,
                'query_json' => $queryJson,
                'is_default' => $isDefault,
                'sort' => $maxSort + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if ($isDefault === 1) {
            Db::name('admin_saved_views')
                ->where('admin_id', $adminId)->where('module', $module)->where('id', '<>', $id)
                ->update(['is_default' => 0, 'updated_at' => $now]);
        }

        return json_ok(['id' => $id], '已保存');
    }

    /** POST /admin/saved-view/delete {id} */
    public function delete(Request $request)
    {
        $id = (int) $request->post('id', 0);
        $row = Db::name('admin_saved_views')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '视图不存在');
        }
        $module = $this->resolveModule((string) ($row['module'] ?? ''));
        if ($module === null) {
            return json_fail(422, '不支持的视图模块');
        }
        if ($deny = Rbac::guard($request, self::MODULES[$module])) {
            return $deny;
        }
        if ((int) $row['admin_id'] !== (int) $request->adminId) {
            return json_fail(403, '无权删除该视图');
        }
        Db::name('admin_saved_views')->where('id', $id)->delete();
        return json_ok(['id' => $id], '已删除');
    }

    /** POST /admin/saved-view/default {id} */
    public function setDefault(Request $request)
    {
        $id = (int) $request->post('id', 0);
        $row = Db::name('admin_saved_views')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '视图不存在');
        }
        $module = $this->resolveModule((string) ($row['module'] ?? ''));
        if ($module === null) {
            return json_fail(422, '不支持的视图模块');
        }
        if ($deny = Rbac::guard($request, self::MODULES[$module])) {
            return $deny;
        }
        if ((int) $row['admin_id'] !== (int) $request->adminId) {
            return json_fail(403, '无权操作该视图');
        }
        $now = date('Y-m-d H:i:s');
        Db::startTrans();
        try {
            Db::name('admin_saved_views')
                ->where('admin_id', (int) $request->adminId)->where('module', $module)
                ->update(['is_default' => 0, 'updated_at' => $now]);
            Db::name('admin_saved_views')->where('id', $id)
                ->update(['is_default' => 1, 'updated_at' => $now]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return json_fail(500, '设置默认视图失败');
        }
        return json_ok(['id' => $id], '已设为默认视图');
    }

    private function resolveModule(string $module): ?string
    {
        $module = strtolower(trim($module));
        return isset(self::MODULES[$module]) ? $module : null;
    }

    private function decodeQuery(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }
}
