<?php
/* ============================================================
 * FormVars · 表单系统变量（F1：{{xxx}} 占位符白名单 + 替换器）
 * ------------------------------------------------------------
 * - 变量作用域：user.* / 时间 / doc.* / org.* / flow.*
 * - resolve(): 白名单内替换，非白名单原样保留（防注入面）
 * - 服务端替换（渲染时），设计器提供"插入变量"按钮
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class FormVars`（平台级治本）。 */
if (class_exists('FormVars', false)) { return; }

final class FormVars
{
    /** 白名单：变量名 => 说明 */
    public const WHITELIST = [
        'user.name' => '当前用户姓名',
        'user.role' => '当前用户角色',
        'user.org'  => '当前用户组织',
        'date'      => '日期（YYYY-MM-DD）',
        'datetime'  => '日期时间（YYYY-MM-DD HH:MM）',
        'time'      => '时间（HH:MM）',
        'doc.code'  => '当前单据编码',
        'doc.status'=> '当前单据状态',
        'doc.id'    => '当前单据 ID',
        'org.name'  => '当前组织名称',
        'flow.node' => '流程当前节点',
        'flow.status' => '流程状态',
    ];

    /** 变量是否在白名单 */
    public static function allowed(string $key): bool
    {
        return isset(self::WHITELIST[$key]);
    }

    /**
     * 替换 {{xxx}} 占位符：白名单内替换，非白名单原样保留（防注入面）
     * @param array $ctx 上下文（makeCtx 产出）
     */
    public static function resolve(string $text, array $ctx): string
    {
        if (!str_contains($text, '{{')) { return $text; }
        return preg_replace_callback('/\{\{\s*([a-z0-9_.]+)\s*\}\}/i', function ($m) use ($ctx) {
            $key = strtolower($m[1]);
            return self::allowed($key) ? (string) ($ctx[$key] ?? '') : $m[0];
        }, $text);
    }

    /** 构造替换上下文 */
    public static function makeCtx(?array $me = null, array $doc = [], array $flow = []): array
    {
        $now = time();
        $ctx = [
            'user.name' => (string) ($me['display'] ?? ($me['username'] ?? '')),
            'user.role' => (string) ($me['role'] ?? ''),
            'user.org'  => (string) ($me['org'] ?? ''),
            'date'      => date('Y-m-d', $now),
            'datetime'  => date('Y-m-d H:i', $now),
            'time'      => date('H:i', $now),
            'doc.code'  => (string) ($doc['code'] ?? ''),
            'doc.status'=> (string) ($doc['status'] ?? ''),
            'doc.id'    => (string) ($doc['id'] ?? ''),
            'org.name'  => (string) ($doc['org_name'] ?? ($me['org'] ?? '')),
            'flow.node' => (string) ($flow['node'] ?? ''),
            'flow.status' => (string) ($flow['status'] ?? ''),
        ];
        return $ctx;
    }

    /** 变量清单（设计器"插入变量"下拉用） */
    public static function list(): array
    {
        $out = [];
        foreach (self::WHITELIST as $k => $desc) {
            $out[] = ['key' => $k, 'desc' => $desc];
        }
        return $out;
    }
}
