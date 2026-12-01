<?php
/**
 * 鲜锋 · Portal SSO 单点登录配置（多服务器+多数据库）
 *
 * 五引擎架构（最终定调 2026-08-17 · 数据库名=代号）：
 *   鲜锋(xianfeng) / 智味(zhiwei) / 策元(ceyuan) / 铸实(zhushi) / 灵萃(lingcui)
 *
 * 2026-12-01 开发平台口径：
 *   · dev profile 下引擎基址统一取系统外 D:/wnmp/config/platforms.ini，
 *     走 10.2.16.0/24 + HTTP:8080（SSO 票据跳转也用该地址，开发机双网段可达）；
 *   · 生产池不设 dev profile，沿用单机兜底地址，避免误切；
 *   · env XF_SSO_BASE_<ENGINE> 最高优先级。
 */

$env = function (string $k, string $d = ''): string {
    $v = getenv($k);
    return $v === false || $v === '' ? $d : $v;
};

$profile = strtolower($env('XF_ENGINE_PROFILE', 'prod'));
$iniFile = $env('XF_PLATFORMS_INI', 'D:/wnmp/config/platforms.ini');
$platforms = [];
if ($profile === 'dev' && is_file($iniFile)) {
    $parsed = @parse_ini_file($iniFile, true);
    if (is_array($parsed)) { $platforms = $parsed; }
}

$legacyBase = [
    'xianfeng' => 'http://127.0.0.1:8080',
    'zhiwei'   => 'http://127.0.0.1:8082',
    'ceyuan'   => 'http://127.0.0.1:8083',
    'zhushi'   => 'http://127.0.0.1:8084',
    'lingcui'  => 'http://127.0.0.1:8085',
];
$baseOf = function (string $key) use ($env, $platforms, $legacyBase): string {
    $override = $env('XF_SSO_BASE_' . strtoupper($key), '');
    if ($override !== '') { return rtrim($override, '/'); }
    $host = trim((string) ($platforms[$key]['host'] ?? ''));
    $port = (int) ($platforms[$key]['http_port'] ?? 0);
    if ($host !== '' && $port > 0) { return 'http://' . $host . ':' . $port; }
    return $legacyBase[$key];
};

$secret = $env('XF_SSO_SECRET', 'xianfeng-sso-2026-0813');

return [
    'enabled' => true,
    'secret'  => $secret,
    'ttl'     => 60, // ticket 有效期（秒）

    // 引擎注册表
    'engines' => [
        'xianfeng' => [
            'name'    => '鲜锋',
            'base_url' => $baseOf('xianfeng'),
            'db_type' => 'sqlite',
            'db_path' => __DIR__ . '/../data/xianfeng.db',
            'secret'  => $secret,
        ],
        'zhiwei' => [
            'name'    => '智味引擎',
            'base_url' => $baseOf('zhiwei'),
            'db_type' => 'sqlite',
            'db_path' => 'D:/wnmp/WWW/zhiwei/data/zhiwei.db',
            'secret'  => $secret,
        ],
        'ceyuan' => [
            'name'    => '策元引擎',
            'base_url' => $baseOf('ceyuan'),
            'db_type' => 'sqlite',
            'db_path' => 'D:/wnmp/WWW/ceyuan/data/ceyuan.db',
            'secret'  => $secret,
        ],
        'zhushi' => [
            'name'    => '铸实引擎',
            'base_url' => $baseOf('zhushi'),
            'db_type' => 'sqlite',
            'db_path' => 'D:/wnmp/WWW/zhushi/data/zhushi.db',
            'secret'  => $secret,
            'reserved' => true,
        ],
        'lingcui' => [
            'name'    => '灵萃',
            'base_url' => $baseOf('lingcui'),
            'db_type' => 'pgsql',
            'db_host' => '127.0.0.1',
            'db_port' => 5432,
            'db_name' => 'lingcui_db',
            'db_user' => 'lingcui_user',
            'db_pass' => '',
            'secret'  => $secret,
            'reserved' => true,
        ],
    ],
];
