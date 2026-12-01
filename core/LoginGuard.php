<?php
/* ============================================================
 * LoginGuard · 登录守卫（S1 防入侵加固）
 * ------------------------------------------------------------
 * 能力：
 *  1. 密码哈希：Argon2id 慢哈希（password_hash / password_verify），
 *     兼容旧 md5 格式并标记"需升级"（登录成功后自动迁移）
 *  2. 渐进式锁定：用户名维度 ≥5 次失败、IP 维度 ≥10 次失败触发锁定，
 *     锁定时长 = 15min × 2^(超额次数)，封顶 24h（无状态：纯查询实现，重启不丢）
 *  3. 速率限制：单 IP 60 秒内登录尝试 ≥30 次 → 拒绝
 *  4. 一次性 nonce：登录页下发、POST 校验、用过即废（防重放登录包）
 *  5. 审计日志：login_attempts 全链路（时间/IP/用户名/成败/原因）
 * 铁律：永不信任客户端——本类所有逻辑服务端执行，不依赖前端任何"秘密"
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class LoginGuard`（平台级治本）。 */
if (class_exists('LoginGuard', false)) { return; }

final class LoginGuard
{
    private const WINDOW_MIN = 60;        // 失败计数窗口（分钟）
    private const USER_TH = 5;            // 用户名维度锁定阈值
    private const IP_TH = 10;             // IP 维度锁定阈值
    private const RATE_WINDOW = 60;       // 限速窗口（秒）
    private const RATE_MAX = 30;          // 窗口内最大尝试
    private const BASE_MIN = 15;          // 基础锁定分钟
    private const CAP_MIN = 1440;         // 封顶 24h

    /* ── 配置驱动层（2026-09-22 掘其用接线）─────────────────────────────
       原这 7 个值只是 const ⇒ 配置中心里同名/等义配置改了**完全不生效**（"配置中心在撒谎"，违 B.10.2）。
       现改为：**优先读 sys_config，读不到才回退到上面的 const 默认值**（安全兜底：绝不放松）。 */
    private static ?array $cfgCache = null;

    private static function cfg(string $key, int $default): int
    {
        if (self::$cfgCache === null) {
            self::$cfgCache = [];
            try {
                require_once __DIR__ . '/Database.php';
                $pdo = self::pdo();
                foreach ($pdo->query('SELECT config_key, config_value FROM sys_config') as $r) {
                    self::$cfgCache[(string) $r['config_key']] = (string) $r['config_value'];
                }
            } catch (Throwable $e) {
                self::$cfgCache = [];
            }
        }
        $v = self::$cfgCache[$key] ?? null;
        if ($v === null || trim((string) $v) === '') { return $default; }
        $n = (int) $v;
        return $n > 0 ? $n : $default;
    }

    private static function windowMin(): int { return self::cfg('login_window_minutes', self::WINDOW_MIN); }
    private static function userTh(): int    { return self::cfg('login_max_fails', self::USER_TH); }
    private static function ipTh(): int      { return self::cfg('login_ip_max_fails', self::IP_TH); }
    private static function rateWindow(): int{ return self::cfg('login_rate_window', self::RATE_WINDOW); }
    private static function rateMax(): int   { return self::cfg('login_rate_max', self::RATE_MAX); }
    private static function baseMin(): int   { return self::cfg('login_lock_minutes', self::BASE_MIN); }
    private static function capMin(): int    { return self::cfg('login_cap_minutes', self::CAP_MIN); }

    private static function pdo(): PDO
    {
        return Database::pdo();
    }

    /* ================= 密码哈希 ================= */

    /** Argon2id 哈希（自动随机盐 + 慢哈希，抗 GPU 穷举） */
    public static function hashPassword(string $plain): string
    {
        return password_hash($plain, PASSWORD_ARGON2ID);
    }

    /**
     * 校验密码。返回 [是否通过, 是否需升级存储格式]
     * - Argon2id/bcrypt（$ 开头）：password_verify
     * - 旧 md5（32 hex）：兼容校验，命中则标记需升级
     */
    public static function verifyPassword(string $plain, string $stored): array
    {
        if ($stored === '') { return [false, false]; }
        if ($stored[0] === '$') { return [password_verify($plain, $stored), false]; }
        if (preg_match('/^[a-f0-9]{32}$/i', $stored) && hash_equals(strtolower($stored), md5($plain))) {
            return [true, true];
        }
        return [false, false];
    }

    /* ================= 审计日志 ================= */

