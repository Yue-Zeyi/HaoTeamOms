<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\ai\CardAdvisor;
use think\Request;

/**
 * C 端 AI 选卡
 *
 * 只处理店铺会话内的咨询；商品数据由 CardAdvisor 从 products 表读取，
 * AI 只负责对话与挑选，不直接写订单或改价格。
 */
class Ai extends BaseController
{
    /** GET /h5/ai/status */
    public function status(Request $request)
    {
        return json_ok(CardAdvisor::status());
    }

    /** POST /h5/ai/chat */
    public function chat(Request $request)
    {
        $messages = $request->post('messages', []);
        if (is_string($messages)) {
            $decoded = json_decode($messages, true);
            $messages = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($messages) || $messages === []) {
            return json_fail(422, '请先输入咨询内容');
        }

        $context = $request->post('context', []);
        if (is_string($context)) {
            $decoded = json_decode($context, true);
            $context = is_array($decoded) ? $decoded : [];
        }
        $profile = $request->post('profile', []);
        if (is_string($profile)) {
            $decoded = json_decode($profile, true);
            $profile = is_array($decoded) ? $decoded : [];
        }

        $shop = (string) ($request->shopSession['shop'] ?? '');
        if ($shop === '') {
            return json_fail(403, '请通过店铺专属链接进入');
        }
        if (!CardAdvisor::status()['enabled']) {
            return json_fail(422, 'AI 选卡暂不可用，请转人工客服', ['need_human' => true]);
        }
        if ($limited = CardAdvisor::hitLimit($shop, (string) $request->ip())) {
            return json_fail(429, $limited, ['need_human' => true]);
        }

        try {
            $result = CardAdvisor::chat($messages, (array) $context, (array) $profile);
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            // 轮数限制是给客户看的；其余上游/网络错误只记日志，不把内部细节抛给 C 端
            if (!str_contains($msg, '轮数')) {
                \think\facade\Log::error('H5 AI chat failed: ' . $msg);
                $msg = 'AI 助手暂时不可用，请转人工客服';
            }
            return json_fail(422, $msg, ['need_human' => true]);
        }

        return json_ok($result);
    }
}
