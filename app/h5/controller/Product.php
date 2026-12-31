<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\ProductType;
use app\service\product\ProductSpecService;
use think\facade\Db;
use think\Request;

/**
 * C 端：产品浏览（仅上架产品，敏感字段不出）
 */
class Product extends BaseController
{
    /** 卡片列表透出的字段（列表与详情同源，避免两处不一致） */
    private const CARD_FIELDS = 'id, product_type, title, subtitle, selling_points, operator, supported_operators, cover_img, '
        . 'monthly_fee, data_general, data_directional, voice_minutes, contract_period, delivery_method, '
        . 'is_converged, broadband_rate, broadband_up_rate, broadband_extra, broadband_install_cost, broadband_payment_model, '
        . 'age_min, age_max, sale_price, sold_count, location_desc, '
        . 'service_mode, redirect_url, '
        . 'need_select_number, need_idcard_photos, need_photo4, verify_mode';

    /** GET /h5/product/list 卡片流列表 */
    public function list(Request $request)
    {
        // 上架且未设置为店铺隐藏的产品才进入店铺列表
        $query = Db::name('products')->where('status', 1)->where('hide_in_shop', 0);

        // 运营商：号卡/宽带按单值匹配，设备按支持运营商数组匹配
        $operator = (string) $request->get('operator', '');
        if ($operator !== '' && isset(ProductType::OPERATORS[$operator])) {
            $query->where(function ($q) use ($operator) {
                $q->where('operator', $operator)
                  ->whereOrRaw('JSON_CONTAINS(`supported_operators`, ?)', [json_encode($operator)]);
            });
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

        // 是否付费：free=免费申领 / paid=需要付费
        $payType = (string) $request->get('payType', '');
        if ($payType === 'free') {
            $query->where('sale_price', 0);
        } elseif ($payType === 'paid') {
            $query->where('sale_price', '>', 0);
        } else {
            // 兼容旧参数 feature=free
            $feature = (string) $request->get('feature', '');
            if ($feature === 'free') {
                $query->where('sale_price', 0);
            }
        }

        // 照片需求四组合：
        //   none   无需照片 = 三照关 + 自定义照关
        //   single 单照     = 三照关 + 自定义照开
        //   three  三照     = 三照开 + 自定义照关
        //   four   四照     = 三照开 + 自定义照开
        $photoRequirement = (string) $request->get('photoRequirement', '');
        if ($photoRequirement === 'none') {
            $query->where('need_idcard_photos', 0)->where('need_photo4', 0);
        } elseif ($photoRequirement === 'single') {
            $query->where('need_idcard_photos', 0)->where('need_photo4', 1);
        } elseif ($photoRequirement === 'three') {
            $query->where('need_idcard_photos', 1)->where('need_photo4', 0);
        } elseif ($photoRequirement === 'four') {
            $query->where('need_idcard_photos', 1)->where('need_photo4', 1);
        }

        // 是否选号：1=可选号 / 0=随机分配
        $selectNumber = (string) $request->get('selectNumber', '');
        if ($selectNumber === '1' || $selectNumber === '0') {
            $query->where('need_select_number', (int) $selectNumber);
        }

        // 月租范围（元）
        $monthlyMin = trim((string) $request->get('monthlyMin', ''));
        $monthlyMax = trim((string) $request->get('monthlyMax', ''));
        if ($monthlyMin !== '' && is_numeric($monthlyMin)) {
            $query->where('monthly_fee', '>=', max(0, (float) $monthlyMin));
        }
        if ($monthlyMax !== '' && is_numeric($monthlyMax)) {
            $query->where('monthly_fee', '<=', max(0, (float) $monthlyMax));
        }

        // 流量范围（GB；1000M 按 /1024 折算，空值不命中范围）
        $dataExpr = "CASE
            WHEN data_general IS NULL OR data_general = '' THEN NULL
            WHEN UPPER(data_general) LIKE '%M%' AND UPPER(data_general) NOT LIKE '%G%'
                THEN CAST(NULLIF(REGEXP_REPLACE(data_general, '[^0-9.]', ''), '') AS DECIMAL(10,2)) / 1024
            ELSE CAST(NULLIF(REGEXP_REPLACE(data_general, '[^0-9.]', ''), '') AS DECIMAL(10,2))
        END";
        $dataMin = trim((string) $request->get('dataMin', ''));
        $dataMax = trim((string) $request->get('dataMax', ''));
        if ($dataMin !== '' && is_numeric($dataMin)) {
            $query->whereRaw("({$dataExpr}) >= ?", [max(0, (float) $dataMin)]);
        }
        if ($dataMax !== '' && is_numeric($dataMax)) {
            $query->whereRaw("({$dataExpr}) <= ?", [max(0, (float) $dataMax)]);
        }

        // 适用年龄：age 落在产品 age_min~age_max 内；空边界按不限处理
        $age = trim((string) $request->get('age', ''));
        if ($age !== '' && is_numeric($age)) {
            $ageNum = (int) $age;
            if ($ageNum > 0 && $ageNum <= 120) {
                $query->whereRaw(
                    'COALESCE(age_min, 0) <= ? AND COALESCE(age_max, 999) >= ?',
                    [$ageNum, $ageNum]
                );
            }
        }

        // 宽带专属筛选：付费周期 / 单宽或融合 / 速率下限 / 是否免安装费
        $broadbandPaymentModel = (string) $request->get('broadbandPaymentModel', '');
        if ($broadbandPaymentModel === '0' || $broadbandPaymentModel === '1') {
            $query->where('broadband_payment_model', (int) $broadbandPaymentModel);
        }
        $isConverged = (string) $request->get('isConverged', '');
        if ($isConverged === '0' || $isConverged === '1') {
            $query->where('is_converged', (int) $isConverged);
        }
        $rateExpr = "CAST(NULLIF(REGEXP_REPLACE(COALESCE(NULLIF(broadband_rate, ''), IF(is_converged = 0, data_general, '')), '[^0-9.]', ''), '') AS DECIMAL(10,2))";
        $broadbandRateMin = trim((string) $request->get('broadbandRateMin', ''));
        if ($broadbandRateMin !== '' && is_numeric($broadbandRateMin) && (float) $broadbandRateMin > 0) {
            $query->whereRaw("({$rateExpr}) >= ?", [(float) $broadbandRateMin]);
        }
        $installFee = (string) $request->get('installFee', '');
        if ($installFee === 'free') {
            $query->where(function ($q) {
                $q->whereNull('broadband_install_cost')->whereOr('broadband_install_cost', '<=', 0);
            });
        } elseif ($installFee === 'paid') {
            $query->where('broadband_install_cost', '>', 0);
        }

        // 设备售价范围（元），基于 sale_price
        $priceMin = trim((string) $request->get('priceMin', ''));
        $priceMax = trim((string) $request->get('priceMax', ''));
        if ($priceMin !== '' && is_numeric($priceMin)) {
            $query->where('sale_price', '>=', max(0, (float) $priceMin));
        }
        if ($priceMax !== '' && is_numeric($priceMax)) {
            $query->where('sale_price', '<=', max(0, (float) $priceMax));
        }

        // 可发地区筛选（国标 6 位码，省码做 key）
        //
        // service_regions 唯一格式：
        //   {"510000": []}                    四川省全省可发
        //   {"510000": ["510100","510300"]}   只发成都、自贡
        //
        // 用户提交的是名称，先换成编码再匹配。
        // ⚠️ JSON_CONTAINS 比的是数组元素，键必须存在才能取到值；
        //    用 JSON_EXTRACT($."省码") 取该省数组，再判断空/包含。
        $province = trim((string) $request->get('province', ''));
        $city     = trim((string) $request->get('city', ''));
        if ($province !== '') {
            $pcode = \app\service\Region::codeByName($province, 1);
            if ($pcode === '') {
                $pcode = \app\service\Region::codeByShortName($province, 1);
            }

            // 省名识别不了就不做地区限制（宁可多给，不误杀）
            if ($pcode !== '') {
                $path = '$."' . $pcode . '"';

                if ($city !== '') {
                    $ccode = \app\service\Region::codeByName($city, 2, $pcode);
                    if ($ccode === '') {
                        $siblings = \app\service\Region::cities($pcode);
                        $ccode = count($siblings) === 1 ? (string) $siblings[0] : '';
                    }
                    $codeJson = json_encode($ccode);

                    $sql = '(service_regions IS NULL'
                        . ' OR JSON_LENGTH(service_regions) = 0'                       // 全国可发
                        . " OR (JSON_CONTAINS_PATH(service_regions, 'one', ?)"         // 该省存在
                        . ' AND (JSON_LENGTH(JSON_EXTRACT(service_regions, ?)) = 0'    // 该省空数组 = 全省
                        . ' OR JSON_CONTAINS(JSON_EXTRACT(service_regions, ?), ?))))'; // 该市在列表里
                    $query->whereRaw($sql, [$path, $path, $path, $codeJson]);
                } else {
                    $query->whereRaw(
                        '(service_regions IS NULL OR JSON_LENGTH(service_regions) = 0'
                        . " OR JSON_CONTAINS_PATH(service_regions, 'one', ?))",
                        [$path]
                    );
                }
            }
        }

        // 排序：置顶商品始终优先；其余按 default 综合 / new 最新 / price 月租低到高 / data 流量大
        $sort = (string) $request->get('sort', 'default');
        if ($sort === 'new') {
            $query->order('is_top', 'desc')->order('id', 'desc');
        } elseif ($sort === 'rate') {
            $query->order('is_top', 'desc')
                ->orderRaw("({$rateExpr}) IS NULL ASC")
                ->orderRaw("({$rateExpr}) DESC")
                ->order('sort', 'desc');
        } elseif ($sort === 'price') {
            if ($type === 'device') {
                $query->order('is_top', 'desc')
                    ->orderRaw('sale_price IS NULL ASC')
                    ->order('sale_price', 'asc')
                    ->order('sort', 'desc');
            } else {
                $query->order('is_top', 'desc')
                    ->orderRaw('monthly_fee IS NULL ASC')
                    ->order('monthly_fee', 'asc')
                    ->order('sort', 'desc');
            }
        } elseif ($sort === 'data') {
            $query->order('is_top', 'desc')
                ->orderRaw("CAST(REPLACE(REPLACE(COALESCE(data_general,'0'), 'G', ''), ' ', '') AS UNSIGNED) DESC")
                ->order('sort', 'desc');
        } else {
            $query->order('is_top', 'desc')->order('sort', 'desc')->order('id', 'desc');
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
                $row['supported_operators'] = ProductType::normalizeOperators($row['supported_operators'] ?? null);
                if (ProductType::isDevice((string) ($row['product_type'] ?? ''))) {
                    $row['need_select_number'] = 0;
                    $row['need_idcard_photos'] = 0;
                    $row['need_photo4'] = 0;
                    $row['verify_mode'] = 0;
                } elseif (($row['product_type'] ?? '') === 'broadband') {
                    // 宽带不需要选号，历史导入数据可能残留 1
                    $row['need_select_number'] = 0;
                }
                $row['age_min']   = $row['age_min'] === null ? null : (int) $row['age_min'];
                $row['age_max']   = $row['age_max'] === null ? null : (int) $row['age_max'];
                $row['sale_price'] = (float) $row['sale_price'];
                $row['sold_count'] = (int) $row['sold_count'];
                $row['broadband_payment_model'] = (int) ($row['broadband_payment_model'] ?? 0) === 1 ? 1 : 0;
                $row['broadband_install_cost'] = ($row['broadband_install_cost'] ?? null) !== null
                    ? (float) $row['broadband_install_cost'] : null;
                return $row;
            });

        $listProductIds = $list->column('id');
        $specRows = $listProductIds
            ? Db::name('product_specs')->whereIn('product_id', $listProductIds)->where('status', 1)
                ->field('id, product_id, spec_name, spec_desc, sort')
                ->order('sort', 'asc')->order('id', 'asc')
                ->select()->toArray()
            : [];
        $specMap = [];
        foreach ($specRows as $spec) {
            $specMap[(int) $spec['product_id']][] = [
                'id'        => (int) $spec['id'],
                'spec_name' => (string) $spec['spec_name'],
                'spec_desc' => $spec['spec_desc'],
            ];
        }
        $list->each(function (&$row) use ($specMap) {
            $specs = $specMap[(int) $row['id']] ?? [];
            $row['specs'] = $specs;
            $row['spec_count'] = count($specs);
            return $row;
        });

        // 各类型在售数量（Tab 角标，不受当前筛选影响）
        $typeCounts = [
            'sim'       => (int) Db::name('products')->where('status', 1)->where('hide_in_shop', 0)->where('product_type', 'sim')->count(),
            'broadband' => (int) Db::name('products')->where('status', 1)->where('hide_in_shop', 0)->where('product_type', 'broadband')->count(),
            'device'    => (int) Db::name('products')->where('status', 1)->where('hide_in_shop', 0)->where('product_type', 'device')->count(),
        ];

        return json_ok([
            'list'        => $list,
            'total'       => $total,
            'page'        => $page,
            'typeCounts'  => $typeCounts,
        ]);
    }