    public static function audit(string $username, string $ip, int $success, string $reason = ''): void
    {
        try {
            self::pdo()->prepare('INSERT INTO login_attempts (user_name, ip, success, reason, created_at) VALUES (?,?,?,?,datetime("now","localtime"))')
                ->execute([$username, $ip, $success ? 1 : 0, $reason]);
        } catch (Throwable $e) { /* 审计失败不阻断登录 */ }
    }

    /* ================= 失败计数 / 锁定 ================= */

    /** 窗口内凭据类失败次数（bad_nonce/rate_limited/locked 不计入，防恶意毒化锁定） */
    private static function failCount(string $key, string $col): int
    {
        $st = self::pdo()->prepare("SELECT COUNT(*) FROM login_attempts WHERE $col=? AND success=0 AND reason IN ('bad_credentials','no_such_user','bad_totp') AND created_at >= datetime('now','localtime','-" . self::windowMin() . " minutes')");
        $st->execute([$key]);
        return (int) $st->fetchColumn();
    }

    /**
     * 锁定判定：返回剩余锁定分钟（0 = 未锁定）
     * 锁定起点 = 窗口内第 threshold 次失败时刻；时长 = 15min × 2^超额，封顶 24h
     */
    private static function lockUntil(string $key, string $col, int $threshold): int
    {
        $cnt = self::failCount($key, $col);
        if ($cnt < $threshold) { return 0; }
        $off = $cnt - $threshold;
        $st = self::pdo()->prepare("SELECT created_at FROM login_attempts WHERE $col=? AND success=0 ORDER BY rowid DESC LIMIT 1 OFFSET ?");
        $st->execute([$key, $off]);
        $t0 = (string) $st->fetchColumn();
        if ($t0 === '') { return 0; }
        $exp = min($off, 10); // 防位移溢出，10 级后已封顶
        $mins = min(self::baseMin() * (1 << $exp), self::capMin());
        return strtotime($t0) + $mins * 60;
    }

    /** 用户/IP 双维度取更严：返回剩余锁定分钟 */
    public static function lockedMinutes(string $username, string $ip): int
    {
        $u = self::lockUntil($username, 'user_name', self::userTh());
        $i = self::lockUntil($ip, 'ip', self::ipTh());
        $until = max($u, $i);
        return $until > 0 ? max(0, (int) ceil(($until - time()) / 60)) : 0;
    }

    /** 是否需要验证码：与本次登录相关的凭据类失败（该用户或该 IP）累计 ≥2 次 */
    public static function needCaptcha(string $username, string $ip): bool
    {
        // 回环 IP 豁免 IP 维度（本地开发共享 IP 不互相牵连），只按用户名
        if (in_array($ip, ['127.0.0.1', '::1', ''], true)) {
            return $username !== '' && self::failCount($username, 'user_name') >= 2;
        }
        $st = self::pdo()->prepare("SELECT COUNT(*) FROM login_attempts WHERE success=0 AND reason IN ('bad_credentials','no_such_user','bad_totp') AND (user_name=? OR ip=?) AND created_at >= datetime('now','localtime','-" . self::windowMin() . " minutes')");
        $st->execute([$username, $ip]);
        return (int) $st->fetchColumn() >= 2;
    }

    /* ================= 速率限制 ================= */

    /** 单 IP 滑动窗口限速：60 秒内尝试 ≥30 次 → true（拒绝） */
    public static function rateLimited(string $ip): bool
    {
        $st = self::pdo()->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip=? AND created_at >= datetime('now','localtime','-" . self::rateWindow() . " seconds')");
        $st->execute([$ip]);
        return (int) $st->fetchColumn() >= self::rateMax();
    }

    /* ================= 一次性 nonce ================= */

    public static function issueNonce(): string
    {
        $n = bin2hex(random_bytes(16));
        $_SESSION['login_nonce'] = $n;
        return $n;
    }

    /** 校验并立即作废（一次性，防重放） */
    public static function verifyNonce(string $n): bool
    {
        $ok = isset($_SESSION['login_nonce']) && $n !== '' && hash_equals((string) $_SESSION['login_nonce'], $n);
        unset($_SESSION['login_nonce']);
        return $ok;
    }

    /* ================= 成功 / 失败记录 ================= */

    public static function recordSuccess(string $username, string $ip): void
    {
        self::audit($username, $ip, 1, 'ok');
    }

    public static function recordFail(string $username, string $ip, string $reason = 'bad_credentials'): void
    {
        self::audit($username, $ip, 0, $reason);
    }
}
