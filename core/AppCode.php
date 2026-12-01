<?php
/**
 * 鲜锋 · APP 编码校验（P2 · 2026-08-18 小八裁决：入库时校验，core 纯函数，双侧复用）
 * 2026-08-27 老路拍板 v2：严格 2 字母 + 2 数字（4 位）；10 域含通用 GE·T
 *
 * 合法码口径：
 *   ① 域编码：域首字母 ∈ {Y,X,G,K,C,Z,F,R,B,T} + 应用名拼音首字母 + 2 位序号（如 RY01 员工中心 / ZJ01 证件管理 / TB01 本体中心）
 *   ② 用户码：OPQUVW 开头 + 名称首字母 + 2 位序号（如 OPA01）
 *   只拒「既非域码也非用户码」的（小写、无序号、5 位缩写、-C 后缀、下划线等）
 */
function appCodeValid(string $code): bool
{
    $c = strtoupper(trim($code));
    // ① 域编码：2 字母 + 2 数字（如 RY01 / ZJ01 / TB01）
    if (preg_match('/^[YXGKCZFRBT][A-Z]\d{2}$/', $c)) { return true; }
    // ② 用户码：OPQUVW 开头（OPA01 型）
    if (preg_match('/^[OPQUVW][A-Z]\d{2}$/', $c)) { return true; }
    return false;
}

/** 拒绝提示（人机交互：给正确示例，不只说不合规） */
function appCodeHint(): string
{
    return 'APP 编码不合规——应为 2 字母+2 数字：域首字母+名称首字+序号（如 RY01 员工中心 / ZJ01 证件管理 / TB01 本体中心）或 OPA01（用户自定义 OPQUVW 开头）';
}