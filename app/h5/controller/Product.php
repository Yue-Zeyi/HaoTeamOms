<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use think\facade\Db;
use think\Request;

/**
 * C 端：产品浏览（仅上架产品，敏感字段不出）
 */
class Product extends BaseController
{
    /** 卡片列表透出的字段（列表与详情同源，避免两处不一致） */
    private const CARD_FIELDS = 'id, product_type, title, subtitle, selling_points, operator, cover_img, '
        . 'monthly_fee, data_general, data_directional, voice_minutes, contract_period, delivery_method, '
        . 'age_min, age_max, sale_price, sold_count, location_desc, '
        . 'need_select_number, need_idcard_photos, need_photo4, verify_mode';

    /** GET /h5/product/list 卡片流列表 */
    public function list(Request $request)
    {
        $query = Db::name('products')->where('status', 1);

        // 运营商
        $operator = (string) $request->get('operator', '');
        if ($operator !== '') {
            $query->where('operator', $operator);
        }

        // 产品类型：sim 号卡 / broadband 宽带 / 空=全部
        $type = (string) $request->get('productType', '');
        if ($type !== '') {
            $query->where('product_type', $type);
        }

        // 关键词（标题 / 资费摘要）
        $keyword = trim((string) $request->get('keyword', ''));
        if ($keyword !== '') {
            $query->where('title|subtitle', 'like', '%' . $keyword . '%');
        }

        // 特惠标签
        $feature = (string) $request->get('feature', '');
        if ($feature === 'no_photo') {
            $query->where('need_idcard_photos', 0);
        } elseif ($feature === 'select_number') {
            $query->where('need_select_number', 1);
        } elseif ($feature === 'no_verify') {
            $query->where('verify_mode', 0);
        } elseif ($feature === 'free') {
            $query->where('sale_price', 0);
        }

        // 可发地区筛选
        //
        // service_regions 三种存储格式并存（见 RegionTreeSelect 注释）：
        //   当前 {"四川省":["5101"]}              城市编码
        //   过渡 {"四川省":[{"code","name"}]}    对象
        //   最老 {"四川省":["成都市"]}           纯名称
        //
        // ⚠️ 直接 JSON_CONTAINS(对象数组, "成都市") 恒为 0 —— 比的是整个对象，
        //    要取 $.省[*].name / $.省[*].code 的**标量数组**再比。
        $province = trim((string) $request->get('province', ''));
        $city     = trim((string) $request->get('city', ''));
        if ($province !== '') {
            $path = '$."' . str_replace(['"', '\\'], '', $province) . '"';

            if ($city !== '') {
                $cityCode = \app\service\Region::cityCode($province, $city);
                $cityJson = json_encode($city, JSON_UNESCAPED_UNICODE);
                $codeJson = $cityCode !== '' ? json_encode($cityCode) : '""';

                // 每个片段都是独立布尔条件，最后用 OR 串起来，括号清楚不靠数
                $hitCity = implode(' OR ', [
                    'JSON_CONTAINS(JSON_EXTRACT(service_regions, ?), ?)',        // ["5101"] 或 ["成都市"]
                    'JSON_CONTAINS(JSON_EXTRACT(service_regions, ?), ?)',        // 另一种
                    'JSON_CONTAINS(JSON_EXTRACT(service_regions, ?), ?)',        // 对象 [{"code","name"}] 的 name
                    'JSON_CONTAINS(JSON_EXTRACT(service_regions, ?), ?)',        // 对象数组的 code
                ]);

                $sql = '(service_regions IS NULL'
                    . ' OR JSON_LENGTH(service_regions) = 0'                      // 全国可发
                    . " OR (JSON_CONTAINS_PATH(service_regions, 'one', ?)"        // 该省存在
                    . ' AND (JSON_LENGTH(JSON_EXTRACT(service_regions, ?)) = 0'   // 该省空数组 = 全省
                    . " OR ($hitCity))))";

                $query->whereRaw($sql, [
                    $path,                    // 该省存在
                    $path,                    // 判空
                    $path, $cityJson,         // 纯名称
                    $path, $codeJson,         // 编码
                    $path . '[*].name', $cityJson,
                    $path . '[*].code', $codeJson,
                ]);
            } else {
                $query->whereRaw(
                    '(service_regions IS NULL OR JSON_LENGTH(service_regions) = 0'
                    . " OR JSON_CONTAINS_PATH(service_regions, 'one', ?))",
                    [$path]
                );
            }
        }

        // 排序：default 综合 / new 最新 / price 月租低到高 / data 流量大
        $sort = (string) $request->get('sort', 'default');
        if ($sort === 'new') {
            $query->order('id', 'desc');
        } elseif ($sort === 'price') {
            $query->orderRaw('monthly_fee IS NULL ASC')->order('monthly_fee', 'asc')->order('sort', 'desc');
        } elseif ($sort === 'data') {
            $query->orderRaw("CAST(REPLACE(REPLACE(COALESCE(data_general,'0'), 'G', ''), ' ', '') AS UNSIGNED) DESC")
                ->order('sort', 'desc');
        } else {
            $query->order('sort', 'desc')->order('id', 'desc');
        }

        $page     = max(1, (int) $request->get('page', 1));
        $pageSize = min(30, max(1, (int) $request->get('pageSize', 10)));

        $total = (clone $query)->count();
        $list  = $query->page($page, $pageSize)
            ->field(self::CARD_FIELDS)
            ->select()
            ->each(function (&$row) {
                $row['selling_points'] = is_string($row['selling_points'])
                    ? (json_decode($row['selling_points'], true) ?: []) : [];
                $row['age_min']   = $row['age_min'] === null ? null : (int) $row['age_min'];
                $row['age_max']   = $row['age_max'] === null ? null : (int) $row['age_max'];
                $row['sale_price'] = (float) $row['sale_price'];
                $row['sold_count'] = (int) $row['sold_count'];
                return $row;
            });

        // 各类型在售数量（Tab 角标，不受当前筛选影响）
        $typeCounts = [
            'sim'       => (int) Db::name('products')->where('status', 1)->where('product_type', 'sim')->count(),
            'broadband' => (int) Db::name('products')->where('status', 1)->where('product_type', 'broadband')->count(),
        ];

        return json_ok([
            'list'        => $list,
            'total'       => $total,
            'page'        => $page,
            'typeCounts'  => $typeCounts,
        ]);
    }

