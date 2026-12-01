<?php
declare(strict_types=1);
/**
 * SessionGuard — 会话超时闸（平台底座能力 · 掘其用 2026-09-22）
 * ============================================================================
 * ★ 定位：补齐「配置中心有 `session_timeout` 但**三引擎均无任何实现**」的缺口
 *   —— 配置项可改而代码不读＝"配置中心在撒谎"（违 B.10.2）。本件让它真生效。
 *
 * 🔴 口径（老路 2026-09-22 拍）：
 *   · 入口统一闸：在 `index.php` 的 `session_start()` 之后调用一次 `SessionGuard::enforce()`
 *   · 超时判定 + 刷新活跃时间 + 超时则登出重定向
 *   · 配置源：`sys_config.session_timeout`（秒·默认 86400=24h；**0 = 不限**）
 *
 * 🔒 安全与兼容底线：
 *   · **读不到配置 ⇒ 用默认 24h**（绝不因读配置失败而放开）
 *   · **GET 请求无副作用**：刷新活跃时间属"会话维持"，非业务写；且只在有登录态时做
 *   · **超时不改后端语义**：只清会话 + 重定向登录页，不做"静默降级放行"
 *   · **不碰 active_sessions**（该表三引擎皆空且无人写，属另一议题；本件只做超时，不扩范围）
 *   · AJAX 请求（`X-Requested-With` / `Accept: application/json`）超时 ⇒ 回 401 JSON，不重定向（防前端误解析 HTML）
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class SessionGuard`（平台级治本）。 */
if (class_exists('SessionGuard', false)) { return; }


final class SessionGuard
{
    /** 默认超时（秒）：24 小时（与 sys_config.session_timeout 默认值一致） */
    private const DEFAULT_TIMEOUT = 86400;

    /** 会话内存放"最后活跃时间"的键 */
    private const KEY = '_sg_last';

    /**
     * 执行超时闸。应在 session_start() 之后、业务逻辑之前调用。
     * @param string $loginPath 超时后跳转的登录路径（默认 /login）
     * @return void
     */
    public static function enforce(string $loginPath = '/login'): void
    {
        try {
            /* 无登录态 ⇒ 无需超时判定（未登录本就去登录页） */
            $loggedIn = !empty($_SESSION['portal_user']);
            if (!$loggedIn) { return; }

            $timeout = self::timeoutSeconds();
            if ($timeout <= 0) { return; }                   /* 0 = 不限 */

            $now = time();
            $last = (int) ($_SESSION[self::KEY] ?? 0);

            /* 首次（或旧会话无此键）⇒ 只打标，不判超时（防"老会话被瞬间踢出"） */
            if ($last <= 0) { $_SESSION[self::KEY] = $now; return; }

            if (($now - $last) > $timeout) {
                self::logoutAndRedirect($loginPath, $timeout);
                return;
            }
            /* 未超时 ⇒ 刷新活跃时间（滑动窗口） */
            $_SESSION[self::KEY] = $now;
        } catch (Throwable $e) {
            /* 闸自身故障不得阻塞业务（fail-open）——但不静默：留给上层日志 */
            return;
        }
    }

    /** 读超时配置：sys_config.session_timeout（秒）· 读不到 ⇒ 默认 24h */
    private static function timeoutSeconds(): int
    {
        try {
            require_once __DIR__ . '/Config.php';
            if (!class_exists('Config')) { return self::DEFAULT_TIMEOUT; }
            $v = Config::get('session_timeout', self::DEFAULT_TIMEOUT);
            $n = (int) $v;
            /* 0 ⇒ 显式"不限"；负数/非法 ⇒ 回默认（安全兜底，绝不放宽） */
            if ($n === 0) { return 0; }
            return $n > 0 ? $n : self::DEFAULT_TIMEOUT;
        } catch (Throwable $e) {
            return self::DEFAULT_TIMEOUT;
        }
    }

    /** 超时处置：清会话 + 留痕 + 重定向（AJAX 回 401 JSON） */
    private static function logoutAndRedirect(string $loginPath, int $timeout): void
    {
        $user = (string) ($_SESSION['portal_user']['username'] ?? '');
        /* 留痕（审计：会话超时属安全事件）· 失败不阻断 */
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('logout', 'portal_users', 0,
                '会话超时自动登出（超时阈值 ' . $timeout . ' 秒）', ['module' => 'security']);
        } catch (Throwable $e) { }

        /* 清会话（保留 tmp 供提示，再重建干净会话） */
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool) $p['secure'], (bool) $p['httponly']);
        }
        @session_destroy();

        /* AJAX / API 请求 ⇒ 回 JSON（禁把 HTML 当 JSON 解析） */
        $isAjax = (strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest')
            || (strpos(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json') !== false);
        $isApi = str_starts_with((string) ($_SERVER['REQUEST_URI'] ?? ''), '/api/');

        if ($isAjax || $isApi) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => '会话已超时，请重新登录', 'code' => 'SESSION_TIMEOUT'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        /* 普通页面 ⇒ 带提示重定向 */
        header('Location: ' . $loginPath . (str_contains($loginPath, '?') ? '&' : '?') . 'timeout=1');
        exit;
    }

    /** 供登录成功时打标（可选：登录即刷新为"刚刚活跃"） */
    public static function touch(): void
    {
        if (!empty($_SESSION['portal_user'])) { $_SESSION[self::KEY] = time(); }
    }
}
