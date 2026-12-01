<?php
/* ---------------- 健康巡检（web 红绿灯） ---------------- */
if ($path === '/api/health' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $checks = [];
    $probe = function (string $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_NOBODY => true]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code > 0 && $code < 500;
    };
    $ports = [
        ['name' => 'PHP-FPM (:9000)', 'port' => 9000],
        ['name' => '鲜锋 HTTP (:8080)', 'port' => 8080],
        ['name' => '鲜锋 HTTPS (:8443)', 'port' => 8443],
        ['name' => '智味 HTTP (:8082)', 'port' => 8082],
        ['name' => '智味 HTTPS (:8442)', 'port' => 8442],
        ['name' => '策元 HTTP (:8083)', 'port' => 8083],
    ];
    foreach ($ports as $p) {
        $sock = @fsockopen('127.0.0.1', (int) $p['port'], $errno, $errstr, 1.5);
        $checks[] = ['name' => $p['name'], 'ok' => (bool) $sock, 'type' => 'port'];
        if ($sock) {
            fclose($sock);
        }
    }
    $checks[] = ['name' => '智味 API /status', 'ok' => $probe('http://127.0.0.1:8082/api/v1/status'), 'type' => 'api'];
    $checks[] = ['name' => '鲜锋 HTTPS 登录页', 'ok' => $probe('https://127.0.0.1:8443/login'), 'type' => 'api'];
    $fail = count(array_filter($checks, fn ($c) => !$c['ok']));
    json_out(['ok' => $fail === 0, 'fail' => $fail, 'checks' => $checks]);
}
