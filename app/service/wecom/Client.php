<?php
declare(strict_types=1);

namespace app\service\wecom;

use app\service\http\HttpFactory;
use RuntimeException;

/**
 * 企业微信 API 客户端
 *
 * 只封装阶段 1 需要的接口：通讯录、OAuth 身份、应用消息、JS-SDK ticket。
 * 所有请求都带 access_token；token 失效（40014/42001/40001）自动强刷重试一次。
 */
final class Client
{
    private const API = 'https://qyapi.weixin.qq.com';

    /** @var 'app'|'contacts' */
    private string $tokenType;

    public function __construct(string $tokenType = 'app')
    {
        $this->tokenType = $tokenType === 'contacts' ? 'contacts' : 'app';
    }

    /** GET 接口 */
    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, $query, null);
    }

    /** POST JSON 接口 */
    public function post(string $path, array $data = []): array
    {
        return $this->request('POST', $path, [], $data);
    }

    /** 应用信息（测试连接） */
    public function agentInfo(): array
    {
        return $this->get('/cgi-bin/agent/get', ['agentid' => Config::all()['agent_id']]);
    }

    /** 通讯录成员（含姓名/部门/状态） */
    public function listUsers(int $departmentId = 1): array
    {
        $data = $this->get('/cgi-bin/user/list', [
            'department_id' => $departmentId,
            'fetch_child'   => 1,
        ]);
        return is_array($data['userlist'] ?? null) ? $data['userlist'] : [];
    }

    /** 单个成员 */
    public function getUser(string $userid): array
    {
        return $this->get('/cgi-bin/user/get', ['userid' => $userid]);
    }

    /**
     * OAuth 授权码换成员身份
     *
     * snsapi_base 下只返回 UserId；外部联系人返回 OpenId，不用于后台登录。
     */
    public function getUserInfoByCode(string $code): array
    {
        $data = $this->get('/cgi-bin/user/getuserinfo', ['code' => $code]);
        return [
            'userid'          => (string) ($data['UserId'] ?? $data['userid'] ?? ''),
            'openid'          => (string) ($data['OpenId'] ?? $data['openid'] ?? ''),
            'external_userid' => (string) ($data['external_userid'] ?? ''),
            'raw'             => $data,
        ];
    }

    /**
     * 发送应用消息
     *
     * @param array $message touser/toparty/totag + msgtype + 对应内容
     */
    public function sendAppMessage(array $message): array
    {
        $message['agentid'] = (int) Config::all()['agent_id'];
        return $this->post('/cgi-bin/message/send', $message);
    }

    /** JS-SDK ticket（缓存 2 小时，过期前 5 分钟刷新） */
    public function jsapiTicket(): string
    {
        $cfg = Config::all();
        $cache = \think\facade\Cache::store('file');
        $key = 'wecom:jsapi:' . md5($cfg['corp_id'] . '|' . $cfg['agent_id']);
        $cached = $cache->get($key);
        if (is_array($cached) && !empty($cached['ticket']) && (int) ($cached['expire'] ?? 0) > time() + 300) {
            return (string) $cached['ticket'];
        }

        $data = $this->get('/cgi-bin/get_jsapi_ticket');
        $ticket = (string) ($data['ticket'] ?? '');
        if ($ticket === '') {
            throw new RuntimeException('企业微信 JS-SDK ticket 获取失败');
        }
        $expire = time() + max(300, (int) ($data['expires_in'] ?? 7200));
        $cache->set($key, ['ticket' => $ticket, 'expire' => $expire], max(300, $expire - time() - 300));
        return $ticket;
    }

    /** 创建联系我二维码（阶段 2 用） */
    public function createContactWay(array $payload): array
    {
        return $this->post('/cgi-bin/externalcontact/add_contact_way', $payload);
    }

    /** 外部联系人详情（阶段 2 用） */
    public function getExternalContact(string $externalUserid): array
    {
        return $this->get('/cgi-bin/externalcontact/get', ['external_userid' => $externalUserid]);
    }

    /**
     * @return array 成功时返回原始响应（含 errcode=0）
     */
    private function request(string $method, string $path, array $query, ?array $json, bool $retried = false): array
    {
        $token = Token::get($this->tokenType, $retried);
        $query['access_token'] = $token;
        $url = self::API . $path;

        try {
            $options = ['timeout' => 10, 'query' => $query];
            if ($json !== null) {
                $options['json'] = $json;
                $options['headers'] = ['Content-Type' => 'application/json'];
            }
            $resp = HttpFactory::client()->request($method, $url, $options);
        } catch (\Throwable $e) {
            throw new RuntimeException('企业微信接口请求失败：' . $e->getMessage());
        }

        $body = json_decode((string) $resp->getBody(), true);
        if (!is_array($body)) {
            throw new RuntimeException('企业微信接口返回异常（HTTP ' . $resp->getStatusCode() . '）');
        }

        $errcode = (int) ($body['errcode'] ?? 0);
        if (in_array($errcode, [40001, 40014, 42001], true) && !$retried) {
            usleep(200000);
            Token::flush();
            return $this->request($method, $path, $query, $json, true);
        }
        if ($errcode !== 0) {
            $msg = (string) ($body['errmsg'] ?? '未知错误');
            throw new RuntimeException("企业微信接口错误（{$errcode}）：{$msg}");
        }

        return $body;
    }
}
