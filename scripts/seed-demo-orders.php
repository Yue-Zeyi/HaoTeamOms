<?php
declare(strict_types=1);

/**
 * 生成数据概览用的模拟订单（一年跨度，含完整状态分布）
 *
 * 用法：php scripts/seed-demo-orders.php [数量] [--clean]
 *   --clean  先删掉本脚本生成的模拟订单（order_no 前缀 DEMO）
 *
 * 只造 orders / order_pushes / order_events，不动产品与配置。
 */

require '/Applications/EServer/www/ownka.com/vendor/autoload.php';

$app = new think\App('/Applications/EServer/www/ownka.com');
$app->initialize();

use app\service\Crypto;
use think\facade\Db;

$argv  = $argv ?? [];
$count = 0;
$clean = false;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--clean') { $clean = true; continue; }
    if (ctype_digit($a)) { $count = (int) $a; }
}

// ---------------------------------------------------------------- 清理
if ($clean) {
    $ids = Db::name('orders')->where('order_no', 'like', 'DEMO%')->column('id');
    if ($ids) {
        Db::name('order_pushes')->whereIn('order_id', $ids)->delete();
        Db::name('order_events')->whereIn('order_id', $ids)->delete();
        Db::name('orders')->whereIn('id', $ids)->delete();
    }
    echo '已清理模拟订单 ' . count($ids) . ' 条' . PHP_EOL;
    if ($count === 0) { exit(0); }
}

if ($count === 0) { $count = 420; }

// ---------------------------------------------------------------- 基础数据
$products = Db::name('products')
    ->where('status', 1)
    ->field('id,title,subtitle,operator,cover_img,monthly_fee,data_general,data_directional,'
        . 'voice_minutes,contract_period,delivery_method,upstream_commission,rebate_type,sale_price,channel_id,source_type')
    ->select()->toArray();

if (!$products) {
    fwrite(STDERR, "没有在售产品，先导入产品再生成模拟数据\n");
    exit(1);
}

$surnames = ['王','李','张','刘','陈','杨','黄','赵','吴','周','徐','孙','马','朱','胡','郭','何','高','林','罗','郑','梁','谢','宋','唐','许','韩','冯','邓','曹'];
$given    = ['伟','芳','娜','敏','静','丽','强','磊','洋','勇','艳','杰','娟','涛','明','超','秀英','霞','平','刚','桂英','建国','志强','秀兰','俊','海燕','文博','雨欣','子轩','浩然'];

$provinces = [
    '广东省' => ['广州市', '深圳市', '东莞市', '佛山市', '珠海市'],
    '浙江省' => ['杭州市', '宁波市', '温州市', '金华市', '嘉兴市'],
    '江苏省' => ['南京市', '苏州市', '无锡市', '常州市', '南通市'],
    '四川省' => ['成都市', '绵阳市', '德阳市', '南充市', '宜宾市'],
    '河南省' => ['郑州市', '洛阳市', '南阳市', '新乡市', '许昌市'],
    '山东省' => ['济南市', '青岛市', '潍坊市', '临沂市', '烟台市'],
    '湖北省' => ['武汉市', '宜昌市', '襄阳市', '荆州市', '黄石市'],
    '湖南省' => ['长沙市', '株洲市', '湘潭市', '衡阳市', '岳阳市'],
    '福建省' => ['福州市', '厦门市', '泉州市', '漳州市', '莆田市'],
    '河北省' => ['石家庄市', '唐山市', '保定市', '廊坊市', '邯郸市'],
    '山西省' => ['太原市', '大同市', '运城市', '临汾市', '晋中市'],
    '陕西省' => ['西安市', '咸阳市', '宝鸡市', '渭南市', '汉中市'],
    '安徽省' => ['合肥市', '芜湖市', '蚌埠市', '安庆市', '阜阳市'],
    '江西省' => ['南昌市', '赣州市', '九江市', '宜春市', '上饶市'],
    '广西壮族自治区' => ['南宁市', '柳州市', '桂林市', '玉林市', '北海市'],
];
$districts = ['城中区', '高新区', '新城区', '开发区', '白云区', '天河区', '西湖区', '雨花区', '江北区', '和平区'];
$streets   = ['人民路', '建设路', '解放路', '中山路', '长江路', '黄河路', '文化路', '和平路', '新华路', '朝阳路'];

