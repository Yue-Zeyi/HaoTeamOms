<?php
declare(strict_types=1);

namespace app\service\openapi;

use app\service\channel\ChannelInterface;
use app\service\channel\ChannelManager;
use app\service\HtmlSanitizer;
use app\service\ImageStore;
use app\service\ProductType;
use app\service\product\ProductSpecService;
use RuntimeException;
use think\facade\Db;

/**
 * 开放 API：产品展示、价格计算、选号
 */
final class ProductService
{
    /** 渠道专属设置 > 产品级 API 设置 > 产品现有字段兜底 */
    public static function effectivePricing(array $channel, array $product): array
    {
        $channelId = (int) ($channel['id'] ?? 0);
        $productId = (int) ($product['id'] ?? 0);
        $override = null;
        if ($channelId > 0 && $productId > 0) {
            $override = Db::name('open_api_product_prices')
                ->where('client_id', $channelId)
                ->where('product_id', $productId)
                ->find();
        }
        $price = $override && $override['api_price'] !== null
            ? (float) $override['api_price']
            : ($product['openapi_price'] !== null
                ? (float) $product['openapi_price']
                : (float) ($product['sale_price'] ?? 0));
        $commission = $override && $override['api_commission'] !== null
            ? (float) $override['api_commission']
            : ($product['openapi_commission'] !== null
                ? (float) $product['openapi_commission']
                : (float) ($product['upstream_commission'] ?? 0));
        return [
            'api_price'      => round($price, 2),
            'api_commission' => round($commission, 2),
        ];
    }

    public static function findExposed(int $productId): ?array
    {
        if ($productId <= 0) return null;
        $row = Db::name('products')
            ->where('openapi_enabled', 1)
            ->where('status', 1)
            ->where('service_mode', 0)
            ->where('id', $productId)
            ->find();
        return $row ?: null;
    }

    public static function format(array $p, array $channel): array
    {
        $pricing = self::effectivePricing($channel, $p);
        $type = (string) ($p['product_type'] ?? 'sim');
        $isDevice = ProductType::isDevice($type);
        $points = self::decode($p['selling_points'] ?? null, []);
        $supported = ProductType::normalizeOperators($p['supported_operators'] ?? null);
        $operator = (string) ($p['operator'] ?? '');
        $specs = array_map(
            static fn (array $spec): array => [
                'spec_id' => (int) $spec['id'],
                'spec_name' => (string) $spec['spec_name'],
                'spec_desc' => $spec['spec_desc'],
            ],
            ProductSpecService::listByProduct((int) $p['id'], true)
        );
        return [
            'product_id'          => (int) $p['id'],
            'title'               => (string) $p['title'],
            'subtitle'            => (string) ($p['subtitle'] ?? ''),
            'product_type'        => $type,
            'product_type_text'   => ProductType::label($type),
            'operator'            => $operator,
            'operator_text'       => $operator !== '' ? (ProductType::OPERATORS[$operator] ?? $operator) : '',
            'supported_operators' => $supported,
            'supported_operators_text' => ProductType::operatorsText($supported ?: null),
            'cover_img'           => ImageStore::url((string) ($p['cover_img'] ?? '')),
            'selling_points'      => is_array($points) ? $points : [],
            'monthly_fee'         => $p['monthly_fee'] !== null ? (float) $p['monthly_fee'] : null,
            'data_general'        => (string) ($p['data_general'] ?? ''),
            'data_directional'    => (string) ($p['data_directional'] ?? ''),
            'broadband_rate'      => (string) ($p['broadband_rate'] ?? ''),
            'broadband_up_rate'   => (string) ($p['broadband_up_rate'] ?? ''),
            'broadband_extra'     => (string) ($p['broadband_extra'] ?? ''),
            'broadband_install_cost' => $p['broadband_install_cost'] !== null ? (float) $p['broadband_install_cost'] : null,
            'broadband_payment_model' => (int) ($p['broadband_payment_model'] ?? 0) === 1 ? 1 : 0,
            'voice_minutes'       => (string) ($p['voice_minutes'] ?? ''),
            'contract_period'     => (string) ($p['contract_period'] ?? ''),
            'age_min'             => $p['age_min'] !== null ? (int) $p['age_min'] : null,
            'age_max'             => $p['age_max'] !== null ? (int) $p['age_max'] : null,
            'is_converged'        => (int) ($p['is_converged'] ?? 0),
            'location_desc'       => (string) ($p['location_desc'] ?? ''),
            'forbidden_regions'   => (string) ($p['forbidden_regions'] ?? ''),
            'service_regions'     => self::decode($p['service_regions'] ?? null, null),
            'region_mode'         => (int) ($p['region_mode'] ?? 2),
            'delivery_method'     => (string) ($p['delivery_method'] ?? ''),
            'need_select_number'  => $isDevice ? 0 : (int) ($p['need_select_number'] ?? 0),
            'need_idcard_photos'  => $isDevice ? 0 : (int) ($p['need_idcard_photos'] ?? 0),
            'need_photo4'         => $isDevice ? 0 : (int) ($p['need_photo4'] ?? 0),
            'photo4_title'        => (string) ($p['photo4_title'] ?? ''),
            'photo4_prompt'       => (string) ($p['photo4_prompt'] ?? ''),
            'photo4_demo'         => ImageStore::url((string) ($p['photo4_demo'] ?? '')),
            'activation_desc'     => (string) ($p['activation_desc'] ?? ''),
            'first_charge_desc'   => (string) ($p['first_charge_desc'] ?? ''),
            'delivery_desc'       => (string) ($p['delivery_desc'] ?? ''),
            'detail_content'      => !empty($p['detail_content']) ? HtmlSanitizer::clean((string) $p['detail_content']) : '',
            'tariff_desc'         => $p['tariff_desc'] ?? null,
            'rebate_type'         => $p['rebate_type'] !== null ? (int) $p['rebate_type'] : null,
            'rebate_type_text'    => [1 => '月返', 2 => '秒返'][(int) ($p['rebate_type'] ?? 0)] ?? '',
            'specs'               => $specs,
            'spec_count'          => count($specs),
            'api_price'           => $pricing['api_price'],
            'api_commission'      => $pricing['api_commission'],
            'is_on_sale'          => (int) $p['status'] === 1 ? 1 : 0,
            'status'              => (int) $p['status'],
            'take_down_time'      => $p['take_down_time'] ?? null,
            'updated_at'          => (string) ($p['updated_at'] ?? ''),
        ];
    }

