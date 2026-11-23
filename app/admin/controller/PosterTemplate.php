<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AuditLog;
use app\service\Rbac;
use app\service\SettingService;
use think\facade\Db;
use think\Request;

/**
 * 海报模板：每个用户可上传自己的底图并框选二维码/主图区域
 *
 * type: 1=店铺海报  2=产品海报
 * 坐标全部用 0-1 比例存储，换任何尺寸的底图都能自动换算。
 * 用户没有自定义模板时，回落到系统默认（settings.poster_config + storage/poster/*.png）。
 */
class PosterTemplate extends BaseController
{
    /** 每人每种类型最多 5 套 */
    private const MAX_PER_TYPE = 5;

    /** 系统默认模板（虚拟项，不可编辑/删除） */
    private const SYS_DEFAULTS = [
        1 => [
            'shop_bg'    => '/storage/poster/shop-default.png',
            'shop_qr'    => ['x' => 0.241, 'y' => 0.343, 'w' => 0.515, 'h' => 0.362],
        ],
        2 => [
            'product_bg'  => '/storage/poster/product-default.png',
            'product_qr'  => ['x' => 0.011, 'y' => 0.742, 'w' => 0.354, 'h' => 0.250],
            'product_img' => ['x' => 0.05,  'y' => 0.03,  'w' => 0.90,  'h' => 0.66],
        ],
    ];

    /**
     * GET /admin/posterTpl/list?type=1&adminId=2
     * 返回：系统默认 + 该用户的自定义模板
     */
    public function list(Request $request)
    {
        $type = (int) $request->get('type', 1);
        if (!in_array($type, [1, 2], true)) {
            return json_fail(422, 'type 仅支持 1店铺 2产品');
        }
        $adminId = (int) $request->get('adminId', 0) ?: (int) $request->adminId;
        if ($adminId !== (int) $request->adminId) {
            if ($deny = Rbac::guard($request, 'admin.view')) {
                return $deny;
            }
        }

        // 系统默认（从 settings 读实际配置，保证超管改过底图后一致）
        $cfg = SettingService::get('poster_config', []);
        if (!is_array($cfg) || $cfg === []) {
            $cfg = [];
        }
        $cfg = array_replace_recursive(self::SYS_DEFAULTS[$type], $cfg);

        $sys = $type === 1
            ? [
                'id'        => 0,
                'name'      => '系统默认',
                'type'      => 1,
                'bg_image'  => (string) ($cfg['shop_bg'] ?? self::SYS_DEFAULTS[1]['shop_bg']),
                'bg_width'  => 800,
                'bg_height' => 1100,
                'qr_box'    => self::boxes($cfg['shop_qr'] ?? self::SYS_DEFAULTS[1]['shop_qr']),
                'img_box'   => null,
                'fill_mode' => 'contain',
                'is_system' => true,
                'is_default'=> false,
            ]
            : [
                'id'        => 0,
                'name'      => '系统默认',
                'type'      => 2,
                'bg_image'  => (string) ($cfg['product_bg'] ?? self::SYS_DEFAULTS[2]['product_bg']),
                'bg_width'  => 800,
                'bg_height' => 1100,
                'qr_box'    => self::boxes($cfg['product_qr'] ?? self::SYS_DEFAULTS[2]['product_qr']),
                'img_box'   => self::boxes($cfg['product_img'] ?? self::SYS_DEFAULTS[2]['product_img']),
                'fill_mode' => 'contain',
                'is_system' => true,
                'is_default'=> false,
            ];

        $rows = Db::name('poster_templates')
            ->where('owner_id', $adminId)
            ->where('type', $type)
            ->where('status', 1)
            ->order('is_default', 'desc')->order('id', 'desc')
            ->select()->toArray();

        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->format($r);
        }

