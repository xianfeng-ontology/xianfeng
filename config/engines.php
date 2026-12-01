<?php
/**
 * 鲜锋 · 引擎互访安全配置（双引擎共享机密，签名鉴权）
 * env 可覆盖 XF_ENGINE_SECRET（nginx/php.ini 环境变量注入）
 * ⚠️ 与 config/sso.php 同源：引擎间互信凭证，勿提交版本库
 *
 * 2026-12-01 开发平台口径：
 *   · 五引擎互访走 10.2.16.0/24 服务器网段，纯 HTTP:8080（不经 SSL）；
 *   · 地址来自系统外 D:/wnmp/config/platforms.ini，仅 dev profile 读取；
 *   · 生产（无 XF_ENGINE_PROFILE=dev）保持单机兜底地址，避免误切；
 *   · env XF_PEER_<ENGINE> 始终最高优先级，便于临时改道。
 */

$env = function (string $k, string $d = ''): string {
    $v = getenv($k);
    return $v === false || $v === '' ? $d : $v;
};

/* 单机时代兜底：生产池未设 dev profile 时行为不变 */
$legacy = [
    'xianfeng' => 'http://127.0.0.1:8080',
    'zhiwei'   => 'http://127.0.0.1:8082',
    'ceyuan'   => 'http://127.0.0.1:8083',
    'zhushi'   => 'http://127.0.0.1:8084',
    'lingcui'  => 'http://127.0.0.1:8085',
];

$platforms = [];
$profile = strtolower($env('XF_ENGINE_PROFILE', 'prod'));
$iniFile = $env('XF_PLATFORMS_INI', 'D:/wnmp/config/platforms.ini');
if ($profile === 'dev' && is_file($iniFile)) {
    $parsed = @parse_ini_file($iniFile, true);
    if (is_array($parsed)) { $platforms = $parsed; }
}

$peerBase = function (string $key) use ($env, $platforms, $legacy): string {
    $override = $env('XF_PEER_' . strtoupper($key), '');
    if ($override !== '') { return rtrim($override, '/'); }
    $host = trim((string) ($platforms[$key]['host'] ?? ''));
    $port = (int) ($platforms[$key]['http_port'] ?? 0);
    if ($host !== '' && $port > 0) {
        return 'http://' . $host . ':' . $port; // 互访固定 HTTP，不随入口协议切 HTTPS
    }
    return $legacy[$key];
};

return [
    'enabled' => true,
    'secret'  => $env('XF_ENGINE_SECRET', 'xianfeng-sso-2026-0813'),
    // 签名有效期（秒）：防重放窗口
    'ttl'     => 300,
    'profile' => $profile,
    'peers'   => [
        'xianfeng' => $peerBase('xianfeng'),
        'zhiwei'   => $peerBase('zhiwei'),
        'ceyuan'   => $peerBase('ceyuan'),
        'zhushi'   => $peerBase('zhushi'),
        'lingcui'  => $peerBase('lingcui'),
    ],
];
