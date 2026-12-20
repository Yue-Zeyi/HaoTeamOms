<?php
declare(strict_types=1);

namespace app\h5\controller;

use app\BaseController;
use app\service\OrderPhotoService;
use app\service\OrderService;
use app\service\SettingService;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;
use think\Request;

/**
 * C 端订单材料照片上传（凭订单专属 token，免登录）
 *
 * 安全边界：
 *   - token 只能定位一个订单，且只允许上传照片
 *   - info 不返回旧照片 URL、完整地址、身份证明文
 *   - 上传/提交都有 token + IP 双层限频
 */
class Photo extends BaseController
{
    /** GET /h5/photo/info?token=xxx */
    public function info(Request $request)
    {
        $token = strtolower(trim((string) $request->get('token', '')));
        $order = $this->resolveOrder($token);
        if ($order === null) {
            return json_fail(404, '上传链接无效，请联系客服重新获取');
        }
        if (OrderPhotoService::isLinkExpired($order)) {
            return json_fail(410, '上传链接已过期，请联系客服重新获取');
        }
        if ((int) ($order['status'] ?? 0) === 4) {
            return json_fail(410, '订单已终止，无需再上传材料');
        }

        $requirements = OrderPhotoService::requirements($order);
        if ($requirements === []) {
            return json_fail(410, '该订单无需补充材料');
        }

        $snapshot = $this->decodeArray($order['product_snapshot'] ?? null);
        $title = trim((string) ($snapshot['title'] ?? ''));
        if ($title === '') {
            $title = (string) (Db::name('products')->where('id', (int) $order['product_id'])->value('title') ?? '');
        }

        $siteName = (string) SettingService::get('site_name', '');
        $siteContact = (string) SettingService::get('site_contact', '');
        $shopCode = strtolower(trim((string) ($order['promo_user_code'] ?? '')));
        if ($shopCode !== '') {
            $owner = Db::name('admins')
                ->where('shop_code', $shopCode)
                ->where('status', 1)
                ->field('shop_config')
                ->find();
            if ($owner) {
                $shopCfg = is_string($owner['shop_config'])
                    ? (json_decode($owner['shop_config'], true) ?: [])
                    : (is_array($owner['shop_config'] ?? null) ? $owner['shop_config'] : []);
                if (trim((string) ($shopCfg['site_name'] ?? '')) !== '') {
                    $siteName = (string) $shopCfg['site_name'];
                }
                if (trim((string) ($shopCfg['site_contact'] ?? '')) !== '') {
                    $siteContact = (string) $shopCfg['site_contact'];
                }
            }
        }

        return json_ok([
            'order_no'        => (string) ($order['order_no'] ?? ''),
            'product_title'   => $title,
            'receiver_name'   => $this->maskName((string) ($order['receiver_name'] ?? '')),
            'receiver_phone'  => mask_phone((string) ($order['receiver_phone'] ?? '')),
            'status_text'     => OrderService::STATUS_LABELS[(int) ($order['status'] ?? 0)] ?? '',
            'expires_at'      => (string) ($order['photo_link_expires_at'] ?? ''),
            'last_at'         => (string) ($order['photo_link_last_at'] ?? ''),
            'submit_count'    => (int) ($order['photo_link_count'] ?? 0),
            'requirements'    => $requirements,
            'contact'         => $siteContact,
            'site_name'       => $siteName,
        ]);
    }

    /** POST /h5/photo/upload  multipart: token + file */
    public function upload(Request $request)
    {
        $token = strtolower(trim((string) $request->post('token', '')));
        $order = $this->resolveOrder($token);
        if ($order === null) {
            return json_fail(404, '上传链接无效，请联系客服重新获取');
        }
        if (OrderPhotoService::isLinkExpired($order)) {
            return json_fail(410, '上传链接已过期，请联系客服重新获取');
        }
        if ((int) ($order['status'] ?? 0) === 4) {
            return json_fail(410, '订单已终止，无需再上传材料');
        }
        if (OrderPhotoService::requirements($order) === []) {
            return json_fail(410, '该订单无需补充材料');
        }

        $tokenKey = 'photo:up:token:' . md5($token);
        $ipKey = 'photo:up:ip:' . md5((string) $request->ip());
        if ($this->overLimit($tokenKey, 30, 3600) || $this->overLimit($ipKey, 60, 3600)) {
            return json_fail(429, '上传太频繁，请稍后再试');
        }

        $file = $request->file('file');
        if (!$file) {
            return json_fail(422, '请选择照片文件');
        }

        try {
            return json_ok(OrderPhotoService::storeUploadedFile($file));
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        } catch (\Throwable $e) {
            return json_fail(500, '照片保存失败，请重试');
        }
    }

    /** POST /h5/photo/submit  body: {token, photos:{idcard_front:token,...}} */
    public function submit(Request $request)
    {
        $token = strtolower(trim((string) $request->post('token', '')));
        $order = $this->resolveOrder($token);
        if ($order === null) {
            return json_fail(404, '上传链接无效，请联系客服重新获取');
        }
        if (OrderPhotoService::isLinkExpired($order)) {
            return json_fail(410, '上传链接已过期，请联系客服重新获取');
        }
        if ((int) ($order['status'] ?? 0) === 4) {
            return json_fail(410, '订单已终止，无需再上传材料');
        }
        if (OrderPhotoService::requirements($order) === []) {
            return json_fail(410, '该订单无需补充材料');
        }

        $tokenKey = 'photo:submit:token:' . md5($token);
        $ipKey = 'photo:submit:ip:' . md5((string) $request->ip());
        if ($this->overLimit($tokenKey, 10, 3600) || $this->overLimit($ipKey, 20, 3600)) {
            return json_fail(429, '提交太频繁，请稍后再试');
        }

        $photos = (array) $request->post('photos', []);
        if ($photos === []) {
            return json_fail(422, '请先上传需要补充的照片');
        }

        try {
            OrderPhotoService::save($order, $photos, '客户自助上传');
        } catch (RuntimeException $e) {
            return json_fail(422, $e->getMessage());
        } catch (\Throwable $e) {
            return json_fail(500, '照片提交失败，请稍后重试');
        }

        // 统计字段写失败不影响「照片已提交」的结果
        try {
            OrderPhotoService::touchLink((int) $order['id']);
        } catch (\Throwable) {
            // 静默：照片已经落库，不能因为计数失败让客户重试
        }

        // 不向客户暴露上游同步结果：本地已保存即视为提交成功
        return json_ok(['ok' => true]);
    }

    private function resolveOrder(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        return OrderPhotoService::findByToken($token);
    }

    /** 简单计数限频（file cache，无 Redis 依赖） */
    private function overLimit(string $key, int $max, int $ttl): bool
    {
        $n = (int) Cache::get($key, 0);
        if ($n >= $max) {
            return true;
        }
        Cache::set($key, $n + 1, $ttl);
        return false;
    }

    private function maskName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '—';
        }
        return mb_substr($name, 0, 1) . '**';
    }

    private function decodeArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            return (array) $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }
}
