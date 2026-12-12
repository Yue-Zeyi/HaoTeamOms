<?php
declare(strict_types=1);

namespace app\service;

use app\service\captcha\Manager as CaptchaManager;
use think\facade\Cache;

/**
 * 登录防护（防爆破）
 *
 * 三层递进，全部由 settings.login_protect 控制：
 *   1. 账号维度：连续失败 >= max_fail → 锁定 lock_minutes 分钟
 *   2. 账号维度：连续失败 >= captcha_after → 后续登录必须过人机验证
 *   3. IP 维度：窗口内失败 >= ip_max_fail → 该 IP 直接熔断
 *
 * 计数用 file Cache（项目无 Redis），键带时间窗口，成功登录立即清零。
 *
 * 为什么账号用「固定窗口 + 成功清零」而不是滑动窗口：
 *   运营看后台被锁会找运维，固定窗口的行为可预期（「15 分钟后自动解开」），
 *   滑动窗口会让用户在边界反复被延长时间，体验更差。
 */
final class LoginGuard
{
    /** 失败计数窗口（秒）：与 lock_minutes 同长，失败率统计不会无限累积 */
    private const WINDOW = 900;

    /** IP 失败统计窗口（秒）：取 15 分钟，够挡批量撞库又不误伤公用出口 IP */
    private const IP_WINDOW = 900;

    private array $cfg;

    public function __construct(?array $cfg = null)
    {
        $this->cfg = $cfg ?? CaptchaManager::config();
    }

    public function enabled(): bool
    {
        return (bool) ($this->cfg['enabled'] ?? true);
    }

    /**
     * 登录前置检查（在验密码之前调用）
     *
     * @return array{blocked: bool, msg: string, need_captcha: bool, remain: int, fail_count: int}
     *   blocked      true = 直接拒绝（返回 429）
     *   need_captcha true = 必须携带有效人机验证才能继续
     *   remain       blocked 时剩余秒数
     */
    public function check(string $username, string $ip): array
    {
        if (!$this->enabled()) {
            return ['blocked' => false, 'msg' => '', 'need_captcha' => false, 'remain' => 0, 'fail_count' => 0];
        }

        // ── 1. 账号 + IP 是否已锁定（避免攻击者锁死其他 IP 的管理员）
        $lockTtl = $this->currentLockTtl($username, $ip);
        if ($lockTtl > 0) {
            $remain = max(1, $lockTtl - time());
            $minutes = (int) ceil($remain / 60);
            return [
                'blocked'      => true,
                'msg'          => "登录失败次数过多，请 {$minutes} 分钟后再试",
                'need_captcha' => false,
                'remain'       => $remain,
                'fail_count'   => $this->failCount($username),
            ];
        }

        // ── 2. IP 熔断（防止换账号撞库）
        $ipFail = (int) Cache::store('file')->get($this->ipKey($ip), 0);
        if ($ipFail >= (int) ($this->cfg['ip_max_fail'] ?? 20)) {
            return [
                'blocked'      => true,
                'msg'          => '当前网络登录异常次数过多，请稍后再试',
                'need_captcha' => false,
                'remain'       => self::IP_WINDOW,
                'fail_count'   => $ipFail,
            ];
        }

        $failCount = $this->failCount($username);
        // provider=none 时前端拿不到任何验证题目，不能再要求 captcha_token，
        // 否则会陷入「提示需要人机验证但页面没有验证」的死循环。
        $captchaOff = (string) ($this->cfg['captcha_provider'] ?? 'pow') === 'none';
        $needCaptcha = !$captchaOff && $failCount >= (int) ($this->cfg['captcha_after'] ?? 3);

        return [
            'blocked'      => false,
            'msg'          => '',
            'need_captcha' => $needCaptcha,
            'remain'       => 0,
            'fail_count'   => $failCount,
        ];
    }