    /** GET /h5/product/detail?id= 详情（含下单须知与可发地区；下架产品也可查看，但不能下单） */
    public function detail(Request $request)
    {
        // 1=上架 2=下架：下架仍可打开详情只读；删除（记录不存在）返回 404
        // upstream_raw 是后台排障用的大字段，C 端详情不返回也不读取
        $row = Db::name('products')
            ->withoutField('upstream_raw')
            ->where('id', (int) $request->get('id', 0))
            ->whereIn('status', [1, 2])
            ->find();
        if (!$row) {
            return json_fail(404, '产品不存在');
        }

        // 三照示例图是系统级统一配置（后台「系统设置 → 基础信息 → 材料示例图」）
        $photoDemo = \app\service\PhotoDemo::config();

        $detailHtml = \app\service\HtmlSanitizer::cleanCached((string) ($row['detail_content'] ?? ''));
        $detailPlain = html_entity_decode(strip_tags($detailHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $detailPlain = trim(str_replace("\xC2\xA0", ' ', $detailPlain));
        $hasDetailContent = $detailPlain !== ''
            || preg_match('/<(img|video|table|iframe)\b/i', $detailHtml) === 1;
        $tariffRaw = trim((string) ($row['tariff_desc'] ?? ''));
        $tariffDesc = '';
        if ($tariffRaw !== '') {
            $decodedTariff = json_decode($tariffRaw, true);
            if (is_array($decodedTariff)) {
                $parts = [];
                if (trim((string) ($decodedTariff['original_plan'] ?? '')) !== '') {
                    $parts[] = '原套餐：' . trim((string) $decodedTariff['original_plan']);
                }
                $lines = $decodedTariff['lines'] ?? [];
                if (is_array($lines) && $lines !== []) {
                    $parts[] = implode("\n", array_map('strval', $lines));
                } elseif (is_string($lines) && trim($lines) !== '') {
                    $parts[] = trim($lines);
                }
                if (trim((string) ($decodedTariff['summary'] ?? '')) !== '') {
                    $parts[] = trim((string) $decodedTariff['summary']);
                }
                $tips = $decodedTariff['extra_tips'] ?? [];
                if (is_array($tips) && $tips !== []) {
                    $parts[] = implode("\n", array_map('strval', $tips));
                } elseif (is_string($tips) && trim($tips) !== '') {
                    $parts[] = trim($tips);
                }
                $tariffDesc = trim(implode("\n", $parts));
            } else {
                $tariffDesc = trim(str_replace(["\r\n", "\r"], "\n", strip_tags($tariffRaw)));
            }
        }

        $public = [
            'id'               => (int) $row['id'],
            'status'           => (int) $row['status'],
            'hide_in_shop'     => (int) ($row['hide_in_shop'] ?? 0),
            'product_type'     => $row['product_type'],
            'title'            => $row['title'],
            'subtitle'         => $row['subtitle'],
            'selling_points'   => is_string($row['selling_points']) ? (json_decode($row['selling_points'], true) ?: []) : [],
            'operator'         => $row['operator'],
            'supported_operators' => ProductType::normalizeOperators($row['supported_operators'] ?? null),
            'cover_img'        => $row['cover_img'],
            'monthly_fee'      => $row['monthly_fee'],
            'is_converged'     => (int) ($row['is_converged'] ?? 0),
            'broadband_rate'   => $row['broadband_rate'] ?? null,
            'broadband_up_rate' => $row['broadband_up_rate'] ?? null,
            'broadband_extra'  => $row['broadband_extra'] ?? null,
            'broadband_install_cost' => ($row['broadband_install_cost'] ?? null) !== null
                ? (float) $row['broadband_install_cost'] : null,
            'broadband_payment_model' => (int) ($row['broadband_payment_model'] ?? 0) === 1 ? 1 : 0,
            'service_mode'     => (int) ($row['service_mode'] ?? 0),
            'redirect_url'     => trim((string) ($row['redirect_url'] ?? '')) ?: null,
            'data_general'     => $row['data_general'],
            'data_directional' => $row['data_directional'],
            'voice_minutes'    => $row['voice_minutes'],
            'contract_period'  => $row['contract_period'],
            'age_min'          => $row['age_min'] === null ? null : (int) $row['age_min'],
            'age_max'          => $row['age_max'] === null ? null : (int) $row['age_max'],
            'location_desc'    => $row['location_desc'],
            'sold_count'       => (int) $row['sold_count'],
            'delivery_method'  => $row['delivery_method'],
            'delivery_desc'    => \app\service\HtmlSanitizer::cleanCached((string) ($row['delivery_desc'] ?? '')),
            'activation_desc'  => \app\service\HtmlSanitizer::cleanCached((string) ($row['activation_desc'] ?? '')),
            'first_charge_desc' => \app\service\HtmlSanitizer::cleanCached((string) ($row['first_charge_desc'] ?? '')),
            // 办理材料开关（C 端表单动态渲染）
            'need_select_number'   => (ProductType::isDevice((string) $row['product_type']) || $row['product_type'] === 'broadband')
                ? 0
                : (int) $row['need_select_number'],
            'need_idcard_photos'   => ProductType::isDevice((string) $row['product_type']) ? 0 : (int) $row['need_idcard_photos'],
            'need_photo4'          => ProductType::isDevice((string) $row['product_type']) ? 0 : (int) $row['need_photo4'],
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
            'verify_mode'          => ProductType::isDevice((string) $row['product_type']) ? 0 : (int) ($row['verify_mode'] ?? 0),
            // 商品价格（>0 时需支付）
            'sale_price'           => (float) ($row['sale_price'] ?? 0),
            // 详情图文（富文本）
            'detail_content'       => $detailHtml,
            'has_detail_content'   => $hasDetailContent,
            // 资费说明（详情模板专用纯文本）
            'tariff_desc'          => $tariffDesc,
            // 进入详情页弹窗提示（富文本，留空不展示）
            'popup_content'        => \app\service\HtmlSanitizer::cleanCached((string) ($row['popup_content'] ?? '')),
            // 可发地区（C 端地址选择联动）
            'service_regions'      => is_string($row['service_regions']) ? (json_decode($row['service_regions'], true) ?: []) : [],
            // 套餐规格：C 端只返回展示字段，绝不透出上游编码/佣金
            'specs'                => array_map(
                static fn (array $spec): array => [
                    'id' => (int) $spec['id'],
                    'spec_name' => (string) $spec['spec_name'],
                    'spec_desc' => $spec['spec_desc'],
                    'redirect_url' => $spec['redirect_url'] ?? null,
                    'status' => (int) $spec['status'],
                    'sort' => (int) $spec['sort'],
                ],
                ProductSpecService::listByProduct((int) $row['id'])
            ),
        ];
        return json_ok($public);
    }
}
