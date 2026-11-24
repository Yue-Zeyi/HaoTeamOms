<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\Rbac;
use app\service\channel\ChannelManager;
use app\service\http\ChannelHttpException;
use app\service\ImageStore;
use think\facade\Db;
use think\Request;

/**
 * 产品管理：本地 CRUD + 上游产品导入
 */
class Product extends BaseController
{
    /** GET /admin/product/list 分页 + 筛选 */
    public function list(Request $request)
    {
        if ($deny = Rbac::guard($request, 'product.view')) {
            return $deny;
        }
        $query = Db::name('products');

        // 独立字段筛选（支持多条件组合）
        $title = trim((string) $request->get('title', ''));
        if ($title !== '') {
            $query->whereLike('title', "%{$title}%");
        }
        $productCode = trim((string) $request->get('productCode', ''));
        if ($productCode !== '') {
            $query->whereLike('channel_product_code', "%{$productCode}%");
        }
        /**
         * 关键词：标题 / 描述（subtitle）/ 卖点标签 模糊匹配
         *
         * 上游编码有独立的精确/模糊筛选框（productCode），不并进关键词，
         * 否则搜「567」会同时命中编码与标题，结果不可控。
         * selling_points 是 JSON 数组，LIKE 匹配足够（数据量小、非主查询）。
         */
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $like = "%{$keyword}%";
                $q->whereLike('title', $like)
                  ->whereOr('subtitle', 'like', $like)
                  ->whereOr('selling_points', 'like', $like);
            });
        }
        foreach (['status' => 0, 'product_type' => 1, 'operator' => 1, 'channel_id' => 0] as $field => $isString) {
            $val = $request->get($field);
            if ($val !== null && $val !== '') {
                $query->where($field, $isString ? (string) $val : (int) $val);
            }
        }
        // 结算模式 / 是否需三照 / 是否需选号 / 来源类型
        foreach (['rebateType' => 'rebate_type', 'needPhoto' => 'need_idcard_photos',
                  'needSelect' => 'need_select_number', 'sourceType' => 'source_type'] as $param => $field) {
            $val = $request->get($param, '');
            if ($val !== '' && $val !== null) {
                $query->where($field, (int) $val);
            }
        }
        // 月租区间
        $feeMin = (string) $request->get('feeMin', '');
        $feeMax = (string) $request->get('feeMax', '');
        if ($feeMin !== '') {
            $query->where('monthly_fee', '>=', (float) $feeMin);
        }
        if ($feeMax !== '') {
            $query->where('monthly_fee', '<=', (float) $feeMax);
        }
        // 佣金区间
        $cMin = (string) $request->get('commissionMin', '');
        $cMax = (string) $request->get('commissionMax', '');
        if ($cMin !== '') {
            $query->where('upstream_commission', '>=', (float) $cMin);
        }
        if ($cMax !== '') {
            $query->where('upstream_commission', '<=', (float) $cMax);
        }
        // 上游在售状态
        $upStatus = (string) $request->get('upstreamStatus', '');
        if ($upStatus !== '') {
            $query->where('upstream_status', (int) $upStatus);
        }

        // ---- 以下为「产品管理」筛选完善新增 ----

        // 下单验证方式：0无 1短信 2三要素 3两者都要
        $verifyMode = (string) $request->get('verifyMode', '');
        if ($verifyMode !== '') {
            $query->where('verify_mode', (int) $verifyMode);
        }

        // 第四照：1需要 0不需要
        $needPhoto4 = (string) $request->get('needPhoto4', '');
        if ($needPhoto4 !== '') {
            $query->where('need_photo4', (int) $needPhoto4);
        }

        // 归属地（模糊）
        $location = trim((string) $request->get('location', ''));
        if ($location !== '') {
            $query->whereLike('location_desc', "%{$location}%");
        }

        // 可发省份
        // 语义：全国可发（service_regions 为 NULL 或空对象）也算命中，
        // 因为运营问的是「这个省能卖哪些产品」，全国可发的当然能卖。
        // JSON_CONTAINS_PATH 用于判断是否明确包含该省。
        $province = trim((string) $request->get('province', ''));
        if ($province !== '') {
            $query->where(function ($q) use ($province) {
                $q->whereNull('service_regions')
                  ->whereOr('service_regions', '')
                  ->whereOr('service_regions', '[]')
                  ->whereOr('service_regions', '{}')
                  ->whereOrRaw('JSON_LENGTH(service_regions) = 0')
                  ->whereOrRaw(
                      'JSON_CONTAINS_PATH(service_regions, "one", ?)',
                      ['$."' . str_replace('"', '', $province) . '"']
                  );
            });
        }

        // 客户年龄：产品能覆盖该年龄即可（区间重叠判定，不是简单的 >= / <=）
        $age = (string) $request->get('age', '');
        if ($age !== '') {
            $a = (int) $age;
            // age_min 为空视为不限下限，age_max 为空视为不限上限
            $query->where(function ($q) use ($a) {
                $q->whereNull('age_min')->whereOr('age_min', '<=', $a);
            })->where(function ($q) use ($a) {
                $q->whereNull('age_max')->whereOr('age_max', '>=', $a);
            });
        }

        // 销售价区间（0=免费申领）
        $priceMin = (string) $request->get('priceMin', '');
        $priceMax = (string) $request->get('priceMax', '');
        if ($priceMin !== '') {
            $query->where('sale_price', '>=', (float) $priceMin);
        }
        if ($priceMax !== '') {
            $query->where('sale_price', '<=', (float) $priceMax);
        }

        // 创建时间区间
        $createdStart = trim((string) $request->get('createdStart', ''));
        $createdEnd = trim((string) $request->get('createdEnd', ''));
        if ($createdStart !== '') {
            $query->where('created_at', '>=', $createdStart . ' 00:00:00');
        }
        if ($createdEnd !== '') {
            $query->where('created_at', '<=', $createdEnd . ' 23:59:59');
        }

        // 定时下架：1已设置 / 0未设置
        $hasTakeDown = (string) $request->get('hasTakeDown', '');
        if ($hasTakeDown === '1') {
            $query->whereNotNull('take_down_time');
        } elseif ($hasTakeDown === '0') {
            $query->whereNull('take_down_time');
        }

        $page    = max(1, (int) $request->get('page', 1));
        $pageSize = min(50, max(1, (int) $request->get('pageSize', 15)));

        $total = (clone $query)->count();
        $list  = $query->order('sort', 'desc')->order('id', 'desc')
            ->page($page, $pageSize)
            ->field($this->listFields())
            ->select()
            ->each(function (&$row) {
                $row['selling_points'] = $this->decode($row['selling_points'] ?? null);
                $row['cover_img']      = (string) ($row['cover_img'] ?? '');
                $row['rebateText']     = [1 => '月返', 2 => '秒返'][(int) ($row['rebate_type'] ?? 0)] ?? '';
                $row['statusText']     = [0 => '草稿', 1 => '上架', 2 => '下架'][(int) $row['status']] ?? '';
                $row['typeText']       = ($row['product_type'] ?? '') === 'sim' ? '号卡' : '宽带';
                $row['sourceText']     = (int) $row['source_type'] === 2 ? '上游导入' : '本地创建';
                $row['operatorText']   = ['mobile' => '移动', 'unicom' => '联通', 'telecom' => '电信', 'broadcast' => '广电'][$row['operator'] ?? ''] ?? '';
                $row['channelName']    = (int) $row['channel_id'] > 0
                    ? (string) (Db::name('channels')->where('id', $row['channel_id'])->value('name') ?? '') : '';
                unset($row['detail_images'], $row['upstream_raw']);
                return $row;
            });

        return json_ok(['list' => $list, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
    }

    /** GET /admin/product/detail?id= */
    public function detail(Request $request)
    {
        if ($deny = Rbac::guard($request, 'product.view')) {
            return $deny;
        }
        $row = Db::name('products')->where('id', (int) $request->get('id', 0))->find();
        if (!$row) {
            return json_fail(404, '产品不存在');
        }
        foreach (['selling_points', 'detail_images', 'service_regions', 'upstream_raw'] as $f) {
            $row[$f] = $this->decode($row[$f] ?? null);
        }
        return json_ok($row);
    }

    /** POST /admin/product/save 新增或编辑（编辑为部分更新：只改请求中携带的字段） */
    public function save(Request $request)
    {
        $data = $request->post();
        $id   = (int) ($data['id'] ?? 0);
        $isNew = $id <= 0;

        // 字段名 → 转换类型：str 文本截断 / nstr 空转NULL / int / int01 布尔转0/1 / jsonArr / jsonObj / dec
        $fieldMap = [
            'product_type' => 'str100', 'title' => 'str100', 'subtitle' => 'str200',
            'operator' => 'nstr', 'cover_img' => 'nstr',
            'detail_images' => 'jsonArr', 'selling_points' => 'jsonStrArr', 'sort' => 'int',
            'monthly_fee' => 'dec', 'data_general' => 'nstr50', 'data_directional' => 'nstr50',
            'voice_minutes' => 'nstr50', 'contract_period' => 'nstr50',
            'age_min' => 'intNull', 'age_max' => 'intNull',
            'rebate_type' => 'intNull', 'settlement_note' => 'nstr255', 'channel_note' => 'nstr255', 'sale_price' => 'dec2', 'verify_mode' => 'int',
            // 佣金可由运营手工调整（上游快照只是导入时的初始值）
            'upstream_commission' => 'dec2', 'commission' => 'dec2',
            'need_select_number' => 'int01', 'need_sms_code' => 'int01',
            // 选号接口专用编码（留空则用 channel_product_code）
            'select_number_code' => 'nstr50',
            'need_idcard_photos' => 'int01', 'need_photo4' => 'int01',
            'photo4_title' => 'nstr100', 'photo4_prompt' => 'nstr255',
            // 自定义照片示例图（三照示例图是系统级统一配置，不进产品表）
            'photo4_demo' => 'nstr255',
            'service_regions' => 'jsonObj',
            'activation_desc' => 'textNull', 'first_charge_desc' => 'textNull', 'delivery_desc' => 'textNull', 'detail_content' => 'textNull',
            'delivery_method' => 'nstr50', 'status' => 'int',
            'take_down_time' => 'nstr',
            // 上游关联（留空 = 纯本地产品）
            'channel_id' => 'intNull', 'channel_product_code' => 'nstr50',
        ];

        // 编辑（id>0）为部分更新：仅校验携带的字段；新建 title 必填
        try {
            validate(array_key_exists('id', $data)
                ? ['title|标题' => 'max:100']
                : ['title|标题' => 'require|max:100'])->check($data);
        } catch (\think\exception\ValidateException $e) {
            return json_fail(422, $e->getError());
        }
        if (isset($data['age_min'], $data['age_max']) && (int) $data['age_min'] > (int) $data['age_max']) {
            return json_fail(422, '年龄下限不能大于上限');
        }

        $row = [];
        foreach ($fieldMap as $field => $type) {
            if (!array_key_exists($field, $data)) {
                continue; // 未携带的字段不覆盖
            }
            $row[$field] = $this->cast($data[$field], $type);
        }
        if ($row === []) {
            return json_fail(422, '没有可保存的字段');
        }

        // 上游关联校验：选了渠道就必须填上游编码
        if (array_key_exists('channel_id', $row)) {
            if (!empty($row['channel_id'])) {
                $ch = Db::name('channels')->where('id', (int) $row['channel_id'])->find();
                if (!$ch) {
                    return json_fail(422, '选中的上游渠道不存在');
                }
                if (empty($row['channel_product_code'])) {
                    return json_fail(422, '选择上游渠道后必须填写「上游产品编码」');
                }
                $row['source_type'] = 2; // 上游产品
            } else {
                $row['channel_id'] = null;
                $row['channel_product_code'] = null;
                $row['source_type'] = 1; // 纯本地
            }
        }

        if ($id > 0) {
            $oldProduct = Db::name('products')->where('id', $id)->find();
            if (!$oldProduct) {
                return json_fail(404, '产品不存在');
            }
            Db::name('products')->where('id', $id)->update($row);

            /**
             * 换图后清理不再被引用的旧文件，避免存储里堆孤儿文件。
             *
             * 注意：必须在 update 之后调用 —— ImageGc::referenced() 会查 products 表，
             * 更新前的数据还在库里时会命中自己，导致永远删不掉。
             */
            \app\service\ImageGc::gcProductImages($oldProduct, $row);
        } else {
            // 新建必填项
            if (!isset($row['product_type']) || !in_array($row['product_type'], ['sim', 'broadband'], true)) {
                return json_fail(422, 'product_type 必填（sim/broadband）');
            }
            $row['source_type'] = $row['source_type'] ?? 1;
            $row['status']      = $row['status'] ?? 0;
            $id = (int) Db::name('products')->insertGetId($row);
        }

        // 审计
        \app\service\AuditLog::write(
            $request,
            $isNew ? 'product.create' : 'product.update',
            $isNew ? '新建产品' : '编辑产品',
            [
                'title'   => (string) ($row['title'] ?? ''),
                'status'  => $row['status'] ?? null,
                'fields'  => array_keys($row),
            ],
            ['category' => 'product', 'target_type' => 'product', 'target_id' => (int) $id]
        );

        return json_ok(['id' => $id]);
    }

    /** POST /admin/product/del（有订单引用时拒绝） */
    public function del(Request $request)
    {
        $id = (int) $request->post('id', 0);
        $used = Db::name('orders')->where('product_id', $id)->count();
        if ($used > 0) {
            return json_fail(422, "该产品已有 {$used} 笔订单，禁止删除，可下架处理");
        }
        $product = Db::name('products')->where('id', $id)->find();
        Db::name('products')->where('id', $id)->delete();

        // 先删记录再清图（referenced 会查表，顺序反了会永远删不掉）
        if ($product) {
            \app\service\ImageGc::gcDeletedProduct($product);
        }
        return json_ok();
    }

    /** POST /admin/product/status 上下架 body: {id, status: 1|2} */
    public function status(Request $request)
    {
        $id     = (int) $request->post('id', 0);
        $status = (int) $request->post('status', 0);
        if (!in_array($status, [1, 2], true)) {
            return json_fail(422, 'status 仅支持 1上架 2下架');
        }
        Db::name('products')->where('id', $id)->update(['status' => $status]);
        \app\service\AuditLog::write($request, 'product.status', '变更产品上下架状态', [
            'status'     => $status,
            'statusText' => [1 => '上架', 2 => '下架'][$status] ?? '',
        ], ['category' => 'product', 'target_type' => 'product', 'target_id' => $id]);
        return json_ok();
    }

    /**
     * GET /admin/product/import-list 上游产品列表（标准化后返回，标记已导入）
     * 参数：channel_id, page, pageSize
     */
    public function importList(Request $request)
    {
        if ($deny = Rbac::guard($request, 'product.import')) {
            return $deny;
        }
        $channelId = (int) $request->get('channel_id', 0);
        try {
            $channel = ChannelManager::makeById($channelId);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        }

        $page = max(1, (int) $request->get('page', 1));
        $pageSize = min(20, max(1, (int) $request->get('pageSize', 10))); // 上游单次最大20

        try {
            $res = $channel->queryProducts($page, $pageSize, ['isOnSale' => 1]);
        } catch (ChannelHttpException $e) {
            return json_fail(500, '上游拉取失败: ' . $e->getMessage());
        }

        // 已导入判定按「渠道账户 + 产品编码」隔离（同上游不同账户的产品编码可能重复）
        $importedCodes = Db::name('products')
            ->where('source_type', 2)
            ->where('channel_id', $channelId)
            ->column('channel_product_code');
        $list = array_map(function ($raw) use ($channel, $importedCodes) {
            $draft = $channel->normalizeProduct($raw);
            $draft['imported'] = in_array($draft['channel_product_code'], $importedCodes, true);
            return $draft;
        }, $res['list']);

        return json_ok(['list' => $list, 'total' => $res['total'], 'page' => $page]);
    }

    /**
     * POST /admin/product/import 导入单个上游产品为本地草稿
     * body: {channel_id, product_code}
     */
    public function import(Request $request)
    {
        $channelId = (int) $request->post('channel_id', 0);
        $code      = trim((string) $request->post('product_code', ''));
        if ($code === '') {
            return json_fail(422, 'product_code 不能为空');
        }

        try {
            $channel = ChannelManager::makeById($channelId);
        } catch (\InvalidArgumentException $e) {
            return json_fail(422, $e->getMessage());
        }

        // 同一渠道账户下产品编码不可重复（不同账户可以有相同编码）
        $exists = Db::name('products')
            ->where('channel_id', $channelId)
            ->where('channel_product_code', $code)
            ->count();
        if ($exists) {
            return json_fail(422, "该账户下产品 {$code} 已导入过，请勿重复导入");
        }

        // 上游按产品编码精确查单个
        try {
            $res = $channel->queryProducts(1, 1, ['productNumber' => $code, 'isOnSale' => 1]);
        } catch (ChannelHttpException $e) {
            return json_fail(500, '上游拉取失败: ' . $e->getMessage());
        }
        if (!count($res['list'])) {
            return json_fail(404, "上游产品 {$code} 不存在或已下架");
        }
        $draft = $channel->normalizeProduct($res['list'][0]);

        // 图片转存（失败回退使用原始 URL，不阻塞导入）
        try {
            if (!empty($draft['cover_img'])) {
                $draft['cover_img'] = ImageStore::saveFromUrl($draft['cover_img']);
            }
            $detailImages = [];
            foreach ((array) ($draft['detail_images'] ?? []) as $imgUrl) {
                try {
                    $detailImages[] = ImageStore::saveFromUrl((string) $imgUrl);
                } catch (\Throwable) {
                    $detailImages[] = (string) $imgUrl; // 转存失败用原链
                }
            }
            $draft['detail_images'] = $detailImages;
        } catch (\Throwable $e) {
            // 封面转存失败保留原 URL
        }

        $now = date('Y-m-d H:i:s');
        $id = (int) Db::name('products')->insertGetId([
            'product_type'        => $draft['product_type'],
            'title'               => $draft['title'],
            'subtitle'            => $draft['subtitle'],
            'operator'            => $draft['operator'],
            'cover_img'           => $draft['cover_img'],
            'detail_images'       => json_encode($draft['detail_images'], JSON_UNESCAPED_UNICODE),
            'selling_points'      => json_encode([], JSON_UNESCAPED_UNICODE),
            'contract_period'     => $draft['contract_period'],
            'age_min'             => $draft['age_min'],
            'age_max'             => $draft['age_max'],
            'rebate_type'         => $draft['rebate_type'],
            'settlement_note'     => $draft['settlement_note'],
            'upstream_commission' => $draft['upstream_commission'],
            'source_type'         => 2,
            'channel_id'          => $channelId,
            'channel_product_code' => $draft['channel_product_code'],
            'upstream_raw'        => json_encode($draft['upstream_raw'], JSON_UNESCAPED_UNICODE),
            'location_desc'       => $draft['location_desc'],
            'delivery_method'     => $draft['delivery_method'],
            'need_select_number'  => $draft['need_select_number'],
            'need_sms_code'       => $draft['need_sms_code'],
            // 上游要求短信验证 → 自动开启 C 端短信验证（verify_mode=1），避免两处语义打架
            'verify_mode'         => !empty($draft['need_sms_code']) ? 1 : 0,
            'need_idcard_photos'  => $draft['need_idcard_photos'],
            'need_photo4'         => $draft['need_photo4'],
            'photo4_title'        => $draft['photo4_title'],
            'photo4_prompt'       => $draft['photo4_prompt'],
            'status'              => 0, // 草稿，编辑后再上架
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);
        return json_ok(['id' => $id, 'title' => $draft['title']]);
    }

    // ---------- 内部工具 ----------

    private function listFields(): string
    {
        return 'id, product_type, title, subtitle, selling_points, operator, cover_img, detail_images,
            sort, sold_count, monthly_fee, data_general, data_directional, voice_minutes, contract_period,
            age_min, age_max, rebate_type, settlement_note, channel_note, sale_price, verify_mode, upstream_commission,
            source_type, channel_id, channel_product_code, upstream_status, location_desc,
            need_select_number, select_number_code, need_sms_code, need_idcard_photos, need_photo4,
            photo4_title, photo4_prompt, photo4_demo,
            service_regions, delivery_method,
            activation_desc, first_charge_desc, delivery_desc, detail_content,
            status, auto_push, take_down_time, created_at, updated_at';
    }

    private function decode(mixed $value): mixed
    {
        return is_string($value) ? (json_decode($value, true) ?? $value) : $value;
    }

    /** 按字段类型规整值 */
    private function cast(mixed $value, string $type): mixed
    {
        return match ($type) {
            'str100'  => mb_substr(trim((string) $value), 0, 100),
            'str200'  => mb_substr(trim((string) $value), 0, 200),
            'nstr'    => trim((string) $value) === '' ? null : trim((string) $value),
            'nstr50'  => trim((string) $value) === '' ? null : mb_substr(trim((string) $value), 0, 50),
            'nstr100' => trim((string) $value) === '' ? null : mb_substr(trim((string) $value), 0, 100),
            'nstr255' => trim((string) $value) === '' ? null : mb_substr(trim((string) $value), 0, 255),
            'textNull' => trim((string) $value) === '' ? null : (string) $value,
            'int'     => (int) $value,
            'intNull' => $value === null || $value === '' ? null : (int) $value,
            'int01'   => !empty($value) ? 1 : 0,
            'dec'     => $value === null || $value === '' ? null : round((float) $value, 2),
            'dec2'    => round((float) ($value ?? 0), 2),
            'jsonArr' => json_encode(array_values((array) $value), JSON_UNESCAPED_UNICODE),
            'jsonStrArr' => json_encode(array_values(array_map('strval', (array) $value)), JSON_UNESCAPED_UNICODE),
            'jsonObj' => ($value === null || $value === '' || $value === []) ? null : json_encode($value, JSON_UNESCAPED_UNICODE),
            default   => $value,
        };
    }
}
