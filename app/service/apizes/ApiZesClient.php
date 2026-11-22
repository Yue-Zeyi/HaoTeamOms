<?php
declare(strict_types=1);

namespace app\service\apizes;

use RuntimeException;

/**
 * ApiZes 第三方接口客户端
 * 鉴权：X-Signature = HMAC-SHA256(json_encode(ksort后全部参数), secret_key)
 * 文档：见项目 docs/upstream/ApiZes.md
 */
class ApiZesClient
{
    /** 各接口单次消耗积分（用于统计，实际以 ApiZes 账单为准） */
    private const POINTS = [
        'real_online' => 5,
        'real_three'  => 14,
        'send_sms'    => 4,
        'express'     => 0.4,
        'balance'     => 0,
    ];

    /**
     * @param string $scene    调用场景：verify（C端验证）/ order_query（订单页查询）/ setting_test（后台测试）
     * @param int    $orderId  关联订单 ID（订单页查询时传）
     * @param string $operator 操作人
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $uid,
        private readonly string $secretKey,
        private readonly string $scene = '',
        private readonly int $orderId = 0,
        private readonly string $operator = '',
    ) {
    }

    /** 设置场景（链式调用，便于在不同入口复用同一客户端） */
    public function withScene(string $scene, int $orderId = 0, string $operator = ''): self
    {
        return new self($this->baseUrl, $this->uid, $this->secretKey, $scene, $orderId, $operator);
    }

    /**
     * 实时在网查询（5 积分/次）
     * @return array{status:string, carrier?:string, area?:string, raw:array}
     */
    public function realOnline(string $mobile): array
    {
        $res = $this->post('/api/RealOnline.php', ['query_number' => $mobile], true, 'real_online');
        $d = $res['detect_result'] ?? [];
        return [
            'status'  => (string) ($d['status'] ?? ''),
            'carrier' => (string) ($d['carrier'] ?? ''),
            'area'    => (string) ($d['area'] ?? ''),
            'raw'     => $res,
        ];
    }

    /**
     * 实名三要素核验（14 积分/次）
     * @return array{passed:bool, raw:array}
     */
    public function realThree(string $realName, string $idCard, string $mobile): array
    {
        $res = $this->post('/api/RealThree.php', [
            'realName' => $realName,
            'idCard'   => $idCard,
            'mobile'   => $mobile,
        ], true, 'real_three');
        $status = (int) ($res['detect_result']['status'] ?? 0);
        return ['passed' => $status === 1, 'raw' => $res];
    }

    /**
     * 发送短信验证码（4 积分/次）
     * @return array{ok:bool, bizId:string, raw:array}
     */
    public function sendSms(string $mobile, string $code): array
    {
        $res = $this->post('/api/ToSMS.php', ['mobile' => $mobile, 'code' => $code], true, 'send_sms');
        $bizId = (string) ($res['detect_result']['data']['bizId'] ?? '');
        return ['ok' => ($res['status'] ?? '') === 'success', 'bizId' => $bizId, 'raw' => $res];
    }

    /**
     * 物流轨迹查询（0.4 积分/次）
     * @return array{raw:array}
     */
    public function express(string $number, string $expressCode = 'auto', string $mobile = ''): array
    {
        $params = ['number' => $number, 'expressCode' => $expressCode];
        if ($mobile !== '') {
            $params['mobile'] = $mobile;
        }
        $res = $this->post('/api/Express.php', $params, true, 'express');
        return ['raw' => $res];
    }

    /**
     * 查询积分余额（免费，不带 timestamp）
     * @return array{balance:float, raw:array}
     */
    public function balance(): array
    {
        $res = $this->post('/api/GetBlance.php', [], false, 'balance');
        return ['balance' => (float) ($res['balance'] ?? 0), 'raw' => $res];
    }