    /** 记录一次失败；返回是否因此被锁定 */
    public function fail(string $username, string $ip): array
    {
        if (!$this->enabled()) {
            return ['locked' => false, 'fail_count' => 0];
        }

        // 账号维度
        $fKey = $this->failKey($username);
        $count = (int) Cache::store('file')->get($fKey, 0) + 1;
        Cache::store('file')->set($fKey, $count, self::WINDOW);

        // IP 维度
        $iKey = $this->ipKey($ip);
        $ipCount = (int) Cache::store('file')->get($iKey, 0) + 1;
        Cache::store('file')->set($iKey, $ipCount, self::IP_WINDOW);

        // 达到阈值 → 锁定「账号 + 当前 IP」，不影响该账号从其他 IP 登录
        $locked = false;
        if ($count >= (int) ($this->cfg['max_fail'] ?? 5)) {
            $minutes = max(1, (int) ($this->cfg['lock_minutes'] ?? 15));
            $until   = time() + $minutes * 60;
            Cache::store('file')->set($this->lockKey($username, $ip), $until, $minutes * 60);
            $this->rememberLockIp($username, $ip, $minutes);
            // 锁定期内保留失败计数，解锁后自动过期
            $locked = true;
        }

        return ['locked' => $locked, 'fail_count' => $count, 'ip_fail' => $ipCount];
    }

    /** 登录成功：清空该账号的失败计数（IP 计数不清，避免被当成「洗白通道」） */
    public function success(string $username, string $ip = ''): void
    {
        Cache::store('file')->delete($this->failKey($username));
        if ($ip !== '') {
            Cache::store('file')->delete($this->lockKey($username, $ip));
            Cache::store('file')->delete($this->legacyLockKey($username, $ip));
            $this->forgetLockIp($username, $ip);
        }
        // 兼容旧版本按账号锁定的 key
        Cache::store('file')->delete($this->legacyLockKey($username, ''));
    }

    /**
     * 后台解锁（运维排查后手动放行）
     *
     * 锁是按「账号 + IP」存的，后台只有一个账号名，所以锁定时会额外登记
     * 该账号用过的 IP；解锁时逐个删除。旧版本没有登记表，额外尝试最后登录 IP。
     */
    public function unlock(string $username, string $ip = ''): void
    {
        $ips = $this->lockIps($username);
        foreach ($ips as $one) {
            Cache::store('file')->delete($this->lockKey($username, $one));
            Cache::store('file')->delete($this->legacyLockKey($username, $one));
        }
        Cache::store('file')->delete($this->lockIndexKey($username));

        Cache::store('file')->delete($this->failKey($username));
        if ($ip !== '') {
            Cache::store('file')->delete($this->lockKey($username, $ip));
            Cache::store('file')->delete($this->legacyLockKey($username, $ip));
        }
        Cache::store('file')->delete($this->legacyLockKey($username, ''));
    }

    /**
     * 账号当前是否被登录锁定（账户管理列表展示 + 解锁按钮）
     *
     * @return array{locked: bool, remain: int, minutes: int}
     */
    public function lockStatus(string $username, string $ip = ''): array
    {
        if (!$this->enabled()) {
            return ['locked' => false, 'remain' => 0, 'minutes' => 0];
        }

        $remain = 0;
        foreach ($this->lockIps($username) as $one) {
            $ttl = (int) Cache::store('file')->get($this->lockKey($username, $one), 0);
            if ($ttl > 0) {
                $remain = max($remain, $ttl - time());
            }
        }

        // 旧版本的 key 没有 IP 登记表，只能按最后登录 IP 兜底判断
        if ($ip !== '') {
            $legacy = (int) Cache::store('file')->get($this->legacyLockKey($username, $ip), 0);
            if ($legacy > 0) {
                $remain = max($remain, $legacy - time());
            }
        }

        // 更老/未知 IP 的锁无法枚举：失败次数已达阈值时保守显示为锁定，
        // 管理员点「解锁」会同时清空失败计数，不会把正常账户卡住。
        if ($remain <= 0 && $this->failCount($username) >= (int) ($this->cfg['max_fail'] ?? 5)) {
            $remain = max(1, (int) ($this->cfg['lock_minutes'] ?? 15) * 60);
        }

        $remain = max(0, $remain);
        return [
            'locked'  => $remain > 0,
            'remain'  => $remain,
            'minutes' => $remain > 0 ? (int) ceil($remain / 60) : 0,
        ];
    }

