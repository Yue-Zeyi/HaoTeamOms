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

    /**
     * 通讯录成员（含姓名/部门/状态）
     *
     * user/list 不支持 fetch_child，必须先拉部门列表，再按部门逐个拉成员，
     * 否则子部门员工会全部漏掉。
     */
    public function listUsers(int $departmentId = 1): array
    {
        $ids = [$departmentId];
        try {
            $dept = $this->get('/cgi-bin/department/list');
            foreach ((array) ($dept['department'] ?? []) as $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        } catch (\Throwable) {
            // 无部门列表权限时至少拉根部门，避免整体失败
        }
        $ids = array_values(array_unique($ids));

        $users = [];
        foreach ($ids as $id) {
            $data = $this->get('/cgi-bin/user/list', ['department_id' => $id]);
            foreach ((array) ($data['userlist'] ?? []) as $user) {
                $userid = (string) ($user['userid'] ?? '');
                if ($userid === '') {
                    continue;
                }
                $users[$userid] = $user;
            }
        }
        return array_values($users);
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
        // 新版 OAuth2 / 扫码登录统一使用 auth/getuserinfo；
        // user/getuserinfo 为旧接口，逐步废弃。
        $data = $this->get('/cgi-bin/auth/getuserinfo', ['code' => $code]);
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
        return $this->ticket('jsapi', '/cgi-bin/get_jsapi_ticket', []);
    }

    /**
     * 企业微信 agentConfig 专用 ticket
     *
     * wx.config 用 get_jsapi_ticket；wx.agentConfig 必须用
     * ticket/get?type=agent_config，两者不能混用，否则 agentConfig 验签失败，
     * getCurExternalContact 永远拿不到当前客户。
     */
    public function agentJsapiTicket(): string
    {
        return $this->ticket('agent', '/cgi-bin/ticket/get', ['type' => 'agent_config']);
    }

    /** @param array<string,string> $query */
    private function ticket(string $kind, string $path, array $query): string
    {
        $cfg = Config::all();
        $cache = \think\facade\Cache::store('file');
        $key = 'wecom:' . $kind . '_ticket:' . md5($cfg['corp_id'] . '|' . $cfg['agent_id']);
        $cached = $cache->get($key);
        if (is_array($cached) && !empty($cached['ticket']) && (int) ($cached['expire'] ?? 0) > time() + 300) {
            return (string) $cached['ticket'];
        }

        $data = $this->get($path, $query);
        $ticket = (string) ($data['ticket'] ?? '');
        if ($ticket === '') {
            throw new RuntimeException('企业微信 JS-SDK ticket 获取失败（' . $kind . '）');
        }
        $expire = time() + max(300, (int) ($data['expires_in'] ?? 7200));
        $cache->set($key, ['ticket' => $ticket, 'expire' => $expire], max(300, $expire - time() - 300));
        return $ticket;
    }

    /** 创建企业标签 */
    public function addCorpTag(array $payload): array
    {
        return $this->post('/cgi-bin/externalcontact/add_corp_tag', $payload);
    }

    /** 给外部联系人打标签 */
    public function markTag(array $payload): array
    {
        return $this->post('/cgi-bin/externalcontact/mark_tag', $payload);
    }

    /**
     * 配置了客户联系功能的成员 UserID 列表
     *
     * 只有这些成员才能调用 externalcontact/list；
     * 其他成员直接调用会返回 84061（not external contact）。
     */
    public function getFollowUserList(): array
    {
        $res = $this->get('/cgi-bin/externalcontact/get_follow_user_list');
        return array_values(array_filter(array_map(
            'strval',
            (array) ($res['follow_user'] ?? [])
        ), static fn($v) => $v !== ''));
    }

    /** 创建联系我二维码 */
    public function createContactWay(array $payload): array
    {
        return $this->post('/cgi-bin/externalcontact/add_contact_way', $payload);
    }

    /** 外部联系人详情 */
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
            $hint = '';
            if ($errcode === 60011) {
                $hint = '；请检查：① 自建应用是否在「客户联系 → 权限配置 → 可调用接口的应用」中选中；'
                    . '② 应用是否有通讯录权限及可见范围；③ AgentID 与应用 Secret 是否对应。当前接口：' . $path;
            }
            throw new RuntimeException("企业微信接口错误（{$errcode}）：{$msg}{$hint}");
        }

        return $body;
    }
}