    /**
     * 单一产品接口：传 product_id 返回单个；否则分页列表
     */
    public static function handle(array $channel, array $input): array
    {
        $productId = (int) ($input['product_id'] ?? 0);
        if ($productId > 0) {
            $row = self::findExposed($productId);
            if (!$row) {
                throw new RuntimeException('产品不存在或未开放 API');
            }
            return ['product' => self::format($row, $channel)];
        }

        $page = max(1, (int) ($input['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($input['page_size'] ?? 20)));
        $query = Db::name('products')
            ->where('openapi_enabled', 1)
            ->where('status', 1)
            ->where('service_mode', 0);

        $type = trim((string) ($input['product_type'] ?? ''));
        if ($type !== '') {
            if (!in_array($type, [ProductType::SIM, ProductType::BROADBAND, ProductType::DEVICE], true)) {
                throw new RuntimeException('product_type 参数不正确');
            }
            $query->where('product_type', $type);
        }
        $operator = trim((string) ($input['operator'] ?? ''));
        if ($operator !== '') {
            if (!isset(ProductType::OPERATORS[$operator])) {
                throw new RuntimeException('operator 参数不正确');
            }
            $query->where(function ($q) use ($operator) {
                $q->where('operator', $operator)
                    ->whereOrRaw('JSON_CONTAINS(`supported_operators`, ?)', [json_encode($operator)]);
            });
        }
        $keyword = trim((string) ($input['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $like = "%{$keyword}%";
                $q->whereLike('title', $like)->whereOr('subtitle', 'like', $like);
            });
        }
        $rebateType = $input['rebate_type'] ?? '';
        if ($rebateType !== '' && $rebateType !== null) {
            if (!in_array((string) $rebateType, ['1', '2'], true)) {
                throw new RuntimeException('rebate_type 仅支持 1 月返 / 2 秒返');
            }
            $query->where('rebate_type', (int) $rebateType);
        }
        foreach ([
            'need_select_number' => 'need_select_number',
            'need_idcard_photos' => 'need_idcard_photos',
            'need_photo4' => 'need_photo4',
        ] as $param => $field) {
            $val = $input[$param] ?? '';
            if ($val !== '' && $val !== null) {
                if (!in_array((string) $val, ['0', '1'], true)) {
                    throw new RuntimeException($param . ' 仅支持 0 / 1');
                }
                $query->where($field, (int) $val);
            }
        }
        $feeMin = isset($input['monthly_fee_min']) && $input['monthly_fee_min'] !== '' ? (float) $input['monthly_fee_min'] : null;
        $feeMax = isset($input['monthly_fee_max']) && $input['monthly_fee_max'] !== '' ? (float) $input['monthly_fee_max'] : null;
        if ($feeMin !== null) $query->where('monthly_fee', '>=', $feeMin);
        if ($feeMax !== null) $query->where('monthly_fee', '<=', $feeMax);

        $priceMin = isset($input['price_min']) && $input['price_min'] !== '' ? (float) $input['price_min'] : null;
        $priceMax = isset($input['price_max']) && $input['price_max'] !== '' ? (float) $input['price_max'] : null;
        $commMin = isset($input['commission_min']) && $input['commission_min'] !== '' ? (float) $input['commission_min'] : null;
        $commMax = isset($input['commission_max']) && $input['commission_max'] !== '' ? (float) $input['commission_max'] : null;

        $rows = $query->order('is_top', 'desc')->order('sort', 'desc')->order('id', 'desc')->select()->toArray();
        $formatted = [];
        foreach ($rows as $row) {
            $item = self::format($row, $channel);
            if ($priceMin !== null && $item['api_price'] < $priceMin) continue;
            if ($priceMax !== null && $item['api_price'] > $priceMax) continue;
            if ($commMin !== null && $item['api_commission'] < $commMin) continue;
            if ($commMax !== null && $item['api_commission'] > $commMax) continue;
            $formatted[] = $item;
        }
        $total = count($formatted);
        $list = array_slice($formatted, ($page - 1) * $pageSize, $pageSize);
        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /** 选号 */
    public static function selectNumbers(array $channel, array $input): array
    {
        $productId = (int) ($input['product_id'] ?? 0);
        $product = self::findExposed($productId);
        if (!$product) {
            throw new RuntimeException('产品不存在或未开放 API');
        }
        if ((int) $product['status'] !== 1) {
            throw new RuntimeException('该产品已下架');
        }
        if ((int) ($product['need_select_number'] ?? 0) !== 1) {
            throw new RuntimeException('该产品无需选号');
        }
        $upstreamChannelId = (int) ($product['channel_id'] ?? 0);
        if ((int) ($product['source_type'] ?? 0) !== 2 || $upstreamChannelId <= 0) {
            throw new RuntimeException('该产品暂不支持选号');
        }
        if (!ChannelManager::capable($upstreamChannelId, ChannelInterface::CAP_NUMBERS)) {
            throw new RuntimeException('该产品暂不支持选号');
        }
        $province = trim((string) ($input['province'] ?? ''));
        $city = trim((string) ($input['city'] ?? ''));
        $page = max(1, (int) ($input['page'] ?? 1));
        $searchName = trim((string) ($input['search_name'] ?? ''));
        $code = trim((string) ($product['select_number_code'] ?? ''));
        if ($code === '') {
            $code = (string) ($product['channel_product_code'] ?? '');
        }
        try {
            $adapter = ChannelManager::makeById($upstreamChannelId);
            $numbers = $adapter->selectNumbers($code, $province, $city, $page, $searchName);
        } catch (\Throwable $e) {
            throw new RuntimeException('选号失败：' . $e->getMessage());
        }
        $numbers = array_values(array_unique(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            (array) $numbers
        ))));
        return [
            'product_id' => (int) $product['id'],
            'province'   => $province,
            'city'       => $city,
            'page'       => $page,
            'list'       => $numbers,
        ];
    }

    private static function decode(mixed $value, mixed $default): mixed
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : $default;
        }
        return $value ?? $default;
    }
}