    public function failCount(string $username): int
    {
        return (int) Cache::store('file')->get($this->failKey($username), 0);
    }

    /** 剩余可尝试次数（给前端提示「还可尝试 N 次」） */
    public function remainAttempts(string $username): int
    {
        if (!$this->enabled()) return PHP_INT_MAX;
        $max = (int) ($this->cfg['max_fail'] ?? 5);
        return max(0, $max - $this->failCount($username));
    }

    /** 当前账号的锁（新 key 优先；遇到旧 key 时迁移到新 key 并登记 IP） */
    private function currentLockTtl(string $username, string $ip): int
    {
        $ttl = (int) Cache::store('file')->get($this->lockKey($username, $ip), 0);
        if ($ttl > 0) {
            return $ttl;
        }

        $legacy = (int) Cache::store('file')->get($this->legacyLockKey($username, $ip), 0);
        if ($legacy > 0) {
            $ttl = max(1, $legacy - time());
            Cache::store('file')->set($this->lockKey($username, $ip), $legacy, $ttl);
            $this->rememberLockIp($username, $ip, (int) ceil($ttl / 60));
            Cache::store('file')->delete($this->legacyLockKey($username, $ip));
            return $legacy;
        }

        return 0;
    }

    /** 记录被锁账号用过的 IP，供后台解锁时精确清理 */
    private function rememberLockIp(string $username, string $ip, int $minutes): void
    {
        if ($ip === '') {
            return;
        }
        $key = $this->lockIndexKey($username);
        $ips = Cache::store('file')->get($key, []);
        $ips = is_array($ips) ? array_values(array_unique(array_map('strval', $ips))) : [];
        if (!in_array($ip, $ips, true)) {
            $ips[] = $ip;
        }
        Cache::store('file')->set($key, $ips, max(3600, $minutes * 60 + 3600));
    }

    private function forgetLockIp(string $username, string $ip): void
    {
        $key = $this->lockIndexKey($username);
        $ips = Cache::store('file')->get($key, []);
        if (!is_array($ips)) {
            return;
        }
        $ips = array_values(array_filter($ips, static fn($one) => (string) $one !== $ip));
        if ($ips === []) {
            Cache::store('file')->delete($key);
        } else {
            Cache::store('file')->set($key, $ips, 3600);
        }
    }

    /** 该账号登记过的锁定 IP */
    private function lockIps(string $username): array
    {
        $ips = Cache::store('file')->get($this->lockIndexKey($username), []);
        return is_array($ips) ? array_values(array_filter(array_map('strval', $ips), static fn($ip) => $ip !== '')) : [];
    }

    private function failKey(string $username): string
    {
        return 'lg:fail:' . $this->userHash($username);
    }

    /**
     * 新 key 带账号前缀，便于按账号枚举该账号的所有 IP 锁。
     * 旧 key 仅 md5(username|ip)，无法枚举，保留兼容读取/迁移。
     */
    private function lockKey(string $username, string $ip = ''): string
    {
        return 'lg:lock:' . $this->userHash($username) . ':' . md5($ip);
    }

    private function legacyLockKey(string $username, string $ip = ''): string
    {
        return 'lg:lock:' . md5(strtolower(trim($username)) . '|' . $ip);
    }

    private function lockIndexKey(string $username): string
    {
        return 'lg:lockips:' . $this->userHash($username);
    }

    private function userHash(string $username): string
    {
        return md5(strtolower(trim($username)));
    }

    private function ipKey(string $ip): string
    {
        return 'lg:ip:' . md5($ip);
    }
}