    /** GET /h5/product/detail?id= 详情（含下单须知与可发地区） */
    public function detail(Request $request)
    {
        $row = Db::name('products')->where('id', (int) $request->get('id', 0))->where('status', 1)->find();
        if (!$row) {
            return json_fail(404, '产品不存在或已下架');
        }

        // 三照示例图是系统级统一配置（后台「系统设置 → 基础信息 → 材料示例图」）
        $photoDemo = \app\service\PhotoDemo::config();

        $public = [
            'id'               => (int) $row['id'],
            'product_type'     => $row['product_type'],
            'title'            => $row['title'],
            'subtitle'         => $row['subtitle'],
            'selling_points'   => is_string($row['selling_points']) ? (json_decode($row['selling_points'], true) ?: []) : [],
            'operator'         => $row['operator'],
            'cover_img'        => $row['cover_img'],
            'detail_images'    => is_string($row['detail_images']) ? (json_decode($row['detail_images'], true) ?: []) : [],
            'monthly_fee'      => $row['monthly_fee'],
            'data_general'     => $row['data_general'],
            'data_directional' => $row['data_directional'],
            'voice_minutes'    => $row['voice_minutes'],
            'contract_period'  => $row['contract_period'],
            'age_min'          => $row['age_min'] === null ? null : (int) $row['age_min'],
            'age_max'          => $row['age_max'] === null ? null : (int) $row['age_max'],
            'location_desc'    => $row['location_desc'],
            'sold_count'       => (int) $row['sold_count'],
            'delivery_method'  => $row['delivery_method'],
            'delivery_desc'    => $row['delivery_desc'],
            'activation_desc'  => $row['activation_desc'],
            'first_charge_desc' => $row['first_charge_desc'],
            'forbidden_text'   => $row['settlement_note'], // 备注/限制说明透出
            // 办理材料开关（C 端表单动态渲染）
            'need_select_number'   => (int) $row['need_select_number'],
            'need_sms_code'        => (int) $row['need_sms_code'],
            'need_idcard_photos'   => (int) $row['need_idcard_photos'],
            'need_photo4'          => (int) $row['need_photo4'],
            'photo4_title'         => $row['photo4_title'],
            'photo4_prompt'        => $row['photo4_prompt'],
            // 材料示例图：三照为系统统一配置（PhotoDemo），自定义照片产品级可覆盖
            // 空值统一由 PhotoDemo 兜底，C 端不需要自己判空
            'photo4_demo'          => \app\service\storage\Manager::resolveUrl(
                trim((string) ($row['photo4_demo'] ?? '')) !== ''
                    ? (string) $row['photo4_demo']
                    : (string) $photoDemo['custom']
            ),
            'demo_front'           => \app\service\storage\Manager::resolveUrl($photoDemo['front']),
            'demo_back'            => \app\service\storage\Manager::resolveUrl($photoDemo['back']),
            'demo_hand'            => \app\service\storage\Manager::resolveUrl($photoDemo['hand']),
            // 下单验证方式：0 无 / 1 短信 / 2 三要素 / 3 两者
            'verify_mode'          => (int) ($row['verify_mode'] ?? 0),
            // 商品价格（>0 时需支付）
            'sale_price'           => (float) ($row['sale_price'] ?? 0),
            // 详情图文（富文本）
            'detail_content'       => (string) ($row['detail_content'] ?? ''),
            // 可发地区（C 端地址选择联动）
            'service_regions'      => is_string($row['service_regions']) ? (json_decode($row['service_regions'], true) ?: []) : [],
        ];
        return json_ok($public);
    }
}