        return json_ok([
            'list'      => array_merge([$sys], $list),
            'max'       => self::MAX_PER_TYPE,
            'used'      => count($list),
        ]);
    }

    /**
     * POST /admin/posterTpl/save 新建/编辑
     * body: {id?, type, name, bg_image, bg_width?, bg_height?, qr_box, img_box?, fill_mode?}
     */
    public function save(Request $request)
    {
        $id      = (int) $request->post('id', 0);
        $type    = (int) $request->post('type', 0);
        $name    = trim((string) $request->post('name', ''));
        $bgImage = trim((string) $request->post('bg_image', ''));
        $bgW     = (int) $request->post('bg_width', 0);
        $bgH     = (int) $request->post('bg_height', 0);
        $qrBox   = $request->post('qr_box', []);
        $imgBox  = $request->post('img_box', null);
        $fill    = (string) $request->post('fill_mode', 'contain');

        if (!in_array($type, [1, 2], true)) {
            return json_fail(422, 'type 仅支持 1店铺 2产品');
        }
        if ($name === '') {
            return json_fail(422, '请填写模板名称');
        }
        if (mb_strlen($name) > 50) {
            return json_fail(422, '模板名称最多 50 字');
        }
        if ($bgImage === '') {
            return json_fail(422, '请先上传底图');
        }
        if (!is_array($qrBox) || !$this->validBox($qrBox)) {
            return json_fail(422, '二维码区域不合法');
        }
        if ($type === 2 && (!is_array($imgBox) || !$this->validBox($imgBox))) {
            return json_fail(422, '产品主图区域不合法');
        }
        if (!in_array($fill, ['contain', 'cover'], true)) {
            $fill = 'contain';
        }

        $payload = [
            'type'       => $type,
            'name'       => $name,
            'bg_image'   => $bgImage,
            'bg_width'   => $bgW > 0 ? $bgW : null,
            'bg_height'  => $bgH > 0 ? $bgH : null,
            'qr_box'     => json_encode($this->normBox($qrBox), JSON_UNESCAPED_UNICODE),
            'img_box'    => $type === 2 ? json_encode($this->normBox($imgBox), JSON_UNESCAPED_UNICODE) : null,
            'fill_mode'  => $fill,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if ($id > 0) {
            $row = Db::name('poster_templates')->where('id', $id)->find();
            if (!$row) {
                return json_fail(404, '模板不存在');
            }
            if ((int) $row['owner_id'] !== (int) $request->adminId) {
                return json_fail(403, '无权修改别人的模板');
            }
            Db::name('poster_templates')->where('id', $id)->update($payload);

            // 换底图后清理旧图（必须在 update 之后，否则 referenced 会命中自己）
            \app\service\ImageGc::gcSettingImages(
                ['bg_image' => (string) $row['bg_image']],
                ['bg_image' => $bgImage],
                "海报模板换底图 #{$id}"
            );

            AuditLog::write($request, 'poster.tpl_update', '更新海报模板', [
                'name' => $name, 'type' => $type,
            ], ['category' => 'setting', 'target_type' => 'poster_tpl', 'target_id' => $id]);
            return json_ok(['id' => $id]);
        }

        // 新建：数量限制
        $used = Db::name('poster_templates')
            ->where('owner_id', (int) $request->adminId)
            ->where('type', $type)->where('status', 1)->count();
        if ($used >= self::MAX_PER_TYPE) {
            return json_fail(422, '每类最多创建 ' . self::MAX_PER_TYPE . ' 套模板，请先删除不用的');
        }

        $payload['owner_id']   = (int) $request->adminId;
        $payload['is_default'] = $used === 0 ? 1 : 0;   // 第一套自动设默认
        $payload['status']     = 1;
        $payload['created_at'] = date('Y-m-d H:i:s');
        $newId = (int) Db::name('poster_templates')->insertGetId($payload);

        AuditLog::write($request, 'poster.tpl_create', '新建海报模板', [
            'name' => $name, 'type' => $type,
        ], ['category' => 'setting', 'target_type' => 'poster_tpl', 'target_id' => $newId]);

        return json_ok(['id' => $newId]);
    }

    /** POST /admin/posterTpl/del {id} */
    public function del(Request $request)
    {
        $id  = (int) $request->post('id', 0);
        $row = Db::name('poster_templates')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '模板不存在');
        }
        if ((int) $row['owner_id'] !== (int) $request->adminId) {
            return json_fail(403, '无权删除别人的模板');
        }
        Db::name('poster_templates')->where('id', $id)->delete();

        // 删模板后清理底图（先删记录，再清文件）
        \app\service\ImageGc::deleteIfOrphan((string) $row['bg_image'], "删除海报模板 #{$id}");

        // 若删的是默认模板，把剩下的第一套设为默认
        if ((int) $row['is_default'] === 1) {
            $next = Db::name('poster_templates')
                ->where('owner_id', (int) $row['owner_id'])
                ->where('type', (int) $row['type'])->where('status', 1)
                ->order('id', 'desc')->value('id');
            if ($next) {
                Db::name('poster_templates')->where('id', (int) $next)->update(['is_default' => 1]);
            }
        }

        AuditLog::write($request, 'poster.tpl_delete', '删除海报模板', [
            'name' => $row['name'],
        ], ['category' => 'setting', 'target_type' => 'poster_tpl', 'target_id' => $id]);

        return json_ok();
    }

    /** POST /admin/posterTpl/setDefault {id} */
    public function setDefault(Request $request)
    {
        $id  = (int) $request->post('id', 0);
        $row = Db::name('poster_templates')->where('id', $id)->find();
        if (!$row) {
            return json_fail(404, '模板不存在');
        }
        if ((int) $row['owner_id'] !== (int) $request->adminId) {
            return json_fail(403, '无权操作别人的模板');
        }
        Db::name('poster_templates')
            ->where('owner_id', (int) $row['owner_id'])
            ->where('type', (int) $row['type'])
            ->update(['is_default' => 0]);
        Db::name('poster_templates')->where('id', $id)->update(['is_default' => 1]);
        return json_ok();
    }

    /* ---------------- 内部工具 ---------------- */

    private function format(array $r): array
    {
        return [
            'id'         => (int) $r['id'],
            'name'       => (string) $r['name'],
            'type'       => (int) $r['type'],
            'bg_image'   => (string) $r['bg_image'],
            'bg_width'   => $r['bg_width'] !== null ? (int) $r['bg_width'] : null,
            'bg_height'  => $r['bg_height'] !== null ? (int) $r['bg_height'] : null,
            'qr_box'     => self::boxes(is_string($r['qr_box']) ? (json_decode($r['qr_box'], true) ?: []) : []),
            'img_box'    => $r['img_box'] ? self::boxes(is_string($r['img_box']) ? (json_decode($r['img_box'], true) ?: []) : []) : null,
            'fill_mode'  => (string) ($r['fill_mode'] ?? 'contain'),
            'is_default' => (int) $r['is_default'] === 1,
            'is_system'  => false,
        ];
    }

    /** 归一化为 {x,y,w,h} 浮点 */
    private static function boxes(array $b): array
    {
        return [
            'x' => round((float) ($b['x'] ?? 0), 4),
            'y' => round((float) ($b['y'] ?? 0), 4),
            'w' => round((float) ($b['w'] ?? 0), 4),
            'h' => round((float) ($b['h'] ?? 0), 4),
        ];
    }

    private function validBox(array $b): bool
    {
        foreach (['x', 'y', 'w', 'h'] as $k) {
            if (!isset($b[$k]) || !is_numeric($b[$k])) {
                return false;
            }
        }
        // 边界与最小尺寸校验
        if ($b['w'] <= 0.02 || $b['h'] <= 0.02) {
            return false;
        }
        if ($b['x'] < 0 || $b['y'] < 0 || ($b['x'] + $b['w']) > 1.001 || ($b['y'] + $b['h']) > 1.001) {
            return false;
        }
        return true;
    }

    private function normBox(array $b): array
    {
        $x = min(1, max(0, (float) $b['x']));
        $y = min(1, max(0, (float) $b['y']));
        $w = min(1 - $x, max(0.02, (float) $b['w']));
        $h = min(1 - $y, max(0.02, (float) $b['h']));
        return [
            'x' => round($x, 4), 'y' => round($y, 4),
            'w' => round($w, 4), 'h' => round($h, 4),
        ];
    }
}
