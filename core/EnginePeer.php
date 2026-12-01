<?php
/**
 * EnginePeer —— 引擎互访地址唯一解析入口
 * ============================================================================
 * 2026-12-01 开发平台口径：五引擎互访走 10.2.16.0/24 服务器网段，
 * 纯 HTTP:8080，不经 SSL；浏览器入口仍可用 8080/8443。
 *
 * 解析优先级（高 → 低）：
 *   1) env XF_PEER_<ENGINE>（如 XF_PEER_CEYUAN）
 *   2) 系统外 D:/wnmp/config/platforms.ini（仅 XF_ENGINE_PROFILE=dev 读取）
 *   3) config/engines.php 的 peers（内含单机时代兜底，保证生产不回归）
 *
 * 所有跨引擎调用点统一用 EnginePeer::base('ceyuan') / url(...)，
 * 禁止再写 127.0.0.1:8082 / 8083 / 8084 / 8085 等硬编码。
 */
if (class_exists('EnginePeer', false)) { return; }

final class EnginePeer
{
    /** @var array<string,mixed>|null */
    private static ?array $cfg = null;

    /** @return array<string,mixed> */
    public static function config(): array
    {
        if (self::$cfg === null) {
            $f = dirname(__DIR__) . '/config/engines.php';
            self::$cfg = is_file($f) ? (require $f) : [];
        }
        return self::$cfg;
    }

    /** 引擎基址（无尾斜杠）；未知/未配置引擎返回空串，调用方应降级不阻塞 */
    public static function base(string $engine): string
    {
        $b = (string) (self::config()['peers'][strtolower($engine)] ?? '');
        return $b !== '' ? rtrim($b, '/') : '';
    }

    /** 基址 + API 路径，自动补前置 / */
    public static function url(string $engine, string $path = ''): string
    {
        $base = self::base($engine);
        if ($base === '') { return ''; }
        if ($path === '') { return $base; }
        return $base . (str_starts_with($path, '/') ? $path : '/' . $path);
    }

    /** 当前 dev profile 是否启用外部 platforms.ini（供诊断页展示） */
    public static function profile(): string
    {
        $p = getenv('XF_ENGINE_PROFILE');
        return is_string($p) && $p !== '' ? strtolower($p) : 'prod';
    }
}
