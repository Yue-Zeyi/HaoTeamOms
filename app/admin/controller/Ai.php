<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\AiClient;
use app\service\Rbac;
use think\facade\Db;
use think\Request;

/**
 * AI 推广文案（OpenAI 兼容接口）
 *
 * 只给后台「产品推广 / 店铺推广」使用：根据产品快照 + 目标平台生成文案，
 * 可选用「海报文案」（不带链接）或「链接文案」（末尾自动追加推广链接）。
 */
class Ai extends BaseController
{
    private const PLATFORMS = [
        'wechat_chat' => [
            'label' => '微信聊天',
            'style' => '像朋友之间推荐一样口语化，2-3 行、120-180 字；开头直接说重点，结尾自然引导对方私聊你，不要用营销腔和过多表情。',
        ],
        'wechat_moments' => [
            'label' => '微信朋友圈',
            'style' => '朋友圈口吻，180-260 字；第一句要有吸引力，中间分点讲清月租/流量/亮点，结尾引导私信或扫码，最多用 1-2 个表情。',
        ],
        'douyin' => [
            'label' => '抖音',
            'style' => '短视频口播稿，120-200 字；前 3 秒必须有钩子（价格/大流量/低月租），短句、有节奏，结尾引导点击链接或私信。',
        ],
        'xiaohongshu' => [
            'label' => '小红书',
            'style' => '小红书笔记风格，250-400 字；先给一句标题式开头，再列 3-5 条卖点（每条一行，可用简单符号），结尾加 3-5 个相关话题标签；不要夸大承诺。',
        ],
        'universal' => [
            'label' => '通用文案',
            'style' => '简洁通用的推广文案，150-250 字；突出月租、流量、通话和办理门槛，结尾引导进一步咨询。',
        ],
    ];

    /** POST /admin/ai/generate 生成推广文案 */
    public function generate(Request $request)
    {
        $productId = (int) $request->post('product_id', 0);
        $platform  = (string) $request->post('platform', 'universal');
        $includeLink = (bool) $request->post('include_link', false);
        $link = trim((string) $request->post('link', ''));
        $context = (string) $request->post('context', 'product') === 'shop' ? 'shop' : 'product';
        $shopName = trim((string) $request->post('shop_name', ''));

        // 产品推广需要 product.view；店铺推广允许有 sales.view 的推广员使用
        $allowed = Rbac::canAny((int) $request->adminId, $context === 'shop'
            ? ['product.view', 'sales.view']
            : ['product.view']);
        if (!$allowed) {
            return json_fail(403, '没有生成推广文案的权限');
        }

        if (!isset(self::PLATFORMS[$platform])) {
            $platform = 'universal';
        }
        if ($includeLink) {
            if ($link === '' || !preg_match('#^https?://#i', $link)) {
                return json_fail(422, '推广链接不合法');
            }
            if (mb_strlen($link) > 500) {
                return json_fail(422, '推广链接过长');
            }
        }

        if ($context === 'shop' && $shopName === '') {
            return json_fail(422, '店铺名称不能为空');
        }

        $product = null;
        if ($context === 'product') {
            $product = Db::name('products')->where('id', $productId)->find();
            if (!$product) {
                return json_fail(404, '产品不存在');
            }
        }

        $infoText = [];
        if ($context === 'shop') {
            $info = [
                '店铺名称' => $shopName,
                '主营业务' => '正规运营商号卡、流量卡与宽带办理',
                '服务说明' => '官方渠道、实名合规、全程售后协助',
            ];
            foreach ($info as $k => $v) {
                $infoText[] = "{$k}：{$v}";
            }
        } else {
            $points = [];
            if (!empty($product['selling_points'])) {
                $decoded = is_string($product['selling_points'])
                    ? (json_decode($product['selling_points'], true) ?: [])
                    : (array) $product['selling_points'];
                $points = array_values(array_filter(array_map('strval', $decoded)));
            }

            $ageText = '';
            $ageMin = (int) ($product['age_min'] ?? 0);
            $ageMax = (int) ($product['age_max'] ?? 0);
            if ($ageMin > 0 && $ageMax > 0) {
                $ageText = "{$ageMin}-{$ageMax} 周岁";
            } elseif ($ageMin > 0) {
                $ageText = "{$ageMin} 周岁起";
            } elseif ($ageMax > 0) {
                $ageText = "{$ageMax} 周岁以内";
            }

            $info = [
                '产品名称' => (string) $product['title'],
                '资费摘要' => (string) ($product['subtitle'] ?? ''),
                '月租' => (string) ($product['monthly_fee'] ?? ''),
                '通用流量' => (string) ($product['data_general'] ?? ''),
                '定向流量' => (string) ($product['data_directional'] ?? ''),
                '通话' => (string) ($product['voice_minutes'] ?? ''),
                '合约期' => (string) ($product['contract_period'] ?? ''),
                '办理年龄' => $ageText,
                '号码归属' => (string) ($product['location_desc'] ?? ''),
                '配送方式' => (string) ($product['delivery_method'] ?? ''),
                '卖点' => implode('、', array_slice($points, 0, 8)),
            ];
            $info = array_filter($info, static fn($v) => trim((string) $v) !== '');
            foreach ($info as $k => $v) {
                $infoText[] = "{$k}：{$v}";
            }
        }

        $platformCfg = self::PLATFORMS[$platform];
        $system = '你是一名运营商号卡业务的资深推广文案，擅长把资费、流量和办理条件写得清楚、可信、有吸引力。'
            . '必须遵守广告法和运营商宣传规范：不承诺收益、不使用“最”“第一”“百分百”等绝对化用语，不虚构赠送或返现。';
        $subject = $context === 'shop' ? '号卡店铺' : '号卡产品';
        $user = "请为下面这个{$subject}写一段【{$platformCfg['label']}】推广文案。\n"
            . "写作要求：{$platformCfg['style']}\n"
            . "输出要求：只输出可以直接发布的文案正文，不要解释、不要加“文案：”前缀；"
            . ($includeLink ? "文案中不要出现任何网址，链接会由系统在末尾统一追加。\n" : "文案中不要出现网址或二维码。\n")
            . "\n{$subject}信息：\n" . implode("\n", $infoText);

        try {
            $text = AiClient::chat($system, $user);
        } catch (\RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        }

        if ($includeLink) {
            $text = rtrim($text) . "\n\n" . $link;
        }

        \app\service\AuditLog::write($request, 'ai.generate', '生成 AI 推广文案', [
            'context'    => $context,
            'product_id' => $productId,
            'shop_name'  => $shopName,
            'platform'   => $platform,
            'with_link'  => $includeLink,
        ], ['category' => 'product', 'target_type' => $context === 'shop' ? 'shop' : 'product', 'target_id' => $context === 'shop' ? 0 : $productId]);

        return json_ok(['text' => $text, 'platform' => $platform]);
    }

    /** POST /admin/ai/test 连通性测试（消耗极少 token） */
    public function test(Request $request)
    {
        if ($deny = Rbac::guard($request, 'setting.api')) {
            return $deny;
        }
        try {
            $text = AiClient::chat('你是接口连通性测试助手。', '只回复两个字：正常');
        } catch (\RuntimeException $e) {
            return json_fail(422, $e->getMessage(), ['meta' => AiClient::lastMeta()]);
        }
        return json_ok([
            'ok'   => true,
            'msg'  => '连接正常，模型回复：' . mb_substr($text, 0, 40),
            'meta' => AiClient::lastMeta(),
        ]);
    }
}