$expressCompanies = ['顺丰速运', '京东物流', '中国邮政', '中通快递', '圆通速递'];
$sources = ['douyin_live', 'kuaishou', 'xiaohongshu', 'wechat_moments', 'private_domain', '', '', ''];

/** 生成合法身份证号（按校验位算法） */
function makeIdcard(string $areaCode, string $birth): string
{
    $p17 = $areaCode . $birth . str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT);
    $w = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];
    $c = ['1', '0', 'X', '9', '8', '7', '6', '5', '4', '3', '2'];
    $sum = 0;
    for ($i = 0; $i < 17; $i++) { $sum += (int) $p17[$i] * $w[$i]; }
    return $p17 . $c[$sum % 11];
}

$areaCodes = ['110101', '310101', '440106', '330106', '320102', '510107', '410102', '370102', '420106', '430102'];

$pick = fn(array $a) => $a[array_rand($a)];

/**
 * 客户手机号池：让部分客户复购（真实业务里有人连办多张），
 * 否则「累计客户」会等于订单数，指标失去意义。
 */
$phonePool = [];
$poolSize  = (int) round($count * 0.72);
for ($i = 0; $i < $poolSize; $i++) {
    $phonePool[] = '1' . $pick(['3', '5', '7', '8', '9'])
        . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
}
/** 同一手机号复用同一实名，保证与真实「一人多单」一致 */
$customerOf = [];
$customerFor = function (string $phone) use (&$customerOf, $surnames, $given, $areaCodes, $pick): array {
    if (!isset($customerOf[$phone])) {
        $age = random_int(20, 52);
        $birth = ((int) date('Y') - $age)
            . str_pad((string) random_int(1, 12), 2, '0', STR_PAD_LEFT)
            . str_pad((string) random_int(1, 28), 2, '0', STR_PAD_LEFT);
        $customerOf[$phone] = [
            'name'   => $pick($surnames) . $pick($given),
            'idcard' => makeIdcard($pick($areaCodes), $birth),
            'age'    => $age,
        ];
    }
    return $customerOf[$phone];
};

// 状态分布权重：接近真实业务（多数成单，少量失败/异常）
// [status, push_status, weight]
$statePool = [
    [3, 1, 52],  // 已完成
    [2, 1, 24],  // 已提交（履约中）
    [1, 0, 8],   // 待处理（未推）
    [5, 2, 9],   // 异常（推送失败）
    [4, 1, 7],   // 订单失败（上游驳回）
];

$weighted = [];
foreach ($statePool as $row) {
    for ($i = 0; $i < $row[2]; $i++) { $weighted[] = $row; }
}

// ---------------------------------------------------------------- 生成
$now      = time();
$start    = strtotime('-364 days');
$inserted = 0;
$seqByDay = [];   // DEMO 单号按天计数

echo "开始生成 {$count} 条模拟订单…" . PHP_EOL;

