<?php
declare(strict_types=1);
/**
 * DesignAccess — 设计态准入闸（平台底座能力 · 按 B.10.8 登记）
 * 🔁 克隆自母本 WWW/ceyuan/core/DesignAccess.php（B.10.5 克隆功能不克隆数据）
 *   收敛清单：① 品牌名 策元→鲜锋 ② 403 页标题品牌 ③ 其余逐字同源（ROLES/口径/留痕逻辑）
 *   ⚠️ 本引擎如有独立设计态页面，须同样接 requirePage；接口接 requireApi。
 * ============================================================================
 * 承：表单中心架构链 B-1「三件套权限面统一」第 2 层（页面准入）+ 第 3 层（服务端强制）
 *     —— `WWW/ceyuan/docs/设计态使用态权限分离方案-③-守如铁-20260916-v2.md` §10.3
 * 口径：**设计态入口（表单定义 / 流程定义 / 实体建模 / 字段管理）** 仅 admin / developer；
 *       与 `portal_apps` 既有口径（BB01 表单中心 / BE01 实体中心 / BZ03 字段管理 = admin,developer）一致。
 * 依据：老路 2026-09-16「全停已执行」+ 指派实施；团长总结 §七 B-1 A 案先决项。
 * 纪律：
 *   · `B.10.8` 平台底座能力（做一次全平台共享 ⇒ 允许动后端）—— 用户端定制才禁动后端；
 *   · 拒绝一律**留痕**（BL-2「设计态零留痕」的最小可用通道：成功写留痕属 B-2/B-3 批）；
 *   · ⛔ 本件不新造表（`B.10.3`）：拒绝事件落 JSONL 文件，待正式审计表就位后迁移。
 * 用法：
 *   页面（PHP 页，输出 HTML）：  require_once __DIR__.'/core/DesignAccess.php'; DesignAccess::requirePage('表单设计器');
 *   接口（routes/*.php，输出 JSON）：DesignAccess::requireApi('实体建模');
 *   仅问不问（不拦）：           DesignAccess::can() / DesignAccess::user()
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class DesignAccess`（平台级治本）。 */
if (class_exists('DesignAccess', false)) { return; }

final class DesignAccess
{
    /** 设计态允许角色（与 portal_apps BB01/BE01/BZ03 同口径） */
    public const ROLES = ['admin', 'developer'];

    /** 当前登录用户（兼容 roles / role 两种存法） */
    public static function user(): ?array
    {
        $u = $_SESSION['portal_user'] ?? null;
        if (!is_array($u) || !$u) { return null; }
        if (empty($u['roles'])) { $u['roles'] = [(string) ($u['role'] ?? '')]; }
        return $u;
    }

    /** 是否具设计态权限 */
    public static function can(?array $u = null): bool
    {
        $u = $u ?? self::user();
        if (!$u) { return false; }
        $roles = array_map('strval', (array) ($u['roles'] ?? []));
        if (in_array('*', $roles, true)) { return true; }   /* `*` 单独成值 = 全员（老路 2026-09-10 定语义） */
        return (bool) array_intersect(self::ROLES, $roles);
    }

    /** 页面级准入：未登录 ⇒ /login；无权限 ⇒ 403 页（留痕） */
    public static function requirePage(string $area): void
    {
        $u = self::user();
        if (!$u) { header('Location: /login'); exit; }
        if (self::can($u)) { return; }
        self::denyLog($area, $u, 'page');
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        $uname = htmlspecialchars((string) ($u['username'] ?? ''), ENT_QUOTES, 'UTF-8');
        $uroles = htmlspecialchars(implode(',', (array) ($u['roles'] ?? [])), ENT_QUOTES, 'UTF-8');
        $a = htmlspecialchars($area, ENT_QUOTES, 'UTF-8');
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>403 · 无设计态权限 · 鲜锋</title>'
            . '<style>body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#f5f6f8;margin:0;'
            . 'display:flex;align-items:center;justify-content:center;height:100vh;color:#374151}'
            . '.b{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:32px 36px;max-width:520px;box-shadow:0 8px 24px rgba(15,23,42,.06)}'
            . 'h1{font-size:19px;margin:0 0 12px}p{color:#6b7280;font-size:13.5px;line-height:1.85;margin:6px 0}'
            . 'code{background:#f3f4f6;border-radius:5px;padding:1px 6px;font-size:12.5px}'
            . 'a{color:#0f6e56;text-decoration:none;font-size:13px}</style></head><body><div class="b">'
            . '<h1>🔒 403 · 无设计态权限</h1>'
            . '<p>「<b>' . $a . '</b>」属 <b>设计态</b>入口，仅 <code>admin</code> / <code>developer</code> 可访问。</p>'
            . '<p>当前账号：<code>' . $uname . '</code>（角色：<code>' . $uroles . '</code>）</p>'
            . '<p style="margin-top:16px"><a href="/">← 返回工作台</a></p>'
            . '</div></body></html>';
        exit;
    }

    /** 接口级准入：无权限 ⇒ 403 JSON（供设计态端点在写操作前调用） */
    public static function requireApi(string $area): void
    {
        $u = self::user();
        if (self::can($u)) { return; }
        self::denyLog($area, $u, 'api');
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => ['code' => 'FORBIDDEN_DESIGN', 'message' => '无设计态权限（仅 admin / developer）', 'area' => $area],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** 拒绝留痕（JSONL · 只增不删）；写失败不阻塞拒绝动作本身 */
    private static function denyLog(string $area, ?array $u, string $kind): void
    {
        $row = [
            'at'     => date('Y-m-d H:i:s'),
            'kind'   => $kind,                    /* page | api */
            'area'   => $area,
            'user'   => (string) ($u['username'] ?? ''),
            'roles'  => implode(',', (array) ($u['roles'] ?? [])),
            'ip'     => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'path'   => (string) ($_SERVER['REQUEST_URI'] ?? ''),
            'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
        ];
        @file_put_contents(__DIR__ . '/../data/design_access_denied.log', json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
        /* 🔒 P2（填无漏 2026-09-16）：拒绝同时落【审计表】operation_log（此前仅 JSONL 文件） —— 审计面统一，便于统一检索/告警；写失败不阻断拒绝动作。 */
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('deny_design', 'design_access', 0,
                '设计态拒绝 @' . $area . '（' . (string) ($u['username'] ?? '') . ' · ' . $kind . '）path=' . (string) ($_SERVER['REQUEST_URI'] ?? ''),
                ['module' => 'design']);
        } catch (Throwable $e) { /* 审计写入失败不阻断拒绝 */ }
    }
}
