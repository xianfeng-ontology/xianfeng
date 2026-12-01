<?php
/* ============================================================
 * Captcha · 图形验证码（SVG 零依赖生成）
 * ------------------------------------------------------------
 * - 4 位字符（去除 0O1Il 易混淆字符），自动旋转/位移/变色
 * - 干扰线 + 噪点，SVG 输出（无 GD 依赖，可直接 <img> 渲染）
 * - 答案存 session，校验一次性（用过即废）+ 忽略大小写
 * 定位：S2b 验证码动态升级——登录失败 ≥2 次后出现（自动化爆破第二道）
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class Captcha`（平台级治本）。 */
if (class_exists('Captcha', false)) { return; }

final class Captcha
{
    private const CHARS = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    public const W = 128;
    public const H = 44;
    public const LEN = 4;

    /** 生成随机答案（存 session，小写） */
    public static function issue(): string
    {
        $code = '';
        for ($i = 0; $i < self::LEN; $i++) {
            $code .= self::CHARS[random_int(0, strlen(self::CHARS) - 1)];
        }
        $_SESSION['captcha'] = strtolower($code);
        return $code;
    }

    /** 校验并作废（一次性） */
    public static function verify(string $input): bool
    {
        $exp = (string) ($_SESSION['captcha'] ?? '');
        unset($_SESSION['captcha']);
        $in = strtolower(trim($input));
        return $exp !== '' && $in !== '' && hash_equals($exp, $in);
    }

    /** 渲染 SVG（干扰线 + 噪点 + 旋转字符） */
    public static function svg(string $code): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . self::W . '" height="' . self::H . '" viewBox="0 0 ' . self::W . ' ' . self::H . '">';
        $svg .= '<rect width="' . self::W . '" height="' . self::H . '" rx="6" fill="#F5F3EE"/>';
        // 干扰线 2-3 条
        for ($i = 0; $i < random_int(2, 3); $i++) {
            $x1 = random_int(0, 20); $y1 = random_int(0, self::H);
            $x2 = random_int(self::W - 20, self::W); $y2 = random_int(0, self::H);
            $svg .= '<line x1="' . $x1 . '" y1="' . $y1 . '" x2="' . $x2 . '" y2="' . $y2 . '" stroke="' . self::lineColor() . '" stroke-width="1.2" stroke-opacity="0.6"/>';
        }
        // 噪点
        for ($i = 0; $i < 14; $i++) {
            $svg .= '<circle cx="' . random_int(2, self::W - 2) . '" cy="' . random_int(2, self::H - 2) . '" r="1.1" fill="' . self::dotColor() . '" fill-opacity="0.7"/>';
        }
        // 字符：逐个渲染，随机 x/y 抖动 + 旋转
        $cw = (int) ((self::W - 24) / self::LEN);
        for ($i = 0; $i < self::LEN; $i++) {
            $x = 16 + $i * $cw + random_int(-4, 4);
            $y = self::H / 2 + random_int(-6, 6);
            $rot = random_int(-22, 22);
            $fs = random_int(22, 27);
            $svg .= '<text x="' . $x . '" y="' . $y . '" font-size="' . $fs . '" font-family="Arial,sans-serif" font-weight="bold" fill="' . self::charColor() . '" transform="rotate(' . $rot . ' ' . $x . ' ' . $y . ')" text-anchor="middle" dominant-baseline="central">' . htmlspecialchars($code[$i], ENT_QUOTES) . '</text>';
        }
        $svg .= '</svg>';
        return $svg;
    }

    /** 输出响应（image/svg+xml） */
    public static function output(): void
    {
        header('Content-Type: image/svg+xml; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        echo self::svg(self::issue());
        exit;
    }

    private static function charColor(): string
    {
        return ['var(--brand)', 'var(--brand2)', '#993C1D', '#534AB7', 'var(--amber)'][random_int(0, 4)];
    }

    private static function lineColor(): string
    {
        return ['#9FE1CB', '#B5D4F4', '#D3D1C7', '#F0997B'][random_int(0, 3)];
    }

    private static function dotColor(): string
    {
        return ['#85B7EB', '#5DCAA5', 'var(--warm-gray)', '#ED93B1'][random_int(0, 3)];
    }
}