for ($n = 0; $n < $count; $n++) {
    // 时间：一年内，带轻微上升趋势与周末小高峰
    $progress = $n / max(1, $count - 1);
    $bias     = (int) (pow($progress, 0.75) * 364);           // 越靠近现在越密
    $dayOff   = $start + $bias * 86400 + random_int(-3, 3) * 86400;
    $dayOff   = max($start, min($now - 3600, $dayOff));
    $date     = date('Y-m-d', $dayOff);
    if ((int) date('N', $dayOff) >= 6) {                       // 周末单量略高
        if (random_int(1, 100) <= 30) { continue; }
    }
    $createdTs = strtotime($date . ' ' . random_int(8, 23) . ':' . random_int(0, 59) . ':' . random_int(0, 59));
    if ($createdTs > $now) { $createdTs = $now - random_int(600, 7200); }

    $product = $pick($products);

    // 客户：优先从池里取（可能复购），保证手机号与实名一一对应
    $phone  = $pick($phonePool);
    $cust   = $customerFor($phone);
    $name   = $cust['name'];
    $idcard = $cust['idcard'];

    $province = $pick(array_keys($provinces));
    $city     = $pick($provinces[$province]);
    $district = $pick($districts);

    $state = $pick($weighted);
    [$status, $pushStatus] = $state;

    $snapshot = [
        'title'            => $product['title'],
        'subtitle'         => $product['subtitle'],
        'operator'         => $product['operator'],
        'cover_img'        => $product['cover_img'],
        'monthly_fee'      => $product['monthly_fee'],
        'data_general'     => $product['data_general'],
        'data_directional' => $product['data_directional'],
        'voice_minutes'    => $product['voice_minutes'],
        'contract_period'  => $product['contract_period'],
        'delivery_method'  => $product['delivery_method'],
        'commission'       => $product['upstream_commission'],
        'rebate_type'      => $product['rebate_type'],
        'sale_price'       => $product['sale_price'],
    ];

    $commission = (float) ($product['upstream_commission'] ?? 0);
    $salePrice  = (float) ($product['sale_price'] ?? 0);
    $needPay    = $salePrice > 0;
    // 付费单里有约 12% 停在待支付（真实业务里客户下单后放弃支付很常见）
    $unpaid = $needPay && random_int(1, 100) <= 12;

    $payStatus = $unpaid ? 0 : ($needPay ? 1 : 1);
    $payMethod = $unpaid ? null : ($needPay ? $pick(['alipay', 'wxpay']) : 'free');

    $submitTs  = $createdTs + random_int(60, 1800);
    $shipTs    = $submitTs + random_int(3600, 86400 * 2);
    $activeTs  = $shipTs + random_int(86400, 86400 * 3);

    $shipped = in_array($status, [3], true);
    $active  = $status === 3;

    $row = [
        'order_no'               => sprintf('DEMO%s%03d', date('ymd', $createdTs), ($seqByDay[$date] = ($seqByDay[$date] ?? 0) + 1)),
        'product_id'             => (int) $product['id'],
        'channel_id'             => $product['source_type'] == 2 && $product['channel_id'] ? (int) $product['channel_id'] : null,
        'channel_order_no'       => $pushStatus === 1 ? 'UP' . $createdTs . random_int(100, 999) : null,
        'product_snapshot'       => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
        'commission'             => $commission,
        'rebate_type'            => $product['rebate_type'],
        'receiver_name'          => $name,
        'receiver_phone'         => $phone,
        'receiver_idcard_cipher' => Crypto::encryptIdcard($idcard),
        'receiver_idcard_hash'   => Crypto::idcardHash($idcard),
        'receiver_province'      => $province,
        'receiver_city'          => $city,
        'receiver_district'      => $district,
        'receiver_address'       => $pick($streets) . random_int(1, 300) . '号' . random_int(1, 20) . '栋' . random_int(101, 2508) . '室',
        'push_status'            => $pushStatus,
        'push_count'             => $pushStatus === 2 ? 1 : ($pushStatus === 1 ? 1 : 0),
        'status'                 => $status,
        'reject_reason'          => match ($status) {
            5 => '上游提单失败：身份证信息校验未通过',
            4 => '运营商审核拒绝：该身份证名下号码已达上限',
            default => null,
        },
        'ship_status'            => $shipped ? 2 : ($status === 2 ? 1 : null),
        'active_status'          => $active ? 2 : ($status === 2 ? 1 : null),
        'charge_status'          => $active ? 2 : null,
        'number_status'          => $active ? 3 : ($status === 2 ? 1 : null),
        'financial_status'       => $status === 3 ? 2 : ($status === 2 ? 1 : null),
        'express_company'        => $shipped ? $pick($expressCompanies) : null,
        'express_no'             => $shipped ? 'SF' . random_int(100000000000, 999999999999) : null,
        'iccid'                  => $active ? '8986' . random_int(10000000000000, 99999999999999) : null,
        'activation_time'        => $active ? date('Y-m-d H:i:s', $activeTs) : null,
        'recharge_amount'        => $active ? $pick([50.00, 100.00, 100.00, 200.00]) : null,
        'pay_status'             => $payStatus,
        'pay_amount'             => $unpaid ? $salePrice : ($needPay ? $salePrice : 0),
        'pay_method'             => $payMethod,
        'pay_transaction_id'     => $unpaid || !$needPay ? null
            : ($payMethod === 'alipay' ? '2026' . random_int(100000000000, 999999999999) : '4200' . random_int(10000000000000, 99999999999999)),
        'pay_time'               => $unpaid || !$needPay ? null : date('Y-m-d H:i:s', $createdTs + random_int(30, 600)),
        'source'                 => $pick($sources) ?: null,
        'create_ip'              => long2ip(random_int(0x0B000000, 0xDFFFFFFF)),
        'create_ua'              => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
        'submitted_at'           => $pushStatus === 1 ? date('Y-m-d H:i:s', $submitTs) : null,
        'completed_at'           => $shipped ? date('Y-m-d H:i:s', $shipTs) : null,
        'created_at'             => date('Y-m-d H:i:s', $createdTs),
        'updated_at'             => date('Y-m-d H:i:s', max($createdTs, $shipped ? $shipTs : $submitTs)),
    ];

    try {
        $orderId = (int) Db::name('orders')->insertGetId($row);
    } catch (\Throwable $e) {
        // 单号冲突等，跳过这条
        continue;
    }

    // 推送记录
    if ($pushStatus !== 0) {
        Db::name('order_pushes')->insert([
            'order_id'     => $orderId,
            'push_no'      => 1,
            'api_order_id' => $orderId . '-1',
            'payload'      => json_encode(['orderNo' => $row['order_no'], 'masked' => true], JSON_UNESCAPED_UNICODE),
            'response'     => json_encode($pushStatus === 1 ? ['retCode' => 0, 'msg' => 'ok'] : ['retCode' => 1, 'msg' => 'submit failed'], JSON_UNESCAPED_UNICODE),
            'status'       => $pushStatus === 1 ? 1 : 2,
            'error_msg'    => $pushStatus === 2 ? '上游提单失败' : null,
            'pushed_at'    => date('Y-m-d H:i:s', $submitTs),
            'created_at'   => date('Y-m-d H:i:s', $submitTs),
            'updated_at'   => date('Y-m-d H:i:s', $submitTs),
        ]);
    }

    // 事件时间线
    $events = [
        ['type' => 'h5_create', 'title' => '客户下单', 'at' => $createdTs, 'operator' => 'h5'],
    ];
    if ($pushStatus === 1) {
        $events[] = ['type' => 'push', 'title' => '推送上游成功（第 1 次）', 'at' => $submitTs, 'operator' => 'system'];
    } elseif ($pushStatus === 2) {
        $events[] = ['type' => 'push', 'title' => '推送上游失败（第 1 次）：上游提单失败', 'at' => $submitTs, 'operator' => 'system'];
    }
    if ($unpaid) {
        $events[] = ['type' => 'manual', 'title' => '等待客户支付', 'at' => $createdTs + 60, 'operator' => 'system'];
    }
    if ($shipped) {
        $events[] = ['type' => 'callback', 'title' => '上游回调：状态→已发货', 'at' => $shipTs, 'operator' => 'system'];
    }
    if ($active) {
        $events[] = ['type' => 'callback', 'title' => '上游回调：号码已激活且充值', 'at' => $activeTs, 'operator' => 'system'];
    }
    if ($status === 4) {
        $events[] = ['type' => 'callback', 'title' => '上游回调：审核拒绝，订单失败', 'at' => $submitTs + 3600, 'operator' => 'system'];
    }

    foreach ($events as $ev) {
        Db::name('order_events')->insert([
            'order_id'   => $orderId,
            'type'       => $ev['type'],
            'title'      => $ev['title'],
            'content'    => null,
            'operator'   => $ev['operator'],
            'created_at' => date('Y-m-d H:i:s', $ev['at']),
        ]);
    }

    $inserted++;
    if ($inserted % 50 === 0) {
        echo "  已插入 {$inserted} 条…" . PHP_EOL;
    }
}

echo "完成：新插入 {$inserted} 条模拟订单" . PHP_EOL;
echo '当前订单总数：' . Db::name('orders')->count() . PHP_EOL;