    /**
     * 统一 POST：参数合并 uid + timestamp，签名后放 X-Signature 头
     *
     * 每次调用都会写 apizes_logs（成功/失败都记），便于排查与积分核对。
     *
     * @param bool   $withTimestamp 余额查询不需要 timestamp
     * @param string $api           接口标识（用于日志与积分统计）
     * @throws RuntimeException 网络失败或上游业务错误
     */
    public function post(string $path, array $params, bool $withTimestamp = true, string $api = ''): array
    {
        $payload = array_merge(['uid' => (int) $this->uid], $params);
        if ($withTimestamp) {
            $payload['timestamp'] = time();
        }

        // 签名：key 升序（SORT_STRING | SORT_FLAG_CASE）后 json_encode
        ksort($payload, SORT_STRING | SORT_FLAG_CASE);
        $signature = hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE), $this->secretKey);

        $url = rtrim($this->baseUrl, '/') . $path;
        $ch = curl_init($url);
        if ($ch === false) {
            $this->log($api, $path, $params, null, false, 0, 0, 0, 'curl init failed');
            throw new RuntimeException('curl init failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'X-Signature: ' . $signature,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $caInfo = (string) \think\facade\Env::get('http.cainfo', '');
        if ($caInfo !== '' && is_file($caInfo)) {
            curl_setopt($ch, CURLOPT_CAINFO, $caInfo);
        }

        $t0 = microtime(true);
        $body = curl_exec($ch);
        $costMs = (int) round((microtime(true) - $t0) * 1000);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($body === false) {
            $err = curl_error($ch);
            curl_close($ch);
            $this->log($api, $path, $params, null, false, -1, $costMs, 0, $err);
            throw new RuntimeException('ApiZes 请求失败: ' . $err);
        }
        curl_close($ch);

        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            $this->log($api, $path, $params, ['raw_body' => mb_substr((string) $body, 0, 500)], false, $httpCode, $costMs, 0, '响应非 JSON');
            throw new RuntimeException('ApiZes 响应非 JSON: ' . mb_substr((string) $body, 0, 200));
        }

        $isError = ($decoded['status'] ?? '') === 'error';
        $errMsg = $isError ? (string) ($decoded['message'] ?? '未知') : null;
        // 业务成功判定：非 error 且有 detect_result / balance 等数据
        $this->log($api, $path, $params, $decoded, !$isError, $httpCode, $costMs,
            self::POINTS[$api] ?? 0, $errMsg);

        if ($isError) {
            throw new RuntimeException('ApiZes 错误: ' . ($errMsg ?? '未知'));
        }
        return $decoded;
    }

    /**
     * 写调用日志（失败静默，绝不影响业务）
     *
     * @param array|null $response 响应原文（已解析）
     */
    private function log(
        string $api,
        string $path,
        array $request,
        ?array $response,
        bool $ok,
        int $httpCode,
        int $costMs,
        float $points,
        ?string $error = null
    ): void {
        try {
            \think\facade\Db::name('apizes_logs')->insert([
                'api'       => mb_substr($api !== '' ? $api : basename($path, '.php'), 0, 40),
                'api_path'  => mb_substr($path, 0, 100),
                'scene'     => mb_substr($this->scene, 0, 40),
                'request'   => json_encode($this->maskRequest($request), JSON_UNESCAPED_UNICODE),
                'response'  => $response === null ? null : json_encode($response, JSON_UNESCAPED_UNICODE),
                'ok'        => $ok ? 1 : 0,
                'http_code' => $httpCode,
                'cost_ms'   => $costMs,
                'points'    => $points,
                'error_msg' => $error !== null ? mb_substr($error, 0, 255) : null,
                'order_id'  => $this->orderId ?: null,
                'operator'  => $this->operator !== '' ? mb_substr($this->operator, 0, 50) : null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // 日志失败不影响主流程
        }
    }

    /** 请求参数脱敏：手机号/身份证打码 */
    private function maskRequest(array $params): array
    {
        $map = [
            'query_number' => 'phone',
            'mobile'       => 'phone',
            'realName'     => 'name',
            'idCard'       => 'idcard',
            'code'         => 'code',
        ];
        foreach ($params as $k => $v) {
            $kind = $map[$k] ?? null;
            if ($kind === null || !is_string($v) || $v === '') {
                continue;
            }
            $params[$k] = match ($kind) {
                'phone'  => strlen($v) >= 7 ? substr($v, 0, 3) . '****' . substr($v, -4) : '***',
                'idcard' => strlen($v) >= 8 ? substr($v, 0, 4) . str_repeat('*', 10) . substr($v, -4) : '***',
                'name'   => mb_substr($v, 0, 1) . str_repeat('*', max(1, mb_strlen($v) - 1)),
                'code'   => '***', // 短信验证码不记明文
                default  => $v,
            };
        }
        return $params;
    }
}
